<?php
/** Plugin Name: Molavi Online Market Price References */
declare(strict_types=1);
defined('ABSPATH') || exit;

const MOLAVI_MARKET_DAILY_LOOKUPS = 50;
// A search that finds no comparable listing is not retried the next day:
// it would eat one of the 50 daily searches every day. Back it off a week
// so the budget goes to products never searched. The owner can still
// re-search from the tab once the product's next turn arrives.
const MOLAVI_MARKET_NO_MATCH_BACKOFF_SECONDS = 604800;
// A 429 (Basalam/Tavily rate limit) is transient: pause the row 15 min
// and retry it later (2026-12-07 fix). The old code set the whole day's
// budget to the cap and parked the row until tomorrow, so one 429 ended
// Basalam for the day.
const MOLAVI_MARKET_QUOTA_BACKOFF_SECONDS = 900;

/**
 * Sanity of one market quote's regular price against the supplier (sale)
 * price, pack basis — the "very low regular price" rule. Mirrors the
 * implied-spread formula of molavi_domain_market_agreement_classify():
 * regular_pack = regular_unit_price x pack_count (the product's pack
 * count); sale_pack = the sheet Sale Price (pack basis);
 * implied = (regular_pack - sale_pack) / regular_pack.
 *
 * Returns ['status'=>..., 'reason_code'=>..., 'implied_spread'=>float|null,
 * 'regular_pack_price'=>int|null]:
 *  - 'reject' / 'regular_at_or_below_cost': implied <= 0. A retail regular
 *    price at or below the wholesale supply price cannot be a functioning
 *    regular price. Never stored as a candidate, never pickable.
 *  - 'thin' / 'spread_too_thin': 0 < implied < 0.12. The quote stays a
 *    visible candidate but is excluded from every automatic pick and from
 *    the suggested price. The owner may still pick it manually.
 *  - 'ok': implied >= 0.12 — unaffected. The wide side (implied > 0.60)
 *    is left as-is; market-agreement already disagrees there.
 *  - 'unknown' / 'invalid_price': the quote carries no regular_unit_price,
 *    or there is no usable sale price — nothing to judge, so the quote
 *    passes through unchanged (today's behaviour). It judges an actual
 *    regular price only: a quote without one is not rejected on its
 *    current price. (Step 3b note: an earlier draft of this comment
 *    claimed a unit_price fallback; the code never had one.)
 * The 0.12 floor is MOLAVI_MARKET_AGREEMENT_MIN_SPREAD (= min_margin)
 * when the agreement file is loaded, else the same value literally.
 */
function molavi_domain_market_quote_sanity(array $quote, float $salePrice, int $pack): array {
    $unit = (int)($quote['regular_unit_price'] ?? 0);
    $pack = max(1, $pack);
    if ($unit <= 0 || $salePrice <= 0) {
        return ['status'=>'unknown', 'reason_code'=>'invalid_price', 'implied_spread'=>null, 'regular_pack_price'=>null];
    }
    $regularPack = $unit * $pack;
    $implied = ($regularPack - $salePrice) / $regularPack;
    if ($implied <= 0) {
        return ['status'=>'reject', 'reason_code'=>'regular_at_or_below_cost', 'implied_spread'=>$implied, 'regular_pack_price'=>$regularPack];
    }
    $minSpread = defined('MOLAVI_MARKET_AGREEMENT_MIN_SPREAD') ? (float)MOLAVI_MARKET_AGREEMENT_MIN_SPREAD : 0.12;
    if ($implied < $minSpread) {
        return ['status'=>'thin', 'reason_code'=>'spread_too_thin', 'implied_spread'=>$implied, 'regular_pack_price'=>$regularPack];
    }
    return ['status'=>'ok', 'reason_code'=>null, 'implied_spread'=>$implied, 'regular_pack_price'=>$regularPack];
}

/** Sheet Sale Price (pack basis) for a market subject, or 0 when the
 * product/offer row carries none. Mirrors the record G4 reads for the
 * same subject: the product row first, else the offer row. */
function molavi_domain_market_sale_price(?array $subject, array $tables): float {
    if (!$subject) return 0.0;
    $productId = (string)($subject['product_id'] ?? '');
    if ($productId !== '') {
        foreach (molavi_domain_records($tables['Products'] ?? []) as $record) {
            if ((string)($record['Product ID'] ?? '') === $productId)
                return (float)molavi_domain_positive_price($record['Sale Price'] ?? null);
        }
    }
    $offerId = (string)($subject['offer_id'] ?? '');
    if ($offerId !== '') {
        foreach (molavi_domain_records($tables['Offers'] ?? []) as $record) {
            if ((string)($record['Offer ID'] ?? '') === $offerId)
                return (float)molavi_domain_positive_price($record['Sale Price'] ?? null);
        }
    }
    return 0.0;
}
// --- auto99 Rule 6: market-search starvation fixes (2026-11-30) ---
//
// Probe 2026-11-30 ~17:43: 25/25 budget used every day Nov 21-30, but 64
// queued rows (priority -1, seeded Nov 25) were NEVER searched — priority 0
// re-checks always beat them in `ORDER BY priority DESC, next_at` — and 5
// of the 17 quoted products already scored quotes_stale because the
// re-check budget was spent on no_match retries first. Two mechanisms
// break the starvation, both fail-safe (if no -1 row is due, the reserve
// is simply unused and the runner falls through to normal ordering):
//   (a) RESERVE: once 40 of the 50 daily searches are spent, the rest of
//       the day is reserved for first-time searches (priority -1 rows that
//       have never been checked). 10/day reserved clears the 64-row queue
//       in ~7 days even while re-checks keep running.
//   (b) PROMOTION: a -1 row whose next_at is >= 5 days overdue is treated
//       as priority 0 for ordering, so an ancient queued row competes with
//       re-checks instead of waiting behind them forever.
const MOLAVI_AUTO99_MARKET_FIRST_SEARCH_RESERVE = 10;
const MOLAVI_AUTO99_MARKET_FIRST_SEARCH_OVERDUE_SECONDS = 432000; // 5 days

function molavi_domain_market_key(): string {
    return trim((string)(defined('MOLAVI_TAVILY_API_KEY') ? MOLAVI_TAVILY_API_KEY
        : (getenv('MOLAVI_TAVILY_API_KEY') ?: getenv('TAVILY_API_KEY'))));
}

function molavi_domain_market_missing_price(array $row): bool {
    return !molavi_domain_positive_price($row['Consumer Price'] ?? null)
        && !molavi_domain_positive_price($row['Actual Price'] ?? null);
}

function molavi_domain_market_terms(string $text): array {
    foreach (['weight','volume'] as $kind) $text=preg_replace(molavi_domain_measure_pattern($kind),' ',molavi_domain_digits($text));
    $text=molavi_domain_clean_title($text);
    $text=preg_replace('~(*UCP)\b\d+\s*(?:تایی|طعم|مزه|رنگ|مدل|نوع)\b~u',' ',$text);
    return array_values(array_unique(array_diff(explode(' ',molavi_domain_normalize_name($text)),
        ['','خرید','فروش','قیمت','موجود','کارتن','باکس','بسته','تکی','عدد','عددی','تایی','در','با','طعم'])));
}

function molavi_domain_market_identity(array $row): ?array {
    $name=trim((string)($row['Product Name']??''));
    if ($name===''||molavi_domain_strlen($name)>180) return null;
    $brand=molavi_domain_normalize_name((string)($row['Brand']??''));
    $variant=array_values(array_filter(molavi_domain_market_terms((string)($row['Variation Type']??'')),
        static fn($term)=>!is_numeric($term)));
    $terms=molavi_domain_market_terms($name.' '.$brand.' '.implode(' ',$variant));
    if (!$terms) return null;
    $size=[];
    foreach (['volume'=>'Volume','weight'=>'Weight'] as $kind=>$field) {
        $display=molavi_domain_extract_measurement((string)($row[$field]??''),$kind)
            ?:molavi_domain_extract_measurement($name,$kind);
        if ($display!=='') $size[$kind]=$display;
    }
    // An assortment gives no evidence for an individual flavour or SKU.
    $assortment=(bool)preg_match('~(*UCP)\b(?:[2-9]|[1-9]\d+)\s*(?:طعم|مزه|رنگ|مدل|نوع)\b~u',molavi_domain_digits($name))&&!$variant;
    sort($terms);
    $identity=['terms'=>$terms,'sizes'=>$size,'assortment'=>$assortment];
    $declared=$row['Package Count']??'';
    $pack=molavi_domain_title_count($name,true)??molavi_domain_title_count($name)
        ??(is_numeric($declared)&&(int)$declared==(float)$declared?(int)$declared:0);
    if ($pack>1&&$pack<=10000) $identity['pack_count']=$pack;
    return $identity;
}

// Fix #1 — Brand/Variation provenance for the Basalam matcher. This is
// NOT part of the identity: the identity is hashed as the lookup key
// (molavi_domain_hash) and the seed only preserves candidates when the
// key is stable, so adding fields would re-key every product and orphan
// every stored quote. It also does NOT change the search terms (the
// research proved the enriched terms are byte-identical to the tick's
// last search for 0/30). It labels which identity terms are variation
// words, so the matcher can tell a missing variation word from a
// missing core term. Brand comes ONLY from the Brand column — never
// guessed from the name (the extraction rule: "Leave brand null when
// the message names no brand. Never guess a brand"), so for the 50/99
// no_quotes rows with an empty Brand column brand_terms is empty, and
// that is correct. Variation comes from the Variation Type column
// (same non-numeric terms the identity builder merges into `terms`)
// plus name-derived variation words ("در X" / طعم|مزه|رنگ|مدل|نوع
// markers) for rows whose column is empty — measured 0/59 for the
// empty-variation rows, but it covers future rows whose name carries
// the marker. Name-derivation only labels words already in the
// identity terms; it never invents a term.
function molavi_domain_market_identity_provenance(array $row,?array $identity=null): array {
    $identity=$identity??molavi_domain_market_identity($row);
    $variation=array_values(array_filter(molavi_domain_market_terms((string)($row['Variation Type']??'')),
        static fn($term)=>!is_numeric($term)));
    if ($identity) {
        $variation=array_merge($variation,molavi_domain_market_identity_name_variations((string)($row['Product Name']??''),$identity['terms']??[]));
    }
    return ['brand_terms'=>molavi_domain_market_terms((string)($row['Brand']??'')),
        'variation_terms'=>array_values(array_unique($variation))];
}

function molavi_domain_market_identity_name_variations(string $name,array $terms): array {
    $words=preg_split('/\s+/u',trim(molavi_domain_normalize_name($name)));
    if (!$words) return [];
    $markers=['طعم','مزه','رنگ','مدل','نوع'];
    $found=[];$after=false;
    foreach ($words as $word) {
        if ($after) {$found[]=$word;$after=false;continue;}
        if ($word==='در'||in_array($word,$markers,true)) $after=true;
    }
    return array_values(array_intersect($found,$terms));
}

// Recover the Brand/Variation provenance for a stored identity by
// matching its terms+sizes against the Products sheet — the same
// orphan-resolver pattern as molavi_domain_auto99_market_resolve_orphan
// (terms+sizes, exactly one match wins). Ambiguous, absent or unreadable
// rows return [] and the matcher stays strict (fail-closed). $rows is an
// injectable override for tests (a list of product records); when null
// the sheet is read once (5 s transient cache, so a tick that just
// loaded Products pays nothing). The tick's run calls this once per
// lookup, only when the lookup is not pinned (pinned skips Basalam).
function molavi_domain_market_identity_provenance_for(array $identity,?array $rows=null): array {
    if (empty($identity['terms'])) return [];
    if ($rows===null) {
        if (!function_exists('molavi_domain_sheets')||!function_exists('molavi_domain_records')) return [];
        try {
            $rows=molavi_domain_records(molavi_domain_sheets(['Products'])['Products']??[]);
        } catch (\Throwable $e) {
            return [];
        }
    }
    if (!is_array($rows)) return [];
    $terms=array_values($identity['terms']);sort($terms);
    $sizes=$identity['sizes']??[];
    $matches=[];
    foreach ($rows as $row) {
        if (!is_array($row)||trim((string)($row['Product Name']??''))==='') continue;
        $candidate=molavi_domain_market_identity($row);
        if (!$candidate) continue;
        $candidateTerms=array_values($candidate['terms']);sort($candidateTerms);
        if ($candidateTerms!==$terms) continue;
        if (($candidate['sizes']??[])!=$sizes) continue;
        $matches[]=[$row,$candidate];
    }
    if (count($matches)!==1) return [];
    return molavi_domain_market_identity_provenance($matches[0][0],$matches[0][1]);
}

function molavi_domain_market_previous_key(array $identity): string {
    unset($identity['pack_count']);
    return molavi_domain_hash($identity);
}

function molavi_domain_market_keep_saved_source(SQLite3 $db,array $identity,int $now): void {
    if (!isset($identity['pack_count'])) return;
    // Earlier releases saved only single-unit quotes, which are still comparable.
    molavi_domain_sql($db,"INSERT INTO market_price_lookups(lookup_key,identity_json,state,next_at,checked_at,
        candidates_json,selected_url,selected_by,selected_at)
        SELECT ?,?,'ready',?,checked_at,candidates_json,selected_url,selected_by,selected_at
        FROM market_price_lookups WHERE lookup_key=? AND selected_url IS NOT NULL
        ON CONFLICT(lookup_key) DO NOTHING",
        [molavi_domain_hash($identity),molavi_domain_json($identity),$now,molavi_domain_market_previous_key($identity)]);
}

/**
 * auto99 Rule 6, fix 2 — is this product's regular price EXPIRED?
 * A present price whose evidence deadline has passed (offer stamp + 14d,
 * reference deadline, sync-ledger deadline, link-check renewal — all via
 * molavi_domain_regular_price_evidence, the same judgement the cards use).
 * Pure except for the evidence read; any failure to judge fails CLOSED
 * (not expired) so an unjudgeable price never seeds a search on a guess.
 * 'unverified' (no deadline ever proven) is NOT expired: it never had a
 * current price to lose, so it is not a renewal case.
 */
function molavi_domain_auto99_market_expired_price(array $record, array $offer, int $now): bool {
    $price = molavi_domain_positive_price($record['Consumer Price'] ?? null)
        ?: molavi_domain_positive_price($record['Actual Price'] ?? null);
    if ($price <= 0 || !function_exists('molavi_domain_regular_price_evidence')) return false;
    try {
        $evidence = molavi_domain_regular_price_evidence($record, $offer, null, $now);
    } catch (Throwable $e) {
        return false;
    }
    return ($evidence['state'] ?? '') === 'expired';
}

function molavi_domain_market_records(array $tables, ?int $now = null): array {
    $current=[];$eligible=[];
    $products=molavi_domain_records($tables['Products']??[]);$offers=molavi_domain_records($tables['Offers']??[]);
    $offersById=array_column($offers,null,'Offer ID');
    $saved=molavi_domain_market_source_rows();
    $tracked=molavi_domain_market_catalog_sources($products,$offers,$saved);
    foreach ($products as $row) {
        $offer=trim((string)($row['Latest Offer ID']??''));
        if ($offer==='') continue;
        $current[$offer]=true;
        if (empty($tracked[$row['Product ID']??'']['price'])
            &&($identity=molavi_domain_market_identity($row))) {
            // Missing regular price seeds a search (original rule). With
            // $now given, an EXPIRED regular price seeds one too (Rule 6
            // fix 2): the price exists but its deadline has passed, so the
            // product needs a renewal search exactly like a missing one.
            // A current price never seeds; an assortment never seeds.
            if (molavi_domain_market_missing_price($row)
                || ($now !== null && molavi_domain_auto99_market_expired_price($row, $offersById[$offer] ?? [], $now))) {
                $eligible[$offer]=$identity;
            }
        }
    }
    $reviewable=array_fill_keys(array_column(molavi_domain_ai_review_cases($tables,null,false,PHP_INT_MAX),'offer_id'),true);
    foreach ($offers as $row) {
        $offer=(string)($row['Offer ID']??'');
        if (!isset($current[$offer])&&isset($reviewable[$offer])&&empty($saved['offer:'.$offer]['url'])&&molavi_domain_market_missing_price($row)
            &&($identity=molavi_domain_market_identity($row))) $eligible[$offer]=$identity;
    }
    return $eligible;
}

function molavi_domain_market_seed(array $identities,int $now): void {
    $rows=[];
    foreach ($identities as $identity) if (!$identity['assortment']) $rows[molavi_domain_hash($identity)]=$identity;
    molavi_domain_tx('reference',static function(SQLite3 $db)use($rows,$now): void {
        // Rows seeded by the market-agreement runner (priority -1) are not
        // owned by this seed: they stay active so stale-supplier items keep
        // their lookup queue, and a row that becomes missing-price eligible
        // is promoted back to the default priority.
        molavi_domain_sql($db,'UPDATE market_price_lookups SET active=0 WHERE active=1 AND priority>=0');
        foreach ($rows as $key=>$identity) {
            molavi_domain_market_keep_saved_source($db,$identity,$now);
            molavi_domain_sql($db,'INSERT INTO market_price_lookups(lookup_key,identity_json,next_at) VALUES(?,?,?)
                ON CONFLICT(lookup_key) DO UPDATE SET active=1,priority=max(priority,0)',[$key,molavi_domain_json($identity),$now]);
        }
    });
}

/**
 * Daily price-check (2026-12-03): which products the seed deliberately
 * never searches, and why — so nothing is silently dropped (audit §6).
 * Re-scans the Products sheet with the same predicates as
 * molavi_domain_market_records() and lists every product row that cannot
 * enter the lookup queue: no Latest Offer ID (never seeded), no usable
 * identity (empty name, or no search terms), or an assortment (no single
 * item to match — an assortment gives no evidence for one flavour/SKU).
 * Products WITH a current regular price are not listed: they are covered,
 * they simply need no search. Returns ['day'=>..., 'counts'=>[reason=>n],
 * 'excluded'=>[{product_id, name, reason}, ...]] capped at 500 rows.
 * Garbled identities (extraction artefacts such as '000 65 اورگانیک…'
 * that no shop listing will ever match) cannot be detected by a rule
 * without false positives — they surface instead in the supplement
 * daily report as rows that found nothing on every pass
 * (molavi_market_daily_report.zero_quote_keys).
 */
function molavi_domain_market_seed_exclusions(array $tables,int $now): array {
    $excluded=[];$counts=['no_latest_offer'=>0,'no_identity'=>0,'assortment'=>0];
    foreach (molavi_domain_records($tables['Products']??[]) as $row) {
        $name=trim((string)($row['Product Name']??''));
        $reason=null;
        if (trim((string)($row['Latest Offer ID']??''))==='') $reason='no_latest_offer';
        elseif (($identity=molavi_domain_market_identity($row))===null) $reason='no_identity';
        elseif (!empty($identity['assortment'])) $reason='assortment';
        if ($reason===null) continue;
        $counts[$reason]++;
        if (count($excluded)<500) $excluded[]=[
            'product_id'=>(string)($row['Product ID']??''),
            'name'=>$name,'reason'=>$reason];
    }
    return ['day'=>gmdate('Y-m-d',$now),'counts'=>$counts,'excluded'=>$excluded];
}

/** Write the daily exclusion list (see above) to its option, best effort. */
function molavi_domain_market_seed_exclusions_write(array $tables,int $now): void {
    try {
        update_option('molavi_market_seed_exclusions',
            molavi_domain_market_seed_exclusions($tables,$now),false);
    } catch (Throwable $e) {
        error_log('[molavi-native] market_seed_exclusions_pending');
    }
}

function molavi_domain_market_url($value): ?string {
    if (!is_string($value)||strlen($value)>1600||!filter_var($value,FILTER_VALIDATE_URL)) return null;
    $parts=parse_url($value);$host=strtolower($parts['host']??'');
    if (($parts['scheme']??'')!=='https'||isset($parts['user'])||isset($parts['pass'])||isset($parts['fragment'])
        ||($parts['port']??443)!==443||!str_contains($host,'.')||filter_var($host,FILTER_VALIDATE_IP)
        ||rtrim($host,'.')==='molavisale.ir'||str_ends_with(rtrim($host,'.'),'.molavisale.ir')) return null;
    return $value;
}

function molavi_domain_market_product_nodes(array $schema): array {
    $nodes=[];
    foreach (array_is_list($schema)?$schema:[$schema] as $node) {
        if (!is_array($node)) continue;
        if (in_array('Product',(array)($node['@type']??[]),true)) $nodes[]=$node;
        if (is_array($node['@graph']??null)) foreach ($node['@graph'] as $child) {
            if (is_array($child)&&in_array('Product',(array)($child['@type']??[]),true)) $nodes[]=$child;
        }
    }
    return $nodes;
}

function molavi_domain_market_toman($price,string $currency): int {
    if (is_string($price)) $price=str_replace(['٬',','],'',molavi_domain_digits($price));
    if (!is_numeric($price)||(float)$price>1e13||(float)$price<1) return 0;
    return (int)round((float)$price/(in_array($currency,['IRR','ریال'],true)?10:1));
}

// The listing image for a market page: the structured product image first,
// the social preview image when the listing carries none. Shared by the
// strict verifier and the place-a-link path so both show the same photo.
function molavi_domain_market_page_image(string $html,string $url,$img): ?string {
    if (is_array($img)&&array_is_list($img)) $img=$img[0]??null;
    if (is_array($img)) $img=$img['contentUrl']??$img['url']??null;
    if (!is_string($img)||$img==='') {
        preg_match_all('~<meta\b[^>]{1,1200}>~i',$html,$meta);
        foreach (array_slice($meta[0],0,100) as $tag) {
            if (preg_match('~\b(?:property|name)\s*=\s*["\']og:image(?::secure_url)?["\']~i',$tag)
                && preg_match('~\bcontent\s*=\s*(["\'])(.*?)\1~i',$tag,$value)) {$img=$value[2];break;}
        }
    }
    if (!is_string($img)||$img==='') return null;
    $img=html_entity_decode($img,ENT_QUOTES|ENT_HTML5,'UTF-8');
    if (str_starts_with($img,'//')) $img='https:'.$img;
    elseif (str_starts_with($img,'/')) $img='https://'.parse_url($url,PHP_URL_HOST).$img;
    return molavi_domain_market_photo_url($img);
}

function molavi_domain_market_page_title(string $html): string {
    preg_match_all('~<meta\b[^>]{1,1200}>~i',$html,$meta);
    foreach (array_slice($meta[0],0,100) as $tag) {
        if (preg_match('~\b(?:property|name)\s*=\s*["\']og:title["\']~i',$tag)
            && preg_match('~\bcontent\s*=\s*(["\'])(.*?)\1~i',$tag,$value)
            && trim($value[2])!=='') return trim(html_entity_decode(strip_tags($value[2]),ENT_QUOTES|ENT_HTML5,'UTF-8'));
    }
    if (preg_match('~<title[^>]*>(.*?)</title\s*>~is',$html,$m)&&trim($m[1])!=='')
        return trim(html_entity_decode(strip_tags($m[1]),ENT_QUOTES|ENT_HTML5,'UTF-8'));
    return '';
}

// Fuzzy Persian name matching for a shop listing. Spaces and half-spaces
// vanish (آب جو is آبجو), Arabic letter variants are unified, and known
// synonyms are canonicalised (ماءالشعیر is آبجو). Every identity term must
// survive as a substring of the squashed page title; a term that only
// appears inside a longer word can still slip through (e.g. جو inside
// جوان), so this is verification of a link the owner pasted, not proof on
// its own — the strict verifier keeps its own token check for discovery.
function molavi_domain_market_fuzzy_name(string $value): string {
    $value=molavi_domain_digits($value);
    $value=strtr($value,['ي'=>'ی','ك'=>'ک','ة'=>'ه','ؤ'=>'و','إ'=>'ا','أ'=>'ا','ٱ'=>'ا']);
    $value=preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}\x{200C}\x{200D}\s]+/u','',$value);
    $value=str_replace(['ماءالشعیر','ماءالشعير'],'آبجو',$value);
    $value=preg_replace('/[^\pL\pN]/u','',$value);
    return function_exists('mb_strtolower')?mb_strtolower($value,'UTF-8'):strtolower($value);
}

function molavi_domain_market_name_matches(array $identity,string $pageName,string $brand=''): bool {
    $hay=molavi_domain_market_fuzzy_name($pageName.' '.$brand);
    if ($hay==='') return false;
    foreach ($identity['terms'] as $term) {
        $needle=molavi_domain_market_fuzzy_name($term);
        if ($needle===''||!str_contains($hay,$needle)) return false;
    }
    return true;
}

// Step 4 — guarded fuzzy name matching, the logged fallback for discovery
// (molavi_domain_market_from_page), Gemini validation and Rule 5. The strict
// token check runs first; only when it fails does this run, and the caller
// records which path matched ('strict' vs 'fuzzy') on the quote, so a bad
// accept is traceable in candidates_json / quote_json.
// SUBSTRING GUARD — a word-boundary rule, not a denylist (slice 4 §2 left
// the choice open; the code supports this cleanly because terms are single
// words): a term matches fuzzily only when it is a whole squashed word, or
// sits inside a squashed word that segments ENTIRELY into identity terms
// (تنماهی = تن + ماهی), or equals the run of adjacent squashed words
// (آب + جو = آبجو). A term inside an unrelated longer word (جو inside جوان
// — جوان does not segment into identity terms) never matches. Pack and size
// checks stay strict everywhere this is used: a fuzzy name never overrides
// a pack/size mismatch.
function molavi_domain_market_fuzzy_words(string $text): array {
    $words=[];
    foreach (preg_split('/\s+/u',trim($text)) as $word) {
        $squashed=molavi_domain_market_fuzzy_name((string)$word);
        if ($squashed!=='') $words[]=$squashed;
    }
    return $words;
}
function molavi_domain_market_fuzzy_word_segments(string $word,array $terms): bool {
    $len=function_exists('mb_strlen')?mb_strlen($word,'UTF-8'):strlen($word);
    $reach=array_fill(0,$len+1,false);$reach[0]=true;
    $sub=function_exists('mb_substr')
        ?static fn(string $s,int $i,int $l):string=>mb_substr($s,$i,$l,'UTF-8')
        :static fn(string $s,int $i,int $l):string=>substr($s,$i,$l);
    $strlen=function_exists('mb_strlen')
        ?static fn(string $s):int=>mb_strlen($s,'UTF-8')
        :static fn(string $s):int=>strlen($s);
    for ($i=0;$i<$len;$i++) {
        if (!$reach[$i]) continue;
        foreach ($terms as $term) {
            $tlen=$strlen($term);
            if ($tlen===0||$i+$tlen>$len) continue;
            if ($sub($word,$i,$tlen)===$term) $reach[$i+$tlen]=true;
        }
    }
    return $reach[$len];
}
// Name-match path for one listing title (+ brand): 'strict' when every
// identity term is an exact token, 'fuzzy' when the guarded fuzzy match
// above accepts it, null when neither does. Pack/size are NOT checked here
// — callers keep them strict.
function molavi_domain_market_name_match_path(array $identity,string $pageName,string $brand=''): ?string {
    $terms=array_values(array_unique(array_filter(array_map(
        static fn($term)=>molavi_domain_market_fuzzy_name((string)$term),$identity['terms']??[]),
        static fn($term)=>$term!=='')));
    if (!$terms) return null;
    if (!array_diff($identity['terms']??[],molavi_domain_market_terms($pageName.' '.$brand))) return 'strict';
    $words=molavi_domain_market_fuzzy_words($pageName.' '.$brand);
    if (!$words) return null;
    foreach ($terms as $term) {
        $covered=false;
        foreach ($words as $index=>$word) {
            if ($word===$term) {$covered=true;break;}
            if (str_contains($word,$term)&&molavi_domain_market_fuzzy_word_segments($word,$terms)) {$covered=true;break;}
            // Split form: the term spans adjacent words (آب + جو = آبجو).
            $run='';
            for ($j=$index;$j<count($words);$j++) {
                $run.=$words[$j];
                if ($run===$term) {$covered=true;break 2;}
                if (!str_starts_with($term,$run)) break;
            }
        }
        if (!$covered) return null;
    }
    return 'fuzzy';
}

// Step 4 — stated per-unit prices on a listing page ("قیمت هر عدد:
// 239,000 تومان"). Returns the DISTINCT stated amounts in تومان: [] when
// the page states none, one element when it states one, several when it
// states contradictory amounts (the caller fails closed on that). The scan
// is page-global — a label from another listing on the same page can only
// fail the relation checks below and skip this listing, never mis-price it.
function molavi_domain_market_stated_unit_prices(string $html): array {
    $text=html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8');
    $text=str_replace("\u{200C}",' ',molavi_domain_digits($text));
    $text=(string)preg_replace('/\s+/u',' ',$text);
    $amounts=[];
    foreach (['قیمت هر عدد','هر عدد','قیمت هر واحد','قیمت واحد','قیمت تکی','هر دونه','دونه ای','فی'] as $label) {
        if (!preg_match_all('~(?<!\pL)'.preg_quote($label,'~').'\s*[:：]?\s*([\d,٬]+)(?:\s*(تومان|ریال))?~u',$text,$hits,PREG_SET_ORDER)) continue;
        foreach ($hits as $hit) {
            $value=(int)str_replace([',','٬'],'',$hit[1]);
            if (($hit[2]??'')==='ریال') $value=(int)round($value/10);
            if ($value>=1&&$value<=100000000) $amounts[$value]=true;
        }
    }
    return array_keys($amounts);
}

// In-stock, supported-currency sale prices on one structured listing:
// single Offers and AggregateOffer ranges (Torob lists several sellers on
// one page). Values are toman. Regular/SRP prices are deliberately not
// collected here: a flagged placement never carries a regular price.
function molavi_domain_market_page_prices(array $product): array {
    $offers=$product['offers']??null;
    if (!is_array($offers)) return [];
    $prices=[];
    foreach (array_is_list($offers)?$offers:[$offers] as $offer) {
        if (!is_array($offer)) continue;
        $type=(array)($offer['@type']??[]);
        $currency=strtoupper(is_string($offer['priceCurrency']??null)?trim($offer['priceCurrency']):'');
        if (!in_array($currency,['IRR','IRT','TMN','تومان','ریال'],true)) continue;
        if (in_array('AggregateOffer',$type,true)) {
            foreach (['lowPrice','highPrice'] as $field) {
                $toman=molavi_domain_market_toman($offer[$field]??null,$currency);
                if ($toman) $prices[]=$toman;
            }
            continue;
        }
        if (!in_array('Offer',$type,true)) continue;
        $availability=is_string($offer['availability']??null)?$offer['availability']:'';
        if (!preg_match('~(?:^|/)InStock$~i',$availability)) continue;
        $toman=molavi_domain_market_toman($offer['price']??null,$currency);
        if ($toman) $prices[]=$toman;
    }
    return $prices;
}

// The verified quote for a listing whose name already matched (strictly or
// fuzzily), with the regular price only when the page tags exactly one
// SRP-style price. Null when the matching offer carries no usable price.
function molavi_domain_market_verified_quote(array $product,string $url,int $pack,int $toman,?string $image): ?array {
    $offers=$product['offers']??null;
    if (!is_array($offers)) return null;
    $currency='';$regular=[];
    foreach (array_is_list($offers)?$offers:[$offers] as $offer) {
        if (!is_array($offer)||!in_array('Offer',(array)($offer['@type']??[]),true)) continue;
        $availability=is_string($offer['availability']??null)?$offer['availability']:'';
        if (!preg_match('~(?:^|/)InStock$~i',$availability)) continue;
        $cur=strtoupper(is_string($offer['priceCurrency']??null)?trim($offer['priceCurrency']):'');
        if (!in_array($cur,['IRR','IRT','TMN','تومان','ریال'],true)) continue;
        if (molavi_domain_market_toman($offer['price']??null,$cur)!==$toman) continue;
        $currency=$cur;
        $specs=$offer['priceSpecification']??[];
        if (is_array($specs)) foreach (array_is_list($specs)?$specs:[$specs] as $spec) {
            if (!is_array($spec)||!is_string($spec['priceType']??null)
                ||!preg_match('~(?:^|/|#)(?:SRP|ListPrice|StrikethroughPrice|RegularPrice)$~i',$spec['priceType'])
                ||strtoupper((string)($spec['priceCurrency']??$cur))!==$cur) continue;
            $value=molavi_domain_market_toman($spec['price']??null,$cur);
            if ($value>=$toman) $regular[$value]=true;
        }
    }
    if ($currency==='') return null;
    $name=trim(html_entity_decode(strip_tags((string)($product['name']??'')),ENT_QUOTES|ENT_HTML5,'UTF-8'));
    $quote=['title'=>$name,'url'=>$url,'merchant'=>strtolower((string)parse_url($url,PHP_URL_HOST)),
        'unit_price'=>(int)round($toman/$pack),'current_price'=>$toman,'pack_count'=>$pack,
        'source_currency'=>$currency,'image_url'=>$image];
    if (count($regular)===1) {
        $quote['regular_price']=(int)array_key_first($regular);
        $quote['regular_unit_price']=(int)round($quote['regular_price']/$pack);
    }
    return $quote;
}

// Place a manually registered shop link on the card. NEVER refuses: the
// link always lands with a verification status, and only 'verified' carries
// prices the system may use. Flagged placements keep what the page showed
// under observed_* keys only — unit_price / regular_unit_price are never
// set on them, so no price, regular-price or autopilot reader can pick
// them up. An unverified or flagged link never changes a sale price, a
// regular price, or any autopilot decision; the owner confirms it, or it
// verifies on a later re-place.
function molavi_domain_market_place_url(string $url,array $identity,int $now=0): array {
    $now=$now?:time();
    $base=['url'=>$url,'merchant'=>strtolower((string)(parse_url($url,PHP_URL_HOST)?:'')),
        'verification_status'=>'unverified','verification_reason'=>'invalid_format','verified_at'=>$now];
    $strict=molavi_domain_market_url($url);
    if (!$strict) return $base;
    if ($id=molavi_domain_basalam_listing_id($strict)) {
        $quote=molavi_domain_basalam_quote($id,$identity);
        if ($quote) {$quote['verification_status']='verified';$quote['verified_at']=$now;return $quote;}
        $base['verification_reason']='no_product_data';
        return $base;
    }
    try {
        $page=molavi_domain_http_exact('GET',$strict,['timeout'=>8,'limit_response_size'=>600000]);
    } catch (Throwable $e) {
        $base['verification_reason']='page_unreachable';
        return $base;
    }
    if (wp_remote_retrieve_response_code($page)!==200) {$base['verification_reason']='page_unreachable';return $base;}
    return molavi_domain_market_place_page((string)wp_remote_retrieve_body($page),$strict,$identity,$now,$base);
}

function molavi_domain_market_place_page(string $html,string $url,array $identity,int $now,array $base): array {
    $record=$base;
    $record['verification_reason']='no_product_data';
    $title=molavi_domain_market_page_title($html);
    if ($title!=='') {
        $record['title']=$title;
        $pack=molavi_domain_title_count($title,true)??molavi_domain_title_count($title);
        if ($pack) $record['observed_pack']=$pack;
    }
    preg_match_all('~<script\b[^>]*\btype\s*=\s*["\']application/ld\+json["\'][^>]*>(.*?)</script\s*>~is',$html,$matches);
    $nodes=[];
    foreach (array_slice($matches[1],0,15) as $json) {
        $schema=json_decode($json,true,48);
        if (!is_array($schema)) continue;
        foreach (molavi_domain_market_product_nodes($schema) as $product) {
            if (is_string($product['name']??null)&&is_array($product['offers']??null)) $nodes[]=$product;
        }
    }
    // A page with no structured product data (a Digikala shell) is still a
    // reference link: unverified, no price, never a price source.
    if (!$nodes) return $record;
    // Prefer the node whose name matches the product; otherwise report the
    // first node as the mismatch, so the owner sees what the page is.
    $product=$nodes[0];
    foreach ($nodes as $node) {
        $brand=$node['brand']??'';$brand=is_array($brand)?($brand['name']??''):$brand;
        $name=trim(html_entity_decode(strip_tags((string)$node['name']),ENT_QUOTES|ENT_HTML5,'UTF-8'));
        if (!array_diff($identity['terms'],molavi_domain_market_terms($name.' '.(is_string($brand)?$brand:'')))
            ||molavi_domain_market_name_matches($identity,$name,(string)$brand)) {$product=$node;break;}
    }
    $name=trim(html_entity_decode(strip_tags((string)$product['name']),ENT_QUOTES|ENT_HTML5,'UTF-8'));
    $brand=$product['brand']??'';$brand=is_array($brand)?($brand['name']??''):$brand;
    $record['title']=$name;
    $pack=molavi_domain_title_count($name,true)??molavi_domain_title_count($name)??max(1,molavi_domain_pack_count('',$name));
    if ($pack>1) $record['observed_pack']=$pack;
    $image=molavi_domain_market_page_image($html,$url,$product['image']??null);
    if ($image) $record['image_url']=$image;
    foreach ($identity['sizes'] as $kind=>$size) {
        if (molavi_domain_measure_key('',$name,$kind)!==molavi_domain_measure_key($size,'',$kind)) {
            $record['verification_status']='mismatch';$record['verification_reason']='size_mismatch';
            return $record;
        }
    }
    $nameOk=!array_diff($identity['terms'],molavi_domain_market_terms($name.' '.(is_string($brand)?$brand:'')))
        ||molavi_domain_market_name_matches($identity,$name,(string)$brand);
    if (!$nameOk) {
        $record['verification_status']='mismatch';$record['verification_reason']='name_mismatch';
        $prices=molavi_domain_market_page_prices($product);
        if ($prices) $record['observed_prices']=array_values(array_unique($prices));
        return $record;
    }
    $prices=molavi_domain_market_page_prices($product);
    if (!$prices) {$record['verification_reason']='no_price';return $record;}
    $distinct=array_values(array_unique($prices));
    sort($distinct);
    if (count($distinct)>1) {
        $record['verification_status']='multi_seller';$record['verification_reason']='multi_seller';
        $record['seller_prices']=$distinct;
        $record['observed_price']=$distinct[0];
        $record['observed_price_min']=$distinct[0];
        $record['observed_price_max']=$distinct[count($distinct)-1];
        $record['observed_unit_price']=(int)round($distinct[0]/max(1,$pack));
        return $record;
    }
    // The verified path treats a single unit as the per-unit basis: only a
    // page pack above one must equal the product's pack.
    $expected=(int)($identity['pack_count']??1);
    if ($pack>1&&$pack!==$expected) {
        $record['verification_status']='mismatch';$record['verification_reason']='pack_mismatch';
        $record['observed_pack']=$pack;
        $record['observed_price']=$distinct[0];
        $record['observed_unit_price']=(int)round($distinct[0]/max(1,$pack));
        return $record;
    }
    $quote=molavi_domain_market_verified_quote($product,$url,$pack,$distinct[0],$image);
    if (!$quote) {$record['verification_reason']='no_price';return $record;}
    $quote['verification_status']='verified';$quote['verified_at']=$now;
    return $quote;
}

// Normalise a pasted shop link before it is placed: a missing scheme
// becomes https, the fragment is dropped, and non-ASCII path characters
// (Persian letters in the link) are percent-encoded. Returns null when
// there is no host at all; the caller still places the raw input as an
// unverified reference instead of refusing it.
function molavi_domain_market_placeable_url($value): ?string {
    if (!is_string($value)) return null;
    $value=trim($value);
    if ($value===''||strlen($value)>1600) return null;
    if (!preg_match('~^[a-z][a-z0-9+.-]*://~i',$value)) $value='https://'.$value;
    $parts=parse_url($value);
    if (!is_array($parts)||($parts['host']??'')==='') return null;
    $url=strtolower($parts['scheme']??'https').'://'.$parts['host'];
    if (isset($parts['port'])) $url.=':'.$parts['port'];
    if (isset($parts['path'])) {
        $segments=array_map(static fn($s)=>rawurlencode(rawurldecode($s)),explode('/',$parts['path']));
        $url.=implode('/',$segments);
    }
    if (isset($parts['query'])) {
        $pairs=[];
        foreach (explode('&',$parts['query']) as $pair) {
            if ($pair==='') continue;
            [$k,$v]=array_pad(explode('=',$pair,2),2,'');
            $pairs[]=rawurlencode(rawurldecode($k)).(str_contains($pair,'=')?'='.rawurlencode(rawurldecode($v)):'');
        }
        $url.='?'.implode('&',$pairs);
    }
    return $url;
}

function molavi_domain_market_from_page(string $html,string $url,array $identity): ?array {
    preg_match_all('~<script\b[^>]*\btype\s*=\s*["\']application/ld\+json["\'][^>]*>(.*?)</script\s*>~is',$html,$matches);
    $prices=[];
    foreach (array_slice($matches[1],0,15) as $json) {
        $schema=json_decode($json,true,48);
        if (!is_array($schema)) continue;
        foreach (molavi_domain_market_product_nodes($schema) as $product) {
            if (!is_string($product['name']??null)||!is_array($product['offers']??null)) continue;
            $name=trim(html_entity_decode(strip_tags($product['name']),ENT_QUOTES|ENT_HTML5,'UTF-8'));
            $brand=$product['brand']??'';$brand=is_array($brand)?($brand['name']??''):$brand;
            $pack=molavi_domain_title_count($name,true)??molavi_domain_title_count($name)??max(1,molavi_domain_pack_count('',$name));
            // Step 4: two different counts in one title state no single
            // basis — fail closed instead of taking the last match.
            if (molavi_domain_title_counts_disagree($name)) continue;
            // Step 4: strict name first, guarded fuzzy second; the path is
            // stamped on the quote. Pack/size below stay strict.
            $namePath=molavi_domain_market_name_match_path($identity,$name,is_string($brand)?$brand:'');
            if (molavi_domain_strlen($name)>220||($pack>1&&$pack!==($identity['pack_count']??1))
                ||($pack===1&&preg_match('~(*UCP)\b(?:کارتن|باکس|عمده|جعبه)\b~u',$name))
                ||$namePath===null) continue;
            foreach ($identity['sizes'] as $kind=>$size) {
                if (molavi_domain_measure_key('',$name,$kind)!==molavi_domain_measure_key($size,'',$kind)) continue 2;
            }
            // Step 4: stated per-unit prices on the page (only meaningful
            // for a pack — a single unit needs no division).
            $stated=$pack>1?molavi_domain_market_stated_unit_prices($html):[];
            $offers=array_is_list($product['offers'])?$product['offers']:[$product['offers']];
            foreach ($offers as $offer) {
                if (!is_array($offer)||!in_array('Offer',(array)($offer['@type']??[]),true)) continue;
                $availability=is_string($offer['availability']??null)?$offer['availability']:'';
                if (!preg_match('~(?:^|/)InStock$~i',$availability)) continue;
                $currency=strtoupper(is_string($offer['priceCurrency']??null)?trim($offer['priceCurrency']):'');
                if (!in_array($currency,['IRR','IRT','TMN','تومان','ریال'],true)) continue;
                $toman=molavi_domain_market_toman($offer['price']??null,$currency);
                if (!$toman) continue;
                $regular=[];
                $specs=$offer['priceSpecification']??[];
                if (is_array($specs)) foreach (array_is_list($specs)?$specs:[$specs] as $spec) {
                    if (!is_array($spec)||!is_string($spec['priceType']??null)
                        ||!preg_match('~(?:^|/|#)(?:SRP|ListPrice|StrikethroughPrice|RegularPrice)$~i',$spec['priceType'])
                        ||strtoupper((string)($spec['priceCurrency']??$currency))!==$currency) continue;
                    $value=molavi_domain_market_toman($spec['price']??null,$currency);
                    if ($value>=$toman) $regular[$value]=true;
                }
                // Step 4 — carton-vs-unit basis. A stated per-unit price
                // wins over dividing the pack price: when it times the pack
                // to the offer price the basis is confirmed; when it IS the
                // offer price, the offer price is per-unit and must not be
                // divided (its SRP shares the offer's basis, so it scales
                // the same way). A stated amount matching neither relation,
                // or several different stated amounts, means the basis
                // cannot be determined — skip the offer (fail-closed).
                $priceBasis='pack_divided';$unit=(int)round($toman/$pack);$offerIsUnit=false;
                if ($stated!==[]) {
                    if (count($stated)>1) continue;
                    $perUnit=$stated[0];
                    if (abs($perUnit*$pack-$toman)<=max($pack,(int)round($toman*0.01))) {$unit=$perUnit;$priceBasis='stated_unit';}
                    elseif (abs($perUnit-$toman)<=max(1,(int)round($toman*0.01))) {$unit=$perUnit;$priceBasis='stated_unit';$offerIsUnit=true;}
                    else continue;
                }
                $photo=molavi_domain_market_page_image($html,$url,$product['image']??null);
                $quote=['title'=>$name,'url'=>$url,'merchant'=>strtolower((string)parse_url($url,PHP_URL_HOST)),
                    'unit_price'=>$unit,'current_price'=>$toman,'pack_count'=>$pack,
                    'source_currency'=>$currency,'image_url'=>$photo,
                    'match_path'=>$namePath,'price_basis'=>$priceBasis];
                if (count($regular)===1) {
                    $regularPack=(int)array_key_first($regular);
                    if ($offerIsUnit) {
                        $quote['regular_unit_price']=$regularPack;
                        $quote['regular_price']=$regularPack*$pack;
                    } else {
                        $quote['regular_price']=$regularPack;
                        $quote['regular_unit_price']=(int)round($regularPack/$pack);
                    }
                }
                $prices[($quote['regular_price']??'').':'.$pack.':'.$toman]=$quote;
            }
        }
    }
    return count($prices)===1?reset($prices):null;
}

function molavi_domain_market_fetch(array $identity,?string $pinned,array $provenance=[]): array {
    if ($pinned) {
        $quote=molavi_domain_market_check_url($pinned,$identity,$provenance);
        return $quote?[$quote]:[];
    }
    $fallback=molavi_domain_market_key()!=='';
    try {
        $quotes=molavi_domain_basalam_search($identity,$provenance);
        if ($quotes||!$fallback) return $quotes;
    } catch (MolaviWorkflowError $e) {
        if (!$fallback) throw $e;
    }
    $urls=molavi_domain_market_discover($identity);
    $verified=[];$fetched=0;
    foreach (array_slice(array_values(array_unique($urls)),0,5) as $url) {
        try {
            $quote=molavi_domain_market_check_url($url,$identity,$provenance);
            $fetched++;
            if ($quote) $verified[preg_replace('/^www\./','',$quote['merchant'])]??=$quote;
        } catch (MolaviWorkflowError $e) { continue; }
    }
    if ($urls&&!$fetched) molavi_domain_fail('market_price_sources_unavailable',503);
    $verified=array_values($verified);
    usort($verified,static fn($a,$b)=>$a['unit_price']<=>$b['unit_price']?:strcmp($a['url'],$b['url']));
    return $verified;
}

function molavi_domain_market_discover(array $identity): array {
    $query=implode(' ',array_merge($identity['terms'],array_values($identity['sizes']))).' قیمت خرید';
    $response=molavi_domain_http('POST','https://api.tavily.com/search',[
        'timeout'=>8,'limit_response_size'=>75000,
        'headers'=>['Authorization'=>'Bearer '.molavi_domain_market_key(),'Content-Type'=>'application/json'],
        'body'=>molavi_domain_json(['query'=>$query,'search_depth'=>'basic','max_results'=>5,
            'include_answer'=>false,'include_raw_content'=>false,'auto_parameters'=>false,'language'=>'fa'])]);
    $status=wp_remote_retrieve_response_code($response);
    if (in_array($status,[429,432,433],true)) molavi_domain_fail('market_price_quota',503);
    if (in_array($status,[401,403],true)) molavi_domain_fail('market_price_provider_auth',503);
    $data=json_decode(wp_remote_retrieve_body($response),true);
    if ($status!==200||!is_array($data['results']??null)) molavi_domain_fail('market_price_provider_unavailable',503);
    $urls=[];
    foreach ($data['results'] as $result) if (is_array($result)&&($url=molavi_domain_market_url($result['url']??null))) $urls[]=$url;
    return $urls;
}

function molavi_domain_market_check_url(string $url,array $identity,array $provenance=[]): ?array {
    if (!molavi_domain_market_url($url)||!wp_http_validate_url($url)) molavi_domain_fail('invalid_market_price_link',400);
    if ($id=molavi_domain_basalam_listing_id($url)) return molavi_domain_basalam_quote($id,$identity,$provenance);
    $page=molavi_domain_http_exact('GET',$url,['timeout'=>8,'limit_response_size'=>600000]);
    if (wp_remote_retrieve_response_code($page)!==200) molavi_domain_fail('market_price_sources_unavailable',503);
    return molavi_domain_market_from_page(wp_remote_retrieve_body($page),$url,$identity);
}

function molavi_domain_market_run(int $now,?callable $fetch=null): void {
    $day=gmdate('Y-m-d',$now);
    $row=molavi_domain_tx('reference',static function(SQLite3 $db)use($now,$day): ?array {
        $used=(int)(molavi_domain_row($db,'SELECT used FROM market_price_budget WHERE day=?',[$day])['used']??0);
        if (molavi_domain_row($db,"SELECT 1 FROM market_price_lookups WHERE state='searching' AND attempted_at>? LIMIT 1",[$now-60])) return null;
        $budgetOpen=$used<MOLAVI_MARKET_DAILY_LOOKUPS;
        $row=null;
        // Daily price-check (2026-12-03) — first-search reserve, retargeted:
        // the old reserve only reached priority -1 rows, but seeded rows
        // carry priority 0 (schema DEFAULT 0), so the 42 queued rows that
        // had never been searched were never reserve-eligible and the
        // ready-first pick order below spent the 50/day budget on
        // re-checks before them (audit §6). The reserve now covers ANY
        // never-checked row (checked_at IS NULL). An owner-forced row
        // (priority >= 1) still wins over the reserve. If no never-checked
        // row is due, the reserve is unused and the normal pick runs.
        if ($used>=MOLAVI_MARKET_DAILY_LOOKUPS-MOLAVI_AUTO99_MARKET_FIRST_SEARCH_RESERVE) {
            $forced=molavi_domain_row($db,"SELECT 1 FROM market_price_lookups WHERE active=1 AND next_at<=? AND priority>=1 LIMIT 1",[$now]);
            if (!$forced) $row=molavi_domain_row($db,"SELECT * FROM market_price_lookups WHERE active=1 AND next_at<=?
                AND checked_at IS NULL AND (?=1 OR selected_url IS NOT NULL)
                ORDER BY next_at,lookup_key LIMIT 1",[$now,$budgetOpen]);
        }
        if (!$row) $row=molavi_domain_row($db,'SELECT * FROM market_price_lookups WHERE active=1 AND next_at<=? AND (?=1 OR selected_url IS NOT NULL)
            ORDER BY CASE WHEN priority=-1 AND next_at<=? THEN 0 ELSE priority END DESC,
            CASE state WHEN \'queued\' THEN 0 WHEN \'ready\' THEN 1 WHEN \'no_match\' THEN 2 ELSE 3 END,
            next_at,lookup_key LIMIT 1',[$now,$budgetOpen,$now-MOLAVI_AUTO99_MARKET_FIRST_SEARCH_OVERDUE_SECONDS]);
        // The CASE above is Rule 6 fix 1(b) — promotion: a -1 row overdue
        // by >= 5 days orders as priority 0. The state rank is the daily
        // price-check fix (2026-12-03): never-searched rows (queued) run
        // BEFORE re-checks (ready), so the Basalam budget can no longer be
        // spent on re-checks while first-time searches wait — the Dec 3
        // audit's 42-row starvation. Ready re-checks still run next
        // (oldest next_at first, keeping quotes inside their 24 h
        // currency), then no_match retries past their 7-day backoff.
        // Rotation this yields at 50 Basalam attempts/day over ~146 active
        // rows: a full Basalam attempt cycle takes ~3 days; the supplement
        // fan-out attempts every unpriced row every Pacific day, so no
        // product waits longer than a day for a search attempt.
        if (!$row) return null;
        if (!$row['selected_url']) molavi_domain_sql($db,'INSERT INTO market_price_budget VALUES(?,1) ON CONFLICT(day) DO UPDATE SET used=used+1',[$day]);
        molavi_domain_sql($db,"UPDATE market_price_lookups SET state='searching',attempted_at=?,next_at=?,priority=0 WHERE lookup_key=?",
            [$now,$now+300,$row['lookup_key']]);
        return $row;
    });
    if (!$row) return;
    $pinned=$row['selected_url'];
    $update=['next'=>$now+MOLAVI_REFERENCE_REFRESH_SECONDS,'state'=>'retry','checked'=>$row['checked_at'],'quotes'=>$row['candidates_json']];
    try {
        $identity=molavi_domain_decode($row['identity_json']);
        // Fix #1: recover the Brand/Variation provenance for the Basalam
        // matcher (one sheet read, 5 s transient; skipped when pinned,
        // since pinned skips Basalam). Any failure falls back to [] and
        // the matcher stays strict — a missing provenance never blocks
        // the search.
        $provenance=[];
        if (!$pinned) {
            try {
                $provenance=molavi_domain_market_identity_provenance_for($identity);
            } catch (\Throwable $e) {
                $provenance=[];
            }
        }
        $quotes=($fetch??'molavi_domain_market_fetch')($identity,$pinned,$provenance);
        foreach ($quotes as &$quote) $quote['verified_at']=$now;
        unset($quote);
        $update=['next'=>$quotes?$update['next']:$now+MOLAVI_MARKET_NO_MATCH_BACKOFF_SECONDS,'state'=>$quotes?'ready':'no_match','checked'=>$now,'quotes'=>molavi_domain_json($quotes)];
        if (!$quotes&&$pinned&&molavi_domain_basalam_listing_id($pinned)) {
            // A confirmed missing or changed listing goes back through discovery under its daily budget.
            $pinned=null;$update['state']='queued';$update['next']=$now;
        }
    } catch (MolaviWorkflowError $e) {
        if ($e->getMessage()==='market_price_quota') {
            // 429 fix (2026-12-07): a rate limit is transient — pause THIS
            // row for 15 minutes and retry it later. The attempt already
            // consumed one unit at pick time; the budget is left alone, so
            // one 429 no longer ends Basalam for the whole day and the
            // next row still runs on the next tick. The row keeps its old
            // quotes and checked_at (the $update defaults above).
            $update['state']='quota';
            $update['next']=$now+MOLAVI_MARKET_QUOTA_BACKOFF_SECONDS;
        } elseif ($e->getMessage()==='market_price_provider_auth') {
            // An auth failure (401/403) is not transient — a bad key will
            // fail again on every row, so the day-kill stays: retrying
            // would burn the budget for nothing.
            $update['state']='provider_auth';
            molavi_domain_tx('reference',static fn(SQLite3 $db)=>molavi_domain_sql($db,'UPDATE market_price_budget SET used=? WHERE day=?',
                [MOLAVI_MARKET_DAILY_LOOKUPS,$day]));
            $update['next']=strtotime($day.' +1 day UTC');
        }
    }
    if (isset($quotes)&&!$quotes&&$pinned) {
        // A placed (flagged) link behind a saved selection is display-only
        // evidence: a failed re-check must not wipe it from the card.
        foreach (molavi_domain_decode($row['candidates_json']??null) as $stored) {
            if (($stored['url']??null)===$pinned&&($stored['verification_status']??'verified')!=='verified') {
                $update=['next'=>$now+MOLAVI_REFERENCE_REFRESH_SECONDS,'state'=>'ready','checked'=>$now,
                    'quotes'=>molavi_domain_json([$stored])];
                break;
            }
        }
    }
    if (isset($quotes)&&!$quotes&&($update['state']??'')!=='ready') {
        // Slice 2a (2026-12-07): a re-check that finds nothing must not
        // wipe quotes another provider already earned. The supplement's
        // Torob/Digikala page quotes live in candidates_json; a Basalam
        // re-check that found nothing used to replace them with '[]' and
        // flip the row to no_match (7-day backoff) — losing a day of
        // supplement work and the quotes themselves. Preserve the stored
        // candidates, keep the row ready, and keep the OLD checked_at:
        // the quotes were not re-verified, so the freshness gates must
        // still see their true age. The pinned-flagged case above keeps
        // its own (deliberate) display rule and is untouched; corrupt
        // stored JSON fails closed to the no_match update. A successful
        // re-check still replaces the candidate set (designed behaviour).
        try { $stored = molavi_domain_decode($row['candidates_json'] ?? null); }
        catch (Throwable $e) { $stored = []; }
        if (is_array($stored) && $stored !== []) {
            $update=['next'=>$now+MOLAVI_REFERENCE_REFRESH_SECONDS,'state'=>'ready',
                'checked'=>(int)($row['checked_at'] ?? 0),'quotes'=>molavi_domain_json(array_values($stored))];
        }
    }
    molavi_domain_tx('reference',static function(SQLite3 $db)use($update,$pinned,$row,$now){
        // Temporal slice 2: append outgoing + incoming quote
        // observations to the append-only ledger BEFORE the merge
        // overwrites candidates_json (history must deepen, not reset).
        if (function_exists('molavi_temporal_ledger_append_quotes')) {
            try {
                $outgoing=molavi_domain_decode($row['candidates_json']??'[]',[]);
                if (is_array($outgoing)&&$outgoing!==[]) {
                    molavi_temporal_ledger_append_quotes($db,(string)$row['lookup_key'],
                        $outgoing,(int)($row['checked_at']??0),(int)$now,'market_run_outgoing');
                }
                $incoming=molavi_domain_decode($update['quotes']??'[]',[]);
                if (is_array($incoming)&&$incoming!==[]) {
                    molavi_temporal_ledger_append_quotes($db,(string)$row['lookup_key'],
                        $incoming,(int)$update['checked'],(int)$now,'market_run');
                }
            } catch (Throwable $e) { /* ledger is best-effort */ }
        }
        molavi_domain_sql($db,
        'UPDATE market_price_lookups SET state=?,next_at=?,checked_at=?,candidates_json=?,selected_url=? WHERE lookup_key=? AND attempted_at=?',
        [$update['state'],$update['next'],$update['checked'],$update['quotes'],$pinned,$row['lookup_key'],$now]);
        // Slice B: append lookup quotes to history before they are
        // overwritten next check (dedup per listing+price+day).
        if (function_exists('molavi_history_record_lookup')) {
            try {
                $candidates=molavi_domain_decode($update['quotes']??'[]',[]);
                if (is_array($candidates)&&$candidates!==[]) {
                    molavi_history_record_lookup($db,(string)$row['lookup_key'],'',
                        $candidates,(int)$update['checked'],(int)$now);
                }
            } catch (Throwable $e) { /* history is best-effort */ }
        }
    });
}

/**
 * auto99 Rule 6, fix 3 — resolve one orphaned lookup by name, G-R4-1 style.
 *
 * Pure function. $orphanIdentity is the stored identity of a ready lookup
 * whose key matches no current product; $currentIdentities maps each
 * current product's lookup key to its identity. A lookup resolves when
 * exactly ONE current product shares its identity terms AND sizes — i.e.
 * the same item in the same form, whose key drifted (pack-count correction,
 * assortment-flag flip, or a re-extract that re-keyed the product). The
 * pack narrows a multi-way tie: if several products share the terms+sizes
 * but exactly one shares the orphan's pack, that one wins. Anything else
 * — no match, or a tie the pack cannot break — returns null and the
 * lookup stays orphaned (fail-closed, exactly like G-R4-1's ambiguous
 * names). No price is read, set or adopted here: re-keying only makes
 * existing quotes visible on the right card again.
 */
function molavi_domain_auto99_market_resolve_orphan(array $orphanIdentity, array $currentIdentities): ?string {
    $terms = array_values($orphanIdentity['terms'] ?? []);
    sort($terms);
    $sizes = $orphanIdentity['sizes'] ?? [];
    $candidates = [];
    foreach ($currentIdentities as $key => $identity) {
        if (!is_array($identity)) continue;
        $candidateTerms = array_values($identity['terms'] ?? []);
        sort($candidateTerms);
        if ($candidateTerms !== $terms) continue;
        if (($identity['sizes'] ?? []) != $sizes) continue;
        $candidates[(string)$key] = $identity;
    }
    if (count($candidates) === 1) return (string)array_key_first($candidates);
    if (count($candidates) > 1 && isset($orphanIdentity['pack_count'])) {
        $pack = (int)$orphanIdentity['pack_count'];
        $narrowed = array_filter($candidates, static fn(array $identity): bool => (int)($identity['pack_count'] ?? 0) === $pack);
        if (count($narrowed) === 1) return (string)array_key_first($narrowed);
    }
    return null;
}

/**
 * auto99 Rule 6, fix 3 — re-key orphaned ready lookups to current products.
 *
 * Scans the reference store for `ready` lookups holding quotes whose key
 * matches no current product identity (nor its pack-less previous key),
 * and re-keys each one the pure resolver above matches uniquely. A target
 * key that already has a row is a conflict: the orphan is left alone
 * (never merged over an existing row). Returns
 * ['scanned'=>int, 'resolved'=>[old_key=>new_key], 'orphaned'=>int,
 * 'conflicts'=>int]. Read-only except for the re-key UPDATEs themselves.
 * Not wired into any tick here — the coordinator wires this into the
 * auto99 tick at merge time.
 */
function molavi_domain_auto99_market_resolve_orphans(array $tables, int $now): array {
    $result = ['scanned' => 0, 'resolved' => [], 'orphaned' => 0, 'conflicts' => 0];
    $current = [];
    foreach (molavi_domain_records($tables['Products'] ?? []) as $row) {
        if (trim((string)($row['Latest Offer ID'] ?? '')) === '') continue;
        $identity = molavi_domain_market_identity($row);
        if (!$identity || !empty($identity['assortment'])) continue;
        $current[molavi_domain_hash($identity)] = $identity;
    }
    if (!$current) return $result;
    $known = [];
    foreach (array_keys($current) as $key) {
        $known[$key] = true;
        $known[molavi_domain_market_previous_key($current[$key])] = true;
    }
    $rows = molavi_domain_read('reference', static fn(SQLite3 $db) => molavi_domain_rows($db,
        "SELECT lookup_key,identity_json,state,candidates_json FROM market_price_lookups WHERE state='ready'"));
    foreach ($rows as $row) {
        $key = (string)($row['lookup_key'] ?? '');
        if ($key === '' || isset($known[$key])) continue;
        try {
            $quotes = molavi_domain_decode($row['candidates_json'] ?? '[]', []);
            $identity = molavi_domain_decode($row['identity_json'] ?? '', null);
        } catch (Throwable $e) {
            continue;
        }
        if (!is_array($quotes) || $quotes === [] || !is_array($identity)) continue;
        $result['scanned']++;
        $target = molavi_domain_auto99_market_resolve_orphan($identity, $current);
        if ($target === null) {
            $result['orphaned']++;
            continue;
        }
        $moved = molavi_domain_tx('reference', static function (SQLite3 $db) use ($key, $target, $current): bool {
            if (molavi_domain_row($db, 'SELECT 1 AS found FROM market_price_lookups WHERE lookup_key=?', [$target])) return false;
            // Store the CURRENT identity: the next re-check must search
            // for the item as it is now, not as it was when drifted.
            $changed = molavi_domain_sql($db, 'UPDATE market_price_lookups SET lookup_key=?,identity_json=? WHERE lookup_key=?',
                [$target, molavi_domain_json($current[$target]), $key]);
            return ($changed['changes'] ?? 0) === 1;
        });
        if ($moved) $result['resolved'][$key] = $target;
        else $result['conflicts']++;
    }
    return $result;
}

function molavi_domain_market_tick(int $now): void {
    molavi_domain_market_flush_events();
    // Daily price-check (2026-12-03): the picked-source re-check no longer
    // early-returns the tick. It used to crowd out every search tick while
    // ~21 picked sources were each due once a day (audit §1) — one bounded
    // re-check runs, then the search steps below still run on this tick.
    molavi_domain_market_refresh_source($now);
    molavi_domain_market_flush_events();
    if ((int)get_option('molavi_market_seed_at',0)<=$now) {
        molavi_domain_market_seed(molavi_domain_market_records(molavi_domain_sheets(['Products','Offers'],true),$now),$now);
        molavi_domain_market_seed_exclusions_write(molavi_domain_sheets(['Products','Offers'],true),$now);
        update_option('molavi_market_seed_at',$now+MOLAVI_REFERENCE_REFRESH_SECONDS,false);
    }
    molavi_domain_market_run($now);
    // Gemini-grounded search is DISABLED in the tick (2026-12-03): Google
    // refused it 5 times in a row (429) and the day-marker in
    // molavi_domain_market_gemini_run() burned the whole day on the first
    // failed call (audit §3). The validator/store in
    // molavi-domain-market-gemini.php stay — the supplement path stores
    // through them — and molavi_domain_market_gemini_run() itself stays
    // callable for the harness (tests/native_market_gemini.php) and manual
    // use, but the tick never calls it and never writes
    // molavi_market_gemini_last_day. The host route
    // POST /pipeline/market-search stays in place for the same reason; it
    // is simply uncalled by the tick.
    // Keyless supplements fan out across Torob, Digikala, Tavily keyless
    // and Emalls for whatever is still no-quote: same store, same checks,
    // own pacing (Torob 1 request per 45s — a full pass spans ticks).
    if (function_exists('molavi_domain_market_supplement_run')) molavi_domain_market_supplement_run($now);
}

/**
 * Manual regular price (owner-typed on the card, 2026-12-02): the owner
 * types a regular price in toman and saves it. This is the only
 * owner-typed regular price in the system — every other regular price
 * arrives from a market quote, the catalogue, or the supplier message.
 * The save reuses the sync-ledger human-price path (regular-price-sync.php)
 * instead of inventing a new evidence source: the price is written to
 * the Products sheet Consumer Price (system of record, verified by
 * re-read) and recorded in the ledger as a human/owner price with a
 * 14-day deadline, so the regular-price evidence reads current and the
 * projection writes it to WooCommerce (regular_price +
 * _molavi_market_shelf_toman) through the normal path. No auto-publish.
 * Provenance: regular_price_source 'owner' (ledger) + a 'manual' event
 * with code 'owner_entered' (market_source_events, with the actor).
 * The price is NOT auto-renewed: after 14 days it expires until the
 * owner re-enters it or a catalogue/market price takes over.
 */
const MOLAVI_MANUAL_REGULAR_PRICE_MIN = 100;
const MOLAVI_MANUAL_REGULAR_PRICE_MAX = 100000000;
const MOLAVI_MANUAL_REGULAR_PRICE_FRESH_DAYS = 14;

function molavi_domain_market_manual_price(string $productId,int $now): ?array {
    if ($productId===''||!function_exists('molavi_domain_regular_price_sync_row')) return null;
    $row=molavi_domain_regular_price_sync_row($productId);
    if (!$row||(string)($row['regular_price_source']??'')!=='owner') return null;
    $deadline=(float)($row['regular_price_deadline']??0);
    if ($deadline<=$now) return null;
    $price=(int)($row['regular_price']??0);
    if ($price<=0) return null;
    // SELECT * (not the actor column by name): an old database without
    // the actor column still returns the row; the actor is null there.
    $event=molavi_domain_read('reference',static fn(SQLite3 $db)=>molavi_domain_row($db,
        "SELECT * FROM market_source_events WHERE product_id=? AND kind='manual' ORDER BY occurred_at DESC,rowid DESC LIMIT 1",[$productId]));
    return ['price'=>$price,'deadline'=>(int)$deadline,
        'actor'=>$event['actor']??null,'occurred_at'=>$event?(int)$event['occurred_at']:null,
        'previous_price'=>$event&&$event['old_price']!==null?(int)$event['old_price']:null];
}

function molavi_domain_market_manual_regular_price(array $input,array $subject,string $actor,int $now): array {
    $price=$input['price']??null;
    if (!is_int($price)||$price<MOLAVI_MANUAL_REGULAR_PRICE_MIN||$price>MOLAVI_MANUAL_REGULAR_PRICE_MAX)
        molavi_domain_fail('invalid_manual_regular_price',400);
    $productId=(string)($subject['product_id']??'');
    if ($productId==='') molavi_domain_fail('manual_price_no_product',400);
    $tables=molavi_domain_sheets(['Products','Offers'],true);
    $headers=array_map('strval',$tables['Products'][0]??[]);
    $records=molavi_domain_records($tables['Products']??[]);
    $rowNumber=null;$record=null;
    foreach ($records as $index=>$candidate) {
        if ((string)molavi_domain_py_value($candidate['Product ID']??null)===$productId) {$rowNumber=$index+2;$record=$candidate;break;}
    }
    if ($rowNumber===null||!is_array($record)) molavi_domain_fail('manual_price_no_product',400);
    $previous=molavi_domain_positive_price($record['Consumer Price']??null);
    // Write the sheet (system of record), verified by re-read — an
    // unverified write records nothing (same rule as the sync tick).
    molavi_domain_sheet_fields('Products',$rowNumber,$headers,['Consumer Price'=>$price]);
    $verified=molavi_domain_records(molavi_domain_sheets(['Products'],true,true)['Products']??[]);
    $ok=false;
    foreach ($verified as $rec) {
        if ((string)molavi_domain_py_value($rec['Product ID']??null)===$productId) {
            $ok=molavi_domain_positive_price($rec['Consumer Price']??null)===$price;break;
        }
    }
    if (!$ok) molavi_domain_fail('manual_price_sheet_unverified',503);
    // Sync ledger: human/owner price, 14-day deadline (the human-price rule).
    $existing=function_exists('molavi_domain_regular_price_sync_row')?molavi_domain_regular_price_sync_row($productId):null;
    $offerId=(string)($subject['offer_id']??'');
    $offer=null;
    foreach (molavi_domain_records($tables['Offers']??[]) as $candidate)
        if ((string)molavi_domain_py_value($candidate['Offer ID']??null)===$offerId) {$offer=$candidate;break;}
    $offerPrice=$offer?molavi_domain_positive_price($offer['Consumer Price']??null):0;
    $offerAt=$offer?molavi_domain_timestamp($offer['Import Timestamp']??null):null;
    $deadline=$now+MOLAVI_MANUAL_REGULAR_PRICE_FRESH_DAYS*86400;
    if (function_exists('molavi_domain_regular_price_sync_ledger_row')&&function_exists('molavi_domain_regular_price_sync_save')) {
        $decision=['action'=>'human_wins','price'=>$price,'source'=>'owner','deadline'=>$deadline,
            'sheet_price'=>$price,'reason'=>'manual_owner_entry','human_observed_at'=>(float)$now];
        $ledgerInput=['sheet_price'=>$price,
            'catalogue_price'=>$existing?(int)($existing['catalogue_price']??0):0,
            'catalogue_updated_at'=>$existing?(float)($existing['catalogue_updated_at']??0):0.0,
            'offer_price'=>$offerPrice,'offer_imported_at'=>$offerAt!==null?(float)$offerAt:0.0,
            'ledger'=>$existing,
            'reference_id'=>$existing?(string)($existing['reference_id']??''):'',
            'snapshot_id'=>$existing?(string)($existing['snapshot_id']??''):'',
            'now'=>$now];
        $ledgerRow=molavi_domain_regular_price_sync_ledger_row($productId,$decision,$ledgerInput,$existing,$now);
        if ($ledgerRow!==null) molavi_domain_regular_price_sync_save($ledgerRow);
    }
    // Audit event (who/when/value/previous), then the projection so
    // WooCommerce picks the price up through the normal path.
    $eventActor=function_exists('molavi_domain_market_match_actor')?molavi_domain_market_match_actor($actor):$actor;
    molavi_domain_tx('reference',static fn(SQLite3 $db)=>molavi_domain_market_record_event(
        $db,$subject,'manual',$previous>0?$previous:null,$price,'owner_entered',$now,false,$eventActor));
    $fresh=molavi_domain_sheets(['Products','Offers','Shop'],true);
    $publishJob=function_exists('molavi_domain_observe_projection')&&function_exists('molavi_domain_projection_digest')
        ?molavi_domain_observe_projection(molavi_domain_projection_digest($fresh)):null;
    if (function_exists('delete_transient')) delete_transient('molavi_market_subject_v2_'.hash('sha256',(string)($subject['offer_id']??'')));
    return ['price'=>$price,'previous_price'=>$previous,'deadline'=>$deadline,
        'actor'=>$actor,'occurred_at'=>$now,'publish_job'=>$publishJob];
}

function molavi_domain_market_price_api(string $method,array $input,string $actor): array {
    $offer=$input['offer_id']??'';
    if (!is_string($offer)||$offer===''||strlen($offer)>300) molavi_domain_fail('invalid_query',400);
    $action=$method==='POST'?($input['action']??''):'';
    $cache='molavi_market_subject_v2_'.hash('sha256',$offer);
    $cached=$method==='GET'?get_transient($cache):false;
    if (!is_array($cached)) {
        $tables=molavi_domain_sheets(['Products','Offers'],$method==='POST');
        $subject=molavi_domain_market_subject($offer,$tables);
        // The sale price travels with the cached subject so polling reads
        // still avoid sheet reads (see the polling-reuse check below).
        $salePrice=molavi_domain_market_sale_price($subject,$tables);
        set_transient($cache,['subject'=>$subject,'sale_price'=>$salePrice],90);
    } else { $subject=$cached['subject']; $salePrice=(float)($cached['sale_price']??0); }
    if (!$subject) return ['ok'=>true,'state'=>'not_needed'];
    $identity=$subject['identity'];
    if ($identity['assortment']) return ['ok'=>true,'state'=>'ambiguous_identity'];
    $key=molavi_domain_hash($identity);$now=time();
    $sources=molavi_domain_market_source_for($subject['keys'],molavi_domain_market_source_rows(),$identity);
    if (!$subject['missing']&&!$sources) return ['ok'=>true,'state'=>'not_needed'];
    if ($action==='set_manual_regular_price') {
        // Owner-typed regular price: the owner has decided the price,
        // so it is a verified source (not an invented price). This
        // branch sits before the queue/search branches so it never
        // falls through to a lookup.
        $manual=molavi_domain_market_manual_regular_price($input,$subject,$actor,$now);
        return ['ok'=>true,'state'=>'idle','data'=>$manual,'product_id'=>$subject['product_id']??'',
            'manual_price'=>molavi_domain_market_manual_price((string)($subject['product_id']??''),$now)];
    }
    $provided=null;
    if ($action==='add_market_price_url') {
        $raw=is_string($input['url']??null)?trim((string)$input['url']):'';
        if ($raw===''||strlen($raw)>1600) molavi_domain_fail('invalid_market_price_link',400);
        $url=molavi_domain_market_placeable_url($raw)??$raw;
        // A link is never refused outright: it is placed on the card with a
        // verification status, and only a verified placement carries prices.
        $provided=molavi_domain_market_place_url($url,$identity);
    }
    $event=null;
    if (in_array($action,['select_market_price_source','use_market_product_image'],true)) {
        $url=$input['url']??null;
        $candidate=molavi_domain_read('reference',static function(SQLite3 $db)use($key,$identity,$url,$now,$sources): ?array {
            if (!molavi_domain_market_url($url)) return null;
            $selected=molavi_domain_decode($sources['price']['quote_json']??null);
            if (($selected['url']??null)===$url) return ['quote'=>$selected,'stale'=>false,'checked_at'=>$sources['price']['verified_at']??$now];
            $row=molavi_domain_row($db,'SELECT checked_at,candidates_json FROM market_price_lookups WHERE lookup_key=?',[$key])
                ??molavi_domain_row($db,'SELECT checked_at,candidates_json FROM market_price_lookups WHERE lookup_key=? AND selected_url IS NOT NULL',
                    [molavi_domain_market_previous_key($identity)]);
            if (!$row) return null;
            $quote=array_column(molavi_domain_decode($row['candidates_json']),null,'url')[$url]??null;
            $checked=(int)($quote['verified_at']??$row['checked_at']);
            return $quote?['quote'=>$quote,'stale'=>$now-$checked>=MOLAVI_MARKET_SOURCE_CHECK_SECONDS,'checked_at'=>$checked]:null;
        });
        if (!$candidate) molavi_domain_fail('stale_market_price_source',409);
        // An owner picking a flagged link IS the confirmation: the stored
        // placement is used as-is, never re-checked into a refusal. Only a
        // verified quote is re-checked when stale.
        $storedStatus=$candidate['quote']['verification_status']??'verified';
        $quote=($candidate['stale']&&$storedStatus==='verified')
            ?molavi_domain_market_check_url($url,$identity):$candidate['quote'];
        if (!$quote) molavi_domain_fail('market_price_source_not_verified',422);
        if ($action==='select_market_price_source') $event=molavi_domain_market_choose_source($subject,$quote,$sources['price']??null,$now,
            $candidate['stale']?$now:min($now,$candidate['checked_at']));
        else {
            if (empty($quote['image_url'])) $quote=molavi_domain_market_check_url($quote['url'],$identity)??$quote;
            $event=molavi_domain_market_adopt_photo($subject,$quote,$now);
        }
        $sources=molavi_domain_market_source_for($subject['keys'],molavi_domain_market_source_rows(),$identity);
        molavi_domain_market_flush_events();
    } elseif ($action!=='') molavi_domain_tx('reference',static function(SQLite3 $db)use($key,$identity,$now,$provided): void {
        if ($provided) {
            $row=molavi_domain_row($db,'SELECT checked_at,candidates_json FROM market_price_lookups WHERE lookup_key=?',[$key]);
            $quotes=$row && $now-(int)$row['checked_at']<86400?array_column(molavi_domain_decode($row['candidates_json']),null,'url'):[];
            foreach ($quotes as &$quote) $quote['verified_at']??=(int)$row['checked_at'];
            unset($quote);
            $provided['verified_at']=$now;
            $quotes=[$provided['url']=>$provided]+$quotes;
            molavi_domain_sql($db,"INSERT INTO market_price_lookups(lookup_key,identity_json,state,next_at,checked_at,candidates_json)
                VALUES(?,?,'ready',?,?,?) ON CONFLICT(lookup_key) DO UPDATE SET state='ready',next_at=excluded.next_at,
                attempted_at=NULL,checked_at=excluded.checked_at,candidates_json=excluded.candidates_json",
                [$key,molavi_domain_json($identity),$now+MOLAVI_REFERENCE_REFRESH_SECONDS,$now,molavi_domain_json(array_values(array_slice($quotes,0,10)))]);
            return;
        }
        molavi_domain_market_keep_saved_source($db,$identity,$now);
        molavi_domain_sql($db,"INSERT INTO market_price_lookups(lookup_key,identity_json,next_at,priority) VALUES(?,?,?,1)
            ON CONFLICT(lookup_key) DO UPDATE SET active=1,priority=1,
                next_at=excluded.next_at,state='queued'
                WHERE next_at<=? OR state='cancelled'",[$key,molavi_domain_json($identity),$now,$now]);
    });
    $row=molavi_domain_read('reference',static function(SQLite3 $db)use($key,$identity,$now): ?array {
        $row=molavi_domain_row($db,'SELECT * FROM market_price_lookups WHERE lookup_key=?',[$key])
            ??molavi_domain_row($db,'SELECT * FROM market_price_lookups WHERE lookup_key=? AND selected_url IS NOT NULL',
                [molavi_domain_market_previous_key($identity)]);
        if (($row['state']??'')==='queued'&&!$row['selected_url']) {
            $day=gmdate('Y-m-d',$now);
            $used=(int)(molavi_domain_row($db,'SELECT used FROM market_price_budget WHERE day=?',[$day])['used']??0);
            if ($used>=MOLAVI_MARKET_DAILY_LOOKUPS) {
                $row['state']='quota';
                $row['next_at']=max((int)$row['next_at'],strtotime($day.' +1 day UTC'));
            }
        }
        return $row;
    });
    $tracking=$sources['price']??null;
    $selectedQuote=molavi_domain_decode($tracking['quote_json']??null);
    $quotes=molavi_domain_decode($row['candidates_json']??null);
    if ($selectedQuote) $quotes=array_values([$selectedQuote['url']=>$selectedQuote]+array_column($quotes,null,'url'));
    $pinned=$tracking['url']??null;
    // Sanity (very low regular price): reject-tier quotes stay listed,
    // flagged with the implied spread — an explicit owner (manual) pick
    // always wins over the reject block (owner-override rule, Basalam
    // owner-force 2026-11-27), so the owner can force-pick a below-cost
    // quote with the flag visible. Nothing is dropped from the list any
    // more, so sanity_dropped stays 0 here; the G4 pick set still drops
    // reject-tier quotes (see molavi_domain_autopilot_rule_market), and
    // the suggestion below still never recommends one. Thin quotes stay
    // listed, flagged, but never become the suggested price.
    $pack=max(1,(int)($identity['pack_count']??1));
    $sanityDropped=0;
    $listed=[];
    foreach ($quotes as $quote) {
        $sanity=$salePrice>0?molavi_domain_market_quote_sanity($quote,$salePrice,$pack)
            :['status'=>'unknown','reason_code'=>null,'implied_spread'=>null];
        if ($sanity['status']==='thin') {
            $quote['sanity_flag']='spread_too_thin';
            $quote['implied_spread']=$sanity['implied_spread'];
        } elseif ($sanity['status']==='reject') {
            $quote['sanity_flag']='regular_at_or_below_cost';
            $quote['implied_spread']=$sanity['implied_spread'];
        }
        $listed[]=$quote;
    }
    $quotes=$listed;
    usort($quotes,static fn($a,$b)=>($a['regular_unit_price']??$a['unit_price']??0)<=>($b['regular_unit_price']??$b['unit_price']??0)
        ?:strcmp($a['url'],$b['url']));
    // Suggestion set: thin and reject-flagged quotes are excluded. The
    // pinned (owner-selected) source still overrides the suggestion, unless
    // it is reject-tier — a regular price at or below cost is never
    // suggested, even when selected.
    $suggestable=array_values(array_filter($quotes,static fn($quote)=>!isset($quote['sanity_flag'])));
    // Only verified quotes can be recommended: a flagged link is display-only
    // until the owner confirms it, and never feeds a price on its own.
    $verifiedQuotes=array_values(array_filter($suggestable,static fn($quote)=>
        ($quote['verification_status']??'verified')==='verified'));
    $regular=array_values(array_filter($verifiedQuotes,static fn($quote)=>isset($quote['regular_unit_price'])));
    $exact=array_values(array_filter($regular,static fn($quote)=>$quote['pack_count']===($identity['pack_count']??1)));
    $ranked=$exact?:($regular?:$verifiedQuotes);
    $recommended=$ranked[intdiv(count($ranked),2)]??null;
    foreach ($quotes as $quote) if ($quote['url']===$pinned&&($quote['sanity_flag']??null)!=='regular_at_or_below_cost') $recommended=$quote;
    if (!$recommended&&$quotes) {
        // No trustworthy suggestion, but the choice form only renders when
        // a suggested price exists — fall back to the median listed
        // candidate (flagged when thin, or reject-tier when no trustworthy
        // quote exists at all) so the owner can still pick manually from
        // the tab instead of losing the choice form entirely. The flag
        // stays on the quote; this fallback is a render enabler, not a
        // recommendation — the trustworthy suggestion above still never
        // picks a reject-tier quote. It never picks an unverified
        // (flagged) link: a flagged link is display-only until the owner
        // confirms it, so with only flagged links listed there is still
        // no suggested price at all.
        $verifiedListed=array_values(array_filter($quotes,static fn($quote)=>
            ($quote['verification_status']??'verified')==='verified'));
        $recommended=$verifiedListed[intdiv(count($verifiedListed),2)]??null;
    }
    // The latest price change of the selected source, for the one line
    // under it in the قیمت عادی tab («قیمت این فروشنده از X به Y تومان
    // تغییر کرد»). Read-only: market changes never write to the sheet.
    // A needs_review source still reaches this return — the quote picker
    // and the owner-entry form stay visible while its match is reviewed.
    $priceChange=null;
    if(($subject['product_id']??'')!=='') {
        $priceChange=molavi_domain_read('reference',static function(SQLite3 $db)use($subject): ?array {
            $row=molavi_domain_row($db,"SELECT old_price,regular_price,occurred_at FROM market_source_events
                WHERE product_id=? AND kind='changed' ORDER BY occurred_at DESC,rowid DESC LIMIT 1",
                [$subject['product_id']]);
            return $row?['old_price'=>(int)($row['old_price']??0),'regular_price'=>(int)($row['regular_price']??0),
                'occurred_at'=>(int)($row['occurred_at']??0)]:null;
        });
    }
    return ['ok'=>true,'state'=>$row['state']??'idle','lookup_key'=>$key,'checked_at'=>$row['checked_at']??null,'next_at'=>$row['next_at']??null,
        'search_configured'=>true,'prioritized'=>!empty($row['priority']),
        'stale'=>isset($row['checked_at'])&&$now-(int)$row['checked_at']>=MOLAVI_REFERENCE_REFRESH_SECONDS,
        'suggested_price'=>$recommended,'candidates'=>$quotes,'selected_url'=>$pinned,'sanity_dropped'=>$sanityDropped,
        'product'=>molavi_domain_market_photo_meta($subject,$sources['photo']??null),
        'tracking'=>$tracking?array_intersect_key($tracking,array_flip(['regular_price','next_at','checked_at','verified_at','failure'])):null,
        'price_change'=>$priceChange,
        // The owner-entered manual price (null when none): the card shows
        // it with its provenance so a typed price is never mistaken for
        // a market/catalog price.
        'manual_price'=>molavi_domain_market_manual_price((string)($subject['product_id']??''),$now),
        'product_id'=>$subject['product_id']??'']
        +($event?['publish_job'=>'publish:market-source:'.$event]:[]);
}

// ------------------------------------------------------- auto99 Rule 5: market quote auto-pick
//
// Owner directive (2026-11-30): automate 99.99% — a market quote awaiting
// an owner pick is auto-picked when exactly ONE quote is identity-matched
// (same item, same form: name + brand + variant + pack + volume/weight
// agree — the vitamin C serum / face cream correction: different titles
// mean different products that should never have been grouped) AND its
// price is within the 5% agreement band vs the other quotes, or it is the
// only quote. The picked quote becomes the market source
// (market_product_sources, via molavi_domain_market_choose_source — the
// same writer an owner pick and the G4 live pick use) + the kept market
// match (reference_product_matches, source 'market', basis
// 'auto_discovery', via molavi_domain_reference_match_record).
//
// Hold-clearing (G4 decision 2026-11-28, "my pick settles it, clear the
// hold"): the G4 rule rebuilds gate='market' holds from scratch each tick
// and skips the disagree holds while the pick stands, judged by
// molavi_domain_auto_verify_market_first_leg — a picked source row for
// the current identity, an active kept market match whose signature
// matches the current identity and whose URL is the picked listing, and
// a source re-verified within 24h. This rule writes exactly those two
// rows, so the hold clears on the next G4 tick; unpinning, a mismatched
// kept row, or a stale source brings it back (fail-closed). No tick
// wiring is touched here: the coordinator wires
// molavi_domain_auto99_rule5_tick() into the auto99 tick at merge time.
//
// What this does NOT do: it never invents a price (the picked quote is
// a real listing quote that carries a stated regular price — Basalam,
// a supplement source, or Gemini — and Step 3b refuses regular-less
// quotes outright), never sets a sheet price, and never
// touches the G4 live pick itself — G4 keeps picking agreeing quotes on
// its own path; Rule 5 covers the cases G4 holds on because its spread
// is polluted by non-identity-matched titles.
//
// NOTE on molavi_domain_market_quote_sanity(): the G4 rule calls it
// behind a function_exists guard, but it is NOT defined in this base —
// defining it here would silently change G4's live behaviour. Rule 5
// therefore carries its own identical-threshold sanity
// (molavi_domain_auto99_rule5_quote_sanity): regular at/below sale is
// rejected, implied spread under 12% is thin and excluded from
// auto-picks, exactly as the standing rules require.
//
// Step 3b (2026-12-01): a pick exists to MAKE a regular price, so a
// quote with no stated regular price is never pickable. Every price
// read below uses regular_unit_price ONLY — the old `?? unit_price`
// fallback let Rule 5 pick a regular-less quote (its listing sale price
// standing in for a regular), after which choose_source stored
// failure='regular_price_unverified' and no regular price, while the
// kept match still recorded the sale price as the regular price. The
// fallback is gone in classify, sanity and apply alike; a regular-less
// quote surfaces as no_quotes / regular_le_sale instead of being picked.

const MOLAVI_AUTO99_RULE5_MIN_SPREAD = 0.12;
// Agreement band and quote-freshness window, kept equal to the shared
// values (MOLAVI_AUTO99_RULE5_QUOTE_BAND, MOLAVI_AUTO99_RULE5_STALE_SECONDS)
// but defined here so the rule does not depend on another file's load order.
const MOLAVI_AUTO99_RULE5_QUOTE_BAND = 0.05;
const MOLAVI_AUTO99_RULE5_STALE_SECONDS = 86400;

/** Persian reason labels for the card line / digest. */
function molavi_domain_auto99_rule5_reason_label(string $code): string {
    return [
        'agreement'=>'نقل‌قول بازار به‌صورت خودکار انتخاب شد: تنها نقل‌قول هم‌هویت در بازهٔ توافق بود',
        'single_quote'=>'نقل‌قول بازار به‌صورت خودکار انتخاب شد: تنها نقل‌قول هم‌هویت بود',
        'no_quotes'=>'هیچ نقل‌قول قابل‌استفاده‌ای نیست',
        'no_identity'=>'هویت بازار کالا مشخص نیست',
        'stale_quote'=>'نقل‌قول‌ها قدیمی‌اند؛ بازخوانی بازار در انتظار است',
        'no_identity_match'=>'هیچ نقل‌قولی با همان کالا و همان شکل تطبیق داده نشد',
        'regular_le_sale'=>'قیمت عادی نقل‌قول در حد قیمت تأمین‌کننده یا پایین‌تر است',
        'thin_spread'=>'اختلاف ضمنی نقل‌قول کمتر از ۱۲٪ است؛ تخفیف‌پذیر نیست',
        'owner_override'=>'مالک پیش‌تر این نقل‌قول را رد کرده است',
        'multiple_disagree'=>'چند نقل‌قول هم‌هویت با هم اختلاف دارند',
        'unique_outside_band'=>'تنها نقل‌قول هم‌هویت بیرون از بازهٔ توافق با بقیهٔ نقل‌قول‌هاست',
        'match_blocked'=>'تطابق بازار نگه‌داشته‌شده در انتظار بررسی مالک است',
        'lookup_not_ready'=>'جست‌وجوی بازار هنوز آماده نیست',
        'already_picked'=>'نقل‌قول بازار پیش‌تر انتخاب شده است',
        'cap'=>'سقف روزانهٔ انتخاب خودکار پر شده است',
    ][$code] ?? $code;
}

/**
 * Shared auto99 override gate (contract). Owner rejections live in
 * table auto99_overrides (pipeline DB): (product_id, rule,
 * rejected_value, actor, decided_at). A rule refuses to adopt a value
 * the owner rejected for that product+rule; a DIFFERENT value may still
 * be adopted. Guarded by function_exists in the design so the merge can
 * consolidate the copies the five slices each ship.
 */
if (!function_exists('molavi_domain_auto99_ensure_overrides_table')) {
    function molavi_domain_auto99_ensure_overrides_table(SQLite3 $db): void {
        molavi_domain_sql($db, 'CREATE TABLE IF NOT EXISTS auto99_overrides (
            product_id TEXT NOT NULL, rule TEXT NOT NULL, rejected_value TEXT NOT NULL,
            actor TEXT NOT NULL DEFAULT \'\', decided_at INTEGER NOT NULL,
            PRIMARY KEY(product_id, rule, rejected_value))');
    }
}
if (!function_exists('molavi_domain_auto99_overridden')) {
    function molavi_domain_auto99_overridden(SQLite3 $db, string $productId, string $rule, string $value): bool {
        $exists = (int)$db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='auto99_overrides'");
        if ($exists === 0) return false;
        $row = molavi_domain_row($db, 'SELECT 1 AS found FROM auto99_overrides WHERE product_id=? AND rule=? AND rejected_value=?',
            [$productId, $rule, $value]);
        return $row !== null;
    }
}
if (!function_exists('molavi_domain_auto99_record_override')) {
    function molavi_domain_auto99_record_override(SQLite3 $db, string $productId, string $rule, string $value, string $actor, int $now): void {
        molavi_domain_auto99_ensure_overrides_table($db);
        molavi_domain_sql($db, 'INSERT OR REPLACE INTO auto99_overrides (product_id, rule, rejected_value, actor, decided_at) VALUES(?,?,?,?,?)',
            [$productId, $rule, $value, $actor, $now]);
    }
}

/** Rejected URLs for one product+rule (missing table = none rejected). */
function molavi_domain_auto99_rule5_overridden_urls(string $productId): array {
    if ($productId === '') return [];
    return molavi_domain_read('pipeline', static function (SQLite3 $db) use ($productId): array {
        $exists = (int)$db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='auto99_overrides'");
        if ($exists === 0) return [];
        return array_column(molavi_domain_rows($db,
            "SELECT rejected_value FROM auto99_overrides WHERE product_id=? AND rule='market_pick'", [$productId]), 'rejected_value');
    });
}

/**
 * Identity-match path for one stored quote: the same checks
 * molavi_domain_market_from_page() applies to a listing page — the name
 * (strict first, guarded fuzzy second — see
 * molavi_domain_market_name_match_path), every identity size, and the pack.
 * Returns 'strict' / 'fuzzy' / null (no match). Pack and size stay strict:
 * a fuzzy name never overrides them. A quote with no title cannot be
 * verified, so it never matches (fail-closed).
 */
function molavi_domain_auto99_rule5_quote_match_path(array $quote, array $identity): ?string {
    $title = trim((string)($quote['title'] ?? ''));
    if ($title === '') return null;
    $path = molavi_domain_market_name_match_path($identity, $title, (string)($quote['merchant'] ?? ''));
    if ($path === null) return null;
    foreach ($identity['sizes'] ?? [] as $kind => $size) {
        if (molavi_domain_measure_key('', $title, (string)$kind) !== molavi_domain_measure_key((string)$size, '', (string)$kind)) return null;
    }
    $pack = max(1, (int)($identity['pack_count'] ?? 1));
    $quotePack = max(1, (int)($quote['pack_count'] ?? 1));
    if ($pack > 1 && $quotePack !== $pack) return null;
    if ($quotePack === 1 && preg_match('~(*UCP)\b(?:کارتن|باکس|عمده|جعبه)\b~u', $title)) return null;
    return $path;
}
function molavi_domain_auto99_rule5_quote_matches_identity(array $quote, array $identity): bool {
    return molavi_domain_auto99_rule5_quote_match_path($quote, $identity) !== null;
}

/**
 * Quote sanity (Rule 5 scope; see the note above about
 * molavi_domain_market_quote_sanity). Returns 'ok', 'reject' (regular
 * pack price at/below the sale price — Basalam is a RETAILER, its prices
 * are REGULAR prices, so regular <= sale cannot be a functioning regular
 * price) or 'thin' (implied spread under the 12% floor — flagged and
 * excluded from auto-picks). $salePrice is the supplier Sale Price on
 * the pack basis, the same convention as
 * molavi_domain_market_agreement_classify(). Without a sale price there
 * is no cost context, so the quote stands.
 */
function molavi_domain_auto99_rule5_quote_sanity(array $quote, float $salePrice, int $pack): string {
    // Step 3b: regular_unit_price ONLY. A quote with no stated regular
    // price has no regular to judge — its listing sale price is not a
    // regular price, so it is rejected here, never treated as one.
    $unit = (int)($quote['regular_unit_price'] ?? 0);
    if ($unit <= 0) return 'reject';
    $pack = max(1, $pack);
    $packPrice = $unit * $pack;
    if ($salePrice > 0 && $packPrice <= $salePrice) return 'reject';
    if ($salePrice > 0) {
        $spread = ($packPrice - $salePrice) / $packPrice;
        if ($spread < MOLAVI_AUTO99_RULE5_MIN_SPREAD) return 'thin';
    }
    return 'ok';
}

/**
 * Pure auto-pick decision. $quotes are raw candidate quotes (as stored
 * in market_price_lookups.candidates_json); $identity is the product's
 * market identity; $salePrice is the supplier Sale Price on the pack
 * basis; $pack is the product's pack count (>=1); $lookupCheckedAt is
 * the lookup's checked_at (quotes older than 24h are not evidence);
 * $overriddenUrls are URLs the owner rejected for this product+rule.
 * Never touches the database. Returns outcome ('pick'|'surface') /
 * reason_code / quote / matched_count / quote_count / spread (the
 * agreement spread over the pickable set, or null).
 */
function molavi_domain_auto99_rule5_classify(array $quotes, array $identity, float $salePrice, int $pack, int $now, int $lookupCheckedAt, array $overriddenUrls = []): array {
    $pack = max(1, $pack);
    $priced = [];
    foreach ($quotes as $quote) {
        if (!is_array($quote)) continue;
        // Step 3b: a quote counts as priced only when it carries a stated
        // regular price. A regular-less quote (unit_price only) can never
        // convert into a regular price, so it is not a pick candidate.
        $unit = (int)($quote['regular_unit_price'] ?? 0);
        if ($unit <= 0) continue;
        $priced[] = $quote;
    }
    $count = count($priced);
    if ($count === 0) {
        return ['outcome'=>'surface', 'reason_code'=>'no_quotes', 'quote'=>null,
            'matched_count'=>0, 'quote_count'=>0, 'spread'=>null];
    }
    if (!$identity || !empty($identity['assortment'])) {
        return ['outcome'=>'surface', 'reason_code'=>'no_identity', 'quote'=>null,
            'matched_count'=>0, 'quote_count'=>$count, 'spread'=>null];
    }
    if ($lookupCheckedAt <= 0 || $now - $lookupCheckedAt >= MOLAVI_AUTO99_RULE5_STALE_SECONDS) {
        return ['outcome'=>'surface', 'reason_code'=>'stale_quote', 'quote'=>null,
            'matched_count'=>0, 'quote_count'=>$count, 'spread'=>null];
    }
    $matched = array_values(array_filter($priced, static fn($quote) => molavi_domain_auto99_rule5_quote_matches_identity($quote, $identity)));
    if (!$matched) {
        return ['outcome'=>'surface', 'reason_code'=>'no_identity_match', 'quote'=>null,
            'matched_count'=>0, 'quote_count'=>$count, 'spread'=>null];
    }
    $sane = [];
    $rejected = 0;
    $thin = 0;
    foreach ($matched as $quote) {
        $sanity = molavi_domain_auto99_rule5_quote_sanity($quote, $salePrice, $pack);
        if ($sanity === 'reject') { $rejected++; continue; }
        if ($sanity === 'thin') { $thin++; continue; }
        $sane[] = $quote;
    }
    if (!$sane) {
        $code = $rejected > 0 ? 'regular_le_sale' : 'thin_spread';
        return ['outcome'=>'surface', 'reason_code'=>$code, 'quote'=>null,
            'matched_count'=>count($matched), 'quote_count'=>$count, 'spread'=>null];
    }
    $sane = array_values(array_filter($sane, static fn($quote) => !in_array((string)($quote['url'] ?? ''), $overriddenUrls, true)));
    if (!$sane) {
        return ['outcome'=>'surface', 'reason_code'=>'owner_override', 'quote'=>null,
            'matched_count'=>count($matched), 'quote_count'=>$count, 'spread'=>null];
    }
    $units = static function (array $quotes): array {
        $values = array_map(static fn($quote) => (int)($quote['regular_unit_price'] ?? 0), $quotes);
        sort($values);
        return $values;
    };
    $byUnit = static function (array $quotes): array {
        usort($quotes, static fn($a, $b) => ((int)($a['regular_unit_price'] ?? 0))
            <=> ((int)($b['regular_unit_price'] ?? 0)));
        return $quotes;
    };
    if (count($sane) >= 2) {
        $saneUnits = $units($sane);
        $median = $saneUnits[intdiv(count($saneUnits), 2)];
        $spread = $median > 0 ? (max($saneUnits) - min($saneUnits)) / $median : 1.0;
        if ($spread > MOLAVI_AUTO99_RULE5_QUOTE_BAND) {
            return ['outcome'=>'surface', 'reason_code'=>'multiple_disagree', 'quote'=>null,
                'matched_count'=>count($sane), 'quote_count'=>$count, 'spread'=>$spread];
        }
        $ranked = $byUnit($sane);
        // Step 4: record how the pick's name matched, so a fuzzy accept is
        // traceable in the kept match / source row quote_json.
        $pick = $ranked[intdiv(count($ranked), 2)];
        $pick['match_path'] = molavi_domain_auto99_rule5_quote_match_path($pick, $identity);
        // Slice 3: a tolerant/fuzzy match is never auto-picked.
        if ($pick['match_path'] !== 'strict') {
            return ['outcome'=>'surface', 'reason_code'=>'fuzzy_not_auto', 'quote'=>$pick,
                'matched_count'=>count($sane), 'quote_count'=>$count, 'spread'=>$spread];
        }
        return ['outcome'=>'pick', 'reason_code'=>'agreement', 'quote'=>$pick,
            'matched_count'=>count($sane), 'quote_count'=>$count, 'spread'=>$spread];
    }
    // Exactly one identity-matched, sane, non-overridden quote.
    $pick = $sane[0];
    // Step 4: record how the pick's name matched (see above).
    $pick['match_path'] = molavi_domain_auto99_rule5_quote_match_path($pick, $identity);
    // Slice 3: a tolerant/fuzzy match is never auto-picked.
    if ($pick['match_path'] !== 'strict') {
        return ['outcome'=>'surface', 'reason_code'=>'fuzzy_not_auto', 'quote'=>$pick,
            'matched_count'=>1, 'quote_count'=>$count, 'spread'=>null];
    }
    if ($count === 1) {
        return ['outcome'=>'pick', 'reason_code'=>'single_quote', 'quote'=>$pick,
            'matched_count'=>1, 'quote_count'=>1, 'spread'=>0.0];
    }
    $allUnits = $units($priced);
    $median = $allUnits[intdiv(count($allUnits), 2)];
    $unit = (int)($pick['regular_unit_price'] ?? 0);
    $diff = $median > 0 ? abs($unit - $median) / $median : 1.0;
    if ($diff > MOLAVI_AUTO99_RULE5_QUOTE_BAND) {
        return ['outcome'=>'surface', 'reason_code'=>'unique_outside_band', 'quote'=>null,
            'matched_count'=>1, 'quote_count'=>$count, 'spread'=>$diff];
    }
    return ['outcome'=>'pick', 'reason_code'=>'single_quote', 'quote'=>$pick,
        'matched_count'=>1, 'quote_count'=>$count, 'spread'=>$diff];
}

/** Kept-match reference_id for a market quote: the Basalam listing id when present, else a stable hash of the URL. */
function molavi_domain_auto99_rule5_match_reference_id(array $quote): string {
    $listing = $quote['listing_id'] ?? null;
    if (is_int($listing) && $listing > 0) return 'basalam-'.$listing;
    if (is_string($listing) && $listing !== '') return 'basalam-'.$listing;
    $url = (string)($quote['url'] ?? '');
    if ($url !== '') return 'market-'.substr(hash('sha256', $url), 0, 16);
    return '';
}

/**
 * Apply a picked quote exactly as an owner pick does: the market source
 * row (molavi_domain_market_choose_source) + the kept market match
 * (molavi_domain_reference_match_record, basis 'auto_discovery').
 * Fail-closed on a kept match the system must not replace: a retired or
 * needs_review market match blocks the pick (match_blocked) instead of
 * leaving a source row with no valid kept match behind it. Returns
 * ['event'=>?string, 'match'=>?array].
 */
function molavi_domain_auto99_rule5_apply(array $subject, array $quote, int $now, int $checked): array {
    // Step 3b: fail loudly before writing anything when the picked quote
    // carries no stated regular price — choose_source would store it with
    // failure='regular_price_unverified' and no regular price, while the
    // kept match below would record the sale price as the regular price.
    // Classify already guarantees a regular, so this is a defensive gate.
    $applyUnit = (int)($quote['regular_unit_price'] ?? 0);
    if ($applyUnit <= 0) molavi_domain_fail('regular_price_unverified', 422);
    $identity = $subject['identity'];
    $productId = (string)($subject['product_id'] ?? '');
    $referenceId = molavi_domain_auto99_rule5_match_reference_id($quote);
    if ($referenceId === '') molavi_domain_fail('invalid_match', 400);
    if ($productId !== '' && function_exists('molavi_domain_reference_match_get')) {
        $existing = molavi_domain_reference_match_get($productId, 'market');
        if ($existing && in_array((string)($existing['status'] ?? ''), ['retired', 'needs_review'], true)) {
            molavi_domain_fail('match_blocked', 409);
        }
    }
    $sources = function_exists('molavi_domain_market_source_for') && function_exists('molavi_domain_market_source_rows')
        ? molavi_domain_market_source_for($subject['keys'], molavi_domain_market_source_rows(), $identity) : [];
    $event = molavi_domain_market_choose_source($subject, $quote, $sources['price'] ?? null, $now, $checked);
    $match = null;
    if ($productId !== '' && function_exists('molavi_domain_reference_match_record')) {
        $unit = (int)($quote['regular_unit_price'] ?? 0);
        $match = molavi_domain_reference_match_record([
            'product_id'=>$productId, 'source'=>'market',
            'offer_id'=>(string)($subject['offer_id'] ?? ''),
            'signature'=>molavi_domain_hash($identity),
            'reference_id'=>$referenceId, 'match_basis'=>'auto_discovery',
            'decision_id'=>null,
            'listing_id'=>isset($quote['listing_id']) ? (string)$quote['listing_id'] : null,
            'url'=>(string)($quote['url'] ?? ''),
            'provider'=>isset($quote['provider']) ? (string)$quote['provider'] : null,
            'merchant'=>isset($quote['merchant']) ? (string)$quote['merchant'] : null,
            'quote_json'=>molavi_domain_json($quote),
            'regular_price'=>$unit,
            'pack_count'=>max(1, (int)($identity['pack_count'] ?? 1)),
            'identity_json'=>molavi_domain_json($identity),
            'target'=>(string)($subject['target'] ?? ''),
            'status'=>'active',
            'title'=>(string)($subject['title'] ?? ''),
        ], 'system:auto99-rule5');
    }
    return ['event'=>$event, 'match'=>$match];
}

/**
 * Rule 5 tick (contract): molavi_domain_auto99_rule5_tick($now,
 * $dryRun=false, $cap=5): array — ['scanned'=>int, 'adopted'=>[...],
 * 'skipped'=>[reason=>count], 'errors'=>[...]]. Dry-run computes WITHOUT
 * writing. The scan set is (a) offers molavi_domain_market_records()
 * reports as eligible — missing regular price, no tracked source — plus
 * (b) products carrying a gate='market' disagree / single-quote hold
 * (their regular price may already be current, as with هات چاکلت, but
 * the pick is still what settles the hold). $cap bounds ADOPTIONS per
 * tick (default 5); further pickable items are counted as skipped['cap'].
 * Report hook: the adopted entries (product_id, url, unit price, quote
 * count, band spread, reason, publish event) are the digest/card input
 * the coordinator's digest section reads; the pick is also recorded on
 * the card's timeline by the market_source_events 'selected' event and
 * the reference_match_events 'created'/'replaced' event.
 */
function molavi_domain_auto99_rule5_tick(int $now, bool $dryRun = false, int $cap = 5): array {
    $result = ['scanned'=>0, 'adopted'=>[], 'skipped'=>[], 'errors'=>[]];
    $skip = static function (string $reason) use (&$result): void {
        $result['skipped'][$reason] = ($result['skipped'][$reason] ?? 0) + 1;
    };
    $tables = molavi_domain_sheets(['Products', 'Offers'], true);
    $products = molavi_domain_records($tables['Products'] ?? []);
    $offers = molavi_domain_records($tables['Offers'] ?? []);
    $recordsById = [];
    foreach ($products as $record) {
        $id = trim((string)($record['Product ID'] ?? ''));
        if ($id !== '') $recordsById[$id] = $record;
    }
    $offersById = [];
    foreach ($offers as $offer) {
        $id = trim((string)($offer['Offer ID'] ?? ''));
        if ($id !== '') $offersById[$id] = $offer;
    }
    // Scan set (a): eligible offers. Scan set (b): disagree / single-quote
    // market holds, resolved to their latest offer.
    $candidates = [];
    // Promotion-gap fix (2026-12-05, Step-2 slice 1): pass $now so an
    // EXPIRED regular price joins the scan exactly like a missing one.
    // Rule 6 fix 2 already seeds the renewal search for it (the tick's
    // seed passes $now), but this scan did not — so the renewal quote
    // arrived in candidates_json and was never adopted. Classify,
    // sanity, band and freshness are unchanged; a current price still
    // never scans, and nothing here writes holds.
    foreach (molavi_domain_market_records($tables, $now) as $offerId => $identity) {
        $candidates[(string)$offerId] = $identity;
    }
    $holds = molavi_domain_read('pipeline', static function (SQLite3 $db): array {
        $exists = (int)$db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='autopilot_holds'");
        if ($exists === 0) return [];
        return molavi_domain_rows($db, "SELECT product_id, reason FROM autopilot_holds WHERE gate='market'");
    });
    foreach ($holds as $hold) {
        $reason = (string)($hold['reason'] ?? '');
        $isDisagree = str_contains($reason, 'اختلاف دارند');
        $isSingle = str_contains($reason, 'فقط یک نقل‌قول هست و با مرجع تطبیق داده نشد');
        if (!$isDisagree && !$isSingle) continue;
        $productId = (string)($hold['product_id'] ?? '');
        $record = $recordsById[$productId] ?? null;
        if (!$record) continue;
        $offerId = trim((string)($record['Latest Offer ID'] ?? ''));
        if ($offerId === '' || isset($candidates[$offerId])) continue;
        $identity = function_exists('molavi_domain_market_identity') ? molavi_domain_market_identity($record) : null;
        if ($identity) $candidates[$offerId] = $identity;
    }
    foreach ($candidates as $offerId => $identity) {
        $result['scanned']++;
        try {
            $subject = function_exists('molavi_domain_market_subject') ? molavi_domain_market_subject((string)$offerId, $tables) : null;
            if (!$subject) { $skip('no_subject'); continue; }
            if (!empty($identity['assortment'])) { $skip('no_identity'); continue; }
            $productId = (string)($subject['product_id'] ?? '');
            $record = $productId !== '' ? ($recordsById[$productId] ?? []) : ($offersById[(string)$offerId] ?? []);
            $salePrice = (float)molavi_domain_positive_price($record['Sale Price'] ?? null);
            $pack = max(1, (int)($identity['pack_count'] ?? 1));
            $sources = function_exists('molavi_domain_market_source_for') && function_exists('molavi_domain_market_source_rows')
                ? molavi_domain_market_source_for($subject['keys'], molavi_domain_market_source_rows(), $identity) : [];
            if (!empty($sources['price']['url'])) { $skip('already_picked'); continue; }
            $key = molavi_domain_hash($identity);
            $lookup = molavi_domain_read('reference', static function (SQLite3 $db) use ($key, $identity): ?array {
                $row = molavi_domain_row($db, 'SELECT * FROM market_price_lookups WHERE lookup_key=?', [$key]);
                if ($row) return $row;
                return molavi_domain_row($db, 'SELECT * FROM market_price_lookups WHERE lookup_key=? AND selected_url IS NOT NULL',
                    [molavi_domain_market_previous_key($identity)]);
            });
            if (!$lookup || (string)($lookup['state'] ?? '') !== 'ready') { $skip('lookup_not_ready'); continue; }
            try { $quotes = molavi_domain_decode($lookup['candidates_json'] ?? '[]', []); }
            catch (Throwable $e) { $skip('bad_quotes'); continue; }
            if (!is_array($quotes)) { $skip('bad_quotes'); continue; }
            $overridden = $productId !== '' ? molavi_domain_auto99_rule5_overridden_urls($productId) : [];
            $decision = molavi_domain_auto99_rule5_classify($quotes, $identity, $salePrice, $pack, $now, (int)($lookup['checked_at'] ?? 0), $overridden);
            if ($decision['outcome'] !== 'pick' || $decision['quote'] === null) { $skip($decision['reason_code']); continue; }
            if (count($result['adopted']) >= $cap) { $skip('cap'); continue; }
            $quote = $decision['quote'];
            $unit = (int)($quote['regular_unit_price'] ?? 0);
            $checked = min($now, (int)($quote['verified_at'] ?? $lookup['checked_at'] ?? $now));
            $adopted = ['product_id'=>$productId, 'offer_id'=>(string)$offerId,
                'url'=>(string)($quote['url'] ?? ''), 'unit_price'=>$unit,
                'pack_price'=>$unit * $pack, 'reason'=>$decision['reason_code'],
                'reason_label'=>molavi_domain_auto99_rule5_reason_label($decision['reason_code']),
                'matched_count'=>(int)$decision['matched_count'], 'quote_count'=>(int)$decision['quote_count'],
                'spread'=>$decision['spread'] === null ? null : (float)$decision['spread'],
                'reference_id'=>molavi_domain_auto99_rule5_match_reference_id($quote),
                'dry_run'=>$dryRun, 'event'=>null];
            if (!$dryRun) {
                $applied = molavi_domain_auto99_rule5_apply($subject, $quote, $now, $checked);
                $adopted['event'] = $applied['event'];
            }
            $result['adopted'][] = $adopted;
        } catch (MolaviWorkflowError $e) {
            $result['errors'][] = ['offer_id'=>(string)$offerId, 'error'=>$e->getMessage()];
            if ($e->getMessage() === 'match_blocked') $skip('match_blocked');
            else $skip('error');
        } catch (Throwable $e) {
            $result['errors'][] = ['offer_id'=>(string)$offerId, 'error'=>get_class($e).': '.$e->getMessage()];
            $skip('error');
        }
    }
    if (!$dryRun && $result['adopted'] !== [] && function_exists('molavi_domain_market_flush_events')) {
        molavi_domain_market_flush_events();
    }
    return $result;
}
