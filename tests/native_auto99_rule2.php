<?php
// Auto99 Rule 2 — detected-vs-confirmed auto-resolve (Beer 7218 pattern).
// Beer: re-extract detects 75000, owner confirmed 85000, live post verifies
// 75000 => adopt 75000. Cappuccino: detected 450000 vs confirmed 800000,
// source post DELETED => never auto-resolve, stays an owner decision.
// Run: php tests/native_auto99_rule2.php
//   Negative control: run this file against a worktree at bf1bee6 (before
//   molavi-domain-auto99-case-resolve.php existed) — it FAILs with
//   "rule file missing", proving the harness catches the absence.
declare(strict_types=1);
define('ABSPATH', '/synthetic/');
define('MOLAVI_STATE_ROOT', sys_get_temp_dir() . '/molavi-auto99-rule2-' . bin2hex(random_bytes(6)));
function add_action(...$args) {}
function add_filter(...$args) {}
function get_transient(...$args) { return false; }
function set_transient(...$args) { return true; }
function delete_transient(...$args) { return true; }
$ruleFile = __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-auto99-case-resolve.php';
if (!is_file($ruleFile)) { echo "FAIL auto99 rule2: rule file missing (pre-fix base)\n"; exit(1); }
foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-reference-parser', 'domain-reference-store', 'domain-products', 'domain-publisher', 'domain-product-derivation', 'domain-sheet-conflicts',
    'domain-reference-matching', 'domain-reference-reviews', 'domain-publication-recovery', 'domain-ai-review-model', 'domain-ai-confirmations', 'domain-ai-review-api',
    'domain-connectors', 'domain-supplier-link-checks', 'domain-supplier-prices', 'domain-source-projection', 'domain-auto99-case-resolve'] as $file) {
    require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-' . $file . '.php';
}
$root = molavi_state_root();
foreach (['pipeline', 'reference'] as $store) { $db = new SQLite3($root . '/' . $store . '.sqlite3'); $db->close(); }
$count = 0; $fail = 0;
function r2_check($actual, $expected, $label) {
    global $count, $fail;
    if (molavi_domain_json($actual) !== molavi_domain_json($expected)) { echo 'FAIL ' . $label . ' actual=' . molavi_domain_json($actual) . ' expected=' . molavi_domain_json($expected) . "\n"; $fail++; return; }
    $count++;
}
function r2_true($actual, $label) { r2_check($actual, true, $label); }
$now = (int)molavi_domain_timestamp('2026-11-30T12:00:00+00:00');
$beerProductId = '_____________________167421';
$cappProductId = 'p_2495a6cc4a8a643c0946ca0d';
$beerCase = ['case_id' => 'ai:beercase', 'offer_id' => 'beer-offer', 'product_id' => $beerProductId,
    'product_name' => 'آب جو بلک لیبل،۱۲ عددی', 'detected_price' => 75000, 'confirmed_sale_price' => 85000,
    'actual_price' => '', 'package_count' => 12, 'min_qty' => 1, 'price_type' => 'unit', 'stock_status' => 'Unknown',
    'source_post_url' => 'https://t.me/bonakdarjavan/1523', 'signature' => str_repeat('a', 64)];
$cappCase = ['case_id' => 'ai:cappcase', 'offer_id' => 'capp-offer', 'product_id' => $cappProductId,
    'product_name' => 'کاپوچینو ۲۰ عددی تیمز', 'detected_price' => 450000, 'confirmed_sale_price' => 800000,
    'actual_price' => '', 'package_count' => 20, 'min_qty' => 1, 'price_type' => 'unit', 'stock_status' => 'Unknown',
    'source_post_url' => 'https://t.me/bonakdarjavan/1337', 'signature' => str_repeat('b', 64)];
$beerCheck = ['product_id' => $beerProductId, 'outcome' => 'changed', 'reason_code' => 'price_changed',
    'live_price' => '75000', 'stored_sale_price' => '85000', 'checked_at' => $now - 3600, 'route' => 'tme',
    'url' => 'https://t.me/bonakdarjavan/1523', 'source_revision' => 'rev-beer'];
$cappCheckDeleted = ['product_id' => $cappProductId, 'outcome' => 'uncheckable', 'reason_code' => 'post_not_found',
    'live_price' => null, 'stored_sale_price' => '800000', 'checked_at' => $now - 3600, 'route' => 'tme',
    'url' => 'https://t.me/bonakdarjavan/1337', 'source_revision' => 'rev-capp'];

// (1) Classifier — Beer positive: live post verifies the detected price.
$r = molavi_domain_auto99_rule2_classify($beerCase, $beerCheck, $now, false);
r2_check($r['verdict'], 'resolve', 'beer changed check live==detected resolves');
r2_check($r['check_ref'], 'link-check:' . $beerProductId . '@' . ($now - 3600), 'beer check_ref is link-check:<product>@<checked_at>');
// (2) Classifier — unchanged branch: stored price already IS the detected price.
$unchanged = array_replace($beerCheck, ['outcome' => 'unchanged', 'reason_code' => 'identical', 'live_price' => '75000', 'stored_sale_price' => '75000']);
$r = molavi_domain_auto99_rule2_classify($beerCase, $unchanged, $now, false);
r2_check($r['verdict'], 'resolve', 'unchanged check stored==detected resolves');
// (3) Classifier — cappuccino negative: deleted post cannot verify.
$r = molavi_domain_auto99_rule2_classify($cappCase, $cappCheckDeleted, $now, false);
r2_check($r['verdict'], 'skip', 'cappuccino deleted post does not resolve');
r2_check($r['reason'], 'uncheckable:post_not_found', 'cappuccino skip reason is uncheckable:post_not_found');
$r = molavi_domain_auto99_rule2_classify($cappCase, array_replace($cappCheckDeleted, ['reason_code' => 'channel_unavailable']), $now, false);
r2_check($r['reason'], 'uncheckable:channel_unavailable', 'deleted-post live code channel_unavailable also skips');
// (4) Classifier — cappuccino with NO check row at all (live state: no row).
$r = molavi_domain_auto99_rule2_classify($cappCase, null, $now, false);
r2_check($r['reason'], 'no_link_check', 'cappuccino no link-check row skips as no_link_check');
// (5) Classifier — third price: live differs from BOTH detected and confirmed.
$r = molavi_domain_auto99_rule2_classify($beerCase, array_replace($beerCheck, ['live_price' => '80000']), $now, false);
r2_check($r['reason'], 'third_price', 'live third price skips as third_price (route to Rule 1, resolve to neither)');
// (6) Classifier — live still shows the confirmed price.
$r = molavi_domain_auto99_rule2_classify($beerCase, array_replace($beerCheck, ['live_price' => '85000']), $now, false);
r2_check($r['reason'], 'live_is_confirmed', 'live==confirmed skips as live_is_confirmed');
$r = molavi_domain_auto99_rule2_classify($beerCase, array_replace($unchanged, ['stored_sale_price' => '85000', 'live_price' => '85000']), $now, false);
r2_check($r['reason'], 'live_is_confirmed', 'unchanged stored==confirmed skips as live_is_confirmed');
// (7) Classifier — stale / no route / no check / override / not-a-mismatch.
$r = molavi_domain_auto99_rule2_classify($beerCase, array_replace($beerCheck, ['checked_at' => $now - 25 * 3600]), $now, false);
r2_check($r['reason'], 'stale_check', 'check older than 24h skips as stale_check');
$r = molavi_domain_auto99_rule2_classify($beerCase, array_replace($beerCheck, ['route' => null]), $now, false);
r2_check($r['reason'], 'no_route', 'check with no route skips as no_route');
$r = molavi_domain_auto99_rule2_classify($beerCase, $beerCheck, $now, true);
r2_check($r['reason'], 'owner_override', 'owner-rejected detected price skips as owner_override');
$r = molavi_domain_auto99_rule2_classify(array_replace($beerCase, ['detected_price' => 85000]), $beerCheck, $now, false);
r2_check($r['reason'], 'not_a_mismatch', 'detected==confirmed is not a mismatch');
$r = molavi_domain_auto99_rule2_classify(array_replace($beerCase, ['detected_price' => 0]), $beerCheck, $now, false);
r2_check($r['reason'], 'not_a_mismatch', 'detected 0 is not a mismatch');
$r = molavi_domain_auto99_rule2_classify(array_replace($beerCase, ['product_id' => '']), $beerCheck, $now, false);
r2_check($r['reason'], 'no_product_id', 'case without product_id skips as no_product_id');

// (8) Override helpers — record + gate, scoped by product+rule+value.
molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($beerProductId, $now): void {
    molavi_domain_auto99_record_override($db, $beerProductId, 'case_resolve', '75000', 'owner', $now);
    r2_true(molavi_domain_auto99_overridden($db, $beerProductId, 'case_resolve', '75000'), 'recorded override gates the same value');
    r2_true(!molavi_domain_auto99_overridden($db, $beerProductId, 'case_resolve', '76000'), 'a different value is not gated');
    r2_true(!molavi_domain_auto99_overridden($db, $beerProductId, 'price_adopt', '75000'), 'a different rule is not gated');
    r2_true(!molavi_domain_auto99_overridden($db, 'other-product', 'case_resolve', '75000'), 'a different product is not gated');
});
// Missing table => not overridden (dry-run / fresh store must not fatal).
molavi_domain_tx('pipeline', static function (SQLite3 $db): void {
    $db->exec('DROP TABLE IF EXISTS auto99_overrides');
});
molavi_domain_read('pipeline', static function (SQLite3 $db): void {
    r2_true(!molavi_domain_auto99_overridden($db, 'x', 'case_resolve', '1'), 'missing overrides table reads as not overridden');
});

// (9) Plan builder — Beer plan carries the sheet write + note + decision fields.
$beerRecord = ['Product ID' => $beerProductId, 'Sale Price' => '85000'];
$plan = molavi_domain_auto99_rule2_plan($beerCase, 'link-check:' . $beerProductId . '@' . ($now - 3600), $beerRecord);
r2_true($plan !== null, 'beer plan builds');
r2_check($plan['sheet_fields'], ['Sale Price' => '75000', 'Previous Sale Price' => '85000'], 'beer plan writes Sale 75000, Previous 85000');
r2_check($plan['decision_fields']['sale_price'], 75000, 'beer decision fields carry detected 75000 (int)');
r2_check($plan['decision_fields']['price_role'], 'unit', 'beer decision price_role defaults to unit');
r2_true(str_contains($plan['note'], '85000 → 75000'), 'beer note carries old→new');
r2_true(str_contains($plan['note'], 'link-check:' . $beerProductId . '@' . ($now - 3600)), 'beer note carries the check ref');
r2_true(str_contains($plan['report'], 'قیمت شناسایی‌شده'), 'beer report line is the design digest sentence');
r2_true(molavi_domain_auto99_rule2_plan($beerCase, null, ['Product ID' => $beerProductId, 'Sale Price' => '86000']) === null,
    'plan is null when the confirmed price moved since classification');
r2_true(molavi_domain_auto99_rule2_plan(array_replace($beerCase, ['detected_price' => 85000]), null, $beerRecord) === null,
    'plan is null when detected==confirmed');

// (10) Dry-run tick end-to-end with synthetic sheets: Beer resolves (dry),
// cappuccino skips (deleted post), older duplicate Beer case is superseded.
$productHeaders = molavi_domain_product_headers();
$offerHeaders = molavi_domain_offer_headers();
$beerOffer = ['Offer ID' => 'reextract:beer:7218:0', 'Product ID' => $beerProductId, 'Product Name' => 'آب جو بلک لیبل،۱۲ عددی',
    'Channel Username' => 'bonakdarjavan', 'Channel' => 'bonakdarjavan', 'Batch ID' => 'reextract:beer',
    'Message ID' => '7218', 'Message Timestamp' => '2026-11-04T00:00:00+00:00',
    'Source Post Created At' => '2026-11-04T00:00:00+00:00', 'Source Post Updated At' => '2026-11-04T00:00:00+00:00',
    'Source Timestamp Basis' => 'supplier_channel_update', 'Source Post URL' => 'https://t.me/bonakdarjavan/1523',
    'Original Message' => 'آب جو بلک لیبل ۱۲ عددی', 'Sale Price' => 75000, 'Detected Price' => 75000, 'Package Count' => 12,
    'Status' => 'needs_review', 'Review Reason' => 'price_changed', 'Stock Status' => 'Unknown', 'Currency' => 'IRT', 'Price Type' => 'unit'];
$beerOfferOld = array_replace($beerOffer, ['Offer ID' => 'reextract:beer:7217:0', 'Message ID' => '7217',
    'Message Timestamp' => '2026-11-03T00:00:00+00:00', 'Source Post Created At' => '2026-11-03T00:00:00+00:00',
    'Source Post Updated At' => '2026-11-03T00:00:00+00:00', 'Original Message' => 'آب جو بلک لیبل ۱۲ عددی قدیمی',
    'Sale Price' => 76000, 'Detected Price' => 76000, 'Source Post URL' => 'https://t.me/bonakdarjavan/1522']);
$cappOffer = ['Offer ID' => 'reextract:capp:5802:0', 'Product ID' => $cappProductId, 'Product Name' => 'کاپوچینو ۲۰ عددی تیمز',
    'Channel Username' => 'bonakdarjavan', 'Channel' => 'bonakdarjavan', 'Batch ID' => 'reextract:capp',
    'Message ID' => '5802', 'Message Timestamp' => '2026-11-04T00:00:00+00:00',
    'Source Post Created At' => '2026-11-04T00:00:00+00:00', 'Source Post Updated At' => '2026-11-04T00:00:00+00:00',
    'Source Timestamp Basis' => 'supplier_channel_update', 'Source Post URL' => 'https://t.me/bonakdarjavan/1337',
    'Original Message' => 'کاپوچینو ۲۰ عددی تیمز', 'Sale Price' => 450000, 'Detected Price' => 450000, 'Package Count' => 20,
    'Status' => 'needs_review', 'Review Reason' => 'price_changed', 'Stock Status' => 'Unknown', 'Currency' => 'IRT', 'Price Type' => 'unit'];
$products = [
    array_merge(array_fill_keys($productHeaders, ''), ['Product ID' => $beerProductId, 'Product Name' => 'آب جو بلک لیبل،۱۲ عددی', 'Sale Price' => '85000', 'Latest Offer ID' => 'reextract:beer:7218:0', 'Status' => 'imported']),
    array_merge(array_fill_keys($productHeaders, ''), ['Product ID' => $cappProductId, 'Product Name' => 'کاپوچینو ۲۰ عددی تیمز', 'Sale Price' => '800000', 'Latest Offer ID' => 'reextract:capp:5802:0', 'Status' => 'imported']),
];
$offers = [$beerOffer, $beerOfferOld, $cappOffer];
$GLOBALS['molavi_dashboard_sheets'] = [
    'Offers' => molavi_domain_rows_from_records($offerHeaders, $offers),
    'Products' => molavi_domain_rows_from_records($productHeaders, $products),
];
molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($beerCheck, $cappCheckDeleted, $now): void {
    molavi_domain_sql($db, 'DELETE FROM supplier_link_checks');
    foreach ([$beerCheck, $cappCheckDeleted] as $c) {
        molavi_domain_sql($db, 'INSERT INTO supplier_link_checks (product_id,offer_id,title,url,source_revision,stored_sale_price,stored_message,outcome,reason_code,live_price,live_text,route,checked_at,next_at,lease,confirmed_at,confirmed_verified_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$c['product_id'], 'offer', 't', $c['url'], $c['source_revision'], $c['stored_sale_price'], 'm', $c['outcome'], $c['reason_code'], $c['live_price'], null, $c['route'], $c['checked_at'], $now + 86400, null, null, null, $now]);
    }
});
$result = molavi_domain_auto99_rule2_tick($now, true, 5);
r2_check($result['scanned'], 3, 'dry-run tick scans 3 mismatch cases (beer + old beer + cappuccino)');
r2_check(count($result['adopted']), 1, 'dry-run tick adopts exactly 1 (beer)');
r2_check($result['adopted'][0]['product_id'] ?? null, $beerProductId, 'dry-run adopted entry is beer');
r2_check($result['adopted'][0]['old_price'] ?? null, 85000, 'dry-run adopted old price 85000 (int)');
r2_check($result['adopted'][0]['new_price'] ?? null, 75000, 'dry-run adopted new price 75000 (int)');
r2_true($result['adopted'][0]['dry_run'] ?? false, 'dry-run adopted entry is flagged dry_run');
r2_check($result['skipped']['uncheckable:post_not_found'] ?? 0, 1, 'dry-run tick skips cappuccino as uncheckable:post_not_found');
r2_check($result['skipped']['superseded_case'] ?? 0, 1, 'dry-run tick skips the older duplicate beer case as superseded_case');
// Dry-run writes nothing: no decisions, no evidence, no jobs, no overrides table.
$afterDry = molavi_domain_read('pipeline', static fn(SQLite3 $db) => [
    'decisions' => (int)molavi_domain_row($db, 'SELECT COUNT(*) c FROM ai_confirmation_decisions')['c'],
    'evidence' => (int)molavi_domain_row($db, 'SELECT COUNT(*) c FROM supplier_price_evidence')['c'],
    'jobs' => (int)molavi_domain_row($db, 'SELECT COUNT(*) c FROM jobs')['c'],
    'overrides_table' => molavi_domain_row($db, "SELECT 1 FROM sqlite_master WHERE type='table' AND name='auto99_overrides'") !== null,
]);
r2_check($afterDry, ['decisions' => 0, 'evidence' => 0, 'jobs' => 0, 'overrides_table' => false], 'dry-run writes nothing');
// Cap: with cap 0 nothing is adopted; the resolvable beer case is cap_reached.
$result0 = molavi_domain_auto99_rule2_tick($now, true, 0);
r2_check(count($result0['adopted']), 0, 'cap 0 adopts nothing');
r2_check($result0['skipped']['cap_reached'] ?? 0, 1, 'cap 0 counts the resolvable beer case as cap_reached');

// (11) Live tick fails closed without Google Sheets access: the sheet write
// throws (no connectors.json in this temp state root), the tick catches it
// per product, records adopt_failed, and returns instead of throwing.
$live = molavi_domain_auto99_rule2_tick($now, false, 5);
r2_check(count($live['adopted']), 0, 'live tick without sheets adopts nothing');
r2_check($live['skipped']['adopt_failed'] ?? 0, 1, 'live tick records the failed beer adoption as adopt_failed');
r2_check($live['skipped']['uncheckable:post_not_found'] ?? 0, 1, 'live tick still skips cappuccino cleanly');
$afterLive = molavi_domain_read('pipeline', static fn(SQLite3 $db) => [
    'decisions' => (int)molavi_domain_row($db, 'SELECT COUNT(*) c FROM ai_confirmation_decisions')['c'],
    'evidence' => (int)molavi_domain_row($db, 'SELECT COUNT(*) c FROM supplier_price_evidence')['c'],
    'jobs' => (int)molavi_domain_row($db, 'SELECT COUNT(*) c FROM jobs')['c'],
]);
r2_check($afterLive, ['decisions' => 0, 'evidence' => 0, 'jobs' => 0], 'failed live adoption leaves no decision, evidence or job behind');

unset($GLOBALS['molavi_dashboard_sheets']);
foreach (glob($root . '/*') as $file) unlink($file);
rmdir($root);
if ($fail > 0) { echo "FAIL native auto99 rule2: $fail failures\n"; exit(1); }
echo 'PASS native auto99 rule2 ' . $count . " checks\n";
