<?php
/**
 * Auto99 Rule 4 — catalog candidate auto-apply harness.
 *
 * Proves the confidence bar (design auto99-design-2026-11-30.md, Rule 4):
 * unique + confident -> apply (decision row + projection + kept match,
 * exactly as the backfill apply path does); multiple candidates, low
 * similarity, attribute conflict, lone supply price (Q8) and price
 * outside 5% -> surface with the exact fail-closed reason.
 *
 * Pure evaluator checks use hand-built candidates (deterministic); tick
 * checks run the real candidate matcher over v2 (26-column) catalog
 * rows, in dry-run (writes nothing) and write mode (adopts, then a
 * second run adopts nothing new).
 *
 * Negative control: run with MOLAVI_AUTO99_RULE4_MATCHING_FILE and
 * MOLAVI_AUTO99_RULE4_MATCHES_FILE pointing at the pre-fix (bf1bee6)
 * copies of the two files. The Rule-4 functions do not exist there, so
 * the FIRST check below FAILS — proving this harness catches the gap.
 * (Extract the pre-fix copies with e.g.
 *  git show bf1bee6:shop-wp/molavi-shop/runtime-host/<file> > /tmp/<file>)
 */
declare(strict_types=1);
define('ABSPATH', '/synthetic/');
define('MOLAVI_REFERENCE_OWNER_IDS', [1]);
define('MOLAVI_STATE_ROOT', sys_get_temp_dir() . '/molavi-auto99-rule4-' . bin2hex(random_bytes(6)));
function add_action(...$args) {}
function add_filter(...$args) {}
function get_option($key, $default = null) { return $GLOBALS['r4_options'][$key] ?? $default; }
function update_option($key, $value, $autoload = false) { $GLOBALS['r4_options'][$key] = $value; }

/* Sheets are stubbed in-memory (domain-connectors.php is NOT required, so no HTTP happens). */
function molavi_domain_sheets($names, $fresh = false, $unformatted = false) {
    $out = [];
    foreach ($names as $name) $out[$name] = $GLOBALS['r4_tables'][$name] ?? [];
    return $out;
}
function molavi_domain_sheet_fields($name, $row, $headers, $values) {
    foreach ($values as $field => $value) $GLOBALS['r4_tables'][$name][$row - 1][array_search($field, $headers, true)] = $value;
}
function molavi_domain_sheet_cells($name, $updates) {
    foreach ($updates as $update) {
        if (!preg_match('/^([A-Z]+)(\\d+)$/D', $update['range'], $m)) throw new RuntimeException('unsupported range ' . $update['range']);
        $col = 0;
        foreach (str_split($m[1]) as $ch) $col = $col * 26 + (ord($ch) - 64);
        $GLOBALS['r4_tables'][$name][(int) $m[2] - 1][$col - 1] = $update['values'][0][0];
    }
}
function molavi_domain_sheet_ensure($name, $headers) {
    if (empty($GLOBALS['r4_tables'][$name])) $GLOBALS['r4_tables'][$name] = [$headers];
}
function molavi_domain_sheet_append($name, $rows) {
    foreach ($rows as $row) $GLOBALS['r4_tables'][$name][] = $row;
}
function molavi_domain_sheet_column($number) {
    $out = '';
    while ($number > 0) {
        $number--;
        $out = chr(65 + $number % 26) . $out;
        $number = intdiv($number, 26);
    }
    return $out;
}

$matchingFile = getenv('MOLAVI_AUTO99_RULE4_MATCHING_FILE')
    ?: __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-reference-matching.php';
$matchesFile = getenv('MOLAVI_AUTO99_RULE4_MATCHES_FILE')
    ?: __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-reference-matches.php';
foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-gateway', 'domain-reference-parser',
    'domain-reference-store', 'domain-products', 'domain-publisher',
    'domain-product-derivation', 'domain-sheet-conflicts', 'domain-jobs', 'domain-source-projection',
    'domain-sale-offers', 'domain-orders', 'domain-reference-reviews', 'domain-reference-scheduler'] as $file)
    require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-' . $file . '.php';
require $matchingFile;
require $matchesFile;

$root = molavi_state_root();
foreach (['pipeline', 'reference'] as $store) {
    $db = new SQLite3($root . '/' . $store . '.sqlite3');
    $db->close();
}
$count = 0;
function check($actual, $expected, $label) {
    global $count;
    if (molavi_domain_json($actual) !== molavi_domain_json($expected))
        throw new RuntimeException($label . ' ' . molavi_domain_json(['actual' => $actual, 'expected' => $expected]));
    $count++;
}
function check_true($actual, $label) { check($actual, true, $label); }

/* The rule exists (negative control: this FIRST check fails on pre-fix bf1bee6). */
check_true(function_exists('molavi_domain_auto99_rule4_tick'), 'rule4 tick exists');
check_true(function_exists('molavi_domain_auto99_rule4_evaluate'), 'rule4 evaluator exists');
check_true(function_exists('molavi_domain_auto99_overridden'), 'rule4 overrides gate exists');

/* --- Pure evaluator checks (hand-built candidates) --- */
function r4_candidate($ref, $sim, $consumer, $comparisons = [], $stale = false, $identityMatch = false, $identityExact = null) {
    return ['reference_id' => $ref, 'name' => 'نام مرجع', 'consumer_price' => $consumer,
        'score' => 0.9, 'name_similarity' => $sim, 'comparisons' => $comparisons,
        'stale_packaging' => $stale, 'identity_match' => $identityMatch,
        'identity' => ['identity_exact' => $identityExact]];
}
function r4_row26($regularPack, $flag = '') {
    $row = array_fill(0, 26, '');
    $row[21] = 95000;
    $row[23] = $regularPack;
    $row[25] = $flag;
    return $row;
}
function r4_cmp($key, $state) {
    return [['key' => $key, 'label' => $key, 'source' => 'x', 'reference' => 'y', 'state' => $state]];
}
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.95, 100000), r4_row26(110000), 100000, 1, false, false);
check_true($v['apply'], 'evaluator: unique + confident + price agrees + explicit regular applies');
check($v['tier'], 'high', 'evaluator: sim 0.95 with sheet price is tier high');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.85, 100000), r4_row26(110000), 100000, 1, false, false);
check_true($v['apply'], 'evaluator: sim 0.85 applies at the lower tier');
check($v['tier'], 'lower_similarity', 'evaluator: sim 0.85 is tier lower_similarity');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.99, 300000), r4_row26(320000), null, 1, false, false);
check_true($v['apply'], 'evaluator: no sheet price + sim 0.99 applies');
check($v['tier'], 'exact_name', 'evaluator: no sheet price is tier exact_name');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.99, 300000, [], false, true, true), r4_row26(320000), 300000, 1, false, false);
check_true($v['apply'], 'evaluator: exact identity + price agrees applies');
check($v['tier'], 'full_identity', 'evaluator: exact identity is tier full_identity');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.95, 100000), r4_row26(110000), 100000, 2, false, false);
check($v['apply'], false, 'evaluator: multiple candidates do not apply');
check($v['reason'], 'multiple_candidates', 'evaluator: multiple reason');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.75, 100000), r4_row26(110000), 100000, 1, false, false);
check($v['apply'], false, 'evaluator: similarity below 0.80 does not apply');
check($v['reason'], 'name_similarity_below_bar', 'evaluator: low similarity reason');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.8889, 245000), r4_row26(250000), null, 1, false, false);
check($v['apply'], false, 'evaluator: no sheet price + sim 0.8889 does not apply');
check($v['reason'], 'name_similarity_below_bar', 'evaluator: no-sheet-price bar is 0.98');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.95, 100000, r4_cmp('brand', 'conflict')), r4_row26(110000), 100000, 1, false, false);
check($v['apply'], false, 'evaluator: attribute conflict does not apply');
check($v['reason'], 'attribute_conflict', 'evaluator: conflict reason');
check($v['conflict_key'], 'brand', 'evaluator: conflicting attribute named');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.95, 100000, r4_cmp('category', 'conflict')), r4_row26(110000), 100000, 1, false, false);
check_true($v['apply'], 'evaluator: category never vetoes');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.95, 100000), r4_row26(''), 100000, 1, false, false);
check($v['apply'], false, 'evaluator: lone supply price (Q8) does not apply');
check($v['reason'], 'lone_supply_price', 'evaluator: lone supply reason');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.95, 100000), array_fill(0, 21, ''), 100000, 1, false, false);
check($v['apply'], false, 'evaluator: v1 row has no explicit regular');
check($v['reason'], 'lone_supply_price', 'evaluator: v1 row reason is lone supply');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.95, 120000), r4_row26(130000), 100000, 1, false, false);
check($v['apply'], false, 'evaluator: price outside 5% does not apply');
check($v['reason'], 'price_outside_margin', 'evaluator: outside margin reason');
check($v['price_ratio'], 0.2, 'evaluator: price ratio 0.2');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.95, 100000), r4_row26(110000), 100000, 1, true, false);
check($v['apply'], false, 'evaluator: owner rejection sticks');
check($v['reason'], 'owner_rejected_reference', 'evaluator: override reason');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.95, 100000), r4_row26(110000), 100000, 1, false, true);
check($v['apply'], false, 'evaluator: retired kept match is candidate-only');
check($v['reason'], 'retired_match_candidate_only', 'evaluator: retired reason');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.95, 100000, [], true), r4_row26(110000), 100000, 1, false, false);
check($v['apply'], false, 'evaluator: stale packaging never auto-applies');
check($v['reason'], 'stale_packaging', 'evaluator: stale reason');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.95, 100000, [], false, true, false), r4_row26(110000), 100000, 1, false, false);
check($v['apply'], false, 'evaluator: inexact identity never auto-applies');
check($v['reason'], 'identity_match_variant_undetermined', 'evaluator: variant-undetermined reason');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.95, 100000), r4_row26(110000, 'sale_not_below_regular'), 100000, 1, false, false);
check($v['apply'], false, 'evaluator: broken sale listing does not apply');
check($v['reason'], 'sale_not_below_regular', 'evaluator: broken sale reason');
$v = molavi_domain_auto99_rule4_evaluate(r4_candidate('R1', 0.95, 0), r4_row26(110000), 100000, 1, false, false);
check($v['apply'], false, 'evaluator: missing catalog price does not apply');
check($v['reason'], 'reference_price_unavailable', 'evaluator: missing price reason');

/* --- Overrides helpers round-trip --- */
molavi_domain_tx('pipeline', static function (SQLite3 $db): void {
    molavi_domain_auto99_record_override($db, 'p_x', 'catalog_candidate', 'REF-9', 'wp:1', 1700000000);
});
check_true(molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_auto99_overridden($db, 'p_x', 'catalog_candidate', 'REF-9')), 'overrides: recorded rejection is honoured');
check(molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_auto99_overridden($db, 'p_x', 'catalog_candidate', 'REF-OTHER')), false, 'overrides: a different value may still be adopted');

/* --- Fixtures: v2 catalog rows + snapshot (checked an hour ago) --- */
function catalog_row26($name, $code, $consumer, $unit, $package, $brand, $category, $variant = '', $volume = '', $weight = '', $count = 1, $regularPack = null, $flag = '') {
    $row = [$name, $name, 'key-' . $code, $package, $unit, $consumer, $count, '', $volume, $weight, 0,
        $variant, $brand, $category, '', 1, $code, 'TOMAN', 'rezvanpakhsh_woocommerce_store_api',
        'https://rezvanpakhsh.com/wp-json/wc/store/v1/products', '2026-11-26T00:00:00+00:00',
        $package, $unit, $regularPack ?? $consumer, $unit, $flag];
    return $row;
}
$catalog = [
    catalog_row26('چای سیاه احمد', 'REF-001', 100000, 95000, 100000, 'احمد', 'چای', '', '500 گرم', '', 1, 110000),
    catalog_row26('قهوه فوری نسکافه', 'REF-002', 100000, 98000, 100000, 'نسکافه', 'قهوه', '', '200 گرم', '', 1, ''),
    catalog_row26('شکر سفید دولیتل', 'REF-003A', 50000, 48000, 50000, 'دولیتل', 'شکر', '', '', '', 1, 55000),
    catalog_row26('شکر سفید دولیتل', 'REF-003B', 51000, 49000, 51000, 'دولیتل', 'شکر', '', '', '', 1, 56000),
    catalog_row26('روغن آفتابگردان اویلا', 'REF-004', 250000, 240000, 250000, 'اویلا', 'روغن', '', '1 لیتر', '', 1, 260000),
    catalog_row26('برنج هاشمی گیلان', 'REF-006', 300000, 290000, 300000, '', 'برنج', '', '5 کیلوگرم', '', 1, 320000),
    catalog_row26('کافی میکس تیمز کاپوچینو 20تا 12بسته', 'REF-009', 54000, 52000, 54000, 'تیمز', 'کافی میکس', '', '', '', 1, 60000),
    catalog_row26('روغن زیتون اویلا', 'REF-011', 150000, 140000, 150000, 'اویلا', 'روغن', '', '1 لیتر', '', 1, 160000),
];$now = time();
$nowIso = (new DateTimeImmutable('-3600 seconds', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP');
$snapshotId = hash('sha256', molavi_domain_json(['rows' => $catalog, 'extracted_at' => $nowIso]));
molavi_domain_tx('reference', static function (SQLite3 $db) use ($catalog, $nowIso, $snapshotId): void {
    $payload = molavi_domain_json(['status' => 'staged', 'extracted_at' => $nowIso,
        'headers' => molavi_domain_reference_headers(), 'rows' => $catalog]);
    molavi_domain_sql($db, 'INSERT INTO reference_snapshots VALUES (?,?,NULL,NULL,NULL)', [$snapshotId, $payload]);
    molavi_domain_sql($db, 'INSERT INTO reference_active VALUES (1,?)', [$snapshotId]);
    molavi_domain_sql($db, 'INSERT INTO reference_source_check VALUES (1,?,?)', [$snapshotId, $nowIso]);
});

/* --- Fixtures: Products + Offers --- */
function product_record($id, $name, $brand, $category, $variant, $volume, $consumer, $offer, $count = 1, $extra = []) {
    return array_merge(['Product ID' => $id, 'Product Name' => $name, 'Brand' => $brand, 'Category' => $category,
        'Variation Type' => $variant, 'Volume' => $volume, 'Weight' => '', 'Package Count' => $count, 'Packaging' => '',
        'Consumer Price' => $consumer, 'Sale Price' => 80000, 'Status' => 'imported', 'Latest Offer ID' => $offer,
        'Channel Username' => 'testchannel', 'Reference Match ID' => '', 'Reference Snapshot ID' => '',
        'Reference Approval State' => '', 'Reference Decision ID' => '', 'Reference Price Role' => '',
        'Reference Price Change Percent' => '', 'Reference Price Checked At' => '', 'Reference Review Reason' => ''], $extra);
}
function offer_record($id, $name, $brand, $category, $variant, $volume, $consumer, $productId, $count = 1) {
    return ['Offer ID' => $id, 'Product ID' => $productId, 'Product Name' => $name, 'Brand' => $brand,
        'Category' => $category, 'Variation Type' => $variant, 'Volume' => $volume, 'Weight' => '', 'Package Count' => $count,
        'Packaging' => '', 'Sale Price' => 80000, 'Consumer Price' => $consumer, 'Price' => 80000, 'Actual Price' => '',
        'Status' => 'imported', 'Review Reason' => '', 'Channel Username' => 'testchannel', 'Channel' => 'testchannel',
        'Message ID' => 'msg-' . $id, 'Batch ID' => 'batch-1', 'Message Timestamp' => '2026-11-01T00:00:00+00:00',
        'Source Timestamp Basis' => '', 'Import Timestamp' => '2026-11-20T00:00:00+00:00', 'Original Message' => 'test',
        'Source Post URL' => '', 'Reference Snapshot ID' => '', 'Reference Match State' => '', 'Reference Match ID' => '',
        'Reference Price Role Hint' => '', 'Reference Decision ID' => '', 'Owner Decision ID' => '', 'Derived From Offer ID' => ''];
}
$products = [
    product_record('p_apply_full', 'چای سیاه احمد', 'احمد', 'چای', '', '500 گرم', 100000, 'offer-a1'),
    product_record('p_apply_exact', 'برنج هاشمی گیلان', '', 'برنج', '', '5 کیلوگرم', '', 'offer-a2'),
    product_record('p_multiple', 'شکر سفید دولیتل', 'دولیتل', 'شکر', '', '', 50000, 'offer-a3'),
    product_record('p_price_out', 'روغن آفتابگردان اویلا', 'اویلا', 'روغن', '', '1 لیتر', 200000, 'offer-a4'),
    product_record('p_lone_supply', 'قهوه فوری نسکافه', 'نسکافه', 'قهوه', '', '200 گرم', 100000, 'offer-a5'),
    product_record('p_low_sim', 'کاپوچینو فوری تیمز', 'تیمز', 'کافی میکس', '', '', 54000, 'offer-a6'),
    product_record('p_overridden', 'روغن زیتون اویلا', 'اویلا', 'روغن', '', '1 لیتر', 150000, 'offer-a8'),
    product_record('p_no_candidate', 'زعفران قائنات اصل', 'قائنات', 'زعفران', '', '', 800000, 'offer-a9'),
];
$offers = [
    offer_record('offer-a1', 'چای سیاه احمد', 'احمد', 'چای', '', '500 گرم', 100000, 'p_apply_full'),
    offer_record('offer-a2', 'برنج هاشمی گیلان', '', 'برنج', '', '5 کیلوگرم', '', 'p_apply_exact'),
    offer_record('offer-a3', 'شکر سفید دولیتل', 'دولیتل', 'شکر', '', '', 50000, 'p_multiple'),
    offer_record('offer-a4', 'روغن آفتابگردان اویلا', 'اویلا', 'روغن', '', '1 لیتر', 200000, 'p_price_out'),
    offer_record('offer-a5', 'قهوه فوری نسکافه', 'نسکافه', 'قهوه', '', '200 گرم', 100000, 'p_lone_supply'),
    offer_record('offer-a6', 'کاپوچینو فوری تیمز', 'تیمز', 'کافی میکس', '', '', 54000, 'p_low_sim'),
    offer_record('offer-a8', 'روغن زیتون اویلا', 'اویلا', 'روغن', '', '1 لیتر', 150000, 'p_overridden'),
    offer_record('offer-a9', 'زعفران قائنات اصل', 'قائنات', 'زعفران', '', '', 800000, 'p_no_candidate'),
];
$GLOBALS['r4_tables'] = [
    'Products' => molavi_domain_rows_from_records(molavi_domain_product_headers(), $products),
    'Offers' => molavi_domain_rows_from_records(molavi_domain_offer_headers(), $offers),
    'Shop' => [],
];
$byId = static fn($id) => array_values(array_filter(molavi_domain_records($GLOBALS['r4_tables']['Products']),
    static fn($r) => $r['Product ID'] === $id))[0];
$surfacedById = static fn($tick, $id) => array_values(array_filter($tick['surfaced'],
    static fn($r) => $r['product_id'] === $id))[0] ?? null;

/* The brand-conflict case is proven at evaluator level above (a second
 * same-name row with a different brand would make every exact-name
 * product multiple_candidates at tick level, so the tick fixtures keep
 * one row per name). p_overridden below proves the owner-rejection gate;
 * it is a DIFFERENT product from p_apply_full on purpose: two Products
 * rows with the same name+channel share offers in
 * molavi_domain_offers_for_product(), so the projection would pick the
 * other row's offer as latest and the receipt check would fail. That is
 * pre-existing backfill behaviour for duplicate products, not Rule 4. */
molavi_domain_tx('pipeline', static function (SQLite3 $db): void {
    molavi_domain_auto99_record_override($db, 'p_overridden', 'catalog_candidate', 'REF-011', 'wp:1', 1700000000);
});

/* --- Tick: dry-run writes nothing --- */
$beforeTables = molavi_domain_json($GLOBALS['r4_tables']);
$dry = molavi_domain_auto99_rule4_tick($now, true);
check($dry['scanned'], 8, 'dry-run scans the 8 undecided products');
check(array_column($dry['adopted'], 'product_id'), ['p_apply_full', 'p_apply_exact'], 'dry-run adopts exactly the two bar-passing products');
check($dry['adopted'][0]['reference_id'], 'REF-001', 'dry-run adopt reference');
check($dry['adopted'][0]['tier'], 'full_identity', 'dry-run adopt tier is full_identity');
check($dry['adopted'][1]['reference_id'], 'REF-006', 'dry-run exact-name adopt reference');
check($dry['adopted'][1]['tier'], 'exact_name', 'dry-run adopt tier is exact_name');
check($dry['adopted'][0]['explicit_regular'], 110000, 'dry-run adopt carries the explicit regular price');
$reasons = [];
foreach ($dry['surfaced'] as $s) $reasons[$s['product_id']] = $s['reason'];
check($reasons['p_multiple'], 'multiple_candidates', 'dry-run surfaces multiple candidates');
check($reasons['p_price_out'], 'price_outside_margin', 'dry-run surfaces price outside 5%');
check($reasons['p_lone_supply'], 'lone_supply_price', 'dry-run surfaces lone supply price (Q8)');
check($reasons['p_low_sim'], 'name_similarity_below_bar', 'dry-run surfaces similarity below 0.80');
check($reasons['p_overridden'], 'owner_rejected_reference', 'dry-run surfaces the owner-rejected reference');
check(($dry['skipped']['no_candidate'] ?? 0), 1, 'dry-run skips the product with no candidate at all');
check(molavi_domain_json($GLOBALS['r4_tables']), $beforeTables, 'dry-run leaves the sheets untouched');
check(molavi_domain_read('reference', static fn(SQLite3 $db) => count(molavi_domain_rows($db, 'SELECT * FROM reference_item_decisions'))), 0, 'dry-run records no decisions');
check(molavi_domain_read('reference', static fn(SQLite3 $db) => count(molavi_domain_rows($db, 'SELECT * FROM reference_product_matches'))), 0, 'dry-run records no kept matches');

/* --- Tick: dry-run with cap=1 defers the second adoption --- */
$capped = molavi_domain_auto99_rule4_tick($now, true, 1);
check(count($capped['adopted']), 1, 'cap=1 adopts one');
check(count($capped['deferred']), 1, 'cap=1 defers the second bar-passing product');
check($capped['deferred'][0]['product_id'], 'p_apply_exact', 'cap=1 defers the exact-name product');
check(($capped['skipped']['cap_reached'] ?? 0), 1, 'cap=1 counts the deferral');
check(molavi_domain_json($GLOBALS['r4_tables']), $beforeTables, 'capped dry-run leaves the sheets untouched');

/* --- Tick: write run adopts, then a second run adopts nothing new --- */
$write = molavi_domain_auto99_rule4_tick($now, false);
check(array_column($write['adopted'], 'product_id'), ['p_apply_full', 'p_apply_exact'], 'write run adopts the same two');
check_true(isset($write['adopted'][0]['decision_id']) && $write['adopted'][0]['decision_id'] !== '', 'write run records a decision id');
check($write['failures'], [], 'write run has no failures');
$exact = $byId('p_apply_full');
check($exact['Reference Match ID'], 'REF-001', 'write: match id on the card');
check($exact['Reference Snapshot ID'], $snapshotId, 'write: active snapshot id on the card');
check($exact['Reference Approval State'], 'approved_within_margin', 'write: approval state is approved_within_margin');
check($exact['Reference Price Role'], 'unit', 'write: price role unit');
check((float) $exact['Reference Price Change Percent'], 0.0, 'write: change percent 0 for exact agreement');
check_true($exact['Reference Price Checked At'] !== '', 'write: checked-at stamped');
check_true($exact['Reference Decision ID'] !== '', 'write: decision id on the card');
check($exact['Reference Review Reason'], '', 'write: review reason cleared');
$noPrice = $byId('p_apply_exact');
check($noPrice['Reference Match ID'], 'REF-006', 'write: exact-name match id on the card');
check($noPrice['Reference Approval State'], 'approved_compatible', 'write: exact-name approval state');
check($noPrice['Consumer Price'], '', 'write: no-price product never gains a price from the catalog');
$decisions = molavi_domain_read('reference', static fn(SQLite3 $db) => molavi_domain_rows($db, 'SELECT * FROM reference_item_decisions ORDER BY sequence'));
check(count($decisions), 2, 'write: two decision rows recorded');
check(array_column($decisions, 'choice'), ['match', 'match'], 'write: decisions are matches');
check(array_column($decisions, 'reference_id'), ['REF-001', 'REF-006'], 'write: decisions carry the reference ids');
check_true(str_contains($decisions[0]['note'], 'Auto99 rule 4'), 'write: decision note names Rule 4');
check_true(str_contains($decisions[0]['note'], '110000'), 'write: decision note carries the explicit regular price');
check($decisions[0]['decision_id'], $exact['Reference Decision ID'], 'write: card decision id is the recorded decision');
$kept = molavi_domain_read('reference', static fn(SQLite3 $db) => molavi_domain_rows($db, 'SELECT * FROM reference_product_matches ORDER BY product_id'));
check(count($kept), 2, 'write: two kept matches recorded');
check(array_column($kept, 'status'), ['active', 'active'], 'write: kept matches are active');
check(array_column($kept, 'match_basis'), ['backfill', 'backfill'], 'write: kept matches use basis backfill (writer enum has no auto99 value)');
check(array_column($kept, 'reference_id'), ['REF-006', 'REF-001'], 'write: kept matches carry the reference ids (ordered by product_id)');
check_true(molavi_domain_reference_match_is_trusted($kept[0]), 'write: kept match is trusted (decision row exists)');
check($byId('p_multiple')['Reference Match ID'], '', 'write: multiple-candidate product gains no match');
check($byId('p_price_out')['Reference Match ID'], '', 'write: outside-margin product gains no match');
check($byId('p_lone_supply')['Reference Match ID'], '', 'write: lone-supply product gains no match');
check($byId('p_low_sim')['Reference Match ID'], '', 'write: low-similarity product gains no match');
check($byId('p_overridden')['Reference Match ID'], '', 'write: owner-rejected product gains no match');
$again = molavi_domain_auto99_rule4_tick($now, false);
check($again['adopted'], [], 'second run adopts nothing');
check(($again['skipped']['already_matched'] ?? 0), 2, 'second run reports the two adopted products as already matched');
check(molavi_domain_read('reference', static fn(SQLite3 $db) => count(molavi_domain_rows($db, 'SELECT * FROM reference_item_decisions'))), 2, 'second run records no further decisions');

/* --- Tick: stale snapshot refuses to run (dry-run, no writes) --- */
$stale = molavi_domain_auto99_rule4_tick($now + 2 * 86400, true);
check($stale['scanned'], 0, 'stale snapshot scans nothing');
check(($stale['skipped']['snapshot_unavailable'] ?? 0), 1, 'stale snapshot reports snapshot_unavailable');

foreach (glob(MOLAVI_STATE_ROOT . '/*') as $file) unlink($file);
rmdir(MOLAVI_STATE_ROOT);
echo 'PASS native auto99 rule4 ' . $count . " cases\n";
