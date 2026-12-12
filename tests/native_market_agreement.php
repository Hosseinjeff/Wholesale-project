<?php
/** Market agreement verification (round nine): stub harness. Run: php tests/native_market_agreement.php */
declare(strict_types=1);
define('MOLAVI_STATE_ROOT', sys_get_temp_dir().'/molavi-agreement-test-'.bin2hex(random_bytes(5)));
define('ABSPATH', MOLAVI_STATE_ROOT.'/wp/');
define('MOLAVI_REFERENCE_OWNER_IDS', [7]);
function add_action(...$args) {}
function add_filter(...$args) {}
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['cache'][$key] = $value; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = false) { $GLOBALS['options'][$key] = $value; }
function wp_parse_url($url, $component = -1) { return $component === -1 ? parse_url($url) : parse_url($url, $component); }
function wp_http_validate_url($url) { return $url; }
function wp_remote_retrieve_response_code($response) { return $response['status']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function wp_safe_remote_request($url, $args = []) { return $GLOBALS['pages'][$url] ?? ['status'=>404, 'body'=>'']; }
function is_wp_error($value) { return false; }
function home_url($path = '') { return 'https://staging.molavisale.ir/'.$path; }
function get_current_user_id() { return 7; }
function molavi_domain_sheets($names, $fresh = false) { return $GLOBALS['sheets']; }
function molavi_domain_ai_review_cases(...$args) { return [['offer_id'=>'pending-offer']]; }
function molavi_domain_http($method, $url, $args = []) { throw new RuntimeException('unexpected live fetch: '.$url); }
// Rezvan catalog stub: one matched reference (ref-e, consumer 200,000/pack).
// autopilot_reference_price skips rows with fewer than 17 columns.
function molavi_domain_reference_active(): ?array {
    return ['rows'=>[array_merge(['ref-e', 200000], array_fill(0, 15, ''))]];
}
function molavi_domain_matching_reference(array $row): array {
    return ['reference_id'=>(string)($row[0] ?? ''), 'consumer_price'=>(int)($row[1] ?? 0)];
}
$root = __DIR__.'/../shop-wp/molavi-shop/runtime-host/';
foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-reference-parser', 'domain-reference-scheduler',
          'domain-publisher', 'domain-products', 'domain-supplier-prices', 'domain-market-basalam',
          'domain-market-prices', 'domain-market-sources', 'domain-market-agreement',
          'domain-autopilot', 'domain-gateway'] as $module) {
    require $root.'molavi-'.$module.'.php';
}
function check_agreement($condition, string $label): void { if (!$condition) throw new RuntimeException($label); echo 'PASS '.$label."\n"; }
function sheet_row(array $values): array {
    static $headers = null;
    $headers ??= molavi_domain_product_headers();
    $row = array_fill(0, count($headers), '');
    foreach ($values as $key => $value) $row[array_search($key, $headers, true)] = $value;
    return $row;
}
function agreement_quote(string $url, int $unit, int $pack, int $now): array {
    return ['title'=>'quote', 'url'=>$url, 'merchant'=>strtolower((string)parse_url($url, PHP_URL_HOST)),
        'unit_price'=>$unit, 'current_price'=>$unit * $pack, 'pack_count'=>$pack,
        'regular_price'=>$unit * $pack, 'regular_unit_price'=>$unit,
        'source_currency'=>'IRR', 'image_url'=>null, 'verified_at'=>$now];
}
function db_row(string $store, string $sql, array $params = []): ?array {
    return molavi_domain_read($store, static fn(SQLite3 $db) => molavi_domain_row($db, $sql, $params));
}
function db_exec(string $store, string $sql, array $params = []): void {
    molavi_domain_tx($store, static fn(SQLite3 $db) => molavi_domain_sql($db, $sql, $params));
}

$now = time(); // Wall-clock, not a fixed date: the supplier-prices GET below
// reads real time via molavi_domain_freshness(), and a fixed 2026-11-25
// clock time-bombed it — once the run date passed verified_at + 7 days
// the just-verified offer read 'warning' instead of 'current' and the
// GET stopped excluding it. All fixtures below are relative to $now.
$iso = gmdate('Y-m-d\TH:i:s.000000+00:00', $now);
$old = '2026-10-01T00:00:00+00:00'; // >14 days before $now: stale.
// [id, name, sale, consumer, reference match id]
$products = [
    ['agree-a', 'چای بهاران ۵۰۰ گرم', '120000', '', ''],
    ['thin-b', 'چای گلستان ۵۰۰ گرم', '120000', '', ''],
    ['wide-c', 'چای لاهیجان ۵۰۰ گرم', '120000', '', ''],
    ['noquotes-d', 'چای گیلان ۵۰۰ گرم', '120000', '', ''],
    ['single-e', 'چای ممتاز ۵۰۰ گرم', '120000', '', 'ref-e'],
    ['single-f', 'چای ارگانیک ۵۰۰ گرم', '120000', '', ''],
    ['chain-g', 'چای صبحانه ۵۰۰ گرم', '120000', '', ''],
    ['stale-k', 'چای عصر ۵۰۰ گرم', '120000', '250000', ''],
    ['stale-l', 'چای کوهستان ۵۰۰ گرم', '120000', '', ''],
    ['disagree-m', 'چای دارچین ۵۰۰ گرم', '120000', '', ''],
    ['budget-n', 'چای بهار نارنج ۵۰۰ گرم', '', '', ''],
];
$headers = molavi_domain_product_headers();
$GLOBALS['sheets'] = ['Products' => [$headers]];
foreach ($products as [$id, $name, $sale, $consumer, $ref]) {
    $GLOBALS['sheets']['Products'][] = sheet_row([
        'Product ID'=>$id, 'Product Name'=>$name, 'Sale Price'=>$sale, 'Currency'=>'تومان',
        'Consumer Price'=>$consumer, 'Latest Offer ID'=>'offer-'.$id, 'Source Timestamp Basis'=>'supplier_channel_update',
        'Message Timestamp'=>$old, 'Source Post URL'=>'', 'Original Message'=>$name,
        'Channel Username'=>'@supplierchan', 'Status'=>'imported', 'Reference Match ID'=>$ref]);
}
foreach (['reference', 'pipeline'] as $store) { $db = new SQLite3(molavi_state_root().'/'.$store.'.sqlite3'); $db->close(); }

// --- Pure classify: band boundaries, reliability, pack basis, pinned override ---
$q = static fn(int $unit, int $pack = 1, string $url = 'https://shop.example/a') => agreement_quote($url, $unit, $pack, $now);
$two = [$q(100000, 1, 'https://shop.example/a'), $q(100000, 1, 'https://shop.example/b')];
check_agreement(molavi_domain_market_agreement_classify($two, 88000, 1, null, null)['outcome'] === 'agree'
    && molavi_domain_market_agreement_classify($two, 88000, 1, null, null)['implied_spread'] === 0.12,
    'boundary: implied spread exactly 0.12 agrees');
check_agreement(molavi_domain_market_agreement_classify($two, 40000, 1, null, null)['outcome'] === 'agree'
    && molavi_domain_market_agreement_classify($two, 40000, 1, null, null)['implied_spread'] === 0.6,
    'boundary: implied spread exactly 0.60 agrees');
check_agreement(molavi_domain_market_agreement_classify($two, 88001, 1, null, null)['reason_code'] === 'spread_too_thin',
    'just below 0.12 is too thin');
check_agreement(molavi_domain_market_agreement_classify($two, 39999, 1, null, null)['reason_code'] === 'spread_too_wide',
    'just above 0.60 is too wide');
check_agreement(molavi_domain_market_agreement_classify(
    [$q(100000, 1, 'https://shop.example/a'), $q(200000, 1, 'https://shop.example/b')], 120000, 1, null, null)['reason_code'] === 'quotes_disagree',
    'quotes 50% apart disagree');
check_agreement(molavi_domain_market_agreement_classify([], 120000, 1, null, null)['outcome'] === 'no_quotes',
    'no quotes means no agreement');
// Slice B standing rule: Rezvan is a supplier; its catalog price
// never confirms a single regular quote, however close it is.
check_agreement(molavi_domain_market_agreement_classify([$q(195000)], 120000, 1, 200000, null)['reason_code'] === 'single_quote_no_reference',
    'single quote backed only by Rezvan does NOT agree');
check_agreement(molavi_domain_market_agreement_classify([$q(195000)], 120000, 1, 195000, null)['outcome'] === 'disagree',
    'single quote identical to Rezvan price still does not agree');
check_agreement(molavi_domain_market_agreement_classify([$q(195000)], 120000, 1, 0, null)['reason_code'] === 'single_quote_no_reference',
    'single quote without a reference does not agree');
check_agreement(molavi_domain_market_agreement_classify([$q(10000, 1)], 84000, 12, null, null)['outcome'] === 'no_quotes',
    'a unit-pack quote is not evidence for a 12-pack product');
$packQuotes = [$q(10000, 12, 'https://shop.example/a'), $q(10100, 12, 'https://shop.example/b')];
$packDecision = molavi_domain_market_agreement_classify($packQuotes, 84000, 12, null, null);
check_agreement($packDecision['outcome'] === 'agree' && $packDecision['quote_pack_price'] === 121200,
    'pack basis: 12-pack quote price is per-unit x pack count');
$pinned = molavi_domain_market_agreement_classify(
    [$q(194500, 1, 'https://shop.example/cheap'), $q(200000, 1, 'https://shop.example/dear')],
    120000, 1, null, 'https://shop.example/cheap');
check_agreement($pinned['outcome'] === 'agree' && ($pinned['quote']['url'] ?? '') === 'https://shop.example/cheap',
    'pinned source overrides the median pick');

// --- Seed: stale items are covered, including one with a (stale) regular price ---
$seeded = molavi_domain_market_agreement_seed($now);
check_agreement($seeded === 10, 'seed covers all 10 stale products (budget-n has no sale price)');
$records = molavi_domain_records($GLOBALS['sheets']['Products']);
$byId = array_column($records, null, 'Product ID');
$staleKIdentity = molavi_domain_market_identity($byId['stale-k']);
$staleKLookup = db_row('reference', 'SELECT * FROM market_price_lookups WHERE lookup_key=?', [molavi_domain_hash($staleKIdentity)]);
check_agreement($staleKLookup !== null && (int)$staleKLookup['priority'] === -1 && (int)$staleKLookup['active'] === 1,
    'stale-supplier lookup is seeded at priority -1');
$marketEligible = molavi_domain_market_records($GLOBALS['sheets']);
check_agreement(!isset($marketEligible['offer-stale-k']), 'stale-k is NOT missing-price eligible (it has a regular price)');
check_agreement(isset($marketEligible['offer-budget-n']), 'budget-n IS missing-price eligible');
molavi_domain_market_seed($marketEligible, $now);
$staleKLookup = db_row('reference', 'SELECT * FROM market_price_lookups WHERE lookup_key=?', [molavi_domain_hash($staleKIdentity)]);
check_agreement((int)$staleKLookup['active'] === 1 && (int)$staleKLookup['priority'] === -1,
    'the missing-price seed does not deactivate or promote the stale-supplier row');

// --- Seed the market lookups behind each product ---
$seedQuotes = [
    'agree-a'=>[$q(194500, 1, 'https://shop.example/a1'), $q(200000, 1, 'https://shop.example/a2')],
    'thin-b'=>[$q(130000, 1, 'https://shop.example/b1'), $q(132000, 1, 'https://shop.example/b2')],
    'wide-c'=>[$q(400000, 1, 'https://shop.example/c1'), $q(410000, 1, 'https://shop.example/c2')],
    'single-e'=>[$q(195000, 1, 'https://shop.example/e1')],
    'single-f'=>[$q(195000, 1, 'https://shop.example/f1')],
    'chain-g'=>[$q(194500, 1, 'https://shop.example/g1'), $q(200000, 1, 'https://shop.example/g2')],
    'stale-k'=>[$q(194500, 1, 'https://shop.example/k1'), $q(200000, 1, 'https://shop.example/k2')],
    'stale-l'=>[$q(194500, 1, 'https://shop.example/l1'), $q(200000, 1, 'https://shop.example/l2')],
    'disagree-m'=>[$q(100000, 1, 'https://shop.example/m1'), $q(200000, 1, 'https://shop.example/m2')],
];
foreach ($seedQuotes as $id => $quotes) {
    $identity = molavi_domain_market_identity($byId[$id]);
    db_exec('reference', "UPDATE market_price_lookups SET state='ready',checked_at=?,candidates_json=? WHERE lookup_key=?",
        [$now, molavi_domain_json($quotes), molavi_domain_hash($identity)]);
}
// stale-l: quotes older than a day are not evidence.
$staleLIdentity = molavi_domain_market_identity($byId['stale-l']);
db_exec('reference', 'UPDATE market_price_lookups SET checked_at=? WHERE lookup_key=?',
    [$now - 90000, molavi_domain_hash($staleLIdentity)]);
// noquotes-d: no lookup row at all.
$noquotesIdentity = molavi_domain_market_identity($byId['noquotes-d']);
db_exec('reference', 'DELETE FROM market_price_lookups WHERE lookup_key=?', [molavi_domain_hash($noquotesIdentity)]);
// chain-g: three consecutive non-manual verifications already on the books.
$chainRevision = db_row('pipeline', 'SELECT source_revision FROM market_agreement_checks WHERE product_id=?', ['chain-g'])['source_revision'];
for ($i = 0; $i < 3; $i++) {
    db_exec('pipeline', "INSERT INTO supplier_price_evidence_history (offer_id,source_revision,verified_at,method,verified_by,note)
        VALUES (?,?,?,'autopilot','autopilot','prior auto verification')",
        ['chain-g', $chainRevision, $old]);
}

// --- Drain the queue: one item per run, 24h cadence after ---
// The tick re-seeds (no-op: revisions unchanged) and runs the first due row.
molavi_domain_market_agreement_tick($now, $iso);
for ($i = 0; $i < 12; $i++) molavi_domain_market_agreement_run_one($now, $iso);
check_agreement(molavi_domain_market_agreement_run_one($now, $iso) === null, 'nothing due after one pass: 24h cadence holds');
$lists = molavi_domain_market_agreement_lists();
check_agreement($lists['counts'] === ['total'=>10, 'verified'=>2, 'disagree'=>5, 'no_quotes'=>2, 'chain_limit'=>1, 'pending'=>0],
    'report counts: 2 verified, 5 disagree, 2 no quotes, 1 chain-limit (single-e held: Rezvan never confirms)');
check_agreement(array_column($lists['verified'], 'product_id') === ['agree-a', 'stale-k'],
    'verified list is exactly the agreeing products');
$disagreeById = array_column($lists['disagree'], 'reason_code', 'product_id');
check_agreement($disagreeById === ['disagree-m'=>'quotes_disagree', 'single-e'=>'single_quote_no_reference', 'single-f'=>'single_quote_no_reference',
    'thin-b'=>'spread_too_thin', 'wide-c'=>'spread_too_wide'],
    'disagree rows carry the right reason codes');
$noQuotesById = array_column($lists['no_quotes'], 'reason_code', 'product_id');
check_agreement($noQuotesById === ['noquotes-d'=>'lookup_pending', 'stale-l'=>'quotes_stale'],
    'no-quotes rows carry the right reason codes');
check_agreement(array_column($lists['chain_limit'], 'product_id') === ['chain-g'], 'chain-limit list holds chain-g');

// --- Evidence: method 'market', clock reset, publish job, provenance note ---
$evidence = static fn(string $id) => db_row('pipeline', 'SELECT * FROM supplier_price_evidence WHERE offer_id=?', [$id]);
$agreeA = $evidence('agree-a');
check_agreement($agreeA !== null && $agreeA['method'] === 'market' && $agreeA['verified_at'] === $iso,
    'agreement writes evidence with method market and resets the clock');
$history = db_row('pipeline', "SELECT * FROM supplier_price_evidence_history WHERE offer_id=? AND method='market' ORDER BY id DESC LIMIT 1", ['agree-a']);
check_agreement($history !== null && str_contains($history['note'], 'market-agreement:agree-a@'.$now)
    && str_contains($history['note'], 'توافق بازار') && str_contains($history['note'], 'shop.example'),
    'evidence note carries the check reference, spread, and quote URL');
$job = db_row('pipeline', "SELECT * FROM jobs WHERE id LIKE 'publish:supplier-verification:agree-a:%'");
check_agreement($job !== null, 'agreement queues the supplier-verification publish job');
$freshA = molavi_domain_freshness([$byId['agree-a']], $now, false)[0];
check_agreement($freshA['state'] === 'current', 'the verified product reads current again');
foreach (['thin-b', 'wide-c', 'single-f', 'disagree-m', 'noquotes-d', 'stale-l', 'chain-g'] as $id) {
    $row = $evidence($id);
    check_agreement($row !== null && $row['method'] === 'source' && $row['verified_at'] === $old,
        $id.' stays held: no evidence written, old source stamp untouched');
}
check_agreement(!in_array('single-e', array_column($lists['verified'], 'product_id'), true),
    'single-e not verified: Rezvan cross-check removed (Slice B)');

// --- verify_price: the $method parameter, manual default unchanged ---
$verifyRevision = hash('sha256', 'verify-x');
$manual = molavi_domain_verify_price('verify-x', $verifyRevision, 'wp:7', 'manual check', $iso);
check_agreement($manual['verified_at'] === $iso && $evidence('verify-x')['method'] === 'manual',
    'verify_price still defaults to method manual');
$later = gmdate('Y-m-d\TH:i:s.000000+00:00', $now + 60);
molavi_domain_verify_price('verify-x', $verifyRevision, 'market', 'market check', $later, null, 'market');
check_agreement($evidence('verify-x')['method'] === 'market', 'verify_price writes method market when asked');
try {
    molavi_domain_verify_price('verify-x', $verifyRevision, 'market', 'bad method', $later, null, 'bogus');
    check_agreement(false, 'an unknown method is rejected');
} catch (MolaviWorkflowError $e) {
    check_agreement($e->getMessage() === 'verification_rejected', 'an unknown method is rejected');
}

// --- Current evidence is available on the dedicated market agreement route ---
$priceOffers = molavi_domain_supplier_prices_api('GET', null, 'wp:7')['offers'];
check_agreement(!in_array('agree-a', array_column($priceOffers, 'product_id'), true),
    'supplier-prices GET excludes the already current offer');
$marketDetail = molavi_domain_market_agreement_api('GET', ['product_id'=>'agree-a'], null, 'wp:7');
check_agreement(($marketDetail['check']['outcome'] ?? '') === 'agree'
    && ($marketDetail['check']['check_ref'] ?? '') === molavi_domain_market_agreement_ref('agree-a', $now),
    'market agreement GET carries the verification receipt for the individual product');

// --- Revision re-arms: a changed supplier price is due again and re-verifies ---
$saleIndex = array_search('Sale Price', $headers, true);
foreach ($GLOBALS['sheets']['Products'] as &$sheetRow) {
    if (($sheetRow[array_search('Product ID', $headers, true)] ?? '') === 'agree-a') $sheetRow[$saleIndex] = '125000';
}
unset($sheetRow);
$reseeded = molavi_domain_market_agreement_seed($now);
check_agreement($reseeded >= 1, 'a changed revision re-seeds');
$rearmed = db_row('pipeline', 'SELECT * FROM market_agreement_checks WHERE product_id=?', ['agree-a']);
check_agreement($rearmed['outcome'] === null && (int)$rearmed['next_at'] === $now,
    'the changed revision resets the row to due now');
$rerun = molavi_domain_market_agreement_run_one($now, $iso);
check_agreement(($rerun['outcome'] ?? '') === 'agree' && ($rerun['product_id'] ?? '') === 'agree-a',
    'the re-armed row re-verifies on the new revision');
check_agreement($evidence('agree-a')['source_revision'] === $rearmed['source_revision'],
    'the new evidence carries the new revision');

// --- Budget: the seed never bypasses the 50/day market lookup budget ---
$day = gmdate('Y-m-d', $now);
db_exec('reference', 'INSERT INTO market_price_budget VALUES(?,?) ON CONFLICT(day) DO UPDATE SET used=excluded.used', [$day, MOLAVI_MARKET_DAILY_LOOKUPS]);
$fetch = static fn(array $identity, ?string $pinned) => [agreement_quote('https://shop.example/n1', 200000, 1, $now)];
$budgetIdentity = molavi_domain_market_identity($byId['budget-n']);
$budgetBefore = db_row('reference', 'SELECT * FROM market_price_lookups WHERE lookup_key=?', [molavi_domain_hash($budgetIdentity)]);
check_agreement($budgetBefore !== null && $budgetBefore['state'] === 'queued' && $budgetBefore['selected_url'] === null,
    'budget-n waits in the queue, unpinned');
molavi_domain_market_run($now, $fetch);
$budgetAfter = db_row('reference', 'SELECT * FROM market_price_lookups WHERE lookup_key=?', [molavi_domain_hash($budgetIdentity)]);
check_agreement($budgetAfter['state'] === 'queued'
    && (int)(db_row('reference', 'SELECT used FROM market_price_budget WHERE day=?', [$day])['used'] ?? 0) === MOLAVI_MARKET_DAILY_LOOKUPS,
    'with the budget spent, an unpinned lookup does not run');
db_exec('reference', 'UPDATE market_price_lookups SET selected_url=? WHERE lookup_key=?',
    ['https://shop.example/n1', molavi_domain_hash($budgetIdentity)]);
molavi_domain_market_run($now, $fetch);
$pinnedAfter = db_row('reference', 'SELECT * FROM market_price_lookups WHERE lookup_key=?', [molavi_domain_hash($budgetIdentity)]);
check_agreement($pinnedAfter['state'] === 'ready'
    && (int)(db_row('reference', 'SELECT used FROM market_price_budget WHERE day=?', [$day])['used'] ?? 0) === MOLAVI_MARKET_DAILY_LOOKUPS,
    'a pinned re-check still runs past the budget without spending it');

// --- Gateway route + API ---
check_agreement(in_array('GET', molavi_domain_routes()['/pipeline/market-agreement'], true)
    && in_array('POST', molavi_domain_routes()['/pipeline/market-agreement'], true), 'gateway route registered for GET and POST');
$GLOBALS['options']['molavi_state_active'] = true;
$GLOBALS['options']['molavi_native_routes_v1'] = ['GET /pipeline/market-agreement'];
$dispatched = molavi_domain_dispatch('GET', '/pipeline/market-agreement', [], null, 'wp:7');
check_agreement($dispatched['status'] === 200 && ($dispatched['body']['ok'] ?? false)
    && ($dispatched['body']['counts']['verified'] ?? 0) === 2
    && count($dispatched['body']['verified'] ?? []) === 2,
    'gateway dispatch serves the simple report to the owner');
$single = molavi_domain_dispatch('GET', '/pipeline/market-agreement', ['product_id'=>'chain-g'], null, 'wp:7');
check_agreement($single['status'] === 200 && ($single['body']['check']['outcome'] ?? '') === 'chain_limit'
    && count($single['body']['events'] ?? []) >= 1,
    'gateway dispatch serves one product with its events');
echo "ALL MARKET AGREEMENT CHECKS PASSED\n";
