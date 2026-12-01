<?php
/** Product thumbnails in WordPress media — thumbnail fix (2026-12-01).
 *
 * Photos are not lost (138 of 141 products carry an image_file_id) but
 * the card renders them through the host's /media/file/<id>, which asks
 * Telegram with the staging bot's token — and a Telegram file_id only
 * works for the bot that received the photo. These ids came from the
 * supplier-channel harvest, so Telegram 400s most of them and the card
 * silently swaps in the letter badge. Fix: fetch each photo once and
 * store it in WP media; the card uses the WP media URL. One attachment
 * per unique photo (dedupe by file_unique_id, content-hash fallback).
 *
 * Harness: synthetic runtime, no WP database, no network, no tick.
 * The fetch is injected (callable returning bytes), exactly like the
 * link check's fetch seam — the live route is the host bridge
 * (POST /pipeline/telegram-photo, proven by the Main-chat route probe:
 * host text route returns real post text; WP-direct is dead on staging
 * by policy). The bridge call itself is stubbed here and its photo-URL
 * extraction + download live in the host (catalog/telegram_photo.py,
 * covered by tests/test_telegram_photo.py). Run:
 * php tests/native_product_images.php
 * Negative control: on main (no product-images.php) the require below
 * fatals — the feature does not exist there.
 */
declare(strict_types=1);
define('MOLAVI_STATE_ROOT', sys_get_temp_dir() . '/molavi-product-images-' . bin2hex(random_bytes(5)));
define('ABSPATH', MOLAVI_STATE_ROOT . '/wp/');
@mkdir(ABSPATH . 'wp-admin/includes/', 0755, true);
foreach (['file', 'image', 'media'] as $stub) touch(ABSPATH . 'wp-admin/includes/' . $stub . '.php');
$GLOBALS['options'] = [];
$GLOBALS['attachments'] = [];
$GLOBALS['next_attachment'] = 500;
$GLOBALS['sideload_calls'] = [];
$GLOBALS['fetch_calls'] = 0;
$GLOBALS['fetch_mode'] = 'jpeg';
$GLOBALS['fetch_jpeg'] = "\xFF\xD8\xFF\xE0" . str_repeat("\x01", 2000);
$GLOBALS['fetch_png'] = "\x89PNG\r\n\x1a\n" . str_repeat("\x02", 2000);
$GLOBALS['fetch_webp'] = 'RIFF' . "\x00\x00\x00\x00" . 'WEBP' . str_repeat("\x03", 2000);
$GLOBALS['wp_error_next'] = false;
$GLOBALS['photo_mode'] = 'ok';
$pass = 0; $fail = 0;
function pi_check(bool $ok, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS $label\n"; }
    else { $fail++; echo "FAIL $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
}
function add_action(...$args) {}
function add_filter(...$args) {}
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = false) { $GLOBALS['options'][$key] = $value; }
function add_option($key, $value, $a = '', $b = false) {
    if (isset($GLOBALS['options'][$key])) return false;
    $GLOBALS['options'][$key] = $value;
    return true;
}
function delete_option($key) { unset($GLOBALS['options'][$key]); }
function wp_tempnam($name) { return tempnam(sys_get_temp_dir(), $name); }
function is_wp_error($value) { return $value instanceof WP_Error; }
class WP_Error {
    public function __construct(public string $code = 'error', public string $message = '') {}
}
function media_handle_sideload($image, $post, $title) {
    if (!is_file($image['tmp_name'])) throw new RuntimeException('bad tmp image');
    $bytes = file_get_contents($image['tmp_name']);
    unlink($image['tmp_name']);
    if ($GLOBALS['wp_error_next']) { $GLOBALS['wp_error_next'] = false; return new WP_Error('sideload_failed', 'boom'); }
    $id = $GLOBALS['next_attachment']++;
    $GLOBALS['attachments'][$id] = ['name' => $image['name'], 'bytes' => $bytes, 'post' => $post, 'title' => $title];
    $GLOBALS['sideload_calls'][] = $id;
    return $id;
}
function wp_get_attachment_url($id) {
    return isset($GLOBALS['attachments'][(int) $id]) ? 'https://staging.molavisale.ir/wp-content/uploads/molavi-' . (int) $id . '.jpg' : '';
}
/** Stub for the host bridge call (molavi-domain-ai.php). The harness
 * never loads ai.php; this stub answers from $GLOBALS['photo_mode']:
 * ok | transport | no_photo | garbage | bad_b64 | no_b64. */
function molavi_domain_telegram_photo_detailed(string $url): array {
    $mode = $GLOBALS['photo_mode'];
    if ($mode === 'transport') return ['ok' => false, 'transport' => true, 'code' => 'http_502'];
    if ($mode === 'no_photo') return ['ok' => false, 'transport' => false, 'code' => 'no_photo'];
    if ($mode === 'garbage') return ['ok' => true, 'transport' => false, 'status' => 200, 'photo_url' => 'https://cdn4.telegram.org/file/ABC/photo.jpg', 'mime' => 'text/plain', 'bytes_b64' => base64_encode('not an image at all, just text')];
    if ($mode === 'bad_b64') return ['ok' => true, 'transport' => false, 'status' => 200, 'photo_url' => 'https://cdn4.telegram.org/file/ABC/photo.jpg', 'mime' => 'image/jpeg', 'bytes_b64' => '!!!not-base64!!!'];
    if ($mode === 'no_b64') return ['ok' => true, 'transport' => false, 'status' => 200, 'photo_url' => 'https://cdn4.telegram.org/file/ABC/photo.jpg', 'mime' => 'image/jpeg', 'bytes_b64' => null];
    return ['ok' => true, 'transport' => false, 'status' => 200, 'photo_url' => 'https://cdn4.telegram.org/file/ABC/photo.jpg', 'mime' => 'image/jpeg', 'bytes_b64' => base64_encode($GLOBALS['fetch_jpeg'])];
}

require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-product-images.php';

function pi_fetch(array $product): array {
    $GLOBALS['fetch_calls']++;
    $mode = $GLOBALS['fetch_mode'];
    if ($mode === 'fail') return ['error' => 'fetch_failed'];
    if ($mode === 'garbage') return ['bytes' => 'not an image at all, just text', 'mime' => 'text/plain'];
    if ($mode === 'png') return ['bytes' => $GLOBALS['fetch_png'], 'mime' => 'image/png'];
    if ($mode === 'webp') return ['bytes' => $GLOBALS['fetch_webp'], 'mime' => 'image/webp'];
    return ['bytes' => $GLOBALS['fetch_jpeg'], 'mime' => 'image/jpeg'];
}
function pi_product(string $id, string $file, string $unique, string $url = 'https://t.me/bonakdarjavan/1523'): array {
    return ['product_id' => $id, 'name' => 'Test ' . $id, 'image_file_id' => $file, 'image_file_unique_id' => $unique, 'source_post_url' => $url];
}

// 1. Dedupe keys.
pi_check(molavi_domain_product_image_dedupe_key('AQADabc123', null) === 'tg:AQADabc123', 'dedupe key: unique id wins');
pi_check(molavi_domain_product_image_dedupe_key('AQADabc123', $GLOBALS['fetch_jpeg']) === 'tg:AQADabc123', 'dedupe key: unique id wins over bytes');
pi_check(molavi_domain_product_image_dedupe_key('AQADabc123', null) !== molavi_domain_product_image_dedupe_key('AQADxyz999', null), 'dedupe key: different unique, different key');
pi_check(molavi_domain_product_image_dedupe_key('', $GLOBALS['fetch_jpeg']) === 'sha256:' . hash('sha256', $GLOBALS['fetch_jpeg']), 'dedupe key: no unique, content hash fallback');
pi_check(molavi_domain_product_image_dedupe_key('', null) === '', 'dedupe key: neither unique nor bytes is empty');
pi_check(molavi_domain_product_image_dedupe_key('bad id with spaces!', null) === '', 'dedupe key: invalid unique id rejected');

// 2. Byte validation. (Photo-URL extraction from the t.me embed page
// now lives in the host — catalog/telegram_photo.py, covered by
// tests/test_telegram_photo.py — not in this WP file.)
pi_check(molavi_domain_product_image_bytes_extension($GLOBALS['fetch_jpeg']) === 'jpg', 'bytes: jpeg magic');
pi_check(molavi_domain_product_image_bytes_extension($GLOBALS['fetch_png']) === 'png', 'bytes: png magic');
pi_check(molavi_domain_product_image_bytes_extension($GLOBALS['fetch_webp']) === 'webp', 'bytes: webp magic');
pi_check(molavi_domain_product_image_bytes_extension('not an image at all, just text' . str_repeat('x', 2000)) === null, 'bytes: garbage rejected');
pi_check(molavi_domain_product_image_bytes_extension("\xFF\xD8\xFF") === null, 'bytes: too small rejected');
pi_check(molavi_domain_product_image_bytes_extension(str_repeat("\xFF\xD8\xFF\xE0", 3000000)) === null, 'bytes: too large rejected');

// 3. Import: first photo stores once.
$r = molavi_domain_product_image_import(pi_product('p1', 'AgACAgQAAxkBAAAA1', 'AQADaaa111'), 'pi_fetch');
pi_check($r['ok'] && !$r['reused'] && $r['code'] === 'imported' && $r['url'] !== '', 'import: first photo stored', json_encode($r));
pi_check(count($GLOBALS['sideload_calls']) === 1, 'import: exactly one sideload');
pi_check(molavi_domain_product_image_url_for_product('p1', 'AgACAgQAAxkBAAAA1', 'AQADaaa111') === $r['url'], 'lookup: stored url resolves for current photo');
$url1 = $r['url'];

// 4. Import again: no fetch, no second attachment, same URL.
$callsBefore = $GLOBALS['fetch_calls'];
$r2 = molavi_domain_product_image_import(pi_product('p1', 'AgACAgQAAxkBAAAA1', 'AQADaaa111'), 'pi_fetch');
pi_check($r2['ok'] && $r2['reused'] && $r2['url'] === $url1, 'import: second call reuses without fetching', json_encode($r2));
pi_check($GLOBALS['fetch_calls'] === $callsBefore, 'import: second call made no fetch');
pi_check(count($GLOBALS['sideload_calls']) === 1, 'import: still one attachment after re-import');

// 5. Dedupe by unique id: second product, same photo, different file id.
$r3 = molavi_domain_product_image_import(pi_product('p2', 'AgACAgQAAxkBAAAA2', 'AQADaaa111'), 'pi_fetch');
pi_check($r3['ok'] && $r3['reused'] && $r3['url'] === $url1, 'dedupe: same unique id reuses one attachment', json_encode($r3));
pi_check(count($GLOBALS['sideload_calls']) === 1, 'dedupe: still one attachment after same-photo second product');

// 6. Content-hash fallback: no unique id, same bytes.
$r4 = molavi_domain_product_image_import(pi_product('p3', 'AgACAgQAAxkBAAAA3', ''), 'pi_fetch');
pi_check($r4['ok'] && $r4['reused'] && $r4['url'] === $url1, 'dedupe: same bytes without unique id reuses one attachment', json_encode($r4));
pi_check(count($GLOBALS['sideload_calls']) === 1, 'dedupe: still one attachment after content-hash hit');

// 7. A genuinely different photo stores a second attachment.
$GLOBALS['fetch_jpeg'] = "\xFF\xD8\xFF\xE0" . str_repeat("\x09", 2000);
$r5 = molavi_domain_product_image_import(pi_product('p4', 'AgACAgQAAxkBAAAA4', 'AQADbbb222'), 'pi_fetch');
pi_check($r5['ok'] && !$r5['reused'] && $r5['url'] !== $url1, 'import: different photo stores second attachment', json_encode($r5));
pi_check(count($GLOBALS['sideload_calls']) === 2, 'import: two attachments for two photos');
$GLOBALS['fetch_jpeg'] = "\xFF\xD8\xFF\xE0" . str_repeat("\x01", 2000);

// 8. Fetch failure: fail-closed, no attachment, no registry change.
$GLOBALS['fetch_mode'] = 'fail';
$r6 = molavi_domain_product_image_import(pi_product('p5', 'AgACAgQAAxkBAAAA5', 'AQADccc333'), 'pi_fetch');
pi_check(!$r6['ok'] && $r6['code'] === 'fetch_failed' && $r6['url'] === '', 'fail-closed: fetch failure imports nothing', json_encode($r6));
pi_check(count($GLOBALS['sideload_calls']) === 2, 'fail-closed: fetch failure adds no attachment');
pi_check(molavi_domain_product_image_url_for_product('p5', 'AgACAgQAAxkBAAAA5', 'AQADccc333') === '', 'fail-closed: failed product has no url');
$failuresAfterFetchFail = molavi_domain_product_image_failures();
pi_check(($failuresAfterFetchFail['p5']['code'] ?? '') === 'fetch:fetch_failed', 'fail-closed: failure note keeps the specific fetch error', json_encode($failuresAfterFetchFail['p5'] ?? null));
$GLOBALS['fetch_mode'] = 'jpeg';

// 9. Retry backoff: failed product not due within 24h, due after.
$byProduct = molavi_domain_product_image_by_product();
$failures = molavi_domain_product_image_failures();
pi_check(!molavi_domain_product_image_import_due('p5', 'AgACAgQAAxkBAAAA5', 'AQADccc333', $byProduct, $failures, time()), 'backoff: failed product not due within 24h');
pi_check(molavi_domain_product_image_import_due('p5', 'AgACAgQAAxkBAAAA5', 'AQADccc333', $byProduct, $failures, time() + 86401), 'backoff: failed product due after 24h');

// 10. Garbage bytes: fail-closed.
$GLOBALS['fetch_mode'] = 'garbage';
$r7 = molavi_domain_product_image_import(pi_product('p6', 'AgACAgQAAxkBAAAA6', 'AQADddd444'), 'pi_fetch');
pi_check(!$r7['ok'] && $r7['code'] === 'invalid_bytes', 'fail-closed: garbage bytes import nothing', json_encode($r7));
pi_check(count($GLOBALS['sideload_calls']) === 2, 'fail-closed: garbage bytes add no attachment');
$GLOBALS['fetch_mode'] = 'jpeg';

// 11. Sideload WP_Error: fail-closed, no registry change.
// Fresh bytes so neither dedupe key hits and the sideload really runs.
$GLOBALS['fetch_jpeg'] = "\xFF\xD8\xFF\xE0" . str_repeat("\x08", 2000);
$GLOBALS['wp_error_next'] = true;
$r8 = molavi_domain_product_image_import(pi_product('p7', 'AgACAgQAAxkBAAAA7', 'AQADfff666'), 'pi_fetch');
pi_check(!$r8['ok'] && $r8['code'] === 'sideload_failed', 'fail-closed: sideload error imports nothing', json_encode($r8));
pi_check(molavi_domain_product_image_url_for_product('p7', 'AgACAgQAAxkBAAAA7', 'AQADfff666') === '', 'fail-closed: sideload error leaves no url');
$GLOBALS['fetch_jpeg'] = "\xFF\xD8\xFF\xE0" . str_repeat("\x01", 2000);

// 12. No image at all: out of scope, unchanged.
$r9 = molavi_domain_product_image_import(pi_product('p8', '', ''), 'pi_fetch');
pi_check(!$r9['ok'] && $r9['code'] === 'no_image', 'out-of-scope: product with no photo id is untouched', json_encode($r9));

// 13. Stale media: photo changed, old url no longer served.
pi_check(molavi_domain_product_image_url_for_product('p1', 'AgACAgQAAxkBAAAA9', 'AQADzzz999') === '', 'stale: changed photo returns no url (re-imports next tick)');
pi_check(molavi_domain_product_image_import_due('p1', 'AgACAgQAAxkBAAAA9', 'AQADzzz999', molavi_domain_product_image_by_product(), molavi_domain_product_image_failures(), time()), 'stale: changed photo is due an import');

// 14. Duplicate groups.
$dups = molavi_domain_product_image_duplicates([
    'a' => ['product_id' => 'a', 'name' => 'A', 'image_file_unique_id' => 'AQADdup001'],
    'b' => ['product_id' => 'b', 'name' => 'B', 'image_file_unique_id' => 'AQADdup001'],
    'c' => ['product_id' => 'c', 'name' => 'C', 'image_file_unique_id' => 'AQADsolo002'],
    'd' => ['product_id' => 'd', 'name' => 'D', 'image_file_unique_id' => ''],
    'p1' => ['product_id' => 'p1', 'name' => 'Test p1', 'image_file_unique_id' => 'AQADaaa111'],
    'p2' => ['product_id' => 'p2', 'name' => 'Test p2', 'image_file_unique_id' => 'AQADaaa111'],
]);
pi_check(count($dups['by_unique_id']) === 2, 'duplicates: two unique-id groups found', json_encode($dups['by_unique_id']));
$groupIds = array_map(static fn($g) => array_column($g['products'], 'product_id'), $dups['by_unique_id']);
pi_check(in_array(['a', 'b'], $groupIds, true) && in_array(['p1', 'p2'], $groupIds, true), 'duplicates: groups list the sharing products');
pi_check(count($dups['by_attachment']) === 1 && $dups['by_attachment'][0]['products'] === ['p1', 'p2', 'p3'], 'duplicates: one attachment shared by three products via dedupe', json_encode($dups['by_attachment']));

// 15. Tick: cap respected, already-stored skipped without fetch, failures counted.
// Fresh bytes so the tick products are new photos (n1 imports, n2-n5 dedupe-hit).
$GLOBALS['fetch_jpeg'] = "\xFF\xD8\xFF\xE0" . str_repeat("\x07", 2000);
$GLOBALS['fetch_calls'] = 0;
$tickProducts = [
    'p1' => pi_product('p1', 'AgACAgQAAxkBAAAA1', 'AQADaaa111'),
    'p2' => pi_product('p2', 'AgACAgQAAxkBAAAA2', 'AQADaaa111'),
    'p5' => pi_product('p5', 'AgACAgQAAxkBAAAA5', 'AQADccc333'),
    'n1' => pi_product('n1', 'AgACAgQAAxkBAAAA11', 'AQADn1'),
    'n2' => pi_product('n2', 'AgACAgQAAxkBAAAA12', 'AQADn2'),
    'n3' => pi_product('n3', 'AgACAgQAAxkBAAAA13', 'AQADn3'),
    'n4' => pi_product('n4', 'AgACAgQAAxkBAAAA14', 'AQADn4'),
    'n5' => pi_product('n5', 'AgACAgQAAxkBAAAA15', 'AQADn5'),
    'n6' => pi_product('n6', 'AgACAgQAAxkBAAAA16', 'AQADn6'),
];
$tick = molavi_domain_product_image_import_tick($tickProducts, 'pi_fetch', 5);
pi_check($tick['imported'] === 1 && $tick['reused'] === 4 && $tick['failed'] === 0, 'tick: cap 5 processes 5; first photo imports, rest dedupe-hit by content hash', json_encode($tick));
pi_check($GLOBALS['fetch_calls'] === 5, 'tick: already-stored and failed-recent products made no fetch');

// 16. Host-bridge fetch (stubbed molavi_domain_telegram_photo_detailed).
$GLOBALS['photo_mode'] = 'ok';
$wf = molavi_domain_product_image_fetch_via_host(pi_product('w1', 'AgACAgQAAxkBAAAA21', 'AQADw1'));
pi_check(isset($wf['bytes']) && $wf['bytes'] === $GLOBALS['fetch_jpeg'] && ($wf['mime'] ?? '') === 'image/jpeg', 'fetch-host: bridge returns the photo bytes', json_encode(array_keys($wf)));
$GLOBALS['photo_mode'] = 'transport';
$wf2 = molavi_domain_product_image_fetch_via_host(pi_product('w2', 'AgACAgQAAxkBAAAA22', 'AQADw2'));
pi_check(($wf2['error'] ?? '') === 'transport:http_502', 'fetch-host: host outage is a transport error, not a per-photo failure', json_encode($wf2));
$GLOBALS['photo_mode'] = 'no_photo';
$wf3 = molavi_domain_product_image_fetch_via_host(pi_product('w3', 'AgACAgQAAxkBAAAA23', 'AQADw3'));
pi_check(($wf3['error'] ?? '') === 'host:no_photo', 'fetch-host: post with no photo is host:no_photo', json_encode($wf3));
$GLOBALS['photo_mode'] = 'garbage';
$wf4 = molavi_domain_product_image_fetch_via_host(pi_product('w4', 'AgACAgQAAxkBAAAA24', 'AQADw4'));
pi_check(isset($wf4['bytes']) && $wf4['bytes'] === 'not an image at all, just text', 'fetch-host: host bytes are decoded and passed through (the import rejects non-photo bytes — section 10)', json_encode(array_keys($wf4)));
$GLOBALS['photo_mode'] = 'bad_b64';
$wf5 = molavi_domain_product_image_fetch_via_host(pi_product('w5', 'AgACAgQAAxkBAAAA25', 'AQADw5'));
pi_check(($wf5['error'] ?? '') === 'invalid_bytes', 'fetch-host: bad base64 from the host is rejected', json_encode($wf5));
$GLOBALS['photo_mode'] = 'no_b64';
$wf6 = molavi_domain_product_image_fetch_via_host(pi_product('w6', 'AgACAgQAAxkBAAAA26', 'AQADw6'));
pi_check(($wf6['error'] ?? '') === 'host:bad_response', 'fetch-host: host ok without bytes is a bad response', json_encode($wf6));
$GLOBALS['photo_mode'] = 'ok';
$wf7 = molavi_domain_product_image_fetch_via_host(pi_product('w7', 'AgACAgQAAxkBAAAA27', 'AQADw7', ''));
pi_check(($wf7['error'] ?? '') === 'no_source_url', 'fetch-host: missing source url is no_source_url', json_encode($wf7));
$wf8 = molavi_domain_product_image_fetch_via_host(pi_product('w8', 'AgACAgQAAxkBAAAA28', 'AQADw8', 'https://example.com/not-telegram'));
pi_check(($wf8['error'] ?? '') === 'no_source_url', 'fetch-host: non-telegram url rejected', json_encode($wf8));

// 17. Publisher-shaped rows: the live projection is a numerically-indexed
// list whose rows carry NO product_id (they carry `id` = Woo SKU and
// `source_record_id` = sheet Product ID). The tick must record imports
// under the real product id (source_record_id), never under the numeric
// list index — otherwise the card lookup by real product id never
// matches and the drain silently does nothing (Beer proof, 2026-12-01).
$GLOBALS['fetch_jpeg'] = "\xFF\xD8\xFF\xE0" . str_repeat("\x06", 2000);
$pubProducts = [
    ['id' => '21b2b5d71b1f', 'name' => 'آب جو بلک لیبل،۱۲ عددی', 'image_file_id' => 'AgACAgQAAxkBAAIcMmrigFDH9W9TrmkjPs45HGmCKJ0YAALVDmsbRZK4UjraKVmY3MWgAQADAgADeQADPQQ', 'image_file_unique_id' => '', 'source_post_url' => 'https://t.me/bonakdarjavan/1523', 'source_record_id' => '_____________________167421'],
    ['id' => 'sku-pub2', 'name' => 'Test pub2', 'image_file_id' => 'AgACAgQAAxkBAAAA31', 'image_file_unique_id' => 'AQADpub2', 'source_post_url' => 'https://t.me/bonakdarjavan/1523', 'source_record_id' => 'pub2'],
    ['id' => 'sku-pub3', 'name' => 'Test pub3', 'image_file_id' => 'AgACAgQAAxkBAAAA32', 'image_file_unique_id' => '', 'source_post_url' => 'https://t.me/bonakdarjavan/1523', 'source_record_id' => 'pub3'],
];
$pubTick = molavi_domain_product_image_import_tick($pubProducts, 'pi_fetch', 5);
pi_check($pubTick['imported'] === 1 && $pubTick['reused'] === 2 && $pubTick['failed'] === 0, 'tick publisher rows: first imports, rest dedupe-hit by content hash', json_encode($pubTick));
$byProductAfterPub = molavi_domain_product_image_by_product();
pi_check(isset($byProductAfterPub['_____________________167421']), 'tick publisher rows: Beer stored under its real product id, not the numeric index', json_encode(array_keys($byProductAfterPub)));
pi_check(!isset($byProductAfterPub['0']) && !isset($byProductAfterPub['1']) && !isset($byProductAfterPub['2']), 'tick publisher rows: no numeric list-index keys recorded');
pi_check(molavi_domain_product_image_url_for_product('_____________________167421', 'AgACAgQAAxkBAAIcMmrigFDH9W9TrmkjPs45HGmCKJ0YAALVDmsbRZK4UjraKVmY3MWgAQADAgADeQADPQQ', '') !== '', 'tick publisher rows: card lookup by real product id resolves the stored url');
pi_check(isset($byProductAfterPub['pub2']) && isset($byProductAfterPub['pub3']), 'tick publisher rows: other products stored under their source_record_id');
$dupsPub = molavi_domain_product_image_duplicates([
    ['id' => 'sku-a', 'name' => 'A', 'image_file_unique_id' => 'AQADdupPub', 'source_record_id' => 'pubA'],
    ['id' => 'sku-b', 'name' => 'B', 'image_file_unique_id' => 'AQADdupPub', 'source_record_id' => 'pubB'],
]);
pi_check(count($dupsPub['by_unique_id']) === 1 && array_column($dupsPub['by_unique_id'][0]['products'], 'product_id') === ['pubA', 'pubB'], 'duplicates publisher rows: groups list source_record_ids, not numeric indexes', json_encode($dupsPub['by_unique_id']));

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
