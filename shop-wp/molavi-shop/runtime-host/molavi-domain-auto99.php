<?php
/** Plugin Name: Molavi Native Auto99 — one tick for all five rules */
declare(strict_types=1);
defined('ABSPATH') || exit;

/**
 * Auto99 — the 99.99% automation tick (merge, 2026-11-30).
 *
 * Runs the five decision rules in order, then the Rule 6 orphan re-key
 * pass. Order matters:
 * - Rule 1 before Rule 2: a Rule 1 adoption dissolves the Rule 2
 *   trigger (the detected-vs-confirmed mismatch disappears once the
 *   live-post price is adopted), so adopt once.
 * - The orphan re-key pass runs BEFORE Rule 5, so a lookup that was
 *   orphaned by identity drift and just got re-keyed to its current
 *   product is visible to the auto-pick in the same tick.
 * Each rule is capped at 5 adoptions per tick (its own default). A rule
 * that throws is caught and logged; the other rules still run. Dry-run
 * computes without writing — and the orphan pass is skipped in dry-run
 * (it has no dry-run mode; it writes).
 *
 * Hooked into molavi-runtime-host.php right after the auto-verify tick,
 * under the same native-route gate (GET /pipeline/supplier-link-checks),
 * so no new native route is needed.
 *
 * Returns ['rule1_price_adopt'=>..., 'rule2_case_resolve'=>...,
 * 'rule3_basis'=>..., 'rule4_catalog'=>...,
 * 'market_orphan_rekey'=>..., 'rule5_market'=>...] — each rule's own
 * tick result, plus 'tick_missing' / 'tick_error' skips when a rule
 * function is absent or throws.
 */
function molavi_domain_auto99_tick(int $now, bool $dryRun = false): array {
    $out = [];
    $rules = [
        'rule1_price_adopt' => 'molavi_domain_auto99_rule1_tick',
        'rule2_case_resolve' => 'molavi_domain_auto99_rule2_tick',
        'rule3_basis' => 'molavi_domain_auto99_rule3_tick',
        'rule4_catalog' => 'molavi_domain_auto99_rule4_tick',
    ];
    foreach ($rules as $key => $fn) {
        if (!function_exists($fn)) {
            $out[$key] = ['scanned' => 0, 'adopted' => [], 'skipped' => ['tick_missing' => 1]];
            continue;
        }
        try {
            $out[$key] = $fn($now, $dryRun);
        } catch (Throwable $e) {
            error_log('[molavi-native] auto99_' . $key . '_pending: ' . $e->getMessage());
            $out[$key] = ['scanned' => 0, 'adopted' => [], 'skipped' => ['tick_error' => 1]];
        }
    }
    // Rule 6 orphan re-key pass (molavi-domain-market-prices.php). It
    // writes, so it is skipped in dry-run.
    if ($dryRun) {
        $out['market_orphan_rekey'] = ['scanned' => 0, 'resolved' => [], 'orphaned' => 0, 'conflicts' => 0, 'skipped' => 'dry_run'];
    } elseif (!function_exists('molavi_domain_auto99_market_resolve_orphans')) {
        $out['market_orphan_rekey'] = ['scanned' => 0, 'resolved' => [], 'orphaned' => 0, 'conflicts' => 0, 'skipped' => 'tick_missing'];
    } else {
        try {
            $tables = molavi_domain_sheets(['Products'], true);
            $out['market_orphan_rekey'] = molavi_domain_auto99_market_resolve_orphans($tables, $now);
        } catch (Throwable $e) {
            error_log('[molavi-native] auto99_market_orphan_rekey_pending: ' . $e->getMessage());
            $out['market_orphan_rekey'] = ['scanned' => 0, 'resolved' => [], 'orphaned' => 0, 'conflicts' => 0, 'skipped' => 'tick_error'];
        }
    }
    // Rule 5 last: it sees the re-keyed lookups.
    if (!function_exists('molavi_domain_auto99_rule5_tick')) {
        $out['rule5_market'] = ['scanned' => 0, 'adopted' => [], 'skipped' => ['tick_missing' => 1]];
    } else {
        try {
            $out['rule5_market'] = molavi_domain_auto99_rule5_tick($now, $dryRun);
        } catch (Throwable $e) {
            error_log('[molavi-native] auto99_rule5_market_pending: ' . $e->getMessage());
            $out['rule5_market'] = ['scanned' => 0, 'adopted' => [], 'skipped' => ['tick_error' => 1]];
        }
    }
    return $out;
}
