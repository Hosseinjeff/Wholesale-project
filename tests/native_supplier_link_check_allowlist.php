<?php
/** Supplier link checks: t.me allowlist in molavi_domain_http. Run: php tests/native_supplier_link_check_allowlist.php
 * Kept separate from native_supplier_link_checks.php because
 * molavi-domain-connectors.php defines molavi_domain_sheets, which the
 * main harness must stub. */
declare(strict_types=1);
define('MOLAVI_STATE_ROOT', sys_get_temp_dir().'/molavi-link-check-allowlist-'.bin2hex(random_bytes(5)));
define('ABSPATH', MOLAVI_STATE_ROOT.'/wp/');
function add_action(...$args) {}
function add_filter(...$args) {}
function remove_filter(...$args) {}
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['cache'][$key] = $value; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function wp_parse_url($url, $component = -1) { return $component === -1 ? parse_url($url) : parse_url($url, $component); }
function wp_remote_retrieve_response_code($response) { return $response['status']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function wp_safe_remote_request($url, $args = []) { return $GLOBALS['pages'][$url] ?? ['status'=>404, 'body'=>'']; }
function is_wp_error($value) { return false; }
function home_url($path = '') { return 'https://staging.molavisale.ir/'.$path; }
$root = __DIR__.'/../shop-wp/molavi-shop/runtime-host/';
foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-connectors'] as $module) require $root.'molavi-'.$module.'.php';
function check_allow($condition, string $label): void { if (!$condition) throw new RuntimeException($label); echo 'PASS '.$label."\n"; }
$GLOBALS['pages'] = [
    'https://t.me/supplierchan/100?embed=1' => ['status'=>200, 'body'=>'<div class="tgme_widget_message_text">hi</div>'],
    'https://t.me/supplierchan' => ['status'=>200, 'body'=>'channel'],
];
check_allow(wp_remote_retrieve_response_code(molavi_domain_http('GET', 'https://t.me/supplierchan/100?embed=1')) === 200, 'allowlist permits the t.me embed fetch');
check_allow(wp_remote_retrieve_response_code(molavi_domain_http('GET', 'https://t.me/supplierchan')) === 200, 'allowlist permits the t.me channel page');
try { molavi_domain_http('GET', 'https://evil.example/x'); check_allow(false, 'allowlist rejects other hosts'); }
catch (MolaviWorkflowError $e) { check_allow($e->getMessage() === 'native_connector_destination_rejected', 'allowlist rejects other hosts'); }
try { molavi_domain_http('POST', 'https://t.me/supplierchan/100'); check_allow(false, 'allowlist rejects POST to t.me'); }
catch (MolaviWorkflowError $e) { check_allow($e->getMessage() === 'native_connector_destination_rejected', 'allowlist rejects POST to t.me'); }
try { molavi_domain_http('GET', 'https://t.me/s/supplierchan/100'); check_allow(false, 'allowlist rejects the t.me /s/ path'); }
catch (MolaviWorkflowError $e) { check_allow($e->getMessage() === 'native_connector_destination_rejected', 'allowlist rejects the t.me /s/ path'); }
try { molavi_domain_http('GET', 'http://t.me/supplierchan/100'); check_allow(false, 'allowlist requires https'); }
catch (MolaviWorkflowError $e) { check_allow($e->getMessage() === 'native_connector_destination_rejected', 'allowlist requires https'); }
echo "ALL ALLOWLIST CHECKS PASSED\n";
