<?php
/** Plugin Name: Molavi Gemini Grounded Market Search */
declare(strict_types=1);
defined('ABSPATH') || exit;

/**
 * Gemini-grounded market search (owner directive 2026-11-30: "Use every
 * Google's free models to their last drop"). Finds regular prices for the
 * products Basalam/Tavily miss (~94 no-quote products).
 *
 * Live probe 2026-11-30 against the project's own key: Google Search
 * grounding is NOT on the free tier for Gemini 3+ models (429),
 * gemini-2.5-flash-lite is 404 for this project, and ONLY gemini-2.5-flash
 * grounds. The model is config (GOOGLE_FREE_MARKET_MODELS on the host),
 * not a hardcoded fact — if 2.5 access dies, the fallback is a
 * billing-enabled 3.x model, which needs the owner's explicit approval.
 *
 * Slice 2 transport pattern: WordPress builds the prompt, owns the
 * validation and the store; the host app only runs the model and returns
 * the raw response (POST /pipeline/market-search, same bridge auth as
 * /pipeline/verdict and /pipeline/extract). Results land in the existing
 * market_price_lookups.candidates_json store with provider='gemini' and
 * verified='page' (Tier 1, JSON-LD page-verified) or 'model' (Tier 2,
 * model-verified with citations). No price is ever stored unless it
 * passes the deterministic checks below — a failed check rejects the
 * quote, it never gets stored.
 */

const MOLAVI_MARKET_GEMINI_MODEL = 'gemini-2.5-flash';
const MOLAVI_MARKET_GEMINI_BATCH_SIZE = 5;
const MOLAVI_MARKET_GEMINI_MAX_CANDIDATES = 10;

/**
 * Candidate providers that may store through the shared validator/store.
 * 'gemini' is the grounded model; the rest are the keyless supplement
 * sources (molavi-domain-market-supplement.php), whose host quotes carry
 * their provider. A record naming any other provider falls back to
 * 'gemini' — model output is untrusted input and must not invent one.
 */
const MOLAVI_MARKET_CANDIDATE_PROVIDERS = ['gemini', 'torob', 'digikala', 'tavily', 'emalls',
    // Step 3a: the host fan-out's keyed layer (keyed Tavily, Serper,
    // Firecrawl) speaks through the same validator — without these, its
    // quotes were silently dropped here even though the host returned
    // them. No new source: all three are already owner-approved and
    // connected; this only stops discarding their quotes.
    'tavily_keyed', 'serper', 'firecrawl',
    // Step 5: Exa keyless MCP joins the host fan-out (slice 4 §3.1,
    // re-verified live 2026-12-01; no key, no signup, no billing).
    // The six new shops (hyper-bazar, buskool, snappshop, monacomarket,
    // komad, bonakstar) are discovery targets, not providers — their
    // listings arrive under the search provider that found them.
    'exa'];

/** Pacific calendar day (the Gemini free-tier counters reset at midnight Pacific). */
function molavi_domain_market_gemini_pacific_day(int $now): string {
    return (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('America/Los_Angeles'))->format('Y-m-d');
}

/**
 * Build one grounded prompt for a batch of no-quote identities. Same query
 * pattern as the Tavily discovery query: identity terms + sizes +
 * 'قیمت خرید', plus the pack count. The model must return one JSON record
 * per product, each price tied to a cited page — or null when it cannot
 * find a price on a real page. A null is a valid result; an invented
 * price is never acceptable.
 */
function molavi_domain_market_gemini_prompt(array $identities): string {
    $lines = [
        'Find the current retail (regular/shelf) price of each product below on a real Persian web shop page.',
        'Search the web for each product. Use only prices shown on a real page you cite.',
        'If you cannot find a price on a real page, return null for that product — never guess or invent a price.',
        'Return a JSON array with one record per product, in order:',
        '[{"product_index": 0, "title": "<title as listed on the source page>", "url": "<https URL of the page>",',
        '  "merchant": "<shop name or host>", "price": <current listing price as a number>,',
        '  "regular_price": <shelf price before discount as a number, or null when the page shows no discount>,',
        '  "currency": "TMN" for تومان or "IRR" for ریال, "pack_count": <units in the listed pack>}]',
        'A record with "title": null and "url": null means no price was found for that product.',
        'Return the real shop page URL (the page itself), never a google.com or vertexaisearch redirect link.',
        'The listed pack must be the same product in the same size and the same pack count as asked; a different size, brand or pack is not a match.',
        'Products:',
    ];
    foreach ($identities as $index => $identity) {
        $query = implode(' ', array_merge($identity['terms'] ?? [], array_values($identity['sizes'] ?? []))).' قیمت خرید';
        $pack = (int)($identity['pack_count'] ?? 0);
        $lines[] = $index.'. '.trim($query).($pack > 0 ? ' (pack of '.$pack.' units)' : '');
    }
    return implode("\n", $lines);
}

/**
 * Ask the host for one grounded model call (POST /pipeline/market-search).
 * Returns the raw model response array on success. Throws
 * MolaviExtractQuotaDeferred when the host defers for quota and
 * MolaviExtractError on any other failure (unconfigured bridge, transport
 * error, non-200, invalid JSON, route error). Never logs the bridge token.
 * Timeout is 120s: grounded calls are slow.
 */
function molavi_domain_market_gemini_call(string $prompt): array {
    if ($prompt === '') throw new MolaviExtractError('Empty market search prompt');
    $bridge = molavi_domain_railway_bridge();
    if ($bridge === null) throw new MolaviExtractError('Railway bridge not configured');
    [$base, $token] = $bridge;
    $body = wp_json_encode(['prompt' => $prompt, 'model' => MOLAVI_MARKET_GEMINI_MODEL]);
    if (!is_string($body)) throw new MolaviExtractError('Market search request could not be encoded');
    $url = rtrim($base, '/').'/pipeline/market-search';
    $exception = molavi_domain_railway_http_exception('/pipeline/market-search');
    add_filter('pre_http_request', $exception, PHP_INT_MAX, 3);
    try {
        $response = wp_safe_remote_post($url, [
            'timeout' => 120,
            'redirection' => 0,
            'headers' => [
                'X-Molavi-Reference-Token' => $token,
                'X-Molavi-Actor' => molavi_domain_railway_actor(),
                'Content-Type' => 'application/json',
            ],
            'body' => $body,
        ]);
    } finally {
        remove_filter('pre_http_request', $exception, PHP_INT_MAX);
    }
    if (is_wp_error($response)) throw new MolaviExtractError('Market search transport failed: '.$response->get_error_message());
    $data = json_decode((string) wp_remote_retrieve_body($response), true);
    if (!is_array($data)) throw new MolaviExtractError('Market search route returned invalid JSON');
    if (($data['ok'] ?? false) === true) {
        if (!is_array($data['response'] ?? null)) throw new MolaviExtractError('Market search route returned no model response');
        return $data['response'];
    }
    $error = (string)($data['error'] ?? '');
    if ($error === 'market_search_deferred') {
        $deferred = new MolaviExtractQuotaDeferred('Market search deferred for quota');
        $retryAt = $data['retry_at'] ?? 0;
        $deferred->retryAt = is_numeric($retryAt) ? (float)$retryAt : 0.0;
        throw $deferred;
    }
    throw new MolaviExtractError('Market search failed: '.$error);
}

/**
 * Hosts the model uses for grounding citations that are NOT the real page.
 * A vertexaisearch grounding-api-redirect link is a token that must be
 * resolved to the shop URL before storing — it must never be stored.
 */
const MOLAVI_MARKET_GEMINI_REDIRECT_HOSTS = ['vertexaisearch.cloud.google.com'];

/**
 * Resolve a grounding-redirect URL to the real shop page (max 5 hops).
 * Non-redirect URLs pass through untouched (no fetch). Returns the final
 * https URL, or null when the redirect does not resolve. $fetch injects
 * the page fetch (defaults to molavi_domain_http_exact, which does not
 * follow redirects, so each hop's Location header is visible).
 */
function molavi_domain_market_gemini_resolve_url(string $url, ?callable $fetch = null): ?string {
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if (!in_array($host, MOLAVI_MARKET_GEMINI_REDIRECT_HOSTS, true)) return $url;
    $fetch = $fetch ?? static fn(string $u): array =>
        molavi_domain_http_exact('GET', $u, ['timeout' => 8, 'limit_response_size' => 4096]);
    $current = $url;
    for ($hop = 0; $hop < 5; $hop++) {
        try {
            $response = $fetch($current);
        } catch (MolaviWorkflowError $e) {
            return null;
        }
        $status = (int)wp_remote_retrieve_response_code($response);
        if (!in_array($status, [301, 302, 303, 307, 308], true)) return $status === 200 ? $current : null;
        $location = wp_remote_retrieve_header($response, 'location');
        if (!is_string($location) || $location === '') return null;
        $next = molavi_domain_market_url($location);
        if (!$next) return null;
        $current = $next;
    }
    return null;
}

/**
 * Title/terms/size checks, mirroring molavi_domain_market_from_page.
 * Step 4: the name check is strict first, guarded fuzzy second (see
 * molavi_domain_market_name_match_path); sizes stay strict, so a fuzzy
 * name never overrides a size mismatch. Returns the match path
 * ('strict' / 'fuzzy') or null when the title does not match.
 */
function molavi_domain_market_gemini_title_match_path(string $title, string $merchant, array $identity): ?string {
    if ($title === '' || molavi_domain_strlen($title) > 220) return null;
    $path = molavi_domain_market_name_match_path($identity, $title, $merchant);
    if ($path === null) return null;
    foreach ($identity['sizes'] ?? [] as $kind => $size) {
        if (molavi_domain_measure_key('', $title, $kind) !== molavi_domain_measure_key($size, '', $kind)) return null;
    }
    return $path;
}
function molavi_domain_market_gemini_title_matches(string $title, string $merchant, array $identity): bool {
    return molavi_domain_market_gemini_title_match_path($title, $merchant, $identity) !== null;
}

/**
 * Deterministic validation of one model record (design §5). Returns the
 * normalized candidate quote, or null when ANY check fails — a failed
 * check rejects the quote, it is never stored. The returned quote is
 * still Tier 2 (verified='model') until molavi_domain_market_gemini_store
 * runs the Tier 1 page check.
 */
function molavi_domain_market_gemini_validate(array $record, array $identity, array $grounding): ?array {
    $url = molavi_domain_market_url($record['url'] ?? null);
    if (!$url) return null;
    // Belt and braces: a grounding-redirect token must never be stored —
    // molavi_domain_market_gemini_parse resolves it first, but a record
    // that still carries one is rejected here.
    if (in_array(strtolower((string)parse_url($url, PHP_URL_HOST)), MOLAVI_MARKET_GEMINI_REDIRECT_HOSTS, true)) return null;
    $pack = (int)($record['pack_count'] ?? 0);
    if ($pack !== (int)($identity['pack_count'] ?? 1)) return null;
    $currency = strtoupper(trim((string)($record['currency'] ?? '')));
    if (!in_array($currency, ['IRR', 'IRT', 'TMN', 'تومان', 'ریال'], true)) return null;
    $current = molavi_domain_market_toman($record['price'] ?? null, $currency);
    if (!$current) return null;
    $regular = molavi_domain_market_toman($record['regular_price'] ?? null, $currency);
    if ($regular && $regular < $current) $regular = 0;
    // Step 3c: no stated regular price means NO regular price. The old
    // fallback ($regular = $current) manufactured regular = current, so
    // a picked quote yielded implied spread 0 and still failed the
    // sale-offer gate — while looking like a regular price everywhere
    // else (including the kept match). Downstream readers treat null as
    // "unverified": molavi_domain_market_source_price() returns null and
    // choose_source() stores failure='regular_price_unverified' instead
    // of silently adopting a spread-0 price.
    //
    // Daily price-check (2026-12-03) — the ONE exception, owner-decided:
    // a Digikala/Torob listing page counts as current evidence (split
    // method: search finds the link, the host re-reads the listing
    // seconds later). When the host stamps a quote verified='page' with
    // regular_price_basis='page_listing' and the regular equals the
    // confirmed listing price, that IS the regular price for that page —
    // the page states exactly one price and it is the shelf price. The
    // acceptance is narrow on purpose: only digikala/torob, only the
    // host's page-read stamp, only regular == current. A model quote, a
    // snippet quote, or any other basis still requires a stated regular.
    $pageListing = ($record['regular_price_basis'] ?? null) === 'page_listing'
        && in_array((string)($record['provider'] ?? ''), ['digikala', 'torob'], true)
        && ($record['verified'] ?? '') === 'page'
        && $regular !== 0 && $regular === $current;
    if (!$regular && !$pageListing) $regular = null;
    if ($pageListing) $regular = $current;
    $title = trim((string)($record['title'] ?? ''));
    $merchant = trim((string)($record['merchant'] ?? ''));
    if ($merchant === '') $merchant = strtolower((string)parse_url($url, PHP_URL_HOST));
    // Step 4: the match path is stamped on the quote, so a fuzzy accept is
    // traceable in the stored candidates.
    $matchPath = molavi_domain_market_gemini_title_match_path($title, $merchant, $identity);
    if ($matchPath === null) return null;
    $provider = (string)($record['provider'] ?? 'gemini');
    if (!in_array($provider, MOLAVI_MARKET_CANDIDATE_PROVIDERS, true)) $provider = 'gemini';
    return [
        'title' => $title,
        'url' => $url,
        'merchant' => $merchant,
        'provider' => $provider,
        'pack_count' => $pack,
        'regular_price' => $regular,
        'current_price' => $current,
        // Null (not 0) when no regular was stated, so readers that fall
        // back with ?? treat it as absent instead of as a zero price.
        'regular_unit_price' => $regular !== null ? (int)round($regular / $pack) : null,
        'unit_price' => (int)round($current / $pack),
        'source_currency' => $currency,
        // The page-read basis travels with the quote so the stored
        // candidate shows HOW its regular was earned ('page_listing' vs
        // a stated SRP/rrp); null for every other quote.
        'regular_price_basis' => ($record['regular_price_basis'] ?? null) ?: null,
        'verified' => 'model',
        'match_path' => $matchPath,
        'grounding' => $grounding,
        'image_url' => null,
    ];
}

/**
 * Parse one raw grounded response into per-identity validated quotes:
 * [index => [quote, ...]]. Returns null when the response is malformed
 * (the batch is skipped, the run continues). Grounding citations are
 * attached to every quote for provenance. A grounding-redirect URL is
 * resolved to the real shop page first ($fetch injects the page fetch);
 * a record whose redirect does not resolve yields no quote.
 */
function molavi_domain_market_gemini_parse(array $response, array $identities, ?callable $fetch = null): ?array {
    $candidates = $response['candidates'] ?? null;
    if (!is_array($candidates) || count($candidates) !== 1 || !is_array($candidates[0])) return null;
    $candidate = $candidates[0];
    $text = '';
    foreach (is_array($candidate['content']['parts'] ?? null) ? $candidate['content']['parts'] : [] as $part) {
        if (is_string($part['text'] ?? null)) $text .= $part['text'];
    }
    if (trim($text) === '') return null;
    $records = json_decode($text, true);
    if (!is_array($records)) return null;
    $grounding = ['uris' => [], 'titles' => []];
    foreach (is_array($candidate['groundingMetadata']['groundingChunks'] ?? null)
        ? $candidate['groundingMetadata']['groundingChunks'] : [] as $chunk) {
        $web = $chunk['web'] ?? null;
        if (!is_array($web) || !is_string($web['uri'] ?? null) || !str_starts_with($web['uri'], 'https://')) continue;
        $grounding['uris'][] = $web['uri'];
        $grounding['titles'][] = is_string($web['title'] ?? null) ? $web['title'] : '';
    }
    $byIndex = [];
    foreach ($records as $record) {
        if (!is_array($record)) continue;
        $index = $record['product_index'] ?? null;
        if (!is_int($index) || $index < 0 || $index >= count($identities) || isset($byIndex[$index])) continue;
        $byIndex[$index] = $record;
    }
    $parsed = [];
    foreach ($identities as $index => $identity) {
        $quote = null;
        if (isset($byIndex[$index])) {
            $record = $byIndex[$index];
            if (is_string($record['url'] ?? null) && str_starts_with($record['url'], 'https://')) {
                $resolved = molavi_domain_market_gemini_resolve_url($record['url'], $fetch);
                if ($resolved !== null) {
                    $record['url'] = $resolved;
                    $quote = molavi_domain_market_gemini_validate($record, $identity, $grounding);
                }
            }
        }
        $parsed[$index] = $quote ? [$quote] : [];
    }
    return $parsed;
}

/**
 * Store one identity's validated quotes (design §5). Tier 1: run
 * molavi_domain_market_check_url on the cited URL — if the page has
 * JSON-LD Product data with a matching price, store THAT quote
 * (deterministic, page-verified) and mark verified='page'. Tier 2: if
 * the page has no parseable JSON-LD (or the check fails), store the
 * Gemini quote as verified='model' with its grounding citations.
 * Merges with existing candidates keyed by URL, caps at 10, and sets
 * state='ready' when ≥1 quote is stored; otherwise the row stays
 * 'no_match' with the 7-day backoff. $check is an injectable page check
 * (defaults to molavi_domain_market_check_url); the harness injects a stub.
 */
function molavi_domain_market_gemini_store(SQLite3 $db, string $key, array $identity, array $quotes, int $now, ?callable $check = null): void {
    $check = $check ?? 'molavi_domain_market_check_url';
    $stored = [];
    foreach ($quotes as $quote) {
        $page = null;
        try {
            $page = $check($quote['url'], $identity);
        } catch (MolaviWorkflowError $e) {
            $page = null;
        }
        if (is_array($page)) {
            $page['provider'] = $quote['provider'] ?? 'gemini';
            $page['verified'] = 'page';
            $page['verified_at'] = $now;
            $page['grounding'] = $quote['grounding'] ?? ['uris' => [], 'titles' => []];
            $stored[$page['url']] = $page;
            continue;
        }
        // The quote keeps the verification its source earned: 'model' for
        // Gemini, 'source' for a host-fetched listing (Torob/Digikala/
        // Emalls), 'snippet' for a Tavily search snippet. Never upgraded
        // here — only the Tier 1 page check above earns 'page'.
        $quote['verified'] = $quote['verified'] ?? 'model';
        $quote['verified_at'] = $now;
        $stored[$quote['url']] = $quote;
    }
    $row = molavi_domain_row($db, 'SELECT candidates_json,checked_at,state FROM market_price_lookups WHERE lookup_key=?', [$key]);
    // Temporal slice 2: append outgoing + incoming quote observations
    // to the append-only ledger BEFORE the merge overwrites
    // candidates_json (supplement quotes share this store).
    if (function_exists('molavi_temporal_ledger_append_quotes')) {
        try {
            $outgoing = molavi_domain_decode($row['candidates_json'] ?? '[]', []);
            if (is_array($outgoing) && $outgoing !== []) {
                molavi_temporal_ledger_append_quotes($db, (string)$key, $outgoing,
                    (int)($row['checked_at'] ?? 0), (int)$now, 'gemini_store_outgoing');
            }
            if ($stored !== []) {
                molavi_temporal_ledger_append_quotes($db, (string)$key,
                    array_values($stored), (int)$now, (int)$now, 'gemini_store');
            }
        } catch (Throwable $e) { /* ledger is best-effort */ }
    }
    $merged = array_column(molavi_domain_decode($row['candidates_json'] ?? null), null, 'url');
    foreach ($stored as $url => $quote) $merged[$url] = $quote;
    $merged = array_values($merged);
    usort($merged, static fn($a, $b) => ($a['regular_unit_price'] ?? $a['unit_price']) <=> ($b['regular_unit_price'] ?? $b['unit_price'])
        ?: strcmp($a['url'], $b['url']));
    $merged = array_slice($merged, 0, MOLAVI_MARKET_GEMINI_MAX_CANDIDATES);
    if ($merged) {
        // Slice 3 (2026-12-07): only a store that actually stored new
        // quotes refreshes checked_at. A re-read that found nothing
        // keeps the row's old quotes AND its old checked_at — the quotes
        // were not re-verified, so Rule 5's 24 h gate must still see
        // their true age. Before, an empty re-read bumped checked_at to
        // $now and a stale row looked fresh, so Rule 5 could waste a
        // pick on a quote whose own verified_at was already stale (the
        // evidence deadline runs from the quote's verified_at, so the
        // pick could never become current). The row keeps its existing
        // state; next_at still advances to the normal refresh so the row
        // is retried on schedule.
        if ($stored !== []) {
            molavi_domain_sql($db, 'UPDATE market_price_lookups SET state=?,next_at=?,checked_at=?,candidates_json=? WHERE lookup_key=?',
                ['ready', $now + MOLAVI_REFERENCE_REFRESH_SECONDS, $now, molavi_domain_json($merged), $key]);
            // Slice B: lookup history accrual (best-effort, deduped).
            if (function_exists('molavi_history_record_lookup')) {
                try { molavi_history_record_lookup($db,(string)$key,'',$merged,(int)$now,(int)$now); }
                catch (Throwable $e) { /* history is best-effort */ }
            }
        } else {
            molavi_domain_sql($db, 'UPDATE market_price_lookups SET state=?,next_at=?,checked_at=?,candidates_json=? WHERE lookup_key=?',
                [(string)($row['state'] ?? 'ready'), $now + MOLAVI_REFERENCE_REFRESH_SECONDS, (int)($row['checked_at'] ?? $now), molavi_domain_json($merged), $key]);
        }
    } else {
        molavi_domain_sql($db, 'UPDATE market_price_lookups SET state=?,next_at=?,checked_at=? WHERE lookup_key=?',
            ['no_match', $now + MOLAVI_MARKET_NO_MATCH_BACKOFF_SECONDS, $now, $key]);
    }
}

/**
 * One Gemini-grounded pass over the no-quote identities (design §6):
 * state='no_match', active=1, batched 5 per grounded prompt. Runs at most
 * once per Pacific day (the Gemini free-tier counters reset at midnight
 * Pacific); on host QuotaDeferred / grounding-unavailable it stops the
 * run and retries tomorrow — it never spins. $call injects the host call
 * (defaults to molavi_domain_market_gemini_call); $check injects the Tier 1
 * page check. Never changes molavi_domain_market_run or the 50/day
 * Basalam budget.
 *
 * DISABLED IN THE TICK (2026-12-03, daily price-check): the tick no longer
 * calls this function — Google refused the grounded call 5 times in a row
 * (429) and the day-marker below (update_option before the host loop)
 * burned the whole day on the first failed call. The function stays
 * callable for the harness (tests/native_market_gemini.php) and manual
 * use, and the validator/store in this file stay as the shared path the
 * supplement run stores through. Do NOT re-enable it in the tick without
 * fixing the marker (write it only after a successful host call) and
 * confirming Google answers again.
 */
function molavi_domain_market_gemini_run(int $now, ?callable $call = null, ?callable $check = null): void {
    $day = molavi_domain_market_gemini_pacific_day($now);
    if ((string)get_option('molavi_market_gemini_last_day', '') === $day) return;
    $rows = molavi_domain_read('reference', static fn(SQLite3 $db) => molavi_domain_rows($db,
        "SELECT lookup_key,identity_json FROM market_price_lookups WHERE active=1 AND state='no_match' ORDER BY next_at,lookup_key"));
    if (!$rows) return;
    if ($call === null && molavi_domain_railway_bridge() === null) return;
    update_option('molavi_market_gemini_last_day', $day, false);
    $call = $call ?? 'molavi_domain_market_gemini_call';
    foreach (array_chunk($rows, MOLAVI_MARKET_GEMINI_BATCH_SIZE) as $batch) {
        $identities = [];
        $keys = [];
        foreach ($batch as $row) {
            try {
                $identity = molavi_domain_decode($row['identity_json']);
            } catch (Throwable $e) {
                continue;
            }
            if (!is_array($identity) || empty($identity['terms'])) continue;
            $identities[] = $identity;
            $keys[] = $row['lookup_key'];
        }
        if (!$identities) continue;
        try {
            $response = $call(molavi_domain_market_gemini_prompt($identities));
        } catch (MolaviExtractQuotaDeferred $e) {
            return;
        } catch (MolaviExtractError $e) {
            return;
        }
        $parsed = molavi_domain_market_gemini_parse(is_array($response) ? $response : [], $identities);
        if ($parsed === null) continue;
        foreach ($identities as $index => $identity) {
            $key = $keys[$index];
            $quotes = $parsed[$index] ?? [];
            molavi_domain_tx('reference', static function (SQLite3 $db) use ($key, $identity, $quotes, $now, $check): void {
                molavi_domain_market_gemini_store($db, $key, $identity, $quotes, $now, $check);
            });
        }
    }
}
