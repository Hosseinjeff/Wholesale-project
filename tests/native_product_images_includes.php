<?php
/** Product thumbnails — Gap 3 harness: the import must load the
 * wp-admin sideload includes itself (2026-12-01).
 *
 * Gap 3: in a non-admin context (WP-Cron tick, wp-load probe) the
 * functions media_handle_sideload / wp_tempnam / wp_get_attachment_url
 * do not exist, because nothing ever loads wp-admin/includes/{file,
 * media, image}.php — and the import failed closed with
 * sideload_unavailable on every photo whose fetch had already
 * succeeded (Beer re-proof, 2026-12-01). The fix is a require_once of
 * the three includes inside molavi_domain_product_image_import, before
 * the function_exists guard.
 *
 * Why a separate file: the main harness (native_product_images.php)
 * STUBS those three functions at the top, so the guard can never fire
 * there — the same blind-spot class as Gap 2. PHP cannot undefine a
 * function once declared, so this file runs the import in a process
 * where the sideload functions are NOT pre-defined at all. The only
 * implementations available are the ones this file writes into
 * ABSPATH/wp-admin/includes/*.php — i.e. exactly what the import's
 * require_once loads in the real non-admin context.
 *
 * Run: php tests/native_product_images_includes.php
 *   [path-to-product-images.php]   (default: the worktree file)
 * Negative control: run it against the pre-fix file and the import
 * must return sideload_unavailable (the new checks fail).
 */
declare(strict_types=1);
define('MOLAVI_STATE_ROOT', sys_get_temp_dir() . '/molavi-product-images-includes-' . bin2hex(random_bytes(5)));
define('ABSPATH', MOLAVI_STATE_ROOT . '/wp/');
@mkdir(ABSPATH . 'wp-admin/includes/', 0755, true);

// Real include files: the ONLY implementations of the sideload
// functions in this process. The harness itself defines none of them.
file_put_contents(ABSPATH . 'wp-admin/includes/file.php', <<<'PHP'
<?php
function wp_tempnam($name) { return tempnam(sys_get_temp_dir(), $name); }
PHP);
file_put_contents(ABSPATH . 'wp-admin/includes/media.php', <<<'PHP'
<?php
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
PHP);
file_put_contents(ABSPATH . 'wp-admin/includes/image.php', <<<'PHP'
<?php
// No image.php helper is needed by the fake sideload above; the file
// exists so the import's require_once of the real include set succeeds.
PHP);

$GLOBALS['options'] = [];
$GLOBALS['attachments'] = [];
$GLOBALS['next_attachment'] = 500;
$GLOBALS['sideload_calls'] = [];
$GLOBALS['wp_error_next'] = false;
$GLOBALS['fetch_jpeg'] = "\xFF\xD8\xFF\xE0" . str_repeat("\x01", 2000);
$pass = 0; $fail = 0;
function inc_check(bool $ok, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS $label\n"; }
    else { $fail++; echo "FAIL $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
}
// Core WP functions: always available, even in a non-admin context
// (unlike the wp-admin sideload includes). These are the only WP
// functions this harness defines itself.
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
function is_wp_error($value) { return $value instanceof WP_Error; }
class WP_Error {
    public function __construct(public string $code = 'error', public string $message = '') {}
}

$implFile = $argv[1] ?? (__DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-domain-product-images.php');
require $implFile;

function inc_fetch(array $product): array {
    return ['bytes' => $GLOBALS['fetch_jpeg'], 'mime' => 'image/jpeg'];
}

// 1. The blind spot, proven: before any import, the sideload
// functions do NOT exist in this process — nothing stubbed them.
inc_check(!function_exists('media_handle_sideload'), 'includes: media_handle_sideload NOT defined before the import (no stub)');
inc_check(!function_exists('wp_tempnam'), 'includes: wp_tempnam NOT defined before the import (no stub)');
inc_check(!function_exists('wp_get_attachment_url'), 'includes: wp_get_attachment_url NOT defined before the import (no stub)');

// 2. One import: the import itself must load the includes, then
// sideload and store the photo.
$r = molavi_domain_product_image_import(
    ['product_id' => 'gap3-beer', 'name' => 'Beer', 'image_file_id' => 'AgACAgQAAxkBAAAA1', 'image_file_unique_id' => 'AQADgap301', 'source_post_url' => 'https://t.me/bonakdarjavan/1523'],
    'inc_fetch'
);
inc_check($r['ok'] && !$r['reused'] && $r['code'] === 'imported' && $r['url'] !== '', 'includes: import loads the includes and stores the photo', json_encode($r));
inc_check(count($GLOBALS['sideload_calls']) === 1, 'includes: exactly one sideload call');
inc_check(function_exists('media_handle_sideload') && function_exists('wp_tempnam') && function_exists('wp_get_attachment_url'), 'includes: sideload functions exist after the import (loaded by the import itself)');
inc_check($r['url'] !== '' && molavi_domain_product_image_url_for_product('gap3-beer', 'AgACAgQAAxkBAAAA1', 'AQADgap301') === $r['url'], 'includes: stored url resolves for the product');

// 3. Second import reuses without a second sideload.
$r2 = molavi_domain_product_image_import(
    ['product_id' => 'gap3-beer', 'name' => 'Beer', 'image_file_id' => 'AgACAgQAAxkBAAAA1', 'image_file_unique_id' => 'AQADgap301', 'source_post_url' => 'https://t.me/bonakdarjavan/1523'],
    'inc_fetch'
);
inc_check($r2['ok'] && $r2['reused'] && $r2['url'] === $r['url'], 'includes: second import reuses the stored photo', json_encode($r2));
inc_check(count($GLOBALS['sideload_calls']) === 1, 'includes: still one sideload after re-import');

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
