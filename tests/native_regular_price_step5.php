<?php
declare(strict_types=1);
// Regular-price Step 5 harness (2026-12-01): the verified new sources.
// (a) Exa keyless MCP joins the host fan-out — the validator must accept
//     its quotes (provider 'exa' in the allow-list);
// (b) a scraped page keeps verified='scraped' through the validator
//     (stronger than 'snippet': a fetched page, not a snippet);
// (c) the six new shops are discovery targets, not providers — no
//     allow-list change for them, and an unknown provider is still
//     rejected; the existing providers still validate.
// Repo only — never deployed. Run: php tests/native_regular_price_step5.php
define('MOLAVI_STATE_ROOT',sys_get_temp_dir().'/molavi-step5-test-'.bin2hex(random_bytes(5)));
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
function wp_json_encode($value){return json_encode($value,JSON_UNESCAPED_UNICODE);}
function molavi_domain_sheets($names,$fresh=false){$GLOBALS['reads']++;return $GLOBALS['sheets'];}
function molavi_domain_ai_review_cases(...$args){return [['offer_id'=>'pending-offer']];}
function molavi_domain_http($method,$url,$args){return ['status'=>200,'body'=>'{}'];}
function molavi_domain_http_exact($method,$url,$args){return ['status'=>200,'body'=>$GLOBALS['pages'][$url]??null];}
function molavi_domain_reference_source(): string {return 'https://rezvanpakhsh.com/wp-json/wc/store/v1/products';}
$root=__DIR__.'/../shop-wp/molavi-shop/runtime-host/';
foreach (['state-host','domain-core','domain-schemas','domain-reference-parser','domain-reference-matching',
          'domain-publisher','domain-sheet-conflicts','domain-products','domain-product-derivation',
          'domain-extraction','domain-market-basalam','domain-market-prices',
          'domain-market-sources','domain-sale-offers','domain-market-gemini','domain-market-supplement'] as $module) require $root.'molavi-'.$module.'.php';
function check_step5($condition,string $label): void {if(!$condition)throw new RuntimeException($label);echo 'PASS '.$label."\n";}
$tunaIdentity=['terms'=>['تن','ماهی','مکنزی'],'sizes'=>['weight'=>'180 گرم'],'pack_count'=>1];
function step5_quote(string $provider,string $url,int $price,?int $regular=null,string $verified='source',string $title='تن ماهی مکنزی 180 گرم',int $pack=1): array {
    $quote=['title'=>$title,'url'=>$url,'merchant'=>'','price'=>$price,
        'currency'=>'TMN','pack_count'=>$pack,'provider'=>$provider,'verified'=>$verified];
    if ($regular!==null) $quote['regular_price']=$regular;
    return $quote;
}

// --- (a) Exa is an accepted provider --------------------------------------
check_step5(in_array('exa',MOLAVI_MARKET_CANDIDATE_PROVIDERS,true),
    '5a: exa is in the candidate-provider allow-list');
$exa=molavi_domain_market_supplement_validate(
    step5_quote('exa','https://shop.okcs.com/p/1',260130,299000,'snippet'),$tunaIdentity);
check_step5($exa!==null&&($exa['provider']??'')==='exa'
    &&($exa['regular_price']??null)===299000,
    '5a: an Exa quote (okcs pair 260,130 / 299,000) validates and keeps its regular price');
check_step5($exa!==null&&($exa['verified']??'')==='snippet',
    '5a: an Exa snippet quote keeps verified=snippet');

// --- (b) scraped verification survives the validator ----------------------
$scraped=molavi_domain_market_supplement_validate(
    step5_quote('exa','https://bonakstar.com/product/tuna-180-g-khoshtam',4499040,6960000,'scraped',
        'تن ماهی 180 گرم خوش طعم (24 عددی)',24),
    ['terms'=>['تن','ماهی','خوش','طعم'],'sizes'=>['weight'=>'180 گرم'],'pack_count'=>24]);
check_step5($scraped!==null&&($scraped['verified']??'')==='scraped',
    '5b: a scraped bonakstar quote keeps verified=scraped (not collapsed to source)');
check_step5($scraped!==null&&($scraped['regular_price']??null)===6960000,
    '5b: the scraped bonakstar quote keeps its regular price 6,960,000');

// --- (c) unknown providers rejected, existing ones still work --------------
check_step5(molavi_domain_market_supplement_validate(
    step5_quote('notaProvider','https://shop.example/p/1',260130,299000),$tunaIdentity)===null,
    '5c: an unknown provider is still rejected');
check_step5(molavi_domain_market_supplement_validate(
    step5_quote('gemini','https://shop.example/p/1',260130,299000),$tunaIdentity)===null,
    '5c: provider gemini is still routed to the model path, not the supplement validator');
$firecrawl=molavi_domain_market_supplement_validate(
    step5_quote('firecrawl','https://shop.okcs.com/p/1',260130,299000,'snippet'),$tunaIdentity);
check_step5($firecrawl!==null&&($firecrawl['provider']??'')==='firecrawl',
    '5c: a Firecrawl quote still validates (regression)');
$digikala=molavi_domain_market_supplement_validate(
    step5_quote('digikala','https://www.digikala.com/product/dkp-2237235/',304000,320000,'source'),$tunaIdentity);
check_step5($digikala!==null&&($digikala['provider']??'')==='digikala',
    '5c: a Digikala quote still validates (regression)');
foreach (['torob','tavily','emalls','tavily_keyed','serper'] as $provider) {
    check_step5(in_array($provider,MOLAVI_MARKET_CANDIDATE_PROVIDERS,true),
        '5c: '.$provider.' is still in the allow-list (regression)');
}
echo "STEP5 OK\n";
