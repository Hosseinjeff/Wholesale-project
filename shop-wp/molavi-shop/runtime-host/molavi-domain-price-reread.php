<?php
/** Plugin Name: Molavi Price Re-read Queue (price-management package, Slice 2) */
declare(strict_types=1);
defined('ABSPATH') || exit;

/**
 * Slice 2 of the price-management package (proposal 2026-12-10, §5, §9).
 *
 * A prioritized auto re-read queue for stale links (supplier post +
 * market), with budget and receipts; version-based re-read. Decision
 * rules do NOT change here — only evidence gets freshened:
 *
 *   - The queue is built from the Slice 1 price-state vectors. Priority:
 *     revision mismatch first (version-based: re-read before judging),
 *     then near offer-expiry / just-expired regular price, then blocked
 *     supplier / expired-or-missing regular, then warning / stale
 *     market / legacy provenance, then the rest; oldest evidence first
 *     inside a tier.
 *   - Dispatch reuses the existing readers, never a new fetch path:
 *     supplier jobs go through molavi_domain_supplier_link_check_run_product()
 *     (its lease/confirmed guards and backoff stay authoritative) and
 *     market jobs are forced through the existing lookup priority
 *     (priority=1, the owner-forced mechanism market_run already honours;
 *     the claim resets it to 0). The split method, Digikala > Torob >
 *     Basalam order, Torob 45s pacing and Serper/Tavily caps live in the
 *     host fan-out the supplement already calls — untouched here.
 *   - Budgets are never exceeded by this module: a market job is forced
 *     only when its lookup row is already due (a 429 quota pause or a
 *     no_match backoff in the future is respected, never overridden) and,
 *     for unpinned rows, only while Basalam budget remains today
 *     (MOLAVI_MARKET_DAILY_LOOKUPS, our own cap). Budget spent -> the job
 *     waits for tomorrow; nothing is decided without evidence.
 *   - Every dispatch records a receipt (price/outcome when the reader
 *     returns one, read time, source page/message) in a capped ring in
 *     the molavi_price_reread_receipts option. A deleted supplier post
 *     is an owner referral in the queue summary, never a hidden error
 *     and never a re-read job.
 *   - No price is adopted, published, or changed by this module.
 */

if (!defined('MOLAVI_PRICE_REREAD_REBUILD_SECONDS')) define('MOLAVI_PRICE_REREAD_REBUILD_SECONDS', 900);
if (!defined('MOLAVI_PRICE_REREAD_RECEIPT_CAP')) define('MOLAVI_PRICE_REREAD_RECEIPT_CAP', 200);
if (!defined('MOLAVI_PRICE_REREAD_DISPATCH_DEDUPE_SECONDS')) define('MOLAVI_PRICE_REREAD_DISPATCH_DEDUPE_SECONDS', 3600);
if (!defined('MOLAVI_PRICE_REREAD_NEAR_EXPIRY_SECONDS')) define('MOLAVI_PRICE_REREAD_NEAR_EXPIRY_SECONDS', 3 * 86400);
if (!defined('MOLAVI_PRICE_REREAD_JUST_EXPIRED_SECONDS')) define('MOLAVI_PRICE_REREAD_JUST_EXPIRED_SECONDS', 86400);

/**
 * Pure queue builder over Slice 1 state vectors. Returns
 * ['jobs'=>[...], 'referrals'=>[...], 'counts'=>[...]] with jobs sorted
 * by (tier, deadline, oldest evidence, product, kind). A job:
 * product_id, name, kind ('supplier'|'market'), reason (binding-style
 * code), tier, deadline_at (0 = none), evidence_at (oldest evidence
 * stamp, 0 = never), evidence_url.
 */
function molavi_domain_price_reread_queue(array $states, int $now, int $limit = 500): array {
    $jobs = [];
    $referrals = [];
    foreach ($states as $state) {
        if (!is_array($state)) continue;
        $id = (string)($state['product_id'] ?? '');
        if ($id === '') continue;
        $dims = is_array($state['dimensions'] ?? null) ? $state['dimensions'] : [];
        $timing = is_array($state['timing'] ?? null) ? $state['timing'] : [];
        $val = static fn(string $key) => $dims[$key]['value'] ?? null;
        $offerExpires = (int)($timing['offer_expires_at'] ?? 0);
        $regularExpires = (int)($timing['regular_expires_at'] ?? 0);
        $supplierAt = (int)($timing['supplier_verified_at'] ?? 0);
        $marketAt = (int)($timing['market_checked_at'] ?? 0);
        $nearExpiry = $offerExpires > $now && $offerExpires - $now <= MOLAVI_PRICE_REREAD_NEAR_EXPIRY_SECONDS;
        $justExpired = $val('regular_freshness') === 'expired' && $regularExpires > 0
            && $regularExpires <= $now && $now - $regularExpires <= MOLAVI_PRICE_REREAD_JUST_EXPIRED_SECONDS;
        $name = (string)($state['name'] ?? '');
        $supplierUrl = $state['evidence']['supplier_post_url'] ?? null;
        $marketUrls = is_array($state['evidence']['market_urls'] ?? null) ? $state['evidence']['market_urls'] : [];

        // Deleted post: owner referral, never a re-read job (§5.5).
        if ($val('supplier_message') === 'deleted_post') {
            $referrals[] = ['product_id' => $id, 'name' => $name, 'reason' => 'supplier_post_deleted',
                'evidence_url' => $supplierUrl];
            continue;
        }
        // Out of stock is a hard no a re-read cannot fix (§4 R3): no job.
        $outOfStock = $val('supplier_message') === 'out_of_stock';

        // Supplier-link job.
        $supplierReason = null; $supplierTier = 4;
        if ($val('sheet_conflict') === 'revision_mismatch') {
            $supplierReason = 'revision_mismatch'; $supplierTier = 0;
        } elseif (!$outOfStock && in_array($val('supplier_state'), ['warning', 'blocked', 'needs_review'], true)) {
            $supplierReason = 'supplier_' . $val('supplier_state');
            $supplierTier = $nearExpiry || $justExpired ? 1
                : ($val('supplier_state') === 'blocked' ? 2 : 3);
        } elseif (!$outOfStock && $val('supplier_message') === 'ambiguous_price') {
            $supplierReason = 'ambiguous_price'; $supplierTier = $nearExpiry ? 1 : 3;
        } elseif (!$outOfStock && $nearExpiry) {
            // Both prices fresh but the offer lapses within 3 days:
            // re-attest the supplier post before the window closes (§2.7).
            $supplierReason = 'offer_expiring_soon'; $supplierTier = 1;
        }
        if ($supplierReason !== null) {
            $deadline = $offerExpires > 0 ? $offerExpires
                : ($supplierAt > 0 ? $supplierAt + 14 * 86400 : 0);
            $jobs[] = ['product_id' => $id, 'name' => $name, 'kind' => 'supplier',
                'reason' => $supplierReason, 'tier' => $supplierTier,
                'deadline_at' => $deadline, 'evidence_at' => $supplierAt,
                'evidence_url' => $supplierUrl];
        }

        // Market job.
        $marketReason = null; $marketTier = 4;
        if (in_array($val('regular_freshness'), ['missing', 'expired', 'unverified'], true)) {
            $marketReason = 'regular_' . $val('regular_freshness');
            $marketTier = $nearExpiry || $justExpired ? 1
                : ($val('regular_freshness') === 'unverified' ? 4 : 2);
        } elseif ($val('market_band') === 'agree_stale') {
            $marketReason = 'market_stale'; $marketTier = $nearExpiry ? 1 : 3;
        } elseif ($val('market_band') === 'no_quotes') {
            $marketReason = 'market_no_quotes'; $marketTier = $nearExpiry ? 1 : 4;
        } elseif ($val('provenance') === 'legacy') {
            $marketReason = 'legacy_provenance'; $marketTier = 3;
        }
        if ($marketReason !== null) {
            $deadline = $offerExpires > 0 ? $offerExpires : $regularExpires;
            $jobs[] = ['product_id' => $id, 'name' => $name, 'kind' => 'market',
                'reason' => $marketReason, 'tier' => $marketTier,
                'deadline_at' => $deadline, 'evidence_at' => $marketAt,
                'evidence_url' => $marketUrls[0] ?? null];
        }
    }
    usort($jobs, static function (array $a, array $b): int {
        if ($a['tier'] !== $b['tier']) return $a['tier'] <=> $b['tier'];
        $da = $a['deadline_at'] > 0 ? $a['deadline_at'] : PHP_INT_MAX;
        $db = $b['deadline_at'] > 0 ? $b['deadline_at'] : PHP_INT_MAX;
        if ($da !== $db) return $da <=> $db;
        if ($a['evidence_at'] !== $b['evidence_at']) return $a['evidence_at'] <=> $b['evidence_at'];
        $byProduct = strcmp($a['product_id'], $b['product_id']);
        if ($byProduct !== 0) return $byProduct;
        return ($a['kind'] === 'supplier' ? 0 : 1) <=> ($b['kind'] === 'supplier' ? 0 : 1);
    });
    $counts = ['supplier' => 0, 'market' => 0, 'referrals' => count($referrals), 'by_tier' => []];
    foreach ($jobs as $job) {
        $counts[$job['kind']]++;
        $counts['by_tier'][$job['tier']] = ($counts['by_tier'][$job['tier']] ?? 0) + 1;
    }
    ksort($counts['by_tier']);
    return ['jobs' => array_slice($jobs, 0, max(0, $limit)),
        'jobs_total' => count($jobs), 'referrals' => $referrals, 'counts' => $counts,
        'generated_at' => $now];
}

/**
 * Pure budget plan for a built queue. Supplier dispatch runs at most
 * 2/minute (this module's top job + the existing 1/min link-check tick);
 * market forcing is bounded by today's remaining Basalam budget for
 * unpinned rows (pinned re-checks and the supplement fan-out cost no
 * Basalam budget). Anything past today's budget is deferred, never
 * decided without evidence.
 */
function molavi_domain_price_reread_plan(array $queue, array $budgets): array {
    $supplier = (int)($queue['counts']['supplier'] ?? 0);
    $market = (int)($queue['counts']['market'] ?? 0);
    $basalamRemaining = max(0, (int)($budgets['basalam_remaining'] ?? 0));
    return [
        'supplier_jobs' => $supplier,
        'supplier_drain_minutes' => $supplier > 0 ? (int)ceil($supplier / 2) : 0,
        'market_jobs' => $market,
        'basalam_remaining' => $basalamRemaining,
        'market_forced_today_max' => min($market, $basalamRemaining),
        'market_deferred' => max(0, $market - $basalamRemaining),
        'keyed_daily_cap_per_provider' => (int)($budgets['keyed_daily_cap'] ?? 200),
        'torob_pacing_seconds' => (int)($budgets['torob_pacing_seconds'] ?? 45),
    ];
}

/** Append one receipt to the capped ring; returns the stored receipt. */
function molavi_domain_price_reread_receipt(array $receipt): array {
    $ring = function_exists('get_option') ? get_option('molavi_price_reread_receipts', []) : [];
    if (!is_array($ring)) $ring = [];
    $ring[] = $receipt;
    if (count($ring) > MOLAVI_PRICE_REREAD_RECEIPT_CAP) {
        $ring = array_slice($ring, -MOLAVI_PRICE_REREAD_RECEIPT_CAP);
    }
    if (function_exists('update_option')) update_option('molavi_price_reread_receipts', $ring, false);
    return $receipt;
}

/** True when this product+kind was already dispatched inside the dedupe window. */
function molavi_domain_price_reread_recently_dispatched(string $productId, string $kind, int $now): bool {
    $ring = function_exists('get_option') ? get_option('molavi_price_reread_receipts', []) : [];
    if (!is_array($ring)) return false;
    foreach (array_reverse($ring) as $receipt) {
        if (!is_array($receipt)) continue;
        if (($receipt['product_id'] ?? '') === $productId && ($receipt['kind'] ?? '') === $kind
            && (int)($receipt['at'] ?? 0) > $now - MOLAVI_PRICE_REREAD_DISPATCH_DEDUPE_SECONDS
            && ($receipt['result'] ?? '') !== 'budget_spent') return true;
    }
    return false;
}

/**
 * One tick step: rebuild the queue at most every REBUILD_SECONDS, then
 * dispatch the top supplier job and force the top market job. Every
 * dispatch is receipted. Returns a summary (also the harness/probe
 * surface). Never adopts a price; never overrides a backoff.
 */
function molavi_domain_price_reread_tick(int $now): array {
    $summary = ['ok' => true, 'queue' => null, 'plan' => null,
        'supplier_dispatch' => null, 'market_dispatch' => null];
    $cached = function_exists('get_option') ? get_option('molavi_price_reread_queue', []) : [];
    $queue = null; $tables = null;
    if (is_array($cached) && isset($cached['jobs'], $cached['generated_at'])
        && (int)$cached['generated_at'] > $now - MOLAVI_PRICE_REREAD_REBUILD_SECONDS) {
        $queue = $cached;
    } else {
        try {
            if (!function_exists('molavi_domain_sheets') || !function_exists('molavi_domain_price_state_scan_states')) {
                return ['ok' => false, 'error' => 'reread_unavailable'] + $summary;
            }
            $tables = molavi_domain_sheets(['Products', 'Offers'], true);
            if (!is_array($tables) || !isset($tables['Products'])) {
                return ['ok' => false, 'error' => 'reread_unavailable'] + $summary;
            }
            $ctx = function_exists('molavi_domain_price_state_live_ctx')
                ? molavi_domain_price_state_live_ctx($tables, $now) : [];
            $states = molavi_domain_price_state_scan_states($tables, $now, $ctx);
            $queue = molavi_domain_price_reread_queue($states, $now);
            $queue['basalam_used'] = $ctx['basalam_used'] ?? null;
            if (function_exists('update_option')) update_option('molavi_price_reread_queue', $queue, false);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'reread_unavailable'] + $summary;
        }
    }
    $basalamCap = defined('MOLAVI_MARKET_DAILY_LOOKUPS') ? (int)MOLAVI_MARKET_DAILY_LOOKUPS : 50;
    $basalamUsed = isset($queue['basalam_used']) && is_numeric($queue['basalam_used'])
        ? (int)$queue['basalam_used'] : null;
    $summary['queue'] = ['counts' => $queue['counts'] ?? [], 'jobs_total' => $queue['jobs_total'] ?? 0,
        'generated_at' => $queue['generated_at'] ?? $now,
        'top' => array_slice($queue['jobs'] ?? [], 0, 5)];
    $summary['plan'] = molavi_domain_price_reread_plan($queue, [
        'basalam_remaining' => $basalamUsed === null ? $basalamCap : max(0, $basalamCap - $basalamUsed),
    ]);

    // Supplier: dispatch the top job through the existing reader. Its
    // lease/confirmed guards decide whether a fetch actually happens.
    foreach ($queue['jobs'] ?? [] as $job) {
        if ($job['kind'] !== 'supplier') continue;
        if (molavi_domain_price_reread_recently_dispatched($job['product_id'], 'supplier', $now)) continue;
        $result = 'reader_unavailable'; $outcome = null; $livePrice = null;
        if (function_exists('molavi_domain_supplier_link_check_run_product')) {
            try {
                $row = molavi_domain_supplier_link_check_run_product($job['product_id'], $now);
                if (is_array($row)) {
                    $outcome = $row['outcome'] ?? ($row['skipped'] ?? null);
                    $livePrice = $row['live_price'] ?? null;
                    $result = $outcome !== null ? 'read' : 'not_due_or_confirmed';
                } else {
                    $result = 'no_link_row';
                }
            } catch (Throwable $e) {
                $result = 'reader_error';
            }
        }
        $summary['supplier_dispatch'] = molavi_domain_price_reread_receipt([
            'at' => $now, 'product_id' => $job['product_id'], 'kind' => 'supplier',
            'reason' => $job['reason'], 'tier' => $job['tier'],
            'evidence_url' => $job['evidence_url'], 'result' => $result,
            'outcome' => $outcome, 'live_price' => $livePrice,
        ]);
        break;
    }

    // Market: force the top due lookup through the existing priority.
    foreach ($queue['jobs'] ?? [] as $job) {
        if ($job['kind'] !== 'market') continue;
        if (molavi_domain_price_reread_recently_dispatched($job['product_id'], 'market', $now)) continue;
        $result = 'lookup_unavailable'; $lookupKey = null;
        try {
            if ($tables === null && function_exists('molavi_domain_sheets')) {
                $tables = molavi_domain_sheets(['Products', 'Offers'], true);
            }
            $record = null;
            if (is_array($tables) && function_exists('molavi_domain_records')) {
                foreach (molavi_domain_records($tables['Products'] ?? []) as $candidate) {
                    if (trim((string)($candidate['Product ID'] ?? '')) === $job['product_id']) {
                        $record = $candidate; break;
                    }
                }
            }
            $identity = $record !== null && function_exists('molavi_domain_market_identity')
                ? molavi_domain_market_identity($record) : null;
            if ($identity === null || !empty($identity['assortment'])) {
                $result = 'no_identity';
            } elseif (function_exists('molavi_domain_read') && function_exists('molavi_domain_hash')) {
                $lookupKey = molavi_domain_hash($identity);
                $row = molavi_domain_read('reference', static fn(SQLite3 $db) =>
                    molavi_domain_row($db, 'SELECT * FROM market_price_lookups WHERE lookup_key=?', [$lookupKey]));
                if (!is_array($row) || (int)($row['active'] ?? 0) !== 1) {
                    $result = 'no_lookup_row';
                } elseif ((string)($row['state'] ?? '') === 'searching') {
                    $result = 'already_searching';
                } elseif ((int)($row['next_at'] ?? 0) > $now) {
                    // Quota pause / no_match backoff: respected, never overridden.
                    $result = 'backoff_respected';
                } elseif (empty($row['selected_url']) && $basalamUsed !== null && $basalamUsed >= $basalamCap) {
                    $result = 'budget_spent';
                } elseif (function_exists('molavi_domain_tx')) {
                    molavi_domain_tx('reference', static fn(SQLite3 $db) => molavi_domain_sql($db,
                        'UPDATE market_price_lookups SET priority=1,next_at=? WHERE lookup_key=?',
                        [$now, $lookupKey]));
                    $result = 'forced';
                }
            }
        } catch (Throwable $e) {
            $result = 'lookup_error';
        }
        $summary['market_dispatch'] = molavi_domain_price_reread_receipt([
            'at' => $now, 'product_id' => $job['product_id'], 'kind' => 'market',
            'reason' => $job['reason'], 'tier' => $job['tier'],
            'evidence_url' => $job['evidence_url'], 'result' => $result,
            'lookup_key' => $lookupKey,
        ]);
        break;
    }
    return $summary;
}
