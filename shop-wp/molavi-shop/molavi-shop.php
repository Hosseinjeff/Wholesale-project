<?php
/**
 * Plugin Name: مولوی‌سل
 * Description: Shop rules and Elementor pieces for the WooCommerce store.
 * Version: 0.7.0
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

// Production bridge values stay outside source control and the deployment archive.
$molavi_runtime_config = __DIR__ . '/includes/runtime-config.php';
if (is_readable($molavi_runtime_config)) {
    require_once $molavi_runtime_config;
}

require_once __DIR__ . '/includes/pricing.php';
require_once __DIR__ . '/includes/variants.php';
require_once __DIR__ . '/includes/sync.php';
require_once __DIR__ . '/includes/discount-policy.php';
require_once __DIR__ . '/includes/reference-decisions.php';
require_once __DIR__ . '/includes/reference-snapshots.php';
require_once __DIR__ . '/includes/owner-browser-api.php';
require_once __DIR__ . '/includes/owner-review-store.php';
require_once __DIR__ . '/includes/reference-item-reviews.php';
require_once __DIR__ . '/includes/ai-confirmations.php';
require_once __DIR__ . '/includes/pipeline-holds.php';
require_once __DIR__ . '/includes/operations-dashboard.php';
require_once __DIR__ . '/includes/product-status-snapshots.php';
require_once __DIR__ . '/includes/clearance-pricing.php';
require_once __DIR__ . '/includes/inventory-management.php';
require_once __DIR__ . '/includes/order-handoff.php';
require_once __DIR__ . '/includes/woocommerce-admin.php';
require_once __DIR__ . '/includes/delivery.php';
require_once __DIR__ . '/includes/storefront-renderer.php';
require_once __DIR__ . '/includes/site-chrome.php';
require_once __DIR__ . '/includes/customer-experience.php';
require_once __DIR__ . '/includes/storefront-catalog.php';
add_shortcode('molavi_storefront', '\\Molavi\\Elementor\\molavi_storefront_shortcode');

add_action('wp_body_open', '\\Molavi\\Elementor\\molavi_render_site_header', 5);
add_action('wp_footer', '\\Molavi\\Elementor\\molavi_render_site_footer', 5);

// Supplier inventory remains internal. Do not expose Woo's stock badge in
// Elementor/product templates; an available cart action is a request, not a
// supplier-stock promise.
add_filter('woocommerce_get_stock_html', static function ($html, $product): string {
    return '';
}, 99, 2);
add_filter('woocommerce_get_availability_text', static function ($text, $product): string {
    return '';
}, 99, 2);

add_filter('language_attributes', static function (string $attributes): string {
    if (is_admin()) {
        return $attributes;
    }
    if (preg_match('/\blang=(?:"[^"]*"|\'[^\']*\')/', $attributes)) {
        $attributes = preg_replace('/\blang=(?:"[^"]*"|\'[^\']*\')/', 'lang="fa-IR"', $attributes, 1);
    } else {
        $attributes .= ' lang="fa-IR"';
    }
    if (preg_match('/\bdir=(?:"[^"]*"|\'[^\']*\')/', $attributes)) {
        $attributes = preg_replace('/\bdir=(?:"[^"]*"|\'[^\']*\')/', 'dir="rtl"', $attributes, 1);
    } else {
        $attributes .= ' dir="rtl"';
    }
    return $attributes;
});

function molavi_is_storefront_request(): bool
{
    if (function_exists('is_shop') && is_shop()) {
        return true;
    }
    if (!function_exists('wc_get_page_id') || !function_exists('is_page')) {
        return false;
    }
    $shopId = (int) wc_get_page_id('shop');
    return $shopId > 0 && is_page($shopId);
}

function molavi_customer_page_title(): ?string
{
    if (molavi_is_storefront_request()) {
        return 'فروشگاه';
    }
    if (function_exists('is_cart') && is_cart()) {
        return 'سبد خرید';
    }
    if (function_exists('is_checkout') && is_checkout()) {
        if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-received')) {
            return 'ثبت سفارش';
        }
        if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-pay')) {
            return 'پرداخت سفارش';
        }
        return 'تکمیل سفارش';
    }
    if (function_exists('is_account_page') && is_account_page()) {
        $endpoints = [
            'orders' => 'سفارش‌های من',
            'view-order' => 'جزئیات سفارش',
            'edit-address' => 'نشانی‌های من',
            'edit-account' => 'اطلاعات حساب',
            'lost-password' => 'بازنشانی گذرواژه',
        ];
        if (function_exists('is_wc_endpoint_url')) {
            foreach ($endpoints as $endpoint => $title) {
                if (is_wc_endpoint_url($endpoint)) {
                    return $title;
                }
            }
        }
        return 'حساب کاربری';
    }
    if (function_exists('is_product') && is_product()) {
        return wp_strip_all_tags(get_the_title());
    }
    return null;
}

add_filter('pre_get_document_title', static function (string $title): string {
    $customerTitle = !is_admin() ? molavi_customer_page_title() : null;
    return $customerTitle !== null ? $customerTitle . ' | مولوی‌سل' : $title;
}, 999);

add_filter('document_title_parts', static function (array $parts): array {
    $customerTitle = !is_admin() ? molavi_customer_page_title() : null;
    if ($customerTitle !== null) {
        return ['title' => $customerTitle, 'site' => 'مولوی‌سل'];
    }
    return $parts;
}, 999);

add_filter('wp_title', static function (string $title): string {
    return !is_admin() && molavi_is_storefront_request() ? 'فروشگاه مولوی‌سل' : $title;
}, 999);

add_filter('body_class', static function (array $classes): array {
    if (!is_admin() && !wp_doing_ajax()) {
        $classes[] = 'molavi-site-page';
    }
    if (molavi_is_storefront_request()) {
        $classes[] = 'molavi-storefront-page';
    }
    return $classes;
});

// The copied Staging site retains WooCommerce's launch banner. The custom
// storefront is available there for review, so do not prepend that banner.
add_filter('render_block_woocommerce/coming-soon', static function (string $content): string {
    if (is_admin()) {
        return $content;
    }
    $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    return $host === 'staging.molavisale.ir' ? '' : $content;
}, 99);

add_filter('template_include', static function (string $template): string {
    if (molavi_is_storefront_request()) {
        return __DIR__ . '/shop-template.php';
    }
    return $template;
}, 99);

/** Retire the untouched WordPress starter content while preserving real shop pages. */
add_action('template_redirect', static function (): void {
    $isStarterPage = function_exists('is_page') && is_page('sample-page');
    $isStarterPost = function_exists('is_singular') && is_singular('post')
        && (string) get_post_field('post_name', get_queried_object_id()) === 'hello-world';
    if ($isStarterPage || $isStarterPost) {
        wp_safe_redirect(function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/'), 301);
        exit;
    }
    if (function_exists('is_account_page') && is_account_page()
        && function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('downloads')
        && function_exists('wc_get_products')
        && wc_get_products(['status' => 'publish', 'downloadable' => true, 'limit' => 1, 'return' => 'ids']) === []) {
        wp_safe_redirect(wc_get_page_permalink('myaccount'), 301);
        exit;
    }
}, 1);

add_filter('woocommerce_account_menu_items', static function (array $items): array {
    if (function_exists('wc_get_products')
        && wc_get_products(['status' => 'publish', 'downloadable' => true, 'limit' => 1, 'return' => 'ids']) === []) {
        unset($items['downloads']);
    }
    return $items;
}, 99);

add_filter('wp_robots', static function (array $robots): array {
    $customerFlow = (function_exists('is_cart') && is_cart())
        || (function_exists('is_checkout') && is_checkout())
        || (function_exists('is_account_page') && is_account_page());
    if ($customerFlow) {
        $robots['noindex'] = true;
    }
    return $robots;
});

add_filter('wp_sitemaps_posts_query_args', static function (array $args, string $postType): array {
    $exclude = [];
    if ($postType === 'page') {
        foreach (['cart', 'checkout', 'myaccount'] as $shopPage) {
            if (function_exists('wc_get_page_id')) {
                $pageId = (int) wc_get_page_id($shopPage);
                if ($pageId > 0) {
                    $exclude[] = $pageId;
                }
            }
        }
        $starterPage = get_page_by_path('sample-page', OBJECT, 'page');
        if ($starterPage instanceof WP_Post) {
            $exclude[] = (int) $starterPage->ID;
        }
    } elseif ($postType === 'post') {
        $starterPost = get_page_by_path('hello-world', OBJECT, 'post');
        if ($starterPost instanceof WP_Post) {
            $exclude[] = (int) $starterPost->ID;
        }
    }
    if ($exclude !== []) {
        $args['post__not_in'] = array_values(array_unique(array_merge((array) ($args['post__not_in'] ?? []), $exclude)));
    }
    return $args;
}, 10, 2);

add_action('wp_enqueue_scripts', static function (): void {
    wp_enqueue_style(
        'molavi-shop',
        plugins_url('shop.css', __FILE__),
        [],
        filemtime(__DIR__ . '/shop.css') . '-' . substr((string) md5_file(__DIR__ . '/shop.css'), 0, 8)
    );
    wp_enqueue_style(
        'molavi-storefront',
        plugins_url('storefront.css', __FILE__),
        ['molavi-shop'],
        filemtime(__DIR__ . '/storefront.css') . '-' . substr((string) md5_file(__DIR__ . '/storefront.css'), 0, 8)
    );
    if (!class_exists('WC_AJAX')) {
        return;
    }
    wp_enqueue_script(
        'molavi-shop',
        plugins_url('shop.js', __FILE__),
        ['jquery'],
        (string) filemtime(__DIR__ . '/shop.js'),
        true
    );
    $quote = molavi_quote();
    $exposed = array_keys($quote['qtys']);
    // Cart variation lines need their parent exposed so the catalog
    // expansion includes every flavour row for the basket drawer.
    foreach ((array) ($quote['lines'] ?? []) as $line) {
        if (is_array($line) && (int) ($line['parent_id'] ?? 0) > 0) {
            $exposed[] = (int) $line['parent_id'];
        }
    }
    if (molavi_is_storefront_request()) {
        $GLOBALS['molavi_page_catalog'] = \Molavi\Elementor\molavi_storefront_catalog_page(wp_unslash($_GET));
        foreach ($GLOBALS['molavi_page_catalog']['products'] as $visible) { $exposed[]=$visible->get_id(); }
    } elseif (function_exists('is_product') && is_product()) { $exposed[]=get_queried_object_id(); }
    $catalog = \Molavi\Elementor\molavi_catalog_public_rows($exposed);
    $quote = molavi_quote();
    wp_localize_script('molavi-shop', 'molaviShop', [
        'qty' => WC_AJAX::get_endpoint('molavi_qty'),
        'quoteEndpoint' => WC_AJAX::get_endpoint('molavi_ui_quote'),
        'restoreList' => WC_AJAX::get_endpoint('molavi_restore_list'),
        'collections' => WC_AJAX::get_endpoint('molavi_library'),
        'customerId' => get_current_user_id(),
        'catalogEndpoint' => WC_AJAX::get_endpoint('molavi_catalog'),
        'buyer' => WC_AJAX::get_endpoint('molavi_buyer'),
        'nonce' => wp_create_nonce('molavi-qty'),
        'unlock' => (int) $quote['unlock'],
        'buyerType' => molavi_buyer_type(),
        'checkout' => wc_get_checkout_url(),
        'shopUrl' => wc_get_page_permalink('shop'),
        'qtys' => $quote['qtys'] === [] ? new stdClass() : $quote['qtys'],
        'initial' => $quote,
        'catalog' => $catalog === [] ? new stdClass() : $catalog,
    ]);
});

add_filter('loop_shop_per_page', static function (): int {
    return 24;
});

add_action('wp_head', static function (): void {
    if (isset($GLOBALS['page']) && !is_numeric($GLOBALS['page'])) {
        $GLOBALS['page'] = 0;
    }
}, 0);

add_action('elementor/elements/categories_registered', static function ($elements): void {
    $elements->add_category('molavi', [
        'title' => 'مولوی‌سل',
        'icon' => 'fa fa-shopping-bag',
    ]);
});

add_action('elementor/widgets/register', static function ($widgets): void {
    require_once __DIR__ . '/widgets/deal.php';
    require_once __DIR__ . '/widgets/facts.php';
    require_once __DIR__ . '/widgets/price.php';
    require_once __DIR__ . '/widgets/cart.php';
    require_once __DIR__ . '/widgets/bar.php';
    require_once __DIR__ . '/widgets/basket.php';
    require_once __DIR__ . '/widgets/storefront.php';
    $widgets->register(new \Molavi\Elementor\Deal());
    $widgets->register(new \Molavi\Elementor\Facts());
    $widgets->register(new \Molavi\Elementor\Price());
    $widgets->register(new \Molavi\Elementor\Cart_Button());
    $widgets->register(new \Molavi\Elementor\Catalog_Bar());
    $widgets->register(new \Molavi\Elementor\Basket());
    $widgets->register(new \Molavi\Elementor\Storefront());
});

add_filter('woocommerce_quantity_input_args', static function (array $args, $product): array {
    $min = molavi_product_min($product);
    $args['min_value'] = $min;
    $args['step'] = $min;
    if (!function_exists('is_cart') || !is_cart()) {
        if ((int) ($args['input_value'] ?? 0) < $min) {
        $args['input_value'] = $min;
        }
    }
    return $args;
}, 10, 2);

add_filter('woocommerce_add_to_cart_quantity', static function (int $quantity, int $productId): int {
    $product = wc_get_product($productId);
    $min = $product ? molavi_product_min($product) : 1;
    return molavi_normalize_order_quantity($quantity, $min);
}, 10, 2);

add_filter('woocommerce_get_price_html', static function (string $html, $product): string {
    if (!$product instanceof WC_Product) {
        return $html;
    }
    // Variant parent: shared price once, or «از X تا Y» when variant
    // prices differ. Per-variant prices live on the variations.
    if ((string) $product->get_meta('_molavi_variant_group_key', true) !== ''
        && (string) $product->get_meta('_molavi_variant_label', true) === '') {
        // Same deduped flavours + same quote units as card/page/cart.
        $price = molavi_variant_display_price($product);
        if ($price['units'] === []) {
            return '<span class="molavi-public-price"><span class="molavi-public-fixed">ناموجود</span></span>';
        }
        $markup = '<span class="molavi-public-price">';
        if (!$price['differ'] && $price['shelf'] > $price['min']) {
            $markup .= '<span class="molavi-public-reference">قیمت مصرف <del>'
                . esc_html(molavi_toman($price['shelf'])) . '</del></span>';
        }
        $markup .= '<span class="molavi-public-current">' . esc_html($price['text']) . '</span>'
            . '<span class="molavi-price-kind" data-molavi-price-kind>'
            . esc_html($price['kind_label']) . '</span>';
        return $markup . '</span>';
    }
    $curve = molavi_curve($product);
    $map = molavi_catalog_map();
    $row = $map[(string) $product->get_id()] ?? null;
    $quote = $row ? molavi_catalog_product_price($row, molavi_cart_qty($product->get_id()), molavi_buyer_type(), molavi_cart_progress())
        : ['price' => molavi_unit_price($curve, 0.0)];
    $unit = (int) $quote['price'];
    $shelf = (int) $curve['shelf'];
    $rate = $shelf > $unit ? ($shelf - $unit) / $shelf : 0.0;
    $markup = '<span class="molavi-public-price">';
    if ($shelf > $unit) {
        $markup .= '<span class="molavi-public-reference">قیمت مصرف <del>' . esc_html(molavi_toman($shelf)) . '</del></span>';
    }
    $markup .= '<span class="molavi-public-current">' . esc_html(molavi_toman($unit)) . '</span>';
    if ($rate > 0) {
        $markup .= '<span class="molavi-rate-label">تخفیف فعلی ' . esc_html(molavi_percent($rate)) . '</span>';
    } elseif ($shelf <= 0) {
        $markup .= '<span class="molavi-public-fixed">قیمت ثابت</span>';
    }
    return $markup . '</span>';
}, 20, 2);

add_filter('woocommerce_product_get_short_description', static function (string $description, $product): string {
    if (!is_admin() && $product instanceof WC_Product
        && ((string) $product->get_meta('_molavi_supplier_offer_id', true) !== ''
            || (string) $product->get_meta('_molavi_supplier', true) !== '')) {
        return '';
    }
    if ($description !== '') {
        return $description;
    }
    $min = molavi_product_min($product);
    $parts = [];
    if ($min > 1) {
        $parts[] = 'حداقل خرید ' . molavi_digits((string) $min) . ' عدد';
    }
    return implode(' · ', $parts);
}, 10, 2);

add_filter('get_the_excerpt', static function (string $excerpt, $post): string {
    if (is_admin() || !($post instanceof WP_Post) || $post->post_type !== 'product') {
        return $excerpt;
    }
    $offerId = (string) get_post_meta($post->ID, '_molavi_supplier_offer_id', true);
    $supplier = (string) get_post_meta($post->ID, '_molavi_supplier', true);
    return $offerId !== '' || $supplier !== '' ? '' : $excerpt;
}, 20, 2);

add_filter('gettext_woocommerce', static function (string $translation, string $text): string {
    static $labels = [
        'Your cart is currently empty!' => 'سبد خرید شما خالی است.',
        'Browse store' => 'رفتن به فروشگاه',
        'Cart' => 'سبد خرید',
        'Checkout' => 'تکمیل سفارش',
        'My account' => 'حساب کاربری',
        'Cart totals' => 'مجموع سبد خرید',
        'Subtotal' => 'جمع جزء',
        'Total' => 'مبلغ کل',
        'Update cart' => 'به‌روزرسانی سبد',
        'Proceed to checkout' => 'ادامه و ثبت سفارش',
        'Username or email address' => 'نام کاربری یا نشانی ایمیل',
        'Password' => 'رمز عبور',
        'Remember me' => 'مرا به خاطر بسپار',
        'Log in' => 'ورود',
        'Dashboard' => 'پیشخوان حساب',
        'Orders' => 'سفارش‌های من',
        'Downloads' => 'بارگیری‌ها',
        'Addresses' => 'نشانی‌های من',
        'Account details' => 'اطلاعات حساب',
        'Log out' => 'خروج از حساب',
        'Lost password' => 'بازنشانی گذرواژه',
        'Lost your password?' => 'رمز عبور را فراموش کرده‌اید؟',
        'Register' => 'ثبت‌نام',
        'Billing details' => 'اطلاعات صورتحساب',
        'Additional information' => 'اطلاعات تکمیلی',
        'Place order' => 'ثبت سفارش',
        'Product' => 'کالا',
        'Price' => 'قیمت',
        'Quantity' => 'تعداد',
        'In stock' => 'موجود',
        'Out of stock' => 'ناموجود',
        'No products were found matching your selection.' => 'کالایی با این مشخصات پیدا نشد.',
        '%s is a required field' => 'انتخاب %s لازم است.',
        '%s is a required field.' => 'انتخاب %s لازم است.',
        'Rate' => 'امتیاز',
        'Rate&hellip;' => 'امتیاز بدهید…',
        'Rate…' => 'امتیاز بدهید…',
        'Perfect' => 'عالی',
        'Good' => 'خوب',
        'Average' => 'متوسط',
        'Not that bad' => 'بد نیست',
        'Very poor' => 'خیلی ضعیف',
        'Uncategorized' => 'دسته‌بندی‌نشده',
        'Category:' => 'دسته‌بندی:',
        'SKU:' => 'شناسه کالا:',
        'Tags:' => 'برچسب‌ها:',
    ];
    return $labels[$text] ?? $translation;
}, 20, 2);

// Term names are data, not gettext strings: translate the known
// English catalogue labels shopper-side only.
add_filter('term_name', static function (string $name): string {
    if (is_admin()) {
        return $name;
    }
    return ['Uncategorized' => 'دسته‌بندی‌نشده', 'Rate' => 'امتیاز'][$name] ?? $name;
});

add_filter('the_title', static function (string $title, int $postId): string {
    if (is_admin() || !function_exists('wc_get_page_id')) {
        return $title;
    }
    $titles = [
        'cart' => 'سبد خرید',
        'checkout' => 'تکمیل خرید',
        'myaccount' => 'حساب کاربری',
        'shop' => 'فروشگاه',
    ];
    foreach ($titles as $page => $label) {
        if ((int) wc_get_page_id($page) === $postId) {
            return $label;
        }
    }
    return $title;
}, 20, 2);


function molavi_product_min($product): int
{
    if (!$product instanceof WC_Product) {
        return 1;
    }
    return molavi_profile_order_unit($product, molavi_buyer_type());
}

function molavi_digits(string $value): string
{
    return strtr($value, [
        '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
        '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
        ',' => '٬', '.' => '٫',
    ]);
}

function molavi_legacy_config(): array
{
    $candidates = [
        ABSPATH . 'private/config.php',
        dirname(ABSPATH) . '/private/config.php',
    ];
    foreach ($candidates as $path) {
        if (!is_file($path)) {
            continue;
        }
        $config = require $path;
        return is_array($config) ? $config : [];
    }
    return [];
}

// Required-field notices can arrive already formatted; translate the
// pattern so shoppers never see English (e.g. «طعم is a required field»).
add_filter('woocommerce_add_error', static function (string $message): string {
    return function_exists('molavi_translate_cart_notice')
        ? molavi_translate_cart_notice($message) : $message;
});
