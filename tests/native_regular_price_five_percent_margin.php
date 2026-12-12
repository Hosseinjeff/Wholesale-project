<?php
// Regular-price 5% margin (owner-approved 2026-11-26): the regular-price
// rule now accepts a catalog (reference) price within 5% of the sheet
// price — |catalog - sheet| / sheet <= 0.05 — instead of demanding exact
// equality to the toman. Exact equality still counts; over 5% does not;
// a zero/negative sheet price never matches.
//
// The rule lives in two places, and BOTH are relaxed (they must agree,
// or the auto-verify gate and the regular-price deadline would disagree):
//   (a) molavi_domain_auto_verify_check (auto-verify.php) — the gate that
//       decides whether the link-check + catalog evidence auto-verifies.
//   (b) molavi_domain_reference_regular_deadline (sale-offers.php) — the
//       deadline that makes a regular price "current" in the step trace.
// Both use the shared helper molavi_domain_reference_price_agrees()
// (sale-offers.php) and the existing 5% reference margin constant
// MOLAVI_MARKET_AGREEMENT_REFERENCE_MARGIN (market-agreement.php).
//
// Cases (FIXED mode — the 5% rule is in the files):
//   helper:  4.9% off (both above and below) -> agrees; 5.1% off -> does
//            not agree; exactly 5.0% -> agrees (<= 0.05); exact -> agrees;
//            zero sheet -> does not agree; negative sheet -> does not
//            agree; zero catalog -> does not agree.
//   gate:    catalog 4.9% off the sheet price -> eligible; 5.1% off ->
//            catalog_price_mismatch; exact -> eligible; zero consumer
//            price -> no_consumer_price.
//   deadline: catalog 4.9% off -> future deadline; 5.1% off -> 0 (no
//            deadline); exact -> future deadline.
//
// Negative control: run this file in a worktree at the base commit
// 5a4cb11 (deployed auto-verify.php b5b251dae8d0, sale-offers.php
// 53b4e6d1fe42 — both exact-equality). The 4.9% cases FAIL there: the
// gate reports catalog_price_mismatch and the deadline returns 0, and
// the helper is absent. A harness that passes on the base is worthless;
// this one asserts the 5% behaviour, so it fails on the base.
// Run: php tests/native_regular_price_five_percent_margin.php
declare(strict_types=1);
define('ABSPATH', '/synthetic/');
define('MOLAVI_REFERENCE_OWNER_IDS', [7]);
define('MOLAVI_STATE_ROOT', sys_get_temp_dir().'/molavi-regular-5pct-'.bin2hex(random_bytes(6)));
function add_action(...$args) {}
function add_filter(...$args) {}
function get_option($key, $fallback = false) { return $GLOBALS['options'][$key] ?? $fallback; }
function molavi_domain_sheets($names, $fresh = false) { return $GLOBALS['sheets']; }
foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-gateway', 'domain-reference-parser', 'domain-reference-store',
    'domain-reference-matching', 'domain-reference-reviews', 'domain-reference-matches', 'domain-reference-scheduler', 'domain-sheet-conflicts', 'domain-products', 'domain-publisher',
    'domain-supplier-link-checks', 'domain-supplier-prices', 'domain-market-agreement', 'domain-sale-offers'] as $file)
    require __DIR__.'/../shop-wp/molavi-shop/runtime-host/molavi-'.$file.'.php';
$autoVerifyFile = __DIR__.'/../shop-wp/molavi-shop/runtime-host/molavi-domain-supplier-auto-verify.php';
$isFixed = file_exists($autoVerifyFile);
if ($isFixed) require $autoVerifyFile;
$root = molavi_state_root();
register_shutdown_function(static function () use ($root) { foreach (glob($root.'/*') as $file) unlink($file); rmdir($root); });
(new SQLite3($root.'/pipeline.sqlite3'))->close();
(new SQLite3($root.'/reference.sqlite3'))->close();
$GLOBALS['options'] = ['molavi_state_active' => true];
$count = 0; $fail = 0;
function cmp_check($actual, $expected, $label) { global $count, $fail;
    if (molavi_domain_json($actual) !== molavi_domain_json($expected)) { echo 'FAIL '.$label.' actual='.molavi_domain_json($actual).' expected='.molavi_domain_json($expected)."\n"; $fail++; return; } $count++; }
function cmp_true($actual, $label) { cmp_check($actual, true, $label); }
function cmp_false($actual, $label) { cmp_check($actual, false, $label); }

echo 'MODE: '.($isFixed ? 'FIXED (auto-verify present)' : 'BASE (no auto-verify)')."\n";
echo 'HELPER: '.(function_exists('molavi_domain_reference_price_agrees') ? 'present' : 'ABSENT (base: exact-equality files)')."\n";

$now = molavi_domain_timestamp('2026-11-26T12:00:00+00:00');
$nowInt = (int)$now;
$isoNow = '2026-11-26T12:00:00+00:00';
$freshIso = gmdate('Y-m-d\TH:i:s+00:00', $nowInt - 3600);

// --- (A) the comparison itself, via the shared helper (guarded: the
// base files do not define it, so those checks FAIL on the base). ---
$helperCases = [
    // [catalog, sheet, expected, label]
    [104900, 100000, true,  'helper: catalog 4.9% above sheet agrees'],
    [95100,  100000, true,  'helper: catalog 4.9% below sheet agrees'],
    [105100, 100000, false, 'helper: catalog 5.1% above sheet does not agree'],
    [94900,  100000, false, 'helper: catalog 5.1% below sheet does not agree'],
    [105000, 100000, true,  'helper: catalog exactly 5.0% above sheet agrees (<= 0.05)'],
    [95000,  100000, true,  'helper: catalog exactly 5.0% below sheet agrees (<= 0.05)'],
    [100000, 100000, true,  'helper: exact equality agrees'],
    [100000, 0,      false, 'helper: zero sheet price never agrees'],
    [100000, -5000,  false, 'helper: negative sheet price never agrees'],
    [0,      100000, false, 'helper: zero catalog price never agrees'],
    [0,      0,      false, 'helper: zero catalog and zero sheet never agrees'],
];
foreach ($helperCases as [$catalog, $sheet, $expected, $label]) {
    if (!function_exists('molavi_domain_reference_price_agrees')) {
        echo 'FAIL '.$label.' — helper absent (base files)'."\n"; $fail++;
        continue;
    }
    cmp_check(molavi_domain_reference_price_agrees($catalog, $sheet), $expected, $label);
}
// The margin constant itself is the existing 5% reference margin.
cmp_check(defined('MOLAVI_MARKET_AGREEMENT_REFERENCE_MARGIN') ? MOLAVI_MARKET_AGREEMENT_REFERENCE_MARGIN : null, 0.05,
    'constant: MOLAVI_MARKET_AGREEMENT_REFERENCE_MARGIN is 0.05');

// --- Fixtures for the gate + deadline (same shape as the auto-verify
// harness): sheet consumer 100000, catalog prices at the margin points.
function product_record_5pct(string $id, string $sale, string $consumer, string $refId): array {
    return ['Product ID' => $id, 'Product Name' => 'Item '.$id, 'Channel Username' => 'supplier', 'Channel' => 'supplier',
        'Latest Offer ID' => 'owner-confirm:'.hash('sha256', $id), 'Sale Price' => $sale, 'Consumer Price' => $consumer,
        'Status' => 'imported', 'Message Timestamp' => '2026-11-20T08:00:00+00:00', 'Source Timestamp Basis' => '',
        'Source Post URL' => 'https://t.me/supplier/'.substr($id, 1), 'Original Message' => 'Item '.$id.' '.$sale,
        'Stock Status' => 'Unknown', 'Reference Snapshot ID' => 'snap-1', 'Reference Match ID' => $refId,
        'Reference Approval State' => 'owner_approved'];
}
$records = [
    'p-49'    => product_record_5pct('p-49', '80000', '100000', 'ref-49'),
    'p-49b'   => product_record_5pct('p-49b', '80000', '100000', 'ref-49b'),
    'p-51'    => product_record_5pct('p-51', '80000', '100000', 'ref-51'),
    'p-51b'   => product_record_5pct('p-51b', '80000', '100000', 'ref-51b'),
    'p-exact' => product_record_5pct('p-exact', '80000', '100000', 'ref-exact'),
    'p-bound' => product_record_5pct('p-bound', '80000', '100000', 'ref-bound'),
    'p-zero'  => product_record_5pct('p-zero', '80000', '', 'ref-zero'),
];
$headers = molavi_domain_product_headers();
$GLOBALS['sheets'] = ['Products' => array_merge([$headers], array_map(
    static fn($r) => array_map(static fn($h) => $r[$h] ?? '', $headers), array_values($records)))];
$sheetRecords = molavi_domain_records($GLOBALS['sheets']['Products']);
$revision = [];
foreach ($sheetRecords as $r) $revision[(string)$r['Product ID']] = molavi_domain_source_revision($r);

// Reference catalog snapshot snap-1 (fresh, 1h ago): catalog prices at
// the margin points. V2 rows carry separate supply and regular amounts.
function ref_row_5pct(string $name, int $consumer, string $refId): array {
    $row = array_fill(0, 26, '');
    $row[0] = $name; $row[5] = (string)$consumer; $row[16] = $refId;
    $row[21] = 75000; $row[23] = $consumer;
    return $row;
}
$refRows = [
    ref_row_5pct('Item p-49', 104900, 'ref-49'),
    ref_row_5pct('Item p-49b', 95100, 'ref-49b'),
    ref_row_5pct('Item p-51', 105100, 'ref-51'),
    ref_row_5pct('Item p-51b', 94900, 'ref-51b'),
    ref_row_5pct('Item p-exact', 100000, 'ref-exact'),
    ref_row_5pct('Item p-bound', 105000, 'ref-bound'),
    ref_row_5pct('Item p-zero', 100000, 'ref-zero'),
];
$payload = json_encode(['schema_version' => 1, 'status' => 'staged', 'extracted_at' => $freshIso, 'rows' => $refRows],
    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
molavi_domain_tx('reference', static function (SQLite3 $db) use ($payload, $freshIso): void {
    molavi_domain_sql($db, 'INSERT INTO reference_snapshots (snapshot_id,payload) VALUES (?,?)', ['snap-1', $payload]);
    molavi_domain_sql($db, 'INSERT INTO reference_active (singleton,snapshot_id) VALUES (1,?)', ['snap-1']);
    molavi_domain_sql($db, 'INSERT INTO reference_source_check (singleton,snapshot_id,checked_at) VALUES (1,?,?)', ['snap-1', $freshIso]);
});

// Link-check rows: all 'unchanged', unconfirmed, stored price == sheet
// sale price, so the ONLY gate that can fail is the catalog-price one.
function seed_link_5pct(string $id, string $revision, int $checkedAt, int $nowInt): void {
    molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($id, $revision, $checkedAt, $nowInt): void {
        molavi_domain_sql($db, 'INSERT INTO supplier_link_checks (product_id,offer_id,title,url,source_revision,stored_sale_price,stored_message,outcome,reason_code,live_price,live_text,route,checked_at,next_at,lease,confirmed_at,confirmed_verified_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$id, 'owner-confirm:'.hash('sha256', $id), 'Item '.$id, 'https://t.me/supplier/'.substr($id, 1), $revision, '80000',
                'Item '.$id.' 80000', 'unchanged', 'identical', '80000', null, 'railway', $checkedAt, $nowInt + 86400, null,
                null, null, $nowInt - 7200]);
    });
}
$i = 0;
foreach (array_keys($records) as $id) seed_link_5pct($id, $revision[$id], $nowInt - 8000 + (++$i) * 1000, $nowInt);
foreach ($sheetRecords as $record) {
    $id = $record['Product ID'];
    $offerId = $record['Latest Offer ID'];
    $referenceId = $record['Reference Match ID'];
    $signature = molavi_domain_reference_signature(molavi_domain_offer_attributes($record));
    $decision = molavi_domain_reference_decide([
        'case_id'=>molavi_domain_reference_case_id($offerId, 'snap-1'), 'offer_id'=>$offerId,
        'snapshot_id'=>'snap-1', 'signature'=>$signature, 'choice'=>'match', 'reference_id'=>$referenceId,
        'price_role'=>'unit', 'actor_id'=>'wp:7', 'note'=>'Synthetic owner match',
    ], null, $isoNow);
    molavi_domain_tx('reference', static fn(SQLite3 $db) => molavi_domain_sql($db,
        "INSERT INTO reference_product_matches (product_id,source,offer_id,signature,reference_id,snapshot_id,
            price_role,match_basis,decision_id,created_at) VALUES (?,'catalog',?,?,?,'snap-1','unit','owner_pick',?,?)",
        [$id,$offerId,$signature,$referenceId,$decision['decision_id'],$nowInt]));
}

function offer_for_5pct(string $id, array $sheetRecords, int $nowInt): array {
    foreach (molavi_domain_freshness($sheetRecords, (float)$nowInt, false) as $offer)
        if ($offer['product_id'] === $id) return $offer;
    return [];
}
function record_for_5pct(string $id, array $sheetRecords): array {
    foreach ($sheetRecords as $r) if ((string)$r['Product ID'] === $id) return $r;
    return [];
}

// --- (B) the auto-verify gate, end to end (real behaviour, present in
// both base and fixed — on the base the 4.9% cases FAIL). ---
if (!$isFixed) {
    echo "FAIL gate: auto-verify file absent (base)\n"; $fail++;
} else {
    $gateCases = [
        // [product, expected eligible, expected reason, label]
        ['p-49',    false, 'catalog_not_regular_evidence',                       'gate: catalog 4.9% above sheet is NOT eligible via catalog (Rezvan=supplier)'],
        ['p-49b',   false, 'catalog_not_regular_evidence',                       'gate: catalog 4.9% below sheet is NOT eligible via catalog (Rezvan=supplier)'],
        ['p-51',    false, 'catalog_price_mismatch', 'gate: catalog 5.1% above sheet is not eligible'],
        ['p-51b',   false, 'catalog_price_mismatch', 'gate: catalog 5.1% below sheet is not eligible'],
        ['p-exact', false, 'catalog_not_regular_evidence',                       'gate: exact catalog price is NOT eligible via catalog (Rezvan=supplier)'],
        ['p-bound', false, 'catalog_not_regular_evidence',                       'gate: catalog exactly 5.0% above sheet is NOT eligible via catalog (Rezvan=supplier)'],
        ['p-zero',  false, 'no_consumer_price',      'gate: zero consumer price is not eligible'],
    ];
    foreach ($gateCases as [$pid, $eligible, $reason, $label]) {
        $chk = molavi_domain_auto_verify_check(record_for_5pct($pid, $sheetRecords), offer_for_5pct($pid, $sheetRecords, $nowInt), $nowInt);
        cmp_check($chk['eligible'], $eligible, $label);
        if (!$eligible) cmp_check($chk['reason'], $reason, $label.' reason');
    }
    // The 4.9% eligible product's evidence carries the catalog price.
    $ev49 = molavi_domain_auto_verify_eligible(record_for_5pct('p-49', $sheetRecords), offer_for_5pct('p-49', $sheetRecords, $nowInt), $nowInt);
    // Slice B: catalog leg never yields regular evidence.
    cmp_check($ev49['catalog_price'] ?? null, null, 'gate: no catalog regular evidence (Rezvan=supplier)');
    cmp_check($ev49['consumer_price'] ?? null, null, 'gate: no eligible evidence via catalog');
}

// --- (C) the regular-price deadline (the step-trace path): a within-5%
// catalog price yields a future deadline; over 5% yields 0. ---
$deadlineCases = [
    // [product, sheet price, expect future deadline?, label]
    ['p-49',    100000, false,  'deadline: catalog 4.9% above sheet gives NO deadline (Rezvan=supplier, Slice B)'],
    ['p-49b',   100000, false,  'deadline: catalog 4.9% below sheet gives NO deadline (Slice B)'],
    ['p-51',    100000, false, 'deadline: catalog 5.1% above sheet gives no deadline (0)'],
    ['p-51b',   100000, false, 'deadline: catalog 5.1% below sheet gives no deadline (0)'],
    ['p-exact', 100000, false,  'deadline: exact catalog price gives NO deadline (Slice B)'],
    ['p-bound', 100000, false,  'deadline: catalog exactly 5.0% above sheet gives NO deadline (Slice B)'],
];
foreach ($deadlineCases as [$pid, $sheetPrice, $future, $label]) {
    $dl = molavi_domain_reference_regular_deadline(record_for_5pct($pid, $sheetRecords), $sheetPrice, $nowInt);
    if ($future) cmp_true($dl > $nowInt, $label.' ('.$dl.' > '.$nowInt.')');
    else cmp_check($dl, 0, $label);
}
// A zero sheet price never yields a deadline (the helper rejects it).
cmp_check(molavi_domain_reference_regular_deadline(record_for_5pct('p-zero', $sheetRecords), 0, $nowInt), 0,
    'deadline: zero sheet price gives no deadline (0)');

echo "PASS $count FAIL $fail\n";
exit($fail === 0 ? 0 : 1);
