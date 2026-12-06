<?php
/** Plugin Name: Molavi Keyless Market-Price Supplements */
declare(strict_types=1);
defined('ABSPATH') || exit;

/**
 * Keyless supplements to Google grounding for regular-price discovery
 * (owner directive 2026-11-30: "Find a supplement to google grounding.
 * We can't wait on google."). Google grounding is capped at ~15-20
 * prompts/day, so the system fans out across every working keyless source
 * — Torob, Digikala, Tavily keyless, Emalls — and merges the candidates.
 * If one source is down, capped or throttled, the others carry the run;
 * no single source is ever a bottleneck.
 *
 * Live probe findings baked in (2026-11-30, host egress):
 * - Torob: JSON API, prices in تومان, skip is_adv ads, 490/429 after 2-3
 *   quick requests — the host paces it at 1 request per 45s.
 * - Digikala v2 discovery search (+ Fresh as a second pass): JSON, prices
 *   in RIAL (÷10 → تومان), no block seen at 2s pacing.
 * - Tavily keyless: POST + X-Tavily-Access-Mode: keyless, no key; prices
 *   live in the result snippets (~5 quick queries then 429).
 * - Emalls: HTML search page, prices in تومان, no throttle at 3s;
 *   exact-phrase search is brittle (silent zero-result pages).
 * Dead ends, deliberately not built: Brave, Bing, Google CSE, Together,
 * SearxNG, Common Crawl, Snapp Market, Okala, Hyperstar, DuckDuckGo
 * HTML/Lite (bot-blocks the shared egress IP), Bamilo, Modiseh.
 *
 * Shape: WordPress owns the validation and the store; the host only
 * fetches listing data and matches it (POST /pipeline/market-sources,
 * same bridge auth as /pipeline/market-search). Results land in the
 * existing market_price_lookups.candidates_json store with
 * provider='torob' / 'digikala' / 'tavily' / 'emalls', through the shared
 * Gemini validator and store (molavi-domain-market-gemini.php) — the same
 * deterministic checks (URL, price sanity, pack, terms, sizes) apply, and
 * no price is stored unless it passes them. A failed check rejects the
 * quote, it never gets stored. A quote the Tier 1 page check cannot
 * confirm keeps verified='source' (host-fetched listing) or 'snippet'
 * (Tavily: the price came from a search snippet, not a fetched page).
 * No billing, no keys.
 */

const MOLAVI_MARKET_SUPPLEMENT_BATCH_SIZE = 5;
const MOLAVI_MARKET_SUPPLEMENT_MAX_CANDIDATES = 10;
/** Anti-duplicate lease (2026-12-03, audit §2.1): one batch of 5 takes up
 * to ~4 minutes (Torob 45 s pacing), but the runtime lock goes stale after
 * 100 s, so a later tick used to re-start the same batch while the first
 * was still running — Dec 3 had 9 byte-identical repeat POSTs of 34,
 * re-spending Serper/Tavily-keyed credits. The lease is an atomic
 * add_option held from just before the host call until the batch is
 * stored (or fails); a tick that finds a live lease returns without
 * calling the host at all. It expires 60 s after the 600 s call timeout,
 * so a crashed tick blocks at most one batch, never the whole day. */
const MOLAVI_MARKET_SUPPLEMENT_LEASE_SECONDS = 660;
/** Wall-clock budget per run invocation (seconds). Torob pacing makes a
 * full pass over the no-quote pool ~70 minutes; the run stops at the
 * budget and later ticks resume (processed rows leave state='no_match',
 * unprocessed rows stay). One batch of 5 takes ~4 minutes worst case, so
 * a run may overshoot the budget by up to one batch. */
const MOLAVI_MARKET_SUPPLEMENT_TIME_BUDGET_SECONDS = 600;
/** Host call timeout: one batch of 5, Torob-paced, is ~4 minutes. */
const MOLAVI_MARKET_SUPPLEMENT_CALL_TIMEOUT = 600;

/**
 * Ask the host for one fan-out across the keyless sources
 * (POST /pipeline/market-sources). Returns the decoded results array:
 * one entry per identity with 'quotes' and per-source 'errors'. Throws
 * MolaviExtractError on any failure (unconfigured bridge, transport
 * error, non-200, invalid JSON, route error). A throttled or down source
 * is NOT an error here — it arrives inside results[].errors and the run
 * continues with the sources that answered. Never logs the bridge token.
 */
function molavi_domain_market_supplement_call(array $identities): array {
    if (!$identities) throw new MolaviExtractError('Empty market supplement identities');
    $bridge = molavi_domain_railway_bridge();
    if ($bridge === null) throw new MolaviExtractError('Railway bridge not configured');
    [$base, $token] = $bridge;
    $body = wp_json_encode(['identities' => array_values($identities)]);
    if (!is_string($body)) throw new MolaviExtractError('Market supplement request could not be encoded');
    $url = rtrim($base, '/').'/pipeline/market-sources';
    $exception = molavi_domain_railway_http_exception('/pipeline/market-sources');
    add_filter('pre_http_request', $exception, PHP_INT_MAX, 3);
    try {
        $response = wp_safe_remote_post($url, [
            'timeout' => MOLAVI_MARKET_SUPPLEMENT_CALL_TIMEOUT,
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
    if (is_wp_error($response)) throw new MolaviExtractError('Market supplement transport failed: '.$response->get_error_message());
    $data = json_decode((string) wp_remote_retrieve_body($response), true);
    if (!is_array($data)) throw new MolaviExtractError('Market supplement route returned invalid JSON');
    if (($data['ok'] ?? false) !== true) throw new MolaviExtractError('Market supplement failed: '.(string)($data['error'] ?? ''));
    if (!is_array($data['results'] ?? null)) throw new MolaviExtractError('Market supplement route returned no results');
    return $data['results'];
}

/**
 * Validate one host quote with the shared deterministic checks. The host
 * already matched the title and converted the price to تومان; WordPress
 * re-checks everything (URL, terms, sizes, pack, price sanity) through
 * molavi_domain_market_gemini_validate and rejects on ANY failure. The
 * returned quote keeps its provider and its verification level
 * ('source' for a host-fetched listing, 'snippet' for a Tavily snippet);
 * only the Tier 1 page check in the store can earn 'page'.
 */
function molavi_domain_market_supplement_validate(array $quote, array $identity): ?array {
    $provider = (string)($quote['provider'] ?? '');
    if (!in_array($provider, MOLAVI_MARKET_CANDIDATE_PROVIDERS, true) || $provider === 'gemini') return null;
    $record = [
        'title' => $quote['title'] ?? null,
        'url' => $quote['url'] ?? null,
        'merchant' => $quote['merchant'] ?? null,
        'price' => $quote['price'] ?? null,
        // Step 3a: a host-supplied regular price passes through instead
        // of being discarded. molavi_domain_market_gemini_validate
        // enforces the same bar as the WP page check (exactly one
        // SRP-style price, value >= sale price) and drops it to null
        // when it fails — the host never gets to invent one.
        'regular_price' => $quote['regular_price'] ?? null,
        // Daily price-check (2026-12-03): the host page read's basis for
        // a Digikala/Torob regular ('page_listing', 'stated_rrp',
        // 'stated_discount') travels with the quote so the validator can
        // accept a page-listing regular for those two providers only.
        'regular_price_basis' => $quote['regular_price_basis'] ?? null,
        // The host's verification level travels into the validator so the
        // page-listing regular gate can require verified='page' (a model
        // record carries no 'verified' key and can never pass it).
        'verified' => $quote['verified'] ?? null,
        'currency' => 'TMN',
        'pack_count' => $quote['pack_count'] ?? null,
        'provider' => $provider,
    ];
    $grounding = [
        'uris' => [is_string($quote['url'] ?? null) ? $quote['url'] : ''],
        'titles' => [is_string($quote['title'] ?? null) ? $quote['title'] : ''],
    ];
    $validated = molavi_domain_market_gemini_validate($record, $identity, $grounding);
    if ($validated === null) return null;
    // The host's page read stamps verified='page' on a Digikala/Torob
    // quote whose listing it re-read seconds later (daily price-check
    // 2026-12-03) — that IS the page verification, so it passes through
    // like 'source'/'snippet'/'scraped'. The store's Tier 1 check still
    // runs and can only upgrade it (a JSON-LD SRP replaces it); it never
    // downgrades a host page-read back to 'source'.
    $validated['verified'] = in_array($quote['verified'] ?? '', ['source', 'snippet', 'scraped', 'page'], true)
        ? $quote['verified'] : 'source';
    return $validated;
}

/**
 * Store one identity's validated quotes: the shared Gemini store (Tier 1
 * page check, merge by URL, cap 10, state ready / no_match with the 7-day
 * backoff). Shared on purpose — the supplement candidates live in the
 * same candidates_json store, under the same rules, as the Gemini ones.
 */
function molavi_domain_market_supplement_store(SQLite3 $db, string $key, array $identity, array $quotes, int $now, ?callable $check = null): void {
    molavi_domain_market_gemini_store($db, $key, $identity, $quotes, $now, $check);
}

/**
 * One supplement pass over the unpriced identities: state='no_match' OR
 * 'queued', plus ready rows whose quotes went stale (>24 h) or that hold
 * no regular-priced quote (slice 3, 2026-12-07) — active=1, batched 5 per
 * host call. Daily price-check
 * (2026-12-03): 'queued' rows join the pool — never-searched products
 * used to wait for the Basalam budget to reach them (42 rows, audit §6)
 * and now get a fan-out attempt on day one. There is no once-per-day
 * guard like the Gemini run's — a full pass is Torob-paced to ~70-150
 * minutes and spans ticks — so progress is a per-day cursor instead: the
 * option 'molavi_market_supplement_cursor' holds {day, key}, the last
 * processed lookup_key of the current pass, and rows are selected by
 * lookup_key > cursor in key order. A run stops at the wall-clock budget
 * (or on a host error) and the next tick resumes after the cursor; when a
 * run processes every remaining row the pass is done and
 * 'molavi_market_supplement_done_day' is set, so the pass runs at most
 * once per Pacific day. A row that found nothing keeps state='no_match'
 * with the 7-day backoff (which gates the Basalam/Tavily runner); the
 * next day's pass retries it. On a host error the run stops and retries
 * next tick — it never spins. A live anti-duplicate lease (see
 * MOLAVI_MARKET_SUPPLEMENT_LEASE_SECONDS) stops a later tick from
 * re-calling the host for a batch still in flight. $call injects the host
 * call (defaults to molavi_domain_market_supplement_call); $check injects
 * the Tier 1 page check. Never changes molavi_domain_market_run, the
 * 25/day Basalam budget, or the Gemini run.
 *
 * Daily report: every invocation updates the
 * 'molavi_market_daily_report' option {day, checked, with_quotes,
 * zero_quote_keys (capped 200), empty_terms_keys, provider_errors} so
 * the products that found nothing anywhere — including garbled
 * extraction artefacts no listing will ever match — are listed
 * explicitly instead of silently skipped.
 */
function molavi_domain_market_supplement_run(int $now, ?callable $call = null, ?callable $check = null): void {
    $day = molavi_domain_market_gemini_pacific_day($now);
    if ((string)get_option('molavi_market_supplement_done_day', '') === $day) return;
    $cursor = get_option('molavi_market_supplement_cursor', []);
    $cursorKey = (is_array($cursor) && ($cursor['day'] ?? '') === $day) ? (string)($cursor['key'] ?? '') : '';
    // Slice 3 (2026-12-07): the pool is no longer no_match/queued only.
    // Ready rows whose quotes went stale (>24 h, Rule 5's window) or
    // that hold no regular-priced quote are re-read too. market_run
    // re-checks a ready row only about every 2 days (25/day Basalam
    // budget over ~51 ready rows), so most ready rows were unpickable
    // most of the time, and ready-but-regular-less rows were never
    // re-read at all. A re-read is a fresh host fan-out
    // (Torob/Digikala/Tavily/Emalls), not a Basalam re-check, so it
    // costs no Basalam budget and refreshes the row honestly: the store
    // only advances checked_at when it actually stores new quotes. The
    // ready filter needs candidates_json decoded, so it runs in PHP;
    // the cursor still applies by lookup_key across the merged,
    // key-sorted pool.
    $staleSeconds = defined('MOLAVI_AUTO99_RULE5_STALE_SECONDS') ? MOLAVI_AUTO99_RULE5_STALE_SECONDS : 86400;
    $rows = molavi_domain_read('reference', static function (SQLite3 $db) use ($cursorKey, $now, $staleSeconds): array {
        $all = molavi_domain_rows($db,
            "SELECT lookup_key,identity_json,candidates_json,checked_at,state FROM market_price_lookups WHERE active=1 AND state IN ('no_match','queued','ready') AND lookup_key>? ORDER BY lookup_key",
            [$cursorKey]);
        $pool = [];
        foreach ($all as $row) {
            if ((string)($row['state'] ?? '') === 'ready') {
                $checked = (int)($row['checked_at'] ?? 0);
                if ($checked > 0 && $now - $checked < $staleSeconds) {
                    // Fresh ready row: re-read only if it holds no regular.
                    $hasRegular = false;
                    try {
                        foreach (molavi_domain_decode($row['candidates_json'] ?? null) as $quote) {
                            if (is_array($quote) && (int)($quote['regular_unit_price'] ?? 0) > 0) { $hasRegular = true; break; }
                        }
                    } catch (Throwable $e) { $hasRegular = false; }
                    if ($hasRegular) continue;
                }
            }
            $pool[] = ['lookup_key' => $row['lookup_key'], 'identity_json' => $row['identity_json']];
        }
        return $pool;
    });
    if (!$rows) {
        update_option('molavi_market_supplement_done_day', $day, false);
        update_option('molavi_market_supplement_cursor', [], false);
        return;
    }
    if ($call === null && molavi_domain_railway_bridge() === null) return;
    $call = $call ?? 'molavi_domain_market_supplement_call';
    $report = get_option('molavi_market_daily_report', []);
    if (!is_array($report) || ($report['day'] ?? '') !== $day) {
        $report = ['day' => $day, 'checked' => 0, 'with_quotes' => 0,
            'zero_quote_keys' => [], 'empty_terms_keys' => [], 'provider_errors' => []];
    }
    $started = microtime(true);
    $handled = 0;
    foreach (array_chunk($rows, MOLAVI_MARKET_SUPPLEMENT_BATCH_SIZE) as $batch) {
        if (microtime(true) - $started >= MOLAVI_MARKET_SUPPLEMENT_TIME_BUDGET_SECONDS) break;
        $identities = [];
        $keys = [];
        foreach ($batch as $row) {
            try {
                $identity = molavi_domain_decode($row['identity_json']);
            } catch (Throwable $e) {
                continue;
            }
            if (!is_array($identity) || empty($identity['terms'])) {
                if (count($report['empty_terms_keys']) < 200) $report['empty_terms_keys'][] = $row['lookup_key'];
                continue;
            }
            $identities[] = $identity;
            $keys[] = $row['lookup_key'];
        }
        $results = null;
        if ($identities) {
            // Anti-duplicate lease: hold it across the host call. A second
            // tick that finds a live lease for this batch (or any batch —
            // one batch in flight is enough) returns without calling the
            // host, so the same 5 identities are never searched twice.
            $fingerprint = $day.':'.($keys[0] ?? '').':'.end($keys);
            $lease = ['until' => $now + MOLAVI_MARKET_SUPPLEMENT_LEASE_SECONDS, 'batch' => $fingerprint];
            if (!add_option('molavi_market_supplement_lease', $lease, '', false)) {
                $existing = get_option('molavi_market_supplement_lease', []);
                if (is_array($existing) && (int)($existing['until'] ?? 0) > $now) {
                    break;  // A batch is in flight — resume on a later tick.
                }
                delete_option('molavi_market_supplement_lease');
                if (!add_option('molavi_market_supplement_lease', $lease, '', false)) break;
            }
            try {
                $results = $call($identities);
            } catch (MolaviExtractError $e) {
                delete_option('molavi_market_supplement_lease');
                break;  // Host error: stop, cursor stays — next tick retries this batch.
            }
            delete_option('molavi_market_supplement_lease');
        }
        if (is_array($results)) {
            foreach ($identities as $index => $identity) {
                $key = $keys[$index];
                $result = $results[$index] ?? null;
                $quotes = [];
                if (is_array($result)) {
                    foreach (is_array($result['quotes'] ?? null) ? $result['quotes'] : [] as $quote) {
                        if (!is_array($quote)) continue;
                        $validated = molavi_domain_market_supplement_validate($quote, $identity);
                        if ($validated !== null) $quotes[] = $validated;
                    }
                    foreach (is_array($result['errors'] ?? null) ? $result['errors'] : [] as $provider => $error) {
                        $report['provider_errors'][$provider] = (string)$error;
                    }
                }
                $report['checked']++;
                if ($quotes) $report['with_quotes']++;
                elseif (count($report['zero_quote_keys']) < 200) $report['zero_quote_keys'][] = $key;
                molavi_domain_tx('reference', static function (SQLite3 $db) use ($key, $identity, $quotes, $now, $check): void {
                    molavi_domain_market_supplement_store($db, $key, $identity, $quotes, $now, $check);
                });
            }
        }
        // Every row in the batch is handled — stored, skipped (no usable
        // identity), or answered with malformed results (retried tomorrow,
        // never spun on here). The cursor advances past the whole batch.
        $handled += count($batch);
        update_option('molavi_market_supplement_cursor', ['day' => $day, 'key' => end($batch)['lookup_key']], false);
        update_option('molavi_market_daily_report', $report, false);
    }
    if ($handled >= count($rows)) {
        update_option('molavi_market_supplement_done_day', $day, false);
        update_option('molavi_market_supplement_cursor', [], false);
    }
}
