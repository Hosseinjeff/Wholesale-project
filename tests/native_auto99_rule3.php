<?php
/** Native harness: auto99 Rule 3 — unit/pack basis auto-default. */
declare(strict_types=1);
define('ABSPATH', '/synthetic/');
define('MOLAVI_STATE_ROOT', sys_get_temp_dir() . '/molavi-auto99-rule3-' . bin2hex(random_bytes(6)));
function add_action(...$args) {}
function add_filter(...$args) {}
foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-reference-parser', 'domain-reference-store', 'domain-products', 'domain-publisher', 'domain-product-derivation', 'domain-sheet-conflicts',
    'domain-reference-matching', 'domain-reference-reviews', 'domain-publication-recovery', 'domain-ai-review-model',
    'domain-sale-offers', 'domain-market-agreement', 'domain-auto99-basis'] as $file) {
    require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-' . $file . '.php';
}
$root = molavi_state_root();
foreach (['pipeline', 'reference'] as $store) {
    $db = new SQLite3($root . '/' . $store . '.sqlite3');
    $db->close();
}
$count = 0;
function rule3_same($actual, $expected, string $label): void {
    global $count;
    if (molavi_domain_json($actual) !== molavi_domain_json($expected)) {
        throw new RuntimeException($label . ' ' . molavi_domain_json(['actual' => $actual, 'expected' => $expected]));
    }
    $count++;
}
function rule3_true(bool $actual, string $label): void {
    global $count;
    if (!$actual) throw new RuntimeException($label);
    $count++;
}

/* --- Pure decision core --- */
$decideCases = [
    // [amount, packCount, regular, action, basis]
    [100000, 12, 150000, 'adopt_unit', 'unit'],        // unit margin 0.333, pack 0.944
    [1200000, 12, 150000, 'adopt_package', 'package'], // unit -7.0, pack unit-cost 100000 -> 0.333
    [130000, 2, 150000, 'surface_both', null],         // unit 0.133, pack 0.567
    [100000, 12, 105000, 'surface_neither', null],     // unit 0.048, pack 0.921
    [100000, 12, null, 'default_unit_no_regular', 'unit'],
    [88000, 12, 100000, 'adopt_unit', 'unit'],         // unit margin exactly 0.12 (band edge)
    [40000, 12, 100000, 'adopt_unit', 'unit'],         // unit margin exactly 0.60 (band edge)
    [89000, 12, 100000, 'surface_neither', null],      // unit margin 0.11, just below band
    [0, 12, 150000, 'surface_neither', null],          // no amount at all
    [80000, 1, 100000, 'adopt_unit', 'unit'],          // single unit: no pack reading
    [80000, 0, 100000, 'adopt_unit', 'unit'],          // unknown pack count: unit margin decides
    [200000, 12, 100000, 'surface_neither', null],     // amount above regular either way
];
foreach ($decideCases as $i => [$amount, $pack, $regular, $action, $basis]) {
    $d = molavi_domain_auto99_rule3_decide($amount, $pack, $regular);
    rule3_same($d['action'], $action, 'decide action/' . $i);
    rule3_same($d['basis'], $basis, 'decide basis/' . $i);
}
rule3_same(molavi_domain_auto99_rule3_unit_price(100001, 12, 'package'), 8333, 'pack unit price rounds half-up');
rule3_same(molavi_domain_auto99_rule3_unit_price(120000, 12, 'package'), 10000, 'pack unit price exact');
rule3_same(molavi_domain_auto99_rule3_unit_price(120000, 12, 'unit'), 120000, 'unit price is the amount');
[$lo, $hi] = molavi_domain_auto99_basis_band();
rule3_same([$lo, $hi], [0.12, 0.60], 'band reuses the market-agreement constants');

/* --- Tick fixtures: one basis case per class + gates --- */
$now = molavi_domain_timestamp('2026-11-30T12:00:00+00:00');
$msgAt = '2026-11-29T10:00:00+00:00';
$BASIS_REASON = 'supplier sale amount has no confirmed unit/package basis';
function rule3_offer(string $id, string $pid, string $name, int $amount, int $pack, $regular, string $reason, string $msgAt): array {
    return ['Offer ID' => $id, 'Product ID' => $pid, 'Product Name' => $name, 'Channel Username' => 'top_shop_rahimi',
        'Channel' => 'top_shop_rahimi', 'Sale Price' => 0, 'Consumer Price' => $regular, 'Price' => 0, 'Actual Price' => $regular,
        'Price Type' => 'needs_review', 'Currency' => 'IRT', 'Packaging' => $pack > 1 ? $pack . ' عددی' : '',
        'Volume' => '', 'Category' => '', 'Variation Type' => '', 'Stock Status' => 'Unknown', 'Description' => '',
        'Status' => 'needs_review', 'Review Reason' => $reason, 'Extraction Confidence Score' => 0.9, 'Confidence' => 0.9,
        'Message ID' => 'm-' . $id, 'Batch ID' => 'b1', 'Message Timestamp' => $msgAt,
        'Source Timestamp Basis' => 'supplier_channel_update', 'Forwarded By' => '', 'Import Timestamp' => $msgAt,
        'Original Message' => $name . ' ' . $amount, 'Package Price' => '', 'Min Qty' => 1,
        'Image File ID' => '', 'Image File Unique ID' => '', 'Brand' => '', 'Weight' => '',
        'Package Count' => $pack, 'Detected Price' => $amount, 'Source Post URL' => ''];
}
function rule3_product(string $pid, string $name, string $offerId, $regular): array {
    return ['Product ID' => $pid, 'Product Name' => $name, 'Channel Username' => 'top_shop_rahimi',
        'Sale Price' => '', 'Consumer Price' => $regular, 'Actual Price' => $regular, 'Latest Offer ID' => $offerId,
        'Source Post URL' => '', 'Original Message' => '', 'Previous Sale Price' => '', 'Package Count' => ''];
}
$offerHeaders = ['Offer ID', 'Product ID', 'Product Name', 'Channel Username', 'Channel', 'Sale Price', 'Consumer Price', 'Price', 'Actual Price', 'Price Type', 'Currency', 'Packaging', 'Volume', 'Category', 'Variation Type', 'Stock Status', 'Description', 'Status', 'Review Reason', 'Extraction Confidence Score', 'Confidence', 'Message ID', 'Batch ID', 'Message Timestamp', 'Source Timestamp Basis', 'Forwarded By', 'Import Timestamp', 'Original Message', 'Package Price', 'Min Qty', 'Image File ID', 'Image File Unique ID', 'Brand', 'Weight', 'Package Count', 'Detected Price', 'Source Post URL'];
$productHeaders = ['Product ID', 'Product Name', 'Channel Username', 'Sale Price', 'Consumer Price', 'Actual Price', 'Latest Offer ID', 'Source Post URL', 'Original Message', 'Previous Sale Price', 'Package Count'];
$offers = [
    rule3_offer('off-unit', 'p-unit', 'کالای واحد', 100000, 12, 150000, $BASIS_REASON, $msgAt),
    rule3_offer('off-pack', 'p-pack', 'کالای بسته', 1200000, 12, 150000, $BASIS_REASON, $msgAt),
    rule3_offer('off-both', 'p-both', 'کالای مبهم', 130000, 2, 150000, $BASIS_REASON, $msgAt),
    rule3_offer('off-neither', 'p-neither', 'کالای خراب', 100000, 12, 105000, $BASIS_REASON, $msgAt),
    rule3_offer('off-noreg', 'p-noreg', 'کالای بی‌قیمت', 100000, 12, '', $BASIS_REASON, $msgAt),
    rule3_offer('off-other', 'p-other', 'کالای دیگر', 100000, 12, 150000, 'supplier price changed', $msgAt),
    // Owner-set basis: another offer of the same product was already
    // confirmed as unit by the owner (see seeded decision below).
    rule3_offer('off-set', 'p-set', 'کالای ثبت‌شده', 100000, 12, 150000, $BASIS_REASON, $msgAt),
    rule3_offer('off-set-prior', 'p-set', 'کالای ثبت‌شده', 100000, 12, 150000, '', $msgAt),
    // Override: the owner rejected a unit inference for this product.
    rule3_offer('off-over', 'p-over', 'کالای ردشده', 100000, 12, 150000, $BASIS_REASON, $msgAt),
];
$offers[7]['Status'] = 'imported';
$offers[7]['Review Reason'] = '';
$products = [
    rule3_product('p-unit', 'کالای واحد', 'off-unit', 150000),
    rule3_product('p-pack', 'کالای بسته', 'off-pack', 150000),
    rule3_product('p-both', 'کالای مبهم', 'off-both', 150000),
    rule3_product('p-neither', 'کالای خراب', 'off-neither', 105000),
    rule3_product('p-noreg', 'کالای بی‌قیمت', 'off-noreg', ''),
    rule3_product('p-other', 'کالای دیگر', 'off-other', 150000),
    rule3_product('p-set', 'کالای ثبت‌شده', 'off-set', 150000),
    rule3_product('p-over', 'کالای ردشده', 'off-over', 150000),
];
$tables = [
    'Offers' => molavi_domain_rows_from_records($offerHeaders, $offers),
    'Products' => molavi_domain_rows_from_records($productHeaders, $products),
];
// Seed the gates: an owner confirm (price_role unit) for p-set via its
// prior offer, and an owner rejection of a unit inference for p-over.
molavi_domain_tx('pipeline', static function (SQLite3 $db): void {
    molavi_domain_sql($db, 'INSERT INTO ai_confirmation_decisions (decision_id,case_id,offer_id,signature,choice,fields_json,actor_id,note,created_at) VALUES (?,?,?,?,?,?,?,?,?)',
        ['dec-owner-set', 'ai:prior', 'off-set-prior', str_repeat('0', 64), 'confirm',
            molavi_domain_json(['sale_price' => 100000, 'actual_price' => 150000, 'package_count' => 12, 'min_qty' => 1, 'price_role' => 'unit', 'stock_status' => 'Unknown']),
            'wp:1', 'owner confirmed unit', 1790000000.0]);
    molavi_domain_auto99_record_override($db, 'p-over', 'basis', 'unit', 'wp:1', 1790000000);
});
rule3_true(molavi_domain_auto99_overridden(molavi_domain_db('pipeline'), 'p-over', 'basis', 'unit'), 'override gate reads a rejection');
rule3_true(!molavi_domain_auto99_overridden(molavi_domain_db('pipeline'), 'p-over', 'basis', 'package'), 'override gate is value-specific');

$calls = [];
$fakeApply = static function (array $case, array $payload, array $tables) use (&$calls): array {
    $calls[] = $payload;
    return ['decision_id' => 'dec-auto-' . $payload['offer_id'], 'derived_offer_id' => 'owner-confirm:dec-auto-' . $payload['offer_id']];
};

/* Dry run: classifies everything, writes nothing. */
$dry = molavi_domain_auto99_rule3_tick_tables((int) $now, $tables, true, 5, $fakeApply);
rule3_same($dry['scanned'], 7, 'dry scanned counts only basis cases');
rule3_same(count($calls), 0, 'dry run never calls apply');
rule3_same(count($dry['adopted']), 3, 'dry adopts unit + pack + no-regular default');
$byOffer = [];
foreach ($dry['adopted'] as $row) $byOffer[$row['offer_id']] = $row;
rule3_same($byOffer['off-unit']['basis'], 'unit', 'dry adopt unit');
rule3_same($byOffer['off-pack']['basis'], 'package', 'dry adopt pack');
rule3_same($byOffer['off-pack']['unit_sale_price'], 100000, 'dry pack unit price is amount/count');
rule3_same($byOffer['off-noreg']['basis'], 'unit', 'dry default unit with no regular');
rule3_same($byOffer['off-noreg']['decision'], 'default_unit_no_regular', 'dry default reason');
rule3_true($byOffer['off-unit']['decision_id'] === null, 'dry run records no decision');
rule3_same($dry['skipped'], ['surface_both_plausible' => 1, 'surface_neither_plausible' => 1, 'basis_already_set' => 1, 'override_unit' => 1], 'dry skip reasons');
$surfaced = [];
foreach ($dry['surfaced'] as $row) $surfaced[$row['offer_id']] = $row['reason'];
rule3_same($surfaced['off-both'], 'both_margins_plausible', 'both-plausible surfaces');
rule3_same($surfaced['off-neither'], 'neither_margin_plausible', 'neither-plausible surfaces');
rule3_same($surfaced['off-set'], 'basis_already_set', 'owner-set basis surfaces');
rule3_same($surfaced['off-over'], 'override_unit', 'rejected basis surfaces');

/* Real run with the fake apply: payloads are exactly the owner-confirm shape. */
$result = molavi_domain_auto99_rule3_tick_tables((int) $now, $tables, false, 5, $fakeApply);
rule3_same(count($calls), 3, 'real run applies the three adoptable cases');
rule3_same(count($result['adopted']), 3, 'real run adopted count');
$payloadByOffer = [];
foreach ($calls as $payload) $payloadByOffer[$payload['offer_id']] = $payload;
rule3_same($payloadByOffer['off-unit']['fields']['price_role'], 'unit', 'payload unit role');
rule3_same($payloadByOffer['off-unit']['fields']['sale_price'], 100000, 'payload unit sale price');
rule3_same($payloadByOffer['off-pack']['fields']['price_role'], 'package', 'payload pack role');
rule3_same($payloadByOffer['off-pack']['fields']['sale_price'], 100000, 'payload pack sale price is per-unit');
rule3_same($payloadByOffer['off-pack']['fields']['actual_price'], 150000, 'payload carries the current regular');
rule3_same($payloadByOffer['off-noreg']['fields']['actual_price'], '', 'payload omits a missing regular');
rule3_same($payloadByOffer['off-unit']['actor_id'], 'system:auto99-basis', 'payload actor');
rule3_same($payloadByOffer['off-unit']['choice'], 'confirm', 'payload choice');
rule3_true(str_contains($payloadByOffer['off-pack']['note'], 'auto99-basis'), 'payload note names the rule');
rule3_true(str_contains($payloadByOffer['off-pack']['note'], 'استنتاج‌شده'), 'pack adoption is flagged inferred');
rule3_same($result['adopted'][0]['decision_id'], 'dec-auto-' . $result['adopted'][0]['offer_id'], 'adopted carries the decision id');

/* Cap: only the first adoptable case is applied, the rest surface as capped. */
$calls = [];
$capped = molavi_domain_auto99_rule3_tick_tables((int) $now, $tables, false, 1, $fakeApply);
rule3_same(count($capped['adopted']), 1, 'cap limits adoptions');
rule3_same($capped['skipped']['cap_reached'] ?? 0, 2, 'cap surfaces the remainder');

/* Report hooks: digest + card lines name the rule and the evidence. */
$report = molavi_domain_auto99_rule3_report($result);
rule3_true(count($report['digest']) >= 3, 'digest covers adoptions');
rule3_true(str_contains($report['digest'][0], 'auto99-basis'), 'digest names the rule');
rule3_true(isset($report['card']['p-unit']), 'card line keyed by product');
rule3_true(str_contains($report['card']['p-both'] ?? '', 'نامشخص'), 'surfaced both-plausible gets a card line');

foreach (glob($root . '/*') as $file) unlink($file);
rmdir($root);
echo 'PASS native auto99 rule3 ' . $count . " checks\n";
