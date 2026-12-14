<?php
/** Plugin Name: Molavi Auto99 Rule 3 — unit/pack basis auto-default */
declare(strict_types=1);
defined('ABSPATH') || exit;

/**
 * Rule 3 of the 99.99% automation swarm (design:
 * hidden_files/auto99-design-2026-11-30.md).
 *
 * Trigger: an open AI case whose Review Reason is
 * 'supplier sale amount has no confirmed unit/package basis' — the
 * supplier amount is unlabeled, so it could be the price of one
 * sellable unit or of the whole pack/carton.
 *
 * Default: per-unit. The sellable unit is one pack containing
 * subitems, and the owner correction (2026-11-22) is that prices ARE
 * per unit (coffee/cappuccino). Sanity-check the implied margin
 * against the current regular price:
 *   margin = (regular - supplier) / regular, on a consistent
 *   (per-unit) basis. Plausible band [0.12, 0.60] — the
 *   market-agreement band (MOLAVI_MARKET_AGREEMENT_MIN_SPREAD /
 *   MAX_SPREAD); the literals below are only a fallback when that
 *   file is not loaded, and they equal the canonical constants.
 *
 * Adopt: per-unit margin plausible -> adopt unit. Else per-pack
 * margin plausible (and per-unit not) -> adopt pack, flagged as
 * inferred. With no current regular price there is no margin check
 * to run -> the default stands (per-unit), recorded as
 * "basis defaulted, no margin evidence".
 *
 * Surface (do NOT adopt): BOTH margins plausible, or NEITHER
 * plausible (the prices themselves are broken).
 *
 * Fail-closed: both plausible; neither plausible; an owner-set (or
 * already auto-set) basis exists for the product; the owner
 * previously rejected this exact basis inference
 * (auto99_overrides, rule='basis'); no product row to read the
 * regular price from; no supplier amount at all; the regular-price
 * evidence cannot be computed.
 *
 * Adopt path: the owner-confirm machinery, with actor
 * 'system:auto99-basis' — a decision row in ai_confirmation_decisions
 * (so the case leaves the queue exactly as an owner confirm would),
 * a derived offer row via molavi_domain_ai_apply_decision (which
 * restores the product row), and the same publish job the owner
 * path queues. This rule decides BASIS, never a price: the adopted
 * sale price is the supplier amount itself (per unit) or the amount
 * divided by the pack count (per pack), rounded exactly as the
 * extraction does.
 *
 * Tick signature (shared contract):
 *   molavi_domain_auto99_rule3_tick(int $now, bool $dryRun=false,
 *   int $cap=5): array
 * returning ['scanned'=>int, 'adopted'=>[...],
 * 'surfaced'=>[...], 'skipped'=>[reason=>count]].
 * The coordinator wires the tick; this file never touches tick wiring.
 */

/** Plausible-margin band: the market-agreement band, never new constants. */
function molavi_domain_auto99_basis_band(): array {
    $lo = defined('MOLAVI_MARKET_AGREEMENT_MIN_SPREAD')
        ? (float) MOLAVI_MARKET_AGREEMENT_MIN_SPREAD : 0.12;
    $hi = defined('MOLAVI_MARKET_AGREEMENT_MAX_SPREAD')
        ? (float) MOLAVI_MARKET_AGREEMENT_MAX_SPREAD : 0.60;
    return [$lo, $hi];
}

function molavi_domain_auto99_basis_margin(float $cost, float $regular): ?float {
    if ($regular <= 0 || $cost < 0) return null;
    return ($regular - $cost) / $regular;
}

/**
 * Pure basis decision. $amount is the unlabeled supplier amount
 * (the case's detected_price), $packCount the pack count (0 when
 * unknown), $regular the CURRENT regular price per sellable unit
 * (null when there is none). Returns the action, the two margins,
 * the adopted basis (when any) and the fail-closed reason.
 */
function molavi_domain_auto99_rule3_decide(int $amount, int $packCount, ?int $regular): array {
    [$lo, $hi] = molavi_domain_auto99_basis_band();
    $plausible = static fn(?float $m): bool => $m !== null && $m >= $lo - 1e-9 && $m <= $hi + 1e-9;
    $base = ['amount' => $amount, 'pack_count' => $packCount, 'regular' => $regular,
        'margin_unit' => null, 'margin_pack' => null, 'basis' => null, 'reason' => ''];
    if ($amount <= 0) {
        return array_merge($base, ['action' => 'surface_neither', 'reason' => 'no_amount']);
    }
    if ($regular === null || $regular <= 0) {
        // No regular price: no margin check to run. The default stands.
        return array_merge($base, ['action' => 'default_unit_no_regular', 'basis' => 'unit',
            'reason' => 'no_current_regular_price']);
    }
    $marginUnit = molavi_domain_auto99_basis_margin((float) $amount, (float) $regular);
    $marginPack = null;
    if ($packCount >= 2) {
        $marginPack = molavi_domain_auto99_basis_margin((float) $amount / (float) $packCount, (float) $regular);
    }
    $out = array_merge($base, ['margin_unit' => $marginUnit, 'margin_pack' => $marginPack]);
    $unitOk = $plausible($marginUnit);
    $packOk = $plausible($marginPack);
    if ($unitOk && $packOk) {
        return array_merge($out, ['action' => 'surface_both', 'reason' => 'both_margins_plausible']);
    }
    if ($unitOk) {
        return array_merge($out, ['action' => 'adopt_unit', 'basis' => 'unit', 'reason' => 'unit_margin_plausible']);
    }
    if ($packOk) {
        return array_merge($out, ['action' => 'adopt_package', 'basis' => 'package', 'reason' => 'pack_margin_plausible']);
    }
    return array_merge($out, ['action' => 'surface_neither', 'reason' => 'neither_margin_plausible']);
}

/** Unit sale price implied by an adopted basis (same rounding as extraction). */
function molavi_domain_auto99_rule3_unit_price(int $amount, int $packCount, string $basis): int {
    if ($basis === 'package' && $packCount >= 2) {
        return intdiv($amount + intdiv($packCount, 2), $packCount);
    }
    return $amount;
}

/* Shared auto99_overrides helpers (design contract). Guarded so the
 * merge can consolidate them: whichever rule file loads first owns them. */
if (!function_exists('molavi_domain_auto99_ensure_overrides_table')) {
    function molavi_domain_auto99_ensure_overrides_table(SQLite3 $db): void {
        $db->exec("CREATE TABLE IF NOT EXISTS auto99_overrides ("
            . "product_id TEXT NOT NULL, rule TEXT NOT NULL, rejected_value TEXT NOT NULL, "
            . "actor TEXT NOT NULL, decided_at INTEGER NOT NULL, "
            . "PRIMARY KEY(product_id, rule, rejected_value))");
    }
}
if (!function_exists('molavi_domain_auto99_overridden')) {
    function molavi_domain_auto99_overridden(SQLite3 $db, string $productId, string $rule, string $value): bool {
        try {
            $row = molavi_domain_row($db,
                'SELECT 1 AS x FROM auto99_overrides WHERE product_id=? AND rule=? AND rejected_value=? LIMIT 1',
                [$productId, $rule, $value]);
        } catch (Throwable $e) {
            return false;
        }
        return $row !== null;
    }
}
if (!function_exists('molavi_domain_auto99_record_override')) {
    function molavi_domain_auto99_record_override(SQLite3 $db, string $productId, string $rule, string $value, string $actor, int $now): void {
        molavi_domain_auto99_ensure_overrides_table($db);
        molavi_domain_sql($db,
            'INSERT OR REPLACE INTO auto99_overrides (product_id, rule, rejected_value, actor, decided_at) VALUES (?,?,?,?,?)',
            [$productId, $rule, $value, $actor, $now]);
    }
}

/**
 * Owner-set basis gate: any earlier confirm decision (owner or system)
 * that set a price_role for this product. The decision ledger is the
 * record — an owner flip on the card lands here, and a basis the
 * system already set for another offer of the same product also
 * sticks, so the tick never re-infers a settled basis. Returns the
 * [role, actor] that set it, or null.
 */
function molavi_domain_auto99_rule3_basis_set(string $productId, array $offersById): ?array {
    try {
        $rows = molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_rows($db,
            "SELECT offer_id, fields_json, actor_id FROM ai_confirmation_decisions WHERE choice='confirm'"));
    } catch (Throwable $e) {
        return null;
    }
    foreach ($rows as $row) {
        $offer = $offersById[(string) ($row['offer_id'] ?? '')] ?? null;
        if ($offer === null) continue;
        $pid = trim((string) molavi_domain_py_value($offer['Product ID'] ?? null));
        if ($pid === '' || $pid !== $productId) continue;
        try {
            $fields = molavi_domain_decode((string) ($row['fields_json'] ?? ''), []);
        } catch (Throwable $e) {
            continue;
        }
        $role = (string) ($fields['price_role'] ?? '');
        if (in_array($role, ['unit', 'package'], true)) {
            return ['role' => $role, 'actor' => (string) ($row['actor_id'] ?? '')];
        }
    }
    return null;
}

/** Overrides gate for this product+rule, read in bulk once per tick. */
function molavi_domain_auto99_rule3_overrides(): array {
    try {
        $rows = molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_rows($db,
            "SELECT product_id, rejected_value FROM auto99_overrides WHERE rule='basis'"));
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        $out[(string) ($row['product_id'] ?? '')][(string) ($row['rejected_value'] ?? '')] = true;
    }
    return $out;
}

function molavi_domain_auto99_rule3_note(array $case, array $decision, ?int $regular): string {
    $amount = (int) $decision['amount'];
    $count = (int) $decision['pack_count'];
    $basis = (string) $decision['basis'];
    $label = $basis === 'package' ? 'بسته' : 'واحد';
    $inferred = $basis === 'package' ? ' (استنتاج‌شده از حاشیه)' : '';
    $mu = $decision['margin_unit'] === null ? '—' : number_format((float) $decision['margin_unit'] * 100, 1, '٫', '') . '٪';
    $mp = $decision['margin_pack'] === null ? '—' : number_format((float) $decision['margin_pack'] * 100, 1, '٫', '') . '٪';
    $regularText = $regular !== null && $regular > 0 ? number_format($regular) . ' تومان' : 'بدون قیمت عادی جاری';
    if ($decision['action'] === 'default_unit_no_regular') {
        return 'مبنای قیمت به‌صورت خودکار «واحد» ثبت شد — auto99-basis؛ بدون قیمت عادی جاری، حاشیه قابل‌سنجش نبود و پیش‌فرض واحد اعمال شد. مبلغ تأمین‌کننده '
            . number_format($amount) . ' تومان' . ($count >= 2 ? '، تعداد در بسته ' . $count : '') . '.';
    }
    return 'مبنای قیمت به‌صورت خودکار «' . $label . '» ثبت شد' . $inferred . ' — auto99-basis؛ مبلغ تأمین‌کننده '
        . number_format($amount) . ' تومان' . ($count >= 2 ? '، تعداد در بسته ' . $count : '') . '، قیمت عادی '
        . $regularText . '، حاشیهٔ واحد ' . $mu . '، حاشیهٔ بسته ' . $mp . ' (بازهٔ ۱۲٪–۶۰٪).';
}

/** Build the owner-confirm decision payload for an adopted basis. */
function molavi_domain_auto99_rule3_decision_payload(array $case, array $decision, ?int $regular): array {
    $amount = (int) $decision['amount'];
    $count = (int) $decision['pack_count'];
    $basis = (string) $decision['basis'];
    $unitPrice = molavi_domain_auto99_rule3_unit_price($amount, $count, $basis);
    $minQty = molavi_domain_positive_price($case['min_qty'] ?? null);
    return [
        'case_id' => (string) $case['case_id'],
        'offer_id' => (string) $case['offer_id'],
        'signature' => (string) $case['signature'],
        'choice' => 'confirm',
        'fields' => [
            'sale_price' => $unitPrice,
            'actual_price' => ($regular !== null && $regular > 0) ? $regular : '',
            'package_count' => $count,
            'min_qty' => $minQty > 0 ? $minQty : 1,
            'price_role' => $basis,
            'stock_status' => molavi_domain_stock_status($case['stock_status'] ?? 'Unknown'),
        ],
        'actor_id' => 'system:auto99-basis',
        'note' => molavi_domain_auto99_rule3_note($case, $decision, $regular),
        'expected_decision_id' => $case['previous_decision_id'] ?? null,
    ];
}

/**
 * Real adopt write: the owner-confirm path with actor
 * system:auto99-basis. Decision ledger + derived offer + product
 * restore + publish job, mirroring molavi_domain_ai_reviews_decide
 * (minus the HTTP guards: a tick has no request actor, and the
 * source-current gate is the owner's interactive check, not part of
 * this rule's fail-closed set in the design).
 */
function molavi_domain_auto99_rule3_apply(array $case, array $payload, array $tables): array {
    $decision = molavi_domain_ai_decide($payload);
    molavi_domain_ai_apply_decision($case, $decision);
    $job = molavi_domain_queue('publish', 'ai-confirmation:' . $decision['decision_id'],
        ['decision_id' => $decision['decision_id']]);
    try {
        molavi_domain_status_capture($tables, 'owner_ai_decision:' . $decision['decision_id']);
    } catch (Throwable $e) {
        error_log('[molavi-native] auto99-basis status_capture_failed');
    }
    try {
        molavi_domain_ai_refresh_message($case);
    } catch (Throwable $e) {
        error_log('[molavi-native] auto99-basis refresh_message_failed');
    }
    return ['decision_id' => (string) $decision['decision_id'],
        'derived_offer_id' => 'owner-confirm:' . $decision['decision_id'], 'publish_job' => $job];
}

/**
 * Tick core, injectable for the harness: $tables are the
 * molavi_domain_sheets(['Offers','Products']) rows; $apply is
 * fn(array $case, array $payload, array $tables): array, or null
 * for the real adopt path. Dry-run computes WITHOUT writing.
 */
function molavi_domain_auto99_rule3_tick_tables(int $now, array $tables, bool $dryRun = false, int $cap = 5, ?callable $apply = null): array {
    $result = ['scanned' => 0, 'adopted' => [], 'surfaced' => [], 'skipped' => []];
    $skip = static function (string $reason) use (&$result): void {
        $result['skipped'][$reason] = ($result['skipped'][$reason] ?? 0) + 1;
    };
    $overridesOk = true;
    if (!$dryRun) {
        try {
            molavi_domain_tx('pipeline', static function (SQLite3 $db): void {
                molavi_domain_auto99_ensure_overrides_table($db);
            });
        } catch (Throwable $e) {
            // Overrides table unavailable: the per-product gate below
            // treats a missing table as "no override", so a tick that
            // cannot ensure it must not adopt blindly.
            $overridesOk = false;
        }
    }
    $offers = molavi_domain_records($tables['Offers'] ?? []);
    $products = molavi_domain_records($tables['Products'] ?? []);
    $offersById = [];
    foreach ($offers as $offer) {
        $id = (string) molavi_domain_py_value($offer['Offer ID'] ?? null);
        if ($id !== '' && !isset($offersById[$id])) $offersById[$id] = $offer;
    }
    $productsById = [];
    $productsByLatestOffer = [];
    foreach ($products as $record) {
        $pid = trim((string) molavi_domain_py_value($record['Product ID'] ?? null));
        if ($pid !== '' && !isset($productsById[$pid])) $productsById[$pid] = $record;
        $latest = (string) molavi_domain_py_value($record['Latest Offer ID'] ?? null);
        if ($latest !== '' && !isset($productsByLatestOffer[$latest])) $productsByLatestOffer[$latest] = $record;
    }
    $overrides = molavi_domain_auto99_rule3_overrides();
    try {
        $cases = molavi_domain_ai_review_cases($tables, null, false, PHP_INT_MAX, (float) $now);
    } catch (Throwable $e) {
        $result['skipped']['case_enumeration_failed'] = 1;
        return $result;
    }
    $adoptable = [];
    foreach ($cases as $case) {
        if (stripos((string) ($case['reason'] ?? ''), 'supplier sale amount has no confirmed unit/package basis') === false) {
            continue;
        }
        $result['scanned']++;
        $entry = [
            'product_id' => (string) ($case['product_id'] ?? ''),
            'product_name' => (string) ($case['product_name'] ?? ''),
            'offer_id' => (string) ($case['offer_id'] ?? ''),
            'case_id' => (string) ($case['case_id'] ?? ''),
        ];
        $offer = $offersById[$entry['offer_id']] ?? null;
        $record = null;
        if ($entry['product_id'] !== '') $record = $productsById[$entry['product_id']] ?? null;
        if ($record === null) $record = $productsByLatestOffer[$entry['offer_id']] ?? null;
        if ($record === null) {
            $skip('no_product');
            $result['surfaced'][] = $entry + ['action' => 'surface', 'reason' => 'no_product'];
            continue;
        }
        $entry['product_id'] = trim((string) molavi_domain_py_value($record['Product ID'] ?? null));
        $amount = molavi_domain_positive_price($case['detected_price'] ?? null);
        if ($amount <= 0) $amount = molavi_domain_positive_price($case['sale_price'] ?? null);
        $packCount = molavi_domain_positive_price($case['package_count'] ?? null);
        $regular = null;
        $regularState = 'missing';
        try {
            $evidence = molavi_domain_regular_price_evidence($record, $offer ?? [], null, (int) $now);
            $regularState = (string) ($evidence['state'] ?? 'missing');
            if ($regularState === 'current' && (int) ($evidence['amount'] ?? 0) > 0) {
                $regular = (int) $evidence['amount'];
            }
        } catch (Throwable $e) {
            $skip('regular_evidence_error');
            $result['surfaced'][] = $entry + ['action' => 'surface', 'reason' => 'regular_evidence_error'];
            continue;
        }
        $decision = molavi_domain_auto99_rule3_decide($amount, $packCount, $regular);
        $entry += ['amount' => $amount, 'pack_count' => $packCount, 'regular' => $regular,
            'regular_state' => $regularState, 'margin_unit' => $decision['margin_unit'],
            'margin_pack' => $decision['margin_pack'], 'decision' => $decision['action'],
            'reason' => $decision['reason']];
        if ($decision['action'] === 'surface_both') {
            $skip('surface_both_plausible');
            $result['surfaced'][] = $entry + ['action' => 'surface', 'basis' => null];
            continue;
        }
        if ($decision['action'] === 'surface_neither') {
            $skip('surface_neither_plausible');
            $result['surfaced'][] = $entry + ['action' => 'surface', 'basis' => null];
            continue;
        }
        $basis = (string) $decision['basis'];
        $entry['basis'] = $basis;
        $entry['unit_sale_price'] = molavi_domain_auto99_rule3_unit_price($amount, $packCount, $basis);
        $set = molavi_domain_auto99_rule3_basis_set($entry['product_id'], $offersById);
        if ($set !== null) {
            $skip('basis_already_set');
            $result['surfaced'][] = array_merge($entry, ['action' => 'surface', 'reason' => 'basis_already_set',
                'basis_set_by' => $set['actor'], 'basis_set_role' => $set['role']]);
            continue;
        }
        if (!empty($overrides[$entry['product_id']][$basis])) {
            $skip('override_' . $basis);
            $result['surfaced'][] = array_merge($entry, ['action' => 'surface', 'reason' => 'override_' . $basis]);
            continue;
        }
        $adoptable[] = [$case, $entry, $decision, $regular];
    }
    foreach ($adoptable as [$case, $entry, $decision, $regular]) {
        if (count($result['adopted']) >= $cap) {
            $skip('cap_reached');
            $result['surfaced'][] = array_merge($entry, ['action' => 'surface', 'reason' => 'cap_reached']);
            continue;
        }
        $payload = molavi_domain_auto99_rule3_decision_payload($case, $decision, $regular);
        if ($dryRun) {
            $result['adopted'][] = $entry + ['decision_id' => null, 'derived_offer_id' => null, 'dry_run' => true];
            continue;
        }
        if (!$overridesOk) {
            $skip('overrides_unavailable');
            $result['surfaced'][] = array_merge($entry, ['action' => 'surface', 'reason' => 'overrides_unavailable']);
            continue;
        }
        $done = $apply !== null
            ? $apply($case, $payload, $tables)
            : molavi_domain_auto99_rule3_apply($case, $payload, $tables);
        $result['adopted'][] = $entry + ['decision_id' => $done['decision_id'] ?? null,
            'derived_offer_id' => $done['derived_offer_id'] ?? null];
    }
    return $result;
}

/** Shared-contract tick entry point. */
function molavi_domain_auto99_rule3_tick(int $now, bool $dryRun = false, int $cap = 5): array {
    $tables = molavi_domain_sheets(['Offers', 'Products'], true);
    return molavi_domain_auto99_rule3_tick_tables($now, $tables, $dryRun, $cap, null);
}

/**
 * Report hooks (coordinator wiring seam): Persian digest + card lines
 * naming the rule, old->new, the evidence and the override action.
 */
function molavi_domain_auto99_rule3_report(array $result): array {
    $digest = [];
    $card = [];
    foreach ($result['adopted'] as $row) {
        $mu = $row['margin_unit'] === null ? '—' : number_format((float) $row['margin_unit'] * 100, 1, '٫', '') . '٪';
        $mp = $row['margin_pack'] === null ? '—' : number_format((float) $row['margin_pack'] * 100, 1, '٫', '') . '٪';
        $line = 'مبنای «' . ($row['basis'] === 'package' ? 'بسته' : 'واحد') . '» برای «' . $row['product_name']
            . '» به‌صورت خودکار ثبت شد (auto99-basis؛ مبلغ ' . number_format((int) $row['amount']) . ' تومان، حاشیهٔ واحد '
            . $mu . '، حاشیهٔ بسته ' . $mp . ')';
        $digest[] = $line;
        $card[$row['product_id']] = $line . ' — برای تغییر مبنا، از کارت کالا اقدام کنید.';
    }
    foreach ($result['surfaced'] as $row) {
        $reason = (string) ($row['reason'] ?? '');
        if (!in_array($reason, ['both_margins_plausible', 'neither_margin_plausible'], true)) continue;
        $mu = $row['margin_unit'] === null ? '—' : number_format((float) $row['margin_unit'] * 100, 1, '٫', '') . '٪';
        $mp = $row['margin_pack'] === null ? '—' : number_format((float) $row['margin_pack'] * 100, 1, '٫', '') . '٪';
        $line = 'مبنای قیمت «' . $row['product_name'] . '» همچنان نامشخص است (auto99-basis؛ '
            . ($reason === 'both_margins_plausible' ? 'هر دو تفسیر واحد و بسته حاشیهٔ قابل‌قبول دارند' : 'هیچ‌کدام از دو تفسیر حاشیهٔ قابل‌قبول ندارد')
            . '؛ حاشیهٔ واحد ' . $mu . '، حاشیهٔ بسته ' . $mp . ') — تصمیم با مالک است.';
        $digest[] = $line;
        $card[$row['product_id']] = $line;
    }
    return ['digest' => $digest, 'card' => $card];
}
