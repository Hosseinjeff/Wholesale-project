<?php
declare(strict_types=1);
/**
 * Slice 3 native ingestion parity (CLI harness, repo pattern).
 * Run: php tests/native_ingestion.php
 * Covers the pure classifier/queue pieces against the Railway behaviour
 * in app.py / catalog/durable.py / catalog/media.py / catalog/status.py /
 * catalog/sync.py. The live end-to-end (real corpus message through the
 * REST receiver into inbox + batch job) is verified on staging by the
 * slice-3 probe, not here: this file uses compact synthetic updates so
 * it stays self-contained and deterministic.
 */
define('ABSPATH', '/synthetic/');
define('MOLAVI_REFERENCE_BRIDGE_TOKEN', str_repeat('s', 40));
define('MOLAVI_REFERENCE_SERVER_URL', 'https://example.invalid');
define('MOLAVI_STATE_ROOT', sys_get_temp_dir() . '/molavi-domain-ingestion-' . bin2hex(random_bytes(6)));
define('TELEGRAM_OPERATOR_CHAT_IDS', '424242');
define('BALE_OPERATOR_CHAT_IDS', '424242');
define('TELEGRAM_WEBHOOK_SECRET', 'test-secret-test-secret-test12');
$GLOBALS['options'] = ['molavi_state_active' => true];
$GLOBALS['caps_actions'] = [];
$GLOBALS['http_calls'] = [];
function add_action(...$args) {}
function add_filter(...$args) {}
function remove_filter(...$args) {}
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = false) { $GLOBALS['options'][$key] = $value; return true; }
function register_rest_route($namespace, $route, $args) { $GLOBALS['caps_routes'][$route] = $args; }
function home_url($path = '') { return 'https://staging.molavisale.ir' . $path; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_json_encode($data) { return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
function wp_remote_retrieve_body($response) { return $response['body'] ?? ''; }
function wp_remote_retrieve_response_code($response) { return (int) ($response['response']['code'] ?? 0); }
function wp_remote_retrieve_header($response, $header) { return ''; }
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function wp_safe_remote_post($url, $args) {
    $GLOBALS['http_calls'][] = ['url' => $url, 'body' => $args['body'] ?? ''];
    // Canned Railway webhook answer: the operator command was handled.
    return ['body' => '{"status":"command","command":"store"}', 'response' => ['code' => 200]];
}
class WP_Error { function __construct(...$args) {} function get_error_code() { return 'x'; } function get_error_message() { return ''; } }
class WP_REST_Response { public $data; public $status; function __construct($data, $status = 200) { $this->data = $data; $this->status = $status; } }
require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-state-host.php';
require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-core.php';
require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-schemas.php';
require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-jobs.php';
require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-ingestion.php';
require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-read-models.php';
require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-gateway.php';
(new SQLite3(molavi_state_path('pipeline')))->close();
register_shutdown_function(static function (): void {
    foreach (glob(MOLAVI_STATE_ROOT . '/*') as $file) unlink($file);
    rmdir(MOLAVI_STATE_ROOT);
});
$count = 0;
function ing_check($ok, $label) { global $count; if (!$ok) throw new RuntimeException($label); $count++; }

// --- extractors -------------------------------------------------------
$channelPost = ['message_id' => 7330, 'date' => 1760795562,
    'chat' => ['id' => -100123, 'type' => 'channel', 'username' => 'top_shop_rahimi', 'title' => 'Top Shop Rahimi'],
    'text' => 'چای شهرزاد ۴۰۰ گرمی ۱۲۰٬۰۰۰ تومان',
    'photo' => [
        ['file_id' => 'SMALLFILEID123', 'file_unique_id' => 'u1', 'width' => 100, 'height' => 100, 'file_size' => 1000],
        ['file_id' => 'LARGEFILEID456', 'file_unique_id' => 'u2', 'width' => 800, 'height' => 800, 'file_size' => 90000]]];
[$data, $source] = molavi_domain_ingest_payload($channelPost, 'telegram');
ing_check($source === 'channel', 'channel post source');
ing_check($data['channel_username'] === '@top_shop_rahimi', 'channel username');
ing_check($data['url'] === 'https://t.me/top_shop_rahimi/7330', 'channel post url');
ing_check($data['source_timestamp_basis'] === 'supplier_channel_update', 'channel timestamp basis');
ing_check($data['image_file_id'] === 'LARGEFILEID456', 'largest photo wins');
ing_check($data['media_type'] === 'photo', 'photo media type');

$forward = ['message_id' => 777, 'date' => 1760799000, 'from' => ['username' => 'owner'],
    'chat' => ['id' => 424242, 'type' => 'private'], 'text' => 'چای شهرزاد',
    'forward_origin' => ['type' => 'channel', 'chat' => ['title' => 'Top Shop Rahimi', 'username' => 'top_shop_rahimi'],
        'message_id' => 7330, 'date' => 1760795562]];
[$fdata, $fsource] = molavi_domain_ingest_payload($forward, 'telegram');
ing_check($fsource === 'forward', 'forward source');
ing_check($fdata['channel_username'] === '@top_shop_rahimi', 'forward channel');
ing_check($fdata['source_timestamp_basis'] === 'supplier_channel_forward', 'forward timestamp basis');
ing_check($fdata['chat_type'] === 'private', 'forward stamp keeps private chat');

$bale = ['message_id' => 55, 'date' => 1760799000, 'from' => ['username' => 'owner'],
    'chat' => ['id' => 3131, 'type' => 'private'], 'text' => 'سلام',
    'forward_from_chat' => ['title' => 'Shop', 'username' => 'shop1'], 'forward_from_message_id' => 73];
[$bdata, $bsource] = molavi_domain_ingest_payload($bale, 'bale');
ing_check($bsource === 'forward', 'bale forward source');
ing_check($bdata['url'] === 'https://bale.ai/shop1/73', 'bale forward uses the supplier post ID');
unset($bale['forward_from_message_id']);
ing_check(molavi_domain_ingest_payload($bale, 'bale')[0]['url'] === '', 'bale forward without an original ID has no source URL');
ing_check($bdata['source_timestamp_basis'] === 'forward_receipt', 'bale forward basis');

$group = ['message_id' => 9, 'text' => 'hi', 'chat' => ['id' => -5, 'type' => 'supergroup']];
ing_check(molavi_domain_ingest_update(['message' => $group], 'telegram')['status'] === 'ignored', 'group ignored');

// --- commands + prompt answers (catalog/status.py, catalog/sync.py) --
ing_check(molavi_domain_ingest_command('/store') === 'store', 'slash store');
ing_check(molavi_domain_ingest_command('/products@molavibot') === 'products', 'bot-suffixed command');
ing_check(molavi_domain_ingest_command('وضعیت فروشگاه') === 'store', 'phrase command');
ing_check(molavi_domain_ingest_command('چای شهرزاد ۴۰۰ گرمی') === null, 'supplier text is not a command');
ing_check(molavi_domain_ingest_prompt_answer('باشه') === true, 'accept answer');
ing_check(molavi_domain_ingest_prompt_answer('رد') === true, 'skip answer');
ing_check(molavi_domain_ingest_prompt_answer('۱۲۰٬۰۰۰ تومان') === true, 'price answer');
ing_check(molavi_domain_ingest_prompt_answer('چای شهرزاد') === false, 'supplier text is not an answer');

// --- receive: byte-identical receipt key ------------------------------
// Fixed identity, key computed by Python:
// json.dumps(identity, sort_keys=True, ensure_ascii=False) -> sha256.
$fixed = ['channel' => 'telegram', 'channel_username' => '@top_shop_rahimi',
    'id' => 'https://t.me/top_shop_rahimi/7330', 'content' => 'TEST',
    'image_file_id' => null, 'media_group_id' => null, 'source_update_at' => '',
    'url' => 'https://t.me/top_shop_rahimi/7330'];
$receipt = molavi_domain_ingest_receive($fixed);
ing_check($receipt['key'] === '4f17bffd9559aa49609fcba881d793677a02783cf690b204692814ea4f68972c', 'receive key matches Python durable.encode');
ing_check($receipt['inserted'] === true, 'first receipt inserts');
ing_check(molavi_domain_ingest_receive($fixed)['inserted'] === false, 'duplicate delivery dedupes');

// --- batch: unbatched rows become one batch job -----------------------
molavi_domain_tx('pipeline', static fn(SQLite3 $db) => molavi_domain_sql($db,
    "INSERT INTO molavi_state_executors VALUES ('batch','wordpress',?) ON CONFLICT(kind) DO UPDATE SET host='wordpress'", [microtime(true)]));
molavi_domain_tx('pipeline', static fn(SQLite3 $db) => molavi_domain_sql($db,
    'UPDATE inbox SET received_at=? WHERE id=?', [microtime(true) - 10.0, $receipt['key']]));
$jobId = molavi_domain_batch_inbox();
ing_check($jobId !== null && str_starts_with($jobId, 'batch:'), 'batch job created');
$job = molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_row($db, 'SELECT * FROM jobs WHERE id=?', [$jobId]));
$payload = json_decode($job['payload'], true);
ing_check($payload['mode'] === 'batch_ingest' && $payload['expected_count'] === 1, 'batch payload shape');
ing_check($payload['messages'][0]['content'] === 'TEST', 'batch carries the inbox payload');
ing_check(molavi_domain_batch_inbox() === null, 'nothing left to batch');

// --- batch notices: Railway-compatible receipt key, idempotent --------
$notices = molavi_domain_ingest_queue_batch_notices(
    ['batch_id' => substr($jobId, 6), 'messages' => [['chat_id' => -100123, 'channel' => 'telegram']]],
    ['status' => 'success', 'products_by_sender' => ['telegram:-100123' => 2]]);
ing_check($notices === 1, 'one notice queued');
$notice = molavi_domain_read('pipeline', static fn(SQLite3 $db) => molavi_domain_row($db, "SELECT * FROM jobs WHERE kind='notice'"));
ing_check($notice !== null && preg_match('/^notice:[0-9a-f]{32}:-100123:telegram:[0-9a-f]{16}$/D', $notice['id']) === 1, 'notice receipt key scheme');
$noticePayload = json_decode($notice['payload'], true);
ing_check(str_contains((string) $noticePayload['text'], '2 پیشنهاد از پیام استخراج شد'), 'notice text counts products');
molavi_domain_ingest_queue_batch_notices(
    ['batch_id' => substr($jobId, 6), 'messages' => [['chat_id' => -100123, 'channel' => 'telegram']]],
    ['status' => 'success', 'products_by_sender' => ['telegram:-100123' => 2]]);
$noticeCount = molavi_domain_read('pipeline', static fn(SQLite3 $db) =>
    (int) (molavi_domain_row($db, "SELECT COUNT(*) c FROM jobs WHERE kind='notice'")['c'] ?? 0));
ing_check($noticeCount === 1, 'identical notice re-queue is idempotent');

// --- command relay: allowlisted operator, Railway answers verbatim ----
$result = molavi_domain_ingest_update(['message' => ['message_id' => 1, 'date' => 1, 'from' => ['username' => 'owner'],
    'chat' => ['id' => 424242, 'type' => 'private'], 'text' => '/store']], 'telegram');
ing_check($result['status'] === 'command' && ($result['relayed'] ?? false) === true, 'command relayed to Railway');
ing_check(count($GLOBALS['http_calls']) === 1 && str_ends_with($GLOBALS['http_calls'][0]['url'], '/webhook'), 'relay hits Railway webhook');

// --- supplier channel allowlist ---------------------------------------
$inboxCount = static fn(): int => (int) (molavi_domain_read('pipeline', static fn(SQLite3 $db) =>
    molavi_domain_row($db, 'SELECT COUNT(*) c FROM inbox')['c'] ?? 0));
$before = $inboxCount();
$unknownPost = ['channel_post' => ['message_id' => 9001, 'date' => 1760795562,
    'chat' => ['id' => -100999, 'type' => 'channel', 'username' => 'unknown_shop', 'title' => 'Unknown'],
    'text' => 'چای ۱۲۰٬۰۰۰ تومان']];
$result = molavi_domain_ingest_update($unknownPost, 'telegram');
ing_check($result['status'] === 'quarantined' && $result['channel_state'] === 'pending', 'unknown channel quarantined');
ing_check($inboxCount() === $before, 'quarantined post not queued');
$approvedPost = ['channel_post' => ['message_id' => 9002, 'date' => 1760795562,
    'chat' => ['id' => -100123, 'type' => 'channel', 'username' => 'top_shop_rahimi', 'title' => 'Top Shop Rahimi'],
    'text' => 'چای ۱۲۰٬۰۰۰ تومان']];
ing_check(molavi_domain_ingest_update($approvedPost, 'telegram')['status'] === 'success', 'seeded channel passes');
ing_check($inboxCount() === $before + 1, 'approved post queued');
$unknownForward = ['message' => ['message_id' => 9003, 'date' => 1760799000,
    'from' => ['username' => 'owner'], 'chat' => ['id' => 424242, 'type' => 'private'],
    'text' => 'چای', 'forward_origin' => ['type' => 'channel', 'message_id' => 5, 'date' => 1760795562,
        'chat' => ['id' => -100888, 'type' => 'channel', 'username' => 'other_shop', 'title' => 'Other']]]];
ing_check(molavi_domain_ingest_update($unknownForward, 'telegram')['status'] === 'quarantined', 'unknown forward quarantined');
ing_check($inboxCount() === $before + 1, 'quarantined forward not queued');
$ops = molavi_domain_operations([])['operations'];
ing_check(count($ops['pending_supplier_channels']) === 2, 'pending supplier channels listed');
ing_check(count($ops['approved_supplier_channels']) === 3, 'seeded supplier channels listed');
$pendingRow = null;
foreach ($ops['pending_supplier_channels'] as $row)
    if ($row['channel_key'] === 'telegram:unknown_shop') $pendingRow = $row;
ing_check($pendingRow !== null && $pendingRow['sample_url'] === 'https://t.me/unknown_shop/9001', 'sample post link recorded');
$decision = molavi_domain_supplier_channel_decision(
    ['action' => 'approve', 'channel_key' => 'telegram:unknown_shop',
     'expected_revision' => (int) $pendingRow['revision']], 'wp:7');
ing_check($decision['state'] === 'approved' && $decision['revision'] === (int) $pendingRow['revision'] + 1, 'approve advances revision');
$retry = molavi_domain_supplier_channel_decision(
    ['action' => 'approve', 'channel_key' => 'telegram:unknown_shop',
     'expected_revision' => (int) $pendingRow['revision']], 'wp:7');
ing_check($retry['already_done'] === true, 'decision retry is already_done');
ing_check(molavi_domain_ingest_update($unknownPost, 'telegram')['status'] === 'success', 'approved channel now passes');
try {
    molavi_domain_supplier_channel_decision(
        ['action' => 'reject', 'channel_key' => 'telegram:unknown_shop', 'expected_revision' => 1], 'wp:7');
    ing_check(false, 'stale revision conflicts');
} catch (MolaviWorkflowError $e) {
    ing_check($e->getMessage() === 'supplier_channel_changed', 'stale revision conflicts');
}

// --- legacy / unknown-origin forwards: default-deny -------------------
$forwardBase = ['message_id' => 9100, 'date' => 1760799000,
    'from' => ['id' => 424242], 'chat' => ['id' => 424242, 'type' => 'private'],
    'text' => 'چای ۱۲۰٬۰۰۰ تومان'];
$before = $inboxCount();
foreach (['channel', 'group', 'supergroup'] as $legacyType) {
    $legacy = $forwardBase + ['forward_from_chat' => ['id' => -4004, 'type' => $legacyType,
        'title' => 'Legacy Shop', 'username' => 'legacy_shop'],
        'forward_from_message_id' => 7, 'forward_date' => 1760795562];
    $result = molavi_domain_ingest_update(['message' => $legacy], 'telegram');
    ing_check($result['status'] === 'quarantined', 'legacy ' . $legacyType . ' forward quarantined');
}
ing_check($inboxCount() === $before, 'legacy forwards not queued');
$ops = molavi_domain_operations([])['operations'];
$legacyRow = null;
foreach ($ops['pending_supplier_channels'] as $row)
    if ($row['channel_key'] === 'telegram:legacy_shop') $legacyRow = $row;
ing_check($legacyRow !== null && (string) $legacyRow['chat_id'] === '-4004'
    && $legacyRow['sample_url'] === 'https://t.me/legacy_shop/7', 'legacy forward identity recorded');

$unknownOrigins = [
    ['forward_origin' => ['type' => 'mystery', 'date' => 1760795562]],
    ['forward_origin' => ['date' => 1760795562]],
    ['forward_origin' => []],
    ['forward_origin' => ['type' => 'user', 'date' => 1760795562]],
    ['forward_origin' => ['type' => 'hidden_user', 'date' => 1760795562]],
    ['forward_origin' => ['type' => 'channel', 'date' => 1760795562]],
    ['forward_from_chat' => []],
    ['forward_from' => []],
    ['forward_date' => 1760795562],
];
foreach ($unknownOrigins as $extra) {
    $result = molavi_domain_ingest_update(['message' => $forwardBase + $extra], 'telegram');
    ing_check($result['status'] === 'quarantined'
        && ($result['channel_state'] ?? '') === 'unidentified', 'unknown origin quarantined');
}
// Bale: empty forward_from_chat without a positive forward_from quarantines.
$result = molavi_domain_ingest_update(
    ['message' => $forwardBase + ['forward_from_chat' => []]], 'bale');
ing_check($result['status'] === 'quarantined'
    && ($result['channel_state'] ?? '') === 'unidentified', 'bale empty forward chat quarantined');
ing_check($inboxCount() === $before, 'unknown-origin forwards not queued');

// Positively user / hidden-user forwards stay exempt.
foreach ([
    ['forward_origin' => ['type' => 'hidden_user', 'date' => 1760795562,
        'sender_user_name' => 'Seller']],
    ['forward_from' => ['id' => 55, 'first_name' => 'Seller'], 'forward_date' => 1760795562],
    ['forward_sender_name' => 'Seller', 'forward_date' => 1760795562],
] as $extra) {
    $result = molavi_domain_ingest_update(['message' => $forwardBase + $extra], 'telegram');
    ing_check($result['status'] === 'success', 'user/hidden-user forward passes');
}

// Reject the pending legacy channel: later forwards stay quarantined.
$decision = molavi_domain_supplier_channel_decision(
    ['action' => 'reject', 'channel_key' => 'telegram:legacy_shop',
     'expected_revision' => (int) $legacyRow['revision']], 'wp:7');
ing_check($decision['state'] === 'rejected', 'legacy channel rejected');
$legacyAgain = $forwardBase + ['forward_from_chat' => ['id' => -4004, 'type' => 'group',
    'title' => 'Legacy Shop', 'username' => 'legacy_shop'],
    'forward_from_message_id' => 8, 'forward_date' => 1760795562];
$result = molavi_domain_ingest_update(['message' => $legacyAgain], 'telegram');
ing_check($result['status'] === 'quarantined'
    && ($result['channel_state'] ?? '') === 'rejected', 'rejected legacy channel quarantined');

// --- Bale channel post: quarantine, approve, revoke -------------------
$balePost = ['channel_post' => ['message_id' => 9201, 'date' => 1760795562,
    'chat' => ['id' => 888, 'type' => 'channel', 'username' => 'bale_shop', 'title' => 'Bale Shop'],
    'text' => 'چای ۱۲۰٬۰۰۰ تومان']];
$before = $inboxCount();
$result = molavi_domain_ingest_update($balePost, 'bale');
ing_check($result['status'] === 'quarantined'
    && ($result['channel_key'] ?? '') === 'bale:bale_shop', 'bale channel post quarantined');
ing_check($inboxCount() === $before, 'quarantined bale post not queued');
$ops = molavi_domain_operations([])['operations'];
$baleRow = null;
foreach ($ops['pending_supplier_channels'] as $row)
    if ($row['channel_key'] === 'bale:bale_shop') $baleRow = $row;
ing_check($baleRow !== null && $baleRow['sample_url'] === 'https://bale.ai/bale_shop/9201',
    'bale pending identity recorded');
$decision = molavi_domain_supplier_channel_decision(
    ['action' => 'approve', 'channel_key' => 'bale:bale_shop',
     'expected_revision' => (int) $baleRow['revision']], 'wp:7');
ing_check($decision['state'] === 'approved', 'bale channel approved');
$balePost['channel_post']['message_id'] = 9202;
ing_check(molavi_domain_ingest_update($balePost, 'bale')['status'] === 'success',
    'approved bale channel passes');
ing_check($inboxCount() === $before + 1, 'approved bale post queued');
// Revoke the approval: the next post quarantines as rejected.
$decision = molavi_domain_supplier_channel_decision(
    ['action' => 'reject', 'channel_key' => 'bale:bale_shop',
     'expected_revision' => (int) $decision['revision']], 'wp:7');
ing_check($decision['state'] === 'rejected', 'bale approval revoked');
$balePost['channel_post']['message_id'] = 9203;
$result = molavi_domain_ingest_update($balePost, 'bale');
ing_check($result['status'] === 'quarantined'
    && ($result['channel_state'] ?? '') === 'rejected', 'revoked bale channel quarantined');
ing_check($inboxCount() === $before + 1, 'revoked bale post not queued');

echo 'PASS native ingestion ' . $count . " checks\n";
