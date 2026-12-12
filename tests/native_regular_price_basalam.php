<?php
// Basalam fixes (2026-12-01): Brand/Variation provenance, tolerant
// matching, 48-row search window, per-unit quotes for pack-mismatched
// listings. Proves each fix with the research cases (گالکسی missing
// زیتون, عسل 30-pack) plus negative controls and the Rule 5 safety
// bound (tolerant quotes are never auto-picked). Repo-only harness;
// run: php tests/native_regular_price_basalam.php
declare(strict_types=1);
define('MOLAVI_STATE_ROOT',sys_get_temp_dir().'/molavi-basalam-test-'.bin2hex(random_bytes(5)));
define('MOLAVI_REFERENCE_OWNER_IDS',[7]);
define('ABSPATH',MOLAVI_STATE_ROOT.'/wp/');
function add_action(...$args){}
function add_filter(...$args){}
function get_transient($key){return $GLOBALS['cache'][$key]??false;}
function set_transient($key,$value,$ttl){$GLOBALS['cache'][$key]=$value;}
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function add_option($key,$value,...$args){if(isset($GLOBALS['options'][$key]))return false;$GLOBALS['options'][$key]=$value;return true;}
function update_option($key,$value,$autoload=false){$GLOBALS['options'][$key]=$value;}
function wp_http_validate_url($url){return $url;}
function wp_remote_retrieve_response_code($response){return $response['status'];}
function wp_remote_retrieve_body($response){return $response['body'];}
function wp_tempnam($name){return tempnam(sys_get_temp_dir(),$name);}
function is_wp_error($value){return false;}
function molavi_domain_sheets($names,$fresh=false){$GLOBALS['reads']++;return $GLOBALS['sheets'];}
function molavi_domain_http($method,$url,$args){
    $GLOBALS['requests'][]=[$method,$url,json_decode($args['body']??'null',true)];
    if ($url==='https://openapi.basalam.com/v1/products/search')
        return ['status'=>200,'body'=>json_encode(['products'=>$GLOBALS['basalam_search']??[]])];
    if (str_starts_with($url,'https://openapi.basalam.com/v1/products/')) {
        $id=(int)basename($url);
        return isset($GLOBALS['basalam_products'][$id])
            ?['status'=>200,'body'=>json_encode($GLOBALS['basalam_products'][$id])]:['status'=>404,'body'=>'{}'];
    }
    return ['status'=>200,'body'=>json_encode(['results'=>[]])];
}
function molavi_domain_http_exact($method,$url,$args){return ['status'=>200,'body'=>$GLOBALS['pages'][$url]??null];}
$root=__DIR__.'/../shop-wp/molavi-shop/runtime-host/';
foreach (['state-host','domain-core','domain-schemas','domain-reference-parser','domain-reference-scheduler',
          'domain-publisher','domain-products','domain-market-basalam','domain-market-prices','domain-market-sources'] as $module) require $root.'molavi-'.$module.'.php';
function check_basalam($condition,string $label): void {if(!$condition)throw new RuntimeException($label);echo 'PASS '.$label."\n";}
putenv('MOLAVI_TAVILY_API_KEY'); // no discovery fallback: fetch returns Basalam only
$GLOBALS['sheets']=[];$GLOBALS['requests']=[];$GLOBALS['pages']=[];

// --- Research cases ---
// تن ماهی گالکسی در زیتون، ۲۴ عددی: the listing "تن ماهی گالکسی 24 عددی"
// omits only the variation word زیتون. Brand + Variation are filled here.
$galaxyRow=['Product Name'=>'تن ماهی گالکسی در زیتون، ۲۴ عددی','Brand'=>'گالکسی','Variation Type'=>'در زیتون','Package Count'=>24,'Volume'=>'','Weight'=>''];
$galaxyIdentity=molavi_domain_market_identity($galaxyRow);
$galaxyProvenance=molavi_domain_market_identity_provenance($galaxyRow);
// عسل تکنفره ۲۰ گرمی: neither Brand nor Variation filled (one of the
// 50/99 no_quotes rows); the listing is a 30-pack, identity pack is 1.
$honeyRow=['Product Name'=>'عسل تکنفره ۲۰ گرمی','Brand'=>'','Variation Type'=>'','Package Count'=>1,'Volume'=>'','Weight'=>''];
$honeyIdentity=molavi_domain_market_identity($honeyRow);
$honeyProvenance=molavi_domain_market_identity_provenance($honeyRow);

// --- Fix #1: Brand/Variation provenance ---
check_basalam($galaxyProvenance['brand_terms']===['گالکسی']&&$galaxyProvenance['variation_terms']===['زیتون'],
    'provenance reads brand and variation from the columns, not the name');
check_basalam($honeyProvenance['brand_terms']===[]&&$honeyProvenance['variation_terms']===[],
    'an empty brand is never guessed and an empty variation stays empty');
$nameDerivedRow=['Product Name'=>'تن ماهی گالکسی در زیتون ۲۴ عددی','Brand'=>'گالکسی','Variation Type'=>'','Package Count'=>24,'Volume'=>'','Weight'=>''];
check_basalam(molavi_domain_market_identity_provenance($nameDerivedRow)['variation_terms']===['زیتون'],
    'a name carrying "در X" labels the variation word when the column is empty');
$productRows=[$galaxyRow,$honeyRow];
check_basalam(molavi_domain_market_identity_provenance_for($galaxyIdentity,$productRows)===$galaxyProvenance,
    'provenance is recovered for a stored identity by terms+sizes');
check_basalam(molavi_domain_market_identity_provenance_for($galaxyIdentity,[$galaxyRow,$galaxyRow])===[],
    'an ambiguous row match falls back to strict (no provenance)');
check_basalam(molavi_domain_market_identity_provenance_for($galaxyIdentity,[$honeyRow])===[],
    'a stored identity with no product row falls back to strict (no provenance)');
// Key stability: the identity carries no provenance fields, so its hash
// (the lookup key) is unchanged by this fix.
check_basalam(!array_intersect(['brand_terms','variation_terms','provenance'],array_keys($galaxyIdentity))
    &&molavi_domain_hash($galaxyIdentity)===molavi_domain_hash(molavi_domain_market_identity($galaxyRow)),
    'the identity shape and its lookup hash are unchanged by provenance');

// --- Fix #2: tolerant matching ---
$galaxyProduct=['id'=>100,'title'=>'تن ماهی گالکسی 24 عددی','description'=>'تعداد در هر بسته: ۲۴ عددی',
    'category'=>['title'=>'تن ماهی'],'primary_price'=>12000000,'price'=>12000000,'inventory'=>5,
    'photo'=>['lg'=>'https://img.example/galaxy.jpg','xs'=>'https://img.example/galaxy-xs.jpg'],
    'status'=>['value'=>2976],'variants'=>null,'vendor'=>['id'=>10,'title'=>'فروشگاه ماهی']];
$galaxyVariantProduct=array_replace($galaxyProduct,['id'=>101,'title'=>'تن ماهی گلکسی 24 عددی']);
$galaxyOilProduct=array_replace($galaxyProduct,['id'=>102,'title'=>'تن ماهی گالکسی در روغن 24 عددی']);
$galaxyMissingCoreProduct=array_replace($galaxyProduct,['id'=>103,'title'=>'تن ماهی 24 عددی']);
$galaxySizedProduct=array_replace($galaxyProduct,['id'=>104,'title'=>'تن ماهی گالکسی 180 گرم 24 عددی']);
$GLOBALS['basalam_products']=[100=>$galaxyProduct,101=>$galaxyVariantProduct,102=>$galaxyOilProduct,
    103=>$galaxyMissingCoreProduct,104=>$galaxySizedProduct];
$galaxyMatch=molavi_domain_basalam_match($galaxyProduct['title'],$galaxyIdentity,'تن ماهی',$galaxyProduct['description'],$galaxyProvenance);
check_basalam($galaxyMatch&&$galaxyMatch['match_path']==='tolerant'&&$galaxyMatch['pack']===24&&$galaxyMatch['pack_mismatch']===false,
    'a listing omitting only the variation word matches tolerantly');
$variantMatch=molavi_domain_basalam_match($galaxyVariantProduct['title'],$galaxyIdentity,'تن ماهی',$galaxyVariantProduct['description'],$galaxyProvenance);
check_basalam($variantMatch&&$variantMatch['match_path']==='tolerant',
    'a one-letter spelling variant of the brand matches tolerantly');
check_basalam(!molavi_domain_basalam_match($galaxyOilProduct['title'],$galaxyIdentity,'تن ماهی',$galaxyOilProduct['description'],$galaxyProvenance),
    'a listing stating a different variation (روغن vs زیتون) is rejected');
check_basalam(!molavi_domain_basalam_match($galaxyMissingCoreProduct['title'],$galaxyIdentity,'تن ماهی',$galaxyMissingCoreProduct['description'],$galaxyProvenance),
    'a listing missing a core term (the brand) is rejected');
check_basalam(!molavi_domain_basalam_match($galaxyProduct['title'],$galaxyIdentity,'تن ماهی',$galaxyProduct['description'],[]),
    'without provenance the missing variation is a missing core term (strict)');
check_basalam(!molavi_domain_basalam_match($galaxySizedProduct['title'],$galaxyIdentity,'تن ماهی',$galaxySizedProduct['description'],$galaxyProvenance),
    'the size rule stays strict even for a tolerant name');
$strictMatch=molavi_domain_basalam_match('تن ماهی گالکسی در زیتون 24 عددی',$galaxyIdentity,'تن ماهی','تعداد در هر بسته: ۲۴ عددی',$galaxyProvenance);
check_basalam($strictMatch&&$strictMatch['match_path']==='strict',
    'an exact title still matches strictly');
// The two-variation guard: missing two variation words is not tolerated.
$twoVariationRow=['Product Name'=>'پاستا فوری آلفردو کاربونارا','Brand'=>'شف هو','Variation Type'=>'آلفردو، کاربونارا','Package Count'=>1,'Volume'=>'','Weight'=>''];
$twoVariationIdentity=molavi_domain_market_identity($twoVariationRow);
$twoVariationProvenance=molavi_domain_market_identity_provenance($twoVariationRow);
check_basalam(!molavi_domain_basalam_match('پاستا فوری شف هو آلفردو',$twoVariationIdentity,'پاستا',null,$twoVariationProvenance),
    'a listing missing two variation words is rejected');
// The tolerant quote carries its path for traceability.
$galaxyQuote=molavi_domain_basalam_quote(100,$galaxyIdentity,$galaxyProvenance);
check_basalam($galaxyQuote&&$galaxyQuote['match_path']==='tolerant'&&$galaxyQuote['pack_count']===24
    &&$galaxyQuote['regular_unit_price']===50000&&$galaxyQuote['regular_price']===1200000,
    'the tolerant quote keeps the pack total and the per-unit price separate');

// --- Fix #3: read past the first 12 rows ---
$junk=array_map(static fn($id)=>['id'=>$id,'name'=>'چای بهاران ارل گری ۵۰۰ گرم','categoryTitle'=>'چای'],range(1000,1012));
$GLOBALS['basalam_search']=array_merge($junk,[['id'=>100,'name'=>$galaxyProduct['title'],'categoryTitle'=>'تن ماهی']]);
$GLOBALS['requests']=[];
$searched=molavi_domain_basalam_search($galaxyIdentity,$galaxyProvenance);
check_basalam(count($searched)===1&&$searched[0]['listing_id']===100,
    'a match at search row 14 is found (the old 12-row window missed it)');
$searchRequest=null;
foreach ($GLOBALS['requests'] as $request) if ($request[1]==='https://openapi.basalam.com/v1/products/search') $searchRequest=$request;
check_basalam($searchRequest&&($searchRequest[2]['rows']??null)===48,
    'the search asks for 48 rows in one call');

// --- Fix #4: per-unit quotes for pack-mismatched listings ---
$honeyProduct=['id'=>200,'title'=>'عسل تکنفره ممتاز 20گرمی 30عددی','description'=>'تعداد در هر بسته: ۳۰ عددی',
    'category'=>['title'=>'عسل'],'primary_price'=>9000000,'price'=>9000000,'inventory'=>10,
    'photo'=>['lg'=>'https://img.example/honey.jpg','xs'=>'https://img.example/honey-xs.jpg'],
    'status'=>['value'=>2976],'variants'=>null,'vendor'=>['id'=>20,'title'=>'فروشگاه عسل']];
$honeySingle=array_replace($honeyProduct,['id'=>201,'title'=>'عسل تکنفره 20گرمی','description'=>'تکی',
    'primary_price'=>300000,'price'=>300000,'vendor'=>['id'=>21,'title'=>'فروشگاه عسل تک']]);
$GLOBALS['basalam_products'][200]=$honeyProduct;$GLOBALS['basalam_products'][201]=$honeySingle;
$honeyQuote=molavi_domain_basalam_quote(200,$honeyIdentity,$honeyProvenance);
check_basalam($honeyQuote&&$honeyQuote['pack_count']===30&&$honeyQuote['pack_mismatch']===true
    &&$honeyQuote['regular_unit_price']===30000&&$honeyQuote['unit_price']===30000
    &&$honeyQuote['regular_price']===900000,
    'a 30-pack listing for a single-unit product yields a per-unit quote, not a dropped listing');
// Exact-pack quotes rank before per-unit ones, even when the per-unit
// listing comes first in the raw results.
$GLOBALS['basalam_search']=[
    ['id'=>200,'name'=>$honeyProduct['title'],'categoryTitle'=>'عسل'],
    ['id'=>201,'name'=>$honeySingle['title'],'categoryTitle'=>'عسل']];
$ranked=molavi_domain_basalam_search($honeyIdentity,$honeyProvenance);
check_basalam(array_column($ranked,'listing_id')===[201,200]&&$ranked[1]['pack_mismatch']===true,
    'an exact-pack quote ranks before a per-unit one');
// Fetch threading: provenance in, tolerant quote out; no provenance, no quote.
$GLOBALS['basalam_search']=[['id'=>100,'name'=>$galaxyProduct['title'],'categoryTitle'=>'تن ماهی']];
check_basalam(count(molavi_domain_market_fetch($galaxyIdentity,null,$galaxyProvenance))===1
    &&molavi_domain_market_fetch($galaxyIdentity,null,$galaxyProvenance)[0]['match_path']==='tolerant',
    'fetch threads provenance to the Basalam search');
check_basalam(molavi_domain_market_fetch($galaxyIdentity,null)===[],
    'fetch without provenance finds nothing for the variation-missing listing');

// --- Rule 5 safety: tolerant quotes are never auto-picked ---
check_basalam(molavi_domain_auto99_rule5_quote_match_path($galaxyQuote,$galaxyIdentity)===null,
    'a tolerant Basalam quote is not Rule-5 identity-matched (owner picks it, never auto-picked)');
check_basalam(molavi_domain_auto99_rule5_quote_match_path($honeyQuote,$honeyIdentity)==='strict',
    'a per-unit quote for a single-unit product IS Rule-5 identity-matched (the stored price is per-unit)');
check_basalam(molavi_domain_auto99_rule5_quote_match_path(
    molavi_domain_basalam_quote(100,$galaxyIdentity,$galaxyProvenance),$galaxyIdentity)===null
    &&molavi_domain_auto99_rule5_quote_match_path(
    molavi_domain_basalam_quote(101,$galaxyIdentity,$galaxyProvenance),$galaxyIdentity)===null,
    'neither the missing-variation nor the spelling-variant quote is Rule-5 identity-matched');
echo "BASALAM OK\n";
