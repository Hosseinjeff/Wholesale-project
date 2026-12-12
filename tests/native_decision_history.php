<?php
/**
 * Slice B harness: decision history + admin judgment + Rezvan rule.
 * Pure compute + in-memory SQLite. Run on a host with PHP:
 * `php tests/native_decision_history.php`
 */
declare(strict_types=1);
define('ABSPATH', sys_get_temp_dir() . '/wp/');
$root = __DIR__ . '/../shop-wp/molavi-shop/runtime-host/';
require $root . 'molavi-domain-core.php';
require $root . 'molavi-domain-publisher.php';
require $root . 'molavi-domain-temporal-matrix.php';
require $root . 'molavi-domain-decision-history.php';
require $root . 'molavi-domain-market-agreement.php';
require $root . 'molavi-domain-sale-offers.php';
if (!defined('MOLAVI_REFERENCE_REFRESH_SECONDS')) define('MOLAVI_REFERENCE_REFRESH_SECONDS', 86400);
require $root . 'molavi-domain-regular-price-sync.php';

$passed = 0;
function check_history(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
    $GLOBALS['passed']++; echo 'PASS ' . $label . "\n";
}
$now = 1797100000;

// --- W = E x S x X x A x C, priors per Mohammad's order ---
check_history(molavi_history_source_prior('regular', 'market', 'digikala.com') === 0.90, 'Digikala S=.90');
check_history(molavi_history_source_prior('regular', 'market', 'torob.com') === 0.82, 'Torob S=.82');
check_history(molavi_history_source_prior('regular', 'market', 'basalam.com') === 0.75, 'Basalam S=.75');
check_history(molavi_history_source_prior('supplier', 'channel', '@chan') === 0.95, 'supplier channel S=.95');
check_history(molavi_history_source_prior('regular', 'reference', 'catalog') === 0.0, 'Rezvan regular S=0');
check_history(molavi_history_source_prior('supplier', 'reference', 'catalog') === 0.70, 'Rezvan supplier cross-check S=.70');

$digi = ['product_id' => 'p1', 'kind' => 'regular', 'value' => 100000,
    'source_type' => 'market', 'source_id' => 'digikala.com',
    'source_label' => 'دیجی‌کالا', 'observed_at' => $now - 7200,
    'method' => 'page_read', 'extraction' => 1.0, 'url' => 'https://digikala.com/p/1'];
$digi['obs_key'] = molavi_history_obs_key($digi);
$peer = ['product_id' => 'p1', 'kind' => 'regular', 'value' => 101000,
    'source_type' => 'market', 'source_id' => 'torob.com',
    'source_label' => 'ترب', 'observed_at' => $now - 3600,
    'method' => 'page_read', 'extraction' => 0.9, 'url' => 'https://torob.com/p/1'];
$peer['obs_key'] = molavi_history_obs_key($peer);
$w = molavi_history_weight($digi, [$digi, $peer], $now);
check_history($w['E'] === 1 && $w['S'] === 0.90 && $w['C'] === 1.00 && $w['W'] > 0.80,
    'fresh corroborated Digikala weight strong');
$single = molavi_history_weight($digi, [$digi], $now);
check_history($single['C'] === 0.85, 'single voice C capped at .85');
$rezvanRegular = $digi;
$rezvanRegular['source_type'] = 'reference'; $rezvanRegular['source_id'] = 'catalog';
$rezvanRegular['obs_key'] = molavi_history_obs_key($rezvanRegular);
$wr = molavi_history_weight($rezvanRegular, [$rezvanRegular, $peer], $now);
check_history($wr['E'] === 0 && $wr['W'] === 0.0 && $wr['band'] === 'ineligible',
    'Rezvan as regular is ineligible, W=0');
$candidate = $peer; $candidate['candidate'] = true;
$candidate['obs_key'] = molavi_history_obs_key($candidate);
$wc = molavi_history_weight($candidate, [$candidate, $digi], $now);
check_history($wc['E'] === 0 && $wc['S'] <= 0.35, 'lookup candidate not counted, S capped');
$staleSupplier = ['product_id' => 'p1', 'kind' => 'supplier', 'value' => 50000,
    'source_type' => 'channel', 'source_id' => '@chan', 'observed_at' => $now - 15 * 86400,
    'method' => 'model_text', 'extraction' => 0.9];
$staleSupplier['obs_key'] = molavi_history_obs_key($staleSupplier);
check_history(molavi_history_weight($staleSupplier, [$staleSupplier], $now)['E'] === 0,
    'supplier >=14d blocked');

// --- Bounded learning: caps, floor/ceiling, undo, saturation ---
$mkJudgment = static fn(int $id, string $action, int $at, string $source = 'digikala.com') => [
    'id' => $id, 'action' => $action, 'source_id' => $source,
    'method' => 'page_read', 'created_at' => $at, 'scope' => 'product',
    'reason_code' => 'stale_price', 'product_id' => 'p1'];
$one = molavi_history_learned_deltas([$mkJudgment(1, 'wrong_price', $now)], $now);
check_history(abs($one['source']['digikala.com']['delta']) <= 0.05,
    'one judgment moves weight at most .05');
$many = [];
for ($i = 1; $i <= 20; $i++) $many[] = $mkJudgment($i, 'wrong_price', $now);
$learned = molavi_history_learned_deltas($many, $now);
check_history(abs($learned['source']['digikala.com']['delta']) <= 0.10,
    'daily learning cap .10 per source');
check_history($learned['source']['digikala.com']['saturated_days'] !== [],
    'saturated learning day is reported');
check_history(molavi_history_effective_s(0.90, $learned['source']['digikala.com']['delta']) >= 0.05
    && molavi_history_effective_s(0.10, -0.90) === 0.05
    && molavi_history_effective_s(0.90, 0.90) === 0.95,
    'effective S floor/ceiling .05-.95');
$undone = molavi_history_learned_deltas([
    $mkJudgment(1, 'wrong_price', $now - 86400),
    ['id' => 2, 'action' => 'undo', 'supersedes_judgment_id' => 1,
     'source_id' => 'digikala.com', 'method' => 'page_read', 'created_at' => $now],
], $now);
check_history(($undone['source']['digikala.com']['delta'] ?? 0.0) === 0.0,
    'undo restores prior weight exactly');
$extractionOnly = molavi_history_learned_deltas([$mkJudgment(1, 'wrong_extraction', $now)], $now);
check_history(!isset($extractionOnly['source']['digikala.com'])
    && isset($extractionOnly['extraction']['page_read']),
    'wrong_extraction teaches extraction, not source');

// --- Timeline build: tombstone visible, why, gaps, decisions ---
$judgments = [[
    'id' => 1, 'observation_key' => $peer['obs_key'], 'product_id' => 'p1',
    'action' => 'wrong_price', 'reason_code' => 'stale_price', 'reason_text' => '',
    'source_id' => 'torob.com', 'source_label' => 'ترب', 'method' => 'page_read',
    'actor_label' => 'Mohammad', 'created_at' => $now - 3600, 'corrected_value' => null]];
$timeline = molavi_history_build_timeline('p1', [$digi, $peer],
    [['at' => $now - 1800, 'actor' => 'autopilot:gA', 'summary_fa' => 'admission live',
      'provenance' => 'live', 'ref' => 'autopilot_log:1']],
    $judgments, $now);
check_history(count($timeline['observations']) === 2, 'tombstoned observation never deleted');
$tomb = array_values(array_filter($timeline['observations'],
    static fn($o) => $o['tombstoned']))[0] ?? null;
check_history($tomb !== null && $tomb['weight']['E'] === 0
    && $tomb['judgments'][0]['actor_label'] === 'Mohammad',
    'tombstone marked with who/when receipt');
check_history(($timeline['why']['regular']['value'] ?? null) === 100000,
    'why-this-price picks strongest eligible evidence');
check_history(count($timeline['sparkline']['regular'] ?? []) === 2
    && count($timeline['decisions']) === 1 && $timeline['gaps_fa'] !== [],
    'sparkline + decision markers + honest gap labels');
check_history(str_contains($timeline['note_fa'], 'ریست نمی‌کند'),
    'confirmation does not reset freshness clock, stated');

// --- Storage: judgments idempotent, lookup history, daily snapshot ---
$db = new SQLite3(':memory:');
molavi_history_ensure_tables($db);
$input = ['observation_key' => $digi['obs_key'], 'product_id' => 'p1',
    'kind' => 'regular', 'source_id' => 'digikala.com', 'source_label' => 'دیجی‌کالا',
    'method' => 'page_read', 'observed_at' => $now - 7200, 'value' => 100000,
    'url' => 'https://digikala.com/p/1', 'action' => 'confirm',
    'reason_code' => '', 'reason_text' => '', 'actor_user_id' => 1,
    'actor_label' => 'Mohammad', 'idempotency_key' => 'test-1'];
$first = molavi_history_record_judgment($db, $input, $now);
$retry = molavi_history_record_judgment($db, $input, $now);
check_history($first['ok'] && $retry['ok'] && $retry['already_done'],
    'judgment idempotent on retry');
$noReason = $input;
$noReason['action'] = 'wrong_price'; $noReason['idempotency_key'] = 'test-2';
check_history(molavi_history_record_judgment($db, $noReason, $now)['ok'] === false,
    'negative judgment requires a reason code');
$written = molavi_history_record_lookup($db, 'key1', 'p1', [
    ['url' => 'https://digikala.com/p/1', 'provider' => 'digikala',
     'regular_unit_price' => 100000, 'pack_count' => 1, 'verified' => 'page',
     'verified_at' => $now]], $now, $now);
$again = molavi_history_record_lookup($db, 'key1', 'p1', [
    ['url' => 'https://digikala.com/p/1', 'provider' => 'digikala',
     'regular_unit_price' => 100000, 'pack_count' => 1, 'verified' => 'page',
     'verified_at' => $now]], $now, $now);
check_history($written === 1 && $again === 0, 'lookup history stored once per listing+price+day');
$report = ['rows' => [['product_id' => 'p1', 'region' => 'R3',
    'binding_cause' => 'regular_missing']]];
check_history(molavi_history_record_price_state_daily($db, $report, $now) === 1
    && molavi_history_record_price_state_daily($db, $report, $now) === 0,
    'daily price_state snapshot once per product per day');
$aggregate = molavi_history_aggregate(molavi_history_judgments_for($db), $now);
check_history($aggregate['total'] === 1 && ($aggregate['by_action']['confirm'] ?? 0) === 1,
    'aggregate judgment report');

// --- Rezvan standing rule in decision paths ---
$q = static fn(int $unit) => ['url' => 'https://basalam.com/p/1',
    'regular_unit_price' => $unit, 'pack_count' => 1];
check_history(molavi_domain_market_agreement_classify([$q(195000)], 120000, 1, 195000, null)['outcome'] === 'disagree',
    'single quote + identical Rezvan price still disagrees');
check_history(molavi_domain_reference_catalog_regular(
    ['Reference Match ID' => 'x', 'Reference Snapshot ID' => 's',
     'Reference Approval State' => 'owner_approved'], $now)['price'] === 0,
    'catalog consumer price never counts as regular');
check_history(molavi_domain_reference_regular_deadline(
    ['Reference Match ID' => 'x', 'Reference Snapshot ID' => 's',
     'Reference Approval State' => 'owner_approved'], 100000, $now) === 0,
    'catalog never confirms regular currency');
$sync = molavi_domain_regular_price_sync_decide(['now' => $now, 'sheet_price' => 0,
    'catalogue_price' => 100000, 'catalogue_updated_at' => (float)$now,
    'snapshot_checked_at' => (float)$now, 'offer_price' => 0,
    'offer_imported_at' => 0.0, 'ledger' => null]);
check_history($sync['action'] === 'no_price' && $sync['write_sheet'] === false,
    'catalogue-only sync writes nothing, invents nothing');
$legacy = molavi_domain_regular_price_sync_decide(['now' => $now, 'sheet_price' => 100000,
    'catalogue_price' => 100000, 'catalogue_updated_at' => (float)$now,
    'snapshot_checked_at' => (float)$now, 'offer_price' => 90000,
    'offer_imported_at' => (float)($now - 86400),
    'ledger' => ['sheet_price' => 100000, 'sheet_price_source' => 'catalogue',
        'regular_price' => 100000, 'regular_price_source' => 'catalogue']]);
check_history($legacy['action'] === 'catalogue_legacy_expired' && $legacy['deadline'] === 0,
    'legacy catalogue-written sheet price expires, not laundered');

echo "DECISION_HISTORY PASS {$passed} FAIL 0\n";
