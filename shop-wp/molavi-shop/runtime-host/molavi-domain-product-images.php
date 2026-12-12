<?php
/** Product thumbnails in WordPress media — thumbnail fix (2026-12-01).
 *
 * Why: the dashboard cards carry a Telegram image_file_id and render it
 * through the host's /media/file/<id>, which asks Telegram with the
 * staging bot's token. A Telegram file_id only works for the bot that
 * received the photo; these ids came from the supplier-channel harvest,
 * not from this bot — so Telegram answers 400 "wrong file_id" for most
 * of them (10 of 12 distinct ids fail, 125 of 127 requests 404 since
 * Nov 28) and the card silently swaps in the letter badge. The photos
 * are not lost: 138 of 141 products still carry an image_file_id.
 *
 * Fix: fetch each photo once through a working route and store it in
 * WordPress media. The card then uses the WP media URL and stops
 * depending on Telegram's per-bot file ids. The /media/file route
 * stays as the fallback for products with no stored media.
 *
 * Dedupe (owner direction 2026-12-01 ~17:31): one WP media attachment
 * per unique photo, reused by every card that references it. The key
 * is Telegram's file_unique_id — unlike file_id it is stable across
 * bots and identical for the same media — so two products carrying the
 * same photo share one key. Where the unique id is missing, the key
 * falls back to the sha256 of the downloaded bytes, so re-uploads of
 * the same bytes under a different id still reuse one attachment.
 *
 * Boundaries (hard):
 * - Staging only; no prices touched anywhere.
 * - Fail-closed: a photo that cannot be fetched stays exactly as it
 *   is — the card keeps its current behaviour (letter badge), never an
 *   invented or placeholder image.
 * - This file never clears dead-image flags and never touches prices.
 *   Slice 4 (2026-12-12, god-permission call): an imported photo matched
 *   to the product's current post photo settles the dead-image hold —
 *   the settlement judgement lives in the projection / apply gate /
 *   admission arm; this file only supplies the matched-attachment
 *   evidence (molavi_domain_product_image_imported_attachment). No
 *   picture at all still means no publish, absolute.
 * - The fetch is an injected seam ($fetch callable returning bytes),
 *   exactly like the link check's fetch seam, so the live route can be
 *   swapped without touching the import, dedupe, or storage code.
 *   The live route is the HOST bridge (POST /pipeline/telegram-photo):
 *   the host fetches the post's t.me embed page, extracts the photo URL,
 *   downloads the bytes, and returns them base64. WP-direct fetching is
 *   DEAD on staging by policy — outbound HTTP is disabled site-wide
 *   (route probe 2026-12-01, Main chat: wp_remote_get returns
 *   molavi_staging_external_blocked; the host text route returns real
 *   post text, HTTP 200). A host outage is a transport failure: the
 *   product is retried after 24h, never failed on the card.
 *
 * Storage (WP options, no new tables):
 * - molavi_product_image_media: dedupe-key => ['attachment_id','url',
 *   'file_id','unique_id','sha256','imported_at']. Two keys may point
 *   at one attachment (tg:<unique_id> and sha256:<hash>).
 * - molavi_product_image_by_product: product_id => ['key','file_id',
 *   'unique_id','attachment_id','url','imported_at']. The card lookup
 *   only trusts an entry whose file_id/unique_id still match the
 *   product's current ones; a changed photo re-imports on the next tick.
 * - molavi_product_image_failures: product_id => ['code','at'] for the
 *   last failed import; a failed product is not retried for 24h so a
 *   broken route cannot burn fetch attempts every minute.
 */
declare(strict_types=1);

const MOLAVI_PRODUCT_IMAGE_MEDIA_OPTION = 'molavi_product_image_media';
const MOLAVI_PRODUCT_IMAGE_BY_PRODUCT_OPTION = 'molavi_product_image_by_product';
const MOLAVI_PRODUCT_IMAGE_FAILURES_OPTION = 'molavi_product_image_failures';
const MOLAVI_PRODUCT_IMAGE_TICK_PER_RUN = 3;
const MOLAVI_PRODUCT_IMAGE_RETRY_SECONDS = 86400;
const MOLAVI_PRODUCT_IMAGE_MAX_BYTES = 8000000;
const MOLAVI_PRODUCT_IMAGE_MIN_BYTES = 1024;

/** Dedupe key for one photo. Unique id wins; bytes hash is the fallback. */
function molavi_domain_product_image_dedupe_key(?string $uniqueId, ?string $bytes): string
{
    $unique = (string) ($uniqueId ?? '');
    if ($unique !== '' && preg_match('/^[A-Za-z0-9_-]{1,128}$/', $unique)) {
        return 'tg:' . $unique;
    }
    if (is_string($bytes) && $bytes !== '') {
        return 'sha256:' . hash('sha256', $bytes);
    }
    return '';
}

/** Image extension from magic bytes, or null when not a photo. Same
 * magic-byte evidence standard as molavi_store_image. */
function molavi_domain_product_image_bytes_extension(string $bytes): ?string
{
    $len = strlen($bytes);
    if ($len < MOLAVI_PRODUCT_IMAGE_MIN_BYTES || $len > MOLAVI_PRODUCT_IMAGE_MAX_BYTES) {
        return null;
    }
    if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
        return 'jpg';
    }
    if (str_starts_with($bytes, "\x89PNG")) {
        return 'png';
    }
    if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
        return 'webp';
    }
    return null;
}

/** Read + clean the attachment registry (dedupe-key => entry). */
function molavi_domain_product_image_media_map(): array
{
    $map = function_exists('get_option') ? get_option(MOLAVI_PRODUCT_IMAGE_MEDIA_OPTION, []) : [];
    if (!is_array($map)) {
        return [];
    }
    $clean = [];
    foreach ($map as $key => $entry) {
        if (!is_string($key) || $key === '' || !is_array($entry)) {
            continue;
        }
        $attachment = (int) ($entry['attachment_id'] ?? 0);
        $url = (string) ($entry['url'] ?? '');
        if ($attachment <= 0 || !str_starts_with($url, 'http')) {
            continue;
        }
        $clean[$key] = [
            'attachment_id' => $attachment,
            'url' => $url,
            'file_id' => (string) ($entry['file_id'] ?? ''),
            'unique_id' => (string) ($entry['unique_id'] ?? ''),
            'sha256' => (string) ($entry['sha256'] ?? ''),
            'imported_at' => (int) ($entry['imported_at'] ?? 0),
        ];
    }
    return $clean;
}

function molavi_domain_product_image_save_media_map(array $map): void
{
    if (function_exists('update_option')) {
        update_option(MOLAVI_PRODUCT_IMAGE_MEDIA_OPTION, $map, false);
    }
}

/** Read + clean the per-product map (product_id => entry). */
function molavi_domain_product_image_by_product(): array
{
    $map = function_exists('get_option') ? get_option(MOLAVI_PRODUCT_IMAGE_BY_PRODUCT_OPTION, []) : [];
    if (!is_array($map)) {
        return [];
    }
    $clean = [];
    foreach ($map as $productId => $entry) {
        if (!is_string($productId) || $productId === '' || !is_array($entry)) {
            continue;
        }
        $url = (string) ($entry['url'] ?? '');
        if ((int) ($entry['attachment_id'] ?? 0) <= 0 || !str_starts_with($url, 'http')) {
            continue;
        }
        $clean[$productId] = [
            'key' => (string) ($entry['key'] ?? ''),
            'file_id' => (string) ($entry['file_id'] ?? ''),
            'unique_id' => (string) ($entry['unique_id'] ?? ''),
            'attachment_id' => (int) $entry['attachment_id'],
            'url' => $url,
            'imported_at' => (int) ($entry['imported_at'] ?? 0),
        ];
    }
    return $clean;
}

function molavi_domain_product_image_save_by_product(array $map): void
{
    if (function_exists('update_option')) {
        update_option(MOLAVI_PRODUCT_IMAGE_BY_PRODUCT_OPTION, $map, false);
    }
}

/** Last import failures (product_id => ['code','at']). */
function molavi_domain_product_image_failures(): array
{
    $failures = function_exists('get_option') ? get_option(MOLAVI_PRODUCT_IMAGE_FAILURES_OPTION, []) : [];
    if (!is_array($failures)) {
        return [];
    }
    $clean = [];
    foreach ($failures as $productId => $entry) {
        if (!is_string($productId) || $productId === '' || !is_array($entry)) {
            continue;
        }
        $clean[$productId] = ['code' => (string) ($entry['code'] ?? ''), 'at' => (int) ($entry['at'] ?? 0)];
    }
    return $clean;
}

function molavi_domain_product_image_note_failure(string $productId, string $code, int $now): void
{
    $failures = molavi_domain_product_image_failures();
    $failures[$productId] = ['code' => $code, 'at' => $now];
    if (function_exists('update_option')) {
        update_option(MOLAVI_PRODUCT_IMAGE_FAILURES_OPTION, array_slice($failures, -200, 200, true), false);
    }
}

function molavi_domain_product_image_clear_failure(string $productId): void
{
    $failures = molavi_domain_product_image_failures();
    if (!isset($failures[$productId])) {
        return;
    }
    unset($failures[$productId]);
    if (function_exists('update_option')) {
        update_option(MOLAVI_PRODUCT_IMAGE_FAILURES_OPTION, $failures, false);
    }
}

/** Pure decision: is this product due an import retry? Due when it has
 * no stored media, or the stored media is for a different photo, and
 * its last failure (if any) is at least a full retry interval old. */
function molavi_domain_product_image_import_due(string $productId, string $fileId, string $uniqueId, array $byProduct, array $failures, int $now): bool
{
    if ($fileId === '' || !preg_match('/^[A-Za-z0-9_-]{8,300}$/', $fileId)) {
        return false;
    }
    $entry = $byProduct[$productId] ?? null;
    if (is_array($entry) && $entry['file_id'] === $fileId && $entry['unique_id'] === $uniqueId) {
        return false;
    }
    $failure = $failures[$productId] ?? null;
    if (is_array($failure) && ($now - (int) $failure['at'] < MOLAVI_PRODUCT_IMAGE_RETRY_SECONDS)) {
        return false;
    }
    return true;
}

/** Stored WP media URL for a product, or '' when none is stored for
 * the product's CURRENT photo. A changed photo returns '' so the next
 * tick re-imports; it never serves a stale photo. */
function molavi_domain_product_image_url_for_product(string $productId, string $fileId = '', string $uniqueId = ''): string
{
    if ($productId === '') {
        return '';
    }
    $byProduct = molavi_domain_product_image_by_product();
    $entry = $byProduct[$productId] ?? null;
    if (!is_array($entry)) {
        return '';
    }
    if ($fileId !== '' && $entry['file_id'] !== '' && $entry['file_id'] !== $fileId) {
        return '';
    }
    if ($uniqueId !== '' && $entry['unique_id'] !== '' && $entry['unique_id'] !== $uniqueId) {
        return '';
    }
    return (string) $entry['url'];
}

/** Slice 4 settlement evidence (pure): the WP-media attachment id of an
 * imported photo matched to the product's CURRENT post photo, or 0.
 * Matched means the by-product entry was imported for exactly this
 * file_id (the same supplier post photo the sheet still references),
 * with a real attachment and URL stored. A changed photo, a missing
 * entry, or an entry without an attachment settles nothing — the
 * dead-image hold stands. This is the one judgement the projection,
 * the apply gate, the admission arm and the price-state photo
 * dimension all share, so they can never disagree. */
function molavi_domain_product_image_imported_attachment(string $productId, string $fileId, array $byProduct): int
{
    if ($productId === '' || $fileId === '' || !preg_match('/^[A-Za-z0-9_-]{8,300}$/', $fileId)) {
        return 0;
    }
    $entry = $byProduct[$productId] ?? null;
    if (!is_array($entry) || (string) ($entry['file_id'] ?? '') !== $fileId) {
        return 0;
    }
    $attachmentId = (int) ($entry['attachment_id'] ?? 0);
    if ($attachmentId <= 0 || trim((string) ($entry['url'] ?? '')) === '') {
        return 0;
    }
    return $attachmentId;
}

/** Record one imported photo in both maps. Both keys (unique id and
 * content hash) point at the same attachment when both are known. */
function molavi_domain_product_image_record(int $attachmentId, string $url, string $productId, string $fileId, string $uniqueId, string $sha256, int $now): void
{
    $map = molavi_domain_product_image_media_map();
    $entry = [
        'attachment_id' => $attachmentId,
        'url' => $url,
        'file_id' => $fileId,
        'unique_id' => $uniqueId,
        'sha256' => $sha256,
        'imported_at' => $now,
    ];
    $uniqueKey = molavi_domain_product_image_dedupe_key($uniqueId, null);
    if ($uniqueKey !== '') {
        $map[$uniqueKey] = $entry;
    }
    $hashKey = 'sha256:' . $sha256;
    if ($sha256 !== '') {
        $map[$hashKey] = $entry;
    }
    molavi_domain_product_image_save_media_map($map);
    $byProduct = molavi_domain_product_image_by_product();
    $byProduct[$productId] = [
        'key' => $uniqueKey !== '' ? $uniqueKey : $hashKey,
        'file_id' => $fileId,
        'unique_id' => $uniqueId,
        'attachment_id' => $attachmentId,
        'url' => $url,
        'imported_at' => $now,
    ];
    molavi_domain_product_image_save_by_product($byProduct);
    molavi_domain_product_image_clear_failure($productId);
}

/** Import one product's photo into WP media.
 * $product: ['product_id','name','image_file_id','image_file_unique_id','source_post_url'].
 * $fetch: fn(array $product): ['bytes'=>string,'mime'=>string] or ['error'=>string].
 * Returns ['ok'=>bool,'url'=>string,'reused'=>bool,'code'=>string].
 * Fail-closed throughout: any failure returns ok=false and changes no
 * stored state (except the failure note, which only gates retries).
 * Never clears dead-image flags, never touches holds or prices. */
function molavi_domain_product_image_import(array $product, callable $fetch): array
{
    $productId = (string) ($product['product_id'] ?? '');
    $fileId = (string) ($product['image_file_id'] ?? '');
    $uniqueId = (string) ($product['image_file_unique_id'] ?? '');
    $now = time();
    if ($productId === '' || $fileId === '' || !preg_match('/^[A-Za-z0-9_-]{8,300}$/', $fileId)) {
        return ['ok' => false, 'url' => '', 'reused' => false, 'code' => 'no_image'];
    }
    $existing = molavi_domain_product_image_url_for_product($productId, $fileId, $uniqueId);
    if ($existing !== '') {
        return ['ok' => true, 'url' => $existing, 'reused' => true, 'code' => 'already_stored'];
    }
    // Dedupe by unique id BEFORE fetching: the same photo under a
    // different file id needs no second download at all.
    $uniqueKey = molavi_domain_product_image_dedupe_key($uniqueId, null);
    if ($uniqueKey !== '') {
        $map = molavi_domain_product_image_media_map();
        if (isset($map[$uniqueKey])) {
            $hit = $map[$uniqueKey];
            molavi_domain_product_image_record(
                (int) $hit['attachment_id'], (string) $hit['url'],
                $productId, $fileId, $uniqueId, (string) $hit['sha256'], $now
            );
            return ['ok' => true, 'url' => (string) $hit['url'], 'reused' => true, 'code' => 'dedupe_hit'];
        }
    }
    try {
        $fetched = $fetch($product);
    } catch (Throwable $e) {
        molavi_domain_product_image_note_failure($productId, 'fetch_failed', $now);
        return ['ok' => false, 'url' => '', 'reused' => false, 'code' => 'fetch_failed'];
    }
    if (!is_array($fetched) || !isset($fetched['bytes']) || !is_string($fetched['bytes'])) {
        // Keep the specific fetch error in the failure note (transport
        // vs host:no_photo) so the post-deploy report can tell a host
        // outage apart from per-photo failures; the return code stays
        // the stable 'fetch_failed'.
        $note = 'fetch_failed';
        if (is_array($fetched) && is_string($fetched['error'] ?? null)) {
            $specific = preg_replace('/[^A-Za-z0-9_:-]/', '', (string) $fetched['error']);
            if (is_string($specific) && $specific !== '') {
                $note = 'fetch:' . $specific;
            }
        }
        molavi_domain_product_image_note_failure($productId, $note, $now);
        return ['ok' => false, 'url' => '', 'reused' => false, 'code' => 'fetch_failed'];
    }
    $bytes = $fetched['bytes'];
    $ext = molavi_domain_product_image_bytes_extension($bytes);
    if ($ext === null) {
        molavi_domain_product_image_note_failure($productId, 'invalid_bytes', $now);
        return ['ok' => false, 'url' => '', 'reused' => false, 'code' => 'invalid_bytes'];
    }
    $sha256 = hash('sha256', $bytes);
    $map = molavi_domain_product_image_media_map();
    // Content-hash dedupe: same bytes under a different (or missing)
    // unique id still reuse the one attachment.
    $hashKey = 'sha256:' . $sha256;
    if (isset($map[$hashKey])) {
        $hit = $map[$hashKey];
        molavi_domain_product_image_record(
            (int) $hit['attachment_id'], (string) $hit['url'],
            $productId, $fileId, $uniqueId, $sha256, $now
        );
        return ['ok' => true, 'url' => (string) $hit['url'], 'reused' => true, 'code' => 'dedupe_hit'];
    }
    // The sideload helpers live in wp-admin/includes, which a non-admin
    // context (WP-Cron tick, wp-load probe) never loads — without them
    // the guard below fails closed on every import (Gap 3, 2026-12-01:
    // Beer re-proof returned sideload_unavailable with the fetch leg
    // proven working). Load them here first, the same pattern as
    // molavi_domain_market_adopt_photo (market-sources.php:228-230).
    // require_once, so an admin context that already loaded them is
    // unaffected; if ABSPATH is somehow undefined the guard below
    // still fails closed exactly as before.
    if (defined('ABSPATH')) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
    }
    if (!function_exists('media_handle_sideload') || !function_exists('wp_get_attachment_url') || !function_exists('wp_tempnam')) {
        molavi_domain_product_image_note_failure($productId, 'sideload_unavailable', $now);
        return ['ok' => false, 'url' => '', 'reused' => false, 'code' => 'sideload_unavailable'];
    }
    $tmp = wp_tempnam('molavi-product');
    if (!is_string($tmp) || file_put_contents($tmp, $bytes) === false) {
        molavi_domain_product_image_note_failure($productId, 'sideload_failed', $now);
        return ['ok' => false, 'url' => '', 'reused' => false, 'code' => 'sideload_failed'];
    }
    $title = trim((string) ($product['name'] ?? ''));
    $attachmentId = media_handle_sideload([
        'name' => 'molavi-product-' . substr($sha256, 0, 12) . '.' . $ext,
        'tmp_name' => $tmp,
    ], 0, $title !== '' ? $title : 'Molavi product photo');
    if (is_wp_error($attachmentId)) {
        @unlink($tmp);
        molavi_domain_product_image_note_failure($productId, 'sideload_failed', $now);
        return ['ok' => false, 'url' => '', 'reused' => false, 'code' => 'sideload_failed'];
    }
    $url = (string) wp_get_attachment_url((int) $attachmentId);
    if ($url === '' || !str_starts_with($url, 'http')) {
        molavi_domain_product_image_note_failure($productId, 'sideload_failed', $now);
        return ['ok' => false, 'url' => '', 'reused' => false, 'code' => 'sideload_failed'];
    }
    molavi_domain_product_image_record((int) $attachmentId, $url, $productId, $fileId, $uniqueId, $sha256, $now);
    return ['ok' => true, 'url' => $url, 'reused' => false, 'code' => 'imported'];
}

/** Host-bridge fetch: ask the host for the post's photo bytes.
 * POST /pipeline/telegram-photo via molavi_domain_telegram_photo_detailed
 * (molavi-domain-ai.php) — the host fetches the t.me embed page, extracts
 * the photo URL, downloads the bytes, and returns them base64, because
 * WordPress cannot fetch t.me itself on staging. Returns ['bytes','mime']
 * or ['error']. A failure here is fail-closed (no import, no state change
 * beyond the retry-backoff note); a host outage surfaces as a transport
 * error, never as a per-photo failure. */
function molavi_domain_product_image_fetch_via_host(array $product): array
{
    $url = trim((string) ($product['source_post_url'] ?? ''));
    if ($url === '' || !preg_match('~^https://t\.me/[A-Za-z0-9_]+/\d+$~', $url)) {
        return ['error' => 'no_source_url'];
    }
    if (!function_exists('molavi_domain_telegram_photo_detailed')) {
        return ['error' => 'bridge_unavailable'];
    }
    try {
        $result = molavi_domain_telegram_photo_detailed($url);
    } catch (Throwable $e) {
        return ['error' => 'fetch_failed'];
    }
    if (!is_array($result) || ($result['ok'] ?? false) !== true) {
        $code = is_string($result['code'] ?? null) ? (string) $result['code'] : 'photo_failed';
        $code = preg_replace('/[^A-Za-z0-9_:-]/', '', $code);
        if ($code === '' || $code === null) {
            $code = 'photo_failed';
        }
        $prefix = !empty($result['transport']) ? 'transport' : 'host';
        return ['error' => $prefix . ':' . $code];
    }
    $b64 = $result['bytes_b64'] ?? null;
    if (!is_string($b64) || $b64 === '') {
        return ['error' => 'host:bad_response'];
    }
    $bytes = base64_decode($b64, true);
    if (!is_string($bytes) || $bytes === '') {
        return ['error' => 'invalid_bytes'];
    }
    $mime = is_string($result['mime'] ?? null) ? (string) $result['mime'] : '';
    return ['bytes' => $bytes, 'mime' => $mime !== '' ? $mime : 'image/jpeg'];
}

/** Product id for one projection row. The publisher projection
 * (molavi_domain_site_products) is a numerically-indexed list whose
 * rows carry NO product_id — they carry `id` = Woo SKU and
 * `source_record_id` = sheet Product ID. A row without product_id
 * therefore resolves to its source_record_id, never to the numeric
 * list index: recording an import under "0", "1", … would make the
 * card lookup by real product id never match and the tick drain
 * silently do nothing (Beer proof, 2026-12-01). */
function molavi_domain_product_image_row_product_id(array $row, $key): string
{
    $id = (string) ($row['product_id'] ?? '');
    if ($id !== '') {
        return $id;
    }
    $source = (string) ($row['source_record_id'] ?? '');
    if ($source !== '') {
        return $source;
    }
    return (string) $key;
}

/** Import due products from a projection list, capped per run.
 * $products: list of ['product_id','name','image_file_id',
 * 'image_file_unique_id','source_post_url'] (molavi_domain_site_products
 * rows keyed by product id are accepted too — the key is the id).
 * Publisher-shaped rows (no product_id, `id` = Woo SKU,
 * `source_record_id` = sheet Product ID) are accepted as well — the
 * product id resolves to source_record_id, never to the numeric list
 * index. The unique id is the one the projection carries from the
 * latest offer. $fetch defaults to the host-bridge fetch. Returns
 * counts + failures. */
function molavi_domain_product_image_import_tick(array $products, ?callable $fetch = null, int $limit = MOLAVI_PRODUCT_IMAGE_TICK_PER_RUN): array
{
    $fetch ??= 'molavi_domain_product_image_fetch_via_host';
    $now = time();
    $byProduct = molavi_domain_product_image_by_product();
    $failures = molavi_domain_product_image_failures();
    $imported = 0;
    $reused = 0;
    $failed = 0;
    $failureCodes = [];
    $done = 0;
    foreach ($products as $key => $row) {
        if ($done >= $limit) {
            break;
        }
        if (!is_array($row)) {
            continue;
        }
        $productId = molavi_domain_product_image_row_product_id($row, $key);
        $fileId = (string) ($row['image_file_id'] ?? '');
        $uniqueId = (string) ($row['image_file_unique_id'] ?? '');
        if (!molavi_domain_product_image_import_due($productId, $fileId, $uniqueId, $byProduct, $failures, $now)) {
            continue;
        }
        $done++;
        $result = molavi_domain_product_image_import([
            'product_id' => $productId,
            'name' => (string) ($row['name'] ?? ''),
            'image_file_id' => $fileId,
            'image_file_unique_id' => $uniqueId,
            'source_post_url' => (string) ($row['source_post_url'] ?? ''),
        ], $fetch);
        if ($result['ok'] && $result['reused']) {
            $reused++;
        } elseif ($result['ok']) {
            $imported++;
        } else {
            $failed++;
            $failureCodes[$productId] = (string) $result['code'];
        }
    }
    return ['imported' => $imported, 'reused' => $reused, 'failed' => $failed, 'failures' => $failureCodes];
}

/** The per-tick step, hooked on molavi_runtime_tick (every minute).
 * Own lock + try/catch so a failure here never breaks the tick. Reads
 * the projection (the same read the autopilot tick already pays) and
 * imports up to the per-run cap. */
function molavi_domain_product_image_tick(): void
{
    try {
        if (!function_exists('molavi_domain_sheets') || !function_exists('molavi_domain_site_products')) {
            return;
        }
        if (!add_option('molavi_product_image_tick_lock', time(), '', false)) {
            $locked = (int) get_option('molavi_product_image_tick_lock', 0);
            if (time() - $locked < 300) {
                return;
            }
            delete_option('molavi_product_image_tick_lock');
            if (!add_option('molavi_product_image_tick_lock', time(), '', false)) {
                return;
            }
        }
        try {
            $tables = molavi_domain_sheets(['Products', 'Offers'], false);
            $products = molavi_domain_site_products($tables);
            $result = molavi_domain_product_image_import_tick(is_array($products) ? $products : []);
            update_option('molavi_product_image_last_tick', ['at' => time()] + $result, false);
        } finally {
            delete_option('molavi_product_image_tick_lock');
        }
    } catch (Throwable $e) {
        error_log('[molavi] product_image_tick_pending');
    }
}

/** Duplicate groups among the current products.
 * By file_unique_id (primary — same media, stable across bots), and by
 * stored attachment (same bytes under different unique ids — re-encoded
 * or re-uploaded copies). A shared photo across different products can
 * also be a data issue, so both lists are reported, not just used for
 * dedupe. Returns ['by_unique_id'=>[...], 'by_attachment'=>[...]]. */
function molavi_domain_product_image_duplicates(array $products): array
{
    $byUnique = [];
    foreach ($products as $key => $row) {
        if (!is_array($row)) {
            continue;
        }
        $unique = (string) ($row['image_file_unique_id'] ?? '');
        if ($unique === '' || !preg_match('/^[A-Za-z0-9_-]{1,128}$/', $unique)) {
            continue;
        }
        $byUnique[$unique][] = [
            'product_id' => molavi_domain_product_image_row_product_id($row, $key),
            'name' => (string) ($row['name'] ?? ''),
        ];
    }
    $uniqueGroups = [];
    foreach ($byUnique as $unique => $members) {
        if (count($members) > 1) {
            $uniqueGroups[] = ['unique_id' => $unique, 'products' => $members];
        }
    }
    $byAttachment = [];
    $byProduct = molavi_domain_product_image_by_product();
    foreach ($byProduct as $productId => $entry) {
        $attachment = (int) $entry['attachment_id'];
        $byAttachment[$attachment]['attachment_id'] = $attachment;
        $byAttachment[$attachment]['url'] = (string) $entry['url'];
        $byAttachment[$attachment]['unique_ids'][] = (string) $entry['unique_id'];
        $byAttachment[$attachment]['products'][] = $productId;
    }
    $attachmentGroups = [];
    foreach ($byAttachment as $group) {
        $group['unique_ids'] = array_values(array_unique($group['unique_ids']));
        $group['products'] = array_values(array_unique($group['products']));
        if (count($group['products']) > 1) {
            $attachmentGroups[] = $group;
        }
    }
    return ['by_unique_id' => $uniqueGroups, 'by_attachment' => $attachmentGroups];
}

if (function_exists('add_action')) {
    add_action('molavi_runtime_tick', 'molavi_domain_product_image_tick');
}
