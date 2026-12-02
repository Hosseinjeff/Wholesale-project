<?php
/** Plugin Name: Molavi Native Auto99 Rule 2 — Detected-vs-Confirmed Case Resolve */
declare(strict_types=1);
defined('ABSPATH') || exit;

/**
 * Auto99 Rule 2 — detected-vs-confirmed auto-resolve (Beer 7218 pattern).
 *
 * Trigger: an AI case where detected_sale_price != confirmed_sale_price
 * (both > 0) — a re-extract detected a different price than the owner
 * confirmed.
 *
 * Evidence: the latest supplier link check verifies the DETECTED price on
 * the live post — outcome 'changed' with live_price == detected, OR
 * outcome 'unchanged' with stored_sale_price == detected. Fresh check
 * (within 24h), route present.
 *
 * Adopt: the detected price becomes the current supplier price — Products
 * sheet write (Sale Price + Previous Sale Price, confirmed by re-read),
 * supplier-price evidence (method 'auto'), publish job, and the case
 * decision recorded as resolved-adopted via the existing AI-case decision
 * write (molavi_domain_ai_decide, choice 'confirm', actor
 * 'system:auto99-rule2').
 *
 * Override: an owner rejection lives in auto99_overrides (rule
 * 'case_resolve', rejected_value = the detected price). The gate refuses
 * to adopt that exact value again for that product; a different value may
 * still be adopted.
 *
 * Fail-closed (do NOT adopt): link check missing / uncheckable / stale /
 * no route; the live price differs from BOTH detected and confirmed (a
 * third price — route to Rule 1 as a new price_changed, do not resolve the
 * case to either); detected price <= 0; owner previously rejected this
 * detected price; source post deleted (post_not_found) — cannot verify,
 * stays an owner decision (the cappuccino case).
 *
 * NOTE on "confirm check" (shared reading, set at merge 2026-11-30):
 * the design's adopt path lists confirming the link check, but
 * molavi_domain_supplier_link_check_confirm_receipt only confirms
 * 'unchanged' checks on the SAME source_revision — and adopting a new
 * price changes the revision (it is derived from the Sale Price), so
 * calling it would fail in both branches. The faithful equivalent,
 * shared with Rule 1: the adopt upserts an accepted_price_watches row
 * in state 'watching' with baseline_text = the live text, so the next
 * seed re-bases the check and the re-check classifies 'identical'
 * instead of 'price_ambiguous'; the stored sale price is updated and
 * an 'auto_adopted' event is recorded. A pending/following watch is
 * never clobbered (conflict flagged instead).
 *
 * The tick never fetches a post itself; it only reads stored link checks.
 * A product with no fresh check is skipped, never resolved.
 */

// Shared contract — auto99_overrides gate. Guarded by function_exists so
// the merge can consolidate the five rules' copies into one helper.
if (!function_exists('molavi_domain_auto99_overrides_ensure')) {
    function molavi_domain_auto99_overrides_ensure(SQLite3 $db): void {
        $db->exec("CREATE TABLE IF NOT EXISTS auto99_overrides (
            product_id TEXT NOT NULL, rule TEXT NOT NULL, rejected_value TEXT NOT NULL,
            actor TEXT NOT NULL, decided_at INTEGER NOT NULL,
            PRIMARY KEY (product_id, rule, rejected_value))");
    }
}
if (!function_exists('molavi_domain_auto99_overridden')) {
    function molavi_domain_auto99_overridden(SQLite3 $db, string $productId, string $rule, string $value): bool {
        $has = molavi_domain_row($db, "SELECT 1 FROM sqlite_master WHERE type='table' AND name='auto99_overrides'");
        if (!$has) return false;
        return molavi_domain_row($db, 'SELECT 1 FROM auto99_overrides WHERE product_id=? AND rule=? AND rejected_value=?',
            [$productId, $rule, $value]) !== null;
    }
}
if (!function_exists('molavi_domain_auto99_record_override')) {
    function molavi_domain_auto99_record_override(SQLite3 $db, string $productId, string $rule, string $value, string $actor, int $now): void {
        molavi_domain_auto99_overrides_ensure($db);
        molavi_domain_sql($db, 'INSERT OR REPLACE INTO auto99_overrides (product_id,rule,rejected_value,actor,decided_at) VALUES (?,?,?,?,?)',
            [$productId, $rule, $value, $actor, $now]);
    }
}

/**
 * Pure evidence decision for one mismatch case. No I/O.
 * Returns ['verdict'=>'resolve'|'skip', 'reason'=>string, 'check_ref'=>?string].
 * $check is a supplier_link_checks row or null. $overridden is the
 * auto99_overrides gate result for (product, 'case_resolve', detected).
 */
function molavi_domain_auto99_rule2_classify(array $case, ?array $check, int $now, bool $overridden): array {
    $productId = trim((string)($case['product_id'] ?? ''));
    $detected = molavi_domain_positive_price($case['detected_price'] ?? null);
    $confirmed = molavi_domain_positive_price($case['confirmed_sale_price'] ?? null);
    $ref = ($check !== null && isset($check['checked_at']))
        ? molavi_domain_supplier_link_check_ref($productId, (int)$check['checked_at']) : null;
    $skip = static fn(string $reason): array => ['verdict' => 'skip', 'reason' => $reason, 'check_ref' => $ref];
    if ($overridden) return $skip('owner_override');
    if ($productId === '') return $skip('no_product_id');
    if ($detected <= 0 || $confirmed <= 0 || $detected === $confirmed) return $skip('not_a_mismatch');
    if ($check === null) return $skip('no_link_check');
    if (($check['outcome'] ?? null) === 'uncheckable') return $skip('uncheckable:' . (string)($check['reason_code'] ?? 'unknown'));
    $at = (int)($check['checked_at'] ?? 0);
    if ($at <= 0 || $at > $now || $at + 86400 <= $now) return $skip('stale_check');
    if (empty($check['route'])) return $skip('no_route');
    $live = molavi_domain_positive_price($check['live_price'] ?? null);
    $stored = molavi_domain_positive_price($check['stored_sale_price'] ?? null);
    if (($check['outcome'] ?? null) === 'changed' && $live === $detected) return ['verdict' => 'resolve', 'reason' => '', 'check_ref' => $ref];
    if (($check['outcome'] ?? null) === 'unchanged' && $stored === $detected) return ['verdict' => 'resolve', 'reason' => '', 'check_ref' => $ref];
    if ($live === $confirmed || (($check['outcome'] ?? null) === 'unchanged' && $stored === $confirmed)) return $skip('live_is_confirmed');
    if ($live > 0 && $live !== $detected && $live !== $confirmed) return $skip('third_price');
    return $skip('unverifiable:' . (string)($check['outcome'] ?? '') . '/' . (string)($check['reason_code'] ?? ''));
}

/**
 * Pure adopt plan for a resolvable case. No I/O. Returns the sheet values,
 * the evidence/decision note, the AI-decision fields, and the report lines,
 * or null when the product record no longer matches the measured state
 * (the confirmed price moved since classification — fail closed).
 */
function molavi_domain_auto99_rule2_plan(array $case, ?string $checkRef, array $productRecord): ?array {
    $detected = molavi_domain_positive_price($case['detected_price'] ?? null);
    $confirmed = molavi_domain_positive_price($case['confirmed_sale_price'] ?? null);
    $current = molavi_domain_positive_price($productRecord['Sale Price'] ?? null);
    if ($detected <= 0 || $confirmed <= 0 || $detected === $confirmed || $current !== $confirmed) return null;
    $actual = molavi_domain_positive_price($case['actual_price'] ?? null);
    $packageCount = $case['package_count'] ?? null;
    $minQty = $case['min_qty'] ?? null;
    $priceRole = (string)molavi_domain_py_value($case['price_type'] ?? null);
    if (!in_array($priceRole, ['unit', 'package'], true)) $priceRole = 'unit';
    $stock = (string)molavi_domain_py_value($case['stock_status'] ?? null);
    if (!in_array($stock, ['Available', 'Out of Stock', 'Unknown'], true)) $stock = 'Unknown';
    $fields = ['sale_price' => (int)$detected, 'actual_price' => $actual > 0 ? (int)$actual : '',
        'package_count' => (is_numeric($packageCount) ? (int)$packageCount : ''),
        'min_qty' => (is_numeric($minQty) ? (int)$minQty : ''),
        'price_role' => $priceRole, 'stock_status' => $stock];
    $category = trim((string)molavi_domain_py_value($case['category'] ?? null));
    if ($category !== '' && molavi_domain_strlen($category) <= 80) $fields['category'] = $category;
    $name = (string)molavi_domain_py_value($case['product_name'] ?? null);
    $note = 'قیمت شناسایی‌شده در پیام منبع تأیید شد و جایگزین قیمت تأییدشده شد: '
        . (string)$confirmed . ' → ' . (string)$detected
        . ($checkRef !== null ? ' · ' . $checkRef : '') . ' · auto99 rule2 case-resolve';
    return [
        'sheet_fields' => ['Sale Price' => (string)$detected, 'Previous Sale Price' => (string)$confirmed],
        'decision_fields' => $fields,
        'note' => $note,
        'report' => ($name !== '' ? $name . ': ' : '') . 'قیمت شناسایی‌شده در پیام منبع تأیید شد و جایگزین قیمت تأییدشده شد: '
            . (string)$confirmed . ' → ' . (string)$detected . ($checkRef !== null ? ' · ' . $checkRef : ''),
        'card_line' => 'قیمت شناسایی‌شده در پیام منبع تأیید شد و جایگزین قیمت تأییدشده شد: '
            . (string)$confirmed . ' → ' . (string)$detected,
    ];
}

/**
 * Execute one adoption. Runs under the 'publication' lock (serialised with
 * manual confirms). Order is deliberate: sheet write first (confirmed by
 * re-read), then evidence + publish job, then the case decision LAST — so
 * a failure mid-way leaves the price adopted with evidence (the case
 * stays open but the trigger dissolves, since confirmed == detected),
 * never a decided case whose price was not adopted.
 * Returns the adopted entry (decision_id null + decision_error when the
 * decision write itself failed after a successful adoption).
 */
function molavi_domain_auto99_rule2_adopt(array $case, array $check, int $now): array {
    $productId = trim((string)($case['product_id'] ?? ''));
    $detected = molavi_domain_positive_price($case['detected_price'] ?? null);
    $confirmed = molavi_domain_positive_price($case['confirmed_sale_price'] ?? null);
    $checkRef = isset($check['checked_at'])
        ? molavi_domain_supplier_link_check_ref($productId, (int)$check['checked_at']) : null;
    return molavi_domain_lock('publication', static function () use ($case, $check, $now, $productId, $detected, $confirmed, $checkRef): array {
        $tables = molavi_domain_sheets(['Products'], true);
        $rows = molavi_domain_records($tables['Products'] ?? []);
        $index = molavi_domain_find_product($rows, $productId);
        if ($index === null) molavi_domain_fail('product_not_found', 404);
        $record = $rows[$index];
        $plan = molavi_domain_auto99_rule2_plan($case, $checkRef, $record);
        if ($plan === null) molavi_domain_fail('confirmed_price_moved', 409);
        $headers = array_map('strval', $tables['Products'][0] ?? []);
        $values = $plan['sheet_fields'] + ['Price Changed At' => gmdate('c', $now)];
        molavi_domain_sheet_fields('Products', $index + 2, $headers, $values);
        $fresh = molavi_domain_records(molavi_domain_sheets(['Products'], true)['Products'] ?? []);
        $updated = $fresh[$index] ?? null;
        if ($updated === null) molavi_domain_fail('sheet_write_unconfirmed', 503);
        foreach ($values as $field => $value) {
            $actual = (string)molavi_domain_py_value($updated[$field] ?? null);
            $same = function_exists('molavi_domain_cells_equal')
                ? molavi_domain_cells_equal($field, $actual, $value) : $actual === $value;
            if (!$same) molavi_domain_fail('sheet_write_unconfirmed', 503);
        }
        $revision = molavi_domain_source_revision($updated);
        if ($revision === '') molavi_domain_fail('price_source_missing', 400);
        $nowIso = gmdate('c', $now);
        // Watch inputs for the shared re-base (see file header): the
        // offer is the product's Latest Offer ID (what the seed matches
        // on), falling back to the check row's offer and then the case's.
        // regular_price is 0 — Rule 2 adopts a supplier price only and
        // does not re-prove a regular price.
        $watchOfferId = (string)($record['Latest Offer ID'] ?? '');
        if ($watchOfferId === '') $watchOfferId = (string)($check['offer_id'] ?? '');
        if ($watchOfferId === '') $watchOfferId = (string)($case['offer_id'] ?? '');
        $watchPostKey = function_exists('molavi_domain_accepted_price_post_key')
            ? molavi_domain_accepted_price_post_key((string)($check['url'] ?? '')) : '';
        $watchLiveText = (string)($check['live_text'] ?? '');
        $watchCheckedAt = (int)($check['checked_at'] ?? 0);
        $verified = molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($productId, $revision, $plan, $nowIso, $check, $now, $detected, $confirmed, $watchOfferId, $watchPostKey, $watchLiveText, $watchCheckedAt): array {
            $verified = molavi_domain_verify_price_in_transaction($db, $productId, $revision,
                'system:auto99-rule2', $plan['note'], $nowIso, null, 'auto', null);
            $receipt = hash('sha256', $revision . '|' . $verified['verified_at']);
            $job = molavi_domain_queue_in_transaction($db, 'publish',
                'auto99-case-resolve:' . $productId . ':' . $receipt,
                ['product_id' => $productId, 'source_revision' => $revision]);
            // Re-base the link check on the adopted post (shared reading
            // with Rule 1 — see file header). Never clobber a
            // pending/following watch; flag the conflict instead.
            // (Merge: ensure the watches table first — a fresh store may
            // never have created it, and the INSERT below would fatal.)
            $watchConflict = false;
            if (function_exists('molavi_domain_accepted_price_watch_ensure')) {
                molavi_domain_accepted_price_watch_ensure($db);
            }
            if (function_exists('molavi_domain_accepted_price_watch')) {
                $existing = molavi_domain_accepted_price_watch($db, $productId);
                if ($existing === null) {
                    molavi_domain_sql($db, "INSERT INTO accepted_price_watches
                        (product_id,offer_id,post_key,reference_id,snapshot_id,requested_at,catalogue_price,state,baseline_text,source_checked_at,applied_at,regular_price)
                        VALUES (?,?,?,?,?,?,0,'watching',?,?,?,?)",
                        [$productId, $watchOfferId, $watchPostKey, '', '', $now,
                            $watchLiveText, $watchCheckedAt, $now, 0]);
                } elseif (($existing['state'] ?? '') === 'watching'
                    && ($existing['offer_id'] ?? '') === $watchOfferId
                    && ($existing['post_key'] ?? '') === $watchPostKey) {
                    molavi_domain_sql($db, 'UPDATE accepted_price_watches SET baseline_text=?,source_checked_at=?,applied_at=?,regular_price=? WHERE product_id=?',
                        [$watchLiveText, $watchCheckedAt, $now, 0, $productId]);
                } else {
                    $watchConflict = true;
                }
            }
            molavi_domain_sql($db, 'UPDATE supplier_link_checks SET stored_sale_price=? WHERE product_id=?',
                [(string)$detected, $productId]);
            molavi_domain_supplier_link_check_record_event($db, $check, 'auto_adopted',
                (string)$confirmed, (string)$detected, 'price_changed', $now);
            return ['verified_at' => $verified['verified_at'], 'publish_job' => $job, 'watch_conflict' => $watchConflict];
        });
        $entry = [
            'product_id' => $productId,
            'product_name' => (string)molavi_domain_py_value($case['product_name'] ?? null),
            'case_id' => (string)($case['case_id'] ?? ''),
            'offer_id' => (string)($case['offer_id'] ?? ''),
            'old_price' => (int)$confirmed, 'new_price' => (int)$detected,
            'check_ref' => $checkRef, 'verified_at' => $verified['verified_at'],
            'publish_job' => $verified['publish_job'],
            'report' => $plan['report'], 'card_line' => $plan['card_line'],
            'watch_conflict' => $verified['watch_conflict'] ?? false,
            'decision_id' => null, 'decision_error' => null,
        ];
        try {
            $latest = molavi_domain_ai_decision_history($entry['case_id'], 1)[0] ?? null;
            $decision = molavi_domain_ai_decide([
                'case_id' => $entry['case_id'], 'offer_id' => $entry['offer_id'],
                'signature' => (string)($case['signature'] ?? ''), 'choice' => 'confirm',
                'fields' => $plan['decision_fields'], 'actor_id' => 'system:auto99-rule2',
                'note' => $plan['note'], 'expected_decision_id' => $latest['decision_id'] ?? null,
            ]);
            $entry['decision_id'] = $decision['decision_id'];
        } catch (Throwable $e) {
            // Price + evidence + publish job are already durable; the case
            // stays open but the trigger dissolves (confirmed == detected),
            // so the owner can still confirm/dismiss it by hand. Never
            // let a decision-write failure masquerade as a non-adoption.
            $entry['decision_error'] = $e->getMessage();
        }
        return $entry;
    });
}

function molavi_domain_auto99_rule2_tick(int $now, bool $dryRun = false, int $cap = 5): array {
    $cap = max(0, (int)$cap);
    $tables = molavi_domain_sheets(['Offers', 'Products'], true);
    $cases = molavi_domain_ai_review_cases($tables, null, false, PHP_INT_MAX);
    [$checks, $overrides] = molavi_domain_read('pipeline', static function (SQLite3 $db) use ($dryRun): array {
        if (!$dryRun) molavi_domain_auto99_overrides_ensure($db);
        $checks = array_column(
            molavi_domain_rows($db, 'SELECT * FROM supplier_link_checks'), null, 'product_id');
        $has = molavi_domain_row($db, "SELECT 1 FROM sqlite_master WHERE type='table' AND name='auto99_overrides'");
        $overrides = $has ? molavi_domain_rows($db, "SELECT * FROM auto99_overrides WHERE rule='case_resolve'") : [];
        return [$checks, $overrides];
    });
    $overridden = [];
    foreach ($overrides as $o) $overridden[(string)($o['product_id'] ?? '') . '|' . (string)($o['rejected_value'] ?? '')] = true;
    $scanned = 0; $adopted = []; $skipped = []; $seen = []; $adoptCount = 0;
    $bump = static function (string $reason) use (&$skipped): void {
        $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
    };
    foreach ($cases as $case) {
        $detected = molavi_domain_positive_price($case['detected_price'] ?? null);
        $confirmed = molavi_domain_positive_price($case['confirmed_sale_price'] ?? null);
        if ($detected <= 0 || $confirmed <= 0 || $detected === $confirmed) continue;
        $scanned++;
        $productId = trim((string)($case['product_id'] ?? ''));
        if ($productId !== '' && isset($seen[$productId])) { $bump('superseded_case'); continue; }
        if ($productId !== '') $seen[$productId] = true;
        $check = ($productId !== '' && isset($checks[$productId])) ? $checks[$productId] : null;
        $isOverridden = $productId !== '' && isset($overridden[$productId . '|' . (string)$detected]);
        $decision = molavi_domain_auto99_rule2_classify($case, $check, $now, $isOverridden);
        if ($decision['verdict'] !== 'resolve') { $bump($decision['reason']); continue; }
        if ($adoptCount >= $cap) { $bump('cap_reached'); continue; }
        if ($dryRun) {
            $productRows = molavi_domain_records($tables['Products'] ?? []);
            $index = $productId === '' ? null : molavi_domain_find_product($productRows, $productId);
            $plan = ($index === null) ? null
                : molavi_domain_auto99_rule2_plan($case, $decision['check_ref'], $productRows[$index]);
            if ($plan === null) { $bump('confirmed_price_moved'); continue; }
            $adopted[] = [
                'product_id' => $productId,
                'product_name' => (string)molavi_domain_py_value($case['product_name'] ?? null),
                'case_id' => (string)($case['case_id'] ?? ''), 'offer_id' => (string)($case['offer_id'] ?? ''),
                'old_price' => (int)$confirmed, 'new_price' => (int)$detected,
                'check_ref' => $decision['check_ref'], 'dry_run' => true,
                'report' => $plan['report'], 'card_line' => $plan['card_line'],
            ];
            $adoptCount++;
            continue;
        }
        try {
            $adopted[] = molavi_domain_auto99_rule2_adopt($case, $check, $now);
            $adoptCount++;
        } catch (Throwable $e) {
            $bump('adopt_failed');
        }
    }
    return ['scanned' => $scanned, 'adopted' => $adopted, 'skipped' => $skipped];
}
