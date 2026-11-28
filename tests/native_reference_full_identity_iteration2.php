<?php
/** Full-identity matcher harness, iteration 2 (catalog-extraction items (b)+(c)):
 * (b) variant-absent supplier items must NOT identity-match every variant
 * of a brand; (c) stale (قدیم) rows must never auto-match through the
 * STRING tiers either (tier 0 already excluded them in iteration 1).
 * Run: php tests/native_reference_full_identity_iteration2.php
 * Negative control (pristine deployed base 2f3ed59): copy this file into a
 * 2f3ed59 worktree and run it there — the (b)/(c) new-behaviour assertions
 * must FAIL (old code auto-matches a lone variant / a stale string-tier
 * row), while the (iii)/(iv) regression assertions still PASS.
 * Sheet prices for the E items are harness placeholders: the assertions
 * check routing/reason, never price values, for those. */
declare(strict_types=1);
define('ABSPATH', '/synthetic/');
define('MOLAVI_REFERENCE_OWNER_IDS', [7]);
define('MOLAVI_STATE_ROOT', sys_get_temp_dir() . '/molavi-reference-full-identity2-' . bin2hex(random_bytes(6)));
function add_action(...$args) {}
function add_filter(...$args) {}
function get_option($key, $default = null) { return $GLOBALS['full_identity2_options'][$key] ?? $default; }
function update_option($key, $value, $autoload = false) { $GLOBALS['full_identity2_options'][$key] = $value; }

/* Sheets are stubbed in-memory (domain-connectors.php is NOT required, so no HTTP happens). */
function molavi_domain_sheets($names, $fresh = false, $unformatted = false) {
    $out = [];
    foreach ($names as $name) $out[$name] = $GLOBALS['full_identity2_tables'][$name] ?? [];
    return $out;
}
function molavi_domain_sheet_fields($name, $row, $headers, $values) {
    foreach ($values as $field => $value) $GLOBALS['full_identity2_tables'][$name][$row - 1][array_search($field, $headers, true)] = $value;
}

foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-gateway', 'domain-reference-parser',
    'domain-reference-store', 'domain-reference-matching', 'domain-products', 'domain-publisher',
    'domain-product-derivation', 'domain-sheet-conflicts', 'domain-jobs', 'domain-source-projection',
    'domain-sale-offers', 'domain-orders', 'domain-reference-reviews', 'domain-reference-scheduler',
    'domain-reference-backfill','domain-reference-matches'] as $file) require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-' . $file . '.php';

$root = molavi_state_root();
foreach (['pipeline', 'reference'] as $store) {
    $db = new SQLite3($root . '/' . $store . '.sqlite3');
    $db->close();
}
$count = 0;
$failures = [];
function check($actual, $expected, $label) {
    global $count, $failures;
    if (molavi_domain_json($actual) !== molavi_domain_json($expected))
        $failures[] = $label . ' ' . molavi_domain_json(['actual' => $actual, 'expected' => $expected]);
    $count++;
}
function check_true($actual, $label) { check($actual, true, $label); }

/* --- Fixtures: 21-column catalog rows (same cat() shape as iteration 1).
 * cat($raw, $clean, $code, $consumer, $brand, $category, $variant, $volume, $weight, $count).
 * Brand column is EMPTY for every Rezvan row: the brand is inferred from the title.
 * NOTE: the catalog variant column [11] is empty for ALL of these rows —
 * دودی/فلفل/بزرگ/کوچک live only in the title tokens. A rule keyed on the
 * variant column alone would fix nothing here; the iteration-2 rule is
 * keyed on the token sets (see molavi_domain_identity_agreement). */
function cat($raw, $clean, $code, $consumer, $brand, $category, $variant = '', $volume = '', $weight = '', $count = 0) {
    return [$raw, $clean, 'key-' . $code, 0, 0, $consumer, $count, '', $volume, $weight, 0,
        $variant, $brand, $category, '', 1, $code, 'TOMAN', 'rezvanpakhsh_woocommerce_store_api',
        'https://rezvanpakhsh.com/wp-json/wc/store/v1/products', '2026-11-26T00:00:00+00:00'];
}
$catalogMain = [
    cat('سس روژین هزارجزیره470گ(320ف)12ع', 'سس روژین هزارجزیره470 گرم', '26451', 320000, '', 'سس', '', '', '470 گرم', 12),
    cat('تن ماهی تحفه180گ(290ف)24ع ***(قدیم) (R150)', 'تن ماهی تحفه180 گرم', '12144', 290000, '', 'تن ماهی', '', '', '180 گرم', 24),
    cat('تن ماهی تحفه دودی180گ(334ف)24ع', 'تن ماهی تحفه دودی180 گرم', '25343', 334000, '', 'تن ماهی', '', '', '180 گرم', 24),
    cat('تن ماهی تحفه فلفل180گ(334ف)24ع', 'تن ماهی تحفه فلفل180 گرم', '25846', 334000, '', 'تن ماهی', '', '', '180 گرم', 24),
    cat('تن با لوبیا محفل230گ(260ف)24ع***', 'تن با لوبیا محفل230 گرم', '26121', 260000, '', 'کنسرو', '', '', '230 گرم', 24),
    cat('بیسکویت محفل شکلاتی 200 گرم', 'بیسکویت محفل شکلاتی 200 گرم', '22405', 0, '', 'بیسکویت', '', '', '200 گرم', 0),
    cat('کافی میکس تیمز(1*3)(بزرگ) 48ع20بسته***!', 'کافی میکس تیمز(1*3)(بزرگ) 48ع20بسته', '19957', 0, '', '', '', '', '', 0),
    cat('کافی میکس تیمز(1*3)(کوچک)20ع12بسته***!', 'کافی میکس تیمز(1*3)(کوچک)20ع12بسته', '20917', 0, '', '', '', '', '', 0),
    cat('کافی میکس تیمز(1*2)رژیمی 20تا12بسته***!', 'کافی میکس تیمز(1*2)رژیمی 20تا12بسته', '19956', 0, '', '', '', '', '', 0),
    cat('کافی میکس تیمز هات چاکلت20ع18بسته***!', 'کافی میکس تیمز هات چاکلت20ع18بسته', '19101', 0, '', '', '', '', '', 0),
    cat('انرژی زا بلک ولف1ل کلاسیک12ع**', 'انرژی زا بلک ولف1 لیتر کلاسیک', '22539', 0, '', '', '', '1 لیتر', '', 12),
    cat('نوشابه 1ل کیکس مکس آلبالو(199ف)6ع**', 'نوشابه 1ل کیکس مکس آلبالو', '26303', 199000, '', '', '', '1 لیتر', '', 6),
    cat('نوشابه 1ل کیکس مکس میکس بری(199ف)6ع**', 'نوشابه 1ل کیکس مکس میکس بری', '26305', 199000, '', '', '', '1 لیتر', '', 6),
    cat('نوشابه 1ل کیکس مکس بلوبری(199ف)6ع**', 'نوشابه 1ل کیکس مکس بلوبری', '26306', 199000, '', '', '', '1 لیتر', '', 6),
    cat('آبمیوه رانی هلو 24ع(95ف)**', 'آبمیوه رانی هلو 24ع', '22062', 95000, '', '', '', '', '', 24),
    cat('آبمیوه رانی انبه (95ف)24ع**', 'آبمیوه رانی انبه 24ع', '13098', 95000, '', '', '', '', '', 24),
    cat('آبمیوه رانی آناناس(100ف)24ع**', 'آبمیوه رانی آناناس 24ع', '13096', 100000, '', '', '', '', '', 24),
    cat('چای100گ شهرزاد عطری(289ف)24ع***', 'چای100گ شهرزاد عطری', '26352', 289000, '', '', '', '', '100 گرم', 24),
    cat('چای100گ شهرزاد ساده(289ف)24ع***', 'چای100گ شهرزاد ساده(289ف)24ع', '26351', 289000, '', '', '', '', '100 گرم', 24),
    cat('چای325گ شهرزاد فلزی عطری(مشکی)(1/028ف)6ع***', 'چای325گ شهرزاد فلزی عطری', '26354', 1028000, '', '', '', '', '325 گرم', 6),
    cat('تن ماهی گلکسی دودی180گ(310ف)24ع', 'تن ماهی گلکسی دودی180 گرم', '23637', 310000, '', 'تن ماهی', '', '', '180 گرم', 24),
    cat('تن ماهی گلکسی180گ(330ف)24ع**', 'تن ماهی گلکسی180 گرم', '12136', 330000, '', 'تن ماهی', '', '', '180 گرم', 24),
    cat('تن ماهی گلکسی شوید180گ(365ف)24ع', 'تن ماهی گلکسی شوید180 گرم', '21799', 365000, '', 'تن ماهی', '', '', '180 گرم', 24),
    cat('تن ماهی گلکسی فلفل180گ(365ف)24ع', 'تن ماهی گلکسی فلفل180 گرم', '21798', 365000, '', 'تن ماهی', '', '', '180 گرم', 24),
    cat('آبمیوه سن ایچ آلبالو 1 لیتر', 'آبمیوه سن ایچ آلبالو 1 لیتر', 'SANECH-A', 0, 'سن ایچ', '', '', '1 لیتر', '', 0),
    cat('آبمیوه سن ایچ آناناس 1 لیتر', 'آبمیوه سن ایچ آناناس 1 لیتر', 'SANECH-P', 0, 'سن ایچ', '', '', '1 لیتر', '', 0),
    cat('نوشابه گازدار کوکا 330 میلی لیتر', 'نوشابه گازدار کوکا 330 میلی لیتر', 'SODA', 0, 'کوکا', '', '', '330 میلی لیتر', '', 0),
    cat('تن ماهی شباب 180 گرم 24 عددی', 'تن ماهی شباب 180 گرم 24 عددی', 'SHABAB', 0, 'شباب', 'تن ماهی', '', '', '180 گرم', 24),
    cat('تن ماهی شیلتون رژیمی 180 گرم', 'تن ماهی شیلتون رژیمی 180 گرم', 'SHIL-180', 0, '', 'تن ماهی', 'رژیمی', '', '180 گرم', 24),
    cat('تن ماهی شیلتون 230 گرم', 'تن ماهی شیلتون 230 گرم', 'SHIL-230', 0, '', 'تن ماهی', '', '', '230 گرم', 24),
    cat('سرم ویتامین سی 30 میلی لیتر', 'سرم ویتامین سی 30 میلی لیتر', 'VITC-S', 0, '', '', '', '30 میلی لیتر', '', 0),
    cat('کرم صورت ویتامین سی 50 گرم', 'کرم صورت ویتامین سی 50 گرم', 'VITC-C', 0, '', '', '', '', '50 گرم', 0),
    cat('نودل شف هو قارچ و پنیر لیوانی 12ع', 'نودل شف هو قارچ و پنیر لیوانی 12ع', '25116', 100000, '', '', '', '', '', 12),
    cat('نودل شف هو گوشت لیوانی 12ع (قدیم)', 'نودل شف هو گوشت لیوانی 12ع', '26497', 100000, '', '', '', '', '', 12),
    cat('نودل شف هو مرغ لیوانی 12ع (قدیم)', 'نودل شف هو مرغ لیوانی 12ع', '26498', 100000, '', '', '', '', '', 12),
    cat('نودل شف هو سبزیجات لیوانی 12ع (قدیم)', 'نودل شف هو سبزیجات لیوانی 12ع', '26499', 100000, '', '', '', '', '', 12),
    cat('کافی میکس تیمز کاپوچینو20تا12بسته', 'کافی میکس تیمز کاپوچینو20تا12بسته', '19099', 0, '', '', '', '', '', 0),
];
/* تیمز rows with the parser fix applied (counts the old parser missed). */
$catalogFixed = $catalogMain;
foreach ($catalogFixed as &$row) {
    if ($row[16] === '19957') $row[6] = 48;
    if ($row[16] === '20917') $row[6] = 20;
    if ($row[16] === '19956') $row[6] = 20;
    if ($row[16] === '19101') $row[6] = 20;
    if ($row[16] === '19099') $row[6] = 20;
}
unset($row);
/* (b) re-priced تحفه triple: the plain row is price-out, دودی is the
 * ONLY price-agreed identity match — price alone would pick the wrong
 * variant for a supplier item that never said دودی. */
$catalogRepriced = $catalogMain;
foreach ($catalogRepriced as &$row) {
    if ($row[16] === '12144') $row[5] = 334000;
    if ($row[16] === '25343') $row[5] = 290000;
}
unset($row);
/* (b) exact plain + inexact variant, both price-agreed: a fresh plain
 * تحفه row (no قدیم) plus دودی at the same price. */
$catalogPlainPlusSmoky = [
    cat('تن ماهی تحفه180گ(290ف)24ع', 'تن ماهی تحفه180 گرم', '12144F', 290000, '', 'تن ماهی', '', '', '180 گرم', 24),
    cat('تن ماهی تحفه دودی180گ(290ف)24ع', 'تن ماهی تحفه دودی180 گرم', '25343', 290000, '', 'تن ماهی', '', '', '180 گرم', 24),
];
/* (c) isolated stale-row catalogs (string tiers only: brand-empty supplier). */
$catalogStaleOnly = [cat('نودل شف هو مرغ لیوانی 12ع (قدیم)', 'نودل شف هو مرغ لیوانی 12ع', '26498', 100000, '', '', '', '', '', 12)];
$catalogFreshOnly = [cat('نودل شف هو قارچ و پنیر لیوانی 12ع', 'نودل شف هو قارچ و پنیر لیوانی 12ع', '25116', 100000, '', '', '', '', '', 12)];
$catalogFreshPlusStale = [
    cat('نودل شف هو مرغ لیوانی 12ع', 'نودل شف هو مرغ لیوانی 12ع', '26498F', 100000, '', '', '', '', '', 12),
    cat('نودل شف هو مرغ لیوانی 12ع (قدیم)', 'نودل شف هو مرغ لیوانی 12ع', '26498', 100000, '', '', '', '', '', 12),
];

/* --- Fixtures: Products + Offers --- */
function product_record($id, $name, $brand, $category, $variant, $volume, $weight, $pack, $consumer, $offer) {
    return ['Product ID' => $id, 'Product Name' => $name, 'Brand' => $brand, 'Category' => $category,
        'Variation Type' => $variant, 'Volume' => $volume, 'Weight' => $weight, 'Package Count' => $pack, 'Packaging' => '',
        'Consumer Price' => $consumer, 'Sale Price' => 80000, 'Status' => 'imported', 'Latest Offer ID' => $offer,
        'Channel Username' => 'testchannel', 'Reference Match ID' => '', 'Reference Snapshot ID' => '',
        'Reference Approval State' => '', 'Reference Decision ID' => '', 'Reference Price Role' => '',
        'Reference Price Change Percent' => '', 'Reference Price Checked At' => '', 'Reference Review Reason' => ''];
}
function offer_record($id, $name, $brand, $category, $variant, $volume, $weight, $pack, $consumer, $productId) {
    return ['Offer ID' => $id, 'Product ID' => $productId, 'Product Name' => $name, 'Brand' => $brand,
        'Category' => $category, 'Variation Type' => $variant, 'Volume' => $volume, 'Weight' => $weight, 'Package Count' => $pack,
        'Packaging' => '', 'Sale Price' => 80000, 'Consumer Price' => $consumer, 'Price' => 80000, 'Actual Price' => '',
        'Status' => 'imported', 'Review Reason' => '', 'Channel Username' => 'testchannel', 'Channel' => 'testchannel',
        'Message ID' => 'msg-' . $id, 'Batch ID' => 'batch-1', 'Message Timestamp' => '2026-11-01T00:00:00+00:00',
        'Source Timestamp Basis' => '', 'Import Timestamp' => '2026-11-20T00:00:00+00:00', 'Original Message' => 'test',
        'Source Post URL' => '', 'Reference Snapshot ID' => '', 'Reference Match State' => '', 'Reference Match ID' => '',
        'Reference Price Role Hint' => '', 'Reference Decision ID' => '', 'Owner Decision ID' => '', 'Derived From Offer ID' => ''];
}
$products = [
    product_record('p_rojin', 'سس هزار جزیره روژین 470 گرم', 'روژین', 'سس', '', '', '470 گرم', '', 320000, 'o-rojin'),
    product_record('p_tohfeh', 'تن ماهی تحفه 180 گرم 24 عددی', 'تحفه', 'general', '', '', '180 گرم', 24, 290000, 'o-tohfeh'),
    product_record('p_tohfeh334', 'تن ماهی تحفه 180 گرم 24 عددی', 'تحفه', 'general', '', '', '180 گرم', 24, 334000, 'o-tohfeh334'),
    product_record('p_tohfeh_smoky', 'تن ماهی تحفه دودی 180 گرم 24 عددی', 'تحفه', 'general', 'دودی', '', '180 گرم', 24, 334000, 'o-tohfeh_smoky'),
    product_record('p_mahfel', 'تن و لوبیا محفل 230 گرم 24عددی', 'محفل', 'کنسرو', '', '', '230 گرم', 24, 290000, 'o-mahfel'),
    product_record('p_cappu20', 'کافی میکس تیمز کاپوچینو 20 عددی', 'تیمز', '', '', '', '', 20, '', 'o-cappu20'),
    product_record('p_b1', 'کافی میکس 1 3 تیمز 48 عددی', 'تیمز', '', '', '', '', 48, 100000, 'o-b1'),
    product_record('p_b2', 'کافی میکس 1 3 تیمز 20 عددی', 'تیمز', '', '', '', '', 20, 100000, 'o-b2'),
    product_record('p_b3', 'کافی میکس 1 2 تمیز 20 عددی', 'تمیز', '', '', '', '', 20, 100000, 'o-b3'),
    product_record('p_b3b', 'کافی میکس 1 2 تیمز 20 عددی', 'تیمز', '', '', '', '', 20, 100000, 'o-b3b'),
    product_record('p_b6', 'بلک ولف 1 لیتر 12 عددی', 'بلک ولف', '', '', '1 لیتر', '', 12, 100000, 'o-b6'),
    product_record('p_b7', 'کیکس مکس 1 لیتر', 'کیکس مکس', '', '', '1 لیتر', '', '', 199000, 'o-b7'),
    product_record('p_b10', 'آبمیوه رانی 4 طعم 24 عددی', 'رانی', '', '4 طعم', '', '', 24, 100000, 'o-b10'),
    product_record('p_b5', 'چای شهرزاد 400 گرم 10 عددی', 'شهرزاد', '', '', '', '400 گرم', 10, 100000, 'o-b5'),
    product_record('p_b9', 'تن ماهی گالکسی در زیتون 24 عددی', 'گالکسی', '', '', '', '', 24, 100000, 'o-b9'),
    product_record('p_b9b', 'تن ماهی گلکسی در زیتون 24 عددی', 'گلکسی', '', '', '', '', 24, 100000, 'o-b9b'),
    product_record('p_b9d', 'تن ماهی گالکسی در زیتون 24 عددی', '', 'تن ماهی', 'در زیتون', '', '', '', 100000, 'o-b9d'),
    product_record('p_b4', 'چای دوغزال 500 گرم 24 عددی', 'دوغزال', '', '', '', '', 24, 100000, 'o-b4'),
    product_record('p_seven', 'آبمیوه تتراپک سون 220 میل طعم آلبالو', 'سون', 'food', 'آلبالو', '220 میل', '', 36, 100000, 'o-seven'),
    product_record('p_blacklabel', 'آب جو بلک لیبل 12 عددی', 'بلک لیبل', 'general', '', '', '', 12, 100000, 'o-blacklabel'),
    product_record('p_khosh', 'تن ماهی خوش خوراک 24 عددی', 'خوش خوراک', 'تن ماهی', '', '', '', 24, 100000, 'o-khosh'),
    product_record('p_shilton', 'تن 120 گرم شیلتون 24 عددی', 'شیلتون', 'general', '', '', '120 گرم', 24, 100000, 'o-shilton'),
    product_record('p_vitc', 'ویتامین c', '', '', '', '', '', '', 100000, 'o-vitc'),
    product_record('p_chef_flat', 'نودل تخت شف هو 40 عددی', 'شف هو', '', '', '', '', 40, 100000, 'o-chef-flat'),
    product_record('p_chef_cup24', 'نودل شف هو لیوانی 24 عددی', 'شف هو', '', '', '', '', 24, 100000, 'o-chef-cup24'),
    product_record('p_chef_pepper', 'نودل شف هو فلفلی', 'شف هو', '', '', '', '', '', 100000, 'o-chef-pepper'),
    product_record('p_cappu', 'کاپوچینو تیمز', '', '', '', '', '', '', 100000, 'o-cappu'),
    product_record('p_teams_typo', 'کافی میکس 1 3 تیم 48 عددی', 'تیم', '', '', '', '', 48, 100000, 'o-teams-typo'),
    /* (c) string-tier cases: brand EMPTY, so tier 0 cannot fire and the
     * string tiers decide. The stale row is the only near-identical name. */
    product_record('p_chef_chicken', 'نودل شف هو مرغ لیوانی 12 عددی', '', '', '', '', '', 12, 100000, 'o-chef_chicken'),
    product_record('p_chef_chicken_noprice', 'نودل شف هو مرغ لیوانی 12 عددی', '', '', '', '', '', 12, '', 'o-chef_chicken_noprice'),
    product_record('p_chef_chicken_short', 'نودل شف هو لیوانی 12 عددی', '', '', '', '', '', 12, 100000, 'o-chef_chicken_short'),
    product_record('p_chef_mushroom', 'نودل شف هو قارچ و پنیر لیوانی 12 عددی', '', '', '', '', '', 12, 100000, 'o-chef_mushroom'),
];
$offers = [];
foreach ($products as $p) {
    $offers[] = offer_record('o-' . substr($p['Product ID'], 2), $p['Product Name'], $p['Brand'], $p['Category'],
        $p['Variation Type'], $p['Volume'], $p['Weight'], $p['Package Count'], $p['Consumer Price'], $p['Product ID']);
}
$byId = static fn($id) => array_values(array_filter($products, static fn($r) => $r['Product ID'] === $id))[0];
$offerById = static fn($id) => array_values(array_filter($offers, static fn($r) => $r['Offer ID'] === $id))[0];
$decideFor = static function (array $record, array $offer, array $catalog): array {
    $attrs = molavi_domain_offer_attributes($offer);
    $attrs['supplier_price'] = molavi_domain_py_value($offer['Price'] ?? null, molavi_domain_py_value($offer['Sale Price'] ?? null));
    return molavi_domain_reference_backfill_decide($record, molavi_domain_reference_candidates($attrs, $catalog, 20));
};
$candsFor = static function (array $offer, array $catalog): array {
    $attrs = molavi_domain_offer_attributes($offer);
    return molavi_domain_reference_candidates($attrs, $catalog, 20);
};
$identityFor = static function (array $offer, array $catalog) use ($candsFor): array {
    return array_values(array_filter($candsFor($offer, $catalog), static fn($c) => !empty($c['identity_match'])));
};
$candById = static function (array $cands, string $id): ?array {
    foreach ($cands as $c) if ((string) $c['reference_id'] === $id) return $c;
    return null;
};

/* --- (1) (b) THE HOLE: a lone variant row must not auto-match --- */
/* Supplier states no variant; the catalog has ONLY the دودی row, at an
 * agreeing price. Iteration 1 auto-matched it (tier-0, full_identity). */
$d = $decideFor($byId('p_tohfeh334'), $offerById('o-tohfeh334'), [$catalogMain[2]]);
check($d['matched'], false, '(b) lone variant row: a variant-absent item never auto-matches the only variant');
check_true($d['candidate'], '(b) lone variant row: it surfaces as an owner candidate');
check($d['reason'], 'identity_match_variant_undetermined', '(b) lone variant row: reason');
check($d['tier'], 'identity_candidate', '(b) lone variant row: tier');
check($d['reference_id'], '25343', '(b) lone variant row: reference id');
/* ...but the row still identity-matches for surfacing (it is a candidate,
 * not hidden), flagged inexact: the catalog asserts a variant (دودی) the
 * supplier never stated. */
$cands = $candsFor($offerById('o-tohfeh334'), [$catalogMain[2]]);
check_true($cands[0]['identity_match'], '(b) lone variant row: it still identity-matches for surfacing');
check($cands[0]['identity']['identity_exact'], false, '(b) lone variant row: identity_exact is false (extra token دودی)');
/* Control: the supplier DOES state the variant → the same row auto-matches. */
$d = $decideFor($byId('p_tohfeh_smoky'), $offerById('o-tohfeh_smoky'), [$catalogMain[2]]);
check_true($d['matched'], '(b) control: a stated دودی variant still auto-matches the دودی row');
check($d['tier'], 'full_identity', '(b) control: tier is full_identity');
check($d['reference_id'], '25343', '(b) control: reference id');
$cands = $candsFor($offerById('o-tohfeh_smoky'), [$catalogMain[2]]);
check_true($cands[0]['identity']['identity_exact'], '(b) control: a stated-and-agreeing variant is exact');

/* --- (2) (b) Price must not pick the wrong variant --- */
/* Re-priced triple: plain is price-out, دودی is the ONLY price-agreed
 * identity match. Iteration 1 auto-matched دودی on the price leg alone. */
$d = $decideFor($byId('p_tohfeh'), $offerById('o-tohfeh'), $catalogRepriced);
check($d['matched'], false, '(b) repriced triple: price agreement must not pick دودی for a variant-absent item');
check_true($d['candidate'], '(b) repriced triple: owner candidate');
check($d['reason'], 'identity_match_variant_undetermined', '(b) repriced triple: reason');
check($d['reference_id'], '25343', '(b) repriced triple: reference id');
/* Exactness does NOT promote a row out of ambiguity: a fresh exact plain
 * row plus an agreeing دودی row is still multiple (fail-closed). */
$d = $decideFor($byId('p_tohfeh'), $offerById('o-tohfeh'), $catalogPlainPlusSmoky);
check($d, ['matched' => false, 'reason' => 'multiple_identity_candidates', 'candidate_count' => 2], '(b) exact+inexact both price-agreed: still multiple, no promotion');

/* --- (3) (b) The stamp: exact vs inexact on the تحفه triple --- */
$cands = $candsFor($offerById('o-tohfeh'), $catalogMain);
check_true($candById($cands, '12144')['identity']['identity_exact'], '(b) stamp: plain 12144 is exact (token sets equal)');
check($candById($cands, '25343')['identity']['identity_exact'], false, '(b) stamp: دودی 25343 is inexact');
check($candById($cands, '25846')['identity']['identity_exact'], false, '(b) stamp: فلفل 25846 is inexact');
check_true($candById($cands, '12144')['identity_match'], '(b) stamp: 12144 still identity-matches');
check_true($candById($cands, '25343')['identity_match'], '(b) stamp: 25343 still identity-matches (surfacing unchanged)');
/* تیمز rows carry extra catalog words (بزرگ/کوچک/رژیمی) the supplier never
 * stated: inexact, but still candidates — the rule must not hide them. */
$cands = $candsFor($offerById('o-b1'), $catalogFixed);
check($candById($cands, '19957')['identity']['identity_exact'], false, '(b) stamp: تیمز 19957 is inexact (بزرگ extra) yet still a candidate');

/* --- (4) (b) Extraction junction --- */
$tohfehSupplier = ['name' => 'تن ماهی تحفه 180 گرم 24 عددی', 'brand' => 'تحفه', 'category' => 'general', 'variant' => '', 'package_count' => 24, 'volume' => '', 'weight' => '180 گرم'];
$r = molavi_domain_reference_candidate_match($tohfehSupplier, [$catalogMain[2]]);
check($r['state'], 'needs_review', '(b) junction lone variant: never a candidate');
check($r['reason'], 'variant_undetermined', '(b) junction lone variant: reason');
check(array_column($r['candidates'], 'reference_id'), ['25343'], '(b) junction lone variant: the row is returned for human confirmation');
$tohfehSmoky = $tohfehSupplier;
$tohfehSmoky['name'] = 'تن ماهی تحفه دودی 180 گرم 24 عددی';
$tohfehSmoky['variant'] = 'دودی';
$r = molavi_domain_reference_candidate_match($tohfehSmoky, [$catalogMain[2]]);
check($r['state'], 'candidate', '(b) junction control: a stated دودی variant still matches');
check($r['reason'], 'exact_compatible_identity', '(b) junction control: reason');
$r = molavi_domain_reference_candidate_match($tohfehSupplier, $catalogPlainPlusSmoky);
check($r['state'], 'needs_review', '(b) junction exact+inexact: ambiguous, never a single pick');
check($r['reason'], 'multiple_candidates', '(b) junction exact+inexact: reason');
check(array_column($r['candidates'], 'reference_id'), ['12144F', '25343'], '(b) junction exact+inexact: both rows listed for the owner');
/* Compatibility-only callers (refresh reconcile) keep the old behaviour:
 * the check asks whether a row drifted, not whether to assign a match. */
$r = molavi_domain_reference_candidate_match($tohfehSupplier, [$catalogMain[2]], [], ['compatibility_check' => true]);
check($r['state'], 'candidate', '(b) junction compatibility check: the opt-out preserves the old verdict');
check($r['reason'], 'exact_compatible_identity', '(b) junction compatibility check: reason');

/* --- (5) (c) Stale rows never auto-match through the string tiers --- */
/* Tier 1 (name_sim >= 0.92, price agrees, no identity match — brand
 * empty). Iteration 1 auto-matched this stale row as tier 'high'. */
$d = $decideFor($byId('p_chef_chicken'), $offerById('o-chef_chicken'), $catalogStaleOnly);
check($d['matched'], false, '(c) tier-1 stale: never auto-matches');
check_true($d['candidate'], '(c) tier-1 stale: surfaces as an owner candidate');
check($d['reason'], 'string_match_stale_packaging', '(c) tier-1 stale: reason');
check($d['tier'], 'identity_stale', '(c) tier-1 stale: tier');
check_true($d['stale_packaging'], '(c) tier-1 stale: stale flag carried');
check($d['reference_id'], '26498', '(c) tier-1 stale: reference id');
/* Tier 2 (0.80 <= sim < 0.92): the supplier name drops مرغ, so the
 * string is close but not near-exact. Same price_checked path as tier 1. */
$cands = $candsFor($offerById('o-chef_chicken_short'), $catalogStaleOnly);
$shortSim = $candById($cands, '26498')['name_similarity'];
check_true($shortSim >= 0.80 && $shortSim < 0.92, '(c) tier-2 stale: fixture sim is in the tier-2 band (' . $shortSim . ')');
$d = $decideFor($byId('p_chef_chicken_short'), $offerById('o-chef_chicken_short'), $catalogStaleOnly);
check($d['matched'], false, '(c) tier-2 stale: never auto-matches');
check_true($d['candidate'], '(c) tier-2 stale: surfaces as an owner candidate');
check($d['reason'], 'string_match_stale_packaging', '(c) tier-2 stale: reason');
check($d['reference_id'], '26498', '(c) tier-2 stale: reference id');
/* Tier 3 (no sheet price, near-exact name). Iteration 1 auto-matched
 * this stale row as tier 'exact_name'. */
$d = $decideFor($byId('p_chef_chicken_noprice'), $offerById('o-chef_chicken_noprice'), $catalogStaleOnly);
check($d['matched'], false, '(c) tier-3 stale: never auto-matches without a sheet price either');
check_true($d['candidate'], '(c) tier-3 stale: surfaces as an owner candidate');
check($d['reason'], 'string_match_stale_packaging', '(c) tier-3 stale: reason');
check($d['reference_id'], '26498', '(c) tier-3 stale: reference id');
/* Control: the same string-tier shape on a FRESH row still auto-matches. */
$d = $decideFor($byId('p_chef_mushroom'), $offerById('o-chef_mushroom'), $catalogFreshOnly);
check_true($d['matched'], '(c) control: a fresh row still auto-matches through tier 1');
check($d['tier'], 'high', '(c) control: tier is high');
check($d['reference_id'], '25116', '(c) control: reference id');
/* A stale row in a multi-candidate band still counts toward ambiguity
 * (fail-closed): fresh + stale twins at the same sim block each other. */
$d = $decideFor($byId('p_chef_chicken'), $offerById('o-chef_chicken'), $catalogFreshPlusStale);
check($d['matched'], false, '(c) fresh+stale band: nothing auto-matches');
check($d['reason'], 'multiple_high_candidates', '(c) fresh+stale band: the stale twin still counts toward ambiguity');
check($d['candidate_count'], 2, '(c) fresh+stale band: count is 2');

/* --- (6) (iii) Iteration-1 verified pairs still behave identically --- */
$d = $decideFor($byId('p_rojin'), $offerById('o-rojin'), $catalogMain);
check_true($d['matched'], '(iii) روژین still tier-0 auto-matches');
check($d['tier'], 'full_identity', '(iii) روژین tier');
check($d['reference_id'], '26451', '(iii) روژین reference id');
$d = $decideFor($byId('p_tohfeh'), $offerById('o-tohfeh'), $catalogMain);
check($d['matched'], false, '(iii) تحفه still never auto-matches (stale)');
check_true($d['candidate'], '(iii) تحفه still an owner candidate');
check($d['reason'], 'identity_match_stale_packaging', '(iii) تحفه reason unchanged');
check($d['reference_id'], '12144', '(iii) تحفه reference id');
$d = $decideFor($byId('p_mahfel'), $offerById('o-mahfel'), $catalogMain);
check($d['matched'], false, '(iii) محفل still never auto-matches (10.3% out)');
check($d['reason'], 'identity_match_price_outside_margin', '(iii) محفل reason unchanged');
check($d['reference_id'], '26121', '(iii) محفل reference id');
$d = $decideFor($byId('p_cappu20'), $offerById('o-cappu20'), $catalogMain);
check_true($d['candidate'], '(iii) کاپوچینو ۲۰ عددی تیمز still an owner candidate (no sheet price)');
check($d['reason'], 'identity_match_no_sheet_price', '(iii) کاپوچینو reason unchanged');
check($d['reference_id'], '19099', '(iii) کاپوچینو reference id');
$d = $decideFor($byId('p_b1'), $offerById('o-b1'), $catalogMain);
check($d, ['matched' => false, 'reason' => 'multiple_identity_candidates', 'candidate_count' => 2], '(iii) B1 current-shape still multiple (2)');
$d = $decideFor($byId('p_b1'), $offerById('o-b1'), $catalogFixed);
check($d['reason'], 'identity_match_no_catalog_price', '(iii) B1 fixed-shape reason unchanged');
check($d['reference_id'], '19957', '(iii) B1 fixed-shape reference id');
$d = $decideFor($byId('p_b2'), $offerById('o-b2'), $catalogFixed);
check($d['reason'], 'identity_match_no_catalog_price', '(iii) B2 fixed-shape reason unchanged');
check($d['reference_id'], '20917', '(iii) B2 fixed-shape reference id');
foreach (['current' => $catalogMain, 'fixed' => $catalogFixed] as $shape => $catalog) {
    $d = $decideFor($byId('p_b3'), $offerById('o-b3'), $catalog);
    check($d['reference_id'], '19956', "(iii) B3 $shape-shape reference id unchanged");
    $d = $decideFor($byId('p_b3b'), $offerById('o-b3b'), $catalog);
    check($d['reference_id'], '19956', "(iii) B3b $shape-shape reference id unchanged");
}
$d = $decideFor($byId('p_b6'), $offerById('o-b6'), $catalogMain);
check($d['reason'], 'identity_match_no_catalog_price', '(iii) B6 reason unchanged');
check($d['reference_id'], '22539', '(iii) B6 reference id');
$d = $decideFor($byId('p_b7'), $offerById('o-b7'), $catalogMain);
check($d, ['matched' => false, 'reason' => 'multiple_identity_candidates', 'candidate_count' => 3], '(iii) B7 still multiple (3)');
$d = $decideFor($byId('p_b10'), $offerById('o-b10'), $catalogMain);
check($d, ['matched' => false, 'reason' => 'multiple_identity_candidates', 'candidate_count' => 3], '(iii) B10 still multiple (3)');
/* Junction (iteration 1): رب خوشاب + آلوورا + تحفه stale, unchanged. */
$robRow = fn($count) => cat('رب خوشاب', 'رب خوشاب', 'ROB-KH', 0, '', '', '', '', '', $count);
$robSupplier = ['name' => 'رب خوشاب 12 عددی', 'brand' => '', 'category' => 'رب', 'variant' => '', 'package_count' => '', 'volume' => '', 'weight' => ''];
$r = molavi_domain_reference_candidate_match($robSupplier, [$robRow(0)]);
check($r['state'], 'candidate', '(iii) junction رب count-empty still a candidate');
$aloeRow = cat('نوشیدنی آلوورا ۱/۵ لیتر (۱۵۰ف)', 'نوشیدنی آلوورا 1.5 لیتر', 'ALOE', 150000, '', '', '', '1.5 لیتر', '', 0);
$aloeSupplier = ['name' => 'نوشيدنى آلوورا بر پايه عسل', 'brand' => '', 'category' => '', 'variant' => '', 'package_count' => 6, 'volume' => '1.5 لیتر', 'weight' => ''];
$r = molavi_domain_reference_candidate_match($aloeSupplier, [$aloeRow]);
check($r, ['state' => 'needs_review', 'reason' => 'no_compatible_reference', 'candidates' => []], '(iii) junction آلوورا still an honest non-match');
$r = molavi_domain_reference_candidate_match($tohfehSupplier, [$catalogMain[1]]);
check($r['state'], 'needs_review', '(iii) junction تحفه stale still never a candidate');
check($r['reason'], 'stale_packaging_reference', '(iii) junction تحفه stale reason unchanged');
check(array_column($r['candidates'], 'reference_id'), ['12144'], '(iii) junction تحفه stale row still returned for confirmation');

/* --- (7) (iv) All 15 false-positive guards still hold --- */
$guardCases = [
    'p_b5' => 'B5 شهرزاد 400g: only 100g/325g/تی‌بگ exist',
    'p_b9' => 'B9 گلکسی زیتون as written (گالکسی): unlisted misspelling never matches',
    'p_b9b' => 'B9b گلکسی زیتون fixed: no olive row exists',
    'p_b9d' => 'B9d گلکسی زیتون, brand empty: tokens alone cannot confirm it',
    'p_b4' => 'B4 دوغزال: zero rows of any kind in the snapshot',
    'p_seven' => 'سون 220ml: brand absent from the catalog',
    'p_blacklabel' => 'بلک لیبل: brand absent from the catalog',
    'p_khosh' => 'خوش خوراک tuna: brand absent from the catalog',
    'p_shilton' => 'شیلتون 120g: only 180g/230g rows exist (size conflict)',
    'p_vitc' => 'vitamin C: no brand, no form, no size — genuinely ambiguous',
    'p_chef_flat' => 'شف هو تخت 40 عددی: different form and pack',
    'p_chef_cup24' => 'شف هو لیوانی 24 عددی: catalog لیوانی is 12ع',
    'p_chef_pepper' => 'شف هو فلفلی: variant absent from the catalog',
    'p_cappu' => 'کاپوچینو تیمز bare: brand empty, no auto-match',
    'p_teams_typo' => 'تیم (unlisted): never identity-matches',
];
foreach ($guardCases as $id => $label) {
    $d = $decideFor($byId($id), $offerById('o-' . substr($id, 2)), $catalogMain);
    check($d['matched'], false, "guard $label: never auto-matches");
    check_true(empty($identityFor($offerById('o-' . substr($id, 2)), $catalogMain)), "guard $label: no full-identity match");
}

foreach (glob(MOLAVI_STATE_ROOT . '/*') as $file) unlink($file);
rmdir(MOLAVI_STATE_ROOT);
if ($failures) {
    echo 'FAIL native reference full identity iteration 2: ' . count($failures) . ' of ' . $count . " failed\n";
    foreach ($failures as $failure) echo ' - ' . $failure . "\n";
    exit(1);
}
echo 'PASS native reference full identity iteration 2 ' . $count . " cases\n";
