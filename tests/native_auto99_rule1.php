<?php
// Auto99 Rule 1 — supplier price_changed auto-adopt (owner directive
// 2026-11-30): when the link check verifies a NEW supplier price on the
// live post, adopt it and record the verification; report it (digest +
// card); the owner can override.
//
// Cases (FIXED mode):
//   Classify (pure gate):
//   (a) fresh 'changed' + live price + matching revision + stored == sheet
//       + live text states exactly one consumer price > new cost -> ADOPT
//       with the new regular (p1, محفل-shaped: 210000 -> 220000, regular
//       280000 -> 290000).
//   (b) fresh 'changed' + live text states NO consumer price -> ADOPT cost
//       only, existing regular kept (p2, رشته-shaped: 65000 -> 75000).
//   (c) stale check (>24h) -> stale_check. (d) no route -> no_route.
//   (e) no live_text -> no_live_text. (f) live_price missing -> no_live_price.
//   (g) revision mismatch -> revision_mismatch.
//   (h) stored sale != sheet sale -> sale_price_changed.
//   (i) owner previously rejected this exact value -> owner_override;
//       a DIFFERENT value for the same product still adopts.
//   (j) the one consumer price is <= new cost -> regular_le_cost.
//   (k) live text newly states out-of-stock -> out_of_stock.
//   (l) leased check -> link_check_leased. (m) confirmed check ->
//       link_check_confirmed. (n) outcome not 'changed' -> not_changed.
//   (o) no supplier price (sale 0) -> no_supplier_price.
//   Tick (in-memory sheet + SQLite ledger):
//   (p) dry-run writes NOTHING but reports all 9 would-adopt plans.
//   (q) live tick 1 adopts 5 (cap), 4 eligible over cap; sheet Sale /
//       Previous Sale / Consumer / Previous Consumer / Price Changed At
//       written + confirmed by re-read; evidence (method 'auto', actor
//       'system:auto-adopt', NEW revision) + history note naming the check
//       ref + old→new; publish job 'publish:auto99-price-adopt:*' queued;
//       accepted-price watch ('watching', baseline = live text) written;
//       link row stored_sale_price updated; 'auto_adopted' event recorded;
//       autopilot_log row (rule auto99_rule1, result 'adopted') written.
//   (r) live tick 2 adopts the remaining 4 (incl. the watch-conflict
//       product: adopt succeeds, watch untouched, watch_conflict true;
//       and the long-URL product: evidence note stays ≤1000 chars).
//   (s) live tick 3 adopts 0: adopted rows now fail closed on
//       revision_mismatch (their revision changed with the adoption).
//   (t) adopt_one aborts with sheet_changed when the sheet moved between
//       classification and the write.
//   (u) override helpers: overridden() false before / true after
//       record_override(); record is idempotent.
//
// Negative control: run this file in a worktree at the base commit
// bf1bee6 WITHOUT the fix (no molavi-domain-auto99-price-adopt.php):
// it PASSES by proving Rule 1 does NOT exist there — the tick,
// classify, adopt_one and override helpers are all absent. A harness
// that passes on the base is worthless; this one asserts the opposite there.
// Run: php tests/native_auto99_rule1.php
declare(strict_types=1);
define('ABSPATH', '/synthetic/');
define('MOLAVI_STATE_ROOT', sys_get_temp_dir().'/molavi-auto99-rule1-'.bin2hex(random_bytes(6)));
function add_action(...$args) {}
function add_filter(...$args) {}
function get_option($key, $fallback = false) { return $GLOBALS['options'][$key] ?? $fallback; }
function update_option($key, $value, $autoload = false) { $GLOBALS['options'][$key] = $value; }

/* Sheets are stubbed in-memory (domain-connectors.php is NOT required, so no HTTP happens). */
function molavi_domain_sheets($names, $fresh = false, $unformatted = false) {
    $out = [];
    foreach ($names as $name) $out[$name] = $GLOBALS['sheets'][$name] ?? [];
    return $out;
}
function molavi_domain_sheet_fields($name, $row, $headers, $fields) {
    foreach ($fields as $field => $value) $GLOBALS['sheets'][$name][$row - 1][array_search($field, $headers, true)] = $value;
}
foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-extraction', 'domain-reference-parser',
    'domain-reference-store', 'domain-reference-matching', 'domain-reference-scheduler', 'domain-sheet-conflicts',
    'domain-products', 'domain-publisher', 'domain-supplier-link-checks', 'domain-supplier-prices',
    'domain-sale-offers', 'domain-autopilot', 'domain-accepted-source-prices'] as $file)
    require __DIR__.'/../shop-wp/molavi-shop/runtime-host/molavi-'.$file.'.php';
$rule1File = __DIR__.'/../shop-wp/molavi-shop/runtime-host/molavi-domain-auto99-price-adopt.php';
$isFixed = file_exists($rule1File);
if ($isFixed) require $rule1File;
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

echo 'MODE: '.($isFixed ? 'FIXED (Rule 1 present)' : 'BASE bf1bee6 (negative control: no Rule 1)')."\n";

if (!$isFixed) {
    // --- NEGATIVE CONTROL: Rule 1 must not exist on the base. ---
    cmp_false(function_exists('molavi_domain_auto99_rule1_tick'), 'base: no rule1_tick function');
    cmp_false(function_exists('molavi_domain_auto99_rule1_classify'), 'base: no rule1_classify function');
    cmp_false(function_exists('molavi_domain_auto99_rule1_adopt_one'), 'base: no rule1_adopt_one function');
    cmp_false(function_exists('molavi_domain_auto99_overridden'), 'base: no auto99_overridden helper');
    cmp_false(function_exists('molavi_domain_auto99_record_override'), 'base: no auto99_record_override helper');
    cmp_false(function_exists('molavi_domain_auto99_ensure_overrides'), 'base: no auto99_ensure_overrides helper');
    echo "PASS $count FAIL $fail\n";
    exit($fail === 0 ? 0 : 1);
}

// --- FIXED mode fixtures ---
$now = molavi_domain_timestamp('2026-11-30T14:00:00+00:00');
$nowInt = (int)$now;
$isoNow = '2026-11-30T14:00:00+00:00';

// Live post texts in the real supplier format (see the 2026-11-29 changed-6
// probe: محفل 220000/290000, رشته آش 75000/no consumer).
function live_text(string $name, string $pack, int $sale, ?int $consumer, string $extra = ''): string {
    $out = $name.'،'.$pack."\n\nقیمت فروش ما: ".number_format($sale).' تومان'."\n\nقیمت مصرف کننده: "
        .($consumer === null ? 'ندارد' : number_format($consumer).' تومان');
    return $extra === '' ? $out : $out."\n\n".$extra;
}
function product_record(string $id, string $name, string $sale, string $consumer, string $message): array {
    return ['Product ID' => $id, 'Product Name' => $name, 'Channel Username' => 'supplier', 'Channel' => 'supplier',
        'Latest Offer ID' => 'offer-'.$id, 'Sale Price' => $sale, 'Consumer Price' => $consumer,
        'Status' => 'imported', 'Message Timestamp' => '2026-11-20T08:00:00+00:00', 'Source Timestamp Basis' => '',
        'Source Post URL' => 'https://t.me/supplier/'.substr($id, 1), 'Original Message' => $message,
        'Stock Status' => 'Unknown'];
}
$records = [];
$records['p1'] = product_record('p1', 'تن ماهی محفل', '210000', '280000',
    live_text('تن ماهی محفل', '۲۴ عددی', 210000, 290000));
$records['p2'] = product_record('p2', 'رشته آش حميد', '65000', '',
    live_text('رشته آش حميد', '۲۰ عددی', 65000, null));
$records['p3'] = product_record('p3', 'Item p3', '50000', '80000', 'Item p3 50000');
$records['p4'] = product_record('p4', 'Item p4', '50000', '80000', 'Item p4 50000');
$records['p5'] = product_record('p5', 'Item p5', '50000', '80000', 'Item p5 50000');
$records['p6'] = product_record('p6', 'Item p6', '50000', '80000', 'Item p6 50000');
$records['p7'] = product_record('p7', 'Item p7', '50000', '80000', 'Item p7 50000');
$records['p8'] = product_record('p8', 'Item p8', '215000', '300000', 'Item p8 215000');
$records['p9'] = product_record('p9', 'Item p9', '90000', '120000', 'Item p9 90000');
$records['p10'] = product_record('p10', 'Item p10', '210000', '280000',
    live_text('Item p10', '۲۴ عددی', 210000, 290000));
$records['p11'] = product_record('p11', 'تن ماهی محفل', '210000', '280000',
    live_text('تن ماهی محفل', '۲۴ عددی', 210000, 290000));
$records['p12'] = product_record('p12', 'Item p12', '50000', '80000', 'Item p12 50000');
$records['p13'] = product_record('p13', 'Item p13', '50000', '80000', 'Item p13 50000');
for ($i = 14; $i <= 18; $i++)
    $records['p'.$i] = product_record('p'.$i, 'Item p'.$i, '50000', '80000',
        live_text('Item p'.$i, '۲۴ عددی', 60000, 80000));
$records['p19'] = product_record('p19', 'Item p19', '50000', '80000',
    live_text('Item p19', '۲۴ عددی', 60000, 80000));
$records['p20'] = product_record('p20', 'Item p20', '50000', '80000',
    live_text('Item p20', '۲۴ عددی', 60000, 80000));
$records['p20']['Source Post URL'] = 'https://t.me/supplier/'.str_repeat('x', 1200);
// (o) legacy row with no supplier price: sale '0'.
$records['p21'] = product_record('p21', 'Item p21', '0', '', 'Item p21 legacy');
$headers = molavi_domain_product_headers();
$GLOBALS['sheets'] = ['Products' => array_merge([$headers], array_map(
    static fn($r) => array_map(static fn($h) => $r[$h] ?? '', $headers), array_values($records)))];
$sheetRecords = molavi_domain_records($GLOBALS['sheets']['Products']);
$revision = [];
foreach ($sheetRecords as $r) $revision[(string)$r['Product ID']] = molavi_domain_source_revision($r);
$byId = [];
foreach ($sheetRecords as $r) $byId[(string)$r['Product ID']] = $r;

// Link-check rows. p10's live text states consumer 200000 (<= live 220000
// is impossible here: the fixture uses sale 210000 -> live 220000 with
// consumer 200000 to trip regular_le_cost); p11's live text newly says ناموجود.
function seed_link(string $id, string $outcome, string $reason, ?int $checkedAt, string $sale, string $revision,
    ?string $livePrice = null, ?string $liveText = null, ?string $route = 'railway', ?int $confirmedAt = null,
    ?string $lease = null, ?string $storedMessage = null): void {
    global $nowInt, $byId;
    $record = $byId[$id];
    molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($id, $outcome, $reason, $checkedAt, $sale, $revision,
        $livePrice, $liveText, $route, $confirmedAt, $lease, $storedMessage, $record, $nowInt): void {
        molavi_domain_sql($db, 'INSERT INTO supplier_link_checks (product_id,offer_id,title,url,source_revision,stored_sale_price,stored_message,outcome,reason_code,live_price,live_text,route,checked_at,next_at,lease,confirmed_at,confirmed_verified_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$id, 'offer-'.$id, $record['Product Name'], $record['Source Post URL'], $revision, $sale,
                $storedMessage ?? $record['Original Message'], $outcome, $reason, $livePrice, $liveText, $route,
                $checkedAt, $nowInt + 3 * 86400, $lease, $confirmedAt, null, $nowInt - 7200]);
    });
}
seed_link('p1', 'changed', 'price_changed', $nowInt - 3600, '210000', $revision['p1'], '220000',
    live_text('تن ماهی محفل', '۲۴ عددی', 220000, 290000));
seed_link('p2', 'changed', 'price_changed', $nowInt - 3500, '65000', $revision['p2'], '75000',
    live_text('رشته آش حميد', '۲۰ عددی', 75000, null));
seed_link('p3', 'changed', 'price_changed', $nowInt - 90000, '50000', $revision['p3'], '60000',
    live_text('Item p3', '۲۴ عددی', 60000, 80000));
seed_link('p4', 'changed', 'price_changed', $nowInt - 600, '50000', $revision['p4'], '60000',
    live_text('Item p4', '۲۴ عددی', 60000, 80000), '');
seed_link('p5', 'changed', 'price_changed', $nowInt - 600, '50000', $revision['p5'], '60000', '');
seed_link('p6', 'changed', 'price_changed', $nowInt - 600, '50000', $revision['p6'], null,
    live_text('Item p6', '۲۴ عددی', 60000, 80000));
seed_link('p7', 'changed', 'price_changed', $nowInt - 600, '50000', 'deadbeefdeadbeef', '60000',
    live_text('Item p7', '۲۴ عددی', 60000, 80000));
seed_link('p8', 'changed', 'price_changed', $nowInt - 600, '210000', $revision['p8'], '220000',
    live_text('Item p8', '۲۴ عددی', 220000, 300000));
seed_link('p9', 'changed', 'price_changed', $nowInt - 600, '90000', $revision['p9'], '100000',
    live_text('Item p9', '۲۴ عددی', 100000, 120000));
seed_link('p10', 'changed', 'price_changed', $nowInt - 600, '210000', $revision['p10'], '220000',
    live_text('Item p10', '۲۴ عددی', 220000, 200000));
seed_link('p11', 'changed', 'price_changed', $nowInt - 600, '210000', $revision['p11'], '220000',
    live_text('تن ماهی محفل', '۲۴ عددی', 220000, 290000, 'ناموجود'));
seed_link('p12', 'changed', 'price_changed', $nowInt - 600, '50000', $revision['p12'], '60000',
    live_text('Item p12', '۲۴ عددی', 60000, 80000), 'railway', null, 'lease-abc');
seed_link('p13', 'changed', 'price_changed', $nowInt - 600, '50000', $revision['p13'], '60000',
    live_text('Item p13', '۲۴ عددی', 60000, 80000), 'railway', $nowInt - 300);
for ($i = 14; $i <= 18; $i++)
    seed_link('p'.$i, 'changed', 'price_changed', $nowInt - 3600 + ($i - 14) * 100, '50000', $revision['p'.$i], '60000',
        live_text('Item p'.$i, '۲۴ عددی', 60000, 80000));
seed_link('p19', 'changed', 'price_changed', $nowInt - 2900, '50000', $revision['p19'], '60000',
    live_text('Item p19', '۲۴ عددی', 60000, 80000));
seed_link('p20', 'changed', 'price_changed', $nowInt - 2800, '50000', $revision['p20'], '60000',
    live_text('Item p20', '۲۴ عددی', 60000, 80000));
seed_link('p21', 'changed', 'price_changed', $nowInt - 600, '0', $revision['p21'], '60000',
    live_text('Item p21', '۲۴ عددی', 60000, 80000));
// An uncheckable row (for the not_changed classify check) + a pending
// accepted-price watch on p19 (for the watch-conflict check).
molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($nowInt, $byId): void {
    molavi_domain_sql($db, 'INSERT INTO supplier_link_checks (product_id,offer_id,title,url,source_revision,stored_sale_price,stored_message,outcome,reason_code,live_price,live_text,route,checked_at,next_at,lease,confirmed_at,confirmed_verified_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        ['p-uncheckable', 'offer-p-uncheckable', 'Item p-uncheckable', 'https://t.me/supplier/x', 'rev-x', '50000',
            'Item p-uncheckable 50000', 'uncheckable', 'fetch_failed', null, null, null, $nowInt - 600, $nowInt + 3600, null, null, null, $nowInt - 7200]);
    molavi_domain_accepted_price_watch_ensure($db);
    molavi_domain_sql($db, "INSERT INTO accepted_price_watches
        (product_id,offer_id,post_key,reference_id,snapshot_id,requested_at,catalogue_price,state,baseline_text,source_checked_at,applied_at,regular_price)
        VALUES (?,?,?,?,?,?,?,'pending',?,0,NULL,0)",
        ['p19', 'offer-p19', 'supplier:19', 'ref-p19', 'snap-1', $nowInt - 7200, 80000, $byId['p19']['Original Message']]);
});
function db_row(string $store, string $sql, array $params = []): ?array {
    return molavi_domain_read($store, static fn(SQLite3 $db) => molavi_domain_row($db, $sql, $params));
}
function db_count(string $store, string $sql, array $params = []): int {
    return (int)(db_row($store, $sql, $params)['n'] ?? 0);
}
function check_row(string $id): array {
    return db_row('pipeline', 'SELECT * FROM supplier_link_checks WHERE product_id=?', [$id]) ?? [];
}
function sheet_record(string $id): array {
    foreach (molavi_domain_records($GLOBALS['sheets']['Products'] ?? []) as $r)
        if ((string)$r['Product ID'] === $id) return $r;
    return [];
}

// Autopilot tables (log/holds) must exist before the dry-run asserts on them.
molavi_domain_autopilot_ensure_tables();

// --- (u) override helpers ---
molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($nowInt): void {
    cmp_false(molavi_domain_auto99_overridden($db, 'p9', 'price_adopt', '100000'), '(u) no override before record');
    molavi_domain_auto99_record_override($db, 'p9', 'price_adopt', '100000', 'wp:1', $nowInt);
    cmp_true(molavi_domain_auto99_overridden($db, 'p9', 'price_adopt', '100000'), '(u) override recorded');
    molavi_domain_auto99_record_override($db, 'p9', 'price_adopt', '100000', 'wp:1', $nowInt);
    cmp_true(molavi_domain_auto99_overridden($db, 'p9', 'price_adopt', '100000'), '(u) record_override idempotent');
    cmp_false(molavi_domain_auto99_overridden($db, 'p9', 'price_adopt', '110000'), '(u) different value not overridden');
    cmp_false(molavi_domain_auto99_overridden($db, 'p9', 'case_resolve', '100000'), '(u) different rule not overridden');
});

// --- (a)–(o) classify ---
$classify = static fn(string $id, array $overrides = []) =>
    molavi_domain_auto99_rule1_classify($byId[$id], check_row($id), $nowInt, $overrides);
$g = $classify('p1');
cmp_true($g['eligible'], '(a) p1 eligible');
cmp_check($g['plan']['new_sale'] ?? null, 220000, '(a) p1 new sale 220000');
cmp_check($g['plan']['new_regular'] ?? null, 290000, '(a) p1 new regular 290000');
cmp_true($g['plan']['regular_proven'] ?? false, '(a) p1 regular proven');
cmp_check($g['plan']['check_ref'] ?? null, 'link-check:p1@'.($nowInt - 3600), '(a) p1 check ref');
$g = $classify('p2');
cmp_true($g['eligible'], '(b) p2 eligible');
cmp_check($g['plan']['new_sale'] ?? null, 75000, '(b) p2 new sale 75000');
cmp_check($g['plan']['new_regular'] ?? null, 0, '(b) p2 regular kept (0)');
cmp_false($g['plan']['regular_proven'] ?? true, '(b) p2 regular not proven');
cmp_check($classify('p3')['reason'], 'stale_check', '(c) p3 stale_check');
cmp_check($classify('p4')['reason'], 'no_route', '(d) p4 no_route');
cmp_check($classify('p5')['reason'], 'no_live_text', '(e) p5 no_live_text');
cmp_check($classify('p6')['reason'], 'no_live_price', '(f) p6 no_live_price');
cmp_check($classify('p7')['reason'], 'revision_mismatch', '(g) p7 revision_mismatch');
cmp_check($classify('p8')['reason'], 'sale_price_changed', '(h) p8 sale_price_changed');
cmp_check($classify('p9', ['100000'])['reason'], 'owner_override', '(i) p9 owner_override');
cmp_true($classify('p9', ['110000'])['eligible'], '(i) p9 different value still adopts');
cmp_check($classify('p10')['reason'], 'regular_le_cost', '(j) p10 regular_le_cost');
cmp_check($classify('p11')['reason'], 'out_of_stock', '(k) p11 out_of_stock');
cmp_check($classify('p12')['reason'], 'link_check_leased', '(l) p12 link_check_leased');
cmp_check($classify('p13')['reason'], 'link_check_confirmed', '(m) p13 link_check_confirmed');
cmp_check(molavi_domain_auto99_rule1_classify($byId['p1'], check_row('p-uncheckable'), $nowInt)['reason'], 'not_changed', '(n) uncheckable not_changed');
cmp_check($classify('p21')['reason'], 'no_supplier_price', '(o) p21 no_supplier_price');
cmp_check(molavi_domain_auto99_rule1_classify([], check_row('p1'), $nowInt)['reason'], 'no_product', '(o) empty record no_product');

// --- (p) dry-run writes NOTHING ---
$sheetBefore = $GLOBALS['sheets'];
$dry = molavi_domain_auto99_rule1_tick($nowInt, true);
cmp_true($dry['ok'], '(p) dry-run ok');
cmp_true($dry['dry_run'], '(p) dry-run flag');
cmp_check($dry['scanned'], 21, '(p) dry-run scanned 21 changed rows');
cmp_check($dry['adopted_count'], 9, '(p) dry-run would adopt 9');
cmp_check($dry['skipped'], ['stale_check' => 1, 'no_route' => 1, 'no_live_text' => 1, 'no_live_price' => 1,
    'revision_mismatch' => 1, 'sale_price_changed' => 1, 'owner_override' => 1, 'regular_le_cost' => 1,
    'out_of_stock' => 1, 'link_check_leased' => 1, 'link_check_confirmed' => 1, 'no_supplier_price' => 1], '(p) dry-run skip reasons');
cmp_check($GLOBALS['sheets'], $sheetBefore, '(p) dry-run sheet untouched');
cmp_check(db_count('pipeline', 'SELECT COUNT(*) n FROM supplier_price_evidence'), 0, '(p) dry-run no evidence');
cmp_check(db_count('pipeline', 'SELECT COUNT(*) n FROM jobs'), 0, '(p) dry-run no jobs');
cmp_check(db_count('pipeline', 'SELECT COUNT(*) n FROM autopilot_log'), 0, '(p) dry-run no autopilot_log');
cmp_check(db_count('pipeline', "SELECT COUNT(*) n FROM supplier_link_check_events WHERE kind='auto_adopted'"), 0, '(p) dry-run no events');

// --- (t) adopt_one aborts when the sheet moved ---
$staleRecord = $byId['p1'];
$GLOBALS['sheets']['Products'][1][array_search('Sale Price', $headers, true)] = '999999';
$t = molavi_domain_auto99_rule1_adopt_one($staleRecord, check_row('p1'), $nowInt);
cmp_false($t['ok'], '(t) adopt_one refuses a moved sheet');
cmp_check($t['reason'], 'sheet_changed', '(t) adopt_one reason sheet_changed');
$GLOBALS['sheets'] = $sheetBefore;

// --- (q) live tick 1: cap 5, oldest first ---
$tick1 = molavi_domain_auto99_rule1_tick($nowInt, false, 5);
cmp_true($tick1['ok'], '(q) tick1 ok');
cmp_check($tick1['scanned'], 21, '(q) tick1 scanned 21');
cmp_check($tick1['adopted_count'], 5, '(q) tick1 adopted 5 (cap)');
cmp_check(array_column($tick1['adopted'], 'product_id'), ['p1', 'p14', 'p15', 'p2', 'p16'], '(q) tick1 adopted oldest first');
cmp_check(count($tick1['eligible_over_cap']), 4, '(q) tick1 4 over cap');
cmp_check($tick1['skipped']['owner_override'] ?? 0, 1, '(q) tick1 p9 still owner_override');
// p1 sheet write confirmed by re-read.
$p1 = sheet_record('p1');
cmp_check((string)($p1['Sale Price'] ?? ''), '220000', '(q) p1 sheet sale 220000');
cmp_check((string)($p1['Previous Sale Price'] ?? ''), '210000', '(q) p1 sheet previous sale 210000');
cmp_check((string)($p1['Consumer Price'] ?? ''), '290000', '(q) p1 sheet regular 290000');
cmp_check((string)($p1['Previous Consumer Price'] ?? ''), '280000', '(q) p1 sheet previous regular 280000');
cmp_check((string)($p1['Price Changed At'] ?? ''), gmdate('c', $nowInt - 3600), '(q) p1 price changed at = checked_at');
// p2: cost only, regular untouched.
$p2 = sheet_record('p2');
cmp_check((string)($p2['Sale Price'] ?? ''), '75000', '(q) p2 sheet sale 75000');
cmp_check((string)($p2['Previous Sale Price'] ?? ''), '65000', '(q) p2 sheet previous sale 65000');
cmp_check((string)($p2['Consumer Price'] ?? ''), '', '(q) p2 sheet regular kept empty');
// p1 evidence: NEW revision, method auto, actor system:auto-adopt.
$newRevisionP1 = molavi_domain_source_revision($p1);
$evidence = db_row('pipeline', 'SELECT * FROM supplier_price_evidence WHERE offer_id=?', ['p1']);
cmp_check($evidence['source_revision'] ?? null, $newRevisionP1, '(q) p1 evidence new revision');
cmp_check($evidence['method'] ?? null, 'auto', '(q) p1 evidence method auto');
cmp_check($evidence['verified_by'] ?? null, 'system:auto-adopt', '(q) p1 evidence actor auto-adopt');
$history = db_row('pipeline', 'SELECT * FROM supplier_price_evidence_history WHERE offer_id=? ORDER BY rowid DESC', ['p1']);
cmp_true(str_contains((string)($history['note'] ?? ''), 'link-check:p1@'.($nowInt - 3600)), '(q) p1 history note names check ref');
cmp_true(str_contains((string)($history['note'] ?? ''), '210000') && str_contains((string)($history['note'] ?? ''), '220000'), '(q) p1 history note names old→new');
cmp_true(molavi_domain_strlen((string)($history['note'] ?? '')) <= 1000, '(q) p1 history note ≤1000 chars');
// Publish job queued.
$jobs = molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_rows($db,
    "SELECT * FROM jobs WHERE id LIKE 'publish:auto99-price-adopt:%'"));
$job = null;
foreach ($jobs as $candidate) {
    $payload = molavi_domain_decode($candidate['payload'] ?? '');
    if (($payload['product_id'] ?? '') === 'p1') { $job = $candidate; break; }
}
cmp_true($job !== null, '(q) p1 publish job queued');
cmp_check(molavi_domain_decode($job['payload'] ?? '')['source_revision'] ?? null, $newRevisionP1, '(q) p1 job carries new revision');
// Accepted-price watch: watching, baseline = live text.
$watch = db_row('pipeline', 'SELECT * FROM accepted_price_watches WHERE product_id=?', ['p1']);
cmp_check($watch['state'] ?? null, 'watching', '(q) p1 watch watching');
cmp_check($watch['baseline_text'] ?? null, live_text('تن ماهی محفل', '۲۴ عددی', 220000, 290000), '(q) p1 watch baseline is live text');
cmp_check((int)($watch['source_checked_at'] ?? 0), $nowInt - 3600, '(q) p1 watch source_checked_at');
cmp_check((int)($watch['regular_price'] ?? 0), 290000, '(q) p1 watch regular proven');
$watch2 = db_row('pipeline', 'SELECT * FROM accepted_price_watches WHERE product_id=?', ['p2']);
cmp_check((int)($watch2['regular_price'] ?? 0), 0, '(q) p2 watch regular unproven (0)');
// Link row + event + autopilot_log.
cmp_check(check_row('p1')['stored_sale_price'] ?? null, '220000', '(q) p1 link row stored sale updated');
$event = db_row('pipeline', "SELECT * FROM supplier_link_check_events WHERE product_id=? AND kind='auto_adopted'", ['p1']);
cmp_check($event['old_price'] ?? null, '210000', '(q) p1 auto_adopted event old price');
cmp_check($event['live_price'] ?? null, '220000', '(q) p1 auto_adopted event live price');
$log = db_row('pipeline', "SELECT * FROM autopilot_log WHERE rule_id='auto99_rule1' AND product_id=?", ['p1']);
cmp_check($log['action'] ?? null, 'live', '(q) p1 autopilot_log action live');
cmp_check($log['result'] ?? null, 'adopted', '(q) p1 autopilot_log result adopted');
cmp_check($log['gate'] ?? null, 'supplier_price', '(q) p1 autopilot_log gate');
cmp_check($log['case_id'] ?? null, 'link-check:p1@'.($nowInt - 3600), '(q) p1 autopilot_log case_id is check ref');

// --- (r) live tick 2: remaining 4, incl. watch conflict + long URL ---
$tick2 = molavi_domain_auto99_rule1_tick($nowInt, false, 5);
cmp_check($tick2['adopted_count'], 4, '(r) tick2 adopted 4');
cmp_check(array_column($tick2['adopted'], 'product_id'), ['p17', 'p18', 'p19', 'p20'], '(r) tick2 adopted the over-cap remainder');
$byProduct = array_column($tick2['adopted'], null, 'product_id');
cmp_true($byProduct['p19']['watch_conflict'] ?? false, '(r) p19 watch conflict flagged');
$watch19 = db_row('pipeline', 'SELECT * FROM accepted_price_watches WHERE product_id=?', ['p19']);
cmp_check($watch19['state'] ?? null, 'pending', '(r) p19 pending watch untouched');
cmp_check($watch19['baseline_text'] ?? null, $byId['p19']['Original Message'], '(r) p19 watch baseline untouched');
$history20 = db_row('pipeline', 'SELECT * FROM supplier_price_evidence_history WHERE offer_id=? ORDER BY rowid DESC', ['p20']);
cmp_true(molavi_domain_strlen((string)($history20['note'] ?? '')) <= 1000, '(r) p20 long-URL note still ≤1000 chars');
cmp_true(!str_contains((string)($history20['note'] ?? ''), str_repeat('x', 100)), '(r) p20 long URL dropped from note');

// --- (s) live tick 3: nothing left to adopt ---
$tick3 = molavi_domain_auto99_rule1_tick($nowInt, false, 5);
cmp_check($tick3['adopted_count'], 0, '(s) tick3 adopted 0');
cmp_check($tick3['skipped']['revision_mismatch'] ?? 0, 10, '(s) tick3 adopted rows fail closed on revision_mismatch');
cmp_check($tick3['skipped']['owner_override'] ?? 0, 1, '(s) tick3 p9 still owner_override');

echo "PASS $count FAIL $fail\n";
exit($fail === 0 ? 0 : 1);
