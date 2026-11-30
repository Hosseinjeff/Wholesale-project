<?php
/** Slice 3b — publish-path fail-closed guards (STAGING plugin code, local only).
 *
 * One check per guard. Every check is a real write attempt against the
 * plugin code with stubbed WordPress/WooCommerce: a guard that lets a bad
 * write through fails the check.
 *
 * Order matters: check 1 (upsert publishes a no-spread sell row) FAILS on
 * the pre-fix files, so the same harness run against main 3fdb913 is the
 * negative control. Checks 7-12 are regression guards for behaviour that
 * already failed closed before this slice.
 *
 * Run: php tests/native_publish_guards.php  (exit 0 = all checks pass)
 */
declare(strict_types=1);

$root = sys_get_temp_dir() . '/molavi-publish-guards-' . bin2hex(random_bytes(6));
mkdir($root, 0777, true);
mkdir($root . '/wp/wp-admin/includes', 0777, true);
define('ABSPATH', $root . '/wp/');
define('MOLAVI_STATE_ROOT', $root . '/state');
define('MOLAVI_REFERENCE_REFRESH_SECONDS', 86400);
define('MOLAVI_MARKET_SOURCE_CHECK_SECONDS', 86400);
ini_set('error_log', $root . '/php-errors.log');

// --- WordPress admin includes used by molavi_store_image (stub files, so a
// pre-fix run reaches the attach instead of fataling on a missing require).
file_put_contents(ABSPATH . 'wp-admin/includes/file.php',
    "<?php\nfunction wp_tempnam(string \$prefix): string { return tempnam(sys_get_temp_dir(), \$prefix); }\n");
file_put_contents(ABSPATH . 'wp-admin/includes/media.php',
    "<?php\nfunction media_handle_sideload(array \$file, int \$postId, string \$desc = ''): int { return 777; }\n"
    . "function set_post_thumbnail(int \$postId, int \$thumbId): bool { \$GLOBALS['test_thumbs'][\$postId] = \$thumbId; return true; }\n");
file_put_contents(ABSPATH . 'wp-admin/includes/image.php', "<?php\n");

// --- WordPress/WooCommerce stubs -------------------------------------------------
$GLOBALS['test_options'] = [];
$GLOBALS['test_postmeta'] = [];
$GLOBALS['test_thumbs'] = [];
$GLOBALS['fake_products'] = [];
$GLOBALS['fake_next_id'] = 100;

function add_action(...$args) {}
function add_filter(...$args) {}
function get_option(string $key, $default = false) { return $GLOBALS['test_options'][$key] ?? $default; }
function update_option(string $key, $value, $autoload = null): bool { $GLOBALS['test_options'][$key] = $value; return true; }
function add_option(string $key, $value, $deprecated = '', $autoload = 'yes'): bool { $GLOBALS['test_options'][$key] = $value; return true; }
function delete_option(string $key): bool { unset($GLOBALS['test_options'][$key]); return true; }
function delete_transient(string $key): bool { return true; }
function get_posts(array $args = []): array { return []; }
function get_the_title(int $id): string { return isset($GLOBALS['fake_products'][$id]) ? $GLOBALS['fake_products'][$id]->get_name() : ''; }
function get_post_thumbnail_id(int $id): int { return 0; }
function get_post_meta(int $id, string $key, bool $single = false) {
    $v = $GLOBALS['test_postmeta'][$id][$key] ?? '';
    return $single ? (string) $v : ($v === '' ? [] : [$v]);
}
function update_post_meta(int $id, string $key, $value): bool { $GLOBALS['test_postmeta'][$id][$key] = $value; return true; }
function delete_post_meta(int $id, string $key): bool { unset($GLOBALS['test_postmeta'][$id][$key]); return true; }
function wp_strip_all_tags(string $text): string { return trim(strip_tags($text)); }
function wp_parse_url(string $url) { $p = parse_url($url); return $p === false ? [] : $p; }
function wp_attachment_is_image(int $id): bool { return false; }
function esc_url_raw(string $url, array $protocols = []): string { return $url; }
function status_header(int $code): void {}
function nocache_headers(): void {}
class WP_Error {
    public function __construct(public string $code = '', public string $message = '') {}
}
function is_wp_error($thing): bool { return $thing instanceof WP_Error; }
class StubWpdb {
    public string $postmeta = 'wp_postmeta';
    public function delete(string $table, array $where): int { return 1; }
}
$GLOBALS['wpdb'] = new StubWpdb();

class WC_Product {
    public int $id = 0;
    protected string $name = '';
    protected string $status = 'draft';
    protected string $visibility = 'hidden';
    protected string $regularPrice = '';
    protected string $salePrice = '';
    protected int $imageId = 0;
    protected string $stockStatus = 'outofstock';
    protected string $sku = '';
    protected array $meta = [];
    protected string $shortDesc = '';
    public function get_id(): int { return $this->id; }
    public function set_name(string $v): void { $this->name = $v; }
    public function get_name(): string { return $this->name; }
    public function set_status(string $v): void { $this->status = $v; }
    public function get_status(): string { return $this->status; }
    public function set_catalog_visibility(string $v): void { $this->visibility = $v; }
    public function get_catalog_visibility(): string { return $this->visibility; }
    public function set_regular_price(string $v): void { $this->regularPrice = $v; }
    public function get_regular_price(string $ctx = 'view'): string { return $this->regularPrice; }
    public function set_sale_price(string $v): void { $this->salePrice = $v; }
    public function get_sale_price(string $ctx = 'view'): string { return $this->salePrice; }
    public function set_image_id(int $v): void { $this->imageId = $v; }
    public function get_image_id(): int { return $this->imageId; }
    public function set_short_description(string $v): void { $this->shortDesc = $v; }
    public function set_stock_status(string $v): void { $this->stockStatus = $v; }
    public function get_stock_status(): string { return $this->stockStatus; }
    public function get_sku(): string { return $this->sku; }
    public function set_sku(string $v): void { $this->sku = $v; }
    public function update_meta_data(string $k, $v, string $id = ''): void { $this->meta[$k] = $v; }
    public function delete_meta_data(string $k): void { unset($this->meta[$k]); }
    public function get_meta(string $k, bool $single = true, string $ctx = 'view') {
        $v = $this->meta[$k] ?? '';
        return $single ? $v : ($v === '' ? [] : [$v]);
    }
    public function save(): int {
        if ($this->id <= 0) $this->id = ++$GLOBALS['fake_next_id'];
        $GLOBALS['fake_products'][$this->id] = $this;
        return $this->id;
    }
}
class WC_Product_Simple extends WC_Product {}
function wc_get_product(int $id): ?WC_Product { return $GLOBALS['fake_products'][$id] ?? null; }

// --- Load the plugin code under test --------------------------------------------
foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-reference-parser',
    'domain-reference-store', 'domain-reference-matching', 'domain-products',
    'domain-publisher', 'domain-sale-offers', 'domain-regular-price-sync',
    'domain-gateway', 'domain-autopilot'] as $file)
    require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-' . $file . '.php';
require __DIR__ . '/../shop-wp/molavi-shop/includes/pricing.php';
require __DIR__ . '/../shop-wp/molavi-shop/includes/sync.php';

mkdir(MOLAVI_STATE_ROOT, 0777, true);
foreach (['pipeline', 'reference'] as $store) { $db = new SQLite3(MOLAVI_STATE_ROOT . '/' . $store . '.sqlite3'); $db->close(); }

$count = 0;
$fail = 0;
function guard_check($actual, $expected, string $label): void {
    global $count, $fail;
    $count++;
    if ($actual !== $expected) {
        $fail++;
        echo 'FAIL ' . $label . ' — actual=' . json_encode($actual) . ' expected=' . json_encode($expected) . "\n";
    }
}
function guard_fails_with(callable $fn, string $code, string $label): void {
    global $count, $fail;
    $count++;
    try { $fn(); } catch (MolaviWorkflowError $e) {
        if ($e->getMessage() === $code) return;
        $fail++;
        echo 'FAIL ' . $label . ' — error=' . $e->getMessage() . ' expected=' . $code . "\n";
        return;
    }
    $fail++;
    echo 'FAIL ' . $label . " — no error thrown\n";
}

$now = time();
$recentIso = gmdate('Y-m-d\TH:i:s+00:00', $now - 3600);
$staleIso = gmdate('Y-m-d\TH:i:s+00:00', $now - 20 * 86400);

/** A valid sell row as the direct ?molavi-sync=1 endpoint would receive it. */
function guard_row(array $over = []): array {
    global $recentIso;
    return array_merge([
        'id' => 'abcdef123456', 'name' => 'چای تست', 'key' => 'test',
        'supplier' => 'بنکدار جوان', 'packaging' => 'بسته', 'category' => 'چای',
        'sale' => 100000, 'shelf' => 150000, 'min' => 1, 'pack_size' => 1,
        'pack_size_source' => 'message', 'source_post_url' => 'https://t.me/bonakdarjavan/1',
        'reference_snapshot_id' => '', 'reference_match_id' => '', 'reference_price_role' => '',
        'reference_approval_state' => '', 'reference_price_change_percent' => 0,
        'reference_price_checked_at' => '', 'reference_review_reason' => '',
        'image_file_id' => 'ValidImg1234567', 'market_image_id' => 0, 'status' => 'sell',
        'supplier_availability' => 'instock', 'source_record_id' => 'p_guard1',
        'supplier_price_state' => 'current', 'supplier_price_verified_at' => $recentIso,
    ], $over);
}
/** The same row in the shape molavi_upsert_product() receives (post-clean). */
function guard_clean(array $over = []): array {
    return array_merge(guard_row(), [
        'image' => 'ValidImg1234567', 'market_image_id' => null,
    ], $over);
}
function guard_jpeg(): string {
    return base64_encode("\xFF\xD8\xFF\xE0" . str_repeat("\x00", 60));
}

// 1. Upsert refuses a sell row whose regular price does not beat the cost.
//    (NEGATIVE CONTROL: pre-fix upsert publishes this with an empty price.)
$changed = true;
guard_check(molavi_upsert_product(0, guard_clean(['sale' => 100000, 'shelf' => 90000]), $changed), 0,
    '1 upsert refuses shelf<=sale');
// 2. The direct apply path refuses a sell row with no regular price.
guard_check(molavi_apply_catalog(['products' => [guard_row(['shelf' => 0])]])['ok'], false,
    '2 apply refuses shelf=0 sell row');
// 3. The direct apply path refuses a sell row whose verification is explicitly bad.
guard_check(molavi_apply_catalog(['products' => [guard_row(['supplier_price_state' => 'blocked'])]])['ok'], false,
    '3 apply refuses blocked verification state');
// 4. The direct apply path refuses a sell row whose verification is stale (>14d).
guard_check(molavi_apply_catalog(['products' => [guard_row(['supplier_price_verified_at' => $staleIso])]])['ok'], false,
    '4 apply refuses stale verification stamp');
// 5. An image may not attach to a product id that does not exist.
guard_check(molavi_store_image(999, 'ValidImg1234567', guard_jpeg(), 'image/jpeg'), false,
    '5 store_image refuses unknown product');
// 6. An undated offer price gets no fresh regular-price deadline.
$d = molavi_domain_regular_price_sync_decide(['now' => $now, 'sheet_price' => 100000,
    'catalogue_price' => 0, 'catalogue_updated_at' => 0.0, 'snapshot_checked_at' => 0.0,
    'offer_price' => 100000, 'offer_imported_at' => 0.0, 'ledger' => null]);
guard_check($d['deadline'], 0, '6 undated offer price gets deadline 0');
guard_check($d['reason'], 'sheet_only_offer_undated', '6 undated offer price reason');
// 7. REGRESSION: no-picture gate — a sell row with no picture is held, never created.
$r = molavi_apply_catalog(['products' => [guard_row(['image_file_id' => ''])]]);
guard_check($r['ok'], true, '7 no-picture apply still ok');
guard_check($r['created'], 0, '7 no-picture row creates nothing');
guard_check($r['image_blocked'][0]['reason'] ?? '', 'no_image', '7 no-picture reason');
// 8. REGRESSION: dead-image gate — a sell row whose file is dead is held.
$GLOBALS['test_options']['molavi_dead_image_files'] = ['DeadFile123456'];
$r = molavi_apply_catalog(['products' => [guard_row(['image_file_id' => 'DeadFile123456'])]]);
guard_check($r['created'], 0, '8 dead-image row creates nothing');
guard_check($r['image_blocked'][0]['reason'] ?? '', 'dead_image', '8 dead-image reason');
unset($GLOBALS['test_options']['molavi_dead_image_files']);
// 9. REGRESSION: ambiguous input fails closed — two rows, one source record id.
$r = molavi_apply_catalog(['products' => [
    guard_row(['id' => 'abcdef123456', 'source_record_id' => 'p_dup']),
    guard_row(['id' => 'abcdef123457', 'source_record_id' => 'p_dup']),
]]);
guard_check($r['ok'], false, '9 duplicate source record id refused');
guard_check($r['error'] ?? '', 'duplicate source record id', '9 duplicate error code');
// 10. REGRESSION: hold release refuses a product that has no hold (non-existent).
guard_fails_with(static fn() => molavi_domain_autopilot_api('POST', [],
    ['action' => 'release_hold', 'product_id' => 'p_ghost'], 'wp:1'),
    'autopilot_hold_not_found', '10 release_hold refuses unknown product');
// 11. Positive: a seeded owner hold releases.
molavi_domain_tx('pipeline', static fn(SQLite3 $db) =>
    molavi_domain_autopilot_hold($db, 'admission_owner', 'p_real', 'test hold', 0.0, 100000.0, 0.0, microtime(true)));
$r = molavi_domain_autopilot_api('POST', [], ['action' => 'release_hold', 'product_id' => 'p_real'], 'wp:1');
guard_check($r['ok'] ?? false, true, '11 seeded hold releases');
guard_check($r['held'] ?? true, false, '11 release reports unheld');
// 12. REGRESSION: the projection holds a row whose regular-price verification is missing.
$tables = [
    'Products' => [
        ['Product ID', 'Product Name', 'Status', 'Sale Price', 'Consumer Price', 'Actual Price',
         'Latest Offer ID', 'Stock Status', 'Image File ID', 'Source Post URL', 'Min Qty',
         'Package Count', 'Packaging', 'Category', 'Channel Username', 'Reference Snapshot ID',
         'Reference Match ID', 'Reference Price Role', 'Reference Approval State',
         'Reference Price Change Percent', 'Reference Price Checked At', 'Reference Review Reason'],
        ['p_site1', 'چای تست', '', '100000', '150000', '', 'off1', '', 'ValidImg1234567', '', '', '',
         '', 'چای', '', '', '', '', '', '', '', ''],
    ],
    'Offers' => [
        ['Offer ID', 'Consumer Price', 'Actual Price', 'Package Count', 'Import Timestamp',
         'Owner Decision ID', 'Owner Decision At', 'Source Timestamp Basis', 'Source Post Updated At',
         'Message Timestamp', 'Source Post URL', 'Original Message', 'Product ID'],
        ['off1', '150000', '', '', '', '', '', '', '', '', '', '', 'p_site1'],
    ],
];
$projected = molavi_domain_site_products($tables,
    ['p_site1' => ['state' => 'current', 'verified_at' => $recentIso]], []);
guard_check($projected[0]['status'] ?? '', 'hold', '12 projection holds unverified regular price');
guard_check($projected[0]['sale_offer_blocker'] ?? '', 'regular_price', '12 hold reason is regular_price');
// 13. Positive: a valid sell row publishes with its prices intact.
$r = molavi_apply_catalog(['products' => [guard_row()]]);
guard_check($r['ok'], true, '13 valid row applies');
guard_check($r['created'], 1, '13 valid row creates one product');
$wooId = (int) ($r['published_ids'][0] ?? 0);
$product = $wooId > 0 ? wc_get_product($wooId) : null;
guard_check($product !== null, true, '13 published product exists');
guard_check($product ? $product->get_status() : '', 'publish', '13 published product status');
guard_check($product ? (int) $product->get_regular_price('edit') : 0, 150000, '13 regular price written');
guard_check($product ? (int) $product->get_meta('_molavi_supplier_cost_toman', true) : 0, 100000, '13 supplier cost written');
// 14. Positive: an image attaches to a real managed product.
$managed = new WC_Product_Simple();
$managed->save();
update_post_meta($managed->get_id(), '_molavi_source_id', 'abcdef123456');
guard_check(molavi_store_image($managed->get_id(), 'ValidImg1234567', guard_jpeg(), 'image/jpeg'), true,
    '14 store_image attaches to managed product');
// 15. An image may not attach to a real but unmanaged product.
$unmanaged = new WC_Product_Simple();
$unmanaged->save();
guard_check(molavi_store_image($unmanaged->get_id(), 'ValidImg1234567', guard_jpeg(), 'image/jpeg'), false,
    '15 store_image refuses unmanaged product');
// 16. Upsert refuses a held row outright (a direct caller may never publish it).
$changed = true;
guard_check(molavi_upsert_product(0, guard_clean(['status' => 'hold']), $changed), 0,
    '16 upsert refuses hold-status row');
// 17. Settings: a valid value writes, an out-of-range ratio is skipped, never written.
$r = molavi_apply_catalog(['products' => [guard_row(['source_record_id' => 'p_guard2'])],
    'settings' => ['min_margin' => 60, 'min_profit' => 7000, 'spread_high' => 0.5]]);
$stored = get_option('molavi_price_settings', []);
guard_check((float) ($stored['min_margin'] ?? -1), 0.12, '17 out-of-range min_margin skipped');
guard_check((int) ($stored['min_profit'] ?? 0), 7000, '17 valid min_profit written');
guard_check((float) ($stored['spread_high'] ?? -1), 0.5, '17 valid spread_high written');
// 18. Dated control: a dated offer price keeps its 14-day deadline.
$d = molavi_domain_regular_price_sync_decide(['now' => $now, 'sheet_price' => 100000,
    'catalogue_price' => 0, 'catalogue_updated_at' => 0.0, 'snapshot_checked_at' => 0.0,
    'offer_price' => 100000, 'offer_imported_at' => (float) ($now - 2 * 86400), 'ledger' => null]);
guard_check($d['deadline'], (int) ($now - 2 * 86400 + 14 * 86400), '18 dated offer price keeps deadline');
guard_check($d['reason'], 'sheet_only_offer', '18 dated offer price reason');
// 19. Slice-2 follow-up: a hold with an empty product_id is refused and
// nothing is written (the tick recreated the empty market hold every
// minute because the writer accepted it).
$written = molavi_domain_tx('pipeline', static fn(SQLite3 $db) =>
    molavi_domain_autopilot_hold($db, 'market', '', 'test empty', 0.0, 0.0, 0.0, (float) $now));
guard_check($written, false, '19 empty-product hold refused');
$emptyRows = molavi_domain_read('pipeline', static fn(SQLite3 $db) =>
    molavi_domain_rows($db, "SELECT * FROM autopilot_holds WHERE product_id=''"));
guard_check($emptyRows, [], '19 empty-product hold writes nothing');
// 20. Whitespace-only product_id is empty too.
$written = molavi_domain_tx('pipeline', static fn(SQLite3 $db) =>
    molavi_domain_autopilot_hold($db, 'market', '   ', 'test blank', 0.0, 0.0, 0.0, (float) $now));
guard_check($written, false, '20 blank-product hold refused');
// 21. Empty gate is refused as well.
$written = molavi_domain_tx('pipeline', static fn(SQLite3 $db) =>
    molavi_domain_autopilot_hold($db, '', 'p_hold_ok', 'test no gate', 0.0, 0.0, 0.0, (float) $now));
guard_check($written, false, '21 empty-gate hold refused');
// 22. Positive: a hold with a real product id still writes.
$written = molavi_domain_tx('pipeline', static fn(SQLite3 $db) =>
    molavi_domain_autopilot_hold($db, 'market', 'p_hold_ok', 'test ok', 0.0, 100000.0, 0.0, (float) $now));
guard_check($written, true, '22 valid hold writes');
$okRows = molavi_domain_read('pipeline', static fn(SQLite3 $db) =>
    molavi_domain_rows($db, "SELECT product_id, gate FROM autopilot_holds WHERE product_id='p_hold_ok'"));
guard_check($okRows, [['product_id' => 'p_hold_ok', 'gate' => 'market']], '22 valid hold row present');
// 23. Boundary: a sell row with NO shelf key is tolerated by clean()
// (pack-size/import callers pass shelf-less rows), but the write still
// refuses it — publish stays fail-closed at the upsert.
$shelfLess = guard_row();
unset($shelfLess['shelf']);
$cleaned = molavi_clean_product($shelfLess);
guard_check($cleaned !== null, true, '23 clean tolerates shelf-less row');
$changed = true;
guard_check(molavi_upsert_product(0, $cleaned ?? [], $changed), 0, '23 upsert still refuses shelf-less row');

$deleteTree = static function (string $dir) use (&$deleteTree): void {
    foreach (glob($dir . '/*') ?: [] as $file) { is_dir($file) ? $deleteTree($file) : unlink($file); }
    rmdir($dir);
};
$deleteTree($root);
echo ($fail === 0 ? 'PASS' : 'FAIL') . ' native publish guards ' . $count . " checks" . ($fail ? ' (' . $fail . ' failed)' : '') . "\n";
exit($fail === 0 ? 0 : 1);
