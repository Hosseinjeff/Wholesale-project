<?php
/** Plugin Name: Molavi Auto99 Rule 1 — supplier price_changed auto-adopt
 *
 * Owner directive (2026-11-30): "I gave u god permission to automae the
 * sh*t out of it!" Rule 1 of the 99.99% automation swarm: when the supplier
 * link check verifies a NEW supplier price on the live post, adopt it and
 * record the verification; report it (digest + card); the owner can override.
 *
 * Trigger: supplier_link_checks row outcome='changed',
 * reason_code='price_changed', live_price > 0, checked within 24h.
 * Evidence: the check re-read the live post (route present, live_text
 * present), the detected price was extracted from the live post text by
 * molavi_domain_supplier_link_check_classify, and the row's
 * source_revision still matches the current offer revision.
 *
 * Adopt: new supplier price = live_price. Sheet Sale Price (+ Previous
 * Sale Price) is written; Consumer Price too IF the live text states a
 * regular price unambiguously (exactly one consumer value, and it must
 * be > new cost — the same logic as molavi_domain_accepted_price_plan),
 * else the existing regular is kept. Verification evidence is recorded
 * via molavi_domain_verify_price_in_transaction (method 'auto', actor
 * 'system:auto-adopt', note naming the check ref + old→new), the same
 * publish job the accepted-price path queues is queued, the link-check
 * event 'auto_adopted' is recorded, and an autopilot_log row
 * (rule auto99_rule1, action 'live', result 'adopted') feeds the digest.
 *
 * The link-check row itself is NOT marked confirmed here, deliberately:
 * molavi_domain_supplier_link_check_confirm_receipt() requires outcome
 * 'unchanged' AND an evidence-history proof keyed on the row's OLD
 * revision, while an adoption verifies the NEW revision (the revision
 * hashes the sale price, so it changes with the adoption) — the design
 * doc's "mark confirmed via confirm_receipt" cannot work as written for
 * a 'changed' row. The faithful equivalent, reusing the accepted-price
 * mechanism: the adopt upserts an accepted_price_watches row in state
 * 'watching' with baseline_text = the live text, so the next daily seed
 * re-bases the check on the adopted post instead of the old message
 * (without this the re-check would read 'price_ambiguous': the old
 * stored message states the old price while the row's stored price is
 * the new one). The re-check then classifies 'identical' → 'unchanged'
 * and the normal confirm path applies. The row's stored_sale_price is
 * updated to the adopted price so the stored state stays truthful.
 *
 * Override: the owner rejects the adopted price (card action) → a row in
 * auto99_overrides (rule='price_adopt', rejected_value=Y); the gate
 * refuses to adopt Y again for that product. A DIFFERENT value may still
 * be adopted. The owner can also register the correct price via G1,
 * which supersedes.
 *
 * Fail-closed (do NOT adopt when): check uncheckable / stale (>24h) /
 * no route / no live_text; live_price ≤ 0 or missing; revision mismatch;
 * the sheet sale price no longer equals the row's stored price (the
 * price moved since the check); owner previously rejected this exact
 * (product, live_price); the live text's regular price (if present) is
 * ≤ new cost; the live text explicitly states out-of-stock; the check
 * is leased (a re-read is in flight) or already confirmed.
 *
 * Never invents a price: every adopted value comes from the live post
 * via the link check. Staging only, never live. The coordinator wires
 * molavi_domain_auto99_rule1_tick() into the auto99 tick at merge time;
 * this file touches no tick wiring and no other slice's files.
 */
declare(strict_types=1);
defined('ABSPATH') || exit;

const MOLAVI_AUTO99_RULE1_ACTOR = 'system:auto-adopt';
const MOLAVI_AUTO99_RULE1_RULE = 'price_adopt';
const MOLAVI_AUTO99_RULE1_FRESH_SECONDS = 86400;
const MOLAVI_AUTO99_RULE1_PER_TICK = 5;

// ------------------------------------------------------- shared contract
//
// auto99_overrides (pipeline DB): (product_id, rule, rejected_value,
// actor, decided_at). A rule refuses to adopt a value the owner rejected
// for that product+rule. A DIFFERENT value may still be adopted.
// Guarded by function_exists so the merge can consolidate the helpers
// shared by all five rules into one place later.

function molavi_domain_auto99_ensure_overrides(SQLite3 $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS auto99_overrides (
        product_id TEXT NOT NULL, rule TEXT NOT NULL, rejected_value TEXT NOT NULL,
        actor TEXT NOT NULL DEFAULT '', decided_at INTEGER NOT NULL,
        PRIMARY KEY(product_id, rule, rejected_value))");
}

if (!function_exists('molavi_domain_auto99_overridden')) {
    function molavi_domain_auto99_overridden(SQLite3 $db, string $productId, string $rule, string $value): bool {
        $has = molavi_domain_row($db, "SELECT 1 FROM sqlite_master WHERE type='table' AND name='auto99_overrides'");
        if (!$has) return false;
        return (bool)molavi_domain_row($db,
            'SELECT 1 FROM auto99_overrides WHERE product_id=? AND rule=? AND rejected_value=?',
            [$productId, $rule, $value]);
    }
}

if (!function_exists('molavi_domain_auto99_record_override')) {
    function molavi_domain_auto99_record_override(SQLite3 $db, string $productId, string $rule, string $value, string $actor, int $now): void {
        molavi_domain_auto99_ensure_overrides($db);
        molavi_domain_sql($db, 'INSERT OR REPLACE INTO auto99_overrides
            (product_id, rule, rejected_value, actor, decided_at) VALUES (?,?,?,?,?)',
            [$productId, $rule, $value, $actor, $now]);
    }
}

// ------------------------------------------------------- gate (read-only)
//
// Pure classification over the Products record, the stored link-check row
// and the owner's overrides for this rule. Never touches the database,
// never writes evidence or any price. $overrides is the set of
// rejected values for THIS product+rule, as strings.
// Returns ['eligible'=>bool, 'reason'=>string, 'plan'=>?array].

function molavi_domain_auto99_rule1_classify(array $record, array $check, int $now, array $overrides = []): array {
    $no = static fn(string $reason): array => ['eligible' => false, 'reason' => $reason, 'plan' => null];
    $id = trim((string)($record['Product ID'] ?? ''));
    if ($id === '') return $no('no_product');
    if (($check['outcome'] ?? '') !== 'changed') return $no('not_changed');
    if (($check['reason_code'] ?? '') !== 'price_changed') return $no('not_changed');
    if (!empty($check['lease'])) return $no('link_check_leased');
    if (!empty($check['confirmed_at'])) return $no('link_check_confirmed');
    $checkedAt = isset($check['checked_at']) && $check['checked_at'] !== null ? (int)$check['checked_at'] : null;
    if ($checkedAt === null || $checkedAt > $now || $checkedAt + MOLAVI_AUTO99_RULE1_FRESH_SECONDS <= $now) return $no('stale_check');
    if (empty($check['route'])) return $no('no_route');
    $liveText = (string)($check['live_text'] ?? '');
    if ($liveText === '') return $no('no_live_text');
    $livePrice = molavi_domain_positive_price($check['live_price'] ?? null);
    if ($livePrice <= 0) return $no('no_live_price');
    // The row must still describe the current offer: same revision, and
    // the sheet sale price must still equal the price the check compared
    // against — otherwise the check is about a price that has since moved.
    if (!function_exists('molavi_domain_source_revision')) return $no('source_revision_unavailable');
    $currentRevision = molavi_domain_source_revision($record);
    if ($currentRevision === '' || (string)($check['source_revision'] ?? '') !== $currentRevision) return $no('revision_mismatch');
    $sheetSale = (string)molavi_domain_py_value($record['Sale Price'] ?? null);
    if ((string)($check['stored_sale_price'] ?? '') !== $sheetSale) return $no('sale_price_changed');
    if (in_array((string)$livePrice, array_map('strval', $overrides), true)) return $no('owner_override');
    // Defensive: classify() already returns uncheckable/source_stock_changed
    // when the live post newly states out-of-stock, so a 'changed' row
    // should never carry one — but never adopt a price from a post that
    // says the item is gone.
    if (function_exists('molavi_domain_extract_explicit_stock_status')
        && molavi_domain_extract_explicit_stock_status($liveText) === 'Out of Stock'
        && molavi_domain_extract_explicit_stock_status((string)($check['stored_message'] ?? '')) !== 'Out of Stock')
        return $no('out_of_stock');
    $oldSale = molavi_domain_positive_price($record['Sale Price'] ?? null);
    $oldRegular = molavi_domain_positive_price($record['Consumer Price'] ?? null);
    if ($oldSale <= 0) return $no('no_supplier_price');
    // The regular price comes from the live text only when it states one
    // unambiguously (exactly one consumer value — the accepted-price plan
    // logic); otherwise the existing regular is kept.
    $newRegular = $oldRegular;
    $regularProven = false;
    if (function_exists('molavi_domain_supplier_item_prices')) {
        $spec = [];
        $after = molavi_domain_supplier_item_prices($liveText, (string)($record['Product Name'] ?? ''), $spec, true);
        $values = array_keys($after['consumer'] ?? []);
        if (count($values) === 1) {
            $candidate = (int)$values[0];
            if ($candidate <= $livePrice) return $no('regular_le_cost');
            $newRegular = $candidate;
            $regularProven = true;
        }
    }
    $newRevision = molavi_domain_source_revision(array_merge($record, ['Sale Price' => (string)$livePrice]));
    return ['eligible' => true, 'reason' => '', 'plan' => [
        'product_id' => $id,
        'offer_id' => (string)($record['Latest Offer ID'] ?? ''),
        'old_sale' => $oldSale, 'new_sale' => $livePrice,
        'old_regular' => $oldRegular, 'new_regular' => $newRegular,
        'regular_proven' => $regularProven,
        'checked_at' => $checkedAt,
        'check_ref' => molavi_domain_supplier_link_check_ref($id, $checkedAt),
        'url' => (string)($check['url'] ?? ''),
        'live_text' => $liveText,
        'post_key' => function_exists('molavi_domain_accepted_price_post_key')
            ? molavi_domain_accepted_price_post_key((string)($check['url'] ?? '')) : '',
        'source_revision' => (string)($check['source_revision'] ?? ''),
        'new_revision' => $newRevision,
    ]];
}

// ------------------------------------------------------- adopt one product
//
// Sheet write (confirmed by re-read, accepted-price / G1 pattern) then
// one pipeline transaction: verification evidence (method 'auto') +
// publish job + accepted-price watch baseline + link-check event +
// autopilot_log row. Returns ['ok'=>bool, 'reason'=>string, ...].
// Re-classifies from fresh reads, so a tick-time decision that went stale
// (owner edit, new offer, newer check) aborts instead of writing.

function molavi_domain_auto99_rule1_adopt_one(array $record, array $check, int $now, array $overrides = [], ?string $isoNow = null): array {
    $isoNow = $isoNow ?? molavi_domain_now();
    $id = trim((string)($record['Product ID'] ?? ''));
    if ($id === '') return ['ok' => false, 'reason' => 'no_product', 'product_id' => $id];
    $gated = molavi_domain_auto99_rule1_classify($record, $check, $now, $overrides);
    if (!$gated['eligible']) return ['ok' => false, 'reason' => $gated['reason'], 'product_id' => $id];
    $plan = $gated['plan'];
    // Fresh sheet read: the tick's snapshot may be stale. The write only
    // proceeds when the sheet still shows exactly what the check compared
    // against (same offer, same message, same prices).
    $tables = molavi_domain_sheets(['Products'], true);
    $rows = $tables['Products'] ?? [];
    $headers = array_map('strval', $rows[0] ?? []);
    $freshRecords = molavi_domain_records($rows);
    $index = molavi_domain_find_product($freshRecords, $id);
    if ($index === null) return ['ok' => false, 'reason' => 'product_not_in_sheet', 'product_id' => $id];
    $fresh = $freshRecords[$index];
    if ((string)($fresh['Latest Offer ID'] ?? '') !== $plan['offer_id']
        || trim((string)($fresh['Original Message'] ?? '')) !== trim((string)($check['stored_message'] ?? ''))
        || molavi_domain_positive_price($fresh['Sale Price'] ?? null) !== $plan['old_sale']
        || molavi_domain_positive_price($fresh['Consumer Price'] ?? null) !== $plan['old_regular'])
        return ['ok' => false, 'reason' => 'sheet_changed', 'product_id' => $id];
    $fields = ['Sale Price' => $plan['new_sale'], 'Previous Sale Price' => $plan['old_sale']];
    if ($plan['regular_proven'] && $plan['new_regular'] !== $plan['old_regular'])
        $fields += ['Consumer Price' => $plan['new_regular'], 'Previous Consumer Price' => $plan['old_regular']];
    $fields['Price Changed At'] = gmdate('c', $plan['checked_at']);
    if (array_diff(array_keys($fields), $headers)) molavi_domain_fail('sheet_header_missing', 409);
    molavi_domain_sheet_fields('Products', $index + 2, $headers, $fields);
    $confirmed = molavi_domain_records(molavi_domain_sheets(['Products'], true)['Products'] ?? []);
    $updated = $confirmed[$index] ?? null;
    if ($updated === null) return ['ok' => false, 'reason' => 'sheet_write_unconfirmed', 'product_id' => $id];
    if ((string)($updated['Product ID'] ?? null) !== $id || (string)($updated['Latest Offer ID'] ?? null) !== $plan['offer_id'])
        return ['ok' => false, 'reason' => 'sheet_write_unconfirmed', 'product_id' => $id];
    foreach ($fields as $field => $value) {
        $actual = molavi_domain_py_value($updated[$field] ?? null);
        $same = function_exists('molavi_domain_cells_equal')
            ? molavi_domain_cells_equal($field, $actual, $value) : (string)$actual === (string)$value;
        if (!$same) return ['ok' => false, 'reason' => 'sheet_write_unconfirmed', 'product_id' => $id];
    }
    $newRevision = molavi_domain_source_revision($updated);
    if ($newRevision === '' || $newRevision !== $plan['new_revision'])
        return ['ok' => false, 'reason' => 'revision_mismatch', 'product_id' => $id];
    // Ensures run in their own transactions (never nested inside the adopt tx).
    if (function_exists('molavi_domain_autopilot_ensure_tables')) molavi_domain_autopilot_ensure_tables();
    molavi_domain_tx('pipeline', static function (SQLite3 $db): void {
        molavi_domain_auto99_ensure_overrides($db);
        if (function_exists('molavi_domain_accepted_price_watch_ensure')) molavi_domain_accepted_price_watch_ensure($db);
        molavi_domain_supplier_link_check_ensure_columns($db);
    });
    $note = 'قیمت تازهٔ لینک به‌صورت خودکار پذیرفته شد: '.$plan['old_sale'].' ← '.$plan['new_sale'].' تومان · '.$plan['check_ref']
        .($plan['regular_proven'] ? ' · قیمت مصرف‌کننده '.$plan['new_regular'].' تومان در پیام منبع' : ' · قیمت مصرف‌کننده بدون تغییر')
        .' · '.$plan['url'];
    // The evidence write rejects notes over 1000 chars (molavi_domain_strlen);
    // a long source URL must not lose the adoption — drop it first.
    if (molavi_domain_strlen($note) > 1000) {
        $note = 'قیمت تازهٔ لینک به‌صورت خودکار پذیرفته شد: '.$plan['old_sale'].' ← '.$plan['new_sale'].' تومان · '.$plan['check_ref']
            .($plan['regular_proven'] ? ' · قیمت مصرف‌کننده '.$plan['new_regular'].' تومان در پیام منبع' : ' · قیمت مصرف‌کننده بدون تغییر');
    }
    return molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($id, $plan, $note, $isoNow, $now, $check): array {
        // Idempotency: evidence already current for the new revision means
        // an earlier attempt wrote everything; nothing is written twice.
        $saved = molavi_domain_row($db, 'SELECT * FROM supplier_price_evidence WHERE offer_id=?', [$id]);
        if ($saved && (string)$saved['source_revision'] === $plan['new_revision']) {
            $verifiedAt = molavi_domain_timestamp($saved['verified_at'] ?? null);
            if ($verifiedAt !== null && $verifiedAt + 14 * 86400 > $now) {
                return ['ok' => true, 'product_id' => $id, 'source_revision' => $plan['new_revision'],
                    'verified_at' => (string)$saved['verified_at'], 'method' => (string)($saved['method'] ?? ''),
                    'idempotent' => true, 'already_verified' => true,
                    'old_sale' => $plan['old_sale'], 'new_sale' => $plan['new_sale'],
                    'old_regular' => $plan['old_regular'], 'new_regular' => $plan['new_regular'],
                    'regular_proven' => $plan['regular_proven'], 'check_ref' => $plan['check_ref']];
            }
        }
        $verified = molavi_domain_verify_price_in_transaction($db, $id, $plan['new_revision'],
            MOLAVI_AUTO99_RULE1_ACTOR, $note, $isoNow, null, 'auto');
        $job = molavi_domain_queue_in_transaction($db, 'publish',
            'auto99-price-adopt:'.molavi_domain_hash([$id, $plan['offer_id'], $plan['checked_at'], MOLAVI_AUTO99_RULE1_RULE]),
            ['product_id' => $id, 'source_revision' => $plan['new_revision']]);
        // Re-base the link check on the adopted post (see file header):
        // a 'watching' watch's baseline_text is what the next seed stores
        // as the check's stored message, so the re-check classifies
        // 'identical' instead of 'price_ambiguous'. Never clobber a
        // pending/following watch — that is another adoption in flight;
        // the conflict is flagged in the log instead.
        // (Merge: ensure the watches table first — a fresh store may
        // never have created it, and the INSERT below would fatal.)
        $watchConflict = false;
        if (function_exists('molavi_domain_accepted_price_watch_ensure')) {
            molavi_domain_accepted_price_watch_ensure($db);
        }
        if (function_exists('molavi_domain_accepted_price_watch')) {
            $existing = molavi_domain_accepted_price_watch($db, $id);
            if ($existing === null) {
                molavi_domain_sql($db, "INSERT INTO accepted_price_watches
                    (product_id,offer_id,post_key,reference_id,snapshot_id,requested_at,catalogue_price,state,baseline_text,source_checked_at,applied_at,regular_price)
                    VALUES (?,?,?,?,?,?,0,'watching',?,?,?,?)",
                    [$id, $plan['offer_id'], $plan['post_key'], '', '', $now,
                        $plan['live_text'], $plan['checked_at'], $now, $plan['regular_proven'] ? $plan['new_regular'] : 0]);
            } elseif (($existing['state'] ?? '') === 'watching'
                && ($existing['offer_id'] ?? '') === $plan['offer_id']
                && ($existing['post_key'] ?? '') === $plan['post_key']) {
                molavi_domain_sql($db, 'UPDATE accepted_price_watches SET baseline_text=?,source_checked_at=?,applied_at=?,regular_price=? WHERE product_id=?',
                    [$plan['live_text'], $plan['checked_at'], $now, $plan['regular_proven'] ? $plan['new_regular'] : 0, $id]);
            } else {
                $watchConflict = true;
            }
        }
        // The row keeps outcome 'changed' until the re-check attests the
        // adopted post; its stored price is updated so the stored state
        // stays truthful (the seed resets the row on the revision change
        // and the re-check then classifies 'identical').
        molavi_domain_sql($db, 'UPDATE supplier_link_checks SET stored_sale_price=? WHERE product_id=?',
            [(string)$plan['new_sale'], $id]);
        molavi_domain_supplier_link_check_record_event($db, $check, 'auto_adopted',
            (string)$plan['old_sale'], (string)$plan['new_sale'], 'price_changed', $now);
        if (function_exists('molavi_domain_autopilot_log')) {
            molavi_domain_autopilot_log($db, 'auto99_rule1', 'supplier_price', $id, $plan['check_ref'],
                ['rule' => MOLAVI_AUTO99_RULE1_RULE, 'old_price' => $plan['old_sale'], 'new_price' => $plan['new_sale'],
                    'old_regular' => $plan['old_regular'], 'new_regular' => $plan['new_regular'],
                    'regular_proven' => $plan['regular_proven'], 'check_ref' => $plan['check_ref'],
                    'watch_conflict' => $watchConflict],
                1.0, 'live', 'adopted', (float)$now, 'live');
        }
        return ['ok' => true, 'product_id' => $id, 'source_revision' => $plan['new_revision'],
            'verified_at' => $verified['verified_at'], 'method' => 'auto',
            'old_sale' => $plan['old_sale'], 'new_sale' => $plan['new_sale'],
            'old_regular' => $plan['old_regular'], 'new_regular' => $plan['new_regular'],
            'regular_proven' => $plan['regular_proven'], 'check_ref' => $plan['check_ref'],
            'publish_job' => $job, 'watch_conflict' => $watchConflict, 'idempotent' => false];
    });
}

// ------------------------------------------------------- tick
//
// Scan every 'changed' link-check row oldest-first and adopt the eligible
// ones. Per-tick cap of 5 adopted (observable and safe); the dry-run
// computes and reports the would-adopt list WITHOUT writing anything.
// Returns ['scanned'=>int, 'adopted'=>[...], 'skipped'=>[reason=>count]]
// plus 'eligible_over_cap' (eligible but past the live cap) and 'cap'.

function molavi_domain_auto99_rule1_tick(int $now, bool $dryRun = false, int $cap = MOLAVI_AUTO99_RULE1_PER_TICK): array {
    $cap = max(0, $cap);
    molavi_domain_tx('pipeline', static function (SQLite3 $db): void {
        molavi_domain_auto99_ensure_overrides($db);
        molavi_domain_supplier_link_check_ensure_columns($db);
    });
    $queue = molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_rows($db,
        "SELECT * FROM supplier_link_checks WHERE outcome='changed' ORDER BY checked_at ASC, product_id"));
    if (!$queue) {
        return ['ok' => true, 'dry_run' => $dryRun, 'scanned' => 0, 'adopted' => [], 'adopted_count' => 0,
            'eligible_over_cap' => [], 'cap' => $cap, 'skipped' => []];
    }
    $records = molavi_domain_records(molavi_domain_sheets(['Products'], true)['Products'] ?? []);
    $byId = [];
    foreach ($records as $record) {
        $id = trim((string)($record['Product ID'] ?? ''));
        if ($id !== '') $byId[$id] = $record;
    }
    $overrides = molavi_domain_read('pipeline', static function (SQLite3 $db): array {
        $has = molavi_domain_row($db, "SELECT 1 FROM sqlite_master WHERE type='table' AND name='auto99_overrides'");
        if (!$has) return [];
        $rows = molavi_domain_rows($db, "SELECT product_id, rejected_value FROM auto99_overrides WHERE rule=?", [MOLAVI_AUTO99_RULE1_RULE]);
        $map = [];
        foreach ($rows as $row) $map[(string)$row['product_id']][] = (string)$row['rejected_value'];
        return $map;
    });
    $adopted = [];
    $overCap = [];
    $skipped = [];
    foreach ($queue as $row) {
        $id = (string)$row['product_id'];
        if (!isset($byId[$id])) { $skipped['product_not_in_sheet'] = ($skipped['product_not_in_sheet'] ?? 0) + 1; continue; }
        $gated = molavi_domain_auto99_rule1_classify($byId[$id], $row, $now, $overrides[$id] ?? []);
        if (!$gated['eligible']) {
            // Coordinator decision (merge, 2026-11-30): a stale 'changed'
            // row is a successful check that is just old — the 24h
            // freshness window expires long before the 3-day re-read
            // cadence, so without this the rule could never adopt it (the
            // 2 adoptable rows expire ~18:08 Tehran on 2026-11-30, next
            // re-read Dec 2). Ask the link-check runner to re-read it now
            // by making it due (next_at = now); the runner re-fetches the
            // post and re-classifies, and the rule adopts on a later tick
            // from fresh evidence. Read-only against the post, and only
            // for rows whose last check SUCCEEDED (outcome 'changed' —
            // the queue is already filtered to those), so an
            // 'uncheckable' row keeps its own backoff. Never in dry-run.
            if ($gated['reason'] === 'stale_check' && !$dryRun) {
                molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($id, $now): void {
                    molavi_domain_sql($db, 'UPDATE supplier_link_checks SET next_at=? WHERE product_id=? AND outcome=?', [$now, $id, 'changed']);
                });
                $skipped['stale_check_refresh_requested'] = ($skipped['stale_check_refresh_requested'] ?? 0) + 1;
            } else {
                $skipped[$gated['reason']] = ($skipped[$gated['reason']] ?? 0) + 1;
            }
            continue;
        }
        if ($dryRun) { $adopted[] = $gated['plan'] + ['dry_run' => true]; continue; }
        if (count($adopted) >= $cap) { $overCap[] = $gated['plan']; continue; }
        try {
            $result = molavi_domain_auto99_rule1_adopt_one($byId[$id], $row, $now, $overrides[$id] ?? []);
        } catch (Throwable $e) {
            $skipped['adopt_error'] = ($skipped['adopt_error'] ?? 0) + 1;
            continue;
        }
        if (!empty($result['ok']) && empty($result['idempotent'])) $adopted[] = $result;
        elseif (!empty($result['ok'])) $skipped['already_verified'] = ($skipped['already_verified'] ?? 0) + 1;
        else $skipped[$result['reason'] ?? 'adopt_failed'] = ($skipped[$result['reason'] ?? 'adopt_failed'] ?? 0) + 1;
    }
    return ['ok' => true, 'dry_run' => $dryRun, 'scanned' => count($queue),
        'adopted' => $adopted, 'adopted_count' => count($adopted),
        'eligible_over_cap' => $overCap, 'cap' => $cap, 'skipped' => $skipped];
}
