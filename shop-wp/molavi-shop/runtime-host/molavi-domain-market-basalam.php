<?php
/** Plugin Name: Molavi Basalam Market Quotes */
declare(strict_types=1);
defined('ABSPATH') || exit;

// Basalam search window (fix #3): the API returns at most 48 products
// per call (probed 2026-12-01: rows=50 and rows=100 both return 48),
// so one call with rows=48 reads 4x the old 12-row window. The tick's
// 6 s timeout and 500 KB response cap are unchanged (48 summaries are
// ~10-24 KB); one search still costs one unit of the 25/day budget.
const MOLAVI_BASALAM_SEARCH_ROWS = 48;

function molavi_domain_basalam_listing_id(string $url): ?int {
    $parts=parse_url($url);
    if (!in_array(strtolower($parts['host']??''),['basalam.com','www.basalam.com'],true)) return null;
    return preg_match('~/(?:p|product)/([1-9][0-9]{0,11})/?$~D',$parts['path']??'',$match) ? (int)$match[1] : null;
}

function molavi_domain_basalam_data(string $path,?array $query=null): ?array {
    $args=['timeout'=>6,'limit_response_size'=>500000,'headers'=>['Accept'=>'application/json']];
    if ($query!==null) {
        $args['headers']['Content-Type']='application/json';
        $args['body']=molavi_domain_json($query);
    } else {
        $args['headers']['Prefer']='return=representation';
    }
    $response=molavi_domain_http($query===null?'GET':'POST','https://openapi.basalam.com'.$path,$args);
    $status=wp_remote_retrieve_response_code($response);
    if ($query===null&&in_array($status,[404,410],true)) return null;
    if ($status===429) molavi_domain_fail('market_price_quota',503);
    if (in_array($status,[401,403],true)) molavi_domain_fail('market_price_provider_auth',503);
    $data=json_decode(wp_remote_retrieve_body($response),true);
    if ($status!==200||!is_array($data)) molavi_domain_fail('market_price_provider_unavailable',503);
    return is_array($data['data']??null)?$data['data']:$data;
}

// --- Fix #2: tolerant name matching ---
//
// Skeleton of a term for spelling-variant comparison: strip the weak
// letters (ا، و، ی) and ZWNJ. گالکسی and گلکسی share the skeleton
// گلکس. Only a fallback when the exact term is missing, and only for
// terms >= 4 chars (short terms must match exactly, so شیر/شر cannot
// false-match). Latin transliteration ("galaxy") is NOT handled — the
// Persian variant is usually also present in the title.
function molavi_domain_basalam_term_skeleton(string $term): string {
    return str_replace(["\u{200C}",'ا','و','ی'],'',$term);
}

// Two words are spelling variants when they share a skeleton (the
// weak letters ا، و، ی and ZWNJ stripped) and are close in length.
// گالکسی (7) and گلکسی (6) share the skeleton گلکس. Short terms are
// never variant-matched, so شیر/شر cannot false-match. Latin
// transliteration ("galaxy") is NOT handled — the Persian variant is
// usually also present in the title.
function molavi_domain_basalam_words_variant(string $a,string $b): bool {
    $lenA=function_exists('mb_strlen')?mb_strlen($a,'UTF-8'):strlen($a);
    $lenB=function_exists('mb_strlen')?mb_strlen($b,'UTF-8'):strlen($b);
    if ($lenA<4||$lenB<4) return false;
    $skeleton=molavi_domain_basalam_term_skeleton($a);
    if ($skeleton!==molavi_domain_basalam_term_skeleton($b)) return false;
    $skelLen=function_exists('mb_strlen')?mb_strlen($skeleton,'UTF-8'):strlen($skeleton);
    if ($skelLen<3) return false;
    return abs($lenA-$lenB)<=2;
}

function molavi_domain_basalam_term_variant(string $term, array $titleTerms): bool {
    foreach ($titleTerms as $word) {
        if (molavi_domain_basalam_words_variant($term,(string)$word)) return true;
    }
    return false;
}

// A title word is accounted for when it is an identity term, a spelling
// variant of one, or a glued form that segments entirely into identity
// terms (تنماهی = تن + ماهی). Any other title word may be a competing
// variation, so a missing variation is NOT tolerated when one is present.
function molavi_domain_basalam_word_accounted(string $word,array $terms): bool {
    if (in_array($word,$terms,true)) return true;
    foreach ($terms as $term) {
        if (molavi_domain_basalam_words_variant((string)$term,$word)) return true;
    }
    if (function_exists('molavi_domain_market_fuzzy_word_segments')&&function_exists('molavi_domain_market_fuzzy_name')) {
        $squashed=array_values(array_unique(array_filter(array_map(
            static fn($term)=>molavi_domain_market_fuzzy_name((string)$term),$terms),
            static fn($term)=>$term!=='')));
        if ($squashed&&molavi_domain_market_fuzzy_word_segments(molavi_domain_market_fuzzy_name($word),$squashed)) return true;
    }
    return false;
}

// Name-match path for one Basalam listing title (+ category): 'strict'
// when every identity term appears exactly, 'tolerant' when every term
// is covered but at least one needed a spelling variant, the Step 4
// fuzzy fallback, or is a missing variation term, null when neither.
// Pack/size are NOT checked here — the caller keeps them strict.
// $provenance is ['brand_terms'=>..., 'variation_terms'=>...] (fix #1);
// when it is absent/empty every term is core (strict behaviour for
// missing terms). A missing variation term is tolerable ONLY when the
// identity carries exactly one variation term and it is the one missing
// AND the listing states no competing variation (no title word outside
// the identity terms) — so a different flavour (در روغن vs در زیتون)
// is rejected, while an unstated variation is accepted.
function molavi_domain_basalam_name_match_path(array $identity,string $title,string $category='',array $provenance=[]): ?string {
    $titleTerms=molavi_domain_market_terms($title.' '.$category);
    $terms=$identity['terms']??[];
    if (!$terms||!$titleTerms) return null;
    if (!array_diff($terms,$titleTerms)) return 'strict';
    // Step 4 guarded fuzzy (glued/split words, e.g. تنماهی) as a fallback.
    if (function_exists('molavi_domain_market_name_match_path')) {
        $fuzzy=molavi_domain_market_name_match_path($identity,$title,$category);
        if ($fuzzy==='fuzzy') return 'tolerant';
    }
    $variationTerms=array_values(array_unique(array_map('strval',$provenance['variation_terms']??[])));
    $variationTerms=array_values(array_intersect($variationTerms,$terms));
    $variationSet=array_fill_keys($variationTerms,true);
    $tolerant=false;$missingVariation=0;
    foreach ($terms as $term) {
        if (in_array($term,$titleTerms,true)) continue;
        if (molavi_domain_basalam_term_variant((string)$term,$titleTerms)) {$tolerant=true;continue;}
        if (isset($variationSet[$term])) {$missingVariation++;continue;}
        return null;
    }
    if ($missingVariation>0) {
        if (count($variationTerms)!==1||$missingVariation!==1) return null;
        foreach (molavi_domain_market_terms($title) as $word) {
            if (!molavi_domain_basalam_word_accounted((string)$word,$terms)) return null;
        }
        $tolerant=true;
    }
    return $tolerant?'tolerant':null;
}

// Full Basalam match for one listing: name (strict, then tolerant),
// every identity size, and the pack. Returns
// ['pack'=>int, 'match_path'=>string, 'pack_mismatch'=>bool] or null.
// $provenance is fix #1 (variation terms); $description is the listing
// description for the pack cross-check (null for search summaries).
// Fix #4: a pack that differs from the identity pack is NOT a rejection
// — it is a per-unit quote (pack_mismatch=true). Only a pack that
// cannot be read, or title/description counts that disagree, reject.
function molavi_domain_basalam_match(string $title,array $identity,string $category='',?string $description=null,array $provenance=[]): ?array {
    if ($title===''||molavi_domain_strlen($title)>220) return null;
    $path=molavi_domain_basalam_name_match_path($identity,$title,$category,$provenance);
    if ($path===null) return null;
    foreach (['volume','weight'] as $kind) {
        if (molavi_domain_measure_key('',$title,$kind)!==molavi_domain_measure_key($identity['sizes'][$kind]??'','',$kind)) {
            return null;
        }
    }
    $count=molavi_domain_title_count($title,true)??molavi_domain_title_count($title)??0;
    if ($description!==null) {
        $text=molavi_domain_digits(strip_tags($description));
        preg_match_all('~(*UCP)(?:تعداد(?:\s+در\s+(?:هر\s+)?(?:بسته|کارتن|باکس))?|کارتن|باکس|بسته)\s*[:：]?\s*(\d{1,4})\s*(?:عددی|عدد|تایی)~u',$text,$counts);
        $evidence=array_unique(array_map('intval',$counts[1]));
        if (count($evidence)>1||($count&&$evidence&&$count!==reset($evidence))) return null;
        if (!$count) $count=$evidence?reset($evidence):0;
        if (!$count&&preg_match('~(*UCP)\b(?:کارتن|باکس|عمده|جعبه|شیرینگ|شل)\b~u',$title)) return null;
    }
    $count=max(1,$count);
    $identityPack=max(1,(int)($identity['pack_count']??1));
    return ['pack'=>$count,'match_path'=>$path,'pack_mismatch'=>($count>1&&$count!==$identityPack)];
}

// Backwards-compatible pack reader: the listing's pack count, or null
// when the listing does not match (name/size/pack evidence). Pack
// mismatches are NOT rejections here (fix #4) — use
// molavi_domain_basalam_match() when the mismatch flag matters.
function molavi_domain_basalam_pack(string $title,array $identity,string $category='',?string $description=null): ?int {
    $match=molavi_domain_basalam_match($title,$identity,$category,$description);
    return $match['pack']??null;
}

function molavi_domain_basalam_quote(int $id,array $identity,array $provenance=[]): ?array {
    $product=molavi_domain_basalam_data('/v1/products/'.$id);
    if (!$product||($product['id']??null)!==$id||($product['inventory']??0)<1
        ||($product['status']['value']??null)!==2976||!empty($product['variants'])) return null;
    $title=$product['title']??'';
    $match=is_string($title)?molavi_domain_basalam_match($title,$identity,(string)($product['category']['title']??''),
        (string)($product['description']??''),$provenance):null;
    if (!$match) return null;
    $count=$match['pack'];
    $regular=$product['primary_price']??null;$current=$product['price']??null;
    if (!is_int($regular)||!is_int($current)||$current<10||$regular<$current||$regular>1e13) return null;
    $vendor=$product['vendor']['id']??null;
    $shop=$product['vendor']['title']??'';
    $photo=$product['photo']??[];
    return ['title'=>$title,'url'=>'https://basalam.com/p/'.$id,'provider'=>'basalam','listing_id'=>$id,
        'merchant'=>is_string($shop)&&trim($shop)!==''&&molavi_domain_strlen($shop)<=80?'باسلام · '.trim($shop):'باسلام',
        'seller_id'=>is_int($vendor)&&$vendor>0?$vendor:null,'pack_count'=>$count,
        'regular_price'=>(int)round($regular/10),'current_price'=>(int)round($current/10),
        'regular_unit_price'=>(int)round($regular/10/$count),'unit_price'=>(int)round($current/10/$count),
        'regular_source_price'=>$regular,'source_price'=>$current,'source_currency'=>'IRR',
        'match_path'=>$match['match_path'],'pack_mismatch'=>$match['pack_mismatch'],
        'image_url'=>molavi_domain_market_photo_url($photo['lg']??$photo['original']??null),
        'thumbnail_url'=>molavi_domain_market_photo_url($photo['xs']??$photo['sm']??null)];
}

function molavi_domain_basalam_search(array $identity,array $provenance=[]): array {
    $query=implode(' ',$identity['terms']);
    if (molavi_domain_strlen($query)>220) return [];
    $data=molavi_domain_basalam_data('/v1/products/search',['q'=>$query,'rows'=>MOLAVI_BASALAM_SEARCH_ROWS,'start'=>0]);
    if (!is_array($data['products']??null)) molavi_domain_fail('market_price_provider_unavailable',503);
    // Fix #3: read every returned row (up to 48), not just the first 12.
    // Fix #4: keep pack-exact and per-unit ids apart — exact first.
    $exact=[];$perUnit=[];
    foreach ($data['products'] as $item) {
        $title=$item['name']??$item['title']??'';
        $id=$item['id']??null;
        if (!is_int($id)||$id<=0||!is_string($title)) continue;
        $match=molavi_domain_basalam_match($title,$identity,(string)($item['categoryTitle']??''),null,$provenance);
        if (!$match) continue;
        if ($match['pack_mismatch']) $perUnit[$id]=$match['pack'];
        else $exact[$id]=$match['pack'];
    }
    // Look at an exact carton first, while accepting a comparable single unit.
    arsort($exact,SORT_NUMERIC);arsort($perUnit,SORT_NUMERIC);
    $quotes=[];
    $ids=array_slice(array_merge(array_keys($exact),array_keys($perUnit)),0,3);
    foreach ($ids as $id) {
        if ($quote=molavi_domain_basalam_quote($id,$identity,$provenance)) {
            $seller=$quote['seller_id']??$id;
            $quotes[$seller]??=$quote;
        }
    }
    return array_values($quotes);
}
