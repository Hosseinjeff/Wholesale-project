<?php
/** Variant storefront harness (2026-12-14) — system-wide variant
 * projection, cart/order line identity, storefront card/table.
 * Synthetic runtime: no WordPress database, network or order writes.
 * Run: php tests/native_variant_storefront.php (staging host; no PHP on VM)
 *
 * Covers: same-price family, different-price family (آلوورا sizes),
 * stale variant disabled with siblings sellable, no-photo variation
 * held (absent when unadmitted, disabled when admitted, shared post
 * photo settles the group; a sibling's market photo + dead shared
 * file holds the sibling), migration receipts all retained,
 * multi-variant one add + sequential second
 * add, pack split per variant line, duplicate labels flagged never
 * hidden, restore-list with variations, absent variation retained. */
declare(strict_types=1);
define('ABSPATH', '/synthetic/');
define('DAY_IN_SECONDS', 86400);
$GLOBALS['filters'] = [];
$GLOBALS['transients'] = [];
$GLOBALS['options'] = [];
$GLOBALS['products'] = [];
$GLOBALS['next_id'] = 100;
$GLOBALS['thumbs'] = [];
$GLOBALS['postmeta'] = [];
$count = 0;
function check($actual, $expected, $label) {
    global $count;
    $count++;
    if ($actual !== $expected) {
        throw new RuntimeException('FAIL ' . $label . ' — actual: '
            . json_encode($actual, JSON_UNESCAPED_UNICODE)
            . ' expected: ' . json_encode($expected, JSON_UNESCAPED_UNICODE));
    }
    echo "PASS $label\n";
}
function check_true($actual, $label) { check((bool) $actual, true, $label); }

function add_action($key, $callback, $priority = 10, $accepted = 1) { $GLOBALS['filters'][$key][] = $callback; }
function add_filter($key, $callback, $priority = 10, $accepted = 1) { add_action($key, $callback, $priority, $accepted); }
function is_admin() { return false; }
function wp_doing_ajax() { return false; }
function is_user_logged_in() { return false; }
function get_current_user_id() { return 0; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = false) { $GLOBALS['options'][$key] = $value; return true; }
function add_option($key, $value, $a = '', $b = false) {
    if (isset($GLOBALS['options'][$key])) return false;
    $GLOBALS['options'][$key] = $value;
    return true;
}
function delete_option($key) { unset($GLOBALS['options'][$key]); return true; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl = 0) { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); return true; }
function get_post_meta($id, $key = '', $single = true) {
    if ($key === '') {
        $all = $GLOBALS['postmeta'][(int) $id] ?? [];
        $product = $GLOBALS['products'][(int) $id] ?? null;
        if ($product) foreach ($product->meta as $k => $v) $all[$k] = [$v];
        return $all;
    }
    $product = $GLOBALS['products'][(int) $id] ?? null;
    if ($product && array_key_exists($key, $product->meta)) return $product->meta[$key];
    return $GLOBALS['postmeta'][(int) $id][$key] ?? '';
}
// Mirror WP sanitize_title: non-ASCII bytes percent-encoded
// (طعم -> %d8%b7%d8%b9%d9%85), existing %xx octets preserved.
function sanitize_title($title) {
    $title = preg_replace_callback('/[^A-Za-z0-9%_-]+/u', static function ($m) {
        if (trim($m[0]) !== '' && preg_match('/^\s+$/', $m[0])) return '-';
        $out = '';
        foreach (str_split($m[0]) as $ch) {
            $out .= ctype_space($ch) ? '-' : sprintf('%%%02x', ord($ch));
        }
        return $out;
    }, (string) $title);
    return trim(strtolower($title), '-');
}
function wc_clear_notices() { $GLOBALS['notices'] = []; }
function update_post_meta($id, $key, $value) {
    $GLOBALS['postmeta'][(int) $id][$key] = $value;
    $product = $GLOBALS['products'][(int) $id] ?? null;
    if ($product) $product->meta[$key] = $value;
    return true;
}
function delete_post_meta($id, $key) {
    unset($GLOBALS['postmeta'][(int) $id][$key]);
    $product = $GLOBALS['products'][(int) $id] ?? null;
    if ($product) unset($product->meta[$key]);
    return true;
}
function get_post_thumbnail_id($id) { return (int) ($GLOBALS['thumbs'][(int) $id] ?? 0); }
function set_post_thumbnail($id, $attach) { $GLOBALS['thumbs'][(int) $id] = (int) $attach; return true; }
function wp_attachment_is_image($id) { return in_array((int) $id, [88, 89, 90], true); }
function wp_get_attachment_image_url($id, $size = '') { return (int) $id > 0 ? 'http://molavi.test/img-' . (int) $id . '.jpg' : false; }
function wc_placeholder_img_src($size = '') { return 'http://molavi.test/placeholder.svg'; }
function get_the_title($id) { return $GLOBALS['products'][(int) $id]->name ?? ''; }
function get_posts($args = []) {
    $types = (array) ($args['post_type'] ?? 'product');
    $statuses = (array) ($args['post_status'] ?? ['publish']);
    $ids = [];
    foreach ($GLOBALS['products'] as $id => $product) {
        $postType = $product->type === 'variation' ? 'product_variation' : 'product';
        if (in_array($postType, $types, true) && in_array($product->status, $statuses, true)) {
            $ids[] = $id;
        }
    }
    sort($ids);
    return $ids;
}
function wc_get_products($args = []) {
    $statuses = (array) ($args['status'] ?? 'publish');
    $out = [];
    foreach ($GLOBALS['products'] as $id => $product) {
        if ($product->type === 'variation') continue;
        if (!in_array($product->status, $statuses, true)) continue;
        $out[] = ($args['return'] ?? '') === 'ids' ? $id : $product;
    }
    return $out;
}
function wc_get_product($id) { return $GLOBALS['products'][(int) $id] ?? null; }
function wp_strip_all_tags($text) { return strip_tags((string) $text); }
function sanitize_text_field($text) { return strip_tags((string) $text); }
function wp_unslash($value) { return $value; }
function absint($n) { return abs((int) $n); }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return esc_html($s); }
function esc_url($s) { return esc_html($s); }
function esc_url_raw($url, $schemes = []) { return (string) $url; }
function wp_kses_post($s) { return $s; }
function wp_parse_url($url) { return parse_url((string) $url) ?: []; }
function wp_json_encode($v) { return json_encode($v, JSON_UNESCAPED_UNICODE); }
function status_header($code) {}
function nocache_headers() {}
function home_url($path = '/') { return 'http://molavi.test' . $path; }
function wc_get_page_permalink($name) { return home_url('/' . $name . '/'); }
function wc_get_checkout_url() { return home_url('/checkout/'); }
function get_woocommerce_currency() { return 'IRT'; }
function check_ajax_referer($action, $field) {
    if (($_POST[$field] ?? '') !== 'test-nonce') throw new RuntimeException('invalid nonce');
}
class Reply extends Exception {
    public $data; public $success;
    function __construct($data, $success) { $this->data = $data; $this->success = $success; }
}
function wp_send_json_success($data) { throw new Reply($data, true); }
function wp_send_json_error($data, $status = 400) { throw new Reply($data, false); }
function molavi_legacy_config(): array { return ['notify_secret' => str_repeat('s', 40)]; }
function molavi_product_min($p) { return molavi_profile_order_unit($p, molavi_buyer_type()); }
function molavi_digits($s) {
    return strtr((string) $s, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',','=>'٬','.'=>'٫']);
}
$GLOBALS['notices'] = [];
function wc_get_notices($type = '') {
    return array_map(static fn($n) => ['notice' => $n], $GLOBALS['notices']);
}
function woocommerce_mini_cart() { echo '<div>mini</div>'; }
function apply_filters($key, $value, ...$args) { return $value; }
function molavi_is_storefront_request(): bool { return false; }
function is_product() { return false; }
function get_queried_object_id() { return 0; }

class WC_Product_Attribute {
    public $name = ''; public $options = []; public $position = 0;
    public $visible = true; public $variation = false;
    function set_name($v) { $this->name = $v; }
    function get_name() { return $this->name; }
    function set_options($v) { $this->options = $v; }
    function get_options() { return $this->options; }
    function set_position($v) { $this->position = $v; }
    function set_visible($v) { $this->visible = $v; }
    function set_variation($v) { $this->variation = $v; }
}
class WC_Product {
    public $id = 0; public $name = ''; public $type = 'simple';
    public $status = 'draft'; public $visibility = 'hidden';
    public $regular = ''; public $sale = ''; public $price = '';
    public $image_id = 0; public $stock = 'outofstock';
    public $short = ''; public $sku = ''; public $meta = [];
    public $parent_id = 0; public $attributes = [];
    function get_id() { return (int) $this->id; }
    function get_name($ctx = 'view') { return $this->name; }
    function set_name($v) { $this->name = (string) $v; }
    function get_type() { return $this->type; }
    function is_type($type) { return $this->type === $type; }
    function get_status() { return $this->status; }
    function set_status($v) { $this->status = (string) $v; }
    function get_catalog_visibility() { return $this->visibility; }
    function set_catalog_visibility($v) { $this->visibility = (string) $v; }
    function get_regular_price($ctx = 'view') { return $this->regular; }
    function set_regular_price($v) { $this->regular = (string) $v; }
    function get_sale_price($ctx = 'view') { return $this->sale; }
    function set_sale_price($v) { $this->sale = (string) $v; }
    function get_price() { return $this->price !== '' ? $this->price : ($this->sale !== '' ? $this->sale : $this->regular); }
    function set_price($v) { $this->price = (string) $v; }
    function get_image_id($ctx = 'view') {
        if ($this->image_id > 0) return $this->image_id;
        return (int) get_post_thumbnail_id($this->id);
    }
    function set_image_id($v) { $this->image_id = (int) $v; if ((int) $v > 0) set_post_thumbnail($this->id, (int) $v); }
    function get_stock_status($ctx = 'view') { return $this->stock; }
    function set_stock_status($v) { $this->stock = (string) $v; }
    function is_in_stock() { return $this->stock === 'instock'; }
    function get_short_description($ctx = 'view') { return $this->short; }
    function set_short_description($v) { $this->short = (string) $v; }
    function get_sku($ctx = 'view') { return $this->sku; }
    function set_sku($v) {
        foreach ($GLOBALS['products'] as $other) {
            if ($other !== $this && $v !== '' && $other->sku === (string) $v) {
                throw new RuntimeException('duplicate sku');
            }
        }
        $this->sku = (string) $v;
    }
    function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
    function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    function delete_meta_data($key) { unset($this->meta[$key]); }
    function get_parent_id() { return (int) $this->parent_id; }
    function set_parent_id($v) { $this->parent_id = (int) $v; }
    function set_attributes($attrs) {
        if ($this->type === 'variation') {
            $this->attributes = [];
            foreach ((array) $attrs as $name => $value) {
                $this->attributes['attribute_' . $name] = $value;
                $this->meta['attribute_' . $name] = $value;
            }
        } else {
            $this->attributes = (array) $attrs;
        }
    }
    function get_attributes() { return $this->attributes; }
    function get_variation_attributes() { return $this->type === 'variation' ? $this->attributes : []; }
    function get_children() {
        $ids = [];
        foreach ($GLOBALS['products'] as $id => $product) {
            if ($product->type === 'variation' && $product->parent_id === $this->id) $ids[] = $id;
        }
        sort($ids);
        return $ids;
    }
    function is_purchasable() {
        $purchasable = $this->status === 'publish'
            && ($this->type === 'variable' ? $this->get_children() !== [] : $this->get_price() !== '');
        foreach ($GLOBALS['filters']['woocommerce_is_purchasable'] ?? [] as $filter) {
            $purchasable = $filter($purchasable, $this);
        }
        return (bool) $purchasable;
    }
    function get_date_created() { return new DateTime('2026-12-01'); }
    function get_image($size, $attrs = []) {
        $src = $this->get_image_id() > 0 ? 'http://molavi.test/img-' . $this->get_image_id() . '.jpg'
            : 'http://molavi.test/placeholder.svg';
        return '<img src="' . $src . '" alt="' . esc_attr($attrs['alt'] ?? $this->name) . '">';
    }
    function get_permalink() { return home_url('/product/' . $this->id . '/'); }
    function get_slug() { return 'product-' . $this->id; }
    function save() {
        if ($this->id <= 0) {
            $this->id = $GLOBALS['next_id']++;
        }
        $GLOBALS['products'][$this->id] = $this;
        if ($this->image_id > 0) set_post_thumbnail($this->id, $this->image_id);
        foreach ($this->meta as $key => $value) {
            $GLOBALS['postmeta'][$this->id][$key] = $value;
        }
        return $this->id;
    }
}
class WC_Product_Simple extends WC_Product { public $type = 'simple'; }
class WC_Product_Variation extends WC_Product { public $type = 'variation'; }
class WC_Product_Variable extends WC_Product {
    public $type = 'variable';
    function sync_stock_status() {
        foreach ($this->get_children() as $childId) {
            if ($GLOBALS['products'][$childId]->is_in_stock()) {
                $this->stock = 'instock';
                return;
            }
        }
        $this->stock = 'outofstock';
    }
    public static function sync($product, $save = true) {
        $prices = [];
        foreach ($product->get_children() as $childId) {
            $child = $GLOBALS['products'][$childId];
            if ($child->status === 'publish' && $child->get_regular_price('edit') !== '') {
                $prices[] = (int) $child->get_regular_price('edit');
            }
        }
        if ($prices) {
            $product->regular = (string) min($prices);
            $product->price = (string) min($prices);
        }
        if ($save) $product->save();
        return $product;
    }
}
class WC_Cart {
    public $lines = [];
    function get_cart() { return $this->lines; }
    function calculate_totals() {
        foreach ($GLOBALS['filters']['woocommerce_before_calculate_totals'] ?? [] as $filter) {
            $filter($this);
        }
    }
    function set_quantity($key, $qty, $refresh = false) {
        if (!isset($this->lines[$key])) return false;
        if ($qty < 1) { unset($this->lines[$key]); return true; }
        $this->lines[$key]['quantity'] = $qty;
        return true;
    }
    function set_cart_contents($lines) { $this->lines = $lines; }
    function remove_cart_item($key) { unset($this->lines[$key]); return true; }
    function add_to_cart($id, $qty, $variationId = 0, $attributes = []) {
        // Mirror real WooCommerce validation: purchasable, in stock,
        // variation attributes must match the variation exactly.
        $lineId = $variationId > 0 ? $variationId : $id;
        $product = wc_get_product($lineId);
        if (!$product || $product->get_status() === 'trash') {
            $GLOBALS['notices'][] = 'Sorry, this product cannot be purchased.';
            return false;
        }
        if (!$product->is_purchasable()) {
            $GLOBALS['notices'][] = 'Sorry, this product cannot be purchased.';
            return false;
        }
        if (!$product->is_in_stock()) {
            $GLOBALS['notices'][] = 'Sorry, this product is out of stock.';
            return false;
        }
        if ($product->type === 'variation') {
            // Mirror real WooCommerce: validate against the PARENT
            // attribute definition with key
            // 'attribute_' . sanitize_title(name) — percent-encoded
            // for Persian kinds. Raw Persian keys roll back with
            // "<kind> is a required field" (staging parent 240).
            $parent = wc_get_product($product->parent_id);
            $validated = false;
            if ($parent) {
                foreach ((array) $parent->get_attributes() as $attribute) {
                    if (!is_object($attribute) || empty($attribute->variation)) continue;
                    $validated = true;
                    $key = 'attribute_' . sanitize_title($attribute->get_name());
                    $value = $attributes[$key] ?? '';
                    if ($value === '') {
                        $GLOBALS['notices'][] = $attribute->get_name() . ' is a required field';
                        return false;
                    }
                    if (!in_array($value, (array) $attribute->get_options(), true)) {
                        $GLOBALS['notices'][] = 'Please choose product options.';
                        return false;
                    }
                }
            }
            if (!$validated) {
                foreach ($product->get_variation_attributes() as $attribute => $value) {
                    if (!isset($attributes[$attribute]) || $attributes[$attribute] !== $value) {
                        $GLOBALS['notices'][] = 'Please choose product options.';
                        return false;
                    }
                }
            }
        }
        $key = $id . ':' . $variationId;
        if (isset($this->lines[$key])) {
            $this->lines[$key]['quantity'] += $qty;
        } else {
            $this->lines[$key] = ['product_id' => $variationId > 0 ? $product->parent_id : $id,
                'variation_id' => $variationId,
                'quantity' => $qty, 'data' => $product, 'variation' => $attributes];
        }
        return $key;
    }
    function get_cart_hash() { return md5(json_encode(array_keys($this->lines))); }
}
class FakeSession {
    public $buyer = 'household'; public $values = [];
    function get($key, $default = null) {
        return $key === 'molavi_buyer_type' ? $this->buyer : ($this->values[$key] ?? $default);
    }
    function set($key, $value) { $this->values[$key] = $value; }
}
$wc = (object) ['cart' => new WC_Cart(), 'session' => new FakeSession()];
function WC() { global $wc; return $wc; }

require __DIR__ . '/../shop-wp/molavi-shop/includes/pricing.php';
require __DIR__ . '/../shop-wp/molavi-shop/includes/sync.php';
require __DIR__ . '/../shop-wp/molavi-shop/includes/storefront-renderer.php';
require __DIR__ . '/../shop-wp/molavi-shop/includes/storefront-catalog.php';
require __DIR__ . '/../shop-wp/molavi-shop/includes/customer-experience.php';

$rowSeq = 0;
function row(array $overrides = []): array {
    global $rowSeq;
    $rowSeq++;
    return array_merge([
        'id' => sprintf('%012x', $rowSeq),
        'name' => 'کالای نمونه',
        'supplier' => 'بنکدار جوان',
        'channel' => '@bonakdarjavan',
        'packaging' => 'کارتن ۱۲ عددی',
        'category' => 'نوشیدنی',
        'sale' => 55000,
        'shelf' => 100000,
        'min' => 3,
        'pack_size' => 12,
        'image_file_id' => 'goodfile' . sprintf('%02d', $rowSeq),
        'market_image_id' => 88,
        'status' => 'sell',
        'supplier_availability' => 'instock',
        'source_record_id' => 'prod-' . $rowSeq,
        'supplier_price_state' => 'current',
        'supplier_price_verified_at' => gmdate('c'),
        'sale_offer_expires_at' => time() + 7 * 86400,
    ], $overrides);
}
function apply(array $rows, bool $complete = false): array {
    $result = molavi_apply_catalog(['products' => $rows, 'catalog_complete' => $complete], true);
    if (empty($result['ok'])) {
        throw new RuntimeException('apply failed: ' . json_encode($result, JSON_UNESCAPED_UNICODE));
    }
    molavi_forget_catalog();
    \Molavi\Elementor\molavi_invalidate_public_index();
    return $result;
}
function parents(): array {
    return array_values(array_filter($GLOBALS['products'],
        static fn($p) => $p->type === 'variable'));
}
function variationsOf(int $parentId): array {
    return array_map(static fn($id) => $GLOBALS['products'][$id],
        $GLOBALS['products'][$parentId]->get_children());
}
function variationByLabel(int $parentId, string $label) {
    foreach (variationsOf($parentId) as $variation) {
        if ((string) $variation->get_meta('_molavi_variant_label', true) === $label) return $variation;
    }
    return null;
}

/* Grouping derivation (pure) */
// Identity byte-exactness: trim() with a multibyte charlist used to strip
// the leading D8 byte of «انبه»/«آبمیوه» (bytes of ،/：), corrupting UTF-8
// so the base normalized empty and grouping refused (host diagnostic
// 2026-12-14: groups=0 while the JS mirror passed).
$markerId = molavi_variant_identity(molavi_clean_product(
    row(['name' => 'آبمیوه موکوکوکو طعم انبه', 'variation_type' => 'انبه'])));
check($markerId['label'] ?? null, 'انبه', 'marker identity label byte-exact');
check($markerId['base'] ?? null, 'آبمیوه موکوکوکو', 'marker identity base byte-exact');
check($markerId['kind'] ?? null, 'طعم', 'marker identity kind');
$bareId = molavi_variant_identity(molavi_clean_product(
    row(['name' => 'آبمیوه موکوکوکو هلو', 'variation_type' => 'هلو'])));
check($bareId['label'] ?? null, 'هلو', 'bare-label identity label byte-exact');
check($bareId['base'] ?? null, 'آبمیوه موکوکوکو', 'bare-label identity base byte-exact');
check($bareId['key'] ?? null, $markerId['key'] ?? '', 'marker and bare-label share family key');
check(molavi_variant_identity(molavi_clean_product(
    row(['name' => 'آدامس کیکس در ۴ طعم جور']))), null, 'جور identity null');
check(molavi_variant_identity(molavi_clean_product(
    row(['name' => 'شیرنارگیل در ۶ طعم']))), null, 'unnamed-count identity null');
$groups = molavi_variant_groups([
    molavi_clean_product(row(['name' => 'آبمیوه موکوکوکو طعم انبه', 'variation_type' => 'انبه'])),
    molavi_clean_product(row(['name' => 'آبمیوه موکوکوکو هلو', 'variation_type' => 'هلو'])),
    molavi_clean_product(row(['name' => 'آدامس کیکس در ۴ طعم جور'])),
    molavi_clean_product(row(['name' => 'شیرنارگیل در ۶ طعم'])),
]);
check(count($groups['groups']), 1, 'marker + bare-label rows group; جور/unnamed never group');
$sheetGroups = molavi_variant_groups([
    molavi_clean_product(row(['name' => 'چای شهرزاد عطری', 'variant_group_id' => 'g1',
        'base_name' => 'چای شهرزاد', 'variant_kind' => 'نوع', 'variant_label' => 'عطری', 'price_mode' => 'per_variant'])),
    molavi_clean_product(row(['name' => 'چای شهرزاد ساده', 'variant_group_id' => 'g1',
        'base_name' => 'چای دیگر', 'variant_kind' => 'نوع', 'variant_label' => 'ساده', 'price_mode' => 'per_variant'])),
]);
check(count($sheetGroups['groups']), 0, 'sheet group with disagreeing base refuses (owner review)');
// One-post rule (Mohammad, 2026-12-15): آلوورا sizes all came in post
// bonakdarjavan/1440 -> one card; same sizes from separate posts, or
// with no source post recorded, never group.
$aloePost = 'https://t.me/bonakdarjavan/1440';
$sizeGroups = molavi_variant_groups([
    molavi_clean_product(row(['name' => 'نوشيدنى آلوورا بر پايه عسل ۱/۵ لیتر تعداد ۶ عددی',
        'variation_type' => '۱/۵ لیتر', 'volume' => '1.5 لیتر', 'source_post_url' => $aloePost])),
    molavi_clean_product(row(['name' => 'نوشيدنى آلوورا بر پايه عسل ۵۰۰ میل تعداد ۲۰ عددی',
        'variation_type' => '۵۰۰ میل', 'volume' => '500 میل', 'source_post_url' => $aloePost])),
    molavi_clean_product(row(['name' => 'نوشيدنى آلوورا بر پايه عسل ۲۵۰ میل تعداد ۲۴ عددی',
        'variation_type' => '۲۵۰ میل', 'volume' => '250 میل', 'source_post_url' => $aloePost])),
]);
check(count($sizeGroups['groups']), 1, 'same-post size-in-name rows group into one family');
$sizeGroup = reset($sizeGroups['groups']);
check($sizeGroup['kind'] ?? null, 'سایز', 'size-in-name kind is سایز');
check(count($sizeGroup['members'] ?? []), 3, 'all three sizes in the family');
$separatePostGroups = molavi_variant_groups([
    molavi_clean_product(row(['name' => 'سس گوجه فرنگی روژین،۱۲ عددی', 'variation_type' => 'ی روژین',
        'source_post_url' => 'https://t.me/bonakdarjavan/1530'])),
    molavi_clean_product(row(['name' => 'سس هزار جزیره روژین،۴۷۰ گرم', 'variation_type' => 'هزار جزیره',
        'weight' => '470 گرم', 'source_post_url' => 'https://t.me/bonakdarjavan/1552'])),
]);
check(count($separatePostGroups['groups']), 0, 'separate-post sauce rows never group');
$noPostGroups = molavi_variant_groups([
    molavi_clean_product(row(['name' => 'نوشیدنی آلوورا ۵۰۰ میل تعداد ۲۰ عددی', 'variation_type' => '۵۰۰ میل'])),
    molavi_clean_product(row(['name' => 'نوشیدنی آلوورا ۲۵۰ میل تعداد ۲۴ عددی', 'variation_type' => '۲۵۰ میل'])),
]);
check(count($noPostGroups['groups']), 0, 'size rows without source post never group');

/* Same-price family with migration of existing simples */
$mangoRow = row(['name' => 'آبمیوه شیشه‌ای موکوکوکو طعم انبه', 'variation_type' => 'انبه',
    'source_record_id' => 'moko-mango']);
$peachRow = row(['name' => 'آبمیوه شیشه‌ای موکوکوکو طعم هلو', 'variation_type' => 'هلو',
    'source_record_id' => 'moko-peach']);
$berryRow = row(['name' => 'آبمیوه شیشه‌ای موکوکوکو طعم توت فرنگی', 'variation_type' => 'توت فرنگی',
    'source_record_id' => 'moko-berry']);
apply([$mangoRow]);
apply([$peachRow]);
$oldSimples = array_values(array_filter($GLOBALS['products'], static fn($p) => $p->type === 'simple'));
check(count($oldSimples), 2, 'two simples before family projection');
$oldMango = $oldSimples[0];
$oldPeach = $oldSimples[1];
$oldRegular = (string) $oldMango->get_regular_price('edit');
$oldSale = (string) $oldMango->get_sale_price('edit');
$oldPeachRegular = (string) $oldPeach->get_regular_price('edit');
$oldPeachSale = (string) $oldPeach->get_sale_price('edit');
$result = apply([$mangoRow, $peachRow, $berryRow], true);
check(count(parents()), 1, 'same-price family: one variable parent');
$parent = parents()[0];
check($parent->get_name(), 'آبمیوه شیشه‌ای موکوکوکو', 'parent base name');
check((string) $parent->get_meta('_molavi_variant_kind', true), 'طعم', 'parent kind');
check($parent->get_status(), 'publish', 'parent visible with sellable variations');
check(count(variationsOf($parent->get_id())), 3, 'three variations');
$mango = variationByLabel($parent->get_id(), 'انبه');
check((string) $mango->get_regular_price('edit'), $oldRegular, 'variation regular byte-equal at migration');
check((string) $mango->get_sale_price('edit'), $oldSale, 'variation sale byte-equal at migration');
check($oldMango->get_status(), 'draft', 'old simple draft after migration');
check($oldMango->get_catalog_visibility(), 'hidden', 'old simple hidden after migration');
check((int) $oldMango->get_meta('_molavi_migrated_variation_id', true), $mango->get_id(),
    'old simple points at migrated variation');
check(count($result['variant_groups'][0]['migrated_simples']), 2, 'migration receipt lists old simples');
// Multi-flavour migration retains EVERY receipt byte-equal: report,
// parent list meta and per-variation meta all carry both price pairs.
$receipts = $result['variant_groups'][0]['migration_receipts'];
check(count($receipts), 2, 'apply report carries both migration receipts');
check($receipts[0]['old_simple_id'], $oldMango->get_id(), 'receipt 1 old simple');
check($receipts[0]['variation_id'], $mango->get_id(), 'receipt 1 variation');
check($receipts[0]['old_regular_price'], $oldRegular, 'receipt 1 old regular byte-equal');
check($receipts[0]['old_sale_price'], $oldSale, 'receipt 1 old sale byte-equal');
check($receipts[0]['variation_regular_price'], $oldRegular, 'receipt 1 variation regular byte-equal');
check($receipts[0]['variation_sale_price'], $oldSale, 'receipt 1 variation sale byte-equal');
check($receipts[1]['old_simple_id'], $oldPeach->get_id(), 'receipt 2 old simple');
check($receipts[1]['old_regular_price'], $oldPeachRegular, 'receipt 2 old regular byte-equal');
check($receipts[1]['old_sale_price'], $oldPeachSale, 'receipt 2 old sale byte-equal');
check($receipts[1]['variation_regular_price'], $oldPeachRegular, 'receipt 2 variation regular byte-equal');
check($receipts[1]['variation_sale_price'], $oldPeachSale, 'receipt 2 variation sale byte-equal');
check(json_decode((string) $parent->get_meta('_molavi_variant_migration_receipts', true), true),
    $receipts, 'parent receipt list retains all receipts byte-equal');
check((string) $parent->get_meta('_molavi_variant_migration_receipt', true), '',
    'singular parent receipt meta not overwritten/left behind');
check(json_decode((string) $mango->get_meta('_molavi_variant_migration_receipt', true), true),
    $receipts[0], 'per-variation receipt byte-equal');
check_true(molavi_variant_is_parent($parent), 'is_parent true for parent');
check_true(!molavi_variant_is_parent($mango), 'is_parent false for variation');
$attribute = $parent->get_attributes()[0];
check($attribute->get_name(), 'طعم', 'local attribute name is kind');
check($attribute->get_options(), ['انبه', 'هلو', 'توت فرنگی'], 'attribute options are labels');

/* Storefront: one card, no chips, per-row price under flavour name
 * (Mohammad 2026-12-14: price under the name, fixed row height so
 * quantity changes never snap the layout). */
$quote = molavi_quote();
ob_start();
\Molavi\Elementor\molavi_render_storefront_card($parent, $quote);
$card = (string) ob_get_clean();
check(substr_count($card, 'data-molavi-variant-card'), 1, 'one card per family');
// Count chip buttons only: bare 'data-molavi-variant-chip' also matches
// each chip's in-cart badge attribute (data-molavi-variant-chip-badge),
// double-counting 3 chips as 6. Render is one chip per variation.
check(substr_count($card, 'data-molavi-variant-chip data-variation='), 0,
    'no dead chips: one selector (qty table) only');
check_true(str_contains($card, 'data-molavi-variant-flavours'), 'flavour dots + pill on card');
check_true(str_contains($card, '۳ طعم'), 'pill counts flavours in Persian digits');
check_true(str_contains($card, 'تخفیف فعلی'), 'current-discount chip on variant card');
check_true(str_contains($card, 'گام سفارش:'), 'order-step line on variant card');
check_true(!str_contains($card, 'حداقل خرید هر طعم'), 'no minimum line on variant card');
check_true(!str_contains($card, 'molavi-reference-caption'), 'crossed price unlabelled like neighbours');
check_true(str_contains($card, 'molavi-card-step-help'), 'info beside step on variant card');
check_true(str_contains($card, 'molavi-variant-sheet-price'), 'sheet price one line class');
check_true(strpos($card, 'molavi-card-price') < strpos($card, 'molavi-card-facts')
    && strpos($card, 'molavi-card-facts') < strpos($card, 'data-molavi-variant-expand'),
    'variant card order: price, facts, button bottom');
check_true(str_contains(molavi_toman(82361), '٬') && !str_contains(molavi_toman(82361), ','),
    'price uses Persian thousands separator, no Latin comma');
check(molavi_percent(0.203), '۲۰٫۳٪', 'percent uses Persian decimal separator');
check_true(!str_contains($card, 'گام سفارش هر طعم ۳ عدد است'), 'no dialog step explanation');
check_true(str_contains($card, '>۰ عدد · ۰ تومان<'), 'dialog total visible at zero');
check_true(!str_contains($card, 'data-molavi-variant-add'), 'no add-all button, steppers auto-cart');
check_true(!str_contains($card, 'افزودن همه (۰ عدد)'), 'no zero-count add-all wording');
check_true(str_contains($card, 'data-molavi-variant-deal'), 'max-discount chip rendered on variant card');
check_true(str_contains($card, 'های قابل خرید:'), 'alt lists sellable flavours');
check(substr_count($card, '<b data-molavi-variant-qty>۰</b>'), 3,
    'site molavi-step qty element Persian zero, no input');
check_true(!str_contains($card, '<input'), 'no qty input in variant sheet');
check_true(str_contains($card, 'class="molavi-step"') && !str_contains($card, 'molavi-variant-stepper')
    && str_contains($card, 'data-molavi-step="-3" disabled'), 'minus disabled at zero');
check_true(str_contains($card, 'انتخاب طعم و تعداد'), 'expand button names kind');
check(substr_count($card, 'data-molavi-variant-price>'), 3,
    'per-row price under every flavour name');
check(substr_count($card, 'molavi-variant-row-copy'), 3,
    'one fixed-height copy block per flavour row');
check_true(preg_match_all(
    '/molavi-variant-row-copy">\s*<span class="molavi-variant-row-label">.*?<\/span>\s*'
    . '<span class="molavi-variant-row-price" data-molavi-variant-price>/s', $card) === 3,
    'price sits directly under flavour name in every row');
$page = \Molavi\Elementor\molavi_storefront_catalog_page();
check($page['total'], 1, 'catalog index lists family once');

/* Cart: multi-variant add, sequential add, pack split per variant */
$peach = variationByLabel($parent->get_id(), 'هلو');
check(sanitize_title('طعم'), '%d8%b7%d8%b9%d9%85', 'sanitize_title percent-encodes Persian kind');
    check_true(in_array(['attribute_%d8%b7%d8%b9%d9%85' => $mango->get_meta('_molavi_variant_label', true)],
        molavi_variation_attribute_candidates($mango, $mango->get_parent_id()), true),
        'candidates include exact sanitized attribute key');
    check(molavi_translate_cart_notice('طعم is a required field'), 'انتخاب طعم لازم است.',
        'required-field notice translated');
    check_true(molavi_set_cart_qty($mango->get_id(), 3), 'add mango variation');
check_true(molavi_set_cart_qty($peach->get_id(), 3), 'add peach variation in same cart');
check(molavi_cart_qty($parent->get_id()), 6, 'parent cart qty sums variant lines');
check(molavi_cart_qty($mango->get_id()), 3, 'variation cart qty is its own line');
$quote = molavi_quote();
check($quote['qtys'][(string) $mango->get_id()], 3, 'quote qtys keyed by variation');
check_true(isset($quote['units'][(string) $peach->get_id()]), 'quote units keyed by variation');
check($quote['kinds'], 2, 'two cart kinds for two variants');
// Sequential: add more of the same variant after the first add.
check_true(molavi_set_cart_qty($mango->get_id(), 6), 'sequential second add same variant');
check(molavi_cart_qty($mango->get_id()), 6, 'sequential add accumulates');
// Pack split per variant: full pack of one flavour does not make the
// other flavour a full pack (2 انبه + 1 هلو is not a split of 3).
molavi_set_cart_qty($mango->get_id(), 12);
molavi_set_cart_qty($peach->get_id(), 3);
$quote = molavi_quote();
$fullPacks = (array) $quote['full_pack_sizes'];
check_true(isset($fullPacks[(string) $mango->get_id()]), 'full pack on mango line');
check_true(!isset($fullPacks[(string) $peach->get_id()]), 'pack split is per variant line');
WC()->cart->calculate_totals();
foreach (WC()->cart->get_cart() as $line) {
    check_true((int) $line['variation_id'] > 0, 'cart line carries variation_id');
    check((int) $line['product_id'], $parent->get_id(), 'cart line product is parent');
}
// Restore-list accepts variations and retired old simples.
$_POST = ['nonce' => 'test-nonce', 'request_id' => str_repeat('b', 32), 'mode' => 'replace',
    'items' => json_encode([(string) $oldMango->get_id() => 3,
        (string) variationByLabel($parent->get_id(), 'توت فرنگی')->get_id() => 3])];
try {
    molavi_restore_shopping_list();
    check_true(false, 'restore replies');
} catch (Reply $reply) {
    check_true($reply->success, 'restore-list accepts variation + migrated simple');
}
check(molavi_cart_qty($mango->get_id()), 3, 'restore resolved old simple to variation');
check(molavi_cart_qty($peach->get_id()), 0, 'restore replace removed unplanned variant line');
WC()->cart->set_cart_contents([]);

/* Real-cart endpoint: add-all flavours, badge/total, change, remove,
 * buyer switch repricing, persistence, truthful failure. */
$strawberry = variationByLabel($parent->get_id(), 'توت فرنگی');
$_POST = ['nonce' => 'test-nonce', 'items' => json_encode([
    (string) $mango->get_id() => 3, (string) $strawberry->get_id() => 6])];
try {
    molavi_ajax_qty();
    check_true(false, 'qty endpoint replies');
} catch (Reply $reply) {
    check_true($reply->success, 'add-all endpoint success only when cart holds lines');
    $endpointQuote = $reply->data['quote'];
}
check(molavi_cart_qty($mango->get_id()), 3, 'real cart holds mango line qty');
check(molavi_cart_qty($strawberry->get_id()), 6, 'real cart holds strawberry line qty');
check($endpointQuote['count'], 9, 'badge count sums variation lines');
check($endpointQuote['kinds'], 2, 'basket kinds count variation lines');
check_true($endpointQuote['subtotal'] > 0, 'basket total from variation lines');
check_true(isset(((array) $endpointQuote['lines'])[(string) $mango->get_id()]),
    'quote lines carry variation row for basket drawer');
$householdUnit = $endpointQuote['units'][(string) $mango->get_id()];
// Persistence: cart contents survive a session round-trip unchanged.
$savedLines = unserialize(serialize(WC()->cart->get_cart()));
WC()->cart->set_cart_contents($savedLines);
check(molavi_cart_qty($parent->get_id()), 9, 'cart persists across reload round-trip');
// Change qty + remove through the same endpoint.
$_POST = ['nonce' => 'test-nonce', 'items' => json_encode([
    (string) $mango->get_id() => 6, (string) $strawberry->get_id() => 0])];
try { molavi_ajax_qty(); } catch (Reply $reply) {
    check_true($reply->success, 'change/remove endpoint success');
}
check(molavi_cart_qty($mango->get_id()), 6, 'qty change applied to variation line');
check(molavi_cart_qty($strawberry->get_id()), 0, 'variation line removed');
// Buyer switch reprices the same real cart line.
WC()->session->buyer = 'shop';
$shopQuote = molavi_quote();
check(molavi_cart_qty($mango->get_id()), 6, 'buyer switch keeps variation qty');
check_true(isset($shopQuote['units'][(string) $mango->get_id()]),
    'buyer switch reprices variation line');
WC()->session->buyer = 'household';
// Truthful failure: a non-purchasable variation is an error, not success.
$heldVariation = $peach;
$heldVariation->set_stock_status('outofstock');
if ($heldVariation !== null) {
    $_POST = ['nonce' => 'test-nonce', 'items' => json_encode([
        (string) $heldVariation->get_id() => 3])];
    try { molavi_ajax_qty(); check_true(false, 'failed add replies'); }
    catch (Reply $reply) {
        check_true(!$reply->success, 'failed variation add is error, never fake success');
        check_true(isset($reply->data['quote']), 'failed add returns true quote');
    }
    check(molavi_cart_qty($heldVariation->get_id()), 0, 'failed variation not in cart');
}
$heldVariation->set_stock_status('instock');
WC()->cart->set_cart_contents([]);

/* Different-price family: آلوورا sizes */
$aloeRows = [
    row(['name' => 'نوشیدنی آلوورا', 'volume' => '1.5 لیتر', 'sale' => 105000, 'shelf' => 160000,
        'source_record_id' => 'aloe-big', 'source_post_url' => 'https://t.me/bonakdarjavan/1440']),
    row(['name' => 'نوشیدنی آلوورا', 'volume' => '500 میل', 'sale' => 60000, 'shelf' => 90000,
        'source_record_id' => 'aloe-mid', 'source_post_url' => 'https://t.me/bonakdarjavan/1440']),
    row(['name' => 'نوشیدنی آلوورا', 'volume' => '250 میل', 'sale' => 50000, 'shelf' => 75000,
        'source_record_id' => 'aloe-small', 'source_post_url' => 'https://t.me/bonakdarjavan/1440']),
];
apply($aloeRows);
check(count(parents()), 2, 'size family becomes second parent');
$aloe = parents()[1];
check((string) $aloe->get_meta('_molavi_variant_kind', true), 'سایز', 'size kind');
check(count(variationsOf($aloe->get_id())), 3, 'three size variations');
$quote = molavi_quote();
ob_start();
\Molavi\Elementor\molavi_render_storefront_card($aloe, $quote);
$aloeCard = (string) ob_get_clean();
check_true(str_contains($aloeCard, 'از '), 'different prices show range از X تا Y');
check(substr_count($aloeCard, 'data-molavi-variant-price>'), 3, 'per-row prices when they differ');
check(substr_count($aloeCard, 'data-molavi-variant-row-step'), 3, 'per-size step visible per row');
$pos250=strpos($aloeCard,'250');$pos500=strpos($aloeCard,'500');$posBig=strpos($aloeCard,'1.5');
check_true($pos250!==false&&$pos500!==false&&$posBig!==false&&$pos250<$pos500&&$pos500<$posBig,'sizes ascending in dialog');
check_true(!str_contains($aloeCard,'تومان تا'),'range has single تومان, no orphan');

/* Stale variant disabled, siblings sellable; then all stale hides parent */
$staleMango = $mangoRow;
$staleMango['status'] = 'hold';
$staleMango['supplier_price_state'] = 'blocked';
apply([$staleMango, $peachRow, $berryRow]);
$mango = variationByLabel($parent->get_id(), 'انبه');
check((string) $mango->get_meta('_molavi_catalog_state', true), 'hold', 'stale variation held');
check((string) $mango->get_meta('_molavi_variant_hold_reason', true), 'stale', 'stale reason recorded');
check($mango->get_stock_status(), 'outofstock', 'stale variation out of stock');
check_true(!$mango->is_purchasable(), 'stale variation not purchasable');
check_true(variationByLabel($parent->get_id(), 'هلو')->is_purchasable(), 'sibling still sellable');
check($parent->get_status(), 'publish', 'parent visible while a sibling sells');
$quote = molavi_quote();
ob_start();
molavi_render_variant_table($parent, $quote, true);
$table = (string) ob_get_clean();
check_true(str_contains($table, 'قیمت این طعم در حال بررسی است'), 'disabled row shows reason');
$holdAll = array_map(static function ($r) { $r['status'] = 'hold'; return $r; },
    [$mangoRow, $peachRow, $berryRow]);
apply($holdAll);
check($parent->get_status(), 'draft', 'parent hidden when no sellable variation');
check(count(variationsOf($parent->get_id())), 3, 'variations retained, never deleted');
apply([$mangoRow, $peachRow, $berryRow]);
check($parent->get_status(), 'publish', 'parent returns when variants sell again');

/* No-photo variation: unadmitted absent, admitted disabled, shared settles */
$teaRows = [
    row(['name' => 'چای شهرزاد طعم عطری', 'variation_type' => 'عطری', 'source_record_id' => 'tea-aromatic']),
    row(['name' => 'چای شهرزاد طعم ساده', 'variation_type' => 'ساده', 'source_record_id' => 'tea-plain',
        'image_file_id' => '', 'market_image_id' => 0]),
];
$result = apply($teaRows);
$tea = parents()[2];
check(count(variationsOf($tea->get_id())), 1, 'no-photo unadmitted variant absent');
check($result['variant_groups'][0]['absent'][0]['reason'], 'no_image', 'absent reason is no_image');
$teaPlainSell = $teaRows[1];
$teaPlainSell['market_image_id'] = 89;
apply([$teaRows[0], $teaPlainSell]);
check(count(variationsOf($tea->get_id())), 2, 'variant admitted once it has a picture');
$teaPlainDead = $teaPlainSell;
$teaPlainDead['market_image_id'] = 0;
$teaPlainDead['image_file_id'] = 'deadfile99';
$GLOBALS['options']['molavi_dead_image_files'] = ['deadfile99'];
// Remove its attached picture so the dead source file is the only claim.
$plain = variationByLabel($tea->get_id(), 'ساده');
$plain->image_id = 0;
unset($GLOBALS['thumbs'][$plain->get_id()]);
apply([$teaRows[0], $teaPlainDead]);
$plain = variationByLabel($tea->get_id(), 'ساده');
check((string) $plain->get_meta('_molavi_variant_hold_reason', true), 'dead_image',
    'admitted no-photo variation disabled with reason');
check_true(variationByLabel($tea->get_id(), 'عطری')->is_purchasable(), 'tea sibling sellable');
$GLOBALS['options']['molavi_dead_image_files'] = [];
// Proven shared post photo (imported, matched to the post) settles
// every variant carrying that file, even when the file is dead.
$GLOBALS['options']['molavi_dead_image_files'] = ['sharedfile1'];
$sharedRows = [
    row(['name' => 'آبمیوه سون طعم انبه', 'variation_type' => 'انبه', 'source_record_id' => 'soon-mango',
        'image_file_id' => 'sharedfile1', 'market_image_id' => 0, 'imported_image_id' => 90]),
    row(['name' => 'آبمیوه سون طعم هلو', 'variation_type' => 'هلو', 'source_record_id' => 'soon-peach',
        'image_file_id' => 'sharedfile1', 'market_image_id' => 0]),
];
apply($sharedRows);
$soon = parents()[3];
check(count(variationsOf($soon->get_id())), 2, 'proven shared post photo settles both variants');
check(get_post_thumbnail_id(variationByLabel($soon->get_id(), 'هلو')->get_id()), 90,
    'proven shared attachment copied to sibling variation');
check((string) $soon->get_meta('_molavi_variant_shared_image_file', true), 'sharedfile1',
    'proven shared file recorded on parent');
check((int) $soon->get_meta('_molavi_variant_shared_image_id', true), 90,
    'proven shared attachment recorded on parent');
$GLOBALS['options']['molavi_dead_image_files'] = [];

// Sibling market photo + dead shared file: the market photo settles
// only its own variant; the sibling is held, never settled by it,
// and the market photo is never recorded as the shared post photo.
$GLOBALS['options']['molavi_dead_image_files'] = ['deadshared1'];
$raniRows = [
    row(['name' => 'آبمیوه رانی طعم انبه', 'variation_type' => 'انبه', 'source_record_id' => 'rani-mango',
        'image_file_id' => 'deadshared1', 'market_image_id' => 88]),
    row(['name' => 'آبمیوه رانی طعم هلو', 'variation_type' => 'هلو', 'source_record_id' => 'rani-peach',
        'image_file_id' => 'deadshared1', 'market_image_id' => 0]),
];
$result = apply($raniRows);
$rani = parents()[4];
check(count(variationsOf($rani->get_id())), 1, 'market-photo sibling does not settle dead-file variant');
check($result['variant_groups'][0]['absent'][0]['reason'], 'dead_image',
    'dead-file sibling held with dead_image reason');
check((string) $rani->get_meta('_molavi_variant_shared_image_file', true), '',
    'sibling market photo not recorded as shared file');
check((int) $rani->get_meta('_molavi_variant_shared_image_id', true), 0,
    'sibling market photo not recorded as shared attachment');
check_true(variationByLabel($rani->get_id(), 'انبه')->is_purchasable(),
    'market photo settles its own variant');
// Admitted, then picture removed: retained disabled, still not
// settled by the sibling's market photo.
$raniPeachSell = $raniRows[1];
$raniPeachSell['market_image_id'] = 89;
apply([$raniRows[0], $raniPeachSell]);
check(count(variationsOf($rani->get_id())), 2, 'variant admitted with its own picture');
$raniPeach = variationByLabel($rani->get_id(), 'هلو');
$raniPeach->image_id = 0;
unset($GLOBALS['thumbs'][$raniPeach->get_id()]);
apply($raniRows);
$raniPeach = variationByLabel($rani->get_id(), 'هلو');
check((string) $raniPeach->get_meta('_molavi_variant_hold_reason', true), 'dead_image',
    'admitted dead-file variant disabled, sibling market photo does not settle it');
check(get_post_thumbnail_id($raniPeach->get_id()), 0,
    'sibling market photo not copied to held variant');
check_true(!$raniPeach->is_purchasable(), 'held variant not purchasable');
check_true(variationByLabel($rani->get_id(), 'انبه')->is_purchasable(),
    'market-photo variant still sellable');
check((string) $rani->get_meta('_molavi_variant_shared_image_file', true), '',
    'shared file still unrecorded after re-apply');
$GLOBALS['options']['molavi_dead_image_files'] = [];

/* Duplicate labels flagged, never hidden */
$dupRows = [
    row(['name' => 'نوشیدنی ایکس طعم انبه', 'variation_type' => 'انبه', 'source_record_id' => 'x-mango-1']),
    row(['name' => 'نوشیدنی ایکس طعم انبه', 'variation_type' => 'انبه', 'source_record_id' => 'x-mango-2']),
    row(['name' => 'نوشیدنی ایکس طعم هلو', 'variation_type' => 'هلو', 'source_record_id' => 'x-peach']),
];
$result = apply($dupRows);
$x = parents()[5];
check(count(variationsOf($x->get_id())), 3, 'duplicate label rows both kept as variations');
check($result['variant_groups'][0]['duplicate_labels'], ['انبه'], 'duplicate label flagged in report');
$quote = molavi_quote();
ob_start();
molavi_render_variant_table($x, $quote, true);
$dupTable = (string) ob_get_clean();
check_true(!str_contains($dupTable, 'تکراری'), 'duplicate flag never shopper-facing');
check(substr_count($dupTable, 'data-molavi-variant-row data-product='), 2,
    'duplicate label deduped to one shopper row');

/* 54 duplicate rows, 5 flavours: card shows 5 chips/rows, collapsed;
   card price = product-page price = shared quote price; Persian error */
$bigRows = [];
$bigLabels = ['انبه', 'توت فرنگی', 'طالبی', 'هندوانه', 'پرتقال'];
for ($i = 0; $i < 54; $i++) {
    $label = $bigLabels[$i % 5];
    $bigRows[] = row(['name' => 'آبمیوه موکوکوکو طعم ' . $label, 'variation_type' => $label,
        'source_record_id' => 'moko-dup-' . $i]);
}
apply($bigRows);
$big = parents()[6];
check(count(variationsOf($big->get_id())), 54, 'all 54 duplicate variations kept in data');
$quote = molavi_quote();
ob_start();
\Molavi\Elementor\molavi_render_storefront_card($big, $quote);
$bigCard = (string) ob_get_clean();
check(substr_count($bigCard, 'data-molavi-variant-chip data-variation='), 0,
    '54 duplicates render no chips, one selector only');
check_true(str_contains($bigCard, '۵ طعم'), '54 duplicates pill says 5 flavours');
check(substr_count($bigCard, 'molavi-variant-dots'), 1, 'one dots row on card');
check(substr_count($bigCard, 'data-molavi-variant-row data-product='), 5,
    '54 duplicates render 5 rows, not 54');
check_true(!str_contains($bigCard, 'تکراری'), 'no تکراری anywhere on shopper card');
check_true(str_contains($bigCard, 'data-molavi-variant-panel hidden'),
    'chips and qty collapsed behind toggle on card');
check_true(str_contains($bigCard, 'انتخاب طعم و تعداد'), 'collapsed toggle labelled');
check_true(str_contains($bigCard, 'molavi-variant-sheet'), 'selector is a bottom sheet');
check_true(str_contains($bigCard, 'data-molavi-variant-close'), 'sheet has backdrop/close');
check_true(str_contains($bigCard, 'aria-haspopup="dialog"'), 'toggle announces sheet dialog');
check(substr_count($bigCard, 'data-molavi-variant-qty'), 5, 'sheet has 5 qty steppers');
check(substr_count($bigCard, 'class="molavi-trash" data-molavi-clear'), 5, 'sheet rows carry exact site trash button');
check_true(str_contains($bigCard, 'data-molavi-variant-total'), 'sheet shows running total');
check_true(!str_contains($bigCard, 'data-molavi-variant-add'), 'sheet has no add-all button');
$displayPrice = molavi_variant_display_price($big, $quote);
check_true(str_contains($bigCard, $displayPrice['text']), 'card price is shared display price');
check_true(str_contains($bigCard, $displayPrice['kind_label']), 'card price labelled by buyer type');
$GLOBALS['product'] = $big;
ob_start();
foreach ($GLOBALS['filters']['woocommerce_single_product_summary'] ?? [] as $summary) { $summary(); }
$bigPage = (string) ob_get_clean();
check_true(str_contains($bigPage, 'data-molavi-variant-image'), 'product page renders image');
check(substr_count($bigPage, 'data-molavi-variant-chip data-variation='), 0,
    'product page: no dead chips, one selector only');
check_true(str_contains($bigPage, '۵ طعم'), 'product page flavour pill');
check_true(str_contains($bigPage, 'تخفیف فعلی'), 'product page discount chip');
check_true(!str_contains($bigPage, 'Uncategorized') && !str_contains($bigPage, 'SKU'),
    'no raw SKU/Uncategorized on product page');
check(substr_count($bigPage, 'data-molavi-variant-row data-product='), 5,
    'product page renders 5 qty rows');
check_true(!str_contains($bigPage, 'data-molavi-variant-add') && str_contains($bigPage, 'class="molavi-step"') && !str_contains($bigPage, 'molavi-variant-stepper'), 'product page steppers auto-cart, no add button');
check_true(str_contains($bigPage, $displayPrice['text']),
    'product page price equals card price');
check_true(!str_contains($bigPage, 'تکراری'), 'no تکراری on product page');
$requiredText = '%s is a required field';
foreach ($GLOBALS['filters']['gettext_woocommerce'] ?? [] as $gettext) {
    $requiredText = $gettext($requiredText, '%s is a required field');
}
check($requiredText, 'انتخاب %s لازم است.', 'required-field error is Persian');

/* Absent variation on catalog_complete: draft, never deleted */
apply([$dupRows[0], $dupRows[2]], true);
$absent = null;
foreach (variationsOf($x->get_id()) as $variation) {
    if ((string) $variation->get_meta('_molavi_supplier_offer_id', true) === 'x-mango-2') {
        $absent = $variation;
    }
}
check_true($absent !== null, 'absent variation still exists');
check($absent->get_status(), 'draft', 'absent variation draft');
check($absent->get_stock_status(), 'outofstock', 'absent variation out of stock');

echo "VARIANT_STOREFRONT PASS $count checks\n";
