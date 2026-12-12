<?php
/**
 * auto99 Rule 6 — market-search starvation fixes.
 *
 * Probe 2026-11-30 ~17:43: 25/25 budget used every day Nov 21-30, but 64
 * queued rows (priority -1, seeded Nov 25) were NEVER searched; 8 products
 * with expired regular prices never seeded a search; 18 ready lookups
 * (~35 quotes) matched no current product row; 5 of 17 quoted products
 * already scored quotes_stale because re-check budget went to no_match
 * retries first.
 *
 * Fix 1 — priority -1 starvation: (a) once 40/50 of the day is spent, the
 *   remaining 10 searches are reserved for first-time searches (never
 *   checked); (b) a -1 row overdue >= 5 days orders as priority
 *   0. An owner-forced row (priority >= 1) still beats the reserve, and
 *   an empty reserve falls through to normal ordering (no waste).
 *   Daily price-check 2026-12-03: the reserve used to cover priority -1
 *   rows only, but seeded rows carry priority 0 (schema DEFAULT 0), so
 *   the 42 queued rows were never reserve-eligible — it now covers ANY
 *   never-checked row (checked_at IS NULL).
 * Fix 2 — expired regular prices seed a search: molavi_domain_market_records
 *   with $now also returns products whose regular price is present but its
 *   evidence state is 'expired' (same seed path as missing-price). A
 *   current price never seeds; an assortment never seeds; 'unverified'
 *   (no deadline ever proven) is not expired.
 * Fix 3 — identity-drift orphans: a ready lookup whose key matches no
 *   current product resolves by the same terms+sizes as exactly one
 *   current product (pack narrows a tie) and is re-keyed to it; ambiguous
 *   or unmatched orphans stay orphaned (fail-closed, G-R4-1 style).
 * Fix 4 — stale quotes refresh first: at equal (effective) priority the
 *   runner orders ready re-checks before no_match retries.
 *   Daily price-check 2026-12-03: never-searched rows (queued) now run
 *   BEFORE ready re-checks — the old ready-first order spent the 50/day
 *   Basalam budget on re-checks while 42 first-time searches waited
 *   (audit §6). Order is now queued, then ready, then no_match.
 *
 * Negative control: on the pre-fix base e10a7cd the Rule 6 functions do
 * not exist, so the FIRST check below FAILS — and the runner checks fail
 * too (the old ORDER BY priority DESC, next_at picks the priority-0 /
 * earliest-next_at row first). Run against a pristine e10a7cd checkout:
 * the harness exits 1 at the function_exists gate.
 */
declare(strict_types=1);
define('MOLAVI_STATE_ROOT', sys_get_temp_dir().'/molavi-auto99-rule6-'.bin2hex(random_bytes(5)));
define('MOLAVI_REFERENCE_OWNER_IDS', [7]);
define('ABSPATH', MOLAVI_STATE_ROOT.'/wp/');
function add_action(...$args) {}
function add_filter(...$args) {}
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['cache'][$key] = $value; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function add_option($key, $value, ...$args) { if (isset($GLOBALS['options'][$key])) return false; $GLOBALS['options'][$key] = $value; return true; }
function update_option($key, $value, $autoload = false) { $GLOBALS['options'][$key] = $value; }
function wp_http_validate_url($url) { return $url; }
function molavi_domain_sheets($names, $fresh = false) { $GLOBALS['reads']++; return $GLOBALS['sheets']; }
function molavi_domain_ai_review_cases(...$args) { return [['offer_id' => 'pending-offer']]; }
$GLOBALS['reads'] = 0;

$root = __DIR__.'/../shop-wp/molavi-shop/runtime-host/';
foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-reference-parser', 'domain-reference-scheduler',
          'domain-reference-store', 'domain-publisher', 'domain-products', 'domain-market-basalam',
          'domain-market-prices', 'domain-market-sources', 'domain-reference-matches',
          'domain-sale-offers', 'domain-regular-price-sync'] as $module) require $root.'molavi-'.$module.'.php';

$passed = 0;
function check_rule6(bool $condition, string $label): void {
    global $passed;
    if (!$condition) throw new RuntimeException('FAIL '.$label);
    $passed++;
    echo 'PASS '.$label."\n";
}

// Negative control: the Rule 6 functions must exist. On pre-fix e10a7cd they do not.
check_rule6(function_exists('molavi_domain_auto99_market_resolve_orphan')
    && function_exists('molavi_domain_auto99_market_resolve_orphans')
    && function_exists('molavi_domain_auto99_market_expired_price')
    && defined('MOLAVI_AUTO99_MARKET_FIRST_SEARCH_RESERVE')
    && defined('MOLAVI_AUTO99_MARKET_FIRST_SEARCH_OVERDUE_SECONDS'),
    'rule 6 functions and constants exist (negative control: fails on pre-fix e10a7cd)');
check_rule6(MOLAVI_AUTO99_MARKET_FIRST_SEARCH_RESERVE === 10
    && MOLAVI_AUTO99_MARKET_FIRST_SEARCH_OVERDUE_SECONDS === 432000,
    'reserve is 10 of 50 per day and promotion overdue is 5 days');

$now = time();
$oldStamp = gmdate('Y-m-d\TH:i:s+00:00', $now - 20 * 86400);
$freshStamp = gmdate('Y-m-d\TH:i:s+00:00', $now - 86400);

// The state store must exist before any molavi_domain_read (the evidence
// judgement reads the reference store + the sync ledger + link checks).
foreach (['reference', 'pipeline'] as $store) { $db = new SQLite3(molavi_state_root().'/'.$store.'.sqlite3'); $db->close(); }

// ---------- Fix 2: expired regular prices seed a search ----------
$expiredRow = ['Product Name' => 'رب شیشه چین چین ۸۰۰ گرم', 'Brand' => 'چین چین', 'Variation Type' => '',
    'Weight' => '۸۰۰ گرم', 'Volume' => '', 'Package Count' => '', 'Latest Offer ID' => 'exp-offer',
    'Consumer Price' => '100000', 'Actual Price' => '', 'Product ID' => 'exp-1', 'Sale Price' => '50000'];
$currentRow = ['Product Name' => 'رب خوشاب ۸۰۰ گرم', 'Brand' => 'خوشاب', 'Variation Type' => '',
    'Weight' => '۸۰۰ گرم', 'Volume' => '', 'Package Count' => '', 'Latest Offer ID' => 'cur-offer',
    'Consumer Price' => '120000', 'Actual Price' => '', 'Product ID' => 'cur-1', 'Sale Price' => '60000'];
$missingRow = ['Product Name' => 'چای بهاران ارل گری ۵۰۰ گرم', 'Brand' => 'بهاران', 'Variation Type' => 'ارل گری',
    'Weight' => '۵۰۰ گرم', 'Volume' => '', 'Package Count' => '', 'Latest Offer ID' => 'mis-offer',
    'Consumer Price' => '', 'Actual Price' => '', 'Product ID' => 'mis-1', 'Sale Price' => '40000'];
$assortRow = ['Product Name' => 'کیکس مکس شیشه در 6 طعم', 'Brand' => 'کیکس مکس', 'Variation Type' => '',
    'Weight' => '', 'Volume' => '', 'Package Count' => '', 'Latest Offer ID' => 'asr-offer',
    'Consumer Price' => '90000', 'Actual Price' => '', 'Product ID' => 'asr-1', 'Sale Price' => '45000'];
$headers = array_keys($expiredRow);
$offerHeaders = ['Offer ID', 'Product Name', 'Consumer Price', 'Actual Price', 'Message Timestamp',
    'Source Timestamp Basis', 'Source Post Updated At', 'Owner Decision ID', 'Owner Decision At'];
$GLOBALS['sheets'] = ['Products' => [$headers, array_values($expiredRow), array_values($currentRow),
        array_values($missingRow), array_values($assortRow)],
    'Offers' => [$offerHeaders,
        ['exp-offer', 'رب شیشه چین چین ۸۰۰ گرم', '100000', '', $oldStamp, 'supplier_channel_update', $oldStamp, '', ''],
        ['cur-offer', 'رب خوشاب ۸۰۰ گرم', '120000', '', $freshStamp, 'supplier_channel_update', $freshStamp, '', ''],
        ['mis-offer', 'چای بهاران ارل گری ۵۰۰ گرم', '', '', $oldStamp, 'supplier_channel_update', $oldStamp, '', ''],
        ['asr-offer', 'کیکس مکس شیشه در 6 طعم', '90000', '', $oldStamp, 'supplier_channel_update', $oldStamp, '', '']]];
$tables = $GLOBALS['sheets'];
$offersById = ['exp-offer' => ['Offer ID' => 'exp-offer', 'Consumer Price' => '100000', 'Actual Price' => '',
    'Message Timestamp' => $oldStamp, 'Source Timestamp Basis' => 'supplier_channel_update',
    'Source Post Updated At' => $oldStamp, 'Owner Decision ID' => '', 'Owner Decision At' => ''],
    'cur-offer' => ['Offer ID' => 'cur-offer', 'Consumer Price' => '120000', 'Actual Price' => '',
    'Message Timestamp' => $freshStamp, 'Source Timestamp Basis' => 'supplier_channel_update',
    'Source Post Updated At' => $freshStamp, 'Owner Decision ID' => '', 'Owner Decision At' => '']];

check_rule6(molavi_domain_auto99_market_expired_price($expiredRow, $offersById['exp-offer'], $now) === true,
    'a 20-day-old regular price (14-day clock) is expired');
check_rule6(molavi_domain_auto99_market_expired_price($currentRow, $offersById['cur-offer'], $now) === false,
    'a 1-day-old regular price is not expired');
check_rule6(molavi_domain_auto99_market_expired_price($missingRow, [], $now) === false,
    'a missing regular price is not expired (it is missing, not expired)');

$legacy = molavi_domain_market_records($tables);
check_rule6(isset($legacy['mis-offer']) && !isset($legacy['exp-offer']) && !isset($legacy['cur-offer']),
    'without $now, records() is unchanged: missing only, expired not seeded (backward compat)');
$withNow = molavi_domain_market_records($tables, $now);
check_rule6(isset($withNow['mis-offer']) && isset($withNow['exp-offer']) && !isset($withNow['cur-offer']),
    'with $now, records() seeds the expired-price product and still excludes the current-price one');
check_rule6(isset($withNow['asr-offer']),
    'records() still lists the assortment identity (the seed, not records, excludes assortments)');

// End-to-end through the seed: expired + missing get lookup rows, current + assortment do not.
molavi_domain_market_seed($withNow, $now);
$seeded = molavi_domain_read('reference', static fn(SQLite3 $db) =>
    array_column(molavi_domain_rows($db, 'SELECT lookup_key FROM market_price_lookups WHERE active=1'), 'lookup_key'));
$expKey = molavi_domain_hash(molavi_domain_market_identity($expiredRow));
$misKey = molavi_domain_hash(molavi_domain_market_identity($missingRow));
$curKey = molavi_domain_hash(molavi_domain_market_identity($currentRow));
$asrKey = molavi_domain_hash(molavi_domain_market_identity($assortRow));
check_rule6(in_array($expKey, $seeded, true) && in_array($misKey, $seeded, true),
    'seed writes lookup rows for the expired-price and missing-price products');
check_rule6(!in_array($curKey, $seeded, true) && !in_array($asrKey, $seeded, true),
    'seed writes no lookup row for the current-price product or the assortment');

// ---------- Fix 3: orphan resolver (pure) ----------
$teaRecord = ['Product Name' => 'چای بهاران ارل گری ۵۰۰ گرم، ۲۴ عددی', 'Brand' => 'بهاران',
    'Variation Type' => 'ارل گری', 'Weight' => '۵۰۰ گرم'];
$teaIdentity = molavi_domain_market_identity($teaRecord);
$teaKey = molavi_domain_hash($teaIdentity);
$coffeeRecord = ['Product Name' => 'قهوه بلک تیمز ۴۰ عددی', 'Brand' => 'تیمز', 'Variation Type' => '', 'Weight' => ''];
$coffeeIdentity = molavi_domain_market_identity($coffeeRecord);
$coffeeKey = molavi_domain_hash($coffeeIdentity);
$current = [$teaKey => $teaIdentity, $coffeeKey => $coffeeIdentity];

// Pack drift: the orphan was seeded when the pack was 36; the product now says 24.
$orphanPack36 = array_replace($teaIdentity, ['pack_count' => 36]);
check_rule6(molavi_domain_auto99_market_resolve_orphan($orphanPack36, $current) === $teaKey,
    'an orphan whose terms+sizes match exactly one product resolves to it despite pack drift');
$orphanNoMatch = ['terms' => ['زعفران', 'قائنات'], 'sizes' => [], 'assortment' => false];
check_rule6(molavi_domain_auto99_market_resolve_orphan($orphanNoMatch, $current) === null,
    'an orphan matching no product stays orphaned');
// Ambiguity: two products share terms+sizes, differing only in pack.
$tea12Record = ['Product Name' => 'چای بهاران ارل گری ۵۰۰ گرم، ۱۲ عددی', 'Brand' => 'بهاران',
    'Variation Type' => 'ارل گری', 'Weight' => '۵۰۰ گرم'];
$tea12Identity = molavi_domain_market_identity($tea12Record);
$tea12Key = molavi_domain_hash($tea12Identity);
$ambiguousCurrent = [$teaKey => $teaIdentity, $tea12Key => $tea12Identity];
$orphanNoPack = $teaIdentity;
unset($orphanNoPack['pack_count']);
check_rule6(molavi_domain_auto99_market_resolve_orphan($orphanNoPack, $ambiguousCurrent) === null,
    'an orphan matching two products with no pack to break the tie stays orphaned');
check_rule6(molavi_domain_auto99_market_resolve_orphan(array_replace($teaIdentity, ['pack_count' => 12]), $ambiguousCurrent) === $tea12Key,
    'the pack breaks the tie: a 12-pack orphan resolves to the 12-pack product, not the 24-pack one');
check_rule6(molavi_domain_auto99_market_resolve_orphan($orphanPack36, $ambiguousCurrent) === null,
    'a 36-pack orphan matching two products with packs 24 and 12 stays orphaned (no pack match)');

// ---------- Fix 3: re-key pass over the reference store ----------
// Products sheet for the re-key pass: the tea product (pack 24) only.
$teaRow = array_merge($teaRecord, ['Volume' => '', 'Package Count' => '', 'Latest Offer ID' => 'tea-offer',
    'Consumer Price' => '', 'Actual Price' => '', 'Product ID' => 'tea-1', 'Sale Price' => '1500000']);
$rkHeaders = array_keys($teaRow);
$GLOBALS['sheets'] = ['Products' => [$rkHeaders, array_values($teaRow)],
    'Offers' => [['Offer ID', 'Product Name'], ['tea-offer', 'چای بهاران ارل گری ۵۰۰ گرم، ۲۴ عددی']]];
$quote = ['title' => 'چای ارل گری بهاران ۵۰۰ گرم', 'url' => 'https://basalam.com/p/111',
    'merchant' => 'basalam.com', 'regular_unit_price' => 78000, 'unit_price' => 70000, 'pack_count' => 36];
$orphanKey = molavi_domain_hash($orphanPack36);
molavi_domain_tx('reference', static function (SQLite3 $db) use ($orphanKey, $orphanPack36, $quote, $now): void {
    molavi_domain_sql($db, "INSERT INTO market_price_lookups(lookup_key,identity_json,state,next_at,checked_at,candidates_json)
        VALUES(?,?,'ready',?,?,?)",
        [$orphanKey, molavi_domain_json($orphanPack36), $now, $now - 3600, molavi_domain_json([$quote])]);
});
$rekey = molavi_domain_auto99_market_resolve_orphans($GLOBALS['sheets'], $now);
check_rule6($rekey['scanned'] === 1 && ($rekey['resolved'][$orphanKey] ?? '') === $teaKey && $rekey['orphaned'] === 0,
    'the re-key pass resolves the pack-drifted orphan to the current tea product');
$rekeyed = molavi_domain_read('reference', static fn(SQLite3 $db) =>
    molavi_domain_row($db, 'SELECT * FROM market_price_lookups WHERE lookup_key=?', [$teaKey]));
check_rule6($rekeyed !== null && ($rekeyed['state'] ?? '') === 'ready'
    && count(molavi_domain_decode($rekeyed['candidates_json'] ?? '[]', [])) === 1
    && molavi_domain_decode($rekeyed['identity_json'] ?? '', null) == $teaIdentity,
    'the re-keyed row keeps its quote and now carries the current identity');
$again = molavi_domain_auto99_market_resolve_orphans($GLOBALS['sheets'], $now);
check_rule6($again['scanned'] === 0 && $again['resolved'] === [],
    'a second re-key pass finds nothing left to resolve (idempotent)');

// An unmatched orphan stays orphaned.
$unmatchedKey = molavi_domain_hash($orphanNoMatch);
molavi_domain_tx('reference', static function (SQLite3 $db) use ($unmatchedKey, $orphanNoMatch, $quote, $now): void {
    molavi_domain_sql($db, "INSERT INTO market_price_lookups(lookup_key,identity_json,state,next_at,checked_at,candidates_json)
        VALUES(?,?,'ready',?,?,?)",
        [$unmatchedKey, molavi_domain_json($orphanNoMatch), $now, $now - 3600, molavi_domain_json([$quote])]);
});
$still = molavi_domain_auto99_market_resolve_orphans($GLOBALS['sheets'], $now);
check_rule6($still['scanned'] === 1 && $still['orphaned'] === 1 && $still['resolved'] === [],
    'an unmatched orphan stays orphaned after the re-key pass');

// ---------- Fixes 1 + 4: the runner picks the right row ----------
$noQuotes = static fn(array $identity, ?string $pinned): array => [];
function seed_lookup_row(array $identity, string $state, int $priority, int $nextAt, ?int $checkedAt, array $quotes = []): void {
    molavi_domain_tx('reference', static function (SQLite3 $db) use ($identity, $state, $priority, $nextAt, $checkedAt, $quotes): void {
        molavi_domain_sql($db, "INSERT INTO market_price_lookups(lookup_key,identity_json,state,next_at,checked_at,candidates_json,priority)
            VALUES(?,?,?,?,?,?,?) ON CONFLICT(lookup_key) DO UPDATE SET state=excluded.state,next_at=excluded.next_at,
            checked_at=excluded.checked_at,candidates_json=excluded.candidates_json,priority=excluded.priority",
            [molavi_domain_hash($identity), molavi_domain_json($identity), $state, $nextAt, $checkedAt,
                molavi_domain_json($quotes), $priority]);
    });
}
function reset_runner_state(int $used, int $now): void {
    $day = gmdate('Y-m-d', $now);
    molavi_domain_tx('reference', static function (SQLite3 $db) use ($day, $used): void {
        molavi_domain_sql($db, 'DELETE FROM market_price_lookups');
        molavi_domain_sql($db, 'DELETE FROM market_price_budget');
        molavi_domain_sql($db, 'INSERT INTO market_price_budget VALUES(?,?)', [$day, $used]);
    });
}
function picked_key(string $key, int $now): bool {
    // The pick signal is attempted_at, not checked_at: slice 2a preserves
    // a re-checked row's stored quotes AND its old checked_at (the quotes
    // were not re-verified), so a picked ready row no longer advances
    // checked_at. attempted_at is set at pick time and never rewritten by
    // the run's final UPDATE, so it proves the pick in both cases.
    $row = molavi_domain_read('reference', static fn(SQLite3 $db) => molavi_domain_row($db,
        'SELECT attempted_at FROM market_price_lookups WHERE lookup_key=?', [$key]));
    return $row !== null && (int)($row['attempted_at'] ?? 0) === $now;
}

// Fix 1(a) reserve: 40/50 spent, a due priority-0 ready row and a never-checked -1 row.
// Old code picks the priority-0 row; the reserve must pick the -1 row.
reset_runner_state(40, $now);
$readyIdn = $teaIdentity;
$queuedIdn = $coffeeIdentity;
seed_lookup_row($readyIdn, 'ready', 0, $now - 3600, $now - 90000, [$quote]);
seed_lookup_row($queuedIdn, 'queued', -1, $now - 5 * 86400, null);
molavi_domain_market_run($now, $noQuotes);
check_rule6(picked_key(molavi_domain_hash($queuedIdn), $now) && !picked_key(molavi_domain_hash($readyIdn), $now),
    'fix 1(a): in the reserve window (40/50 spent) the never-checked -1 row is picked over a due priority-0 row');

// Fix 1(b) promotion: 0/50 spent, a -1 row overdue 6 days vs a due priority-0 no_match row.
// Old code picks priority 0; the promoted -1 row must win.
reset_runner_state(0, $now);
seed_lookup_row($readyIdn, 'no_match', 0, $now - 3600, $now - 8 * 86400);
seed_lookup_row($queuedIdn, 'queued', -1, $now - 6 * 86400, null);
molavi_domain_market_run($now, $noQuotes);
check_rule6(picked_key(molavi_domain_hash($queuedIdn), $now) && !picked_key(molavi_domain_hash($readyIdn), $now),
    'fix 1(b): a -1 row overdue 6 days is promoted and picked over a due priority-0 no_match row');

// A -1 row overdue only 4 days is NOT promoted: the priority-0 row wins (promotion threshold is 5 days).
reset_runner_state(0, $now);
seed_lookup_row($readyIdn, 'no_match', 0, $now - 3600, $now - 8 * 86400);
seed_lookup_row($queuedIdn, 'queued', -1, $now - 4 * 86400, null);
molavi_domain_market_run($now, $noQuotes);
check_rule6(picked_key(molavi_domain_hash($readyIdn), $now) && !picked_key(molavi_domain_hash($queuedIdn), $now),
    'a -1 row overdue only 4 days is not promoted (threshold is 5 days)');

// Fix 4: same priority, the ready re-check (fresh quotes) runs BEFORE the no_match retry
// even when the no_match row came due earlier. Old code orders by next_at and picks no_match.
reset_runner_state(0, $now);
seed_lookup_row($readyIdn, 'ready', 0, $now - 3600, $now - 90000, [$quote]);
seed_lookup_row($queuedIdn, 'no_match', 0, $now - 7200, $now - 8 * 86400);
molavi_domain_market_run($now, $noQuotes);
check_rule6(picked_key(molavi_domain_hash($readyIdn), $now) && !picked_key(molavi_domain_hash($queuedIdn), $now),
    'fix 4: a ready re-check is picked before an earlier-due no_match retry at the same priority');

// No waste: with no -1 row due, the reserve window still spends the budget on a priority-0 row.
reset_runner_state(45, $now);
seed_lookup_row($readyIdn, 'ready', 0, $now - 3600, $now - 90000, [$quote]);
molavi_domain_market_run($now, $noQuotes);
check_rule6(picked_key(molavi_domain_hash($readyIdn), $now),
    'an empty reserve falls through: a priority-0 row still runs at 45/50 spent');

// Owner-forced beats the reserve: a priority-1 row due in the reserve window wins over a -1 row.
reset_runner_state(40, $now);
seed_lookup_row($readyIdn, 'queued', 1, $now - 3600, $now - 90000);
seed_lookup_row($queuedIdn, 'queued', -1, $now - 5 * 86400, null);
molavi_domain_market_run($now, $noQuotes);
check_rule6(picked_key(molavi_domain_hash($readyIdn), $now) && !picked_key(molavi_domain_hash($queuedIdn), $now),
    'an owner-forced priority-1 row beats the first-search reserve');

// Budget accounting: a searched row consumes one of the 50; the reserve window opens at 40.
$used = molavi_domain_read('reference', static function (SQLite3 $db) use ($now): int {
    $day = gmdate('Y-m-d', $now);
    return (int)(molavi_domain_row($db, 'SELECT used FROM market_price_budget WHERE day=?', [$day])['used'] ?? 0);
});
check_rule6($used === 41, 'the last run consumed exactly one budget unit (40 -> 41)');

// ---------- Slice 2a: an empty re-check preserves stored quotes ----------
// A ready row holding a supplement quote whose Basalam re-check finds
// nothing keeps its quotes and stays ready with its OLD checked_at (the
// quotes were not re-verified, so the freshness gates must still see
// their true age). Before the fix the row went no_match with
// candidates_json='[]', wiping a day of supplement work.
reset_runner_state(0, $now);
$oldChecked = $now - 90000;
seed_lookup_row($readyIdn, 'ready', 0, $now - 3600, $oldChecked, [$quote]);
molavi_domain_market_run($now, $noQuotes);
$preserved = molavi_domain_read('reference', static fn(SQLite3 $db) => molavi_domain_row($db,
    'SELECT * FROM market_price_lookups WHERE lookup_key=?', [molavi_domain_hash($readyIdn)]));
$preservedQuotes = molavi_domain_decode($preserved['candidates_json'] ?? '[]', []);
check_rule6($preserved !== null && ($preserved['state'] ?? '') === 'ready'
    && (int)($preserved['checked_at'] ?? 0) === $oldChecked
    && count($preservedQuotes) === 1 && ($preservedQuotes[0]['url'] ?? '') === 'https://basalam.com/p/111',
    'slice 2a: an empty re-check keeps the stored quote and stays ready with its old checked_at');

// Boundary: an empty re-check with no stored quotes still goes no_match
// (nothing to preserve) — the old wipe behaviour for a truly empty row.
reset_runner_state(0, $now);
seed_lookup_row($readyIdn, 'ready', 0, $now - 3600, $now - 90000, []);
molavi_domain_market_run($now, $noQuotes);
$emptied = molavi_domain_read('reference', static fn(SQLite3 $db) => molavi_domain_row($db,
    'SELECT * FROM market_price_lookups WHERE lookup_key=?', [molavi_domain_hash($readyIdn)]));
check_rule6($emptied !== null && ($emptied['state'] ?? '') === 'no_match'
    && molavi_domain_decode($emptied['candidates_json'] ?? '[]', []) === [],
    'slice 2a: an empty re-check with no stored quotes still goes no_match (nothing to preserve)');

// ---------- Basalam 429 fix (2026-12-07): one 429 pauses the row, not the day ----------
// A rate limit used to set the whole day's budget to the cap and park the
// row until tomorrow — one 429 ended Basalam for the day. Now the row is
// paused 15 minutes, the budget keeps only the one unit the attempt
// spent, and the next row still runs on the next tick. The provider_auth
// (401/403) day-kill is untouched: a bad key fails again on every row.
check_rule6(MOLAVI_MARKET_DAILY_LOOKUPS === 50 && MOLAVI_MARKET_QUOTA_BACKOFF_SECONDS === 900,
    'basalam 429 fix: the daily cap is 50 and a 429 pauses the row 15 minutes');

// The first fetch 429s, the second finds nothing. The queued row is
// picked first (queued outranks ready at equal priority), so it takes
// the 429: it goes 'quota' with next_at +15 min, the budget holds only
// the one attempted unit (not 50), and the ready row still runs right
// after — its empty re-check preserves its stored quote (slice 2a).
$quotaCalls = 0;
$quotaThenEmpty = static function (array $identity, ?string $pinned) use (&$quotaCalls): array {
    $quotaCalls++;
    if ($quotaCalls === 1) throw new MolaviWorkflowError('market_price_quota');
    return [];
};
reset_runner_state(0, $now);
$quotaChecked = $now - 90000;
seed_lookup_row($readyIdn, 'ready', 0, $now - 3600, $quotaChecked, [$quote]);
seed_lookup_row($queuedIdn, 'queued', 0, $now - 3600, null);
molavi_domain_market_run($now, $quotaThenEmpty);
$quotaRow = molavi_domain_read('reference', static fn(SQLite3 $db) => molavi_domain_row($db,
    'SELECT * FROM market_price_lookups WHERE lookup_key=?', [molavi_domain_hash($queuedIdn)]));
$usedAfterQuota = molavi_domain_read('reference', static function (SQLite3 $db) use ($now): int {
    $day = gmdate('Y-m-d', $now);
    return (int)(molavi_domain_row($db, 'SELECT used FROM market_price_budget WHERE day=?', [$day])['used'] ?? 0);
});
check_rule6($quotaRow !== null && ($quotaRow['state'] ?? '') === 'quota'
    && (int)($quotaRow['next_at'] ?? 0) === $now + MOLAVI_MARKET_QUOTA_BACKOFF_SECONDS
    && $usedAfterQuota === 1,
    'a 429 pauses the row 15 minutes and spends only the one attempted unit (the day is not killed)');
molavi_domain_market_run($now, $quotaThenEmpty);
$stillReady = molavi_domain_read('reference', static fn(SQLite3 $db) => molavi_domain_row($db,
    'SELECT * FROM market_price_lookups WHERE lookup_key=?', [molavi_domain_hash($readyIdn)]));
$usedAfterSecond = molavi_domain_read('reference', static function (SQLite3 $db) use ($now): int {
    $day = gmdate('Y-m-d', $now);
    return (int)(molavi_domain_row($db, 'SELECT used FROM market_price_budget WHERE day=?', [$day])['used'] ?? 0);
});
check_rule6(picked_key(molavi_domain_hash($readyIdn), $now)
    && ($stillReady['state'] ?? '') === 'ready'
    && (int)($stillReady['checked_at'] ?? 0) === $quotaChecked
    && count(molavi_domain_decode($stillReady['candidates_json'] ?? '[]', [])) === 1
    && $usedAfterSecond === 2,
    'a 429 does not stop other rows: the next row still runs and spends one unit (1 -> 2)');

// The 429'd row is retried later, not silently dropped — and the quota
// run did not count as a success: the row was 'quota' with its old
// checked_at, and a later fetch that finds a quote makes it ready with
// the new checked_at.
reset_runner_state(0, $now);
seed_lookup_row($readyIdn, 'ready', 0, $now - 3600, $quotaChecked, [$quote]);
$alwaysQuota = static fn(array $identity, ?string $pinned): array => throw new MolaviWorkflowError('market_price_quota');
molavi_domain_market_run($now, $alwaysQuota);
$paused = molavi_domain_read('reference', static fn(SQLite3 $db) => molavi_domain_row($db,
    'SELECT * FROM market_price_lookups WHERE lookup_key=?', [molavi_domain_hash($readyIdn)]));
check_rule6($paused !== null && ($paused['state'] ?? '') === 'quota'
    && (int)($paused['checked_at'] ?? 0) === $quotaChecked,
    'a 429 is not counted as a success: the row stays quota with its old checked_at');
$later = $now + MOLAVI_MARKET_QUOTA_BACKOFF_SECONDS + 1;
$GLOBALS['retry_quote'] = $quote;
$findsQuote = static fn(array $identity, ?string $pinned): array => [$GLOBALS['retry_quote']];
molavi_domain_market_run($later, $findsQuote);
$retried = molavi_domain_read('reference', static fn(SQLite3 $db) => molavi_domain_row($db,
    'SELECT * FROM market_price_lookups WHERE lookup_key=?', [molavi_domain_hash($readyIdn)]));
check_rule6($retried !== null && ($retried['state'] ?? '') === 'ready'
    && (int)($retried['attempted_at'] ?? 0) === $later
    && (int)($retried['checked_at'] ?? 0) === $later
    && count(molavi_domain_decode($retried['candidates_json'] ?? '[]', [])) === 1,
    'the 429-paused row is retried after its backoff and goes ready when the fetch finds a quote');
unset($GLOBALS['retry_quote']);

foreach (glob(MOLAVI_STATE_ROOT.'/*') as $file) unlink($file);
rmdir(MOLAVI_STATE_ROOT);
echo "ALL RULE6 CHECKS PASSED ($passed checks)\n";
