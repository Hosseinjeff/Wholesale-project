<?php
declare(strict_types=1);
// Regular-price Step 3 harness (2026-12-01): quote -> regular-price conversion.
// 3a: host regular_price passthrough (supplement validator) + Digikala rrp /
//     snippet-pair extraction is covered by tests/test_market_sources_regular_price.py.
// 3b: Rule 5 refuses regular-less quotes; kept catalog match cures a missing
//     sheet price via the evidence function (بلک ولف).
// 3c: Gemini validator no longer manufactures regular = current.
// Repo only — never deployed. Run: php tests/native_regular_price_step3.php
define('MOLAVI_STATE_ROOT',sys_get_temp_dir().'/molavi-step3-test-'.bin2hex(random_bytes(5)));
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
// Synthetic active catalog snapshot (one load: the evidence helper
// static-caches it, so every case below reads these same rows).
// 22539 بلک ولف: consumer 150,000. 22540: no consumer price (0).
// 22541: consumer 100,000 (at/below the 120,000 sale price).
function molavi_domain_reference_active(): ?array {
    $row = static function (string $id, int $consumer): array {
        $r = array_fill(0, 26, '');
        $r[0] = 'بلک ولف یک لیتری'; $r[2] = $id; $r[16] = $id; $r[23] = $consumer;
        return $r;
    };
    return ['snapshot_id' => '980e3a662eb1d19ff013014dba60b2618df55b90c9bc2d8d5173bac6e8ad2b4e',
        'last_checked_at' => gmdate('c', time() - 3600),
        'rows' => [$row('22539', 150000), $row('22540', 0), $row('22541', 100000)]];
}
$root=__DIR__.'/../shop-wp/molavi-shop/runtime-host/';
foreach (['state-host','domain-core','domain-schemas','domain-reference-parser','domain-reference-scheduler',
          'domain-reference-matching','domain-publisher','domain-sheet-conflicts','domain-products','domain-market-basalam','domain-market-prices',
          'domain-market-sources','domain-sale-offers','domain-market-gemini','domain-market-supplement'] as $module) require $root.'molavi-'.$module.'.php';
function check_step3($condition,string $label): void {if(!$condition)throw new RuntimeException($label);echo 'PASS '.$label."\n";}
$now=time();
foreach (['reference','pipeline'] as $store) {$db=new SQLite3(molavi_state_root().'/'.$store.'.sqlite3');$db->close();}
mkdir(ABSPATH.'wp-admin/includes/',0755,true);
foreach (['file','image','media'] as $stub) touch(ABSPATH.'wp-admin/includes/'.$stub.'.php');

// --- 3c: Gemini validator -----------------------------------------------
$identity=['terms'=>['تن','ماهی','مکنزی'],'sizes'=>['weight'=>'180 گرم'],'pack_count'=>1];
$grounding=['uris'=>['https://shop.example/tuna'],'titles'=>['تن ماهی مکنزی']];
$base=['title'=>'تن ماهی مکنزی 180 گرم','url'=>'https://shop.example/tuna','merchant'=>'shop.example',
    'price'=>260130,'currency'=>'TMN','pack_count'=>1,'provider'=>'gemini'];
$noRegular=molavi_domain_market_gemini_validate($base,$identity,$grounding);
check_step3($noRegular!==null&&$noRegular['regular_price']===null&&$noRegular['regular_unit_price']===null
    &&$noRegular['unit_price']===260130&&$noRegular['current_price']===260130,
    '3c: no stated regular price stays null instead of manufacturing regular = current');
$stated=molavi_domain_market_gemini_validate(array_merge($base,['regular_price'=>299000]),$identity,$grounding);
check_step3($stated!==null&&$stated['regular_price']===299000&&$stated['regular_unit_price']===299000,
    '3c: a stated regular price above the sale price is kept');
$below=molavi_domain_market_gemini_validate(array_merge($base,['regular_price'=>200000]),$identity,$grounding);
check_step3($below!==null&&$below['regular_price']===null&&$below['regular_unit_price']===null,
    '3c: a stated regular price below the sale price is dropped to null, not kept');

// --- 3a: supplement validator passes the host regular through ---------
$hostQuote=['title'=>'تن ماهی مکنزی 180 گرم','url'=>'https://www.digikala.com/product/dkp-123/',
    'merchant'=>'digikala','price'=>6099600,'regular_price'=>7176000,'pack_count'=>1,'provider'=>'digikala'];
$validated=molavi_domain_market_supplement_validate($hostQuote,$identity);
check_step3($validated!==null&&$validated['regular_price']===7176000&&$validated['regular_unit_price']===7176000
    &&$validated['current_price']===6099600,
    '3a: a host-supplied Digikala rrp regular price passes the supplement validator');
$hostNoRegular=['title'=>'تن ماهی مکنزی 180 گرم','url'=>'https://torob.example/p/1',
    'merchant'=>'torob','price'=>247000,'pack_count'=>1,'provider'=>'torob'];
$validatedTorob=molavi_domain_market_supplement_validate($hostNoRegular,$identity);
check_step3($validatedTorob!==null&&$validatedTorob['regular_price']===null&&$validatedTorob['regular_unit_price']===null,
    '3a: a host quote with no regular price keeps null through the supplement validator');
foreach (['tavily_keyed','serper','firecrawl'] as $provider) {
    $keyed=molavi_domain_market_supplement_validate(array_merge($hostNoRegular,
        ['provider'=>$provider,'url'=>'https://'.str_replace('_','-',$provider).'.example/p/1']),$identity);
    check_step3($keyed!==null&&$keyed['provider']===$provider,
        '3a: the keyed-layer provider '.$provider.' is no longer dropped by the supplement validator');
}
$hostBadRegular=molavi_domain_market_supplement_validate(array_merge($hostQuote,['regular_price'=>100000]),$identity);
check_step3($hostBadRegular!==null&&$hostBadRegular['regular_price']===null,
    '3a: a host regular price below the sale price is dropped, not adopted');

// --- 3a: Gemini store keeps the host regular when Tier 1 finds no page -
$key=molavi_domain_hash($identity);
molavi_domain_tx('reference',static function(SQLite3 $db)use($key,$identity): void {
    molavi_domain_sql($db,"INSERT INTO market_price_lookups(lookup_key,identity_json,state,next_at,checked_at,candidates_json)
        VALUES(?,?, 'no_match',0,0,'[]')",[$key,molavi_domain_json($identity)]);
});
$noPage=static fn(string $url, array $id): ?array => null;
molavi_domain_tx('reference',static function(SQLite3 $db)use($key,$identity,$validated,$noPage,$now): void {
    molavi_domain_market_gemini_store($db,$key,$identity,[$validated],$now,$noPage);
});
$stored=molavi_domain_read('reference',static fn(SQLite3 $db)=>molavi_domain_row($db,
    'SELECT state,candidates_json FROM market_price_lookups WHERE lookup_key=?',[$key]));
$storedQuotes=molavi_domain_decode($stored['candidates_json']??null);
check_step3($stored['state']==='ready'&&count($storedQuotes)===1
    &&($storedQuotes[0]['regular_price']??null)===7176000&&($storedQuotes[0]['regular_unit_price']??null)===7176000,
    '3a: the store keeps a host regular price when the Tier 1 page check finds nothing');
// Tier 1 upgrade: the page carries an SRP, so the page quote wins.
$pageQuote=['title'=>'تن ماهی مکنزی 180 گرم','url'=>'https://www.digikala.com/product/dkp-123/','merchant'=>'digikala',
    'provider'=>'digikala','pack_count'=>1,'regular_price'=>7200000,'current_price'=>6100000,
    'regular_unit_price'=>7200000,'unit_price'=>6100000,'source_currency'=>'TMN','image_url'=>null];
$withPage=static fn(string $url, array $id): ?array => $pageQuote;
molavi_domain_tx('reference',static function(SQLite3 $db)use($key,$identity,$validated,$withPage,$now): void {
    molavi_domain_market_gemini_store($db,$key,$identity,[$validated],$now,$withPage);
});
$stored=molavi_domain_read('reference',static fn(SQLite3 $db)=>molavi_domain_row($db,
    'SELECT candidates_json FROM market_price_lookups WHERE lookup_key=?',[$key]));
$storedQuotes=molavi_domain_decode($stored['candidates_json']??null);
check_step3(count($storedQuotes)===1&&($storedQuotes[0]['verified']??'')==='page'
    &&($storedQuotes[0]['regular_price']??null)===7200000,
    '3a: a Tier 1 page check with an SRP upgrades the stored quote to the page regular price');

// --- 3b: Rule 5 never picks a regular-less quote ------------------------
$ruleIdentity=['terms'=>['چای','بهاران'],'sizes'=>['weight'=>'500 گرم'],'pack_count'=>1];
$regularQuote=['title'=>'چای بهاران 500 گرم','url'=>'https://basalam.com/p/1','merchant'=>'باسلام',
    'pack_count'=>1,'regular_unit_price'=>100000,'unit_price'=>90000];
$regularLessQuote=['title'=>'چای بهاران 500 گرم','url'=>'https://shop.example/tea','merchant'=>'shop.example',
    'pack_count'=>1,'unit_price'=>90000];
$salePrice=80000.0;
$decision=molavi_domain_auto99_rule5_classify([$regularLessQuote],$ruleIdentity,$salePrice,1,$now,$now);
check_step3($decision['outcome']==='surface'&&$decision['reason_code']==='no_quotes',
    '3b: a lone regular-less quote surfaces as no_quotes instead of being picked');
$decision=molavi_domain_auto99_rule5_classify([$regularLessQuote,$regularQuote],$ruleIdentity,$salePrice,1,$now,$now);
check_step3($decision['outcome']==='pick'&&$decision['quote']['url']==='https://basalam.com/p/1',
    '3b: with one regular-less and one regular-bearing quote, the pick is the regular-bearing one');
$decision=molavi_domain_auto99_rule5_classify([$regularQuote],$ruleIdentity,$salePrice,1,$now,$now);
check_step3($decision['outcome']==='pick'&&$decision['reason_code']==='single_quote',
    '3b: a lone regular-bearing quote still picks (no regression)');
$thinQuote=array_replace($regularQuote,['regular_unit_price'=>85000]);
$decision=molavi_domain_auto99_rule5_classify([$thinQuote],$ruleIdentity,$salePrice,1,$now,$now);
check_step3($decision['outcome']==='surface'&&$decision['reason_code']==='thin_spread',
    '3b: a regular-bearing quote under the 12% spread floor still surfaces as thin_spread');
$subject=['identity'=>$ruleIdentity,'product_id'=>'tea-1','offer_id'=>'tea-offer','target'=>'product:tea-1',
    'keys'=>['product:tea-1','offer:tea-offer'],'title'=>'چای بهاران 500 گرم','regular_price'=>80000];
try {
    molavi_domain_auto99_rule5_apply($subject,$regularLessQuote,$now,$now);
    throw new RuntimeException('unexpected apply');
} catch (MolaviWorkflowError $e) {
    check_step3($e->getMessage()==='regular_price_unverified'
        &&empty(molavi_domain_market_source_rows()['product:tea-1']),
        '3b: applying a regular-less quote fails loudly before writing any source row');
}
$applied=molavi_domain_auto99_rule5_apply($subject,$regularQuote,$now,$now);
$saved=molavi_domain_market_source_rows()['product:tea-1']??null;
check_step3($saved!==null&&(int)($saved['regular_price']??0)===100000&&empty($saved['failure']),
    '3b: applying a regular-bearing quote stores the tracked source with its regular price');

// --- 3b: بلک ولف — kept catalog match cures the missing sheet price ----
$wolfRecord=['Product ID'=>'_____________________224651','Product Name'=>'بلک ولف یک لیتری،۱۲ عددی',
    'Sale Price'=>120000,'Consumer Price'=>'','Actual Price'=>'','Latest Offer ID'=>'wolf-offer',
    'Reference Match ID'=>'22539','Reference Snapshot ID'=>'980e3a662eb1d19ff013014dba60b2618df55b90c9bc2d8d5173bac6e8ad2b4e',
    'Reference Approval State'=>'owner_approved'];
$wolfOffer=['Offer ID'=>'wolf-offer','Package Count'=>12];
$evidence=molavi_domain_regular_price_evidence($wolfRecord,$wolfOffer,null,$now);
check_step3($evidence['state']==='current'&&$evidence['amount']===150000,
    '3b: بلک ولف — active owner-approved kept match with an empty sheet price reads current 150,000 from the catalog');
$noPriceRecord=array_replace($wolfRecord,['Reference Match ID'=>'22540']);
check_step3(molavi_domain_regular_price_evidence($noPriceRecord,$wolfOffer,null,$now)['state']==='missing',
    '3b: a kept match whose catalog row carries no consumer price stays missing');
$needsReviewRecord=array_replace($wolfRecord,['Reference Approval State'=>'needs_review']);
check_step3(molavi_domain_regular_price_evidence($needsReviewRecord,$wolfOffer,null,$now)['state']==='missing',
    '3b: a needs_review kept match does not cure the missing sheet price');
$atCostRecord=array_replace($wolfRecord,['Reference Match ID'=>'22541']);
check_step3(molavi_domain_regular_price_evidence($atCostRecord,$wolfOffer,null,$now)['state']==='missing',
    '3b: a catalog price at or below the supplier price does not cure the missing sheet price');
$highSaleRecord=array_replace($wolfRecord,['Sale Price'=>200000]);
check_step3(molavi_domain_regular_price_evidence($highSaleRecord,$wolfOffer,null,$now)['state']==='missing',
    '3b: a catalog price below a higher supplier price does not cure the missing sheet price');
// Regression: a sheet price still wins over the catalog amount.
$sheetRecord=array_replace($wolfRecord,['Consumer Price'=>125000]);
$sheetOffer=array_merge($wolfOffer,['Offer ID'=>'wolf-offer','Consumer Price'=>125000,
    'Owner Decision ID'=>'manual','Owner Decision At'=>gmdate('c',$now)]);
$sheetEvidence=molavi_domain_regular_price_evidence($sheetRecord,$sheetOffer,null,$now);
check_step3($sheetEvidence['state']==='current'&&$sheetEvidence['amount']===125000,
    '3b: a present sheet price is still the evidence amount, not the catalog price');

foreach(glob(ABSPATH.'wp-admin/includes/*.php') as $file) unlink($file);
rmdir(ABSPATH.'wp-admin/includes');rmdir(ABSPATH.'wp-admin');rmdir(ABSPATH);
foreach(glob(MOLAVI_STATE_ROOT.'/*') as $file) unlink($file);
rmdir(MOLAVI_STATE_ROOT);
echo "ALL STEP3 CHECKS PASSED\n";
