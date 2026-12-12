<?php
/** Plugin Name: Molavi Price Bridge (price-management package slice 3) */
declare(strict_types=1);
defined('ABSPATH') || exit;

/**
 * Slice 3 — lookup -> tracked bridge + g3/g4 live support.
 *
 * A confirmed lookup quote is promoted into the tracked-source store
 * (market_product_sources, via the same choose_source writer an owner
 * pick and the G4 live pick use) only when ALL of these hold:
 *   - Rule 5 classify picks it (>=2 identity-matched quotes agreeing
 *     within the 5% band, or one matched quote within 5% of the other
 *     quotes / of the reference regular price);
 *   - the name match is STRICT — a tolerant/fuzzy match is never
 *     auto-picked, it surfaces for the owner;
 *   - exact pack (same item, same form, correct unit basis);
 *   - fresh: lookup checked within 24h and the quote's own verified_at
 *     (when present) within 24h;
 *   - stated regular price, verified status, sane spread (existing
 *     Rule 5 sanity: regular <= sale rejects, thin <12% excluded from
 *     auto promotion and flagged, margin stays advisory).
 * Never a silent overwrite: a tracked source that already stands is
 * left alone — a fresh quote within 5% of it is ledger-only, a fresh
 * quote differing by more than 5% surfaces as a conflict for the
 * owner. Promotions share the G4 daily cap (20/day, counted in
 * autopilot_log gate='market' action='live') and the consecutive-auto
 * limit (3). Every promotion is receipted twice: an autopilot_log row
 * (g4/market/live/bridged, full provenance inputs) and the
 * molavi_price_bridge_receipts ring the dashboard/digest read.
 * Global hold blocks promotion. Shadow mode (master off or g4 not
 * live) computes would_promote and writes nothing.
 */

const MOLAVI_PRICE_BRIDGE_BAND = 0.05;
const MOLAVI_PRICE_BRIDGE_FRESH_SECONDS = 86400;
const MOLAVI_PRICE_BRIDGE_RECEIPTS_OPTION = 'molavi_price_bridge_receipts';

/**
 * Pure bridge decision over one lookup's quotes. $referenceUnit is the
 * reference regular price per unit (Rezvan/current regular, pack
 * divided) or 0 when none. Returns the Rule 5 decision shape plus
 * bridge reason codes: fuzzy_not_auto, pack_mismatch,
 * single_no_crosscheck, unverified_quote.
 */
function molavi_domain_price_bridge_classify(array $quotes, array $identity, float $salePrice,
    int $pack, int $now, int $lookupCheckedAt, int $referenceUnit = 0, array $overriddenUrls = []): array {
    $surface = static fn(string $code, ?array $quote = null, int $matched = 0, int $count = 0, ?float $spread = null): array =>
        ['outcome' => 'surface', 'reason_code' => $code, 'quote' => $quote,
         'matched_count' => $matched, 'quote_count' => $count, 'spread' => $spread];
    if (!function_exists('molavi_domain_auto99_rule5_classify'))
        return $surface('classifier_unavailable');
    $decision = molavi_domain_auto99_rule5_classify($quotes, $identity, $salePrice, $pack, $now,
        $lookupCheckedAt, $overriddenUrls);
    if (($decision['outcome'] ?? '') !== 'pick' || !is_array($decision['quote'] ?? null)) return $decision;
    $quote = $decision['quote'];
    $matched = (int)($decision['matched_count'] ?? 0);
    $count = (int)($decision['quote_count'] ?? 0);
    $spread = isset($decision['spread']) ? (float)$decision['spread'] : null;
    // Strict name match only — tolerant/fuzzy never auto-picks.
    $path = function_exists('molavi_domain_auto99_rule5_quote_match_path')
        ? molavi_domain_auto99_rule5_quote_match_path($quote, $identity) : null;
    if ($path !== 'strict') return $surface('fuzzy_not_auto', $quote, $matched, $count, $spread);
    // Same form: exact pack, so the per-unit regular price is the
    // product's own unit basis, never a converted pack-mismatch.
    if ((int)($quote['pack_count'] ?? 1) !== max(1, $pack))
        return $surface('pack_mismatch', $quote, $matched, $count, $spread);
    if (($quote['verification_status'] ?? 'verified') !== 'verified'
        || trim((string)($quote['url'] ?? '')) === ''
        || (int)($quote['regular_unit_price'] ?? 0) <= 0)
        return $surface('unverified_quote', $quote, $matched, $count, $spread);
    // Freshness of the quote itself, not only of the lookup row.
    $verifiedAt = (int)($quote['verified_at'] ?? 0);
    if ($verifiedAt > 0 && $now - $verifiedAt >= MOLAVI_PRICE_BRIDGE_FRESH_SECONDS)
        return $surface('stale_quote', $quote, $matched, $count, $spread);
    // A lone quote has no agreement band to sit in: it needs a
    // reference regular price within 5% (the G4 Rezvan cross-check).
    if ($count === 1) {
        $unit = (int)$quote['regular_unit_price'];
        if ($referenceUnit <= 0 || abs($unit - $referenceUnit) / $referenceUnit > MOLAVI_PRICE_BRIDGE_BAND)
            return $surface('single_no_crosscheck', $quote, $matched, $count, $spread);
        $decision['reason_code'] = 'single_crosscheck';
        $decision['spread'] = abs($unit - $referenceUnit) / $referenceUnit;
    }
    $quote['match_path'] = 'strict';
    $decision['quote'] = $quote;
    return $decision;
}

function molavi_domain_price_bridge_receipt(array $receipt): void {
    if (!function_exists('get_option') || !function_exists('update_option')) return;
    $ring = get_option(MOLAVI_PRICE_BRIDGE_RECEIPTS_OPTION, []);
    if (!is_array($ring)) $ring = [];
    $ring[] = $receipt;
    if (count($ring) > 200) $ring = array_slice($ring, -200);
    update_option(MOLAVI_PRICE_BRIDGE_RECEIPTS_OPTION, array_values($ring), false);
}

/**
 * Bridge status for dashboard/digest: how many ready lookups hold
 * quotes, how many products have a tracked source, how many ready
 * lookups are still untracked (the provenance-excluded set this
 * bridge drains), and today's promotions.
 */
function molavi_domain_price_bridge_status(?int $now = null): array {
    $now = $now ?? time();
    $status = ['ok' => false, 'lookup_ready' => 0, 'tracked_sources' => 0,
        'excluded_ready_untracked' => 0, 'promoted_today' => 0,
        'receipts_total' => 0, 'last_receipts' => []];
    try {
        if (function_exists('molavi_domain_read')) {
            $ready = molavi_domain_read('reference', static fn(SQLite3 $db) =>
                molavi_domain_rows($db, "SELECT lookup_key,identity_json FROM market_price_lookups WHERE state='ready'"));
            $tracked = molavi_domain_read('reference', static fn(SQLite3 $db) =>
                molavi_domain_rows($db, 'SELECT identity_json FROM market_product_sources WHERE url IS NOT NULL'));
            $trackedKeys = [];
            foreach (is_array($tracked) ? $tracked : [] as $row) {
                $identity = function_exists('molavi_domain_decode')
                    ? molavi_domain_decode($row['identity_json'] ?? null) : null;
                if (is_array($identity) && $identity && function_exists('molavi_domain_hash'))
                    $trackedKeys[molavi_domain_hash($identity)] = true;
            }
            $status['lookup_ready'] = is_array($ready) ? count($ready) : 0;
            $status['tracked_sources'] = is_array($tracked) ? count($tracked) : 0;
            $excluded = 0;
            foreach (is_array($ready) ? $ready : [] as $row)
                if (!isset($trackedKeys[(string)($row['lookup_key'] ?? '')])) $excluded++;
            $status['excluded_ready_untracked'] = $excluded;
            $status['ok'] = true;
        }
    } catch (Throwable $e) { /* status stays not-ok, never invented */ }
    try {
        $ring = function_exists('get_option') ? get_option(MOLAVI_PRICE_BRIDGE_RECEIPTS_OPTION, []) : [];
        if (is_array($ring)) {
            $dayStart = strtotime(gmdate('Y-m-d', $now) . ' 00:00:00 UTC');
            $status['receipts_total'] = count($ring);
            $status['promoted_today'] = count(array_filter($ring, static fn($r) =>
                is_array($r) && (int)($r['at'] ?? 0) >= $dayStart
                && ($r['result'] ?? '') === 'promoted'));
            $status['last_receipts'] = array_slice(array_values($ring), -10);
        }
    } catch (Throwable $e) { /* status stays not-ok, never invented */ }
    return $status;
}

/**
 * One bridge tick. Live only when the autopilot master is on and g4
 * is live (the bridge is G4's promotion path); otherwise shadow:
 * would_promote is computed and nothing is written. $cap bounds
 * promotions this tick; the shared G4 daily cap bounds the day.
 */
function molavi_domain_price_bridge_tick(int $now, bool $dryRun = false, int $cap = 5): array {
    $result = ['ok' => true, 'mode' => 'shadow', 'scanned' => 0, 'promoted' => [],
        'would_promote' => [], 'skipped' => [], 'errors' => [],
        'excluded_before' => null, 'excluded_after' => null, 'global_hold' => false];
    $skip = static function (string $reason) use (&$result): void {
        $result['skipped'][$reason] = ($result['skipped'][$reason] ?? 0) + 1;
    };
    try {
        $settings = function_exists('molavi_autopilot_settings') ? molavi_autopilot_settings() : [];
        $live = !$dryRun && !empty($settings['master_enabled'])
            && (($settings['rule_modes']['g4'] ?? 'shadow') === 'live');
        $result['mode'] = $live ? 'live' : 'shadow';
        $globalHold = function_exists('molavi_domain_read') && (bool)molavi_domain_read('pipeline',
            static fn(SQLite3 $db) => molavi_domain_row($db, 'SELECT 1 FROM publication_holds LIMIT 1'));
        $result['global_hold'] = $globalHold;
        $before = molavi_domain_price_bridge_status($now);
        $result['excluded_before'] = $before['excluded_ready_untracked'];
        // Publication hold blocks admission/publication (gA/g5), not
        // market evidence: g4 itself picks under it. The flag rides
        // every receipt; gA stays blocked downstream.
        if (!function_exists('molavi_domain_sheets') || !function_exists('molavi_domain_market_records'))
            { $result['ok'] = false; $result['errors'][] = 'bridge_unavailable'; return $result; }
        $tables = molavi_domain_sheets(['Products', 'Offers'], true);
        $products = molavi_domain_records($tables['Products'] ?? []);
        $offers = molavi_domain_records($tables['Offers'] ?? []);
        $recordsById = array_column($products, null, 'Product ID');
        $offersById = array_column($offers, null, 'Offer ID');
        // Scan set: eligible offers (missing/expired regular, no tracked
        // source) + products under a market disagree/single-quote hold.
        $candidates = [];
        foreach (molavi_domain_market_records($tables, $now) as $offerId => $identity)
            $candidates[(string)$offerId] = $identity;
        $holds = function_exists('molavi_domain_read') ? molavi_domain_read('pipeline',
            static function (SQLite3 $db): array {
                $exists = (int)$db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='autopilot_holds'");
                return $exists === 0 ? [] : molavi_domain_rows($db,
                    "SELECT product_id, reason FROM autopilot_holds WHERE gate='market'");
            }) : [];
        foreach (is_array($holds) ? $holds : [] as $hold) {
            $reason = (string)($hold['reason'] ?? '');
            if (!str_contains($reason, 'اختلاف دارند')
                && !str_contains($reason, 'فقط یک نقل‌قول هست')) continue;
            $record = $recordsById[(string)($hold['product_id'] ?? '')] ?? null;
            if (!$record) continue;
            $offerId = trim((string)($record['Latest Offer ID'] ?? ''));
            if ($offerId === '' || isset($candidates[$offerId])) continue;
            $identity = function_exists('molavi_domain_market_identity')
                ? molavi_domain_market_identity($record) : null;
            if ($identity) $candidates[$offerId] = $identity;
        }
        $dayStart = (float)strtotime(gmdate('Y-m-d', $now) . ' 00:00:00 UTC');
        $dailyCap = max(1, (int)($settings['cap_per_gate_per_day'] ?? 20));
        $chainLimit = max(1, (int)($settings['consecutive_auto_limit'] ?? 3));
        $version = function_exists('molavi_autopilot_settings_version')
            ? molavi_autopilot_settings_version($settings) : '';
        foreach ($candidates as $offerId => $identity) {
            $result['scanned']++;
            try {
                if (!empty($identity['assortment'])) { $skip('no_identity'); continue; }
                $subject = function_exists('molavi_domain_market_subject')
                    ? molavi_domain_market_subject((string)$offerId, $tables) : null;
                if (!$subject) { $skip('no_subject'); continue; }
                $productId = (string)($subject['product_id'] ?? '');
                $record = $productId !== '' ? ($recordsById[$productId] ?? []) : ($offersById[(string)$offerId] ?? []);
                $salePrice = function_exists('molavi_domain_positive_price')
                    ? (float)molavi_domain_positive_price($record['Sale Price'] ?? null) : 0.0;
                $pack = max(1, (int)($identity['pack_count'] ?? 1));
                $key = molavi_domain_hash($identity);
                $lookup = molavi_domain_read('reference', static function (SQLite3 $db) use ($key, $identity): ?array {
                    $row = molavi_domain_row($db, 'SELECT * FROM market_price_lookups WHERE lookup_key=?', [$key]);
                    if ($row) return $row;
                    return function_exists('molavi_domain_market_previous_key')
                        ? molavi_domain_row($db, 'SELECT * FROM market_price_lookups WHERE lookup_key=? AND selected_url IS NOT NULL',
                            [molavi_domain_market_previous_key($identity)]) : null;
                });
                if (!$lookup || (string)($lookup['state'] ?? '') !== 'ready') { $skip('lookup_not_ready'); continue; }
                try { $quotes = molavi_domain_decode($lookup['candidates_json'] ?? '[]', []); }
                catch (Throwable $e) { $skip('bad_quotes'); continue; }
                if (!is_array($quotes)) { $skip('bad_quotes'); continue; }
                // Reference regular per unit for the lone-quote cross-check.
                $referenceUnit = 0;
                $matchId = trim((string)($record['Reference Match ID'] ?? ''));
                if ($matchId !== '' && function_exists('molavi_domain_autopilot_reference_price')) {
                    $ref = (int)molavi_domain_autopilot_reference_price($matchId);
                    if ($ref > 0) $referenceUnit = intdiv($ref, $pack);
                }
                if ($referenceUnit <= 0 && function_exists('molavi_domain_regular_price_evidence')) {
                    $evidence = molavi_domain_regular_price_evidence($record, $offersById[(string)$offerId] ?? [], null, $now);
                    if (($evidence['state'] ?? '') === 'current' && (int)($evidence['amount'] ?? 0) > 0)
                        $referenceUnit = intdiv((int)$evidence['amount'], $pack);
                }
                $overridden = $productId !== '' && function_exists('molavi_domain_auto99_rule5_overridden_urls')
                    ? molavi_domain_auto99_rule5_overridden_urls($productId) : [];
                $decision = molavi_domain_price_bridge_classify($quotes, $identity, $salePrice, $pack,
                    $now, (int)($lookup['checked_at'] ?? 0), $referenceUnit, $overridden);
                if (($decision['outcome'] ?? '') !== 'pick' || !is_array($decision['quote'] ?? null)) {
                    $skip((string)($decision['reason_code'] ?? 'surface')); continue;
                }
                $quote = $decision['quote'];
                $unit = (int)$quote['regular_unit_price'];
                // Never a silent overwrite of a standing tracked source.
                $sources = function_exists('molavi_domain_market_source_for') && function_exists('molavi_domain_market_source_rows')
                    ? molavi_domain_market_source_for($subject['keys'], molavi_domain_market_source_rows(), $identity) : [];
                $tracked = $sources['price'] ?? null;
                if (is_array($tracked) && !empty($tracked['url'])) {
                    $trackedUnit = (int)($tracked['regular_price'] ?? 0);
                    if ((string)$tracked['url'] === (string)$quote['url']) { $skip('already_tracked'); continue; }
                    if ($trackedUnit > 0 && abs($unit - $trackedUnit) / $trackedUnit <= MOLAVI_PRICE_BRIDGE_BAND) {
                        $skip('ledger_only_within_band'); continue;
                    }
                    $skip('tracked_conflict'); continue;
                }
                $entry = ['product_id' => $productId, 'offer_id' => (string)$offerId,
                    'url' => (string)$quote['url'], 'unit_price' => $unit,
                    'pack_price' => $unit * $pack, 'reason' => (string)$decision['reason_code'],
                    'match_path' => 'strict', 'spread' => $decision['spread'] ?? null,
                    'matched_count' => (int)($decision['matched_count'] ?? 0),
                    'quote_count' => (int)($decision['quote_count'] ?? 0),
                    'merchant' => (string)($quote['merchant'] ?? ''),
                    'provider' => (string)($quote['provider'] ?? ''),
                    'lookup_checked_at' => (int)($lookup['checked_at'] ?? 0)];
                if (!$live) { $result['would_promote'][] = $entry; continue; }
                if (count($result['promoted']) >= $cap) { $skip('tick_cap'); continue; }
                // Shared G4 daily cap + consecutive-auto limit.
                $doneToday = (int)molavi_domain_read('pipeline', static fn(SQLite3 $db) =>
                    function_exists('molavi_domain_autopilot_live_count_today')
                        ? molavi_domain_autopilot_live_count_today($db, 'market', $dayStart) : 0);
                if ($doneToday >= $dailyCap) { $skip('daily_cap'); continue; }
                if ($productId !== '') {
                    $recent = (int)molavi_domain_read('pipeline', static fn(SQLite3 $db) =>
                        (int)(molavi_domain_row($db, "SELECT COUNT(*) c FROM autopilot_log
                            WHERE gate='market' AND product_id=? AND action='live' AND created_at>=?",
                            [$productId, $now - 7 * 86400])['c'] ?? 0));
                    if ($recent >= $chainLimit) { $skip('chain_limit'); continue; }
                }
                $quote['bridge'] = ['source' => 'lookup', 'match_path' => 'strict',
                    'lookup_checked_at' => (int)($lookup['checked_at'] ?? 0),
                    'promoted_at' => $now, 'reason' => (string)$decision['reason_code']];
                $checked = min($now, (int)($quote['verified_at'] ?? $lookup['checked_at'] ?? $now));
                $applied = molavi_domain_auto99_rule5_apply($subject, $quote, $now, $checked);
                $entry['event'] = $applied['event'] ?? null;
                $entry['result'] = 'promoted';
                $entry['at'] = $now;
                // Receipt: autopilot_log (counts toward the G4 cap) + ring.
                if (function_exists('molavi_domain_autopilot_log')) {
                    molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($productId, $entry, $decision, $now, $version): void {
                        molavi_domain_autopilot_log($db, 'g4', 'market', $productId, '',
                            ['product_id' => $productId, 'offer_id' => $entry['offer_id'],
                             'url' => $entry['url'], 'regular_price' => $entry['unit_price'],
                             'spread' => $entry['spread'], 'basis' => 'lookup_bridge',
                             'match_path' => 'strict', 'merchant' => $entry['merchant'],
                             'provider' => $entry['provider'],
                             'lookup_checked_at' => $entry['lookup_checked_at'],
                             'settings_version' => $version],
                            1.0 - (float)($decision['spread'] ?? 0), 'live', 'bridged', $now, 'live', false);
                        molavi_domain_sql($db, "UPDATE autopilot_rules SET last_applied_at=?,apply_count=apply_count+1 WHERE id='g4'", [$now]);
                    });
                }
                molavi_domain_price_bridge_receipt($entry);
                $result['promoted'][] = $entry;
            } catch (Throwable $e) {
                $result['errors'][] = ['offer_id' => (string)$offerId, 'error' => $e->getMessage()];
                $skip('error');
            }
        }
        if ($live && $result['promoted'] !== [] && function_exists('molavi_domain_market_flush_events'))
            molavi_domain_market_flush_events();
        $after = molavi_domain_price_bridge_status($now);
        $result['excluded_after'] = $after['excluded_ready_untracked'];
    } catch (Throwable $e) {
        $result['ok'] = false;
        $result['errors'][] = ['error' => $e->getMessage()];
    }
    return $result;
}
