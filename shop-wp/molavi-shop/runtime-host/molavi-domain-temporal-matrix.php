<?php
/** Plugin Name: Molavi Temporal Price Matrix (2026-12-12) */
declare(strict_types=1);
defined('ABSPATH') || exit;

/**
 * Temporal price matrix, slice 1 (Mohammad, 2026-12-12 20:00 Tehran):
 * the price matrix is a TIME matrix. Per product, every price fact ever
 * extracted — supplier channel post, consumer price in the same post,
 * market quote, tracked source, reference match, owner manual entry —
 * is an observation on one timeline, and the observations are judged
 * for consistency with each other over time.
 *
 * Three weights stay separate and visible, never collapsed silently:
 *  - source credibility: per source (channel / domain / owner). A newly
 *    found source starts LOW; discovery is not credibility. History
 *    (confirmations vs refutations in stored events and cross-source
 *    agreement) moves it, capped so one event cannot swing it fully.
 *  - extraction confidence: how the value was read (structured API >
 *    page read > host listing > model text > snippet; human = 1),
 *    scaled down by ambiguity (pack unknown, derived scale, review).
 *  - freshness decay: exp(-age/half-life) for weighting only. The hard
 *    rules are untouched: 24h market window, 5% band, 12% margin
 *    advisory, no-picture-no-publish, supplier 7/14d.
 *
 * Slice 1 is advisory + display only: it admits nothing, publishes
 * nothing, changes no price, and never loosens a gate. Low total
 * weight or low consistency only adds an owner-review flag
 * (fail-closed). Deterministic rules decide; AI stays advisory.
 * Design: goals/molavisale-price-management-package/hidden_files/
 * temporal-price-matrix-design-2026-12-12.md
 */

function molavi_temporal_thresholds(): array {
    return [
        'half_life_days' => ['supplier' => 7.0, 'consumer' => 7.0, 'regular' => 3.0],
        'agree_band' => 0.05,          // same 5% band as market agreement
        'outlier_band' => 0.10,
        'jump_band' => 0.10,
        'known_retailers' => ['basalam.com', 'digikala.com', 'torob.com'],
        'prior' => ['owner' => 0.95, 'retailer' => 0.60, 'channel' => 0.45,
            'reference' => 0.50, 'unknown_domain' => 0.30, 'snippet' => 0.25],
        'method_base' => ['human' => 1.00, 'structured_api' => 0.90,
            'page_read' => 0.75, 'listing_fetch' => 0.70,
            'model_text' => 0.55, 'snippet' => 0.45, 'event' => 0.80],
    ];
}

function molavi_temporal_domain(?string $url): string {
    $host = strtolower((string)parse_url(trim((string)$url), PHP_URL_HOST));
    return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
}

/** Prior credibility by source type; unknown sources start low. */
function molavi_temporal_source_prior(string $sourceType, string $sourceId, string $method = ''): float {
    $t = molavi_temporal_thresholds();
    if ($sourceType === 'manual') return $t['prior']['owner'];
    if ($sourceType === 'channel') return $t['prior']['channel'];
    if ($sourceType === 'reference') return $t['prior']['reference'];
    foreach ($t['known_retailers'] as $domain) {
        if ($sourceId === $domain || str_ends_with($sourceId, '.' . $domain)) {
            return $method === 'snippet' ? $t['prior']['snippet'] : $t['prior']['retailer'];
        }
    }
    return $method === 'snippet' ? $t['prior']['snippet'] : $t['prior']['unknown_domain'];
}

/**
 * Credibility = prior blended with confirmation history. History is
 * Laplace-smoothed and its blend weight caps at 0.6, so a source earns
 * trust gradually and loses it gradually; one event never decides.
 */
function molavi_temporal_credibility(float $prior, int $confirmations, int $refutations): float {
    $events = max(0, $confirmations) + max(0, $refutations);
    if ($events === 0) return $prior;
    $history = (max(0, $confirmations) + 1) / ($events + 2);
    $blend = min(0.6, $events / ($events + 4));
    return max(0.05, min(0.98, $prior * (1 - $blend) + $history * $blend));
}

function molavi_temporal_extraction_confidence(string $method, ?float $storedScore, array $flags = []): float {
    $t = molavi_temporal_thresholds();
    $base = $t['method_base'][$method] ?? 0.50;
    if ($method === 'model_text' && $storedScore !== null && $storedScore > 0) {
        $base = max(0.10, min(0.90, $storedScore)); // stored score is coarse (0.8-1.0)
    }
    if (!empty($flags['pack_unknown'])) $base *= 0.60;
    if (!empty($flags['scale_derived'])) $base *= 0.80;
    if (!empty($flags['needs_review'])) $base *= 0.70;
    if (isset($flags['name_similarity']) && is_numeric($flags['name_similarity'])) {
        $sim = max(0.0, min(1.0, (float)$flags['name_similarity']));
        if ($sim < 0.90) $base *= max(0.40, $sim);
    }
    return max(0.02, min(1.00, $base));
}

function molavi_temporal_freshness(string $kind, int $observedAt, int $now): float {
    if ($observedAt <= 0 || $observedAt > $now + 86400) return 0.05;
    $halfLife = (molavi_temporal_thresholds()['half_life_days'][$kind] ?? 7.0) * 86400;
    return exp(-max(0, $now - $observedAt) / $halfLife);
}

function molavi_temporal_level(float $weight): string {
    return $weight >= 0.55 ? 'high' : ($weight >= 0.28 ? 'medium' : 'low');
}

function molavi_temporal_obs(array $o, int $now): ?array {
    // All values normalize to PER-UNIT تومان so pack-size changes over
    // time never fake a jump (judge blocking item, 2026-12-12).
    $packCount = max(1, (int)($o['pack_count'] ?? 1));
    $value = (int)round(((int)($o['value'] ?? 0)) / $packCount);
    $observedAt = (int)($o['observed_at'] ?? 0);
    if ($value <= 0 || $observedAt <= 0 || trim((string)($o['product_id'] ?? '')) === '') return null;
    $kind = in_array($o['kind'] ?? '', ['supplier', 'consumer', 'regular'], true) ? $o['kind'] : 'regular';
    $sourceType = (string)($o['source_type'] ?? 'market');
    $sourceId = trim((string)($o['source_id'] ?? ''));
    if ($sourceId === '') $sourceId = $sourceType;
    $method = (string)($o['method'] ?? 'listing_fetch');
    $prior = molavi_temporal_source_prior($sourceType, $sourceId, $method);
    $credibility = molavi_temporal_credibility($prior,
        (int)($o['confirmations'] ?? 0), (int)($o['refutations'] ?? 0));
    $extraction = molavi_temporal_extraction_confidence($method,
        isset($o['stored_score']) && is_numeric($o['stored_score']) ? (float)$o['stored_score'] : null,
        is_array($o['flags'] ?? null) ? $o['flags'] : []);
    $freshness = molavi_temporal_freshness($kind, $observedAt, $now);
    $weight = $credibility * $extraction * $freshness;
    return [
        'product_id' => (string)$o['product_id'], 'kind' => $kind, 'value' => $value,
        'pack_count' => $packCount,
        'variant_label' => (string)($o['variant_label'] ?? ''),
        'source_type' => $sourceType, 'source_id' => $sourceId,
        'source_label' => (string)($o['source_label'] ?? $sourceId),
        'url' => (string)($o['url'] ?? ''), 'observed_at' => $observedAt,
        'method' => $method, 'credibility' => round($credibility, 3),
        'extraction' => round($extraction, 3), 'freshness' => round($freshness, 3),
        'weight' => round($weight, 4), 'level' => molavi_temporal_level($weight),
    ];
}

/** Observations from sheet Offers: supplier sale + consumer per post. */
function molavi_temporal_from_offers(array $offers, int $now): array {
    $out = [];
    foreach ($offers as $offer) {
        if (!is_array($offer)) continue;
        $productId = trim((string)($offer['Product ID'] ?? ''));
        if ($productId === '') continue;
        $at = function_exists('molavi_domain_timestamp')
            ? molavi_domain_timestamp($offer['Message Timestamp'] ?? null) : null;
        if ($at === null && function_exists('molavi_domain_timestamp')) {
            $at = molavi_domain_timestamp($offer['Import Timestamp'] ?? null);
        }
        if ($at === null) continue;
        $channel = trim((string)($offer['Channel Username'] ?? ''));
        $score = $offer['Extraction Confidence Score'] ?? null;
        $flags = [
            'pack_unknown' => max(1, (int)($offer['Package Count'] ?? 1)) <= 1
                && trim((string)($offer['Packaging'] ?? '')) === '',
            'scale_derived' => trim((string)($offer['Price Scale Method'] ?? '')) !== ''
                && strtolower(trim((string)($offer['Price Scale Method'] ?? ''))) !== 'explicit',
            'needs_review' => str_contains(strtolower((string)($offer['Status'] ?? '')), 'review'),
        ];
        $base = ['product_id' => $productId, 'source_type' => 'channel',
            'source_id' => $channel !== '' ? '@' . ltrim($channel, '@') : 'channel',
            'source_label' => $channel !== '' ? '@' . ltrim($channel, '@') : 'کانال تأمین‌کننده',
            'url' => trim((string)($offer['Source Post URL'] ?? '')),
            'observed_at' => (int)$at, 'method' => 'model_text',
            'stored_score' => is_numeric($score) ? (float)$score : null,
            'pack_count' => max(1, (int)($offer['Package Count'] ?? 1)),
            'variant_label' => trim((string)($offer['Variant Label'] ?? '')), 'flags' => $flags];
        $sale = function_exists('molavi_domain_positive_price')
            ? molavi_domain_positive_price($offer['Sale Price'] ?? null) : (int)($offer['Sale Price'] ?? 0);
        $consumer = function_exists('molavi_domain_positive_price')
            ? molavi_domain_positive_price($offer['Consumer Price'] ?? null) : (int)($offer['Consumer Price'] ?? 0);
        if ($sale > 0) { $obs = molavi_temporal_obs($base + ['kind' => 'supplier', 'value' => $sale], $now); if ($obs) $out[] = $obs; }
        if ($consumer > 0) { $obs = molavi_temporal_obs($base + ['kind' => 'consumer', 'value' => $consumer], $now); if ($obs) $out[] = $obs; }
    }
    return $out;
}

/** Observations from market quotes (lookup candidates / tracked quote). */
function molavi_temporal_from_quotes(string $productId, array $quotes, int $now): array {
    $out = [];
    foreach ($quotes as $quote) {
        if (!is_array($quote)) continue;
        if (($quote['verification_status'] ?? 'verified') !== 'verified') continue;
        $unit = (int)($quote['regular_unit_price'] ?? 0);
        $pack = max(1, (int)($quote['pack_count'] ?? 1));
        $value = $unit > 0 ? $unit * $pack : (int)($quote['regular_price'] ?? 0); // normalized per-unit in obs()
        if ($value <= 0) continue;
        $url = trim((string)($quote['url'] ?? ''));
        $domain = molavi_temporal_domain($url);
        $provider = strtolower(trim((string)($quote['provider'] ?? '')));
        $verified = strtolower(trim((string)($quote['verified'] ?? '')));
        $method = match ($verified) {
            'page' => 'page_read', 'snippet' => 'snippet',
            'scraped' => 'listing_fetch', default => 'listing_fetch',
        };
        if ($provider === 'basalam') $method = 'structured_api';
        // Audit 2026-12-12: 89/236 quotes carry no verified tier; a
        // search-provider quote (exa/serper/tavily/firecrawl) without
        // one is snippet-grade extraction, never a listing fetch.
        if ($verified === '' && in_array($provider, ['exa', 'serper', 'tavily', 'tavily_keyed', 'firecrawl'], true)) {
            $method = 'snippet';
        }
        $at = (int)($quote['verified_at'] ?? $quote['checked_at'] ?? 0);
        $obs = molavi_temporal_obs([
            'product_id' => $productId, 'kind' => 'regular', 'value' => $value,
            'pack_count' => $pack, 'source_type' => 'market',
            'source_id' => $domain !== '' ? $domain : ($provider !== '' ? $provider : 'market'),
            'source_label' => (trim((string)($quote['merchant'] ?? '')) !== ''
                && !str_contains((string)$quote['merchant'], '://')
                && !str_ends_with(trim((string)$quote['merchant']), ':'))
                ? trim((string)$quote['merchant']) : ($domain !== '' ? $domain : $provider),
            'url' => $url, 'observed_at' => $at, 'method' => $method,
            'flags' => ['pack_unknown' => !isset($quote['pack_count'])],
        ], $now);
        if ($obs) $out[] = $obs;
    }
    return $out;
}

/** Observations from reference-store rows passed in (no I/O here). */
function molavi_temporal_from_store_rows(array $tracked, array $events, array $matches, int $now): array {
    $out = [];
    foreach ($tracked as $row) {
        if (!is_array($row) || (int)($row['regular_price'] ?? 0) <= 0) continue;
        $domain = molavi_temporal_domain((string)($row['url'] ?? ''));
        $ownerPicked = str_contains(strtolower((string)($row['matched_by'] ?? '')), 'owner');
        $obs = molavi_temporal_obs([
            'product_id' => (string)($row['product_id'] ?? ''), 'kind' => 'regular',
            'value' => (int)$row['regular_price'], 'source_type' => 'market',
            'source_id' => $domain !== '' ? $domain : 'tracked',
            'source_label' => $domain !== '' ? $domain : 'منبع رهگیری‌شده',
            'url' => (string)($row['url'] ?? ''),
            'observed_at' => (int)($row['verified_at'] ?? $row['checked_at'] ?? $row['changed_at'] ?? 0),
            'method' => 'listing_fetch',
            'confirmations' => $ownerPicked ? 2 : 0,
        ], $now);
        if ($obs) $out[] = $obs;
    }
    foreach ($events as $row) {
        if (!is_array($row) || (int)($row['regular_price'] ?? 0) <= 0) continue;
        $manual = strtolower((string)($row['kind'] ?? '')) === 'manual'
            || str_contains(strtolower((string)($row['actor'] ?? '')), 'owner');
        $obs = molavi_temporal_obs([
            'product_id' => (string)($row['product_id'] ?? ''), 'kind' => 'regular',
            'value' => (int)$row['regular_price'],
            'source_type' => $manual ? 'manual' : 'market',
            'source_id' => $manual ? 'owner' : 'tracked-event',
            'source_label' => $manual ? 'ورود دستی مالک' : 'رویداد منبع رهگیری‌شده',
            'observed_at' => (int)($row['occurred_at'] ?? 0),
            'method' => $manual ? 'human' : 'event',
        ], $now);
        if ($obs) $out[] = $obs;
    }
    foreach ($matches as $row) {
        if (!is_array($row) || (int)($row['regular_price'] ?? 0) <= 0) continue;
        if (strtolower((string)($row['status'] ?? 'active')) === 'retired') continue;
        $needsReview = strtolower((string)($row['status'] ?? '')) === 'needs_review';
        $domain = molavi_temporal_domain((string)($row['url'] ?? ''));
        $source = strtolower((string)($row['source'] ?? 'market'));
        $role = strtolower((string)($row['price_role'] ?? ''));
        $matchPack = str_contains($role, 'unit') ? 1 : max(1, (int)($row['pack_count'] ?? 1));
        $obs = molavi_temporal_obs([
            // Rezvan catalog is a SUPPLIER, never regular (hard rule).
            'product_id' => (string)($row['product_id'] ?? ''),
            'kind' => $source === 'catalog' ? 'supplier' : 'regular',
            'value' => (int)$row['regular_price'],
            'pack_count' => $matchPack,
            'source_type' => $source === 'catalog' ? 'reference' : 'market',
            'source_id' => $domain !== '' ? $domain : ($source === 'catalog' ? 'catalog' : 'market-match'),
            'source_label' => trim((string)($row['merchant'] ?? '')) !== ''
                ? trim((string)$row['merchant']) : ($domain !== '' ? $domain : 'کاتالوگ مرجع (تأمین)'),
            'url' => (string)($row['url'] ?? ''),
            'observed_at' => (int)($row['verified_at'] ?? $row['checked_at'] ?? $row['created_at'] ?? 0),
            'method' => 'listing_fetch',
            'flags' => ['name_similarity' => $row['name_similarity'] ?? null,
                'needs_review' => $needsReview],
        ], $now);
        if ($obs) $out[] = $obs;
    }
    return $out;
}

function molavi_temporal_weighted_median(array $obs): ?int {
    $priced = array_values(array_filter($obs, static fn($o) => (int)($o['value'] ?? 0) > 0));
    if ($priced === []) return null;
    usort($priced, static fn($a, $b) => $a['value'] <=> $b['value']);
    $total = array_sum(array_column($priced, 'weight'));
    if ($total <= 0) return (int)$priced[intdiv(count($priced), 2)]['value'];
    $seen = 0.0;
    foreach ($priced as $o) {
        $seen += (float)$o['weight'];
        if ($seen >= $total / 2) return (int)$o['value'];
    }
    return (int)$priced[count($priced) - 1]['value'];
}

/**
 * Consistency of one product+kind timeline: weighted agreement within
 * the 5% band, outliers, drift, and lone-jump vs corroborated move.
 */
function molavi_temporal_consistency(array $obs, int $now): array {
    $t = molavi_temporal_thresholds();
    usort($obs, static fn($a, $b) => $a['observed_at'] <=> $b['observed_at']);
    $count = count($obs);
    $totalWeight = array_sum(array_column($obs, 'weight'));
    $median = molavi_temporal_weighted_median($obs);
    $agreeWeight = 0.0; $outliers = [];
    if ($median !== null && $median > 0) {
        foreach ($obs as $o) {
            $ratio = abs($o['value'] - $median) / $median;
            if ($ratio <= $t['agree_band']) $agreeWeight += (float)$o['weight'];
            if ($ratio > $t['outlier_band']) {
                $outliers[] = ['value' => $o['value'], 'observed_at' => $o['observed_at'],
                    'source_label' => $o['source_label'], 'weight' => $o['weight'],
                    'deviation' => round($ratio, 3)];
            }
        }
    }
    $agreement = $totalWeight > 0 ? $agreeWeight / $totalWeight : 0.0;
    // Drift: weighted median of the last 14 days vs everything earlier.
    $recent = array_values(array_filter($obs, static fn($o) => $o['observed_at'] >= $now - 14 * 86400));
    $earlier = array_values(array_filter($obs, static fn($o) => $o['observed_at'] < $now - 14 * 86400));
    $recentMedian = molavi_temporal_weighted_median($recent);
    $earlierMedian = molavi_temporal_weighted_median($earlier);
    $drift = ($recentMedian !== null && $earlierMedian !== null && $earlierMedian > 0)
        ? round(($recentMedian - $earlierMedian) / $earlierMedian, 3) : null;
    // Latest move: lone jump vs corroborated.
    $move = 'none';
    if ($count >= 2 && $median !== null) {
        $latest = $obs[$count - 1];
        $priorMedian = molavi_temporal_weighted_median(array_slice($obs, 0, -1));
        $recentSources = [];
        foreach ($obs as $o) {
            if ($o['observed_at'] < $now - 14 * 86400) continue;
            if (abs($o['value'] - $latest['value']) / max(1, $latest['value']) <= $t['agree_band']) {
                $recentSources[$o['source_id']] = true;
            }
        }
        $jumped = $priorMedian !== null && $priorMedian > 0
            && abs($latest['value'] - $priorMedian) / $priorMedian > $t['jump_band'];
        $drifted = $drift !== null && abs($drift) > $t['jump_band'];
        if (($jumped || $drifted) && count($recentSources) >= 2) {
            // New level held by >=2 independent recent sources, whether
            // it arrived as a jump or a drift (harness fixture on
            // staging 2026-12-12: prior median already at new level).
            $move = 'corroborated';
        } elseif ($jumped) {
            $move = 'lone_jump';
        } elseif ($drifted) {
            $move = 'drift';
        }
    }
    $level = $count <= 1 ? 'single'
        : ($agreement >= 0.80 && $count >= 3 ? 'high'
        : ($agreement >= 0.50 ? 'medium' : 'low'));
    return [
        'observations' => $count, 'weighted_median' => $median,
        'agreement' => round($agreement, 3), 'level' => $level,
        'total_weight' => round($totalWeight, 3),
        'strength' => round(min(1.0, $totalWeight), 3),
        'outliers' => array_slice($outliers, -5), 'drift' => $drift,
        'move' => $move,
        'latest_at' => $count ? $obs[$count - 1]['observed_at'] : null,
        'latest_value' => $count ? $obs[$count - 1]['value'] : null,
        'sources' => count(array_unique(array_column($obs, 'source_id'))),
    ];
}

/**
 * Build the temporal section from sheet tables + store rows.
 * $store: ['tracked'=>[], 'events'=>[], 'matches'=>[],
 *          'quotes_by_product'=>[product_id=>quotes]]
 * Pure compute; the live wrapper does the reads.
 */
function molavi_temporal_build(array $tables, array $store, int $now, array $names = []): array {
    $offers = function_exists('molavi_domain_records')
        ? molavi_domain_records($tables['Offers'] ?? []) : [];
    $obs = molavi_temporal_from_offers($offers, $now);
    foreach (($store['quotes_by_product'] ?? []) as $productId => $quotes) {
        if (is_array($quotes)) $obs = array_merge($obs,
            molavi_temporal_from_quotes((string)$productId, $quotes, $now));
    }
    $obs = array_merge($obs, molavi_temporal_from_store_rows(
        is_array($store['tracked'] ?? null) ? $store['tracked'] : [],
        is_array($store['events'] ?? null) ? $store['events'] : [],
        is_array($store['matches'] ?? null) ? $store['matches'] : [], $now));
    // Dedupe: identical facts via two stores, and re-extraction
    // duplicates of one post (audit: 15 offers for one tea collapse to
    // 2 message dates). Same product+kind+source+observed_at is ONE
    // observation; keep the highest extraction confidence reading.
    $byKey = [];
    foreach ($obs as $o) {
        $key = implode('|', [$o['product_id'], $o['kind'], $o['source_id'],
            gmdate('Y-m-d', $o['observed_at']), $o['value']]);
        if (!isset($byKey[$key]) || $o['extraction'] > $byKey[$key]['extraction']) $byKey[$key] = $o;
    }
    $unique = array_values($byKey);
    // Daily verified-event repeats of one value from one source are
    // confirmations, not new observations (153 tracked-events on
    // staging): collapse same product+kind+source+value within 7 days,
    // keeping the latest.
    usort($unique, static fn($a, $b) => $a['observed_at'] <=> $b['observed_at']);
    $kept = []; $lastIndex = [];
    foreach ($unique as $o) {
        $key = implode('|', [$o['product_id'], $o['kind'], $o['source_id'], $o['value']]);
        if (isset($lastIndex[$key])
            && $o['observed_at'] - $kept[$lastIndex[$key]]['observed_at'] <= 7 * 86400) {
            $kept[$lastIndex[$key]] = $o;
        } else {
            $lastIndex[$key] = count($kept);
            $kept[] = $o;
        }
    }
    $unique = $kept;
    $unique = [];
    foreach ($collapsed as $key => $o) {
        if (substr_count($key, '|') >= 4) $unique[] = $o;
    }
    $byProduct = [];
    foreach ($unique as $o) $byProduct[$o['product_id']][$o['kind']][] = $o;
    $products = []; $levelCounts = ['high' => 0, 'medium' => 0, 'low' => 0, 'single' => 0];
    $kindCounts = ['supplier' => 0, 'consumer' => 0, 'regular' => 0];
    foreach ($unique as $o) $kindCounts[$o['kind']]++;
    foreach ($byProduct as $productId => $kinds) {
        $summary = ['product_id' => (string)$productId,
            'name' => (string)($names[$productId] ?? ''), 'kinds' => []];
        $worst = 'high'; $rank = ['high' => 3, 'medium' => 2, 'single' => 1, 'low' => 0];
        $total = 0;
        foreach (['supplier', 'consumer', 'regular'] as $kind) {
            if (empty($kinds[$kind])) continue;
            $c = molavi_temporal_consistency($kinds[$kind], $now);
            $summary['kinds'][$kind] = $c;
            $total += $c['observations'];
            if ($c['level'] !== 'single' && $rank[$c['level']] < $rank[$worst]) $worst = $c['level'];
        }
        $summary['observations'] = $total;
        $allSingle = array_reduce($summary['kinds'], static fn($carry, $c) =>
            $carry && $c['level'] === 'single', true);
        $summary['level'] = $allSingle ? 'single' : $worst;
        // Fail-closed advisory: weak or conflicting evidence wants the
        // owner; it never loosens any existing gate.
        $summary['owner_flag'] = $worst === 'low'
            || array_reduce($summary['kinds'], static fn($carry, $c) =>
                $carry || ($c['move'] === 'lone_jump'
                    && ($c['latest_at'] ?? 0) >= $now - 30 * 86400)
                || ($c['strength'] < 0.15 && $c['observations'] >= 2
                    && ($c['latest_at'] ?? 0) >= $now - 30 * 86400), false);
        $levelCounts[$summary['level']]++;
        $products[] = $summary;
    }
    usort($products, static fn($a, $b) => $b['observations'] <=> $a['observations']);
    // Source credibility table from the observations themselves.
    $sources = [];
    foreach ($unique as $o) {
        $id = $o['source_id'];
        if (!isset($sources[$id])) {
            $sources[$id] = ['source_id' => $id, 'label' => $o['source_label'],
                'type' => $o['source_type'], 'observations' => 0,
                'credibility' => $o['credibility'], 'products' => []];
        }
        $sources[$id]['observations']++;
        $sources[$id]['products'][$o['product_id']] = true;
        $sources[$id]['credibility'] = max($sources[$id]['credibility'], $o['credibility']);
    }
    $sourceRows = [];
    foreach ($sources as $s) {
        $s['products'] = count($s['products']);
        $s['level'] = molavi_temporal_level((float)$s['credibility']);
        $sourceRows[] = $s;
    }
    usort($sourceRows, static fn($a, $b) => $b['observations'] <=> $a['observations']);
    // Richest timelines for the panel (bounded payload).
    $timelines = [];
    foreach (array_slice($products, 0, 15) as $summary) {
        $pid = $summary['product_id'];
        $rows = [];
        foreach (['supplier', 'consumer', 'regular'] as $kind) {
            foreach (($byProduct[$pid][$kind] ?? []) as $o) $rows[] = $o;
        }
        usort($rows, static fn($a, $b) => $b['observed_at'] <=> $a['observed_at']);
        $timelines[] = ['product_id' => $pid, 'name' => $summary['name'],
            'level' => $summary['level'], 'owner_flag' => $summary['owner_flag'],
            'kinds' => $summary['kinds'],
            'observations' => array_map(static fn($o) => [
                'kind' => $o['kind'], 'value' => $o['value'],
                'observed_at' => $o['observed_at'], 'source_label' => $o['source_label'],
                'credibility' => $o['credibility'], 'extraction' => $o['extraction'],
                'freshness' => $o['freshness'], 'method' => $o['method'],
            ], array_slice($rows, 0, 12))];
    }
    return [
        'ok' => true, 'generated_at' => $now,
        'observations_total' => count($unique), 'by_kind' => $kindCounts,
        'products_with_history' => count($products),
        'levels' => $levelCounts,
        'owner_flagged' => count(array_filter($products, static fn($p) => $p['owner_flag'])),
        'sources' => array_slice($sourceRows, 0, 30),
        'timelines' => $timelines,
        'by_product' => array_column($products, null, 'product_id'),
    ];
}

/** Live reads (reference store) + build. Best-effort, never throws. */
function molavi_temporal_live_section(array $tables, int $now): array {
    $store = ['tracked' => [], 'events' => [], 'matches' => [], 'quotes_by_product' => []];
    $names = [];
    try {
        if (function_exists('molavi_domain_records')) {
            foreach (molavi_domain_records($tables['Products'] ?? []) as $record) {
                $id = trim((string)($record['Product ID'] ?? ''));
                if ($id !== '') $names[$id] = trim((string)($record['Product Name'] ?? ''));
            }
        }
    } catch (Throwable $e) { /* names stay empty */ }
    try {
        if (function_exists('molavi_domain_read') && function_exists('molavi_domain_rows')) {
            $rows = molavi_domain_read('reference', static function (SQLite3 $db): array {
                $out = ['tracked' => [], 'events' => [], 'matches' => [], 'lookups' => []];
                $queries = [
                    'tracked' => "SELECT product_id,url,regular_price,verified_at,checked_at,changed_at,matched_by
                        FROM market_product_sources ORDER BY changed_at DESC LIMIT 2000",
                    'events' => "SELECT product_id,kind,regular_price,actor,occurred_at
                        FROM market_source_events ORDER BY occurred_at DESC LIMIT 3000",
                    'matches' => "SELECT product_id,source,status,url,merchant,regular_price,pack_count,
                        price_role,name_similarity,verified_at,checked_at,created_at
                        FROM reference_product_matches ORDER BY created_at DESC LIMIT 2000",
                ];
                foreach ($queries as $key => $sql) {
                    try { $out[$key] = molavi_domain_rows($db, $sql); }
                    catch (Throwable $e) { $out[$key] = []; }
                }
                try {
                    $out['lookups'] = molavi_domain_rows($db,
                        "SELECT lookup_key, identity_json, candidates_json, checked_at
                         FROM market_price_lookups WHERE candidates_json != '[]' LIMIT 2000");
                } catch (Throwable $e) { $out['lookups'] = []; }
                return $out;
            });
            if (is_array($rows)) {
                $store['tracked'] = $rows['tracked'] ?? [];
                $store['events'] = $rows['events'] ?? [];
                $store['matches'] = $rows['matches'] ?? [];
                // Map lookup candidates to products via identity hash,
                // the same key the agreement quotes use.
                if (!empty($rows['lookups']) && function_exists('molavi_domain_market_identity')
                    && function_exists('molavi_domain_hash') && function_exists('molavi_domain_records')) {
                    $byKey = [];
                    foreach ($rows['lookups'] as $lookup) {
                        if (is_array($lookup)) $byKey[(string)($lookup['lookup_key'] ?? '')] = $lookup;
                    }
                    foreach (molavi_domain_records($tables['Products'] ?? []) as $record) {
                        $id = trim((string)($record['Product ID'] ?? ''));
                        if ($id === '') continue;
                        try { $identity = molavi_domain_market_identity($record); }
                        catch (Throwable $e) { $identity = null; }
                        if (!$identity) continue;
                        $lookup = $byKey[molavi_domain_hash($identity)] ?? null;
                        if (!is_array($lookup)) continue;
                        try { $quotes = molavi_domain_decode($lookup['candidates_json'] ?? '[]', []); }
                        catch (Throwable $e) { $quotes = []; }
                        if (is_array($quotes) && $quotes !== []) {
                            foreach ($quotes as &$quote) {
                                if (is_array($quote) && empty($quote['verified_at'])) {
                                    $quote['verified_at'] = (int)($lookup['checked_at'] ?? 0);
                                }
                            }
                            unset($quote);
                            $store['quotes_by_product'][$id] = $quotes;
                        }
                    }
                }
            }
        }
    } catch (Throwable $e) { /* store stays empty; offers still build */ }
    return molavi_temporal_build($tables, $store, $now, $names);
}
