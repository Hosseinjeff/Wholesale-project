<?php
/** Variant V1 (PHP/JS side) harness — extraction schema/scopes, sheet group
 * columns, stable group id, Price Mode derivation, AI-review grouping,
 * album photo collection. Mirrors catalog/gemini.py + catalog/sync.py
 * VariantV1 tests; the prompt must stay byte-identical to gemini.py.
 *
 * Run: php tests/native_variant_v1.php  (no PHP on the VM; staging host)
 * Zero storefront change: nothing here touches projection/rendering. */
declare(strict_types=1);
define('ABSPATH', '/synthetic/');
function add_action(...$args) {}
function add_filter(...$args) {}
function get_option($key, $default = null) { return $default; }
// Publisher helper used by product-derivation; stubbed to its real semantics.
function molavi_domain_positive_price($value): int {
    if ($value === null || $value === '' || is_bool($value) || !is_numeric($value)) return 0;
    $number = (int) (float) $value;
    return $number > 0 ? $number : 0;
}

foreach (['domain-core', 'domain-reference-parser', 'domain-products', 'domain-extraction',
    'domain-product-derivation', 'domain-source-projection', 'domain-ai-review-model',
    'domain-sheet-conflicts'] as $file)
    require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-' . $file . '.php';

$count = 0;
$failures = [];
function check($actual, $expected, $label) {
    global $count, $failures;
    $count++;
    if ($actual !== $expected)
        $failures[] = $label . ' — actual: ' . molavi_domain_json($actual)
            . ' expected: ' . molavi_domain_json($expected);
}
function check_true($actual, $label) { check($actual, true, $label); }
function parse(string $content, array $item): array {
    return molavi_domain_extract_parse_message_products(
        (string) json_encode([$item], JSON_UNESCAPED_UNICODE), $content, '@supplier');
}
function column(array $products, string $key): array {
    return array_map(static fn($p) => $p[$key] ?? null, $products);
}

/* Prompt/schema/policy */
foreach (['base_name', 'variant_kind', 'variant_label', 'price_scope',
    'consumer_price_scope', 'stock_scope', 'variant_list_complete',
    'unnamed_variant_count', 'assortment_mixed'] as $key)
    check_true(str_contains(MOLAVI_EXTRACT_MESSAGE_PROMPT, $key), "prompt names $key");
check_true(!str_contains(MOLAVI_EXTRACT_MESSAGE_PROMPT, 'category, variant, currency'),
    'prompt drops bare variant key');
$schema = molavi_domain_extract_message_schema()['items']['properties'];
check_true(!isset($schema['variant']), 'schema drops variant');
check($schema['variant_list_complete']['type'], 'BOOLEAN', 'schema complete bool');
check($schema['unnamed_variant_count']['type'], 'INTEGER', 'schema unnamed int');
check(MOLAVI_EXTRACT_POLICY_REVISION, 'supplier-extract-v8-text-only-variant-v1-scopes', 'policy revision');

/* Parser aliases variant/variation_type/variant_label */
$content = "آبمیوه سون\nقیمت واحد: ۱۸٬۵۰۰ تومان";
foreach ([
    ['title' => 'آبمیوه سون طعم انبه', 'variant' => 'انبه', 'confidence' => 0.98],
    ['name' => 'آبمیوه سون طعم انبه', 'variation_type' => 'انبه', 'confidence' => 0.98],
    ['name' => 'آبمیوه سون طعم انبه', 'variant_label' => 'انبه',
        'variant_kind' => 'مزه', 'base_name' => 'آبمیوه سون', 'confidence' => 0.98],
] as $i => $item) {
    $product = parse($content, $item)[0];
    check($product['variant_label'], 'انبه', "alias $i label");
    check($product['variant_kind'], 'طعم', "alias $i kind normalised");
    check($product['base_name'], 'آبمیوه سون', "alias $i base");
}

/* Shared / subset / variant scopes */
$shared = parse("آبمیوه سون\nطعم‌ها: انبه،هلو\nقیمت فروش ما: ۱۸/۵۰۰ تومان\nقیمت مصرف کننده: ۵۰/۰۰۰ تومان",
    ['name' => 'آبمیوه سون', 'variant_label' => 'انبه', 'confidence' => 0.98]);
check(column($shared, 'price_scope'), ['shared', 'shared'], 'shared price scope');
check(column($shared, 'consumer_price_scope'), ['shared', 'shared'], 'shared consumer scope');
check(column($shared, 'base_name'), ['آبمیوه سون', 'آبمیوه سون'], 'shared base name');

$scoped = parse("آبمیوه سون\nطعم‌ها: انبه،هلو،آناناس\nانبه و هلو قیمت فروش ما: ۱۸/۵۰۰ تومان\nآناناس قیمت فروش ما: ۲۰/۰۰۰ تومان",
    ['name' => 'آبمیوه سون', 'variant_label' => 'انبه', 'confidence' => 0.98]);
check(column($scoped, 'price_scope'), ['subset', 'subset', 'variant'], 'subset/variant scopes');
check(column($scoped, 'sale_price'), [18500, 18500, 20000], 'scoped prices');

/* Ambiguous layout: unknown + review, never assumed shared */
$ambiguous = parse("آبمیوه سون\nطعم‌ها: انبه،هلو\n۱۸/۵۰۰ تومان\n۲۰/۰۰۰ تومان",
    ['name' => 'آبمیوه سون', 'variant_label' => 'انبه', 'sale_price' => 18500, 'confidence' => 0.98]);
check(column($ambiguous, 'price_scope'), ['unknown', 'unknown'], 'ambiguous scope unknown');
check(column($ambiguous, 'needs_review'), [true, true], 'ambiguous needs review');
foreach ($ambiguous as $i => $p)
    check_true(str_contains($p['review_reason'], 'variant price scope is ambiguous'),
        "ambiguous reason $i");

/* طرح/تم and مزه/طعم: stored kind normalised, title wording kept */
$themed = parse("دفتر نمونه\nتم‌ها: گل،ماشین\nقیمت واحد: ۱۰/۰۰۰ تومان",
    ['name' => 'دفتر نمونه', 'variant_label' => 'گل', 'confidence' => 0.98]);
check(column($themed, 'name'), ['دفتر نمونه تم گل', 'دفتر نمونه تم ماشین'], 'theme titles keep تم');
check(column($themed, 'variant_kind'), ['طرح', 'طرح'], 'theme kind stored طرح');
$flavoured = parse("آبمیوه سون\nمزه‌ها: انبه،هلو\nقیمت واحد: ۱۰/۰۰۰ تومان",
    ['name' => 'آبمیوه سون', 'variant_label' => 'انبه', 'confidence' => 0.98]);
check(column($flavoured, 'name'), ['آبمیوه سون مزه انبه', 'آبمیوه سون مزه هلو'], 'flavour titles keep مزه');
check(column($flavoured, 'variant_kind'), ['طعم', 'طعم'], 'flavour kind stored طعم');

/* Mixed assortment: one product, no expansion */
$mixed = parse("آدامس کیکس مکس\nطعم‌ها: انبه،هلو\nدر ۴ طعم جور\nقیمت فروش ما: ۱۰/۰۰۰ تومان",
    ['name' => 'آدامس کیکس مکس', 'variant_label' => 'انبه', 'confidence' => 0.98]);
check(count($mixed), 1, 'mixed stays one product');
check_true($mixed[0]['assortment_mixed'], 'mixed flag');
check($mixed[0]['variant_label'], '', 'mixed no label');
check($mixed[0]['unnamed_variant_count'], 2, 'mixed unnamed remainder');
check($mixed[0]['variant_list_complete'], false, 'mixed list incomplete');

/* Unnamed count / named subset of stated count */
$unnamed = parse("کیکس مکس شیشه در ۶ طعم\nقیمت فروش ما: ۱۰/۰۰۰ تومان",
    ['name' => 'کیکس مکس شیشه در ۶ طعم', 'confidence' => 0.98])[0];
check($unnamed['variant_label'], '', 'unnamed no label invented');
check($unnamed['variant_kind'], 'طعم', 'unnamed kind kept');
check($unnamed['unnamed_variant_count'], 6, 'unnamed count 6');
check($unnamed['variant_list_complete'], false, 'unnamed incomplete');
check($unnamed['base_name'], 'کیکس مکس شیشه', 'unnamed base');
$partial = parse("آبمیوه سون در ۶ طعم\nطعم‌ها: انبه،هلو\nقیمت فروش ما: ۱۸/۵۰۰ تومان",
    ['name' => 'آبمیوه سون در ۶ طعم', 'variant_label' => 'انبه', 'confidence' => 0.98]);
check(column($partial, 'unnamed_variant_count'), [4, 4], 'partial unnamed remainder');
check(column($partial, 'variant_list_complete'), [false, false], 'partial incomplete');

/* فقط طعم انار موجود: per-variant stock */
$only = parse("آبمیوه سون\nطعم‌ها: انبه،هلو،انار\nفقط طعم انار موجود هستش\nقیمت فروش ما: ۱۸/۵۰۰ تومان",
    ['name' => 'آبمیوه سون', 'variant_label' => 'انبه', 'unit_price' => 18500,
        'stock_status' => 'In Stock', 'confidence' => 0.98]);
check(array_map(static fn($p) => [$p['variant_label'], $p['stock_status'], $p['stock_scope']], $only),
    [['انبه', 'Out of Stock', 'variant'], ['هلو', 'Out of Stock', 'variant'],
        ['انار', 'Available', 'variant']], 'only-one-flavour stock');

/* Omitted variant does not inherit prototype stock; shared stock does apply */
$omitted = parse("آبمیوه سون\nطعم‌ها: انبه،هلو\nقیمت فروش ما: ۱۸/۵۰۰ تومان",
    ['name' => 'آبمیوه سون', 'variant_label' => 'انبه', 'unit_price' => 18500,
        'stock_status' => 'In Stock', 'confidence' => 0.98]);
$byLabel = [];
foreach ($omitted as $p) $byLabel[$p['variant_label']] = $p;
check($byLabel['هلو']['stock_status'], 'Unknown', 'omitted variant stock unknown');
check($byLabel['هلو']['stock_scope'], 'unknown', 'omitted variant stock scope unknown');
$sharedStock = parse("آبمیوه سون\nطعم‌ها: انبه،هلو\nهمه موجود\nقیمت فروش ما: ۱۸/۵۰۰ تومان",
    ['name' => 'آبمیوه سون', 'variant_label' => 'انبه', 'unit_price' => 18500, 'confidence' => 0.98]);
check(array_map(static fn($p) => [$p['stock_status'], $p['stock_scope']], $sharedStock),
    [['Available', 'shared'], ['Available', 'shared']], 'shared stock scope');

/* Size blocks: kind سایز, title unchanged, own prices */
$sizes = parse("نوشیدنی آلوورا\n۱/۵ لیتر تعداد ۶ عددی\nقیمت فروش ما: ۱۰۵/۰۰۰ تومان\nقیمت مصرف کننده: ۱۵۰/۰۰۰ تومان\n"
    . "۵۰۰ میل تعداد ۲۰ عددی\nقیمت فروش ما: ۶۰/۰۰۰ تومان\nقیمت مصرف کننده: ۹۰/۰۰۰ تومان",
    ['name' => 'نوشیدنی آلوورا', 'confidence' => 0.99]);
check(column($sizes, 'name'), ['نوشیدنی آلوورا', 'نوشیدنی آلوورا'], 'size titles unchanged');
check(column($sizes, 'variation_type'), ['', ''], 'size variation_type untouched');
check(column($sizes, 'variant_kind'), ['سایز', 'سایز'], 'size kind');
check(column($sizes, 'variant_label'), ['1.5 لیتر', '500 میل'], 'size labels');
check(column($sizes, 'price_scope'), ['variant', 'variant'], 'size price scope');
check(column($sizes, 'consumer_price_scope'), ['variant', 'variant'], 'size consumer scope');

/* Stable group id: siblings share, size dims excluded, flavour dims shared */
$sizeIds = array_map(static fn($p) => molavi_domain_extract_variant_group_id($p, '@supplier'), $sizes);
check_true($sizeIds[0] !== '' && $sizeIds[0] === $sizeIds[1], 'size siblings one group id');
$flavourIds = array_map(static fn($p) => molavi_domain_extract_variant_group_id($p, 'supplier'), $shared);
check_true($flavourIds[0] !== '' && $flavourIds[0] === $flavourIds[1], 'flavour siblings one group id (@ optional)');
$otherVolume = $shared[0];
$otherVolume['volume'] = '500 میل';
check_true(molavi_domain_extract_variant_group_id($otherVolume, '@supplier') !== $flavourIds[0],
    'flavour family in another volume is another group');
check(molavi_domain_extract_variant_group_id($mixed[0], '@supplier'), '', 'mixed has no group id');

/* Sheet headers append */
check(array_slice(molavi_domain_product_headers(), -6),
    ['Variant Group ID', 'Base Name', 'Variant Kind', 'Variant Label', 'Price Mode', 'Group Source'],
    'Products +6 headers');
check(array_slice(molavi_domain_offer_headers(), -5),
    ['Variant Group ID', 'Variant Label', 'Price Scope', 'Stock Scope', 'Consumer Price Scope'],
    'Offers +5 headers');
check(array_slice(molavi_domain_message_headers(), -1), ['Album Image File IDs'],
    'MessageData album header');

/* Offer writer group columns */
$offer = molavi_domain_extract_offer_fields($shared[0],
    ['channel_username' => '@supplier', 'id' => 1, 'batch_id' => 'b'], 'o1', 'now', '');
check($offer['Variant Group ID'], $flavourIds[0], 'offer group id');
check($offer['Variant Label'], 'انبه', 'offer variant label');
check($offer['Price Scope'], 'shared', 'offer price scope');
check($offer['Consumer Price Scope'], 'shared', 'offer consumer scope');

/* Price Mode derivation */
$mode = static fn(array $rows) => molavi_domain_variant_price_mode($rows);
check($mode([['Price Scope' => 'shared'], ['Price Scope' => 'shared']]), 'shared', 'mode shared');
check($mode([['Price Scope' => 'variant', 'Sale Price' => 100],
    ['Price Scope' => 'variant', 'Sale Price' => 200]]), 'per_variant', 'mode per_variant');
check($mode([['Price Scope' => 'variant', 'Sale Price' => 100],
    ['Price Scope' => 'variant', 'Sale Price' => 100]]), 'shared', 'mode equal per-variant is shared');
check($mode([['Price Scope' => 'subset'], ['Price Scope' => 'variant', 'Sale Price' => 1]]),
    'mixed', 'mode subset mixed');
check($mode([['Price Scope' => 'shared'], ['Price Scope' => 'variant', 'Sale Price' => 1]]),
    'mixed', 'mode shared+variant mixed');
check($mode([['Price Scope' => 'unknown']]), 'unknown', 'mode unknown');
check($mode([['Price Scope' => 'variant']]), 'unknown', 'mode missing price unknown');

/* Products derivation from offers */
$derived = molavi_domain_product_from_offers([[
    'Product Name' => 'آبمیوه سون طعم انبه', 'Variation Type' => 'انبه',
    'Variant Group ID' => $flavourIds[0], 'Variant Label' => 'انبه',
    'Price Scope' => 'shared', 'Sale Price' => 18500, 'Status' => 'imported',
]]);
check($derived['variant_group_id'], $flavourIds[0], 'derived group id');
check($derived['base_name'], 'آبمیوه سون', 'derived base name');
check($derived['variant_kind'], 'طعم', 'derived kind');
check($derived['group_source'], 'extraction', 'derived group source');

/* AI review grouping: sheet group + relaxed fallback */
$case = static fn(array $over) => array_merge([
    'channel' => '@supplier', 'message_id' => '7', 'batch_id' => 'b1',
    'source_channel' => 'telegram', 'product_name' => 'چای شهرزاد طعم عطری',
    'variation_type' => 'عطری', 'variant_label' => 'عطری',
    'sheet_variant_group_id' => 'g1', 'sale_price' => 780000,
    'reason' => 'a', 'stock_status' => 'Available',
], $over);
$grouped = molavi_domain_ai_variant_groups([
    $case([]),
    $case(['product_name' => 'چای شهرزاد طعم ساده', 'variation_type' => 'ساده',
        'variant_label' => 'ساده', 'sale_price' => 680000, 'reason' => 'b',
        'stock_status' => 'Out of Stock']),
]);
check($grouped[0]['variant_group_id'] ?? null, 'g1', 'sheet group id preferred');
check($grouped[1]['variant_group_id'] ?? null, 'g1', 'different-price sibling grouped');
$legacy = molavi_domain_ai_variant_groups([
    $case(['sheet_variant_group_id' => '']),
    $case(['sheet_variant_group_id' => '', 'product_name' => 'چای شهرزاد طعم ساده',
        'variation_type' => 'ساده', 'variant_label' => 'ساده', 'sale_price' => 680000,
        'reason' => 'b', 'stock_status' => 'Out of Stock']),
]);
check_true(!empty($legacy[0]['variant_group_id'])
    && $legacy[0]['variant_group_id'] === $legacy[1]['variant_group_id'],
    'legacy fallback groups despite price/stock/reason');

/* Album: collect all ids, primary unchanged */
$messages = [
    ['media_group_id' => 'alb', 'image_file_id' => 'f1', 'image_file_unique_id' => 'u1'],
    ['media_group_id' => 'alb', 'image_file_id' => 'f2', 'image_file_unique_id' => 'u2'],
    ['media_group_id' => 'alb', 'image_file_id' => '', 'content' => 'caption'],
];
molavi_domain_extract_share_album_images($messages);
check($messages[2]['image_file_id'], 'f1', 'album primary is first photo');
check($messages[1]['image_file_id'], 'f2', 'album own primary unchanged');
check($messages[1]['album_image_file_ids'], ['f2', 'f1'], 'album ids primary first');
check($messages[2]['album_image_file_ids'], ['f1', 'f2'], 'album ids collected in order');
check(molavi_domain_extract_album_image_file_ids_json($messages[2]), '["f1", "f2"]',
    'album JSON cell');
check(molavi_domain_extract_album_image_file_ids_json(['image_file_id' => 'solo']), '',
    'non-album JSON empty');

/* Conflict text fields: numeric-looking labels are text */
check_true(!molavi_domain_cells_equal('Variant Label', '0123', '123'),
    'variant label compared as text');

/* Sibling stamp: model-split records get scopes from the post lines */
$siblings = molavi_domain_extract_stamp_sibling_variant_scopes([
    ['base_name' => 'آبمیوه سون', 'variant_kind' => 'طعم', 'variant_label' => 'انبه',
        'price_scope' => 'unknown', 'needs_review' => false, 'review_reason' => ''],
    ['base_name' => 'آبمیوه سون', 'variant_kind' => 'طعم', 'variant_label' => 'انار',
        'price_scope' => 'unknown', 'needs_review' => false, 'review_reason' => ''],
], "آبمیوه سون در 3 طعم (انبه، انار)\nقیمت 18500 تومان");
check($siblings[0]['price_scope'], 'shared', 'sibling stamp shared scope');
check($siblings[1]['unnamed_variant_count'], 1, 'sibling stamp unnamed remainder');
check($siblings[1]['variant_list_complete'], false, 'sibling stamp incomplete list');

/* Variant V2: product_state carries sheet group columns + display fields */
$v2state = molavi_domain_product_state([
    'Product ID' => 'p1', 'Product Name' => 'آبمیوه سون طعم انبه',
    'Channel Username' => '@supplier', 'Status' => 'imported',
    'Latest Offer ID' => 'o1', 'Sale Price' => 18500,
    'Variant Group ID' => 'g1', 'Base Name' => 'آبمیوه سون',
    'Variant Kind' => 'طعم', 'Variant Label' => 'انبه',
    'Price Mode' => 'unknown', 'Group Source' => 'migration',
    'Variation Type' => 'انبه', 'Stock Status' => 'Available',
    'Volume' => '220 میل', 'Image File ID' => 'img1',
]);
check($v2state['variant_group_id'], 'g1', 'V2 state variant_group_id');
check($v2state['base_name'], 'آبمیوه سون', 'V2 state base_name');
check($v2state['variant_kind'], 'طعم', 'V2 state variant_kind');
check($v2state['variant_label'], 'انبه', 'V2 state variant_label');
check($v2state['price_mode'], 'unknown', 'V2 state price_mode unknown preserved');
check($v2state['supplier_price'], 18500, 'V2 state supplier_price from Sale Price');
check($v2state['volume'], '220 میل', 'V2 state volume for size grouping');
/* Photo: boolean flag only, raw file id never in the payload, and an
 * undownloadable I-prefix id does not count as a photo. Unused
 * group_source/stock_status are dropped from the payload. */
check($v2state['has_photo'], true, 'V2 state has_photo boolean for recorded photo');
check_true(!array_key_exists('image_file_id_record', $v2state),
    'V2 state carries no raw image_file_id_record');
check_true(!array_key_exists('group_source', $v2state), 'V2 state drops unused group_source');
check_true(!array_key_exists('stock_status', $v2state), 'V2 state drops unused stock_status');
check(molavi_domain_product_state(['Image File ID' => 'Iabc123'])['has_photo'], false,
    'I-prefix undownloadable id is not a photo');
check(molavi_domain_product_state(['Image File ID' => 'Mabc123'])['has_photo'], true,
    'M-prefix downloadable id is a photo');
$v2empty = molavi_domain_product_state(['Product ID' => 'p2', 'Product Name' => 'کالا']);
check($v2empty['variant_group_id'], '', 'V2 state empty group id when sheet columns empty');
check($v2empty['price_mode'], '', 'V2 state empty price mode, never invented');
check($v2empty['has_photo'], false, 'V2 state has_photo false without a photo');


if ($failures) {
    echo 'FAIL ' . count($failures) . "/$count\n" . implode("\n", $failures) . "\n";
    exit(1);
}
echo "PASS $count checks\n";
