<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

function molavi_price_settings(): array
{
    $settings = [
        'min_margin' => 0.12,
        'min_profit' => 5000,
        'spread_low' => 0.10,
        'spread_high' => 0.60,
        'profit_share_low' => 0.70,
        'profit_share_high' => 0.35,
        'opening_share_low' => 0.20,
        'opening_share_high' => 0.25,
        'unlock_target' => 2000000,
        'household_unlock_fallback' => 5000000,
        'tuna_shell_units' => 24,
        'shop_unlock_multiplier' => 4,
        'household_discount_cap_ratio' => 0.50,
        'shop_discount_cap_ratio' => 1.00,
        'household_discount_threshold_units' => 1,
        'shop_discount_threshold_units' => 4,
    ];
    $given = get_option('molavi_price_settings');
    if (!is_array($given)) {
        add_option('molavi_price_settings', $settings, '', false);
        return $settings;
    }
    foreach ($settings as $field => $default) {
        if (!isset($given[$field]) || !is_numeric($given[$field])) {
            continue;
        }
        $settings[$field] = in_array($field, ['min_profit', 'unlock_target',
            'household_unlock_fallback', 'tuna_shell_units', 'shop_unlock_multiplier',
            'household_discount_threshold_units', 'shop_discount_threshold_units'], true)
            ? (int) $given[$field]
            : (float) $given[$field];
    }
    $stored = array_merge($given, $settings);
    if ($stored !== $given) {
        update_option('molavi_price_settings', $stored, false);
    }
    return $settings;
}

function molavi_discount_rules(): array
{
    $policy = get_option('molavi_discount_policy_v1', []);
    return ($policy['rules'] ?? []) + [
        'household_bp' => 4500,
        'shop_bp' => 7000,
        'household_target' => 5280000,
        'shop_target' => 21120000,
    ];
}

function molavi_public_opening_curve(array $curve): array
{
    return molavi_profile_curve($curve, ['household_cap_ratio' => molavi_discount_rules()['household_bp'] / 10000], 'household');
}

function molavi_buyer_type(): string
{
    if (!function_exists('WC') || !WC()->session) { return 'household'; }
    $type = (string) WC()->session->get('molavi_buyer_type', 'household');
    return in_array($type, ['household', 'shop'], true) ? $type : 'household';
}

function molavi_set_buyer_type(string $type): bool
{
    if (!in_array($type, ['household', 'shop'], true) || !function_exists('WC') || !WC()->session) {
        return false;
    }
    WC()->session->set('molavi_buyer_type', $type);
    return true;
}

function molavi_profile_value($product, string $metaKey, int $fallback, int $minimum = 1, int $maximum = 999): int
{
    if (!$product instanceof WC_Product) { return max($minimum, min($maximum, $fallback)); }
    $value = $product->get_meta($metaKey, true);
    if ($value === '' || !is_numeric($value)) { return max($minimum, min($maximum, $fallback)); }
    return max($minimum, min($maximum, (int) $value));
}

function molavi_message_pack_size(string $packaging, string $name): int
{
    $digits = array_combine(
        preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY),
        str_split('01234567890123456789')
    );
    $sources = array_map(static function (string $text) use ($digits): string {
        return trim((string) preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', strtr($text, $digits)));
    }, [$packaging, $name]);
    $patterns = [
        '/(?:کارتون|کارتن|باکس|شیرینگ|shell|شل(?![\x{0600}-\x{06FF}]))\s*[:：]?\s*([0-9]{1,3})(?![0-9.\/٬٫])(?=\s*(?:(?:عددی|عدد|تایی|بسته|ع)(?![\p{L}\p{N}_])|$|[،,؛]))/iu',
        '/(?<![0-9.\/٬٫])([0-9]{1,3})\s*(?:عددی|عدد|تایی|ع)(?![\p{L}\p{N}_])/u',
    ];
    foreach ($patterns as $pattern) {
        foreach ($sources as $text) {
            if (preg_match_all($pattern, $text, $matches)) {
                return (int) end($matches[1]);
            }
        }
    }
    return 0;
}

function molavi_resolve_pack_size(int $stored, int $minimum, string $packaging, string $name, bool $normalized): int
{
    $stored = $stored >= 1 && $stored <= 999 ? $stored : 0;
    if ($normalized) {
        return $stored;
    }
    // Older publishers sometimes copied the order minimum into the pack field.
    $fromMessage = molavi_message_pack_size($packaging, $name);
    return $fromMessage ?: ($stored !== $minimum ? $stored : 0);
}

function molavi_product_profile(WC_Product $product): array
{
    $legacyMin = (int) $product->get_meta('_molavi_min', true);
    $sourcePackSize = molavi_resolve_pack_size(
        (int) $product->get_meta('_molavi_pack_size', true),
        $legacyMin,
        (string) $product->get_meta('_molavi_packaging', true),
        $product->get_name(),
        (string) $product->get_meta('_molavi_pack_size_normalized', true) === '1'
    );
    $packSize = $sourcePackSize ?: max(1, min(999, $legacyMin));
    // Confirmed per-pack customer minimums/steps. The fallback keeps coverage for
    // pack sizes that do not have an explicit business-approved row yet.
    $orderUnitsByPack = [
        6 => ['household' => 1, 'shop' => 3],
        12 => ['household' => 3, 'shop' => 6],
        18 => ['household' => 4, 'shop' => 9],
        24 => ['household' => 4, 'shop' => 12],
        36 => ['household' => 8, 'shop' => 18],
        48 => ['household' => 12, 'shop' => 24],
    ];
    $defaultShopUnit = $orderUnitsByPack[$packSize]['shop'] ?? max(1, (int) ceil($packSize / 4));
    $defaultHouseholdUnit = $orderUnitsByPack[$packSize]['household']
        ?? max(1, (int) ceil($defaultShopUnit / 2));
    $shopUnit = molavi_profile_value($product, '_molavi_shop_order_unit', $defaultShopUnit);
    $householdUnit = molavi_profile_value($product, '_molavi_household_order_unit', $defaultHouseholdUnit);
    $orderUnitsDefaulted = $householdUnit > $shopUnit;
    if ($orderUnitsDefaulted) {
        $shopUnit = $defaultShopUnit;
        $householdUnit = $defaultHouseholdUnit;
    }
    $settings = molavi_price_settings();
    $rules = molavi_discount_rules();
    $householdThreshold = $product->get_meta('_molavi_household_discount_threshold_units', true);
    $shopThreshold = $product->get_meta('_molavi_shop_discount_threshold_units', true);
    return [
        'pack_size' => $sourcePackSize,
        'household_unit' => $householdUnit,
        'shop_unit' => $shopUnit,
        'order_units_defaulted' => $orderUnitsDefaulted,
        'household_threshold_units' => is_numeric($householdThreshold) && $householdThreshold !== ''
            ? max(1, min(100, (int) $householdThreshold)) : max(1, (int) $settings['household_discount_threshold_units']),
        'shop_threshold_units' => is_numeric($shopThreshold) && $shopThreshold !== ''
            ? max(1, min(100, (int) $shopThreshold)) : max(1, (int) $settings['shop_discount_threshold_units']),
        'household_cap_ratio' => $rules['household_bp'] / 10000,
        'shop_cap_ratio' => $rules['shop_bp'] / 10000,
    ];
}

function molavi_profile_order_unit($product, ?string $buyerType = null): int
{
    if (!$product instanceof WC_Product) { return 1; }
    $profile = molavi_product_profile($product);
    return ($buyerType ?: molavi_buyer_type()) === 'shop'
        ? $profile['shop_unit'] : $profile['household_unit'];
}

function molavi_profile_curve(array $curve, array $profile, string $buyerType): array
{
    if (empty($curve['discountable']) || (int) $curve['shelf'] <= 0) { return $curve; }
    $ratio = max(0.0, min(1.0, (float) ($profile[$buyerType . '_cap_ratio'] ?? 0)));
    $shelf = (int) $curve['shelf'];
    $spread = max(0, $shelf - (int) $curve['sale']);
    $discount = intdiv($spread * (int) round($ratio * 10000), 10000);
    $curve['floor'] = $shelf - $discount;
    $curve['ceiling'] = max($curve['floor'], min($shelf, (int) $curve['ceiling']));
    $curve['max'] = $discount / $shelf;
    $curve['discountable'] = $discount > 0;
    return $curve;
}

function molavi_unlock_targets(): array
{
    $rules = molavi_discount_rules();
    return [
        'household' => $rules['household_target'],
        'shop' => $rules['shop_target'],
        'shell_units' => 0,
        'shop_multiplier' => $rules['shop_target'] / $rules['household_target'],
        'anchor_unit_price' => 0,
        'anchor_name' => '',
        'anchor_product_id' => '',
        'anchor_count' => 0,
        'dynamic' => false,
    ];
}

function molavi_full_pack_size(array $row, int $quantity, string $buyerType): int
{
    $packSize = (int) ($row['pack_size'] ?? 0);
    if ($packSize < 2 || $quantity < $packSize || $quantity % $packSize !== 0 || empty($row['discountable'])) {
        return 0;
    }
    $curve = molavi_profile_curve($row, $row, $buyerType);
    return (int) $curve['shelf'] > (int) $curve['floor'] ? $packSize : 0;
}

function molavi_full_pack_sizes(array $map, array $qtys, string $buyerType): array
{
    $sizes = [];
    foreach ($qtys as $id => $quantity) {
        $size = molavi_full_pack_size($map[$id] ?? [], (int) $quantity, $buyerType);
        if ($size > 0) {
            $sizes[$id] = $size;
        }
    }
    return $sizes;
}

function molavi_eligible_reference_total(array $map, array $qtys, string $buyerType, array $fullPackSizes = []): int
{
    $total = 0;
    foreach ($qtys as $id => $quantity) {
        $row = $map[(string) $id] ?? null;
        $qty = max(0, (int) $quantity);
        if ($row && $qty > 0 && (float) ($row[$buyerType . '_max_discount'] ?? 0) > 0 && !isset($fullPackSizes[$id])) {
            $total += max(0, (int) ($row['shelf'] ?? 0)) * $qty;
        }
    }
    return $total;
}

function molavi_catalog_product_price(array $row, int $quantity, string $buyerType, ?float $cartProgress = null): array
{
    $unit = max(1, (int) ($row[$buyerType . '_unit'] ?? $row['min'] ?? 1));
    $thresholdUnits = max(1, (int) ($row[$buyerType . '_threshold_units'] ?? 1));
    $profiled = molavi_profile_curve($row, $row, $buyerType);
    $progress = $cartProgress === null
        ? min(1.0, max(0, $quantity) / ($unit * $thresholdUnits))
        : min(1.0, max(0.0, $cartProgress));
    if (molavi_full_pack_size($row, $quantity, $buyerType) > 0) {
        $progress = 1.0;
    }
    return [
        'price' => molavi_unit_price($profiled, $progress),
        'progress' => $progress,
        'order_unit' => $unit,
        'threshold_units' => $thresholdUnits,
        'threshold_quantity' => $unit * $thresholdUnits,
        'curve' => $profiled,
    ];
}

function molavi_round_down(float $value): int
{
    return (int) round($value, 8);
}

function molavi_round_half_up(float $value): int
{
    $nearest = round($value, 8);
    $whole = (int) $nearest;
    if ($nearest - $whole >= 0.5 - 1e-8) {
        return $whole + 1;
    }
    return $whole;
}

function molavi_band(int $cost, int $shelf, ?array $settings = null): array
{
    $blank = [
        'floor' => $shelf > 0 ? $shelf : 0,
        'ceiling' => $shelf > 0 ? $shelf : 0,
        'max' => 0.0,
        'discountable' => false,
    ];
    $settings = $settings ?? molavi_price_settings();
    if ($cost <= 0 || $shelf <= 0 || $shelf <= $cost) {
        return $blank;
    }
    $gap = $shelf - $cost;
    $spread = $gap / $shelf;
    $span = $settings['spread_high'] - $settings['spread_low'];
    $t = $span <= 0 ? 0.0 : max(0.0, min(1.0, ($spread - $settings['spread_low']) / $span));
    $openingShare = $settings['opening_share_low'] + ($settings['opening_share_high'] - $settings['opening_share_low']) * $t;
    $floor = $cost;
    $room = $gap;
    $openingToman = min($openingShare * $gap, (float) $room);
    $ceiling = molavi_round_down($shelf - $openingToman);
    if ($ceiling < $floor) {
        $ceiling = $floor;
    }
    if ($ceiling > $shelf) {
        $ceiling = $shelf;
    }
    return [
        'floor' => $floor,
        'ceiling' => $ceiling,
        'max' => ($shelf - $floor) / $shelf,
        'discountable' => ($shelf - $floor) > 0,
    ];
}

function molavi_curve_from_prices(int $regular, int $sale): array
{
    if ($sale > 0 && $regular > $sale) {
        $shelf = $regular;
        $cost = $sale;
    } else {
        $shelf = 0;
        $cost = $regular > 0 ? $regular : $sale;
    }
    $band = molavi_band($cost, $shelf);
    return [
        'shelf' => $shelf,
        'sale' => $cost,
        'floor' => $band['floor'],
        'ceiling' => $band['ceiling'],
        'max' => $band['max'],
        'discountable' => $band['discountable'],
    ];
}

function molavi_store_curve(WC_Product $product): array
{
    $storedShelf = $product->get_meta('_molavi_market_shelf_toman', true);
    $storedCost = $product->get_meta('_molavi_supplier_cost_toman', true);
    if ($storedShelf !== '' && $storedCost !== '') {
        $curve = molavi_curve_from_prices((int) $storedShelf, (int) $storedCost);
    } else {
        // Read earlier private cost fields before falling back to legacy Woo prices.
        $cost = (int) $product->get_meta('_molavi_cost');
        $shelf = $storedShelf !== '' ? (int) $storedShelf : (int) $product->get_regular_price();
        if ($cost > 0 && $shelf > 0) {
            $curve = molavi_curve_from_prices($shelf, $cost);
        } else {
            // Migrate products created before supplier cost was separated from
            // the public WooCommerce sale price.
            $curve = molavi_curve_from_prices((int) $product->get_regular_price(), (int) $product->get_sale_price());
        }
        update_post_meta($product->get_id(), '_molavi_market_shelf_toman', $curve['shelf']);
        update_post_meta($product->get_id(), '_molavi_supplier_cost_toman', $curve['sale']);
    }
    $id = $product->get_id();
    update_post_meta($id, '_molavi_shelf', $curve['shelf']);
    update_post_meta($id, '_molavi_sale', $curve['sale']);
    update_post_meta($id, '_molavi_floor', $curve['floor']);
    update_post_meta($id, '_molavi_ceiling', $curve['ceiling']);
    update_post_meta($id, '_molavi_max', (string) $curve['max']);
    update_post_meta($id, '_molavi_discountable', $curve['discountable'] ? '1' : '0');
    update_post_meta($id, '_molavi_curve', 'spread-v1');
    return $curve;
}

function molavi_curve(WC_Product $product): array
{
    if ((string) $product->get_meta('_molavi_curve') !== 'spread-v1') {
        return molavi_store_curve($product);
    }
    return [
        'shelf' => (int) $product->get_meta('_molavi_shelf'),
        'sale' => (int) $product->get_meta('_molavi_sale'),
        'floor' => (int) $product->get_meta('_molavi_floor'),
        'ceiling' => (int) $product->get_meta('_molavi_ceiling'),
        'max' => (float) $product->get_meta('_molavi_max'),
        'discountable' => (string) $product->get_meta('_molavi_discountable') === '1',
    ];
}

function molavi_unit_price(array $curve, float $progress): int
{
    $shelf = (int) $curve['shelf'];
    $sale = (int) $curve['sale'];
    if ($shelf <= 0) {
        return $sale;
    }
    $ceiling = (int) $curve['ceiling'];
    $floor = (int) $curve['floor'];
    $unit = molavi_round_half_up($ceiling + ($floor - $ceiling) * $progress);
    $low = min($floor, $ceiling);
    $high = min(max($floor, $ceiling, $low), $shelf);
    if ($unit < $low) {
        $unit = $low;
    }
    if ($unit > $high) {
        $unit = $high;
    }
    return $unit;
}

function molavi_catalog_map(): array
{
    $cacheKey = molavi_discount_catalog_key();
    $map = get_transient($cacheKey);
    $strict = function_exists('molavi_sale_offer_policy_active') && molavi_sale_offer_policy_active();
    if (is_array($map)) {
        $now = time();
        return $strict ? array_filter($map, static fn($row) => ($row['sale_offer_expires_at'] ?? 0) > $now) : $map;
    }
    $map = [];
    $catalogProducts = [];
    foreach (wc_get_products(['status' => 'publish', 'limit' => -1, 'return' => 'objects']) as $product) {
        // Variant parent is presentation only: its variations are the
        // priced lines, each on its own evidence (no inheritance).
        if ((string) $product->get_meta('_molavi_variant_group_key', true) !== ''
            && (string) $product->get_meta('_molavi_variant_label', true) === '') {
            foreach (molavi_variant_children($product) as $variation) {
                if ((string) $variation->get_meta('_molavi_catalog_state', true) === 'sell'
                    && $variation->get_status() === 'publish' && $variation->is_in_stock()) {
                    $catalogProducts[] = $variation;
                }
            }
            continue;
        }
        $catalogProducts[] = $product;
    }
    foreach ($catalogProducts as $product) {
        if ($strict && !molavi_sale_offer_woo_allowed($product)) continue;
        $curve = molavi_curve($product);
        $profile = molavi_product_profile($product);
        $householdCurve = molavi_profile_curve($curve, $profile, 'household');
        $shopCurve = molavi_profile_curve($curve, $profile, 'shop');
        $parentId = method_exists($product, 'get_parent_id') ? (int) $product->get_parent_id() : 0;
        $variantLabel = (string) $product->get_meta('_molavi_variant_label', true);
        $variantKind = (string) $product->get_meta('_molavi_variant_kind', true);
        $baseName = $parentId > 0 ? (string) get_post_meta($parentId, '_molavi_variant_base_name', true) : '';
        $lineName = $variantLabel !== ''
            ? trim(($baseName !== '' ? $baseName : $product->get_name())
                . ' ' . ($variantKind !== '' ? $variantKind . ' ' : '') . $variantLabel)
            : $product->get_name();
        $map[(string) $product->get_id()] = [
            'name' => $lineName,
            'parent_id' => $parentId,
            'variant_label' => $variantLabel,
            'variant_kind' => $variantKind,
            'base_name' => $baseName,
            // Keep the cached legacy minimum independent of the visitor session.
            // Profile-specific quantities use household_unit/shop_unit below.
            'min' => $profile['shop_unit'],
            'pack_size' => $profile['pack_size'],
            'household_unit' => $profile['household_unit'],
            'shop_unit' => $profile['shop_unit'],
            'household_threshold_units' => $profile['household_threshold_units'],
            'shop_threshold_units' => $profile['shop_threshold_units'],
            'household_cap_ratio' => $profile['household_cap_ratio'],
            'shop_cap_ratio' => $profile['shop_cap_ratio'],
            'household_max_discount' => (float) $householdCurve['max'],
            'shop_max_discount' => (float) $shopCurve['max'],
            'shelf' => $curve['shelf'],
            'sale' => $curve['sale'],
            'floor' => $curve['floor'],
            'ceiling' => $curve['ceiling'],
            'max' => $curve['max'],
            'discountable' => $curve['discountable'] ? 1 : 0,
            'sale_offer_expires_at' => $strict ? (int) $product->get_meta('_molavi_sale_offer_expires_at', true) : 0,
        ];
    }
    set_transient($cacheKey, $map, DAY_IN_SECONDS);
    return $map;
}

function molavi_discount_catalog_key(): string
{
    return 'molavi_catalog_v9_' . md5(serialize(molavi_discount_rules()));
}

function molavi_forget_catalog(): void
{
    delete_transient('molavi_catalog_v1');
    delete_transient('molavi_catalog_v2');
    delete_transient('molavi_catalog_v3');
    delete_transient('molavi_catalog_v4');
    delete_transient('molavi_catalog_v5');
    delete_transient('molavi_catalog_v6');
    delete_transient('molavi_catalog_v8_' . md5(serialize(molavi_discount_rules())));
    delete_transient(molavi_discount_catalog_key());
}

add_action('woocommerce_update_product', 'molavi_forget_catalog');
add_action('woocommerce_new_product', 'molavi_forget_catalog');
// Variations are the priced cart lines; a variation save must not leave
// a day-old catalog transient without them (quote/basket then skip the
// line even though WooCommerce holds it).
add_action('woocommerce_update_product_variation', 'molavi_forget_catalog');
add_action('woocommerce_new_product_variation', 'molavi_forget_catalog');
add_action('woocommerce_delete_product_variation', 'molavi_forget_catalog');
add_action('woocommerce_trash_product_variation', 'molavi_forget_catalog');
add_action('update_option_molavi_price_settings', 'molavi_forget_catalog');

function molavi_price_for_product(WC_Product $product, ?int $quantity = null, ?string $buyerType = null): array
{
    $type = $buyerType ?: molavi_buyer_type();
    $row = molavi_catalog_map()[(string) $product->get_id()] ?? null;
    if (!is_array($row)) {
        $row = array_merge(molavi_curve($product), molavi_product_profile($product));
        $row['min'] = molavi_profile_order_unit($product, $type);
    }
    return molavi_catalog_product_price($row,
        $quantity === null ? molavi_cart_qty($product->get_id()) : $quantity,
        $type, molavi_cart_progress($type));
}

/** Cart line identity: variation_id when present, else product_id. */
function molavi_cart_line_id(array $item): string
{
    $variationId = (int) ($item['variation_id'] ?? 0);
    return (string) ($variationId > 0 ? $variationId : (int) $item['product_id']);
}

function molavi_cart_quantities(WC_Cart $cart): array
{
    $qtys = [];
    foreach ($cart->get_cart() as $item) {
        $id = molavi_cart_line_id($item);
        $qtys[$id] = ($qtys[$id] ?? 0) + (int) $item['quantity'];
    }
    return $qtys;
}

function molavi_cart_progress(?string $buyerType = null): float
{
    if (!function_exists('WC') || !WC()->cart) {
        return 0.0;
    }
    $map = molavi_catalog_map();
    $qtys = molavi_cart_quantities(WC()->cart);
    $buyer = $buyerType ?: molavi_buyer_type();
    $targets = molavi_unlock_targets();
    $target = max(1, (int) $targets[$buyer]);
    return min(1.0, molavi_eligible_reference_total($map, $qtys, $buyer, molavi_full_pack_sizes($map, $qtys, $buyer)) / $target);
}

function molavi_cart_qty(int $productId): int
{
    if ($productId < 1 || !function_exists('WC') || !WC()->cart) {
        return 0;
    }
    $qty = 0;
    foreach (WC()->cart->get_cart() as $item) {
        // A variation id counts its own line; a parent id sums its
        // variant lines; a simple id counts its line.
        if ((int) molavi_cart_line_id($item) === $productId
            || (int) $item['product_id'] === $productId) {
            $qty += (int) $item['quantity'];
        }
    }
    return $qty;
}

function molavi_invalid_cart_lines(string $buyerType, array $map, array $qtys): array
{
    $invalid = [];
    foreach ($qtys as $id => $quantity) {
        $row = $map[(string) $id] ?? null;
        $qty = (int) $quantity;
        if (!$row || $qty < 1) { continue; }
        $step = max(1, (int) ($row[$buyerType . '_unit'] ?? 1));
        if ($qty >= $step && $qty % $step === 0) { continue; }
        $invalid[] = [
            'product_id' => (string) $id,
            'name' => (string) ($row['name'] ?? ''),
            'quantity' => $qty,
            'order_unit' => $step,
            'needed_quantity' => max($step, (int) ceil($qty / $step) * $step),
        ];
    }
    return $invalid;
}

function molavi_buyer_profile_suggestion(string $buyerType, array $map, array $qtys, array $targets): ?array
{
    if (!$qtys) { return null; }
    $householdValid = true;
    foreach ($qtys as $id => $quantity) {
        $row = $map[(string) $id] ?? null;
        $qty = (int) $quantity;
        if (!$row || $qty < 1) { continue; }
        $houseUnit = max(1, (int) ($row['household_unit'] ?? 1));
        if ($qty < $houseUnit || $qty % $houseUnit !== 0) { $householdValid = false; }
    }
    $eligible = molavi_eligible_reference_total($map, $qtys, $buyerType);
    if ($buyerType === 'household' && $eligible > (int) $targets['household']) {
        return ['buyer_type' => 'shop', 'reason' => 'cart_exceeds_household_threshold',
            'eligible_reference' => $eligible, 'target' => (int) $targets['shop']];
    }
    if ($buyerType === 'shop' && $eligible < (int) $targets['shop'] && $householdValid) {
        return ['buyer_type' => 'household', 'reason' => 'cart_below_shop_discount_threshold',
            'eligible_reference' => $eligible, 'target' => (int) $targets['household']];
    }
    return null;
}

function molavi_quote(): array
{
    $buyer = molavi_buyer_type();
    $units = [];
    $map = molavi_catalog_map();
    $qtys = function_exists('WC') && WC()->cart ? molavi_cart_quantities(WC()->cart) : [];
    $targets = molavi_unlock_targets();
    $fullPackSizes = molavi_full_pack_sizes($map, $qtys, $buyer);
    $eligibleReference = molavi_eligible_reference_total($map, $qtys, $buyer, $fullPackSizes);
    $target = max(1, (int) $targets[$buyer]);
    $cartProgress = min(1.0, $eligibleReference / $target);
    foreach ($map as $id => $row) {
        $price = molavi_catalog_product_price($row, (int) ($qtys[$id] ?? 0), $buyer, $cartProgress);
        $units[$id] = $price['price'];
    }
    $reference = 0;
    $subtotal = 0;
    $savings = 0;
    $fullPackSavings = 0;
    if (function_exists('WC') && WC()->cart) {
        foreach (WC()->cart->get_cart() as $item) {
            $id = molavi_cart_line_id($item);
            $qty = (int) $item['quantity'];
            if ($qty > 0) {
                $row = $map[$id] ?? null;
                if (!$row) {
                    continue;
                }
                $shelf = (int) $row['shelf'];
                $unit = (int) ($units[$id] ?? $row['sale']);
                $subtotal += $unit * $qty;
                if ($shelf > 0) {
                    $reference += $shelf * $qty;
                    $lineSavings = max(0, $shelf - $unit) * $qty;
                    $savings += $lineSavings;
                    if (isset($fullPackSizes[$id])) {
                        $fullPackSavings += $lineSavings;
                    }
                }
            }
        }
    }
    // Cart line rows travel with the quote: the basket drawer must
    // render every real cart line (variations included) even when the
    // page catalog never exposed that id.
    $lines = [];
    foreach ($qtys as $id => $quantity) {
        $row = $map[(string) $id] ?? null;
        $product = wc_get_product((int) $id);
        if (!$product instanceof WC_Product) {
            continue;
        }
        $imageId = (int) $product->get_image_id();
        if ($imageId <= 0 && (int) ($row['parent_id'] ?? 0) > 0) {
            $parent = wc_get_product((int) $row['parent_id']);
            $imageId = $parent instanceof WC_Product ? (int) $parent->get_image_id() : 0;
        }
        $image = $imageId > 0 && function_exists('wp_get_attachment_image_url')
            ? (string) wp_get_attachment_image_url($imageId, 'woocommerce_thumbnail') : '';
        $lines[(string) $id] = [
            'name' => (string) ($row['name'] ?? $product->get_name()),
            'image' => $image,
            'shelf' => (int) ($row['shelf'] ?? 0),
            'min' => max(1, (int) ($row[$buyer . '_unit'] ?? 1)),
            'household_unit' => max(1, (int) ($row['household_unit'] ?? 1)),
            'shop_unit' => max(1, (int) ($row['shop_unit'] ?? 1)),
            'parent_id' => (int) ($row['parent_id'] ?? 0),
            'variant_label' => (string) ($row['variant_label'] ?? ''),
            'variant_kind' => (string) ($row['variant_kind'] ?? ''),
            'parent_name' => (int) ($row['parent_id'] ?? 0) > 0 && ($pp = wc_get_product((int) $row['parent_id'])) instanceof WC_Product ? (string) $pp->get_name() : '',
            'parent_url' => (int) ($row['parent_id'] ?? 0) > 0 && ($pp = wc_get_product((int) $row['parent_id'])) instanceof WC_Product ? (string) $pp->get_permalink() : '',
        ];
    }
    $invalid = molavi_invalid_cart_lines($buyer, $map, $qtys);
    $suggestion = molavi_buyer_profile_suggestion($buyer, $map, $qtys, $targets);
    return [
        'progress' => $cartProgress,
        'unlock' => $target,
        'remaining' => max(0, $target - $eligibleReference),
        'buyer_type' => $buyer,
        'invalid_lines' => $invalid,
        'switch_suggestion' => $suggestion,
        'profiles' => array_map(static function ($row): array {
            return ['household_unit' => $row['household_unit'], 'shop_unit' => $row['shop_unit'],
                    'household_threshold_units' => $row['household_threshold_units'],
                    'shop_threshold_units' => $row['shop_threshold_units'],
                    'household_max_discount' => $row['household_max_discount'],
                    'shop_max_discount' => $row['shop_max_discount']];
        }, $map),
        'eligible_reference' => $eligibleReference,
        'full_pack_sizes' => (object) $fullPackSizes,
        'full_pack_savings' => $fullPackSavings,
        'household_unlock' => (int) $targets['household'],
        'shop_unlock' => (int) $targets['shop'],
        'tuna_shell_units' => (int) $targets['shell_units'],
        'shop_unlock_multiplier' => (int) $targets['shop_multiplier'],
        'tuna_anchor_unit_price' => (int) $targets['anchor_unit_price'],
        'tuna_anchor_name' => (string) $targets['anchor_name'],
        'tuna_anchor_product_id' => (string) $targets['anchor_product_id'],
        'threshold_dynamic' => (bool) $targets['dynamic'],
        'reference_total' => $reference,
        'subtotal' => $subtotal,
        'savings' => $savings,
        'savings_rate' => $reference > 0 ? $savings / $reference : 0.0,
        'count' => array_sum($qtys),
        'kinds' => count($qtys),
        'units' => $units,
        'qtys' => $qtys,
        'lines' => $lines === [] ? new stdClass() : $lines,
        'delivery' => function_exists('molavi_delivery_preview') ? molavi_delivery_preview($subtotal) : null,
    ];
}

function molavi_render_buyer_profile_selector(string $context = 'shop'): void
{
    $selected = molavi_buyer_type();
    $compact = $context !== 'shop';
    $label = $compact ? 'نوع خرید' : 'قیمت برای';
    $buyerHelp = '«خانوار» برای مصرف خانه و «فروشگاه» برای خرید مغازه است. هرکدام قیمت و گام سفارش خود را دارد. با تغییر نوع خرید، تعداد سبد حفظ می‌شود؛ اگر لازم باشد، دکمهٔ «اصلاح تعداد» نشان داده می‌شود.';
    ?>
    <?php if ($compact): ?>
    <details class="molavi-buyer-choice-disclosure" data-molavi-buyer-disclosure>
        <summary>
            <span><?php echo esc_html($label); ?></span>
            <strong data-molavi-buyer-current><?php echo $selected === 'shop' ? 'فروشگاه' : 'خانوار'; ?></strong>
            <span class="molavi-disclosure-action">تغییر</span>
        </summary>
    <?php endif; ?>
    <section class="molavi-buyer-choice<?php echo $compact ? ' molavi-buyer-choice-compact' : ''; ?>" data-molavi-buyer-choice aria-label="انتخاب نوع خریدار">
        <?php if ($compact): ?>
            <strong class="molavi-buyer-choice-title">انتخاب کنید</strong>
            <div class="molavi-buyer-choice-buttons" role="group" aria-label="نوع خریدار">
                <button type="button" data-molavi-buyer="household" aria-pressed="<?php echo $selected === 'household' ? 'true' : 'false'; ?>">خانوار</button>
                <button type="button" data-molavi-buyer="shop" aria-pressed="<?php echo $selected === 'shop' ? 'true' : 'false'; ?>">فروشگاه</button>
            </div>
            <details class="molavi-buyer-choice-details">
                <summary aria-label="توضیح نوع خرید">راهنمای نوع خرید</summary>
                <p class="molavi-buyer-choice-help" data-molavi-buyer-help><?php echo esc_html($buyerHelp); ?></p>
            </details>
            <div class="molavi-buyer-feedback" data-molavi-buyer-feedback role="status" aria-live="polite" hidden></div>
        <?php else: ?>
            <div class="molavi-buyer-expanded">
                <div class="molavi-buyer-copy">
                    <button class="molavi-toolbar-icon molavi-buyer-search-trigger" type="button" data-molavi-search-toggle aria-label="جست‌وجوی محصولات" aria-expanded="false" aria-controls="molavi-toolbar-search" title="جست‌وجو">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"></circle><path d="m16 16 4.5 4.5"></path></svg>
                    </button>
                    <span class="molavi-buyer-note" data-molavi-buyer-note>قیمت و گام سفارش <?php echo $selected === 'shop' ? 'فروشگاه' : 'خانوار'; ?> نمایش داده می‌شود.</span>
                </div>
                <div class="molavi-buyer-switch-group">
                    <div class="molavi-buyer-choice-buttons" role="group" aria-label="نوع خرید">
                        <button type="button" data-molavi-buyer="household" aria-pressed="<?php echo $selected === 'household' ? 'true' : 'false'; ?>">خانوار</button>
                        <button type="button" data-molavi-buyer="shop" aria-pressed="<?php echo $selected === 'shop' ? 'true' : 'false'; ?>">فروشگاه</button>
                    </div>
                    <button class="molavi-toolbar-icon molavi-buyer-help-trigger" type="button" data-molavi-open-panel="help" aria-label="راهنمای خرید" aria-haspopup="dialog" aria-expanded="false" aria-controls="molavi-help-panel" title="راهنمای خرید">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5m0-8h.01"></path></svg>
                    </button>
                </div>
                <div class="molavi-buyer-feedback" data-molavi-buyer-feedback role="status" aria-live="polite" hidden></div>
            </div>
        <?php endif; ?>
    </section>
    <?php if ($compact): ?>
    </details>
    <?php endif; ?>
    <?php
}

function molavi_normalize_order_quantity(int $quantity, int $step): int
{
    $step = max(1, min(999, $step));
    if ($quantity < 1) { return 0; }
    return min(999 - (999 % $step), max($step, (int) ceil($quantity / $step) * $step));
}

function molavi_render_buyer_step_validation_notice(): void
{
    $invalidLines = molavi_quote()['invalid_lines'] ?? [];
    if (!is_array($invalidLines) || $invalidLines === []) {
        return;
    }
    echo '<section class="molavi-step-update-notice" role="status"><strong>تعداد سبد تغییر نکرده است.</strong>';
    echo '<p>برای ادامه سفارش، کالاهای زیر را با گام خرید انتخاب‌شده هماهنگ کنید:</p><ul>';
    foreach ($invalidLines as $line) {
        if (!is_array($line)) {
            continue;
        }
        echo '<li><strong>' . esc_html((string) ($line['name'] ?? 'کالا')) . '</strong>: '
            . esc_html(molavi_digits((string) (int) ($line['quantity'] ?? 0))) . ' عدد فعلی؛ گام سفارش '
            . esc_html(molavi_digits((string) (int) ($line['order_unit'] ?? 1))) . ' عدد است؛ برای ادامه '
            . esc_html(molavi_digits((string) (int) ($line['needed_quantity'] ?? 0))) . ' عدد انتخاب کنید.</li>';
    }
    echo '</ul></section>';
}

function molavi_buyer_profile_ajax(): void
{
    check_ajax_referer('molavi-qty', 'nonce');
    $type = isset($_POST['buyer_type']) ? sanitize_key(wp_unslash((string) $_POST['buyer_type'])) : '';
    if (!molavi_set_buyer_type($type)) {
        wp_send_json_error(['message' => 'نوع خریدار معتبر نیست.'], 400);
    }
    if (WC()->cart instanceof WC_Cart) { WC()->cart->calculate_totals(); }
    wp_send_json_success(['quote' => molavi_quote()]);
}

function molavi_toman(int $amount): string
{
    return molavi_digits(number_format($amount, 0, '.', ',')) . ' تومان';
}

/** Was-price: strikethrough on the digits only; تومان stays unstruck/readable. */
function molavi_was_price_html(int $amount, bool $hidden = false): string
{
    return '<span class="molavi-was" title="' . esc_attr(molavi_toman($amount)) . '"'
        . ($hidden ? ' hidden' : '') . '><s class="molavi-was-digits">'
        . esc_html(molavi_digits(number_format($amount, 0, '.', ',')))
        . '</s> <span class="molavi-was-unit">تومان</span></span>';
}

function molavi_percent(float $rate): string
{
    $percent = round($rate * 100, 1);
    $text = abs($percent - round($percent)) < 0.00001
        ? (string) (int) round($percent)
        : number_format($percent, 1, '٫', '');
    return molavi_digits($text) . '٪';
}

add_action('woocommerce_before_calculate_totals', static function ($cart): void {
    if (is_admin() && !wp_doing_ajax()) {
        return;
    }
    if (!$cart instanceof WC_Cart) {
        return;
    }
    $map = molavi_catalog_map();
    $buyer = molavi_buyer_type();
    $qtys = molavi_cart_quantities($cart);
    $target = max(1, (int) molavi_unlock_targets()[$buyer]);
    $fullPackSizes = molavi_full_pack_sizes($map, $qtys, $buyer);
    $cartProgress = min(1.0, molavi_eligible_reference_total($map, $qtys, $buyer, $fullPackSizes) / $target);
    foreach ($cart->get_cart() as $item) {
        $product = $item['data'] ?? null;
        if (!$product instanceof WC_Product) {
            continue;
        }
        $row = $map[(string) $product->get_id()] ?? null;
        if ($row === null) {
            continue;
        }
        $quantity = (int) ($qtys[(string) $product->get_id()] ?? $item['quantity']);
        $calculated = molavi_catalog_product_price($row, $quantity, $buyer, $cartProgress);
        $product->set_price((string) $calculated['price']);
    }
}, 20);

function molavi_set_cart_qty(int $productId, int $qty): bool
{
    $product = wc_get_product($productId);
    if (!$product instanceof WC_Product) {
        return false;
    }
    // A retired old simple resolves to its migrated variation, so saved
    // lists and old links keep ordering the same variant.
    $migratedVariationId = (int) $product->get_meta('_molavi_migrated_variation_id', true);
    if ($migratedVariationId > 0) {
        $variation = wc_get_product($migratedVariationId);
        if ($variation instanceof WC_Product) {
            $product = $variation;
            $productId = $migratedVariationId;
        }
    }
    $qty = min(999, max(0, $qty));
    $cart = WC()->cart;
    $found = '';
    foreach ($cart->get_cart() as $key => $item) {
        if ((int) molavi_cart_line_id($item) === $product->get_id()) {
            $found = (string) $key;
            break;
        }
    }
    if ($qty < 1) {
        if ($found !== '') {
            $cart->remove_cart_item($found);
        }
        return true;
    }
    if (!$product->is_purchasable() || !$product->is_in_stock()) {
        return false;
    }
    if ($found !== '') {
        $cart->set_quantity($found, $qty, false);
        return molavi_cart_qty($product->get_id()) === $qty;
    }
    $parentId = method_exists($product, 'get_parent_id') ? (int) $product->get_parent_id() : 0;
    if ($parentId > 0) {
        // WooCommerce validates the passed variation array against
        // 'attribute_' . sanitize_title(parent attribute name), which
        // percent-encodes Persian kinds (طعم -> %d8%b7%d8%b9%d9%85),
        // while variation meta / get_variation_attributes() can carry
        // the raw Persian key. Sending only the raw key rolls back
        // with "طعم is a required field". Try every exact key form
        // the variation/parent actually carry, in order, until the
        // real cart holds the line.
        $candidates = molavi_variation_attribute_candidates($product, $parentId);
        $added = false;
        $attributes = $candidates[0] ?? [];
        foreach ($candidates as $candidate) {
            if (function_exists('wc_clear_notices')) {
                wc_clear_notices();
            }
            $added = $cart->add_to_cart($parentId, $qty, $product->get_id(), $candidate);
            if ($added && molavi_cart_qty($product->get_id()) === $qty) {
                $attributes = $candidate;
                break;
            }
            $added = false;
        }
        $ok = (bool) $added && molavi_cart_qty($product->get_id()) === $qty;
        if (!$ok) {
            error_log('[molavi-cart] variation_add_failed variation=' . $product->get_id()
                . ' parent=' . $parentId . ' qty=' . $qty
                . ' purchasable=' . ($product->is_purchasable() ? '1' : '0')
                . ' in_stock=' . ($product->is_in_stock() ? '1' : '0')
                . ' status=' . $product->get_status()
                . ' price=' . (string) $product->get_price()
                . ' candidates=' . json_encode($candidates, JSON_UNESCAPED_UNICODE)
                . ' notices=' . json_encode(molavi_cart_error_notices(), JSON_UNESCAPED_UNICODE));
        }
        return $ok;
    }
    if ((string) $product->get_meta('_molavi_variant_group_key', true) !== ''
        && (string) $product->get_meta('_molavi_variant_label', true) === '') {
        return false; // a parent is ordered through its variations
    }
    $added = $cart->add_to_cart($product->get_id(), $qty);
    return (bool) $added && molavi_cart_qty($product->get_id()) === $qty;
}

/**
 * Every attribute-array form WooCommerce might validate a variation
 * add against, most-exact first: stored variation postmeta keys,
 * get_variation_attributes(), variation attribute names raw +
 * sanitize_title() (percent-encoded Persian), parent attribute
 * definition names raw + sanitized, recorded kind raw + sanitized.
 * Values are the stored variation value / recorded label only.
 */
function molavi_variation_attribute_candidates($product, int $parentId): array
{
    $label = (string) $product->get_meta('_molavi_variant_label', true);
    $kind = (string) $product->get_meta('_molavi_variant_kind', true);
    $candidates = [];
    $push = static function (array $candidate) use (&$candidates): void {
        $candidate = array_filter($candidate, static fn($v): bool => (string) $v !== '');
        if ($candidate !== [] && !in_array($candidate, $candidates, true)) {
            $candidates[] = $candidate;
        }
    };
    $keyForms = static function (string $name): array {
        $forms = [$name];
        if (function_exists('sanitize_title')) {
            $forms[] = sanitize_title($name);
        }
        if (function_exists('wc_sanitize_taxonomy_name')) {
            $forms[] = wc_sanitize_taxonomy_name($name);
        }
        $forms[] = rawurlencode($name);
        return array_values(array_unique(array_filter($forms)));
    };
    if (function_exists('get_post_meta')) {
        $stored = [];
        foreach ((array) get_post_meta($product->get_id()) as $metaKey => $values) {
            if (strpos((string) $metaKey, 'attribute_') === 0) {
                $stored[(string) $metaKey] = is_array($values) ? (string) ($values[0] ?? '') : (string) $values;
            }
        }
        $push($stored);
    }
    if (method_exists($product, 'get_variation_attributes')) {
        $push((array) $product->get_variation_attributes());
    }
    if (method_exists($product, 'get_attributes')) {
        foreach ((array) $product->get_attributes() as $name => $value) {
            foreach ($keyForms((string) $name) as $form) {
                $push(['attribute_' . $form => (string) $value]);
            }
        }
    }
    $parent = wc_get_product($parentId);
    if ($parent instanceof WC_Product && method_exists($parent, 'get_attributes')) {
        foreach ((array) $parent->get_attributes() as $attribute) {
            $name = is_object($attribute) && method_exists($attribute, 'get_name')
                ? (string) $attribute->get_name() : (string) $attribute;
            foreach ($keyForms($name) as $form) {
                $push(['attribute_' . $form => $label]);
            }
        }
    }
    foreach ($keyForms($kind) as $form) {
        $push(['attribute_' . $form => $label]);
    }
    return $candidates;
}

/** Translate WooCommerce required-field notices shopper-side. */
function molavi_translate_cart_notice(string $text): string
{
    if (preg_match('/^(.+?) is a required field\.?$/u', trim($text), $m)) {
        return 'انتخاب ' . trim($m[1]) . ' لازم است.';
    }
    return $text;
}

/** WooCommerce error notices from the last cart operation, if any. */
function molavi_cart_error_notices(): array
{
    if (!function_exists('wc_get_notices')) {
        return [];
    }
    $notices = [];
    foreach ((array) wc_get_notices('error') as $notice) {
        $text = is_array($notice) ? (string) ($notice['notice'] ?? '') : (string) $notice;
        $text = trim(strip_tags($text));
        if ($text !== '') {
            $notices[] = molavi_translate_cart_notice($text);
        }
    }
    return $notices;
}

function molavi_ajax_qty(): void
{
    check_ajax_referer('molavi-qty', 'nonce');
    $cart = WC()->cart;
    if (!$cart instanceof WC_Cart) {
        wp_send_json_error(['message' => 'سبد در دسترس نیست.'], 500);
    }
    $items = [];
    $raw = isset($_POST['items']) ? wp_unslash((string) $_POST['items']) : '';
    if ($raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            foreach ($decoded as $id => $qty) {
                if (!is_numeric($id) || !is_numeric($qty)) {
                    continue;
                }
                $items[(int) $id] = (int) $qty;
                if (count($items) >= 40) {
                    break;
                }
            }
        }
    }
    if ($items === [] && is_numeric($_POST['product_id'] ?? null)) {
        $items[(int) $_POST['product_id']] = (int) ($_POST['qty'] ?? 0);
    }
    $changed = false;
    $failed = [];
    foreach ($items as $id => $qty) {
        if (molavi_set_cart_qty($id, $qty)) {
            $changed = true;
        } else {
            $failed[] = $id;
        }
    }
    if ($changed) {
        $cart->calculate_totals();
    }
    if ($failed !== []) {
        // Never fake success: a requested line that did not enter the
        // real cart is an error the shopper sees, with the true quote.
        $notices = molavi_cart_error_notices();
        wp_send_json_error([
            'message' => 'این کالا به سبد اضافه نشد؛ سبد فعلی بدون تغییر ماند.'
                . ($notices !== [] ? ' (' . implode('؛ ', $notices) . ')' : ''),
            'failed' => $failed,
            'quote' => molavi_quote(),
        ], 409);
    }
    ob_start();
    woocommerce_mini_cart();
    $mini = (string) ob_get_clean();
    $fragments = apply_filters('woocommerce_add_to_cart_fragments', [
        'div.widget_shopping_cart_content' => '<div class="widget_shopping_cart_content">' . $mini . '</div>',
    ]);
    wp_send_json_success([
        'quote' => molavi_quote(),
        'fragments' => $fragments,
        'cart_hash' => $cart->get_cart_hash(),
    ]);
}

add_action('wc_ajax_molavi_qty', 'molavi_ajax_qty');
add_action('wc_ajax_nopriv_molavi_qty', 'molavi_ajax_qty');
add_action('wc_ajax_molavi_buyer', 'molavi_buyer_profile_ajax');
add_action('wc_ajax_nopriv_molavi_buyer', 'molavi_buyer_profile_ajax');

add_action('woocommerce_before_cart', static function (): void {
    molavi_render_buyer_profile_selector('cart');
}, 5);
add_action('woocommerce_before_cart', 'molavi_render_buyer_step_validation_notice', 6);

add_action('woocommerce_check_cart_items', static function (): void {
    if (!function_exists('WC') || !WC()->cart) { return; }
    if (function_exists('molavi_sale_offer_policy_active') && molavi_sale_offer_policy_active()) {
        $expired = [];
        foreach (WC()->cart->get_cart() as $item) {
            $product = $item['data'] ?? null;
            if ($product instanceof WC_Product && !molavi_sale_offer_woo_allowed($product)) $expired[] = $product->get_name();
        }
        if ($expired) wc_add_notice('اعتبار قیمت این کالاها پایان یافته است. برای ادامه از سبد حذفشان کنید: ' . implode('، ', $expired), 'error');
    }
    $invalid = molavi_invalid_cart_lines(molavi_buyer_type(), molavi_catalog_map(), molavi_quote()['qtys']);
    if (!$invalid) { return; }
    $names = implode('، ', array_map(static fn($item): string =>
        $item['name'] . ' (' . molavi_digits((string) $item['quantity']) . '؛ لازم: ' . molavi_digits((string) $item['needed_quantity']) . ')', $invalid));
    wc_add_notice('تعداد این کالاها با واحد سفارش انتخاب‌شده هماهنگ نیست: ' . $names . '. تعداد را اصلاح کنید یا نوع خریدار را تغییر دهید.', 'error');
});

add_filter('woocommerce_update_cart_validation', static function (bool $passed, string $cartItemKey, array $values, int $quantity): bool {
    if ($quantity < 1) { return $passed; }
    $product = $values['data'] ?? null;
    $step = $product instanceof WC_Product ? molavi_product_min($product) : 1;
    if ($quantity % $step !== 0) {
        wc_add_notice('تعداد این کالا باید مضربی از واحد سفارش (' . molavi_digits((string) $step) . ') باشد.', 'error');
        return false;
    }
    return $passed;
}, 10, 4);
