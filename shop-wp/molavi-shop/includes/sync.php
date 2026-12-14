<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/variants.php';

/**
 * The bot publishes the product sheet here after each batch.
 * The shop host cannot always reach the bot, so the bot uploads photo bytes.
 */
add_action('init', static function (): void {
    if (($_GET['molavi-sync'] ?? '') !== '1') {
        return;
    }
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
    if ($method === 'GET' && ($_GET['mode'] ?? '') === 'catalog_identity') {
        molavi_sync_require_authorized();
        if (!function_exists('wc_get_product')) {
            molavi_sync_reply(['ok' => false, 'error' => 'woocommerce'], 503);
        }
        molavi_sync_reply(['ok' => true, 'products' => molavi_catalog_identity_snapshot()]);
    }
    if ($method !== 'POST') {
        molavi_sync_reply(['ok' => false, 'error' => 'method'], 405);
    }
    // Authenticate from the header before reading the body: the token is
    // never accepted from the JSON payload (bodies get logged and stored
    // in places headers do not), and an unauthenticated caller cannot make
    // the host buffer and decode a large payload.
    molavi_sync_require_authorized();
    $raw = file_get_contents('php://input');
    $payload = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($payload)) {
        molavi_sync_reply(['ok' => false, 'error' => 'json'], 400);
    }
    unset($payload['token']);
    if (!class_exists('WC_Product_Simple')) {
        molavi_sync_reply(['ok' => false, 'error' => 'woocommerce'], 503);
    }
    if (($payload['mode'] ?? '') === 'images') {
        molavi_sync_reply(molavi_receive_images($payload));
    }
    molavi_sync_reply(molavi_apply_catalog($payload));
}, 20);

function molavi_sync_reply(array $body, int $status = 200): void
{
    status_header($status);
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    echo wp_json_encode($body);
    exit;
}

/**
 * Fail-closed sync authentication. The configured secret must be at least
 * 32 characters (the same floor the bridge-token callers enforce); a
 * shorter or missing secret disables the endpoint instead of accepting a
 * guessable token. The token is read from the X-Shop-Token header only.
 * Repeated failures from one address are throttled with a transient so
 * online guessing is rate-limited; a successful call clears the counter.
 */
function molavi_sync_require_authorized(): void
{
    $throttleKey = 'molavi_sync_auth_fail_' . hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $failures = get_transient($throttleKey);
    $count = is_array($failures) ? (int) ($failures['count'] ?? 0) : 0;
    $until = is_array($failures) ? (int) ($failures['until'] ?? 0) : 0;
    if ($count >= 20 && $until > time()) {
        molavi_sync_reply(['ok' => false, 'error' => 'rate_limited'], 429);
    }
    $secret = (string) (molavi_legacy_config()['notify_secret'] ?? '');
    $sent = (string) ($_SERVER['HTTP_X_SHOP_TOKEN'] ?? '');
    if (strlen($secret) < 32 || $sent === '' || !hash_equals($secret, $sent)) {
        $until = $until > time() ? $until : time() + 600;
        set_transient($throttleKey, ['count' => $count + 1, 'until' => $until], max(1, $until - time()));
        molavi_sync_reply(['ok' => false, 'error' => 'unauthorized'], 401);
    }
    if ($count > 0) {
        delete_transient($throttleKey);
    }
}

/** Return private identifiers for an authenticated reconciliation check. */
function molavi_catalog_identity_snapshot(bool $publishedOnly = false, bool $includeRegistered = false): array
{
    $ids = $publishedOnly || $includeRegistered ? wc_get_products(['status' => $publishedOnly ? 'publish' : ['publish','draft','pending','private'], 'limit' => -1, 'return' => 'ids'])
        : molavi_product_index()['managed'];
    if ($publishedOnly || $includeRegistered) {
        // Variations are listings too: a variant's registered woo id is
        // the variation, and its parent is a grouping post, not a listing.
        $variationIds = get_posts([
            'post_type' => 'product_variation',
            'post_status' => $publishedOnly ? ['publish'] : ['publish', 'draft', 'pending', 'private'],
            'posts_per_page' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC',
        ]);
        $ids = array_values(array_unique(array_merge(array_map('intval', (array) $ids),
            array_map('intval', (array) $variationIds))));
    }
    $products = [];
    foreach ($ids as $productId) {
        $product = wc_get_product((int) $productId);
        if (!$product instanceof WC_Product) {
            continue;
        }
        $identity = [
            'source_record_id' => (string) get_post_meta((int) $productId, '_molavi_supplier_offer_id', true),
            'source_id' => (string) get_post_meta((int) $productId, '_molavi_source_id', true),
            'sku' => (string) $product->get_sku(),
            'name' => (string) $product->get_name(),
            'supplier' => (string) get_post_meta((int) $productId, '_molavi_supplier', true),
            'catalog_state' => (string) get_post_meta((int) $productId, '_molavi_catalog_state', true),
            'published' => $product->get_status() === 'publish',
            'purchasable' => (bool) $product->is_purchasable(),
            'product_type' => (string) $product->get_type(),
            'parent_id' => method_exists($product, 'get_parent_id') ? (int) $product->get_parent_id() : 0,
            'variant_group_key' => (string) get_post_meta((int) $productId, '_molavi_variant_group_key', true),
            'variant_label' => (string) get_post_meta((int) $productId, '_molavi_variant_label', true),
        ];
        if ($publishedOnly || $includeRegistered) {
            $identity['woo_product_id'] = (int) $productId;
        }
        if ($includeRegistered) {
            $identity['active_offer_id'] = (string) $product->get_meta('_molavi_active_offer_id', true);
            $identity['source_post_url'] = (string) $product->get_meta('_molavi_source_post_url', true);
            $identity['category'] = (string) $product->get_meta('_molavi_category', true);
            $identity['regular_price'] = (int) $product->get_regular_price('edit');
            $identity['registered_at'] = $product->get_date_created()?->getTimestamp() ?? 0;
        }
        $products[] = $identity;
    }
    return $products;
}

// FIX no-picture gate (2026-11-27; owner rule 2026-11-26 ~23:24: a product
// with no picture cannot be released/published). Pure verdict on a sheet
// image id, mirroring autopilot admission Arm 8 exactly: an owner waiver
// excuses a MISSING image only — a dead or suspect file still blocks,
// waived or not. Pure decision on its inputs, so it is unit-testable
// without WordPress.
function molavi_image_gate_verdict(string $imageId, bool $waived, array $dead, array $suspects): string
{
    if ($imageId === '') {
        return $waived ? 'ok' : 'no_image';
    }
    if (isset($dead[$imageId])) {
        return 'dead_image';
    }
    if (isset($suspects[$imageId])) {
        return 'suspect_image';
    }
    return 'ok';
}

// Strict check: a usable picture is actually attached to this product
// right now (a local attachment the shopper can see).
function molavi_product_has_featured_image(int $productId): bool
{
    if ($productId <= 0) {
        return false;
    }
    $thumb = (int) get_post_thumbnail_id($productId);
    if ($thumb <= 0) {
        return false;
    }
    return !function_exists('wp_attachment_is_image') || wp_attachment_is_image($thumb);
}

// Publish-time image gate for one catalog row. Usable means the shopper
// would see a picture:
//   * a featured image is already attached — local bytes, so a dead
//     SOURCE file does not unseat it (cf. ID 53 سانی نس: dead source
//     file, working store image);
//   * the row carries a market photo, which upsert attaches as the
//     featured image in the same pass;
//   * slice 4: the row carries an imported photo matched to the same
//     supplier post (dead source file, bytes already in WP media),
//     which upsert likewise attaches in the same pass;
//   * the sheet image may still attach (present, not dead, not suspect);
//   * or the owner explicitly waived this product's missing picture
//     (waiver excuses a missing image only, never a dead/suspect one).
// Anything else is refused with a reason the card can show.
function molavi_product_image_gate(int $productId, array $clean, array $dead, array $suspects, array $waivers): array
{
    $sourceId = (string) ($clean['source_record_id'] ?? '');
    $waived = $sourceId !== '' && in_array($sourceId, $waivers, true);
    if (molavi_product_has_featured_image($productId)) {
        return ['usable' => true, 'reason' => ''];
    }
    if (!empty($clean['market_image_id'])) {
        return ['usable' => true, 'reason' => ''];
    }
    if (!empty($clean['imported_image_id'])) {
        return ['usable' => true, 'reason' => ''];
    }
    $verdict = molavi_image_gate_verdict((string) ($clean['image'] ?? ''), $waived, $dead, $suspects);
    if ($verdict !== 'ok') {
        return ['usable' => false, 'reason' => $verdict];
    }
    return ['usable' => true, 'reason' => ''];
}

/** Re-assert a parent's visibility from its variations' current state. */
function molavi_refresh_variant_parent(int $parentId): void
{
    $parent = wc_get_product($parentId);
    if (!$parent instanceof WC_Product) {
        return;
    }
    $sellable = molavi_variant_sellable($parent);
    $maxExpiry = 0;
    foreach ($sellable as $variation) {
        $maxExpiry = max($maxExpiry, (int) $variation->get_meta('_molavi_sale_offer_expires_at', true));
    }
    molavi_sync_variant_parent($parentId, count($sellable), $maxExpiry);
}

/**
 * Create a disabled variation copying an admitted old simple's last
 * admitted prices/meta byte-equal (migration never changes a price).
 */
function molavi_create_disabled_variation_from_simple(int $oldId, int $parentId, array $clean, array $identity, bool $duplicate, string $reason): int
{
    $old = wc_get_product($oldId);
    if (!$old instanceof WC_Product || !class_exists('WC_Product_Variation')) {
        return 0;
    }
    $kind = $identity['kind'] !== '' ? $identity['kind'] : 'نوع';
    $variation = new WC_Product_Variation();
    $variation->set_parent_id($parentId);
    $variation->set_name($clean['name'] !== '' ? $clean['name'] : $old->get_name());
    $variation->set_status('publish');
    $variation->set_catalog_visibility('visible');
    $variation->set_stock_status('outofstock');
    $variation->set_regular_price((string) $old->get_regular_price('edit'));
    $variation->set_sale_price((string) $old->get_sale_price('edit'));
    $variation->set_short_description('');
    if ((int) $old->get_image_id() > 0) {
        $variation->set_image_id((int) $old->get_image_id());
    }
    $variation->set_attributes([$kind => $identity['label']]);
    foreach (['_molavi_market_shelf_toman', '_molavi_supplier_cost_toman', '_molavi_pack_size',
        '_molavi_pack_size_normalized', '_molavi_source_post_url', '_molavi_supplier_offer_id',
        '_molavi_supplier_price_state', '_molavi_supplier_price_verified_at', '_molavi_active_offer_id',
        '_molavi_owner_market_image_id', '_molavi_imported_image_id', '_molavi_image_id'] as $metaKey) {
        $value = get_post_meta($oldId, $metaKey, true);
        if ($value !== '' && $value !== null) {
            $variation->update_meta_data($metaKey, $value);
        }
    }
    $variation->update_meta_data('_molavi_supplier_availability', $clean['supplier_availability']);
    $variation->update_meta_data('_molavi_catalog_state', 'hold');
    $variation->update_meta_data('_molavi_variant_label', $identity['label']);
    $variation->update_meta_data('_molavi_variant_kind', $kind);
    $variation->update_meta_data('_molavi_variant_group_key', $identity['key']);
    $variation->update_meta_data('_molavi_variant_duplicate', $duplicate ? '1' : '0');
    $variation->update_meta_data('_molavi_variant_hold_reason', $reason);
    $variation->update_meta_data('_molavi_sale_offer_expires_at', 0);
    if ($variation->get_sku() === '') {
        try {
            $variation->set_sku($clean['id']);
        } catch (Throwable $e) {
            // SKU transfer from the old simple happens before this call.
        }
    }
    $variation->save();
    $id = (int) $variation->get_id();
    if ($id <= 0) {
        return 0;
    }
    molavi_catalog_write_post_meta($id, $clean);
    update_post_meta($id, '_molavi_variant_label', $identity['label']);
    update_post_meta($id, '_molavi_variant_kind', $kind);
    update_post_meta($id, '_molavi_variant_group_key', $identity['key']);
    update_post_meta($id, '_molavi_variant_duplicate', $duplicate ? '1' : '0');
    update_post_meta($id, '_molavi_variant_hold_reason', $reason);
    update_post_meta($id, '_molavi_catalog_state', 'hold');
    update_post_meta($id, '_molavi_sale_offer_expires_at', 0);
    return $id;
}

/** Free the catalog SKU from an old simple so its variation can carry it. */
function molavi_transfer_variant_sku(int $oldId, string $sku): void
{
    $old = wc_get_product($oldId);
    if (!$old instanceof WC_Product || (string) $old->get_sku() !== $sku) {
        return;
    }
    try {
        $old->set_sku($sku . '-legacy-' . $oldId);
        $old->save();
    } catch (Throwable $e) {
        error_log('[molavi-sync] variant_sku_transfer_failed old=' . $oldId);
    }
}

/**
 * Attachment proven to BE the shared supplier-post photo file, or 0.
 * Only the imported/shared registry proves it: the row's imported
 * photo (matched exactly to its post), a matched product whose
 * featured image is registered as that file's bytes
 * (_molavi_image_id === file, not the owner market photo), or a
 * matched product whose featured image is its registered imported
 * photo. A sibling's market/owner photo or a bare existing featured
 * image proves nothing about the shared file and settles only its
 * own variant (per-variant gate), never its siblings.
 */
function molavi_proven_shared_image_id(array $clean, int $matchedId): int
{
    $file = (string) ($clean['image'] ?? '');
    if ($file === '') {
        return 0;
    }
    if (!empty($clean['imported_image_id'])) {
        return (int) $clean['imported_image_id'];
    }
    if ($matchedId <= 0 || !molavi_product_has_featured_image($matchedId)) {
        return 0;
    }
    $thumb = (int) get_post_thumbnail_id($matchedId);
    if ($thumb <= 0) {
        return 0;
    }
    if ((int) get_post_meta($matchedId, '_molavi_imported_image_id', true) === $thumb) {
        return $thumb;
    }
    if ((string) get_post_meta($matchedId, '_molavi_image_id', true) === $file
        && (int) get_post_meta($matchedId, '_molavi_owner_market_image_id', true) !== $thumb) {
        return $thumb;
    }
    return 0;
}

/**
 * Proven shared-photo claim recorded on a parent: file + attachment,
 * trusted only while the parent's featured image IS that attachment.
 * A bare _molavi_variant_shared_image_file (e.g. recorded from a
 * sibling's market photo by an older build) proves nothing.
 */
function molavi_variant_shared_image_proof(int $parentId): array
{
    if ($parentId <= 0) {
        return ['file' => '', 'image_id' => 0];
    }
    $file = (string) get_post_meta($parentId, '_molavi_variant_shared_image_file', true);
    $imageId = (int) get_post_meta($parentId, '_molavi_variant_shared_image_id', true);
    if ($file === '' || $imageId <= 0
        || (int) get_post_thumbnail_id($parentId) !== $imageId
        || !molavi_product_has_featured_image($parentId)) {
        return ['file' => '', 'image_id' => 0];
    }
    return ['file' => $file, 'image_id' => $imageId];
}

/** Hide an old simple after migration; kept for orders, never deleted. */
function molavi_retire_migrated_simple(int $oldId, int $variationId, int $parentId, array $receipt): void
{
    $old = wc_get_product($oldId);
    if (!$old instanceof WC_Product) {
        return;
    }
    $old->set_status('draft');
    $old->set_catalog_visibility('hidden');
    $old->set_stock_status('outofstock');
    $old->update_meta_data('_molavi_catalog_state', 'migrated_variant');
    $old->update_meta_data('_molavi_migrated_variation_id', $variationId);
    $old->update_meta_data('_molavi_migrated_parent_id', $parentId);
    $old->save();
    update_post_meta($oldId, '_molavi_catalog_state', 'migrated_variant');
    update_post_meta($oldId, '_molavi_migrated_variation_id', $variationId);
    update_post_meta($oldId, '_molavi_migrated_parent_id', $parentId);
    update_post_meta($variationId, '_molavi_legacy_woo_id', $oldId);
    // Receipts append, never overwrite: a multi-flavour migration
    // retires several simples under one parent and every receipt
    // (with its old/variation price pair) must survive. The list
    // lives on the parent; each variation also carries its own.
    // A legacy singular receipt is preserved into the list first.
    $encode = static fn($v) => function_exists('wp_json_encode')
        ? wp_json_encode($v) : json_encode($v);
    $receipts = json_decode((string) get_post_meta(
        $parentId, '_molavi_variant_migration_receipts', true), true);
    $receipts = is_array($receipts) ? array_values(array_filter($receipts, 'is_array')) : [];
    $legacy = json_decode((string) get_post_meta(
        $parentId, '_molavi_variant_migration_receipt', true), true);
    $known = [];
    foreach ($receipts as $knownReceipt) {
        $known[(int) ($knownReceipt['old_simple_id'] ?? 0) . ':'
            . (int) ($knownReceipt['variation_id'] ?? 0)] = true;
    }
    if (is_array($legacy) && $legacy !== []
        && !isset($known[(int) ($legacy['old_simple_id'] ?? 0) . ':'
            . (int) ($legacy['variation_id'] ?? 0)])) {
        array_unshift($receipts, $legacy);
        $known[(int) ($legacy['old_simple_id'] ?? 0) . ':'
            . (int) ($legacy['variation_id'] ?? 0)] = true;
    }
    if (!isset($known[$oldId . ':' . $variationId])) {
        $receipts[] = $receipt;
    }
    update_post_meta($parentId, '_molavi_variant_migration_receipts', $encode($receipts));
    delete_post_meta($parentId, '_molavi_variant_migration_receipt');
    update_post_meta($variationId, '_molavi_variant_migration_receipt', $encode($receipt));
}

/**
 * Project one variant family: variable parent + one variation per
 * admitted variant. Sellable variants publish on their own evidence;
 * admitted-but-unsellable variants are retained disabled with a reason;
 * never-admitted variants are absent. Old simples for grouped rows are
 * retired draft+hidden (kept for orders) with a migration receipt;
 * variation prices come from the row evidence, never from a sibling.
 *
 * $members: rowIndex => ['clean', 'identity', 'duplicate', 'matched_id',
 * 'matched_type' (variation|simple|other|none), 'sellable', 'reason',
 * 'gate_reason', 'shared_image_id']
 * $ctx carries the apply_catalog counters/queues by reference.
 */
function molavi_apply_variant_group(string $groupKey, array $group, array $members, int $existingParentId, array &$ctx): array
{
    $report = [
        'group_key' => $groupKey,
        'base' => $group['base'],
        'kind' => $group['kind'],
        'price_mode' => $group['price_mode'],
        'derived' => $group['derived'],
        'duplicate_labels' => $group['duplicate_labels'],
        'parent_id' => $existingParentId,
        'sellable' => 0,
        'variations' => 0,
        'disabled' => [],
        'absent' => [],
        'migrated_simples' => [],
        'migration_receipts' => [],
    ];
    $sellableMembers = array_filter($members, static fn($m) => !empty($m['sellable']));
    $representative = $sellableMembers
        ? reset($sellableMembers)['clean'] : reset($members)['clean'];
    $labels = [];
    foreach ($members as $member) {
        if (!empty($member['sellable']) || $member['matched_type'] !== 'none') {
            $labels[] = $member['identity']['label'];
        }
    }
    $maxExpiry = 0;
    foreach ($sellableMembers as $member) {
        $maxExpiry = max($maxExpiry, (int) ($member['clean']['sale_offer_expires_at'] ?? 0));
    }
    $parentImageId = 0;
    $parentSharedFile = '';
    $parentSharedImageId = 0;
    // A proven shared post photo wins the parent slot and is the
    // only photo ever recorded as shared. A sibling's market/owner
    // photo or existing featured image may be shown on the parent
    // for display, but settles only its own variant and is never
    // recorded as _molavi_variant_shared_image_file.
    foreach ($members as $member) {
        $shared = (int) ($member['shared_image_id'] ?? 0);
        if ($shared > 0 && (string) $member['clean']['image'] !== '') {
            $parentImageId = $shared;
            $parentSharedImageId = $shared;
            $parentSharedFile = (string) $member['clean']['image'];
            break;
        }
    }
    if ($parentImageId <= 0) {
        foreach ($members as $member) {
            $candidate = (int) ($member['clean']['market_image_id'] ?? 0)
                ?: (int) ($member['clean']['imported_image_id'] ?? 0);
            if ($candidate > 0) {
                $parentImageId = $candidate;
                break;
            }
            if ($member['matched_id'] > 0 && molavi_product_has_featured_image($member['matched_id'])) {
                $parentImageId = (int) get_post_thumbnail_id($member['matched_id']);
                break;
            }
        }
    }
    if ($existingParentId > 0 && $parentImageId <= 0
        && molavi_product_has_featured_image($existingParentId)) {
        $parentImageId = (int) get_post_thumbnail_id($existingParentId);
    }
    $parentId = molavi_upsert_variant_parent($existingParentId, $groupKey, $group,
        $representative, $labels, count($sellableMembers), $maxExpiry, $parentImageId);
    if ($parentId <= 0) {
        return ['ok' => false, 'error' => 'variant_parent_write_failed', 'report' => $report];
    }
    $report['parent_id'] = $parentId;
    if ($parentSharedImageId > 0 && $parentSharedFile !== ''
        && $parentImageId === $parentSharedImageId) {
        // Proven shared post photo: settles only variants carrying
        // this same post photo file, and only while it stays the
        // parent's featured image (proof carries the attachment id).
        update_post_meta($parentId, '_molavi_variant_shared_image_file', $parentSharedFile);
        update_post_meta($parentId, '_molavi_variant_shared_image_id', $parentSharedImageId);
    } else {
        // No proven shared photo this pass: clear any stale claim so
        // it cannot settle a sibling at read time.
        delete_post_meta($parentId, '_molavi_variant_shared_image_file');
        delete_post_meta($parentId, '_molavi_variant_shared_image_id');
    }
    $ctx['present'][$parentId] = true;
    $ctx['index']['managed'][$parentId] = $parentId;
    $ctx['index']['group'][$groupKey] = [$parentId];
    if ($existingParentId <= 0) {
        $ctx['created']++;
    }
    $ctx['catalogChanged'] = true;

    foreach ($members as $member) {
        $clean = $member['clean'];
        $identity = $member['identity'];
        $duplicate = !empty($member['duplicate']);
        $matchedId = (int) $member['matched_id'];
        $variationId = 0;
        if (!empty($member['sellable'])) {
            $existingVariationId = $member['matched_type'] === 'variation' ? $matchedId : 0;
            if ($member['matched_type'] === 'simple' && $matchedId > 0) {
                molavi_transfer_variant_sku($matchedId, $clean['id']);
            }
            $rowChanged = true;
            $variationId = molavi_upsert_variation($existingVariationId, $parentId,
                $clean, $identity, $duplicate, $rowChanged);
            if ($variationId <= 0) {
                return ['ok' => false, 'error' => 'variant_write_failed', 'report' => $report];
            }
            // Shared post photo settles the group: attach the shared
            // attachment when this variation has no picture of its own.
            $sharedImageId = (int) ($member['shared_image_id'] ?? 0);
            if ($sharedImageId > 0
                && empty($clean['market_image_id']) && empty($clean['imported_image_id'])) {
                if (!molavi_product_has_featured_image($variationId)
                    && function_exists('set_post_thumbnail')) {
                    set_post_thumbnail($variationId, $sharedImageId);
                }
                if ((int) get_post_thumbnail_id($variationId) === $sharedImageId
                    && $clean['image'] !== '') {
                    update_post_meta($variationId, '_molavi_image_id', $clean['image']);
                    update_post_meta($variationId, '_molavi_variant_shared_image_id', $sharedImageId);
                }
            }
            $report['sellable']++;
            $ctx['publishedIds'][] = $variationId;
            if ($existingVariationId <= 0) {
                $ctx['created']++;
            } elseif ($rowChanged) {
                $ctx['updated']++;
            } else {
                $ctx['unchanged']++;
            }
            if (!(int) get_post_meta($variationId, '_molavi_owner_market_image_id', true)
                && $clean['image'] !== '' && !isset($ctx['deadImages'][$clean['image']])
                && (string) get_post_meta($variationId, '_molavi_image_id', true) !== $clean['image']) {
                $ctx['queue'][] = ['product' => $variationId, 'file' => $clean['image']];
            }
        } elseif ($member['matched_type'] === 'variation' && $matchedId > 0) {
            // Admitted but currently unsellable: retained disabled.
            $variationId = $matchedId;
            molavi_disable_variation($variationId, $clean, (string) $member['reason']);
            $report['disabled'][] = [
                'variation_id' => $variationId,
                'source_record_id' => $clean['source_record_id'],
                'label' => $identity['label'],
                'reason' => (string) $member['reason'],
            ];
            $ctx['updated']++;
            if (($member['gate_reason'] ?? '') === 'suspect_image' && $clean['image'] !== ''
                && (string) get_post_meta($variationId, '_molavi_image_id', true) !== $clean['image']) {
                $ctx['queue'][] = ['product' => $variationId, 'file' => $clean['image']];
            }
        } elseif ($member['matched_type'] === 'simple' && $matchedId > 0) {
            // Admitted as a simple, now unsellable: migrate to a disabled
            // variation carrying the last admitted prices byte-equal.
            molavi_transfer_variant_sku($matchedId, $clean['id']);
            $variationId = molavi_create_disabled_variation_from_simple(
                $matchedId, $parentId, $clean, $identity, $duplicate, (string) $member['reason']);
            if ($variationId <= 0) {
                return ['ok' => false, 'error' => 'variant_write_failed', 'report' => $report];
            }
            $report['disabled'][] = [
                'variation_id' => $variationId,
                'source_record_id' => $clean['source_record_id'],
                'label' => $identity['label'],
                'reason' => (string) $member['reason'],
            ];
            $ctx['created']++;
        } else {
            // Never admitted and not sellable: absent from the selector.
            $report['absent'][] = [
                'source_record_id' => $clean['source_record_id'],
                'label' => $identity['label'],
                'reason' => (string) $member['reason'],
            ];
            if (($member['gate_reason'] ?? '') !== '') {
                $ctx['imageBlocked'][] = ['product' => 0,
                    'source_record_id' => $clean['source_record_id'],
                    'reason' => (string) $member['gate_reason']];
            }
            continue;
        }
        $report['variations']++;
        $ctx['present'][$variationId] = true;
        molavi_index_add($ctx['index'], $clean, $variationId);
        if ($member['matched_type'] === 'simple' && $matchedId > 0 && $matchedId !== $variationId) {
            $old = wc_get_product($matchedId);
            $variation = wc_get_product($variationId);
            $receipt = [
                'group_key' => $groupKey,
                'parent_id' => $parentId,
                'old_simple_id' => $matchedId,
                'variation_id' => $variationId,
                'source_record_id' => $clean['source_record_id'],
                'label' => $identity['label'],
                'old_regular_price' => $old instanceof WC_Product ? (string) $old->get_regular_price('edit') : '',
                'old_sale_price' => $old instanceof WC_Product ? (string) $old->get_sale_price('edit') : '',
                'variation_regular_price' => $variation instanceof WC_Product ? (string) $variation->get_regular_price('edit') : '',
                'variation_sale_price' => $variation instanceof WC_Product ? (string) $variation->get_sale_price('edit') : '',
                'migrated_at' => time(),
            ];
            molavi_retire_migrated_simple($matchedId, $variationId, $parentId, $receipt);
            $report['migrated_simples'][] = $matchedId;
            $report['migration_receipts'][] = $receipt;
            $ctx['present'][$matchedId] = true;
            $ctx['hidden']++;
        }
    }
    // Parent image from a sellable variation when none was known upfront.
    if ($parentImageId <= 0) {
        foreach ($ctx['publishedIds'] as $publishedId) {
            if (molavi_product_has_featured_image((int) $publishedId)) {
                $parentImageId = (int) get_post_thumbnail_id((int) $publishedId);
                break;
            }
        }
        if ($parentImageId > 0) {
            molavi_upsert_variant_parent($parentId, $groupKey, $group, $representative,
                $labels, $report['sellable'], $maxExpiry, $parentImageId);
        }
    }
    molavi_sync_variant_parent($parentId, $report['sellable'], $maxExpiry);
    return ['ok' => true, 'report' => $report];
}

function molavi_apply_catalog(array $payload, bool $native = false): array
{
    $rows = $payload['products'] ?? null;
    if (!is_array($rows)) {
        return ['ok' => false, 'error' => 'products'];
    }
    if (count($rows) > 400) {
        return ['ok' => false, 'error' => 'too many products'];
    }

    // Validate the complete snapshot before changing settings or product rows.
    // A malformed row must never turn an incomplete payload into deletions.
    $cleanRows = [];
    $seenIds = [];
    $seenRecordIds = [];
    foreach ($rows as $index => $row) {
        if (!is_array($row)) {
            return ['ok' => false, 'error' => 'invalid product', 'row' => (int) $index];
        }
        $clean = molavi_clean_product($row);
        if ($clean === null) {
            return ['ok' => false, 'error' => 'invalid product', 'row' => (int) $index];
        }
        if (isset($seenIds[$clean['id']])) {
            return ['ok' => false, 'error' => 'duplicate product id', 'row' => (int) $index];
        }
        $seenIds[$clean['id']] = true;
        if ($clean['source_record_id'] !== '') {
            if (isset($seenRecordIds[$clean['source_record_id']])) {
                return ['ok' => false, 'error' => 'duplicate source record id', 'row' => (int) $index];
            }
            $seenRecordIds[$clean['source_record_id']] = true;
        }
        if ($native) {
            $clean['keep_registered'] = array_map('intval',(array)($row['keep_registered']??[]));
            $clean['registered_woo_id'] = (int)($row['registered_woo_id']??0);
            $clean['active_offer_id'] = (string)($row['active_offer_id']??'');
        }
        $cleanRows[] = $clean;
    }

    $index = molavi_product_index();
    $created = 0;
    $updated = 0;
    $unchanged = 0;
    $hidden = 0;
    $catalogChanged = false;
    $settingsChanged = false;
    $queue = [];
    $deadImages = molavi_dead_image_files();
    $suspects = molavi_suspect_image_files();
    $waivers = is_array($w = get_option('molavi_autopilot_image_waivers', [])) ? $w : [];
    $imageBlocked = [];
    $publishedIds = [];
    $present = [];
    // Variant families (2026-12-14): deterministic grouping over the
    // whole snapshot. A family projects as one variable parent when at
    // least one variant is sellable on its own evidence, or when a
    // parent already exists (then unsellable admitted variants stay as
    // disabled variations and the parent hides). Families with no
    // sellable variant and no parent keep today's per-row handling.
    $variantGrouping = molavi_variant_groups($cleanRows);
    $variantGroupMembers = [];
    $variantGroupParent = [];
    $variantActiveRows = [];
    $variantReports = [];
    $variantDoneRows = [];
    foreach ($variantGrouping['groups'] as $groupKey => $group) {
        $parentId = 0;
        foreach ((array) ($index['group'][$groupKey] ?? []) as $candidateId) {
            if ((string) get_post_meta((int) $candidateId, '_molavi_variant_label', true) === '') {
                $parentId = (int) $candidateId;
                break;
            }
        }
        $members = [];
        $sharedByFile = [];
        foreach ($group['members'] as $memberIndex) {
            $memberClean = $cleanRows[$memberIndex];
            $matchedId = ($memberClean['registered_woo_id'] ?? 0)
                ?: molavi_match_product($memberClean, $index);
            $matchedType = 'none';
            if ($matchedId > 0) {
                $matched = wc_get_product($matchedId);
                if ($matched instanceof WC_Product) {
                    if ((method_exists($matched, 'is_type') && $matched->is_type('variation'))
                        || (string) $matched->get_meta('_molavi_variant_label', true) !== '') {
                        $matchedType = 'variation';
                    } elseif ((string) $matched->get_meta('_molavi_variant_group_key', true) !== '') {
                        $matchedType = 'other';
                        $matchedId = 0;
                    } else {
                        $matchedType = 'simple';
                    }
                } else {
                    $matchedId = 0;
                }
            }
            $members[$memberIndex] = [
                'clean' => $memberClean,
                'identity' => $variantGrouping['by_row'][$memberIndex]['identity'],
                'duplicate' => !empty($variantGrouping['by_row'][$memberIndex]['duplicate']),
                'matched_id' => $matchedId,
                'matched_type' => $matchedType,
                'sellable' => false,
                'reason' => '',
                'gate_reason' => '',
                'shared_image_id' => 0,
            ];
            // Shared post photo: only an attachment proven to be
            // that post file (imported/shared registry) settles
            // every variant carrying the file. A sibling's market/
            // owner photo or bare featured image never enters this
            // map; it settles only its own variant via the gate.
            $file = (string) $memberClean['image'];
            if ($file !== '' && !isset($sharedByFile[$file])) {
                $attachment = molavi_proven_shared_image_id($memberClean, $matchedId);
                if ($attachment > 0) {
                    $sharedByFile[$file] = $attachment;
                }
            }
        }
        $parentProof = molavi_variant_shared_image_proof($parentId);
        $parentImageId = $parentProof['image_id'];
        $parentSharedFile = $parentProof['file'];
        $sellableCount = 0;
        foreach ($members as $memberIndex => $member) {
            $memberClean = $member['clean'];
            $sharedImageId = 0;
            if ($memberClean['image'] !== '' && isset($sharedByFile[$memberClean['image']])) {
                $sharedImageId = $sharedByFile[$memberClean['image']];
            } elseif ($memberClean['image'] !== '' && $parentSharedFile !== ''
                && $memberClean['image'] === $parentSharedFile) {
                $sharedImageId = $parentImageId;
            }
            $members[$memberIndex]['shared_image_id'] = $sharedImageId;
            $gate = molavi_product_image_gate($member['matched_id'], $memberClean,
                $deadImages, $suspects, $waivers);
            $gateUsable = $gate['usable'] || $sharedImageId > 0;
            if (!$gateUsable) {
                $members[$memberIndex]['gate_reason'] = $gate['reason'];
            }
            $sellable = $memberClean['status'] === 'sell'
                && $memberClean['supplier_availability'] !== 'outofstock'
                && $gateUsable
                && molavi_catalog_write_refusal($memberClean) === '';
            $members[$memberIndex]['sellable'] = $sellable;
            if ($sellable) {
                $sellableCount++;
            } elseif ($memberClean['supplier_availability'] === 'outofstock') {
                $members[$memberIndex]['reason'] = 'outofstock';
            } elseif (!$gateUsable) {
                $members[$memberIndex]['reason'] = $gate['reason'];
            } else {
                $members[$memberIndex]['reason'] = 'stale';
            }
        }
        if ($sellableCount > 0 || $parentId > 0) {
            $variantGroupMembers[$groupKey] = $members;
            $variantGroupParent[$groupKey] = $parentId;
            foreach ($group['members'] as $memberIndex) {
                $variantActiveRows[$memberIndex] = $groupKey;
            }
        }
    }
    foreach ($cleanRows as $rowIndex => $clean) {
        if (!empty($clean['keep_registered'])) {
            foreach ($clean['keep_registered'] as $registeredId) $present[$registeredId] = true;
            $unchanged++;
            continue;
        }
        if (isset($variantActiveRows[$rowIndex])) {
            if (isset($variantDoneRows[$rowIndex])) {
                continue;
            }
            $groupKey = $variantActiveRows[$rowIndex];
            foreach ($variantGrouping['groups'][$groupKey]['members'] as $memberIndex) {
                $variantDoneRows[$memberIndex] = true;
            }
            $ctx = [
                'present' => &$present, 'index' => &$index, 'queue' => &$queue,
                'imageBlocked' => &$imageBlocked, 'publishedIds' => &$publishedIds,
                'created' => &$created, 'updated' => &$updated, 'unchanged' => &$unchanged,
                'hidden' => &$hidden, 'catalogChanged' => &$catalogChanged,
                'deadImages' => $deadImages,
            ];
            $groupResult = molavi_apply_variant_group($groupKey,
                $variantGrouping['groups'][$groupKey], $variantGroupMembers[$groupKey],
                $variantGroupParent[$groupKey], $ctx);
            $variantReports[] = $groupResult['report'];
            if (empty($groupResult['ok'])) {
                molavi_forget_catalog();
                molavi_purge_shop_cache();
                return ['ok' => false, 'error' => $groupResult['error'] ?? 'variant_write_failed',
                    'variant_groups' => $variantReports];
            }
            continue;
        }
        $productId = ($clean['registered_woo_id']??0) ?: molavi_match_product($clean, $index);
        if ($productId > 0) {
            $matchedProduct = wc_get_product($productId);
            if ($matchedProduct instanceof WC_Product
                && ((method_exists($matchedProduct, 'is_type') && $matchedProduct->is_type('variation'))
                    || (string) $matchedProduct->get_meta('_molavi_variant_label', true) !== '')) {
                // No longer grouped (family shrank/changed): the variation
                // is retained disabled, never deleted or sold standalone.
                $present[$productId] = true;
                $reason = $clean['supplier_availability'] === 'outofstock' ? 'outofstock'
                    : ($clean['status'] === 'hold' ? 'stale' : 'absent');
                if ($clean['status'] === 'sell' && $reason === 'absent') {
                    $gate = molavi_product_image_gate($productId, $clean, $deadImages, $suspects, $waivers);
                    if (!$gate['usable']) {
                        $reason = $gate['reason'];
                        $imageBlocked[] = ['product' => $productId,
                            'source_record_id' => $clean['source_record_id'], 'reason' => $gate['reason']];
                    }
                }
                molavi_disable_variation($productId, $clean, $reason);
                $parentId = method_exists($matchedProduct, 'get_parent_id')
                    ? (int) $matchedProduct->get_parent_id() : 0;
                if ($parentId > 0) {
                    $present[$parentId] = true;
                    molavi_refresh_variant_parent($parentId);
                }
                $catalogChanged = true;
                if ($clean['status'] === 'sell' && $reason === 'absent') {
                    // Sellable but ungrouped now: fall through and publish
                    // as a simple below (variation stays disabled).
                    $productId = 0;
                } else {
                    continue;
                }
            } elseif ($matchedProduct instanceof WC_Product
                && (string) $matchedProduct->get_meta('_molavi_variant_group_key', true) !== '') {
                // Matched the parent post itself: never write a listing
                // onto the grouping parent.
                $productId = 0;
            }
        }
        if ($clean['status'] === 'hold') {
            if ($productId > 0) {
                $present[$productId] = true;
                $catalogChanged = molavi_mark_product_held($productId, $clean) || $catalogChanged;
                $wasHidden = molavi_product_is_hidden($productId);
                if ($wasHidden || molavi_hide_product($productId)) {
                    if (!$wasHidden) {
                        $hidden++;
                        $catalogChanged = true;
                    }
                } else {
                    molavi_forget_catalog();
                    molavi_purge_shop_cache();
                    return ['ok' => false, 'error' => 'product_hold_failed', 'row' => $rowIndex];
                }
            }
            continue;
        }
        // FIX no-picture gate (2026-11-27, owner rule 2026-11-26 ~23:24:
        // no picture = no release). This is the convergence choke point:
        // every publish path — native jobs, legacy-commerce, publication
        // recovery, owner publish, the direct ?molavi-sync=1 endpoint —
        // funnels through here, and the only image rule that existed
        // (autopilot admission Arm 8) never ran on this path at all.
        // A row with no usable picture is never upserted as publish:
        // an existing product is hidden instead, a new product is never
        // created, and the block (with its reason) is reported so the
        // card can show the path forward. A suspect image may still
        // attach, so it stays queued: a 200 on re-fetch clears the
        // suspect and the next pass publishes; a confirming 404 marks
        // it dead and the block stands.
        $gate = molavi_product_image_gate($productId, $clean, $deadImages, $suspects, $waivers);
        if (!$gate['usable']) {
            if ($productId > 0) {
                $present[$productId] = true;
                $wasHidden = molavi_product_is_hidden($productId);
                if ($wasHidden || molavi_hide_product($productId)) {
                    if (!$wasHidden) {
                        $hidden++;
                        $catalogChanged = true;
                    }
                } else {
                    molavi_forget_catalog();
                    molavi_purge_shop_cache();
                    return ['ok' => false, 'error' => 'product_hide_failed', 'row' => $rowIndex];
                }
            }
            if ($gate['reason'] === 'suspect_image' && $productId > 0 && $clean['image'] !== ''
                && (string) get_post_meta($productId, '_molavi_image_id', true) !== $clean['image']) {
                $queue[] = ['product' => $productId, 'file' => $clean['image']];
            }
            $imageBlocked[] = ['product' => $productId, 'source_record_id' => $clean['source_record_id'], 'reason' => $gate['reason']];
            continue;
        }
        $wasNew = $productId <= 0;
        $rowChanged = true;
        $productId = molavi_upsert_product($productId, $clean, $rowChanged);
        if ($productId <= 0) {
            molavi_forget_catalog();
            molavi_purge_shop_cache();
            return ['ok' => false, 'error' => 'product_write_failed'];
        }
        $publishedIds[] = $productId;
        molavi_index_add($index, $clean, $productId);
        $present[$productId] = true;
        if ($wasNew) {
            $created++;
            $catalogChanged = true;
        } elseif ($rowChanged) {
            $updated++;
            $catalogChanged = true;
        } else {
            $unchanged++;
        }
        if (!(int) get_post_meta($productId, '_molavi_owner_market_image_id', true)
            && $clean['image'] !== '' && !isset($deadImages[$clean['image']])
            && (string) get_post_meta($productId, '_molavi_image_id', true) !== $clean['image']) {
            $queue[] = ['product' => $productId, 'file' => $clean['image']];
        }
    }
    if (($payload['catalog_complete'] ?? false) === true) {
        foreach ($index['managed'] as $productId) {
            if (!isset($present[$productId])) {
                if ((string) get_post_meta((int) $productId, '_molavi_catalog_state', true) !== 'removed') {
                    update_post_meta((int) $productId, '_molavi_catalog_state', 'removed');
                    $catalogChanged = true;
                }
                $wasHidden = molavi_product_is_hidden((int) $productId);
                if ($wasHidden || molavi_hide_product((int) $productId)) {
                    if (!$wasHidden) {
                        $hidden++;
                        $catalogChanged = true;
                    }
                }
                else {
                    molavi_forget_catalog();
                    molavi_purge_shop_cache();
                    return ['ok' => false, 'error' => 'product_remove_failed'];
                }
            }
        }
    }
    $settings = $payload['settings'] ?? null;
    if (is_array($settings)) {
        $settingsChanged = molavi_apply_settings($settings);
    }
    update_option('molavi_image_queue', $queue, false);
    if ($catalogChanged || $settingsChanged) {
        molavi_forget_catalog();
        molavi_purge_shop_cache();
    }
    return [
        'ok' => true,
        'created' => $created,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'hidden' => $hidden,
        'attached' => 0,
        'images_left' => count($queue),
        'pending' => molavi_image_pending(1),
        'image_blocked' => $imageBlocked,
        'published_ids' => $publishedIds,
        'variant_groups' => $variantReports,
    ];
}

function molavi_apply_settings(array $settings): bool
{
    $current = molavi_price_settings();
    $next = $current;
    $intFields = ['min_profit', 'unlock_target',
        'household_unlock_fallback', 'tuna_shell_units', 'shop_unlock_multiplier',
        'household_discount_threshold_units', 'shop_discount_threshold_units'];
    foreach ($current as $field => $default) {
        if (!isset($settings[$field]) || !is_numeric($settings[$field]) || !is_finite((float) $settings[$field])) {
            continue;
        }
        // Fail closed (slice 3b): a settings value outside its range is
        // skipped (the current value stands) and logged, never written.
        // Ratio fields are fractions 0..1; money/count fields are
        // non-negative. Without this, one malformed sync payload could
        // silently corrupt shop-wide pricing (e.g. min_margin 60).
        if (in_array($field, $intFields, true)) {
            $number = (int) $settings[$field];
            if ($number < 0 || $number > 1000000000) {
                error_log('[molavi-sync] apply_settings_out_of_range field=' . $field);
                continue;
            }
            $next[$field] = $number;
        } else {
            $number = (float) $settings[$field];
            if ($number < 0 || $number > 1) {
                error_log('[molavi-sync] apply_settings_out_of_range field=' . $field);
                continue;
            }
            $next[$field] = $number;
        }
    }
    if ($next == $current) {
        return false;
    }
    update_option('molavi_price_settings', $next);
    global $wpdb;
    $wpdb->delete($wpdb->postmeta, ['meta_key' => '_molavi_curve']);
    return true;
}

function molavi_valid_source_post_url(string $value): string
{
    $url = trim($value);
    if ($url === '' || strlen($url) > 500) { return ''; }
    $parts = wp_parse_url($url);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
        || !in_array(strtolower((string) ($parts['host'] ?? '')),
            ['t.me', 'www.t.me', 'bale.ai', 'www.bale.ai'], true)
        || empty($parts['path']) || isset($parts['user']) || isset($parts['pass'])) {
        return '';
    }
    return esc_url_raw($url, ['https']);
}

function molavi_clean_product(array $row): ?array
{
    $name = trim(wp_strip_all_tags((string) ($row['name'] ?? '')));
    $status = (string) ($row['status'] ?? '');
    if ($status !== 'sell' && $status !== 'hold') {
        return null;
    }
    $sourceRecordId = preg_match('/^[A-Za-z0-9._:-]{1,200}$/', (string)($row['source_record_id'] ?? ''))
        ? (string)$row['source_record_id'] : '';
    if (($name === '' && !($status === 'hold' && $sourceRecordId !== '')) || mb_strlen($name) > 180) {
        return null;
    }
    $id = (string) ($row['id'] ?? '');
    if (!preg_match('/^[a-f0-9]{12}$/', $id)) {
        return null;
    }
    $sale = max(0, min(100000000, (int) ($row['sale'] ?? 0)));
    $shelf = max(0, min(100000000, (int) ($row['shelf'] ?? 0)));
    // An explicitly provided shelf must be a positive regular price
    // strictly above the supplier price. A row with NO shelf key at all
    // is not rejected here: molavi_clean_product is also a pack-size /
    // import helper whose callers pass shelf-less rows, and the upsert
    // below still refuses a shelf-less sell row at the write — so the
    // publish stays fail-closed either way.
    $shelfProvided = array_key_exists('shelf', $row) && $row['shelf'] !== '' && $row['shelf'] !== null;
    if ($status === 'sell' && ($sale <= 0 || ($shelfProvided && ($shelf <= 0 || $shelf <= $sale)))) {
        // Fail closed (slice 3b): a sell row must carry a positive regular
        // price strictly above the supplier price. The projection already
        // holds such rows, but this is the direct ?molavi-sync=1 path,
        // which bypasses the projection — without this check a malformed
        // payload would publish a product with no usable price (upsert
        // writes an empty regular price when shelf <= sale).
        return null;
    }
    // Fail closed (slice 3b): a sell row that EXPLICITLY carries
    // verification evidence must carry good evidence — a non-current
    // supplier-price state, or a verification stamp older than the
    // 14-day clock (or in the future), is refused outright. A row with
    // NO verification fields at all is still accepted: the legacy bot
    // payload carries none (it sends supplier_price_state only when it
    // has a freshness database), and the native projection — the path
    // every other publish route takes — already holds unverified rows.
    // Never invent a pass for explicitly-bad evidence.
    if ($status === 'sell') {
        $verifyState = (string) ($row['supplier_price_state'] ?? '');
        if ($verifyState !== '' && !in_array($verifyState, ['current', 'warning'], true)) {
            return null;
        }
        $verifiedRaw = trim((string) ($row['supplier_price_verified_at'] ?? ''));
        if ($verifiedRaw !== '') {
            $verifiedAt = strtotime($verifiedRaw);
            if ($verifiedAt === false || $verifiedAt > time() + 300 || time() - $verifiedAt > 14 * 86400) {
                return null;
            }
        }
    }
    $image = (string) ($row['image_file_id'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{8,300}$/', $image)) {
        $image = '';
    }
    $marketImage = max(0, (int) ($row['market_image_id'] ?? 0));
    $importedImage = max(0, (int) ($row['imported_image_id'] ?? 0));
    $key = trim((string) ($row['key'] ?? ''));
    if ($key === '') {
        $key = molavi_name_key($name);
    }
    $packaging = mb_substr(trim(wp_strip_all_tags((string) ($row['packaging'] ?? ''))), 0, 120);
    $minimum = max(1, min(999, (int) ($row['min'] ?? 1)));
    $packSource = $row['pack_size_source'] ?? '';
    $packSize = molavi_resolve_pack_size(
        $packSource === 'unknown' ? 0 : (int) ($row['pack_size'] ?? 0),
        $minimum,
        $packaging,
        $name,
        in_array($packSource, ['message', 'unknown'], true)
    );
    return [
        'id' => $id,
        'name' => $name,
        'key' => mb_strtolower($key),
        'supplier' => trim(wp_strip_all_tags((string) ($row['supplier'] ?? ''))),
        'packaging' => $packaging,
        'category' => mb_substr(trim(wp_strip_all_tags((string) ($row['category'] ?? ''))), 0, 80),
        'sale' => $sale,
        'shelf' => $shelf,
        'min' => $minimum,
        'pack_size' => $packSize,
        'source_post_url' => molavi_valid_source_post_url((string) ($row['source_post_url'] ?? '')),
        'reference_snapshot_id' => preg_match('/^[a-f0-9]{64}$/', (string) ($row['reference_snapshot_id'] ?? ''))
            ? (string) $row['reference_snapshot_id'] : '',
        'reference_match_id' => mb_substr(trim(wp_strip_all_tags((string) ($row['reference_match_id'] ?? ''))), 0, 300),
        'reference_price_role' => in_array(($row['reference_price_role'] ?? ''), ['unit','package'], true)
            ? (string) $row['reference_price_role'] : '',
        'reference_approval_state' => in_array(($row['reference_approval_state'] ?? ''),
            ['owner_approved','approved_compatible','approved_within_margin','approved_auto_adopted','outside_margin','reference_missing','price_unavailable','needs_review'], true)
            ? (string) $row['reference_approval_state'] : '',
        'reference_price_change_percent' => max(0, min(100000, (float) ($row['reference_price_change_percent'] ?? 0))),
        'reference_price_checked_at' => is_string($row['reference_price_checked_at'] ?? null)
            && strtotime($row['reference_price_checked_at']) !== false
            ? gmdate('c', strtotime($row['reference_price_checked_at'])) : '',
        'reference_review_reason' => mb_substr(trim(wp_strip_all_tags((string) ($row['reference_review_reason'] ?? ''))), 0, 500),
        'image' => $image,
        'market_image_id' => $marketImage && wp_attachment_is_image($marketImage) ? $marketImage : null,
        'imported_image_id' => $importedImage && wp_attachment_is_image($importedImage) ? $importedImage : null,
        'status' => $status,
        'supplier_availability' => in_array(($row['supplier_availability'] ?? ''), ['instock', 'outofstock'], true) ? $row['supplier_availability'] : 'unknown',
        'source_record_id' => $sourceRecordId,
        'supplier_price_state' => in_array(($row['supplier_price_state'] ?? ''), ['current','warning','blocked','needs_review'], true) ? $row['supplier_price_state'] : '',
        'supplier_price_verified_at' => is_string($row['supplier_price_verified_at'] ?? null) && strtotime($row['supplier_price_verified_at']) !== false ? gmdate('c', strtotime($row['supplier_price_verified_at'])) : '',
        'sale_offer_expires_at' => isset($row['sale_offer_expires_at']) ? max(0, (int) $row['sale_offer_expires_at']) : null,
        // Variant identity (2026-12-14): grouping inputs only. The sheet
        // group columns win when present; otherwise grouping derives
        // deterministically from name/variation_type/volume/weight.
        // Nothing here is written back to the sheet.
        'channel' => mb_substr(trim(wp_strip_all_tags((string) ($row['channel'] ?? ''))), 0, 80),
        'variant_group_id' => preg_match('/^[A-Za-z0-9._:-]{1,200}$/', (string) ($row['variant_group_id'] ?? ''))
            ? (string) $row['variant_group_id'] : '',
        'base_name' => mb_substr(trim(wp_strip_all_tags((string) ($row['base_name'] ?? ''))), 0, 180),
        'variant_kind' => mb_substr(trim(wp_strip_all_tags((string) ($row['variant_kind'] ?? ''))), 0, 40),
        'variant_label' => mb_substr(trim(wp_strip_all_tags((string) ($row['variant_label'] ?? ''))), 0, 80),
        'price_mode' => in_array(($row['price_mode'] ?? ''), ['shared', 'per_variant', 'mixed', 'unknown'], true)
            ? (string) $row['price_mode'] : '',
        'group_source' => in_array(($row['group_source'] ?? ''), ['extraction', 'owner', 'migration'], true)
            ? (string) $row['group_source'] : '',
        'variation_type' => mb_substr(trim(wp_strip_all_tags((string) ($row['variation_type'] ?? ''))), 0, 120),
        'volume' => mb_substr(trim(wp_strip_all_tags((string) ($row['volume'] ?? ''))), 0, 60),
        'weight' => mb_substr(trim(wp_strip_all_tags((string) ($row['weight'] ?? ''))), 0, 60),
    ];
}

function molavi_name_key(string $name): string
{
    $text = preg_replace('/[\x{200B}-\x{200F}\x{FEFF}]+/u', '', trim($name));
    $text = preg_replace('/\s+/u', ' ', is_string($text) ? $text : trim($name));
    return mb_strtolower(trim(is_string($text) ? $text : $name));
}

function molavi_supplier_name_key(string $supplier, string $key): string
{
    return mb_strtolower(trim($supplier)) . "\0" . $key;
}

function molavi_index_add(array &$index, array $clean, int $productId): void
{
    foreach ([
        ['source', $clean['id']],
        ['record', $clean['source_record_id']],
        ['name', $clean['key']],
        ['supplier_name', molavi_supplier_name_key($clean['supplier'], $clean['key'])],
    ] as [$bucket, $key]) {
        if ($key === '') { continue; }
        if (!isset($index[$bucket][$key])) { $index[$bucket][$key] = []; }
        if (!in_array($productId, $index[$bucket][$key], true)) {
            $index[$bucket][$key][] = $productId;
        }
    }
    $index['managed'][$productId] = $productId;
}

function molavi_unique_index_match(array $index, string $bucket, string $key): int
{
    $matches = array_values(array_unique(array_map('intval', $index[$bucket][$key] ?? [])));
    return count($matches) === 1 ? $matches[0] : 0;
}

function molavi_product_index(): array
{
    $ids = get_posts([
        'post_type' => ['product', 'product_variation'],
        'post_status' => ['publish', 'draft', 'private', 'pending'],
        'posts_per_page' => -1,
        'fields' => 'ids',
        'orderby' => 'ID',
        'order' => 'ASC',
    ]);
    $index = ['source' => [], 'record' => [], 'name' => [], 'supplier_name' => [], 'managed' => [], 'group' => []];
    foreach ($ids as $id) {
        $id = (int) $id;
        $source = (string) get_post_meta($id, '_molavi_source_id', true);
        $record = (string) get_post_meta($id, '_molavi_supplier_offer_id', true);
        $groupKey = (string) get_post_meta($id, '_molavi_variant_group_key', true);
        $title = get_the_title($id);
        $key = molavi_name_key($title);
        $supplier = (string) get_post_meta($id, '_molavi_supplier', true);
        if ($source !== '' || $record !== '' || $groupKey !== '') {
            $index['managed'][$id] = $id;
        }
        if ($groupKey !== '') {
            $index['group'][$groupKey][] = $id;
        }
        // A migrated old simple keeps its record/source ids for order
        // history, but must never compete with its variation for the
        // row match: two matches made the match non-unique, returned
        // 0, and a stale row then left the variation selling.
        $migrated = (string) get_post_meta($id, '_molavi_catalog_state', true)
            === 'migrated_variant';
        foreach ([['source', $source], ['record', $record], ['name', $key],
                  ['supplier_name', molavi_supplier_name_key($supplier, $key)]] as [$bucket, $value]) {
            if ($value !== '' && !$migrated) { $index[$bucket][$value][] = $id; }
        }
    }
    return $index;
}

function molavi_match_product(array $clean, array $index): int
{
    if ($clean['source_record_id'] !== '') {
        $recordMatch = molavi_unique_index_match($index, 'record', $clean['source_record_id']);
        if ($recordMatch > 0) { return $recordMatch; }
    }
    $sourceMatch = molavi_unique_index_match($index, 'source', $clean['id']);
    if ($sourceMatch > 0) { return $sourceMatch; }
    if ($clean['source_record_id'] !== '' || $clean['supplier'] === '') { return 0; }
    return molavi_unique_index_match($index, 'supplier_name',
        molavi_supplier_name_key($clean['supplier'], $clean['key']));
}

function molavi_catalog_product_matches(WC_Product $product, array $clean, int $shelf, int $supplierCost, array $curve): bool
{
    $regularPrice = $shelf > 0 ? (string) $shelf : '';
    $salePrice = !empty($curve['discountable']) ? (string) $curve['ceiling'] : '';
    $stockStatus = $clean['supplier_availability'] === 'outofstock' ? 'outofstock' : 'instock';
    if ((string) $product->get_name('edit') !== $clean['name']
        || $product->get_status() !== 'publish'
        || $product->get_catalog_visibility() !== 'visible'
        || (string) $product->get_regular_price('edit') !== $regularPrice
        || (string) $product->get_sale_price('edit') !== $salePrice
        || (string) $product->get_short_description('edit') !== ''
        || ($clean['market_image_id'] && ((int) $product->get_meta('_molavi_owner_market_image_id', true) !== $clean['market_image_id']
            || (int) $product->get_image_id('edit') !== $clean['market_image_id']))
        || (!empty($clean['imported_image_id']) && !$clean['market_image_id']
            && (int) $product->get_image_id('edit') !== $clean['imported_image_id'])
        || (string) $product->get_stock_status('edit') !== $stockStatus
        || (string) $product->get_sku('edit') === '') {
        return false;
    }

    $id = (int) $product->get_id();
    $expectedMeta = [
        '_molavi_market_shelf_toman' => $shelf,
        '_molavi_supplier_cost_toman' => $supplierCost,
        '_molavi_supplier_availability' => $clean['supplier_availability'],
        '_molavi_catalog_state' => 'sell',
        '_molavi_pack_size' => $clean['pack_size'],
        '_molavi_pack_size_normalized' => '1',
        '_molavi_source_post_url' => $clean['source_post_url'],
        '_molavi_reference_snapshot_id' => $clean['reference_snapshot_id'],
        '_molavi_reference_match_id' => $clean['reference_match_id'],
        '_molavi_reference_price_role' => $clean['reference_price_role'],
        '_molavi_reference_approval_state' => $clean['reference_approval_state'],
        '_molavi_reference_price_change_percent' => $clean['reference_price_change_percent'],
        '_molavi_reference_price_checked_at' => $clean['reference_price_checked_at'],
        '_molavi_reference_review_reason' => $clean['reference_review_reason'],
        '_molavi_source_id' => $clean['id'],
        '_molavi_min' => $clean['min'],
        '_molavi_supplier' => $clean['supplier'],
        '_molavi_packaging' => $clean['packaging'],
        '_molavi_category' => $clean['category'],
        '_molavi_cost' => $clean['sale'],
    ];
    if ($clean['source_record_id'] !== '') {
        $expectedMeta['_molavi_supplier_offer_id'] = $clean['source_record_id'];
        $expectedMeta['_molavi_supplier_price_state'] = $clean['supplier_price_state'];
        $expectedMeta['_molavi_supplier_price_verified_at'] = $clean['supplier_price_verified_at'];
    }
    if (!empty($clean['active_offer_id'])) $expectedMeta['_molavi_active_offer_id'] = $clean['active_offer_id'];
    if (isset($clean['sale_offer_expires_at'])) $expectedMeta['_molavi_sale_offer_expires_at'] = $clean['sale_offer_expires_at'];
    foreach ($expectedMeta as $key => $expected) {
        if ((string) get_post_meta($id, $key, true) !== (string) $expected) {
            return false;
        }
    }
    return true;
}

function molavi_catalog_write_refusal(array $clean): string
{
    // Fail-closed write validation (slice 3b): the upsert itself is the
    // last write before WooCommerce, so it re-checks what the projection
    // already guarantees — no direct caller (now or later) may publish a
    // held row, a row with no positive spread, or a row whose verification
    // is explicitly bad. A row with NO verification fields is still
    // accepted (legacy bot payloads carry none); explicitly-bad evidence
    // never is. Applies identically per simple and per variation: a
    // variant's price is never inherited from a sibling.
    if (($clean['status'] ?? '') !== 'sell') return 'status_not_sell';
    if ((int) ($clean['sale'] ?? 0) <= 0) return 'non_positive_supplier_price';
    if ((int) ($clean['shelf'] ?? 0) <= 0) return 'non_positive_regular_price';
    if ((int) ($clean['shelf'] ?? 0) <= (int) ($clean['sale'] ?? 0)) return 'no_price_spread';
    if (($clean['supplier_price_state'] ?? '') !== ''
        && !in_array($clean['supplier_price_state'], ['current', 'warning'], true)) return 'supplier_price_not_verified';
    if (($clean['supplier_price_verified_at'] ?? '') !== '') {
        $verifiedAt = strtotime((string) $clean['supplier_price_verified_at']);
        if ($verifiedAt === false || $verifiedAt > time() + 300 || time() - $verifiedAt > 14 * 86400)
            return 'supplier_verification_stale';
    }
    return '';
}

function molavi_catalog_write_fields(WC_Product $product, array $clean, int $shelf, int $supplierCost, array $curve): void
{
    $product->set_name($clean['name']);
    if (!empty($clean['active_offer_id'])) $product->update_meta_data('_molavi_active_offer_id', $clean['active_offer_id']);
    $product->set_status('publish');
    $product->set_catalog_visibility('visible');
    // Woo's public prices are customer prices. Keep the supplier purchase price
    // in private metadata so the Store API and product feeds never expose cost.
    $product->set_regular_price($shelf > 0 ? (string) $shelf : '');
    $product->set_sale_price(!empty($curve['discountable']) ? (string) $curve['ceiling'] : '');
    if ($clean['market_image_id']) {
        $product->set_image_id($clean['market_image_id']);
        $product->update_meta_data('_molavi_owner_market_image_id', $clean['market_image_id']);
        $product->delete_meta_data('_molavi_image_id');
    } elseif (!empty($clean['imported_image_id'])) {
        // Slice 4: attach the imported supplier-post photo the dead-image
        // hold settled on, so the shopper sees the real picture.
        $product->set_image_id($clean['imported_image_id']);
        $product->update_meta_data('_molavi_imported_image_id', $clean['imported_image_id']);
        $product->delete_meta_data('_molavi_image_id');
    }
    $product->update_meta_data('_molavi_market_shelf_toman', $shelf);
    $product->update_meta_data('_molavi_supplier_cost_toman', $supplierCost);
    $product->update_meta_data('_molavi_supplier_availability', $clean['supplier_availability']);
    $product->update_meta_data('_molavi_catalog_state', 'sell');
    if (isset($clean['sale_offer_expires_at'])) $product->update_meta_data('_molavi_sale_offer_expires_at', $clean['sale_offer_expires_at']);
    $product->update_meta_data('_molavi_pack_size', $clean['pack_size']);
    $product->update_meta_data('_molavi_pack_size_normalized', '1');
    $product->update_meta_data('_molavi_source_post_url', $clean['source_post_url']);
    $product->update_meta_data('_molavi_reference_snapshot_id', $clean['reference_snapshot_id']);
    $product->update_meta_data('_molavi_reference_match_id', $clean['reference_match_id']);
    $product->update_meta_data('_molavi_reference_price_role', $clean['reference_price_role']);
    $product->update_meta_data('_molavi_reference_approval_state', $clean['reference_approval_state']);
    $product->update_meta_data('_molavi_reference_price_change_percent', $clean['reference_price_change_percent']);
    $product->update_meta_data('_molavi_reference_price_checked_at', $clean['reference_price_checked_at']);
    $product->update_meta_data('_molavi_reference_review_reason', $clean['reference_review_reason']);
    // Supplier identity remains private catalog metadata; never expose it as
    // the customer's product description or excerpt.
    $product->set_short_description('');
    if ($clean['source_record_id'] !== '') {
        $product->update_meta_data('_molavi_supplier_offer_id', $clean['source_record_id']);
        $product->update_meta_data('_molavi_supplier_price_state', $clean['supplier_price_state']);
        $product->update_meta_data('_molavi_supplier_price_verified_at', $clean['supplier_price_verified_at']);
    }
    // Out-of-stock offers are projected as held by the source publisher. A fresh,
    // current offer with unknown stock remains visible so a customer can submit a
    // request; the request is not a promise of supplier inventory.
    if ($clean['status'] === 'hold' || $clean['supplier_availability'] === 'outofstock') {
        $product->set_stock_status('outofstock');
    } elseif ($clean['status'] === 'sell') {
        $product->set_stock_status('instock');
    }
    if ($product->get_sku() === '') {
        try {
            $product->set_sku($clean['id']);
        } catch (Throwable $e) {
            // Another product already carries this SKU.
        }
    }
}

function molavi_catalog_write_post_meta(int $id, array $clean): void
{
    update_post_meta($id, '_molavi_source_id', $clean['id']);
    update_post_meta($id, '_molavi_min', $clean['min']);
    update_post_meta($id, '_molavi_source_post_url', $clean['source_post_url']);
    update_post_meta($id, '_molavi_supplier', $clean['supplier']);
    update_post_meta($id, '_molavi_packaging', $clean['packaging']);
    update_post_meta($id, '_molavi_category', $clean['category']);
    update_post_meta($id, '_molavi_cost', $clean['sale']);
    $saved = wc_get_product($id);
    if ($saved instanceof WC_Product) {
        molavi_store_curve($saved);
    }
}

function molavi_upsert_product(int $productId, array $clean, ?bool &$changed = null): int
{
    $changed = true;
    $refusal = molavi_catalog_write_refusal($clean);
    if ($refusal !== '') {
        $changed = false;
        error_log('[molavi-sync] upsert_refused reason=' . $refusal
            . ' source_record_id=' . (string) ($clean['source_record_id'] ?? ''));
        return 0;
    }
    $shelf = max(0, (int) $clean['shelf']);
    $supplierCost = max(0, (int) $clean['sale']);
    $curve = molavi_public_opening_curve(molavi_curve_from_prices($shelf, $supplierCost));
    if ($productId > 0) {
        $product = wc_get_product($productId);
        if (!$product instanceof WC_Product) {
            return 0;
        }
        if (molavi_catalog_product_matches($product, $clean, $shelf, $supplierCost, $curve)) {
            $changed = false;
            return $productId;
        }
    } else {
        $product = new WC_Product_Simple();
    }
    molavi_catalog_write_fields($product, $clean, $shelf, $supplierCost, $curve);
    $product->save();
    $id = (int) $product->get_id();
    if ($id <= 0) {
        return 0;
    }
    molavi_catalog_write_post_meta($id, $clean);
    return $id;
}

/**
 * Upsert one admitted variant as a WC_Product_Variation of its parent.
 * All per-product meta (offer id, regular/shelf, supplier cost, sale
 * price + curve, expiry, pack/min, availability, image) lives on the
 * variation, judged on this variant's evidence only.
 */
function molavi_upsert_variation(int $variationId, int $parentId, array $clean, array $identity, bool $duplicate, ?bool &$changed = null): int
{
    $changed = true;
    $refusal = molavi_catalog_write_refusal($clean);
    if ($refusal !== '') {
        $changed = false;
        error_log('[molavi-sync] variation_upsert_refused reason=' . $refusal
            . ' source_record_id=' . (string) ($clean['source_record_id'] ?? ''));
        return 0;
    }
    if (!class_exists('WC_Product_Variation') || $parentId <= 0) {
        $changed = false;
        return 0;
    }
    $shelf = max(0, (int) $clean['shelf']);
    $supplierCost = max(0, (int) $clean['sale']);
    $curve = molavi_public_opening_curve(molavi_curve_from_prices($shelf, $supplierCost));
    $kind = $identity['kind'] !== '' ? $identity['kind'] : 'نوع';
    if ($variationId > 0) {
        $variation = wc_get_product($variationId);
        if (!$variation instanceof WC_Product) {
            return 0;
        }
        if (molavi_catalog_product_matches($variation, $clean, $shelf, $supplierCost, $curve)
            && (int) $variation->get_parent_id() === $parentId
            && (string) $variation->get_meta('_molavi_variant_label', true) === $identity['label']
            && (string) $variation->get_meta('_molavi_variant_kind', true) === $kind
            && (string) $variation->get_meta('_molavi_variant_duplicate', true) === ($duplicate ? '1' : '0')
            && (string) $variation->get_meta('_molavi_variant_hold_reason', true) === '') {
            $changed = false;
            return $variationId;
        }
    } else {
        $variation = new WC_Product_Variation();
    }
    $variation->set_parent_id($parentId);
    molavi_catalog_write_fields($variation, $clean, $shelf, $supplierCost, $curve);
    $variation->set_attributes([$kind => $identity['label']]);
    $variation->update_meta_data('_molavi_variant_label', $identity['label']);
    $variation->update_meta_data('_molavi_variant_kind', $kind);
    $variation->update_meta_data('_molavi_variant_group_key', $identity['key']);
    $variation->update_meta_data('_molavi_variant_duplicate', $duplicate ? '1' : '0');
    $variation->delete_meta_data('_molavi_variant_hold_reason');
    $variation->save();
    $id = (int) $variation->get_id();
    if ($id <= 0) {
        return 0;
    }
    molavi_catalog_write_post_meta($id, $clean);
    update_post_meta($id, '_molavi_variant_label', $identity['label']);
    update_post_meta($id, '_molavi_variant_kind', $kind);
    update_post_meta($id, '_molavi_variant_group_key', $identity['key']);
    update_post_meta($id, '_molavi_variant_duplicate', $duplicate ? '1' : '0');
    delete_post_meta($id, '_molavi_variant_hold_reason');
    return $id;
}

/**
 * Retain an admitted-but-unsellable variation: published post, out of
 * stock, not purchasable, shown disabled with its reason. Prices stay
 * byte-equal to the last admitted values; nothing is invented and the
 * variation is never deleted (cart lines, order history).
 */
function molavi_disable_variation(int $variationId, ?array $clean, string $reason): bool
{
    $variation = wc_get_product($variationId);
    if (!$variation instanceof WC_Product) {
        return false;
    }
    if ($clean !== null) {
        molavi_mark_product_held($variationId, $clean);
    }
    $variation = wc_get_product($variationId);
    if (!$variation instanceof WC_Product) {
        return false;
    }
    $variation->set_status('publish');
    $variation->set_catalog_visibility('visible');
    $variation->set_stock_status('outofstock');
    $variation->update_meta_data('_molavi_catalog_state', 'hold');
    $variation->update_meta_data('_molavi_variant_hold_reason', $reason);
    $variation->update_meta_data('_molavi_sale_offer_expires_at', 0);
    $variation->save();
    update_post_meta($variationId, '_molavi_catalog_state', 'hold');
    update_post_meta($variationId, '_molavi_variant_hold_reason', $reason);
    update_post_meta($variationId, '_molavi_sale_offer_expires_at', 0);
    return true;
}

/**
 * Upsert the variable parent for one family. The parent owns only
 * grouping/presentation: base name, kind, membership, price mode,
 * rollup state. It carries no supplier offer or cost of its own.
 * Visible iff at least one variation is sellable.
 */
function molavi_upsert_variant_parent(int $parentId, string $groupKey, array $group, array $representative, array $labels, int $sellableCount, int $maxExpiry, int $imageId): int
{
    if (!class_exists('WC_Product_Variable')) {
        return 0;
    }
    $parent = $parentId > 0 ? wc_get_product($parentId) : new WC_Product_Variable();
    if (!$parent instanceof WC_Product) {
        return 0;
    }
    $kind = $group['kind'] !== '' ? $group['kind'] : 'نوع';
    $parent->set_name($group['base']);
    $parent->set_status($sellableCount > 0 ? 'publish' : 'draft');
    $parent->set_catalog_visibility($sellableCount > 0 ? 'visible' : 'hidden');
    $parent->set_stock_status($sellableCount > 0 ? 'instock' : 'outofstock');
    $parent->set_short_description('');
    if (class_exists('WC_Product_Attribute')) {
        $attribute = new WC_Product_Attribute();
        $attribute->set_name($kind);
        $attribute->set_options(array_values(array_unique($labels)));
        $attribute->set_position(0);
        $attribute->set_visible(true);
        $attribute->set_variation(true);
        $parent->set_attributes([$attribute]);
    }
    if ($imageId > 0 && (int) $parent->get_image_id() !== $imageId) {
        $parent->set_image_id($imageId);
    }
    if ($parent->get_sku() === '') {
        try {
            $parent->set_sku(molavi_variant_group_hash($groupKey));
        } catch (Throwable $e) {
            // Another product already carries this SKU.
        }
    }
    $parent->update_meta_data('_molavi_variant_group_key', $groupKey);
    $parent->update_meta_data('_molavi_variant_group_id', (string) ($representative['variant_group_id'] ?? ''));
    $parent->update_meta_data('_molavi_variant_base_name', $group['base']);
    $parent->update_meta_data('_molavi_variant_kind', $kind);
    $parent->update_meta_data('_molavi_variant_price_mode', $group['price_mode']);
    $parent->update_meta_data('_molavi_supplier', (string) ($representative['supplier'] ?? ''));
    $parent->update_meta_data('_molavi_category', (string) ($representative['category'] ?? ''));
    $parent->update_meta_data('_molavi_catalog_state', $sellableCount > 0 ? 'sell' : 'hold');
    $parent->update_meta_data('_molavi_sale_offer_expires_at', $maxExpiry);
    $parent->save();
    $id = (int) $parent->get_id();
    if ($id <= 0) {
        return 0;
    }
    update_post_meta($id, '_molavi_variant_group_key', $groupKey);
    update_post_meta($id, '_molavi_catalog_state', $sellableCount > 0 ? 'sell' : 'hold');
    update_post_meta($id, '_molavi_sale_offer_expires_at', $maxExpiry);
    return $id;
}

/** Sync parent price/stock rollups from its variations, then re-assert visibility. */
function molavi_sync_variant_parent(int $parentId, int $sellableCount, int $maxExpiry): void
{
    $parent = wc_get_product($parentId);
    if (!$parent instanceof WC_Product) {
        return;
    }
    if (class_exists('WC_Product_Variable') && method_exists('WC_Product_Variable', 'sync')) {
        try {
            WC_Product_Variable::sync($parent, true);
        } catch (Throwable $e) {
            error_log('[molavi-sync] variant_parent_sync_failed parent=' . $parentId);
        }
        $parent = wc_get_product($parentId);
        if (!$parent instanceof WC_Product) {
            return;
        }
    }
    if (method_exists($parent, 'sync_stock_status')) {
        try {
            $parent->sync_stock_status();
        } catch (Throwable $e) {
            // Stock rollup is presentation; visibility below is the gate.
        }
        $parent = wc_get_product($parentId);
        if (!$parent instanceof WC_Product) {
            return;
        }
    }
    $parent->set_status($sellableCount > 0 ? 'publish' : 'draft');
    $parent->set_catalog_visibility($sellableCount > 0 ? 'visible' : 'hidden');
    if ($sellableCount === 0) {
        $parent->set_stock_status('outofstock');
    }
    $parent->update_meta_data('_molavi_catalog_state', $sellableCount > 0 ? 'sell' : 'hold');
    $parent->update_meta_data('_molavi_sale_offer_expires_at', $maxExpiry);
    $parent->save();
    update_post_meta($parentId, '_molavi_catalog_state', $sellableCount > 0 ? 'sell' : 'hold');
    update_post_meta($parentId, '_molavi_sale_offer_expires_at', $maxExpiry);
}

function molavi_sale_offer_policy_active(): bool
{
    return function_exists('molavi_domain_sale_offer_evidence') && get_option('molavi_state_active', false);
}

function molavi_sale_offer_woo_allowed(WC_Product $product): bool
{
    if (!molavi_sale_offer_policy_active()) return true;
    // Variant parent: allowed iff at least one variation is allowed on
    // its own evidence. The parent has no price or offer of its own.
    if ((string) $product->get_meta('_molavi_variant_group_key', true) !== ''
        && (string) $product->get_meta('_molavi_variant_label', true) === '') {
        foreach (molavi_variant_children($product) as $variation) {
            if (molavi_sale_offer_woo_allowed($variation)
                && (string) $variation->get_meta('_molavi_catalog_state', true) === 'sell'
                && $variation->is_in_stock()) {
                return true;
            }
        }
        return false;
    }
    // FIX no-picture gate (read-time backstop): a managed product with no
    // usable picture attached is never sellable, even if some publish path
    // left it published — e.g. inside the window between apply_catalog
    // publishing a row and the image loop attaching its picture, or if its
    // featured image was deleted after publication. The write-time gate in
    // molavi_apply_catalog is the primary enforcement; this makes the rule
    // hold on every storefront read (visibility, purchasability, product
    // page, Store API single lookup, cart). It is self-healing: attach a
    // picture and the product is sellable again with no publish run. An
    // owner-waived product stays sellable without a picture.
    $sourceId = (string) $product->get_meta('_molavi_supplier_offer_id', true);
    $managed = $sourceId !== '' || (string) $product->get_meta('_molavi_source_id', true) !== '';
    if ($managed) {
        $waivers = is_array($w = get_option('molavi_autopilot_image_waivers', [])) ? $w : [];
        // No picture = no publish per variation; only a proven
        // shared post photo on the parent (recorded attachment is
        // still the parent's featured image) settles a variant
        // carrying that same file. A sibling's market photo shown
        // on the parent, or a stale shared-file claim, never does.
        $parentId = method_exists($product, 'get_parent_id') ? (int) $product->get_parent_id() : 0;
        $sharedProof = molavi_variant_shared_image_proof($parentId);
        $hasPicture = molavi_product_has_featured_image((int) $product->get_id())
            || ($sharedProof['file'] !== ''
                && (string) $product->get_meta('_molavi_image_id', true) === $sharedProof['file']);
        if (($sourceId === '' || !in_array($sourceId, $waivers, true)) && !$hasPicture) return false;
    }
    $cost = (int) $product->get_meta('_molavi_supplier_cost_toman', true);
    return $product->get_meta('_molavi_catalog_state', true) === 'sell'
        && (int) $product->get_meta('_molavi_sale_offer_expires_at', true) > time()
        && $cost > 0 && (int) $product->get_regular_price('edit') > $cost
        && (int) $product->get_regular_price('edit') === (int) $product->get_meta('_molavi_market_shelf_toman', true);
}

function molavi_sale_offer_catalog_query(array $meta): array
{
    if (!molavi_sale_offer_policy_active()) return $meta;
    $eligible = [
        ['key' => '_molavi_sale_offer_expires_at', 'value' => time(), 'compare' => '>', 'type' => 'NUMERIC'],
        ['key' => '_molavi_catalog_state', 'value' => 'sell'],
    ];
    if ($meta) $eligible[] = $meta;
    return $eligible;
}

add_filter('woocommerce_product_query_meta_query', 'molavi_sale_offer_catalog_query');
add_filter('wp_sitemaps_posts_query_args', static function (array $query, string $type): array {
    if ($type === 'product') $query['meta_query'] = molavi_sale_offer_catalog_query($query['meta_query'] ?? []);
    return $query;
}, 10, 2);
function molavi_sale_offer_store_api_query(WP_Query $query): void
{
    if (array_intersect((array) $query->get('post_type'), ['product', 'product_variation'])) {
        $query->set('meta_query', molavi_sale_offer_catalog_query((array) $query->get('meta_query')));
    }
}
add_filter('woocommerce_product_is_visible', static function (bool $visible, int $id): bool {
    if (!$visible || !molavi_sale_offer_policy_active()) return $visible;
    $product = wc_get_product($id);
    return $product instanceof WC_Product && molavi_sale_offer_woo_allowed($product);
}, 10, 2);
add_action('template_redirect', static function (): void {
    if (!molavi_sale_offer_policy_active() || !function_exists('is_product')) return;
    if (is_product() || molavi_is_storefront_request() || is_product_taxonomy()) {
        nocache_headers();
        do_action('litespeed_control_set_nocache', 'Molavi price verification expires independently of the page cache');
    }
    if (!is_product() || current_user_can('manage_woocommerce')) return;
    $product = wc_get_product(get_queried_object_id());
    if (!$product instanceof WC_Product || molavi_sale_offer_woo_allowed($product)) return;
    $GLOBALS['wp_query']->set_404();
    status_header(404);
    nocache_headers();
}, 1);
add_filter('rest_request_before_callbacks', static function ($response, $handler, $request) {
    if (!molavi_sale_offer_policy_active()) return $response;
    if (preg_match('~^/wc/store/v[0-9]+/products(?:/collection-data)?$~D', $request->get_route())) {
        add_action('pre_get_posts', 'molavi_sale_offer_store_api_query');
        return $response;
    }
    if (!preg_match('~^/wc/store/v[0-9]+/products/([0-9]+)$~D', $request->get_route(), $matches)) return $response;
    $product = wc_get_product((int) $matches[1]);
    if ($product instanceof WC_Product && !molavi_sale_offer_woo_allowed($product)) {
        return new WP_Error('woocommerce_rest_product_invalid_id', 'Product not found.', ['status' => 404]);
    }
    return $response;
}, 10, 3);
add_filter('rest_request_after_callbacks', static function ($response, $handler, $request) {
    if (preg_match('~^/wc/store/v[0-9]+/products(?:/collection-data)?$~D', $request->get_route())) {
        remove_action('pre_get_posts', 'molavi_sale_offer_store_api_query');
    }
    return $response;
}, 10, 3);

/** Enforce verified-price lifetimes in both classic and Store API carts. */
function molavi_supplier_offer_is_purchasable(bool $purchasable, $product): bool
{
    if (!$purchasable || !$product instanceof WC_Product) { return $purchasable; }
    // A variant parent is purchasable only through a sellable variation;
    // each variation is then judged on its own evidence below.
    if ((string) $product->get_meta('_molavi_variant_group_key', true) !== ''
        && (string) $product->get_meta('_molavi_variant_label', true) === '') {
        return molavi_variant_sellable($product) !== [];
    }
    if (!molavi_sale_offer_woo_allowed($product)) return false;
    $catalogState=(string)$product->get_meta('_molavi_catalog_state', true);
    if ($catalogState !== '' && $catalogState !== 'sell') { return false; }
    $sourceId=(string)$product->get_meta('_molavi_supplier_offer_id', true);
    if ($sourceId === '') { return $purchasable; }
    if (function_exists('molavi_domain_storefront_permits_sale') && !molavi_domain_storefront_permits_sale($sourceId)) return false;
    $state=(string)$product->get_meta('_molavi_supplier_price_state', true);
    $verified=strtotime((string)$product->get_meta('_molavi_supplier_price_verified_at', true));
    $age=$verified === false ? -1 : time() - $verified;
    return in_array($state,['current','warning'],true) && $age >= 0 && $age < (14 * DAY_IN_SECONDS);
}
add_filter('woocommerce_is_purchasable','molavi_supplier_offer_is_purchasable',10,2);

function molavi_mark_product_held(int $productId, array $clean): bool
{
    $changed = (bool) update_post_meta($productId, '_molavi_catalog_state', 'hold');
    if (isset($clean['sale_offer_expires_at'])) $changed = (bool) update_post_meta($productId, '_molavi_sale_offer_expires_at', 0) || $changed;
    if ($clean['market_image_id'] && (int) get_post_thumbnail_id($productId) !== $clean['market_image_id']
        && set_post_thumbnail($productId, $clean['market_image_id'])) {
        update_post_meta($productId, '_molavi_owner_market_image_id', $clean['market_image_id']);
        delete_post_meta($productId, '_molavi_image_id');
        $changed = true;
    }
    if (!empty($clean['imported_image_id']) && !$clean['market_image_id']
        && (int) get_post_thumbnail_id($productId) !== $clean['imported_image_id']
        && set_post_thumbnail($productId, $clean['imported_image_id'])) {
        update_post_meta($productId, '_molavi_imported_image_id', $clean['imported_image_id']);
        delete_post_meta($productId, '_molavi_image_id');
        $changed = true;
    }
    $changed = (bool) update_post_meta($productId, '_molavi_supplier_availability', $clean['supplier_availability']) || $changed;
    if ($clean['source_record_id'] !== '') {
        $changed = (bool) update_post_meta($productId, '_molavi_supplier_offer_id', $clean['source_record_id']) || $changed;
        $changed = (bool) update_post_meta($productId, '_molavi_supplier_price_state', $clean['supplier_price_state']) || $changed;
        $changed = (bool) update_post_meta($productId, '_molavi_supplier_price_verified_at', $clean['supplier_price_verified_at']) || $changed;
    }
    return $changed;
}

function molavi_product_is_hidden(int $productId): bool
{
    $product = wc_get_product($productId);
    return $product instanceof WC_Product
        && $product->get_status() === 'draft'
        && $product->get_catalog_visibility() === 'hidden'
        && $product->get_stock_status() === 'outofstock';
}

function molavi_hide_product(int $productId): bool
{
    $product = wc_get_product($productId);
    if (!$product instanceof WC_Product) {
        return false;
    }
    if (molavi_product_is_hidden($productId)) {
        return false;
    }
    $product->set_status('draft');
    $product->set_catalog_visibility('hidden');
    $product->set_stock_status('outofstock');
    $saved = $product->save();
    if (!$saved) { return false; }
    $verified = wc_get_product($productId);
    return $verified instanceof WC_Product
        && $verified->get_status() === 'draft'
        && $verified->get_catalog_visibility() === 'hidden'
        && $verified->get_stock_status() === 'outofstock';
}

function molavi_receive_images(array $payload): array
{
    $queue = molavi_image_queue();
    $attached = 0;
    $images = $payload['images'] ?? [];
    if (is_array($images)) {
        foreach (array_slice($images, 0, 4) as $image) {
            if (!is_array($image)) {
                continue;
            }
            $productId = (int) ($image['product'] ?? 0);
            $file = (string) ($image['file'] ?? '');
            if (!molavi_store_image($productId, $file, (string) ($image['data'] ?? ''), (string) ($image['mime'] ?? ''))) {
                continue;
            }
            $attached++;
            $queue = array_values(array_filter($queue, static function (array $item) use ($productId, $file): bool {
                return (int) ($item['product'] ?? 0) !== $productId || (string) ($item['file'] ?? '') !== $file;
            }));
        }
    }
    $skips = $payload['skip'] ?? [];
    if (is_array($skips)) {
        foreach ($skips as $skip) {
            if (!is_array($skip)) {
                continue;
            }
            $productId = (int) ($skip['product'] ?? 0);
            $file = (string) ($skip['file'] ?? '');
            $moved = null;
            $rest = [];
            foreach ($queue as $item) {
                if ($moved === null && (int) ($item['product'] ?? 0) === $productId && (string) ($item['file'] ?? '') === $file) {
                    $moved = $item;
                    continue;
                }
                $rest[] = $item;
            }
            if ($moved !== null) {
                $rest[] = $moved;
            }
            $queue = $rest;
        }
    }
    // A dropped image is gone for good (its file returned 404/410 from the
    // reference server), so it leaves the queue instead of cycling to the
    // back of it. A fresh supplier message brings a new file id, which is
    // not on the dead list and is queued normally.
    $drops = $payload['drop'] ?? [];
    if (is_array($drops)) {
        foreach ($drops as $drop) {
            if (!is_array($drop)) {
                continue;
            }
            $productId = (int) ($drop['product'] ?? 0);
            $file = (string) ($drop['file'] ?? '');
            $queue = array_values(array_filter($queue, static function (array $item) use ($productId, $file): bool {
                return (int) ($item['product'] ?? 0) !== $productId || (string) ($item['file'] ?? '') !== $file;
            }));
        }
    }
    update_option('molavi_image_queue', $queue, false);
    if ($attached > 0) {
        molavi_purge_shop_cache();
    }
    return [
        'ok' => true,
        'attached' => $attached,
        'images_left' => count($queue),
        'pending' => molavi_image_pending(1),
    ];
}

function molavi_dead_image_files(): array
{
    $files = get_option('molavi_dead_image_files', []);
    if (!is_array($files)) {
        return [];
    }
    $clean = [];
    foreach ($files as $file) {
        if (is_string($file) && preg_match('/^[A-Za-z0-9_-]{8,300}$/', $file)) {
            $clean[$file] = true;
        }
    }
    return $clean;
}

function molavi_mark_image_dead(string $file): void
{
    if (!preg_match('/^[A-Za-z0-9_-]{8,300}$/', $file)) {
        return;
    }
    $files = molavi_dead_image_files();
    if (isset($files[$file])) {
        return;
    }
    $files[$file] = true;
    update_option('molavi_dead_image_files', array_slice(array_keys($files), -200), false);
    molavi_clear_image_404_suspect($file);
}

// Dead-list re-validation (round-3 follow-up, 2026-11-28): the R3
// two-strike rule governs only NEW 404s. Files marked dead before R3
// were condemned on a SINGLE 404, and a dead file is never fetched
// again (apply excludes dead files from the image queue), so a transient
// 404 from the heavy publish night could never clear — the list is
// append-only and permanent by construction, and the /media/file
// endpoint 404s for every failure, so the marking itself proves
// nothing about whether the file is really gone. These helpers bound
// the re-check: a dead file referenced by a current product is
// re-fetched at most once per MOLAVI_DEAD_IMAGE_RECHECK_SECONDS, at
// most MOLAVI_DEAD_IMAGE_RECHECK_PER_RUN files per publish run. A 200
// with bytes un-marks the file (same evidence standard R3 already uses
// for suspects); a 404/410 keeps it dead. Nothing is un-marked on a
// 404, and no hold is ever resolved here — the next publish run
// re-queues a cleared file through the normal attach path.
const MOLAVI_DEAD_IMAGE_RECHECK_SECONDS = 7 * 86400;
const MOLAVI_DEAD_IMAGE_RECHECK_PER_RUN = 2;

function molavi_clear_image_dead(string $file): void
{
    if (!preg_match('/^[A-Za-z0-9_-]{8,300}$/', $file)) {
        return;
    }
    $files = molavi_dead_image_files();
    if (!isset($files[$file])) {
        return;
    }
    unset($files[$file]);
    update_option('molavi_dead_image_files', array_keys($files), false);
    if (function_exists('molavi_clear_image_404_suspect')) {
        molavi_clear_image_404_suspect($file);
    }
}

function molavi_dead_image_rechecks(): array
{
    $stamps = get_option('molavi_dead_image_rechecks', []);
    if (!is_array($stamps)) {
        return [];
    }
    $clean = [];
    foreach ($stamps as $file => $at) {
        if (is_string($file) && preg_match('/^[A-Za-z0-9_-]{8,300}$/', $file)) {
            $clean[$file] = (int) $at;
        }
    }
    return $clean;
}

function molavi_note_dead_image_recheck(string $file, int $now): void
{
    if (!preg_match('/^[A-Za-z0-9_-]{8,300}$/', $file)) {
        return;
    }
    $stamps = molavi_dead_image_rechecks();
    $stamps[$file] = $now;
    update_option('molavi_dead_image_rechecks', array_slice($stamps, -200, 200, true), false);
}

// Pure decision: is this dead file due a re-validation fetch? Due when
// it was never re-checked, or the last re-check is at least a full
// interval old. An invalid file id is never due.
function molavi_dead_image_recheck_due(string $file, int $now, array $rechecks): bool
{
    if (!preg_match('/^[A-Za-z0-9_-]{8,300}$/', $file)) {
        return false;
    }
    if (!isset($rechecks[$file])) {
        return true;
    }
    return ($now - (int) $rechecks[$file] >= MOLAVI_DEAD_IMAGE_RECHECK_SECONDS);
}

// First-seen 404s for reference-server images, awaiting a confirming
// second 404 on a later run (FIX-R3, round 2). The media endpoint returns
// 404 for EVERY failure — a missing file, a Telegram timeout, a rate
// limit, a server restart — so a single 404 must not permanently condemn
// the file: 12 files were marked dead in one night of heavy publish runs
// (image-broken holds 2 → 14) with no way to tell a transient 404 from a
// file that is really gone. The suspect map is file id => first-404 unix
// time; a suspect is re-fetched on the next publish run, and only a 404
// at least an hour after the first sighting confirms death.
function molavi_suspect_image_files(): array
{
    $files = get_option('molavi_image_404_suspects', []);
    if (!is_array($files)) {
        return [];
    }
    $clean = [];
    foreach ($files as $file => $at) {
        if (is_string($file) && preg_match('/^[A-Za-z0-9_-]{8,300}$/', $file) && is_numeric($at)) {
            $clean[$file] = (int) $at;
        }
    }
    return $clean;
}

function molavi_note_image_404_suspect(string $file, int $now): void
{
    if (!preg_match('/^[A-Za-z0-9_-]{8,300}$/', $file)) {
        return;
    }
    $files = molavi_suspect_image_files();
    if (isset($files[$file])) {
        return;
    }
    $files[$file] = $now;
    update_option('molavi_image_404_suspects', array_slice($files, -200, 200, true), false);
}

function molavi_clear_image_404_suspect(string $file): void
{
    $files = molavi_suspect_image_files();
    if (!isset($files[$file])) {
        return;
    }
    unset($files[$file]);
    update_option('molavi_image_404_suspects', $files, false);
}

const MOLAVI_IMAGE_404_CONFIRM_SECONDS = 3600;

// Decide a 404 from the reference server: 'suspect' records a first
// sighting and defers; 'dead' confirms (a 404 at least an hour after the
// first sighting). Pure decision on the suspect map, so it is
// unit-testable without HTTP.
function molavi_image_404_outcome(string $file, int $now, array $suspects): string
{
    if (!preg_match('/^[A-Za-z0-9_-]{8,300}$/', $file)) {
        return 'suspect';
    }
    if (!isset($suspects[$file])) {
        return 'suspect';
    }
    return ($now - (int) $suspects[$file] >= MOLAVI_IMAGE_404_CONFIRM_SECONDS) ? 'dead' : 'suspect';
}

function molavi_image_queue(): array
{
    $queue = get_option('molavi_image_queue', []);
    if (!is_array($queue)) {
        return [];
    }
    $clean = [];
    foreach ($queue as $item) {
        if (!is_array($item)) {
            continue;
        }
        $productId = (int) ($item['product'] ?? 0);
        $file = (string) ($item['file'] ?? '');
        if ($productId > 0 && $file !== '') {
            $clean[] = ['product' => $productId, 'file' => $file];
        }
    }
    return $clean;
}

function molavi_image_pending(int $limit): array
{
    return array_slice(molavi_image_queue(), 0, max(0, $limit));
}

function molavi_store_image(int $productId, string $fileId, string $data, string $mime): bool
{
    if ($productId <= 0 || !preg_match('/^[A-Za-z0-9_-]{8,300}$/', $fileId)) {
        return false;
    }
    // Fail closed (slice 3b): an image may only attach to a real
    // WooCommerce product managed by Molavi. Without this, a payload
    // naming any post id (a page, another plugin's post) would get a
    // featured image set on it, and a payload naming a product id that
    // does not exist would silently burn the bytes.
    $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
    if (!$product instanceof WC_Product) {
        error_log('[molavi-sync] store_image_unknown_product product=' . $productId);
        return false;
    }
    $managed = (string) get_post_meta($productId, '_molavi_source_id', true) !== ''
        || (string) get_post_meta($productId, '_molavi_supplier_offer_id', true) !== '';
    if (!$managed) {
        error_log('[molavi-sync] store_image_unmanaged_product product=' . $productId);
        return false;
    }
    if ((int) get_post_meta($productId, '_molavi_owner_market_image_id', true) > 0) {
        return true;
    }
    if ((string) get_post_meta($productId, '_molavi_image_id', true) === $fileId && (int) get_post_thumbnail_id($productId) > 0) {
        molavi_clear_image_404_suspect($fileId);
        molavi_clear_image_dead($fileId);
        return true;
    }
    $raw = base64_decode($data, true);
    if (!is_string($raw) || strlen($raw) < 32 || strlen($raw) > 4000000) {
        return false;
    }
    $ext = '';
    if (str_starts_with($raw, "\xFF\xD8\xFF")) {
        $ext = 'jpg';
    } elseif (str_starts_with($raw, "\x89PNG")) {
        $ext = 'png';
    } elseif (str_starts_with($raw, 'RIFF') && substr($raw, 8, 4) === 'WEBP') {
        $ext = 'webp';
    }
    if ($ext === '' || ($mime !== '' && !str_starts_with($mime, 'image/'))) {
        return false;
    }
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $tmp = wp_tempnam('molavi');
    if (!is_string($tmp) || file_put_contents($tmp, $raw) === false) {
        return false;
    }
    $attachmentId = media_handle_sideload([
        'name' => 'molavi-' . substr(md5($fileId), 0, 12) . '.' . $ext,
        'tmp_name' => $tmp,
    ], $productId, get_the_title($productId));
    if (is_wp_error($attachmentId)) {
        @unlink($tmp);
        return false;
    }
    set_post_thumbnail($productId, (int) $attachmentId);
    update_post_meta($productId, '_molavi_image_id', $fileId);
    molavi_clear_image_404_suspect($fileId);
    molavi_clear_image_dead($fileId);
    return true;
}

function molavi_purge_shop_cache(): void
{
    if (function_exists('litespeed_purge_all')) {
        litespeed_purge_all();
    }
    if (function_exists('rocket_clean_domain')) {
        rocket_clean_domain();
    }
}
