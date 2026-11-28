<?php
/** FIX-R2: auto-verify must not verify a legacy revision with no supplier price.
 *
 * The gap: molavi_domain_freshness never writes 'source' evidence for a
 * legacy revision — "there is no supplier price to verify (Sale Price
 * 0/empty/unparseable), so a 'source' evidence row here would claim a
 * price is current when there is none" (FIX-2). But the auto-verify
 * gate only checked that the stored sale price EQUALS the sheet Sale
 * Price, never that a price exists. Once the midday link-check seed
 * re-arms the 10 legacy check rows to their legacy:<hash> revisions,
 * the 4 with a consumer price (the three honey-aloe drinks and
 * کیکس مکس نقلی, live 2026-11-27 07:04) satisfy the FIX-1 link leg —
 * identical post, fresh check, offer consumer == sheet consumer — and
 * auto-verify would write 'auto' evidence for a revision that has no
 * supplier price, and confirm the link check out of the queue. That
 * short-circuits the G1 operator path (the verify button is disabled
 * for these rows until the owner types the price from the message).
 * The fix: the gate refuses when the primary revision is empty
 * (molavi_domain_source_revision_primary($record) === ''), the same
 * predicate freshness uses — reason 'no_supplier_price'.
 *
 * Cases (FIXED mode; all link checks 'identical', checked 1h ago):
 *   (a) r2-legacy-zero: sale '0', consumer 150000 (mirror of the live
 *       honey-aloe 1.5L row) -> NOT eligible, reason no_supplier_price.
 *   (b) r2-legacy-empty: sale '' (the one live row stored ''), consumer
 *       39800 (mirror of کیکس مکس نقلی) -> NOT eligible, same reason.
 *   (c) r2-priced-link: sale 80000, consumer 100000, primary revision
 *       -> eligible via the FIX-1 link leg (link leg intact).
 *   (d) r2-legacy-priced-after: the (a) shape with a real sale price
 *       typed (G1) -> primary revision takes over, eligible via the
 *       link leg. The operator path still flows.
 *   (e) r2-priced-noconsumer: sale 80000, no consumer price anywhere
 *       (the 20 no_reference_match items, live) -> NOT eligible,
 *       reason no_reference_match (guard passes; legs fail as before).
 *   Plus: a dry-run tick (5 scanned, 2 eligible, skipped
 *   no_supplier_price 2 + no_reference_match 1), and the one() write
 *   path ((a) writes nothing, (c) writes 'auto' evidence and
 *   confirms the link check).
 *
 * Negative control: on the unmodified 815d7e6 base (no
 * 'no_supplier_price' marker in the auto-verify source) the same file
 * reports the old behaviour — (a) and (b) are eligible via the link
 * leg, certifying a supplier price of '0'/''.
 * Run: php tests/native_fix_r2_legacy_no_price_guard.php
 */
declare(strict_types=1);
define('ABSPATH', '/synthetic/');
define('MOLAVI_REFERENCE_OWNER_IDS', [7]);
define('MOLAVI_STATE_ROOT', sys_get_temp_dir() . '/molavi-r2-noprice-' . bin2hex(random_bytes(6)));
function add_action(...$args) {}
function add_filter(...$args) {}
function get_option($key, $default = null) { return $GLOBALS['wiring_options'][$key] ?? $default; }
function update_option($key, $value, $autoload = false) { $GLOBALS['wiring_options'][$key] = $value; }
function molavi_domain_sheets($names, $fresh = false, $unformatted = false) {
    $out = [];
    foreach ($names as $name) $out[$name] = $GLOBALS['wiring_tables'][$name] ?? [];
    return $out;
}
function molavi_domain_sheet_fields($name, $row, $headers, $values) {
    foreach ($values as $field => $value) $GLOBALS['wiring_tables'][$name][$row - 1][array_search($field, $headers, true)] = $value;
}
function molavi_domain_sheet_cells($name, $updates) {
    foreach ($updates as $update) {
        if (!preg_match('/^([A-Z]+)(\\d+)$/D', $update['range'], $m)) throw new RuntimeException('unsupported range ' . $update['range']);
        $col = 0;
        foreach (str_split($m[1]) as $ch) $col = $col * 26 + (ord($ch) - 64);
        $GLOBALS['wiring_tables'][$name][(int) $m[2] - 1][$col - 1] = $update['values'][0][0];
    }
}
function molavi_domain_sheet_ensure($name, $headers) {
    if (empty($GLOBALS['wiring_tables'][$name])) $GLOBALS['wiring_tables'][$name] = [$headers];
}
function molavi_domain_sheet_append($name, $rows) {
    foreach ($rows as $row) $GLOBALS['wiring_tables'][$name][] = $row;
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

foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-gateway', 'domain-reference-parser',
    'domain-reference-store', 'domain-reference-matching', 'domain-reference-matches', 'domain-products', 'domain-publisher',
    'domain-product-derivation', 'domain-sheet-conflicts', 'domain-jobs', 'domain-source-projection',
    'domain-sale-offers', 'domain-orders', 'domain-reference-reviews', 'domain-reference-scheduler',
    'domain-reference-backfill', 'domain-supplier-link-checks', 'domain-supplier-prices',
    'domain-market-basalam', 'domain-market-prices', 'domain-market-sources',
    'domain-supplier-auto-verify'] as $file) require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-' . $file . '.php';

$root = molavi_state_root();
foreach (['pipeline', 'reference'] as $store) {
    $db = new SQLite3($root . '/' . $store . '.sqlite3');
    $db->close();
}
$count = 0;
$fail = 0;
function check($actual, $expected, $label) {
    global $count, $fail;
    if (molavi_domain_json($actual) !== molavi_domain_json($expected)) {
        echo 'FAIL ' . $label . ' actual=' . molavi_domain_json($actual) . ' expected=' . molavi_domain_json($expected) . "\n";
        $fail++;
        return;
    }
    $count++;
}
function check_true($actual, $label) { check($actual, true, $label); }
function cleanup() {
    global $root;
    foreach (glob($root . '/*') as $file) unlink($file);
    @rmdir($root);
}

$now = molavi_domain_timestamp('2026-11-26T12:00:00+00:00');
$nowInt = (int) $now;
$isoNow = '2026-11-26T12:00:00+00:00';
$msgIso = gmdate('Y-m-d\\TH:i:s+00:00', $nowInt - 3600);

/* --- Fixtures: Products + Offers --- */
function r2_product($id, $name, $offer, $sale, $consumer, $msg) {
    return ['Product ID' => $id, 'Product Name' => $name, 'Brand' => '', 'Category' => '',
        'Variation Type' => '', 'Volume' => '', 'Weight' => '', 'Package Count' => 1, 'Packaging' => '',
        'Consumer Price' => $consumer, 'Sale Price' => $sale, 'Status' => 'imported', 'Latest Offer ID' => $offer,
        'Channel Username' => 'supplier', 'Channel' => 'supplier', 'Message Timestamp' => $GLOBALS['msgIso'],
        'Source Timestamp Basis' => '', 'Reference Match ID' => '', 'Reference Snapshot ID' => '',
        'Reference Approval State' => '', 'Reference Decision ID' => '', 'Reference Price Role' => '',
        'Reference Price Change Percent' => '', 'Reference Price Checked At' => '', 'Reference Review Reason' => '',
        'Source Post URL' => 'https://t.me/supplier/54', 'Original Message' => $msg, 'Currency' => ''];
}
function r2_offer($id, $name, $productId, $sale, $consumer, $msg) {
    return ['Offer ID' => $id, 'Product ID' => $productId, 'Product Name' => $name, 'Brand' => '',
        'Category' => '', 'Variation Type' => '', 'Volume' => '', 'Weight' => '', 'Package Count' => 1,
        'Packaging' => '', 'Sale Price' => $sale, 'Consumer Price' => $consumer, 'Price' => $sale, 'Actual Price' => '',
        'Status' => 'imported', 'Review Reason' => '', 'Channel Username' => 'supplier', 'Channel' => 'supplier',
        'Message ID' => 'msg-' . $id, 'Batch ID' => 'batch-1', 'Message Timestamp' => $GLOBALS['msgIso'],
        'Source Timestamp Basis' => '', 'Import Timestamp' => '2026-11-20T00:00:00+00:00', 'Original Message' => $msg,
        'Source Post URL' => 'https://t.me/supplier/54', 'Reference Snapshot ID' => '', 'Reference Match State' => '',
        'Reference Match ID' => '', 'Reference Price Role Hint' => '', 'Reference Decision ID' => '',
        'Owner Decision ID' => '', 'Derived From Offer ID' => ''];
}
$GLOBALS['msgIso'] = $msgIso;
$aloeMsg = "نوشيدنى آلوورا بر پايه عسل ۱/۵ لیتر تعداد ۶ عددی\nقیمت مصرف کننده: 150000 تومان";
$products = [
    r2_product('r2-legacy-zero', 'نوشيدنى آلوورا بر پايه عسل ۱/۵ لیتر تعداد ۶ عددی',
        'a5d0caeba82845d3a21367928f5d4676:54:0', '0', '150000', $aloeMsg),
    r2_product('r2-legacy-empty', 'کیکس مکس نقلی :',
        'a5d0caeba82845d3a21367928f5d4676:55:0', '', '39800', 'کیکس مکس نقلی : قیمت مصرف کننده: 39800 تومان'),
    r2_product('r2-priced-link', 'برنج هاشمی گیلان', 'offer-r2-priced-link', '80000', '100000', 'برنج هاشمی گیلان 80000'),
    // (d): the (a) shape with a real sale price typed by the operator (G1).
    r2_product('r2-legacy-priced-after', 'نوشيدنى آلوورا بر پايه عسل ۱/۵ لیتر تعداد ۶ عددی',
        'a5d0caeba82845d3a21367928f5d4676:54:0', '80000', '150000', $aloeMsg),
    r2_product('r2-priced-noconsumer', 'زعفران قائنات', 'offer-r2-priced-noconsumer', '80000', '', 'زعفران قائنات 80000'),
];
$offers = [
    r2_offer('a5d0caeba82845d3a21367928f5d4676:54:0', 'نوشيدنى آلوورا بر پايه عسل ۱/۵ لیتر تعداد ۶ عددی',
        'r2-legacy-zero', '0', '150000', $aloeMsg),
    r2_offer('a5d0caeba82845d3a21367928f5d4676:55:0', 'کیکس مکس نقلی :', 'r2-legacy-empty', '', '39800',
        'کیکس مکس نقلی : قیمت مصرف کننده: 39800 تومان'),
    r2_offer('offer-r2-priced-link', 'برنج هاشمی گیلان', 'r2-priced-link', '80000', '100000', 'برنج هاشمی گیلان 80000'),
    r2_offer('a5d0caeba82845d3a21367928f5d4676:54:0', 'نوشيدنى آلوورا بر پايه عسل ۱/۵ لیتر تعداد ۶ عددی',
        'r2-legacy-priced-after', '80000', '150000', $aloeMsg),
    r2_offer('offer-r2-priced-noconsumer', 'زعفران قائنات', 'r2-priced-noconsumer', '80000', '', 'زعفران قائنات 80000'),
];
$GLOBALS['wiring_tables'] = [
    'Products' => molavi_domain_rows_from_records(molavi_domain_product_headers(), $products),
    'Offers' => molavi_domain_rows_from_records(molavi_domain_offer_headers(), $offers),
    'Shop' => [],
];
$sheetRecords = molavi_domain_records($GLOBALS['wiring_tables']['Products']);
$revision = [];
foreach ($sheetRecords as $r) $revision[(string)$r['Product ID']] = molavi_domain_source_revision($r);
$recordById = static fn($id) => array_values(array_filter(molavi_domain_records($GLOBALS['wiring_tables']['Products']),
    static fn($r) => $r['Product ID'] === $id))[0];
function offer_for(string $id, array $sheetRecords, int $nowInt): array {
    foreach (molavi_domain_freshness($sheetRecords, (float)$nowInt, false) as $offer)
        if ($offer['product_id'] === $id) return $offer;
    return [];
}
function r2_check(string $pid, array $sheetRecords, int $nowInt): array {
    global $recordById;
    return molavi_domain_auto_verify_check($recordById($pid), offer_for($pid, $sheetRecords, $nowInt), $nowInt);
}
function r2_eligible(string $pid, array $sheetRecords, int $nowInt): ?array {
    global $recordById;
    return molavi_domain_auto_verify_eligible($recordById($pid), offer_for($pid, $sheetRecords, $nowInt), $nowInt);
}

/* --- Seed link checks: all 'identical', checked 1h ago --- */
function seed_link(string $id, int $checkedAt, string $sale, string $revision): void {
    global $nowInt;
    molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($id, $checkedAt, $sale, $revision, $nowInt): void {
        molavi_domain_sql($db, 'INSERT INTO supplier_link_checks (product_id,offer_id,title,url,source_revision,stored_sale_price,stored_message,outcome,reason_code,live_price,live_text,route,checked_at,next_at,lease,confirmed_at,confirmed_verified_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$id, 'offer-' . $id, 'Item ' . $id, 'https://t.me/supplier/54', $revision, $sale,
                'Item ' . $id . ' ' . $sale, 'unchanged', 'identical', $sale, null, 'railway', $checkedAt, $nowInt + 86400, null,
                null, null, $nowInt - 7200]);
    });
}
seed_link('r2-legacy-zero', $nowInt - 3600, '0', $revision['r2-legacy-zero']);
seed_link('r2-legacy-empty', $nowInt - 3600, '', $revision['r2-legacy-empty']);
seed_link('r2-priced-link', $nowInt - 3600, '80000', $revision['r2-priced-link']);
seed_link('r2-legacy-priced-after', $nowInt - 3600, '80000', $revision['r2-legacy-priced-after']);
seed_link('r2-priced-noconsumer', $nowInt - 3600, '80000', $revision['r2-priced-noconsumer']);

$isFixed = str_contains(
    file_get_contents(__DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-supplier-auto-verify.php'),
    'no_supplier_price');
echo 'MODE: ' . ($isFixed ? 'FIXED (legacy no-price guard present)' : 'BASE 815d7e6 (negative control: no guard)') . "\n";

// Sanity: the legacy fixtures really carry legacy revisions, the priced ones primary.
check_true(str_starts_with($revision['r2-legacy-zero'], 'legacy:'), 'sanity: (a) revision is legacy-tagged');
check_true(str_starts_with($revision['r2-legacy-empty'], 'legacy:'), 'sanity: (b) revision is legacy-tagged');
check(molavi_domain_source_revision_primary($recordById('r2-legacy-zero')), '', 'sanity: (a) primary revision is empty');
check(molavi_domain_source_revision_primary($recordById('r2-legacy-empty')), '', 'sanity: (b) primary revision is empty');
check_true(!str_starts_with($revision['r2-priced-link'], 'legacy:'), 'sanity: (c) revision is primary');
check_true(!str_starts_with($revision['r2-legacy-priced-after'], 'legacy:'), 'sanity: (d) revision is primary after pricing');
check_true($revision['r2-legacy-priced-after'] !== $revision['r2-legacy-zero'], 'sanity: (d) pricing changes the revision');

if (!$isFixed) {
    // --- NEGATIVE CONTROL: on the base the price-less offers verify. ---
    $evZero = r2_eligible('r2-legacy-zero', $sheetRecords, $nowInt);
    check_true($evZero !== null, 'negative: (a) legacy sale-0 offer is eligible on the base (the bug)');
    check($evZero['leg'] ?? null, 'link_message', 'negative: (a) leg is link_message on the base');
    check($evZero['consumer_price'] ?? null, 150000, 'negative: (a) certifies consumer 150000 on the base');
    check($evZero['sale_price'] ?? null, '0', 'negative: (a) certifies a supplier price of 0 on the base');
    $evEmpty = r2_eligible('r2-legacy-empty', $sheetRecords, $nowInt);
    check_true($evEmpty !== null, 'negative: (b) legacy sale-empty offer is eligible on the base (the bug)');
    check($evEmpty['leg'] ?? null, 'link_message', 'negative: (b) leg is link_message on the base');
    check($evEmpty['sale_price'] ?? null, '', 'negative: (b) certifies an empty supplier price on the base');
    $evPriced = r2_eligible('r2-priced-link', $sheetRecords, $nowInt);
    check_true($evPriced !== null, 'negative: (c) priced control is eligible on the base');
    check($evPriced['leg'] ?? null, 'link_message', 'negative: (c) leg is link_message on the base');
    $chkNoCons = r2_check('r2-priced-noconsumer', $sheetRecords, $nowInt);
    check($chkNoCons['eligible'], false, 'negative: (e) priced no-consumer not eligible on the base');
    check($chkNoCons['reason'] ?? null, 'no_reference_match', 'negative: (e) reason is no_reference_match on the base');
    $dry = molavi_domain_auto_verify_tick($nowInt, $isoNow, true);
    check($dry['scanned'] ?? null, 5, 'negative: dry-run scans 5 on the base');
    check($dry['eligible_count'] ?? null, 4, 'negative: dry-run eligible 4 on the base (a, b, c, d)');
    check($dry['skipped'] ?? null, ['no_reference_match' => 1], 'negative: dry-run skips only (e) on the base');
    cleanup();
    echo 'NEGATIVE native FIX-R2 legacy no-price guard ' . $count . " cases (old behaviour on the base) FAIL $fail\n";
    exit($fail === 0 ? 0 : 1);
}

/* --- (a) legacy sale '0': no price to verify --- */
$chkZero = r2_check('r2-legacy-zero', $sheetRecords, $nowInt);
check($chkZero['eligible'], false, '(a) legacy sale-0 offer is NOT eligible');
check($chkZero['reason'] ?? null, 'no_supplier_price', '(a) reason is no_supplier_price');
check(r2_eligible('r2-legacy-zero', $sheetRecords, $nowInt), null, '(a) no evidence for the legacy sale-0 offer');

/* --- (b) legacy sale '': same --- */
$chkEmpty = r2_check('r2-legacy-empty', $sheetRecords, $nowInt);
check($chkEmpty['eligible'], false, '(b) legacy sale-empty offer is NOT eligible');
check($chkEmpty['reason'] ?? null, 'no_supplier_price', '(b) reason is no_supplier_price');

/* --- (c) priced control: FIX-1 link leg still works --- */
$evPriced = r2_eligible('r2-priced-link', $sheetRecords, $nowInt);
check_true($evPriced !== null, '(c) priced control is eligible');
check($evPriced['leg'] ?? null, 'link_message', '(c) leg is link_message');
check($evPriced['consumer_price'] ?? null, 100000, '(c) certifies consumer 100000');
check($evPriced['sale_price'] ?? null, '80000', '(c) supplier price is 80000');

/* --- (d) priced after G1: the operator path still flows --- */
$evAfter = r2_eligible('r2-legacy-priced-after', $sheetRecords, $nowInt);
check_true($evAfter !== null, '(d) priced-after-G1 offer is eligible');
check($evAfter['leg'] ?? null, 'link_message', '(d) leg is link_message');
check($evAfter['consumer_price'] ?? null, 150000, '(d) certifies consumer 150000');
check($evAfter['sale_price'] ?? null, '80000', '(d) supplier price is 80000');

/* --- (e) priced, no consumer price: the 20-item outcome is unchanged --- */
$chkNoCons = r2_check('r2-priced-noconsumer', $sheetRecords, $nowInt);
check($chkNoCons['eligible'], false, '(e) priced no-consumer not eligible');
check($chkNoCons['reason'] ?? null, 'no_reference_match', '(e) reason is still no_reference_match');

/* --- (f) dry-run tick --- */
$dry = molavi_domain_auto_verify_tick($nowInt, $isoNow, true);
check($dry['scanned'] ?? null, 5, '(f) dry-run scans 5');
check($dry['eligible_count'] ?? null, 2, '(f) dry-run eligible 2 (c, d)');
check($dry['skipped'] ?? null, ['no_supplier_price' => 2, 'no_reference_match' => 1], '(f) dry-run skips (a, b) as no_supplier_price and (e) as no_reference_match');

/* --- (g) one() write path: (a) writes nothing, (c) writes 'auto' evidence --- */
$oneZero = molavi_domain_auto_verify_one($recordById('r2-legacy-zero'), offer_for('r2-legacy-zero', $sheetRecords, $nowInt), $nowInt, $isoNow);
check($oneZero['ok'] ?? null, false, '(g) one() on (a) fails');
check($oneZero['reason'] ?? null, 'no_supplier_price', '(g) one() on (a) reason is no_supplier_price');
$evRowZero = molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_row($db,
    'SELECT * FROM supplier_price_evidence WHERE offer_id=?', ['r2-legacy-zero']));
check($evRowZero, null, '(g) no evidence row written for (a)');
$linkZero = molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_row($db,
    'SELECT * FROM supplier_link_checks WHERE product_id=?', ['r2-legacy-zero']));
check($linkZero['confirmed_at'] ?? null, null, '(g) link check for (a) stays unconfirmed');
$onePriced = molavi_domain_auto_verify_one($recordById('r2-priced-link'), offer_for('r2-priced-link', $sheetRecords, $nowInt), $nowInt, $isoNow);
check($onePriced['ok'] ?? null, true, '(g) one() on (c) succeeds');
check($onePriced['idempotent'] ?? null, false, '(g) one() on (c) is a real write');
$evRowPriced = molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_row($db,
    'SELECT * FROM supplier_price_evidence WHERE offer_id=?', ['r2-priced-link']));
check($evRowPriced['method'] ?? null, 'auto', '(g) evidence for (c) is method auto');
check($evRowPriced['source_revision'] ?? null, $revision['r2-priced-link'], '(g) evidence for (c) is for the primary revision');
$linkPriced = molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_row($db,
    'SELECT * FROM supplier_link_checks WHERE product_id=?', ['r2-priced-link']));
check_true($linkPriced['confirmed_at'] !== null, '(g) link check for (c) is confirmed');

cleanup();
echo 'PASS native FIX-R2 legacy no-price guard ' . $count . " cases FAIL $fail\n";
exit($fail === 0 ? 0 : 1);
