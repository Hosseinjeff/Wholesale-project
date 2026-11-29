<?php
/** Supplier link checks (round eight): stub harness. Run: php tests/native_supplier_link_checks.php */
declare(strict_types=1);
define('MOLAVI_STATE_ROOT', sys_get_temp_dir().'/molavi-link-check-test-'.bin2hex(random_bytes(5)));
define('ABSPATH', MOLAVI_STATE_ROOT.'/wp/');
define('MOLAVI_REFERENCE_OWNER_IDS', [7]);
define('MOLAVI_REFERENCE_SERVER_URL', 'https://wholesale-project-staging-staging.up.railway.app');
define('MOLAVI_REFERENCE_BRIDGE_TOKEN', 'test-bridge-token-0123456789abcdef0123456789');
function add_action(...$args) {}
function add_filter(...$args) {}
function remove_filter(...$args) {}
function get_users($args = []) { return [7]; }
function wp_json_encode($data) { return json_encode($data); }
/** Railway telegram-fetch stub: keyed by the t.me URL in the request body (falling back to the endpoint URL). */
function wp_safe_remote_post($url, $args = []) {
    $GLOBALS['railway_last_args'] = $args;
    $inner = json_decode((string)($args['body'] ?? ''), true)['url'] ?? null;
    if (is_string($inner) && isset($GLOBALS['railway_pages'][$inner])) return $GLOBALS['railway_pages'][$inner];
    return $GLOBALS['railway_pages'][$url] ?? ['status'=>503, 'body'=>''];
}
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
function molavi_domain_http($method, $url, $args = []) { return $GLOBALS['pages'][$url] ?? ['status'=>404, 'body'=>'']; }
$root = __DIR__.'/../shop-wp/molavi-shop/runtime-host/';
foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-publisher',
          'domain-products', 'domain-extraction', 'domain-supplier-prices', 'domain-ai', 'domain-supplier-link-checks', 'domain-gateway'] as $module) {
    require $root.'molavi-'.$module.'.php';
}
function check_link($condition, string $label): void { if (!$condition) throw new RuntimeException($label); echo 'PASS '.$label."\n"; }
function tme_page(string $text): string {
    return '<html><body><div class="tgme_widget_message_text js-message_text" dir="auto">'
        .htmlspecialchars($text, ENT_QUOTES, 'UTF-8').'</div></body></html>';
}
function sheet_row(array $values): array {
    static $headers = null;
    $headers ??= molavi_domain_product_headers();
    $row = array_fill(0, count($headers), '');
    foreach ($values as $key => $value) $row[array_search($key, $headers, true)] = $value;
    return $row;
}
function db_count(string $sql, array $params = []): int {
    return (int)(molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_row($db, $sql, $params)['n'] ?? 0));
}

$now = strtotime('2026-11-25 00:00:00 UTC');
$old = '2026-10-01T00:00:00+00:00'; // >14 days before $now: stale.
$products = [
    // [id, name, sale, url, message]
    ['tea-a', 'چای بهاران ۵۰۰ گرم', '120000', 'https://t.me/supplierchan/100', "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان"],
    ['tea-b', 'چای بهاران ۵۰۰ گرم', '120000', 'https://t.me/supplierchan/101', "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان"],
    ['tea-c', 'چای بهاران ۵۰۰ گرم', '120000', '', "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان"],
    ['tea-d', 'چای بهاران ۵۰۰ گرم', '120000', 'https://bale.ai/supplierchan/55', "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان"],
    ['tea-e', 'چای بهاران ۵۰۰ گرم', '120000', 'https://t.me/supplierchan/102', "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان"],
    ['tea-f', 'چای بهاران ۵۰۰ گرم', '120000', 'https://t.me/gonechan/103', "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان"],
    ['tea-g', 'چای بهاران ۵۰۰ گرم', '120000', 'https://t.me/supplierchan/104', "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان"],
    ['tea-h', 'چای بهاران ۵۰۰ گرم', '120000', 'https://t.me/supplierchan/105', "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان"],
    ['tea-i', 'چای بهاران ۵۰۰ گرم', '120000', 'https://t.me/supplierchan/106', "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان"],
    ['tea-j', 'چای بهاران ۵۰۰ گرم', '120000', 'https://t.me/supplierchan/107', "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان"],
    ['tea-k', 'چای بهاران ۵۰۰ گرم', '120000', 'https://t.me/supplierchan/100', "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان"],
];
$headers = molavi_domain_product_headers();
$GLOBALS['sheets'] = ['Products' => [$headers]];
foreach ($products as [$id, $name, $sale, $url, $message]) {
    $GLOBALS['sheets']['Products'][] = sheet_row([
        'Product ID'=>$id, 'Product Name'=>$name, 'Sale Price'=>$sale, 'Currency'=>'تومان',
        'Latest Offer ID'=>'offer-'.$id, 'Source Timestamp Basis'=>'supplier_channel_update',
        'Message Timestamp'=>$old, 'Source Post URL'=>$url, 'Original Message'=>$message,
        'Channel Username'=>'@supplierchan', 'Status'=>'imported']);
}
// Live t.me pages (canned): identical / changed / gone / blocked / no-price / ambiguous / text-changed-price-same.
$GLOBALS['pages'] = [
    'https://t.me/supplierchan/100?embed=1' => ['status'=>200, 'body'=>tme_page("چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان")],
    'https://t.me/supplierchan/101?embed=1' => ['status'=>200, 'body'=>tme_page("چای بهاران ۵۰۰ گرم\nقیمت: ۱۳۵٬۰۰۰ تومان")],
    'https://t.me/supplierchan/102?embed=1' => ['status'=>404, 'body'=>''],
    'https://t.me/supplierchan' => ['status'=>200, 'body'=>'<html><body>channel</body></html>'],
    'https://t.me/gonechan/103?embed=1' => ['status'=>404, 'body'=>''],
    'https://t.me/gonechan' => ['status'=>404, 'body'=>''],
    'https://t.me/supplierchan/104?embed=1' => ['status'=>429, 'body'=>''],
    'https://t.me/supplierchan/105?embed=1' => ['status'=>200, 'body'=>tme_page("چای بهاران ۵۰۰ گرم\nموجود است")],
    'https://t.me/supplierchan/106?embed=1' => ['status'=>200, 'body'=>tme_page("چای بهاران ۵۰۰ گرم\nقیمت واحد: ۱۲۰٬۰۰۰ تومان\nقیمت بسته: ۱٬۴۴۰٬۰۰۰ تومان")],
    'https://t.me/supplierchan/107?embed=1' => ['status'=>200, 'body'=>tme_page("چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان\nتوضیح تازه")],
];
// Railway telegram-fetch replies (POST /pipeline/telegram-fetch) for the
// same live pages, keyed by the CLEAN t.me URL the helper posts: the
// default (no-$fetch) path now fetches via Railway, so the tick flow
// below reads these instead of $GLOBALS['pages'].
$railwayText = static fn(int $status, ?string $text) => ['status'=>200, 'body'=>json_encode(['ok'=>true, 'status'=>$status, 'text'=>$text])];
$GLOBALS['railway_pages'] = [
    'https://t.me/supplierchan/100' => $railwayText(200, "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان"),
    'https://t.me/supplierchan/101' => $railwayText(200, "چای بهاران ۵۰۰ گرم\nقیمت: ۱۳۵٬۰۰۰ تومان"),
    'https://t.me/supplierchan/102' => $railwayText(404, null),
    'https://t.me/supplierchan' => $railwayText(200, null),
    'https://t.me/gonechan/103' => $railwayText(404, null),
    'https://t.me/gonechan' => $railwayText(404, null),
    'https://t.me/supplierchan/104' => $railwayText(429, null),
    'https://t.me/supplierchan/105' => $railwayText(200, "چای بهاران ۵۰۰ گرم\nموجود است"),
    'https://t.me/supplierchan/106' => $railwayText(200, "چای بهاران ۵۰۰ گرم\nقیمت واحد: ۱۲۰٬۰۰۰ تومان\nقیمت بسته: ۱٬۴۴۰٬۰۰۰ تومان"),
    'https://t.me/supplierchan/107' => $railwayText(200, "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان\nتوضیح تازه"),
];
foreach (['reference', 'pipeline'] as $store) { $db = new SQLite3(molavi_state_root().'/'.$store.'.sqlite3'); $db->close(); }

// --- URL parsing ---
check_link(molavi_domain_supplier_link_check_url('https://t.me/supplierchan/100') === ['kind'=>'telegram', 'channel'=>'supplierchan', 'message_id'=>'100'], 't.me URL parses');
check_link(molavi_domain_supplier_link_check_url('https://bale.ai/supplierchan/55')['kind'] === 'bale', 'bale.ai URL parses');
check_link(molavi_domain_supplier_link_check_url('https://t.me/supplierchan') === null, 'channel-only URL is not a post');
check_link(molavi_domain_supplier_link_check_url('https://evil.example/supplierchan/100') === null, 'other hosts rejected');
check_link(molavi_domain_supplier_link_check_url('https://t.me/s/supplierchan/100') === null, 't.me /s/ path rejected');

// --- Price extraction ---
$parsedAmounts = static function (string $line): array {
    $details = [];
    $prices = molavi_domain_supplier_item_prices("چای بهاران\n".$line, 'چای بهاران', $details);
    return array_map('intval', array_keys($prices['sale'] ?? []));
};
check_link($parsedAmounts('قیمت فروش: ۱۲۰٬۰۰۰ تومان') === [120000], 'Persian digits and separators parse');
check_link($parsedAmounts('قیمت فروش ۱۲۰ هزار تومان') === [120000], 'هزار multiplier parses');
check_link($parsedAmounts('قیمت فروش ۱۲۰۰۰۰۰ ریال') === [120000], 'rial converts to toman');
check_link($parsedAmounts('۲۴ عددی، ۵۰۰ گرم') === [], 'quantities are not supplier prices');

// --- Stored copy alone never verifies ---
$stored = ['url'=>'https://t.me/supplierchan/100', 'message'=>"چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان", 'sale_price'=>'120000', 'name'=>'چای بهاران ۵۰۰ گرم'];
check_link(molavi_domain_supplier_link_check_classify($stored, null)['outcome'] === 'uncheckable', 'no live re-read means uncheckable, never unchanged');
check_link(molavi_domain_supplier_link_check_classify($stored, ['text'=>"چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان"])['outcome'] === 'unchanged', 'identical live text is unchanged');
check_link(molavi_domain_supplier_link_check_classify($stored, ['text'=>"چای بهاران ۵۰۰ گرم\nقیمت: ۱۳۵٬۰۰۰ تومان"])['outcome'] === 'changed', 'changed live price is changed');

// --- Bot-forward seam + t.me allowlist ---
// The allowlist itself lives in molavi-domain-connectors.php and is
// exercised by tests/native_supplier_link_check_allowlist.php, because
// that file defines molavi_domain_sheets and cannot share this harness.
check_link(true, 'allowlist covered by the companion harness (see comment)');

// --- Seed + tick: uncheckable rows classify at seed; one t.me row per run ---
molavi_domain_supplier_link_check_tick($now);
$lists = molavi_domain_supplier_link_check_lists();
check_link($lists['counts']['total'] === 11, 'seed covers all 11 stale products');
check_link($lists['counts']['unchanged'] === 1 && $lists['confirm_list'][0]['product_id'] === 'tea-a', 'tick checks the first due row: identical text lands on the confirm list');
check_link($lists['counts']['uncheckable'] === 2, 'no-URL and Bale rows classify at seed without a fetch');
$byId = [];
foreach (molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_rows($db, 'SELECT * FROM supplier_link_checks')) as $row) $byId[$row['product_id']] = $row;
check_link($byId['tea-c']['reason_code'] === 'no_url', 'no URL is C-S1');
check_link($byId['tea-d']['reason_code'] === 'bale_source', 'Bale source is C-S4');
for ($i = 0; $i < 10; $i++) molavi_domain_supplier_link_check_run_one($now);
check_link(molavi_domain_supplier_link_check_run_one($now) === null, 'nothing due after one pass: 24h cadence holds');
$lists = molavi_domain_supplier_link_check_lists();
check_link(array_column($lists['confirm_list'], 'product_id') === ['tea-a', 'tea-j', 'tea-k'], 'confirm list is exactly the no-change rows');
check_link($lists['counts']['changed'] === 1 && $lists['changed'][0]['product_id'] === 'tea-b'
    && $lists['changed'][0]['live_price'] === '135000' && $lists['changed'][0]['stored_sale_price'] === '120000',
    'changed row records old vs new price');
$uncheckable = [];
foreach ($lists['uncheckable'] as $row) $uncheckable[$row['product_id']] = $row['reason_code'];
ksort($uncheckable);
check_link($uncheckable === ['tea-c'=>'no_url', 'tea-d'=>'bale_source', 'tea-e'=>'post_not_found', 'tea-f'=>'channel_unavailable',
    'tea-g'=>'fetch_blocked', 'tea-h'=>'price_not_found', 'tea-i'=>'price_ambiguous'],
    'uncheckable rows carry the right reason codes and never reach the confirm list');
check_link(molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_row($db,
    'SELECT next_at FROM supplier_link_checks WHERE product_id=?', ['tea-g'])['next_at']) === $now + 6 * 3600,
    'a blocked Telegram fetch starts its six-hour retry backoff');
check_link($lists['uncheckable_by_reason']['no_url'][0]['product_id'] === 'tea-c', 'uncheckable report groups by reason');

// --- The runner never re-verifies and never adopts a price ---
$evidence = molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_rows($db, 'SELECT * FROM supplier_price_evidence'));
$manual = array_filter($evidence, static fn($row) => $row['method'] === 'manual');
check_link(count($manual) === 0, 'no manual evidence exists before the owner confirms');
$teaA = array_values(array_filter($evidence, static fn($row) => $row['offer_id'] === 'tea-a'))[0];
check_link($teaA['verified_at'] === $old && $teaA['method'] === 'source', 'a no-change row leaves the 14-day clock untouched (old source stamp)');
$saleAfter = array_column($GLOBALS['sheets']['Products'], 4)[2]; // Sale Price column of tea-b's row
check_link($saleAfter === '120000', 'the stored sale price is untouched by a changed live price');

// --- Owner confirm: structured note, evidence, confirm-mark, idempotency ---
$revision = molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_row($db,
    'SELECT source_revision FROM supplier_link_checks WHERE product_id=?', ['tea-a'])['source_revision']);
$note = molavi_domain_supplier_link_check_confirm_note('tea-a', 'https://t.me/supplierchan/100', $now);
check_link(str_contains($note, 'link-check:tea-a@'.$now) && str_contains($note, 'https://t.me/supplierchan/100'),
    'confirm note carries the check reference and URL');
$command = hash('sha256', 'link-check-tea-a');
$receipt = molavi_domain_supplier_prices_api('POST',
    ['product_id'=>'tea-a', 'expected_revision'=>$revision, 'note'=>$note, 'command_id'=>$command], 'wp:7');
check_link($receipt['ok'] && $receipt['verified_at'] && $receipt['publish_job'], 'manual verify writes evidence and queues re-publication');
$checkRef = molavi_domain_supplier_link_check_ref('tea-a', $now);
$confirmed = molavi_domain_supplier_link_check_api('POST', [],
    ['action'=>'confirm', 'product_id'=>'tea-a', 'check_ref'=>$checkRef, 'verified_at'=>$receipt['verified_at']], 'wp:7');
check_link($confirmed['ok'] && !$confirmed['idempotent'], 'confirm-mark records the owner confirmation');
$confirmedAgain = molavi_domain_supplier_link_check_api('POST', [],
    ['action'=>'confirm', 'product_id'=>'tea-a', 'check_ref'=>$checkRef, 'verified_at'=>$receipt['verified_at']], 'wp:7');
check_link($confirmedAgain['ok'] && $confirmedAgain['idempotent'], 'confirm-mark is idempotent on the same verified_at');
$lists = molavi_domain_supplier_link_check_lists();
check_link(array_column($lists['confirm_list'], 'product_id') === ['tea-j', 'tea-k'], 'a confirmed item leaves the owner list');
check_link($lists['counts']['confirmed'] === 1, 'confirmed count tracks the owner confirmation');
try {
    molavi_domain_supplier_link_check_api('POST', [],
        ['action'=>'confirm', 'product_id'=>'tea-j', 'check_ref'=>'link-check:tea-j@1', 'verified_at'=>$receipt['verified_at']], 'wp:7');
    check_link(false, 'a mismatched check reference is rejected');
} catch (MolaviWorkflowError $e) { check_link($e->getMessage() === 'link_check_mismatch', 'a mismatched check reference is rejected'); }

// --- Already-current skip: verify tea-k, force it due, run again ---
$kRevision = molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_row($db,
    'SELECT source_revision FROM supplier_link_checks WHERE product_id=?', ['tea-k'])['source_revision']);
molavi_domain_supplier_prices_api('POST',
    ['product_id'=>'tea-k', 'expected_revision'=>$kRevision, 'note'=>'owner verify for skip test', 'command_id'=>hash('sha256', 'link-check-tea-k')], 'wp:7');
$eventsBefore = db_count("SELECT COUNT(*) AS n FROM supplier_link_check_events WHERE product_id='tea-k'");
molavi_domain_tx('pipeline', static fn(SQLite3 $db) => molavi_domain_sql($db,
    'UPDATE supplier_link_checks SET next_at=? WHERE product_id=?', [$now, 'tea-k']));
$skipped = molavi_domain_supplier_link_check_run_one($now);
check_link($skipped !== null && ($skipped['skipped'] ?? '') === 'already_current', 'a price that is current again is skipped without a fetch');
check_link(db_count("SELECT COUNT(*) AS n FROM supplier_link_check_events WHERE product_id='tea-k'") === $eventsBefore,
    'the skip writes no event');

// --- Supplier-prices GET attaches the latest link check to each offer ---
$priceOffers = molavi_domain_supplier_prices_api('GET', null, 'wp:7')['offers'];
$teaJ = array_values(array_filter($priceOffers, static fn($row) => $row['product_id'] === 'tea-j'))[0];
check_link(($teaJ['link_check']['outcome'] ?? '') === 'unchanged'
    && ($teaJ['link_check']['check_ref'] ?? '') === molavi_domain_supplier_link_check_ref('tea-j', $now),
    'supplier-prices GET carries the link check onto the product card');

// --- Gateway route + bot-forward seam ---
check_link(in_array('GET', molavi_domain_routes()['/pipeline/supplier-link-checks'], true)
    && in_array('POST', molavi_domain_routes()['/pipeline/supplier-link-checks'], true), 'gateway route registered for GET and POST');
$GLOBALS['options']['molavi_state_active'] = true;
$GLOBALS['options']['molavi_native_routes_v1'] = ['GET /pipeline/supplier-link-checks'];
$dispatched = molavi_domain_dispatch('GET', '/pipeline/supplier-link-checks', [], null, 'wp:7');
check_link($dispatched['status'] === 200 && ($dispatched['body']['ok'] ?? false) && count($dispatched['body']['confirm_list']) === 2,
    'gateway dispatch serves the lists to the owner');
$forward = molavi_domain_supplier_link_check_bot_forward('supplierchan', '100');
check_link($forward['ok'] === false && $forward['code'] === 'bot_forward_unavailable', 'bot forward route reports not-built, not a silent success');
// --- Railway telegram-fetch default path (no injected $fetch) ---
$railwayReply = static fn(int $http, array $payload) => ['status'=>$http, 'body'=>json_encode($payload)];
$railwayOk = static fn(int $status, ?string $text) => $railwayReply(200, ['ok'=>true, 'status'=>$status, 'text'=>$text]);
$GLOBALS['railway_pages']['https://t.me/supplierchan/200'] = $railwayOk(200, "چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان");
$fetched = molavi_domain_supplier_link_check_fetch_tme('https://t.me/supplierchan/200');
check_link($fetched === ['text'=>"چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان", 'route'=>'railway'], 'Railway 200+text returns the text with route railway');
$sent = json_decode((string)($GLOBALS['railway_last_args']['body'] ?? ''), true);
check_link(($sent['url'] ?? '') === 'https://t.me/supplierchan/200', 'the Railway request carries the clean t.me URL, no ?embed=1');
check_link(($GLOBALS['railway_last_args']['headers']['X-Molavi-Reference-Token'] ?? '') === MOLAVI_REFERENCE_BRIDGE_TOKEN
    && ($GLOBALS['railway_last_args']['headers']['X-Molavi-Actor'] ?? '') === 'wp:7'
    && ($GLOBALS['railway_last_args']['headers']['Content-Type'] ?? '') === 'application/json',
    'the Railway request carries the bridge token, actor and JSON content type');
$GLOBALS['railway_pages']['https://t.me/supplierchan/201'] = $railwayReply(200, ['ok'=>false, 'error'=>'fetch_failed']);
check_link(molavi_domain_supplier_link_check_fetch_tme('https://t.me/supplierchan/201') === ['code'=>'transport_unavailable', 'transport'=>true, 'detail'=>'bad_response'],
    'a failed bridge response keeps the transport error distinct from a supplier link failure');
$GLOBALS['railway_pages']['https://t.me/supplierchan/202'] = $railwayOk(403, null);
check_link(molavi_domain_supplier_link_check_fetch_tme('https://t.me/supplierchan/202') === ['code'=>'fetch_blocked', 'status'=>403], 'Railway 403 is fetch_blocked');
$GLOBALS['railway_pages']['https://t.me/supplierchan/203'] = $railwayOk(404, null);
check_link(molavi_domain_supplier_link_check_fetch_tme('https://t.me/supplierchan/203') === ['code'=>'post_maybe_gone', 'status'=>404], 'Railway 404 is post_maybe_gone');
$GLOBALS['railway_pages']['https://t.me/supplierchan/204'] = $railwayReply(503, ['ok'=>false, 'error'=>'fetch_failed']);
check_link(molavi_domain_supplier_link_check_fetch_tme('https://t.me/supplierchan/204') === ['code'=>'transport_unavailable', 'transport'=>true, 'detail'=>'http_503'],
    'a bridge HTTP outage keeps the transport error distinct from a supplier link failure');
$GLOBALS['railway_pages']['https://t.me/supplierchan/205'] = $railwayOk(200, null);
check_link(molavi_domain_supplier_link_check_fetch_tme('https://t.me/supplierchan/205') === ['code'=>'channel_unavailable', 'status'=>200], 'Railway 200 with no text is channel_unavailable');
check_link(molavi_domain_supplier_link_check_channel_exists('supplierchan') === true, 'channel_exists is true when Railway reports 200');
check_link(molavi_domain_supplier_link_check_channel_exists('gonechan') === false, 'channel_exists is false when Railway reports 404');
$decisionRailway = molavi_domain_supplier_link_check_classify($stored,
    ['text'=>"چای بهاران ۵۰۰ گرم\nقیمت: ۱۲۰٬۰۰۰ تومان", 'route'=>'railway']);
check_link($decisionRailway['outcome'] === 'unchanged' && $decisionRailway['route'] === 'railway',
    'classify carries the railway route on an unchanged decision');
$decisionRailwayChanged = molavi_domain_supplier_link_check_classify($stored,
    ['text'=>"چای بهاران ۵۰۰ گرم\nقیمت: ۱۳۵٬۰۰۰ تومان", 'route'=>'railway']);
check_link($decisionRailwayChanged['outcome'] === 'changed' && $decisionRailwayChanged['route'] === 'railway',
    'classify carries the railway route on a changed decision');
echo "ALL LINK CHECKS PASSED\n";
