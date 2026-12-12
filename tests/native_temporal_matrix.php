<?php
/**
 * Temporal price matrix harness (2026-12-12). Pure compute: nothing
 * here admits, publishes, or writes. Run with
 * `php tests/native_temporal_matrix.php` on a host with PHP.
 */
declare(strict_types=1);
define('ABSPATH', sys_get_temp_dir() . '/wp/');
$root = __DIR__ . '/../shop-wp/molavi-shop/runtime-host/';
require $root . 'molavi-domain-core.php';
require $root . 'molavi-domain-publisher.php';
require $root . 'molavi-domain-temporal-matrix.php';
function check_temporal(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
    $GLOBALS['passed'] = ($GLOBALS['passed'] ?? 0) + 1; echo 'PASS ' . $label . "\n";
}
$now = 1797100000; // 2026-12-12 evening Tehran-ish epoch.

// 1 — A newly found source starts low; discovery is not credibility.
check_temporal(molavi_temporal_source_prior('market', 'unknown-shop.example') <= 0.30,
    'unknown market domain starts low');
check_temporal(molavi_temporal_source_prior('market', 'basalam.com') > molavi_temporal_source_prior('market', 'unknown-shop.example'),
    'known retailer prior above unknown domain');
// Slice 3 identity prior: who the source is, not how it was read —
// the snippet discount lives only in extraction confidence.
check_temporal(molavi_temporal_source_prior('market', 'basalam.com', 'snippet') === 0.60
    && molavi_temporal_source_prior('market', 'torob.com', 'snippet') === 0.60
    && molavi_temporal_source_prior('market', 'unknown-shop.example', 'snippet') === 0.30
    && molavi_temporal_source_prior('reference', 'rezvanpakhsh.com') === 0.50,
    'identity prior per source, snippet discount not double-counted');
check_temporal(molavi_temporal_extraction_confidence('snippet', null) === 0.45,
    'snippet discount lives in extraction method_base');
check_temporal(molavi_temporal_source_prior('manual', 'owner') >= 0.90, 'owner manual prior high');

// 2 — Credibility learns gradually, capped.
$prior = 0.30;
check_temporal(molavi_temporal_credibility($prior, 0, 0) === $prior, 'no history keeps prior');
$earned = molavi_temporal_credibility($prior, 20, 0);
check_temporal($earned > 0.60 && $earned < 0.85, 'confirmations raise credibility gradually');
$lost = molavi_temporal_credibility(0.60, 0, 20);
check_temporal($lost < 0.35, 'refutations lower credibility');
check_temporal(molavi_temporal_credibility($prior, 1, 0) - $prior < 0.15,
    'one confirmation cannot swing credibility fully');
// Slice 2.1 — history anchored at the prior: a lone refutation must
// never raise a low-prior source above its prior (plain Laplace gave
// 0.267 for prior 0.25), and a lone confirmation must raise it.
check_temporal(molavi_temporal_credibility(0.25, 0, 1) < 0.25
    && abs(molavi_temporal_credibility(0.25, 0, 1) - 0.2333) < 0.001,
    'refutation-only history lowers low prior, never raises it');
check_temporal(molavi_temporal_credibility(0.25, 1, 0) > 0.25
    && molavi_temporal_credibility(0.95, 0, 1) < 0.95
    && molavi_temporal_credibility(0.95, 1, 0) > 0.95,
    'confirmations raise and refutations lower at any prior');

// 3 — Extraction confidence: method order + ambiguity discounts.
check_temporal(molavi_temporal_extraction_confidence('structured_api', null)
    > molavi_temporal_extraction_confidence('page_read', null)
    && molavi_temporal_extraction_confidence('page_read', null)
    > molavi_temporal_extraction_confidence('snippet', null),
    'extraction method order structured>page>snippet');
check_temporal(molavi_temporal_extraction_confidence('model_text', 0.85) === 0.85
    && molavi_temporal_extraction_confidence('model_text', 1.0) === 0.90,
    'model text uses stored score, capped (coarse scale)');
check_temporal(molavi_temporal_extraction_confidence('model_text', null) <= 0.55,
    'model text without score defaults low');
check_temporal(molavi_temporal_extraction_confidence('page_read', null, ['pack_unknown' => true])
    < molavi_temporal_extraction_confidence('page_read', null),
    'unknown pack discounts extraction');
check_temporal(molavi_temporal_extraction_confidence('human', null) === 1.00, 'human extraction is 1');

// 4 — Freshness decay is weighting only.
check_temporal(molavi_temporal_freshness('regular', $now, $now) === 1.0, 'fresh observation weight 1');
check_temporal(abs(molavi_temporal_freshness('regular', $now - 3 * 86400, $now) - exp(-1)) < 0.001,
    'regular half-life 3d decay');
check_temporal(molavi_temporal_freshness('supplier', $now - 14 * 86400, $now) < 0.15,
    'supplier 14d nearly weightless');

// 5 — Offers backfill: supplier + consumer observations with weights.
$offers = [
    ['Product ID' => 'p1', 'Sale Price' => 55000, 'Consumer Price' => 70000,
     'Channel Username' => 'supplierchan', 'Message Timestamp' => gmdate('Y-m-d\TH:i:s\Z', $now - 86400),
     'Extraction Confidence Score' => 0.9, 'Package Count' => 12, 'Packaging' => 'کارتن',
     'Status' => 'ok', 'Source Post URL' => 'https://t.me/supplierchan/1'],
    ['Product ID' => 'p1', 'Sale Price' => 55000, 'Consumer Price' => 0,
     'Channel Username' => 'supplierchan', 'Message Timestamp' => gmdate('Y-m-d\TH:i:s\Z', $now - 10 * 86400),
     'Extraction Confidence Score' => 0.9, 'Package Count' => 12, 'Packaging' => 'کارتن', 'Status' => 'ok'],
    ['Product ID' => '', 'Sale Price' => 1000, 'Message Timestamp' => gmdate('Y-m-d\TH:i:s\Z', $now)],
];
$obs = molavi_temporal_from_offers($offers, $now);
check_temporal(count($obs) === 3, 'offers backfill yields supplier+consumer observations');
check_temporal($obs[0]['credibility'] > 0 && $obs[0]['extraction'] === 0.9 && $obs[0]['weight'] > 0,
    'observation carries three separate weights');

// 6 — Quotes: snippet from unknown shop weighs less than Basalam API.
$quotes = [
    ['merchant' => 'باسلام', 'provider' => 'basalam', 'url' => 'https://basalam.com/p/1',
     'regular_unit_price' => 6000, 'pack_count' => 12, 'verified' => 'source',
     'verification_status' => 'verified', 'verified_at' => $now - 3600],
    ['merchant' => 'unknown', 'provider' => 'tavily', 'url' => 'https://unknown-shop.example/p',
     'regular_unit_price' => 9000, 'pack_count' => 12, 'verified' => 'snippet',
     'verification_status' => 'verified', 'verified_at' => $now - 3600],
    ['merchant' => 'bad', 'url' => 'https://x.example', 'regular_unit_price' => 1,
     'verification_status' => 'unverified', 'verified_at' => $now],
];
$qobs = molavi_temporal_from_quotes('p1', $quotes, $now);
check_temporal(count($qobs) === 2, 'unverified quote excluded');
check_temporal($qobs[0]['value'] === 6000 && $qobs[0]['weight'] > $qobs[1]['weight'] * 3,
    'basalam structured quote outweighs unknown snippet');

// 7 — Consistency: agreeing history high, lone jump flagged,
// corroborated move recognized, outlier listed.
$mk = static fn(int $value, int $ageDays, string $src, float $w) => [
    'value' => $value, 'observed_at' => $now - $ageDays * 86400,
    'source_id' => $src, 'source_label' => $src, 'weight' => $w];
$agree = molavi_temporal_consistency([
    $mk(55000, 20, '@a', 0.2), $mk(55000, 10, '@a', 0.3),
    $mk(56000, 2, '@a', 0.4), $mk(54500, 1, '@b', 0.3)], $now);
check_temporal($agree['level'] === 'high' && $agree['agreement'] >= 0.8,
    'consistent history is high');
$lone = molavi_temporal_consistency([
    $mk(55000, 20, '@a', 0.3), $mk(55000, 10, '@a', 0.3),
    $mk(55000, 5, '@a', 0.4), $mk(90000, 0, 'unknown.example', 0.05)], $now);
check_temporal($lone['move'] === 'lone_jump' && count($lone['outliers']) === 1,
    'lone low-weight jump flagged with outlier');
$corroborated = molavi_temporal_consistency([
    $mk(55000, 30, '@a', 0.2), $mk(55000, 25, '@a', 0.2),
    $mk(70000, 3, '@a', 0.4), $mk(71000, 2, 'basalam.com', 0.4),
    $mk(70000, 0, '@b', 0.4)], $now);
check_temporal($corroborated['move'] === 'corroborated', 'multi-source move corroborated');
$single = molavi_temporal_consistency([$mk(55000, 1, '@a', 0.4)], $now);
check_temporal($single['level'] === 'single', 'single observation labelled single');

// 8 — Build: dedupe, levels, owner flag fail-closed, timelines bounded.
$tables = ['Products' => [['Product ID', 'Product Name'], ['p1', 'موکوکوکو']],
    'Offers' => [array_keys($offers[0]), array_values($offers[0]), array_values($offers[1])]];
$built = molavi_temporal_build($tables,
    ['quotes_by_product' => ['p1' => $quotes], 'tracked' => [], 'events' => [], 'matches' => []],
    $now, ['p1' => 'موکوکوکو']);
check_temporal($built['ok'] && $built['observations_total'] === 5, 'build counts observations');
check_temporal($built['by_kind']['supplier'] === 2 && $built['by_kind']['regular'] === 2,
    'build splits kinds');
check_temporal(count($built['timelines']) === 1 && $built['timelines'][0]['name'] === 'موکوکوکو',
    'timeline carries product name');
check_temporal($built['sources'] !== [] && isset($built['sources'][0]['credibility']),
    'source credibility table present');
// 9 — Re-extraction duplicates of one post count once; search-provider
// quote without verified tier is snippet-grade.
$dupTables = ['Products' => [['Product ID', 'Product Name'], ['p2', 'چای']],
    'Offers' => [['Product ID', 'Sale Price', 'Consumer Price', 'Channel Username', 'Message Timestamp', 'Extraction Confidence Score', 'Package Count', 'Packaging', 'Status'],
        ['p2', 620000, 940000, 'top_shop_rahimi', gmdate('Y-m-d\TH:i:s\Z', $now - 86400), 0.9, 1, 'بسته', 'needs_review'],
        ['p2', 620000, 940000, 'top_shop_rahimi', gmdate('Y-m-d\TH:i:s\Z', $now - 86400), 0.95, 1, 'بسته', 'needs_review'],
        ['p2', 645000, 1000000, 'top_shop_rahimi', gmdate('Y-m-d\TH:i:s\Z', $now - 3600), 0.95, 1, 'بسته', 'needs_review']]];
$dup = molavi_temporal_build($dupTables, ['quotes_by_product' => ['p2' => [
    ['merchant' => 'https:', 'provider' => 'exa', 'url' => 'https://unknown.example/x',
     'regular_unit_price' => 900000, 'pack_count' => 1,
     'verification_status' => 'verified', 'verified_at' => $now - 3600]]],
    'tracked' => [], 'events' => [], 'matches' => []], $now, ['p2' => 'چای']);
check_temporal($dup['by_kind']['supplier'] === 2, 're-extracted post counts once per date');
$regularObs = array_values(array_filter($dup['timelines'][0]['observations'],
    static fn($o) => $o['kind'] === 'regular'));
check_temporal($regularObs !== [] && $regularObs[0]['method'] === 'snippet'
    && $regularObs[0]['source_label'] === 'unknown.example',
    'search quote without tier is snippet, merchant artifact replaced by domain');
// 10 — Judge blocking fixes: catalog is supplier evidence, never
// regular; pack changes do not fake jumps (per-unit normalization).
$storeObs = molavi_temporal_from_store_rows([], [], [
    ['product_id' => 'p3', 'source' => 'catalog', 'status' => 'active',
     'regular_price' => 500000, 'pack_count' => 10, 'price_role' => 'pack',
     'url' => '', 'created_at' => $now - 86400]], $now);
check_temporal($storeObs !== [] && $storeObs[0]['kind'] === 'supplier'
    && $storeObs[0]['value'] === 50000,
    'catalog match is supplier-kind per-unit, never regular');
$packTables = ['Products' => [['Product ID', 'Product Name'], ['p4', 'x']],
    'Offers' => [['Product ID', 'Sale Price', 'Consumer Price', 'Channel Username', 'Message Timestamp', 'Extraction Confidence Score', 'Package Count', 'Packaging', 'Status'],
        ['p4', 120000, 0, 'chan', gmdate('Y-m-d\TH:i:s\Z', $now - 86400), 0.9, 12, 'کارتن', 'ok'],
        ['p4', 60000, 0, 'chan', gmdate('Y-m-d\TH:i:s\Z', $now - 3600), 0.9, 6, 'کارتن', 'ok']]];
$packBuilt = molavi_temporal_build($packTables,
    ['quotes_by_product' => [], 'tracked' => [], 'events' => [], 'matches' => []], $now, ['p4' => 'x']);
check_temporal($packBuilt['timelines'][0]['kinds']['supplier']['move'] === 'none',
    'pack size change at same unit price is not a jump');
// 11 — Slice 2 ledger: append-only, deduped, survives overwrite.
if (class_exists('SQLite3')) {
    $db = new SQLite3(':memory:');
    $quote = ['merchant' => 'فروشگاه', 'provider' => 'serper',
        'url' => 'https://shop.example/item', 'regular_unit_price' => 100000,
        'pack_count' => 1, 'verified' => 'page',
        'verification_status' => 'verified', 'verified_at' => $now - 86400];
    $first = molavi_temporal_ledger_append_quotes($db, 'key1', [$quote], $now - 86400, $now, 'test');
    $again = molavi_temporal_ledger_append_quotes($db, 'key1', [$quote], $now - 86400, $now, 'test');
    $movedQuote = $quote;
    $movedQuote['regular_unit_price'] = 120000;
    $movedQuote['verified_at'] = $now;
    $second = molavi_temporal_ledger_append_quotes($db, 'key1', [$movedQuote], $now, $now, 'test');
    $ledgerCount = (int)molavi_domain_row($db,
        'SELECT COUNT(*) AS n FROM temporal_observation_ledger')['n'];
    check_temporal($first === 1 && $again === 0 && $second === 1 && $ledgerCount === 2,
        'ledger appends before overwrite, dedupes identical facts, keeps price path');
    // 12 — Learning: judgments feed source vs extraction separately;
    // counters persist; extraction-wrong never hits credibility.
    $events = molavi_temporal_learning_events([
        'judgments' => [
            ['id' => 1, 'action' => 'wrong_extraction', 'source_id' => 'shop.example',
             'method' => 'page_read', 'created_at' => $now],
            ['id' => 2, 'action' => 'confirm', 'source_id' => 'basalam.com',
             'method' => 'structured_api', 'created_at' => $now],
            ['id' => 3, 'action' => 'wrong_price', 'source_id' => 'bad.example',
             'method' => 'snippet', 'created_at' => $now],
            ['id' => 4, 'action' => 'confirm', 'source_id' => 'undone.example',
             'method' => 'snippet', 'created_at' => $now],
            ['id' => 5, 'action' => 'undo', 'supersedes_judgment_id' => 4,
             'created_at' => $now],
            // Slice 2.1: second refutation so the learned move clears
            // the 0.03 'moved' threshold under the anchored formula
            // (one refutation: 0.25 -> 0.233, delta 0.017, not moved).
            ['id' => 6, 'action' => 'wrong_price', 'source_id' => 'bad.example',
             'method' => 'snippet', 'created_at' => $now],
        ],
        'tracked' => [['product_id' => 'p9', 'url' => 'https://picked.example/x',
            'matched_by' => 'owner', 'matched_at' => $now]],
        'events' => [['id' => 'e1', 'product_id' => 'p9', 'kind' => 'changed',
            'old_price' => 100000, 'regular_price' => 130000, 'occurred_at' => $now]],
        'conflicts' => [['conflict_id' => 'c1', 'product_id' => 'p9',
            'detected_price' => 101000, 'confirmed_price' => 100000,
            'state' => 'auto_settled', 'resolved_at' => $now]],
        'channel_by_product' => ['p9' => '@chan'],
        'ledger_obs' => [
            ['product_id' => 'p9', 'kind' => 'regular', 'value' => 100000,
             'source_id' => 'early.example', 'source_type' => 'market',
             'method' => 'listing_fetch', 'observed_at' => $now - 5 * 86400],
            ['product_id' => 'p9', 'kind' => 'regular', 'value' => 101000,
             'source_id' => 'late.example', 'source_type' => 'market',
             'method' => 'listing_fetch', 'observed_at' => $now - 86400],
            ['product_id' => 'p9', 'kind' => 'regular', 'value' => 200000,
             'source_id' => 'wrong.example', 'source_type' => 'market',
             'method' => 'snippet', 'observed_at' => $now - 5 * 86400],
            ['product_id' => 'p9', 'kind' => 'regular', 'value' => 100500,
             'source_id' => 'owner', 'source_type' => 'manual',
             'method' => 'human', 'observed_at' => $now - 3600],
        ],
    ]);
    [$inserted, $counters] = molavi_temporal_credibility_sync($db, $events, $now);
    check_temporal($inserted === count($events) && $inserted >= 7,
        'learning events persisted deduped');
    check_temporal(!isset($counters['source']['shop.example'])
        && ($counters['extraction']['shop.example|page_read']['multiplier'] ?? 1) < 0.8,
        'extraction-wrong hits extraction multiplier, not source credibility');
    check_temporal(($counters['source']['basalam.com']['confirmations'] ?? 0) >= 1
        && ($counters['source']['bad.example']['refutations'] ?? 0) >= 1
        && !isset($counters['source']['undone.example']),
        'confirm/wrong-price counters persisted, undone judgment excluded');
    check_temporal(($counters['source']['picked.example']['confirmations'] ?? 0) >= 1
        && ($counters['source']['picked.example']['refutations'] ?? 0) >= 1,
        'owner pick confirms, >5% tracked move refutes same source');
    check_temporal(($counters['source']['@chan']['confirmations'] ?? 0) >= 1,
        'conflict auto-settle agreement confirms channel');
    check_temporal(($counters['source']['early.example']['confirmations'] ?? 0) > 0
        && ($counters['source']['wrong.example']['refutations'] ?? 0) > 0,
        'later corroboration confirms, later verified >5% move refutes');
    // Re-sync is idempotent (no double counting).
    [$insertedAgain, $countersAgain] = molavi_temporal_credibility_sync($db, $events, $now);
    check_temporal($insertedAgain === 0
        && $countersAgain['source']['basalam.com']['confirmations']
            === $counters['source']['basalam.com']['confirmations'],
        'credibility sync idempotent');
    // Learned counters move build() weights; prior stays visible.
    $learned = molavi_temporal_build(['Products' => [], 'Offers' => []],
        ['quotes_by_product' => ['p9' => [
            ['merchant' => 'بد', 'provider' => 'serper', 'url' => 'https://bad.example/x',
             'regular_unit_price' => 100000, 'pack_count' => 1, 'verified' => 'snippet',
             'verification_status' => 'verified', 'verified_at' => $now]]],
         'tracked' => [], 'events' => [], 'matches' => [], 'counters' => $counters],
        $now, ['p9' => 'x']);
    $badSource = null;
    foreach ($learned['sources'] as $sourceRow) {
        if ($sourceRow['source_id'] === 'bad.example') $badSource = $sourceRow;
    }
    check_temporal($badSource !== null && $badSource['credibility'] < $badSource['prior']
        && $badSource['moved'] === true && $learned['sources_moved'] !== [],
        'learned credibility below prior, shown as moved');
    // Slice 2.1 — aggregation pairs ONE prior per source with the
    // learned value from that prior + counters (no max-over-
    // observations beside a different prior), and extraction
    // counters stay scoped to source+method (catalog listing_fetch
    // history must not spill onto torob/basalam listing_fetch).
    $paired = molavi_temporal_build(['Products' => [], 'Offers' => []],
        ['quotes_by_product' => ['p9' => [
            ['merchant' => 'ترب', 'provider' => 'serper', 'url' => 'https://torob.com/p/1',
             'regular_unit_price' => 100000, 'pack_count' => 1, 'verified' => 'snippet',
             'verification_status' => 'verified', 'verified_at' => $now],
            ['merchant' => 'ترب', 'provider' => 'serper', 'url' => 'https://torob.com/p/2',
             'regular_unit_price' => 101000, 'pack_count' => 1, 'verified' => 'scraped',
             'verification_status' => 'verified', 'verified_at' => $now - 86400],
            ['merchant' => 'باسلام', 'provider' => 'basalam', 'url' => 'https://basalam.com/p/1',
             'regular_unit_price' => 100500, 'pack_count' => 1, 'verified' => 'source',
             'verification_status' => 'verified', 'verified_at' => $now]]],
         'tracked' => [], 'events' => [], 'matches' => [],
         'counters' => [
            'source' => ['torob.com' => ['confirmations' => 0, 'refutations' => 2]],
            'extraction' => ['catalog|listing_fetch' =>
                ['confirmations' => 0, 'refutations' => 2, 'multiplier' => 0.5]]]],
        $now, ['p9' => 'x']);
    $torob = null; $basalam = null;
    foreach ($paired['sources'] as $sourceRow) {
        if ($sourceRow['source_id'] === 'torob.com') $torob = $sourceRow;
        if ($sourceRow['source_id'] === 'basalam.com') $basalam = $sourceRow;
    }
    check_temporal($torob !== null && $torob['prior'] === 0.60
        && $torob['credibility'] === round(molavi_temporal_credibility(0.60, 0, 2), 3)
        && $torob['credibility'] < $torob['prior'],
        'source identity prior and learned credibility paired per source_id');
    check_temporal($torob !== null && $basalam !== null
        && (float)$torob['extraction_multiplier'] === 1.0
        && (float)$basalam['extraction_multiplier'] === 1.0,
        'catalog extraction counter does not spill onto other sources');
    check_temporal(!isset($counters['extraction']['listing_fetch'])
        && !isset($counters['extraction']['page_read']),
        'no method-only extraction counters persisted');
    $db->close();
}
// 13 — Slice 3 admission gate: fail-closed only, owner acceptance
// beats it (14-day, signature-bound), never admits by itself.
$kind = static fn(float $strength, string $level = 'high', int $obs = 3) => [
    'strength' => $strength, 'total_weight' => $strength, 'agreement' => 0.9,
    'level' => $level, 'observations' => $obs, 'sources' => 1,
    'latest_at' => $now - 86400];
$strong = ['kinds' => ['supplier' => $kind(0.31), 'regular' => $kind(0.53)]];
check_temporal(molavi_temporal_admission_gate($strong, $now)['hold'] === false,
    'gate passes strong supplier+regular evidence');
check_temporal(molavi_temporal_admission_gate(null, $now)['hold'] === true
    && molavi_temporal_admission_gate(['kinds' => []], $now)['hold'] === true,
    'gate holds missing temporal evidence (fail-closed)');
$weakSupplier = ['kinds' => ['supplier' => $kind(0.03), 'regular' => $kind(0.53)]];
$weakGate = molavi_temporal_admission_gate($weakSupplier, $now);
check_temporal($weakGate['hold'] === true
    && in_array('supplier_weak', $weakGate['reasons'], true)
    && str_contains($weakGate['reason_fa'], 'شواهد زمانی'),
    'gate holds weak supplier evidence with weights shown');
// Lone fresh torob snippet under identity prior: learned 0.328 x
// extraction 0.45 = 0.148 < 0.15 threshold — the identity raise is
// compensated, snippet-only regular evidence still holds.
$loneSnippet = ['kinds' => ['supplier' => $kind(0.31),
    'regular' => $kind(round(molavi_temporal_credibility(0.60, 1.5, 15) * 0.45, 3), 'single', 1)]];
check_temporal(molavi_temporal_admission_gate($loneSnippet, $now)['hold'] === true,
    'gate holds lone torob snippet regular evidence at compensated threshold');
$inconsistent = ['kinds' => ['supplier' => $kind(0.31),
    'regular' => $kind(0.40, 'low'), 'consumer' => $kind(0.02, 'low')]];
check_temporal(molavi_temporal_admission_gate($inconsistent, $now)['hold'] === true,
    'gate holds low-consistency regular evidence');
// Fresh channel consumer claim is regular evidence (weighted as a
// channel claim) when no market regular kind exists.
$consumerClaim = ['kinds' => ['supplier' => $kind(0.31),
    'consumer' => $kind(0.21, 'single', 1)]];
check_temporal(molavi_temporal_admission_gate($consumerClaim, $now)['hold'] === false,
    'gate passes fresh consumer-claim regular evidence');
// Owner acceptance beats the gate only while fresh + same signature.
$acceptance = ['accepted_at' => $now - 86400, 'signature' => 'sig-a'];
check_temporal(molavi_temporal_admission_gate($weakSupplier, $now, $acceptance, 'sig-a')['hold'] === false
    && molavi_temporal_admission_gate($weakSupplier, $now, $acceptance, 'sig-b')['hold'] === true
    && molavi_temporal_admission_gate($weakSupplier, $now + 15 * 86400, $acceptance, 'sig-a')['hold'] === true,
    'owner acceptance beats gate 14 days, signature-bound, then re-arms');
// Rezvan never regular, however the observation arrives.
$rezvanObs = molavi_temporal_from_quotes('p1', [
    ['merchant' => 'رضوان', 'provider' => 'serper', 'url' => 'https://rezvanpakhsh.com/p/1',
     'regular_unit_price' => 50000, 'pack_count' => 1, 'verified' => 'page',
     'verification_status' => 'verified', 'verified_at' => $now]], $now);
check_temporal($rezvanObs !== [] && $rezvanObs[0]['kind'] === 'supplier'
    && $rezvanObs[0]['prior'] === 0.50,
    'rezvan observation forced supplier-kind, never regular');
echo 'TEMPORAL PASS ' . ($GLOBALS['passed'] ?? 0) . " FAIL 0\n";
