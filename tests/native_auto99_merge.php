<?php
// Auto99 MERGE harness (coordinator, 2026-11-30): proves the merge work
// itself, on top of the six slice harnesses.
//   (A) Tick wiring: molavi_domain_auto99_tick exists, calls Rules 1-5
//       in order (Rule 1 before Rule 2) + the Rule 6 orphan re-key pass,
//       and a dry-run on empty state returns all six keys with no
//       tick_error and no writes.
//   (B) Rule 1 freshness (coordinator decision): a stale 'changed' row
//       is 'stale_check' in dry-run (next_at untouched) but
//       'stale_check_refresh_requested' in live mode (next_at set to now,
//       so the link-check runner re-reads it).
//   (C) Rule 2 watch-upsert (shared reading, set at merge): a live
//       Rule 2 adopt writes the accepted-price watch (state 'watching',
//       baseline_text = live text), updates the link row's stored sale
//       price, and records the 'auto_adopted' event — the same re-base
//       Rule 1 does, so the next seed classifies 'identical'.
// Negative control: run this file in a worktree at bf1bee6 (before the
// auto99 files existed) — it FAILs with "merge files missing", proving
// the harness catches the absence.
// Run: php tests/native_auto99_merge.php
declare(strict_types=1);
define('ABSPATH', '/synthetic/');
define('MOLAVI_STATE_ROOT', sys_get_temp_dir() . '/molavi-auto99-merge-' . bin2hex(random_bytes(6)));
function add_action(...$args) {}
function add_filter(...$args) {}
function get_option($key, $fallback = false) { return $GLOBALS['options'][$key] ?? $fallback; }
function update_option($key, $value, $autoload = false) { $GLOBALS['options'][$key] = $value; }
function get_transient(...$args) { return false; }
function set_transient(...$args) { return true; }
function delete_transient(...$args) { return true; }

/* Sheets are stubbed in-memory (domain-connectors.php is NOT required, so no HTTP happens). */
function molavi_domain_sheets($names, $fresh = false, $unformatted = false) {
    $out = [];
    foreach ($names as $name) $out[$name] = $GLOBALS['sheets'][$name] ?? [];
    return $out;
}
function molavi_domain_sheet_fields($name, $row, $headers, $fields) {
    foreach ($fields as $field => $value) $GLOBALS['sheets'][$name][$row - 1][array_search($field, $headers, true)] = $value;
}
$tickFile = __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-auto99.php';
$rule1File = __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-auto99-price-adopt.php';
$rule2File = __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-auto99-case-resolve.php';
$rule3File = __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-auto99-basis.php';
if (!is_file($tickFile) || !is_file($rule1File) || !is_file($rule2File) || !is_file($rule3File)) {
    echo "FAIL auto99 merge: merge files missing (pre-fix base)\n";
    exit(1);
}
foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-gateway', 'domain-reference-parser',
    'domain-reference-store', 'domain-reference-workflow', 'domain-products', 'domain-publisher',
    'domain-product-derivation', 'domain-sheet-conflicts', 'domain-jobs', 'domain-bot-capabilities',
    'domain-reference-matching', 'domain-reference-scheduler', 'domain-source-projection',
    'domain-sale-offers', 'domain-orders', 'domain-reference-reviews', 'domain-supplier-link-checks',
    'domain-supplier-prices', 'domain-accepted-source-prices', 'domain-ai-review-model',
    'domain-ai-confirmations', 'domain-ai-review-api', 'domain-market-basalam', 'domain-market-prices',
    'domain-market-sources', 'domain-reference-matches'] as $file)
    require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-' . $file . '.php';
require $rule1File;
require $rule2File;
require $rule3File;
require $tickFile;
$root = molavi_state_root();
register_shutdown_function(static function () use ($root) { foreach (glob($root . '/*') as $file) unlink($file); rmdir($root); });
foreach (['pipeline', 'reference'] as $store) { $db = new SQLite3($root . '/' . $store . '.sqlite3'); $db->close(); }
$count = 0;
$fail = 0;
function m_check($actual, $expected, string $label): void {
    global $count, $fail;
    if (molavi_domain_json($actual) !== molavi_domain_json($expected)) {
        echo 'FAIL ' . $label . ' actual=' . molavi_domain_json($actual) . ' expected=' . molavi_domain_json($expected) . "\n";
        $fail++;
        return;
    }
    $count++;
}
function m_true($actual, string $label): void { m_check($actual, true, $label); }
function db_row_m(string $store, string $sql, array $params = []): ?array {
    return molavi_domain_read($store, static fn(SQLite3 $db) => molavi_domain_row($db, $sql, $params));
}
$now = (int)molavi_domain_timestamp('2026-11-30T12:00:00+00:00');

// (A) Tick wiring — functions exist, dry-run on empty state is clean.
m_true(function_exists('molavi_domain_auto99_tick'), 'auto99 tick function exists');
foreach (['rule1' => 'molavi_domain_auto99_rule1_tick', 'rule2' => 'molavi_domain_auto99_rule2_tick',
    'rule3' => 'molavi_domain_auto99_rule3_tick', 'rule4' => 'molavi_domain_auto99_rule4_tick',
    'rule5' => 'molavi_domain_auto99_rule5_tick'] as $label => $fn)
    m_true(function_exists($fn), "auto99 $label tick function exists");
m_true(function_exists('molavi_domain_auto99_market_resolve_orphans'), 'orphan re-key function exists');
$dry = molavi_domain_auto99_tick($now, true);
m_check(array_keys($dry), ['rule1_price_adopt', 'rule2_case_resolve', 'rule3_basis', 'rule4_catalog', 'market_orphan_rekey', 'rule5_market'],
    'dry-run tick returns all six keys in order (Rule 1 before Rule 2, orphan re-key before Rule 5)');
foreach ($dry as $key => $res) {
    m_true(empty($res['skipped']['tick_error'] ?? null) && empty($res['skipped']['tick_missing'] ?? null), "dry-run $key has no tick_error/tick_missing");
    m_check(count($res['adopted'] ?? $res['resolved'] ?? []), 0, "dry-run $key adopts nothing on empty state");
}

// (B) Rule 1 freshness — stale 'changed' row: dry-run skips, live requests a re-check.
$productHeaders = molavi_domain_product_headers();
$staleProduct = array_merge(array_fill_keys($productHeaders, ''), [
    'Product ID' => 'p-stale', 'Product Name' => 'Item stale', 'Sale Price' => '50000',
    'Consumer Price' => '80000', 'Latest Offer ID' => 'offer-p-stale', 'Status' => 'imported',
    'Source Post URL' => 'https://t.me/supplier/99', 'Original Message' => 'Item stale 50000',
]);
$GLOBALS['sheets'] = ['Products' => molavi_domain_rows_from_records($productHeaders, [$staleProduct])];
$staleRecord = molavi_domain_records($GLOBALS['sheets']['Products'])[0];
$staleRevision = molavi_domain_source_revision($staleRecord);
molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($now, $staleRevision): void {
    molavi_domain_sql($db, 'INSERT INTO supplier_link_checks (product_id,offer_id,title,url,source_revision,stored_sale_price,stored_message,outcome,reason_code,live_price,live_text,route,checked_at,next_at,lease,confirmed_at,confirmed_verified_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        ['p-stale', 'offer-p-stale', 'Item stale', 'https://t.me/supplier/99', $staleRevision, '50000',
            'Item stale 50000', 'changed', 'price_changed', '60000', 'Item stale 60000', 'railway',
            $now - 90000, $now + 3 * 86400, null, null, null, $now - 90000]);
});
$dry1 = molavi_domain_auto99_rule1_tick($now, true, 5);
m_check($dry1['skipped']['stale_check'] ?? 0, 1, 'dry-run stale changed row skips as stale_check');
m_check((int)(db_row_m('pipeline', 'SELECT next_at FROM supplier_link_checks WHERE product_id=?', ['p-stale'])['next_at'] ?? 0),
    $now + 3 * 86400, 'dry-run leaves next_at untouched');
$live1 = molavi_domain_auto99_rule1_tick($now, false, 5);
m_check($live1['skipped']['stale_check_refresh_requested'] ?? 0, 1, 'live stale changed row skips as stale_check_refresh_requested');
m_check((int)(db_row_m('pipeline', 'SELECT next_at FROM supplier_link_checks WHERE product_id=?', ['p-stale'])['next_at'] ?? 0),
    $now, 'live sets next_at to now so the link-check runner re-reads it');
m_check($live1['skipped']['stale_check'] ?? 0, 0, 'live does not also count stale_check');

// (C) Rule 2 watch-upsert — live adopt writes the watch, updates the stored price, records the event.
$beerProductId = '_____________________167421';
$beerCase = ['case_id' => 'ai:beercase', 'offer_id' => 'beer-offer', 'product_id' => $beerProductId,
    'product_name' => 'آب جو بلک لیبل،۱۲ عددی', 'detected_price' => 75000, 'confirmed_sale_price' => 85000,
    'actual_price' => '', 'package_count' => 12, 'min_qty' => 1, 'price_type' => 'unit', 'stock_status' => 'Unknown',
    'source_post_url' => 'https://t.me/bonakdarjavan/1523', 'signature' => str_repeat('a', 64)];
$beerLiveText = 'آب جو بلک لیبل ۱۲ عددی 75000';
$beerCheck = ['product_id' => $beerProductId, 'outcome' => 'changed', 'reason_code' => 'price_changed',
    'live_price' => '75000', 'stored_sale_price' => '85000', 'checked_at' => $now - 3600, 'route' => 'tme',
    'url' => 'https://t.me/bonakdarjavan/1523', 'source_revision' => 'rev-beer', 'live_text' => $beerLiveText,
    'offer_id' => 'beer-offer', 'title' => 'آب جو بلک لیبل،۱۲ عددی'];
$beerProduct = array_merge(array_fill_keys($productHeaders, ''), [
    'Product ID' => $beerProductId, 'Product Name' => 'آب جو بلک لیبل،۱۲ عددی', 'Sale Price' => '85000',
    'Consumer Price' => '', 'Latest Offer ID' => 'beer-offer', 'Status' => 'imported',
    'Source Post URL' => 'https://t.me/bonakdarjavan/1523', 'Original Message' => 'آب جو بلک لیبل ۱۲ عددی',
]);
$GLOBALS['sheets']['Products'] = molavi_domain_rows_from_records($productHeaders, [$beerProduct]);
molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($beerCheck, $now): void {
    molavi_domain_sql($db, 'INSERT INTO supplier_link_checks (product_id,offer_id,title,url,source_revision,stored_sale_price,stored_message,outcome,reason_code,live_price,live_text,route,checked_at,next_at,lease,confirmed_at,confirmed_verified_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$beerCheck['product_id'], 'beer-offer', 'آب جو بلک لیبل،۱۲ عددی', $beerCheck['url'], 'rev-beer', '85000',
            'آب جو بلک لیبل ۱۲ عددی', 'changed', 'price_changed', '75000', $beerCheck['live_text'], 'tme',
            $now - 3600, $now + 86400, null, null, null, $now - 3600]);
});
$entry = molavi_domain_auto99_rule2_adopt($beerCase, $beerCheck, $now);
m_check($entry['old_price'] ?? null, 85000, 'rule2 adopt old price 85000');
m_check($entry['new_price'] ?? null, 75000, 'rule2 adopt new price 75000');
m_check($entry['watch_conflict'] ?? null, false, 'rule2 adopt has no watch conflict');
$watch = db_row_m('pipeline', 'SELECT * FROM accepted_price_watches WHERE product_id=?', [$beerProductId]);
m_true($watch !== null, 'rule2 adopt writes an accepted-price watch');
m_check($watch['state'] ?? null, 'watching', 'rule2 watch is in state watching');
m_check($watch['baseline_text'] ?? null, $beerLiveText, 'rule2 watch baseline_text is the live text');
m_check($watch['offer_id'] ?? null, 'beer-offer', 'rule2 watch offer_id is the product Latest Offer ID');
m_check(db_row_m('pipeline', 'SELECT stored_sale_price FROM supplier_link_checks WHERE product_id=?', [$beerProductId])['stored_sale_price'] ?? null,
    '75000', 'rule2 adopt updates the link row stored sale price to 75000');
$event = db_row_m('pipeline', "SELECT * FROM supplier_link_check_events WHERE product_id=? AND kind='auto_adopted'", [$beerProductId]);
m_true($event !== null, "rule2 adopt records an 'auto_adopted' event");
m_check($event['live_price'] ?? null, '75000', 'rule2 auto_adopted event carries the detected price');
$sheetAfter = molavi_domain_records($GLOBALS['sheets']['Products'])[0];
m_check((string)($sheetAfter['Sale Price'] ?? ''), '75000', 'rule2 adopt writes Sale Price 75000 to the sheet');
m_check((string)($sheetAfter['Previous Sale Price'] ?? ''), '85000', 'rule2 adopt writes Previous Sale Price 85000 to the sheet');

if ($fail > 0) { echo "FAIL native auto99 merge $fail checks\n"; exit(1); }
echo 'PASS native auto99 merge ' . $count . " checks\n";
