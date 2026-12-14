<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Variant storefront (Mohammad, 2026-12-14): one supplier family with
 * several variants is ONE variable parent with one variation per admitted
 * variant, system-wide for every family and every future post.
 *
 * Grouping is deterministic and read-only with respect to the sheet: the
 * sheet Variant Group ID wins when present; otherwise the same derivation
 * the owner workbench display grouping uses (explicit kind marker at the
 * end of the name, a bare recorded variation_type the name ends with, or
 * a size family sharing channel + title with distinct volume/weight
 * labels). Nothing is written back to the sheet (backfill unapproved).
 * Mixed assortments (جور/میکس/ترکیبی) and unnamed counts («در ۶ طعم»)
 * never group; a family with a single distinct label never groups;
 * duplicate labels group with every duplicate row kept as its own
 * variation flagged تکراری — duplicates are never merged or hidden.
 * Ambiguous families (recorded base/kind disagreement inside one sheet
 * group) refuse to group and stay individual for owner review.
 *
 * Per-variant evidence is untouched: each variation carries its own
 * regular price, supplier cost, sale offer, expiry, pack/min, photo and
 * availability. No price is inherited between variants and none is
 * invented. An admitted-but-unsellable variant stays as a disabled
 * variation with its reason; a never-admitted variant is absent.
 */

/**
 * Product type across WooCommerce versions. Staging's WC_Product_Simple
 * has no get_type() (fatal in catalog identity snapshot, 2026-12-14), so
 * never call it unguarded: get_type() when present, else is_type() probes,
 * else the legacy public product_type property, else post type.
 */
function molavi_product_type($product): string
{
    if (!$product instanceof WC_Product) {
        return '';
    }
    if (method_exists($product, 'get_type')) {
        return (string) $product->get_type();
    }
    if (method_exists($product, 'is_type')) {
        foreach (['variation', 'variable', 'simple', 'grouped', 'external'] as $type) {
            if ($product->is_type($type)) {
                return $type;
            }
        }
    }
    if (isset($product->product_type) && (string) $product->product_type !== '') {
        return (string) $product->product_type;
    }
    return function_exists('get_post_type') && get_post_type($product->get_id()) === 'product_variation'
        ? 'variation' : 'simple';
}

function molavi_product_is_type($product, string $type): bool
{
    return molavi_product_type($product) === $type;
}

function molavi_variant_normalize(string $value): string
{
    $value = strtr($value, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', "\u{200c}" => ' ']);
    $value = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    return trim((string) preg_replace('/\s+/u', ' ', $value));
}

/**
 * Strip separator punctuation the JS mirror strips (/^[:：،,;]+|[:：،,;]+$/
 * for labels, /[\s:：،,;]+$/ for bases). Never trim() with a multibyte
 * charlist: trim() is byte-wise, and the bytes of ، (D8 8C) / ： (EF BC 9A)
 * strip the leading D8 byte of Persian words («انبه», «آبمیوه»), corrupting
 * UTF-8 so normalize() empties the base and grouping silently refuses.
 */
function molavi_variant_trim_separators(string $value, bool $bothEnds): string
{
    $pattern = $bothEnds ? '/^[:：،,;]+|[:：،,;]+$/u' : '/[\s:：،,;]+$/u';
    return trim((string) preg_replace($pattern, '', $value));
}

function molavi_variant_kind_normalize(string $kind): string
{
    $kind = trim($kind);
    return ['مزه' => 'طعم', 'تم' => 'طرح'][$kind] ?? $kind;
}

/**
 * Deterministic variant identity for one clean catalog row, or null when
 * the row carries no variant distinction. Mirrors variantIdentity() in
 * owner-dashboard.js so workbench and storefront group identically.
 */
function molavi_variant_identity(array $clean): ?array
{
    $supplier = molavi_variant_normalize((string) ($clean['channel'] ?? $clean['supplier'] ?? ''));
    $groupId = trim((string) ($clean['variant_group_id'] ?? ''));
    $label = trim((string) ($clean['variant_label'] ?? ''));
    if ($label === '') {
        $label = trim((string) ($clean['variation_type'] ?? ''));
    }
    if ($groupId !== '' && $label !== '') {
        // Channel is part of the key: the same sheet group id under two
        // suppliers is two families, never one parent.
        return [
            'key' => 'sheet:' . $supplier . '|' . $groupId,
            'base' => trim((string) ($clean['base_name'] ?? '')),
            'kind' => molavi_variant_kind_normalize((string) ($clean['variant_kind'] ?? '')),
            'label' => $label,
            'price_mode' => trim((string) ($clean['price_mode'] ?? '')),
            'derived' => false,
            'size' => false,
        ];
    }
    $name = trim((string) ($clean['name'] ?? ''));
    if ($name === '') {
        return null;
    }
    if (preg_match('/\s+(طعم|مزه|رنگ|مدل|نوع|طرح|تم)\s+([^\n]+?)\s*$/u', $name, $marker, PREG_OFFSET_CAPTURE)) {
        $markerLabel = trim((string) preg_replace('/\s+/u', ' ',
            molavi_variant_trim_separators($marker[2][0], true)));
        if ($markerLabel === '' || in_array($markerLabel, ['جور', 'میکس', 'ترکیبی'], true)
            || preg_match('/^(?:در\s*)?[0-9۰-۹]+\s*(?:طعم|مزه|رنگ|مدل|نوع|طرح|تم|سایز)(?=$|[^\w])/u', $markerLabel)) {
            return null;
        }
        $base = molavi_variant_trim_separators(substr($name, 0, $marker[0][1]), false);
        if ($base === '') {
            return null;
        }
        // Kind is not part of the derived key: bare-label rows (recorded
        // variation_type, no kind word in the name) are the same family.
        // Two recorded kinds under one base still refuse in grouping.
        return [
            'key' => 'derived:' . $supplier . '|' . molavi_variant_normalize($base),
            'base' => $base,
            'kind' => molavi_variant_kind_normalize($marker[1][0]),
            'label' => $markerLabel,
            'price_mode' => '',
            'derived' => true,
            'size' => false,
        ];
    }
    // Bare-label row («…(تیکه نارگیل) انبه» with variation_type=انبه, no
    // طعم word): the recorded variation_type is the label when the name
    // ends with it. A flavour LIST (contains ، or :) or a mixed/unnamed
    // label never derives.
    $bareLabel = trim((string) preg_replace('/\s+/u', ' ', (string) ($clean['variation_type'] ?? '')));
    if ($bareLabel !== '' && mb_strlen($bareLabel) <= 40
        && !preg_match('/[،,:：]/u', $bareLabel)
        && !in_array($bareLabel, ['جور', 'میکس', 'ترکیبی'], true)
        && !preg_match('/^(?:در\s*)?[0-9۰-۹]+\s*(?:طعم|مزه|رنگ|مدل|نوع|طرح|تم|سایز)(?=$|[^\w])/u', $bareLabel)) {
        $normalizedName = molavi_variant_normalize($name);
        $suffix = ' ' . molavi_variant_normalize($bareLabel);
        if (str_ends_with($normalizedName, $suffix)) {
            $words = preg_split('/\s+/u', str_replace("\u{200c}", ' ', $name)) ?: [];
            $base = molavi_variant_trim_separators(implode(' ', array_slice($words, 0,
                count($words) - count(preg_split('/\s+/u', $bareLabel) ?: []))), false);
            if ($base !== '') {
                return [
                    'key' => 'derived:' . $supplier . '|' . molavi_variant_normalize($base),
                    'base' => $base,
                    'kind' => '',
                    'label' => $bareLabel,
                    'price_mode' => '',
                    'derived' => true,
                    'size' => false,
                ];
            }
        }
    }
    if (preg_match('/(?:^|[^\w])(?:جور|میکس|ترکیبی)(?=$|[^\w])/u', $name)) {
        return null;
    }
    if (preg_match('/(?:در\s*)?[0-9۰-۹]+\s*(?:طعم|مزه|رنگ|طرح|تم)(?=$|[^\w])/u', $name)) {
        return null;
    }
    $sizeLabel = trim((string) ($clean['volume'] ?? ''));
    if ($sizeLabel === '') {
        $sizeLabel = trim((string) ($clean['weight'] ?? ''));
    }
    if ($sizeLabel !== '' && trim((string) ($clean['variation_type'] ?? '')) === '') {
        return [
            'key' => 'derived-size:' . $supplier . '|' . molavi_variant_normalize($name) . '|سایز',
            'base' => $name,
            'kind' => 'سایز',
            'label' => $sizeLabel,
            'price_mode' => '',
            'derived' => true,
            'size' => true,
        ];
    }
    return null;
}

/**
 * Group clean catalog rows into variant families.
 *
 * Returns ['by_row' => [rowIndex => ['group_key', 'identity', 'duplicate']],
 *          'groups' => [groupKey => ['members' => [rowIndex...], 'base',
 *          'kind', 'price_mode', 'derived', 'duplicate_labels']]].
 * A family needs at least two rows and two distinct labels; a sheet
 * group whose rows disagree on a recorded base or kind refuses (owner
 * review), it never merges on a guess.
 */
function molavi_variant_groups(array $cleanRows): array
{
    $candidates = [];
    foreach ($cleanRows as $index => $clean) {
        if (!empty($clean['keep_registered'])) {
            // Replacement protection: a row whose previous listing is
            // being kept for a pending replacement does not move into a
            // parent until the replacement resolves.
            continue;
        }
        $identity = molavi_variant_identity($clean);
        if ($identity === null) {
            continue;
        }
        $candidates[$identity['key']][] = ['index' => $index, 'identity' => $identity];
    }
    $byRow = [];
    $groups = [];
    foreach ($candidates as $key => $members) {
        if (count($members) < 2) {
            continue;
        }
        $labelCounts = [];
        foreach ($members as $member) {
            $label = molavi_variant_normalize($member['identity']['label']);
            $labelCounts[$label] = ($labelCounts[$label] ?? 0) + 1;
        }
        if (count($labelCounts) < 2) {
            continue; // one distinct label: no variant distinction
        }
        $bases = [];
        $kinds = [];
        foreach ($members as $member) {
            $base = molavi_variant_normalize($member['identity']['base']);
            if ($base !== '') {
                $bases[$base] = $member['identity']['base'];
            }
            $kind = molavi_variant_normalize($member['identity']['kind']);
            if ($kind !== '') {
                $kinds[$kind] = $member['identity']['kind'];
            }
        }
        if (count($bases) > 1 || count($kinds) > 1) {
            continue; // ambiguous recorded grouping: owner review
        }
        $base = $bases ? (string) reset($bases) : '';
        if ($base === '') {
            continue;
        }
        $kind = $kinds ? (string) reset($kinds) : 'نوع';
        $priceModes = array_values(array_unique(array_filter(array_map(
            static fn($m) => (string) $m['identity']['price_mode'], $members))));
        $priceMode = count($priceModes) === 1 ? $priceModes[0] : 'unknown';
        $duplicateLabels = [];
        foreach ($members as $member) {
            $label = molavi_variant_normalize($member['identity']['label']);
            $duplicate = ($labelCounts[$label] ?? 0) > 1;
            if ($duplicate) {
                $duplicateLabels[$member['identity']['label']] = true;
            }
            $byRow[$member['index']] = [
                'group_key' => $key,
                'identity' => $member['identity'],
                'duplicate' => $duplicate,
            ];
        }
        $groups[$key] = [
            'members' => array_map(static fn($m) => $m['index'], $members),
            'base' => $base,
            'kind' => $kind,
            'price_mode' => $priceMode,
            'derived' => (bool) $members[0]['identity']['derived'],
            'duplicate_labels' => array_keys($duplicateLabels),
        ];
    }
    return ['by_row' => $byRow, 'groups' => $groups];
}

/** Stable 12-hex parent SKU / group hash from the deterministic group key. */
function molavi_variant_group_hash(string $groupKey): string
{
    return substr(hash('sha256', 'variant-group|' . $groupKey), 0, 12);
}

function molavi_variant_is_parent($product): bool
{
    // Variations carry the group key too; a parent is the group-keyed
    // product with no variant label of its own, never a variation.
    return $product instanceof WC_Product
        && (string) $product->get_meta('_molavi_variant_group_key', true) !== ''
        && (string) $product->get_meta('_molavi_variant_label', true) === ''
        && !molavi_product_is_type($product, 'variation');
}

function molavi_variant_is_variation($product): bool
{
    return $product instanceof WC_Product
        && (molavi_product_is_type($product, 'variation')
            || (string) $product->get_meta('_molavi_variant_label', true) !== '');
}

/** Persian disabled-row reason; honest, never a price claim. */
function molavi_variant_reason_text(string $reason, string $kind = ''): string
{
    $noun = $kind !== '' ? $kind : 'نوع';
    return match ($reason) {
        'outofstock' => 'ناموجود',
        'no_image', 'dead_image', 'suspect_image' => 'عکس این ' . $noun . ' در حال بررسی است',
        'absent', 'removed' => 'فعلاً عرضه نمی‌شود',
        default => 'قیمت این ' . $noun . ' در حال بررسی است',
    };
}

/**
 * Sellable variations of a parent right now: catalog state sell, in
 * stock, usable picture, unexpired sale offer when the policy is active.
 * Each variation is judged on its own evidence only.
 */
function molavi_variant_sellable(WC_Product $parent): array
{
    $sellable = [];
    foreach (molavi_variant_children($parent) as $variation) {
        if (molavi_variant_variation_sellable($variation)) {
            $sellable[] = $variation;
        }
    }
    return $sellable;
}

function molavi_variant_variation_sellable(WC_Product $variation): bool
{
    if ((string) $variation->get_meta('_molavi_catalog_state', true) !== 'sell') {
        return false;
    }
    if ($variation->get_status() !== 'publish' || !$variation->is_in_stock()) {
        return false;
    }
    if (function_exists('molavi_sale_offer_woo_allowed')
        && !molavi_sale_offer_woo_allowed($variation)) {
        return false;
    }
    return true;
}

/** All variation children of a parent, admitted sellable or disabled. */
function molavi_variant_children(WC_Product $parent): array
{
    $children = [];
    foreach ((array) $parent->get_children() as $childId) {
        $child = wc_get_product((int) $childId);
        if ($child instanceof WC_Product) {
            $children[] = $child;
        }
    }
    return $children;
}

/**
 * Render the smart variant table shared by the archive card and the
 * product page: chips are rendered by the card; this renders one row
 * per admitted variation (label, per-row price only when prices differ,
 * qty stepper, in-cart badge, disabled reason) plus one add-to-cart for
 * every row with qty > 0. Sequential ordering: after adding, steppers
 * reset and badges show what is in the cart, so another variant (or
 * more of the same) can be added immediately.
 */
function molavi_render_variant_table(WC_Product $parent, array $quote, bool $expanded = false): void
{
    $kind = (string) $parent->get_meta('_molavi_variant_kind', true);
    if ($kind === '') {
        $kind = 'نوع';
    }
    $buyerType = molavi_buyer_type();
    $rows = [];
    $units = [];
    foreach (molavi_variant_children($parent) as $variation) {
        $sellable = molavi_variant_variation_sellable($variation);
        $unit = $sellable
            ? (int) ($quote['units'][(string) $variation->get_id()]
                ?? molavi_price_for_product($variation)['price'])
            : 0;
        if ($sellable) {
            $units[] = $unit;
        }
        $rows[] = ['variation' => $variation, 'sellable' => $sellable, 'unit' => $unit];
    }
    $pricesDiffer = count(array_unique($units)) > 1;
    ?>
    <div class="molavi-variant-table" data-molavi-variant-table data-parent="<?php echo esc_attr((string) $parent->get_id()); ?>"<?php echo $expanded ? '' : ' hidden'; ?>>
        <?php foreach ($rows as $row):
            $variation = $row['variation'];
            $variationId = $variation->get_id();
            $label = (string) $variation->get_meta('_molavi_variant_label', true);
            if ($label === '') {
                $label = $variation->get_name();
            }
            $duplicate = (string) $variation->get_meta('_molavi_variant_duplicate', true) === '1';
            $profile = molavi_product_profile($variation);
            $step = max(1, (int) $profile[$buyerType . '_unit']);
            $inCart = molavi_cart_qty($variationId);
            $reason = (string) $variation->get_meta('_molavi_variant_hold_reason', true);
            $imageId = (int) $variation->get_image_id();
            $imageUrl = $imageId > 0 && function_exists('wp_get_attachment_image_url')
                ? (string) wp_get_attachment_image_url($imageId, 'woocommerce_thumbnail') : '';
            ?>
            <div class="molavi-variant-row<?php echo $row['sellable'] ? '' : ' is-disabled'; ?>"
                 data-molavi-variant-row data-product="<?php echo esc_attr((string) $variationId); ?>"
                 data-parent="<?php echo esc_attr((string) $parent->get_id()); ?>"
                 data-label="<?php echo esc_attr($label); ?>"
                 data-step="<?php echo esc_attr((string) $step); ?>"
                 data-household-step="<?php echo esc_attr((string) $profile['household_unit']); ?>"
                 data-shop-step="<?php echo esc_attr((string) $profile['shop_unit']); ?>"
                 data-unit="<?php echo esc_attr((string) $row['unit']); ?>"
                 data-image="<?php echo esc_attr($imageUrl); ?>">
                <span class="molavi-variant-row-label"><?php echo esc_html($kind . ' ' . $label); ?><?php if ($duplicate): ?> <small class="molavi-variant-duplicate">تکراری</small><?php endif; ?></span>
                <?php if ($row['sellable'] && $pricesDiffer): ?>
                    <span class="molavi-variant-row-price" data-molavi-variant-price><?php echo esc_html(molavi_toman($row['unit'])); ?></span>
                <?php endif; ?>
                <?php if ($row['sellable']): ?>
                    <span class="molavi-variant-stepper">
                        <button type="button" data-molavi-variant-step="-1" aria-label="کم کردن <?php echo esc_attr($kind . ' ' . $label); ?>">−</button>
                        <input type="number" inputmode="numeric" min="0" max="999" step="<?php echo esc_attr((string) $step); ?>"
                               value="0" data-molavi-variant-qty aria-label="تعداد <?php echo esc_attr($kind . ' ' . $label); ?>">
                        <button type="button" data-molavi-variant-step="1" aria-label="افزودن <?php echo esc_attr($kind . ' ' . $label); ?>">+</button>
                    </span>
                    <span class="molavi-variant-line-total" data-molavi-variant-line-total hidden></span>
                <?php else: ?>
                    <span class="molavi-variant-reason"><?php echo esc_html(molavi_variant_reason_text($reason, $kind)); ?></span>
                <?php endif; ?>
                <span class="molavi-variant-incart" data-molavi-variant-incart<?php echo $inCart > 0 ? '' : ' hidden'; ?>>در سبد: <?php echo esc_html(molavi_digits((string) $inCart)); ?></span>
            </div>
        <?php endforeach; ?>
        <div class="molavi-variant-footer">
            <span class="molavi-variant-total" data-molavi-variant-total hidden></span>
            <button type="button" class="molavi-variant-add" data-molavi-variant-add disabled>افزودن به سبد</button>
        </div>
    </div>
    <?php
}

/** Chips: one-click variant switcher (photo/price swap, row highlight). */
function molavi_render_variant_chips(WC_Product $parent): void
{
    $kind = (string) $parent->get_meta('_molavi_variant_kind', true);
    if ($kind === '') {
        $kind = 'نوع';
    }
    echo '<div class="molavi-variant-chips" role="group" aria-label="انتخاب ' . esc_attr($kind) . '">';
    foreach (molavi_variant_children($parent) as $variation) {
        $label = (string) $variation->get_meta('_molavi_variant_label', true);
        if ($label === '') {
            $label = $variation->get_name();
        }
        $sellable = molavi_variant_variation_sellable($variation);
        $inCart = molavi_cart_qty($variation->get_id());
        echo '<button type="button" class="molavi-variant-chip' . ($sellable ? '' : ' is-disabled') . '"'
            . ' data-molavi-variant-chip data-variation="' . esc_attr((string) $variation->get_id()) . '"'
            . ' data-parent="' . esc_attr((string) $parent->get_id()) . '"'
            . ' aria-pressed="false"' . ($sellable ? '' : ' aria-disabled="true"') . '>'
            . esc_html($label)
            . '<span class="molavi-variant-chip-badge" data-molavi-variant-chip-badge'
            . ($inCart > 0 ? '' : ' hidden') . '>در سبد: ' . esc_html(molavi_digits((string) $inCart)) . '</span>'
            . '</button>';
    }
    echo '</div>';
}
