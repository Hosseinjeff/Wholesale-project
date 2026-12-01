<?php
declare(strict_types=1);
// Regular-price Step 4 harness (2026-12-01): fuzzy matcher as a logged
// fallback + carton-vs-unit basis fixes + empty (ف) markers.
// (a) fuzzy accepts آب جو = آبجو = ماءالشعیر and glued titles;
// (b) the substring guard rejects جو in جوان;
// (c) fuzzy never overrides a pack/size mismatch;
// (d) carton-vs-unit: stated per-unit wins, undeterminable basis fails
//     closed, multiple different counts fail closed;
// (e) empty (ف) parses as absent, not 0;
// (f) a (ف) number never enters a weight/size/count parse.
// Repo only — never deployed. Run: php tests/native_regular_price_step4.php
define('MOLAVI_STATE_ROOT',sys_get_temp_dir().'/molavi-step4-test-'.bin2hex(random_bytes(5)));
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
function check_step4($condition,string $label): void {if(!$condition)throw new RuntimeException($label);echo 'PASS '.$label."\n";}
$now=time();

// One LD+JSON product node; $body is the visible page text (where a shop
// states "قیمت هر عدد"). $regular is an SRP-style pack price on the offer.
function step4_page(string $name,int $price,?int $regular=null,string $body=''): string {
    $offer=['@type'=>'Offer','price'=>$price,'priceCurrency'=>'TMN',
        'availability'=>'https://schema.org/InStock'];
    if ($regular!==null) $offer['priceSpecification']=[
        ['@type'=>'PriceSpecification','priceType'=>'https://schema.org/SRP',
         'price'=>$regular,'priceCurrency'=>'TMN']];
    $node=['@type'=>'Product','name'=>$name,'offers'=>$offer];
    return '<html><head><script type="application/ld+json">'
        .json_encode($node,JSON_UNESCAPED_UNICODE)
        .'</script></head><body>'.$body.'</body></html>';
}
$tunaIdentity=['terms'=>['تن','ماهی','مکنزی'],'sizes'=>['weight'=>'180 گرم'],'pack_count'=>1];
$tunaPackIdentity=array_replace($tunaIdentity,['pack_count'=>24]);

// --- (a) fuzzy accepts spacing / synonym / glued titles ------------------
check_step4(molavi_domain_market_name_match_path(['terms'=>['آب','جو']],'آبجو','')==='fuzzy',
    '4a: آب + جو matches the glued title آبجو via the fuzzy fallback');
check_step4(molavi_domain_market_name_match_path(['terms'=>['ماءالشعیر']],'آب جو','')==='fuzzy',
    '4a: ماءالشعیر matches the split title آب جو (synonym canonicalisation)');
check_step4(molavi_domain_market_name_match_path(['terms'=>['ماءالشعیر']],'آبجو','')==='fuzzy',
    '4a: ماءالشعیر matches the glued title آبجو');
check_step4(molavi_domain_market_name_match_path($tunaIdentity,'تنماهی مکنزی 180 گرم','')==='fuzzy',
    '4a: a glued title (تنماهی) matches via the fuzzy fallback');
check_step4(molavi_domain_market_name_match_path($tunaIdentity,'تن ماهی مکنزی 180 گرم','')==='strict',
    '4a: an exact-token title still matches on the strict path, not fuzzy');
$beerPage=step4_page('آبجو 500 میلی لیتر',50000);
$beerQuote=molavi_domain_market_from_page($beerPage,'https://shop.example/beer',
    ['terms'=>['آب','جو'],'sizes'=>[],'pack_count'=>1]);
check_step4($beerQuote!==null&&($beerQuote['match_path']??'')==='fuzzy'
    &&$beerQuote['unit_price']===50000,
    '4a: from_page accepts a fuzzy title and stamps match_path=fuzzy on the quote');
$grounding=['uris'=>['https://shop.example/tuna'],'titles'=>['تن ماهی مکنزی']];
$geminiFuzzy=molavi_domain_market_gemini_validate(
    ['title'=>'تنماهی مکنزی 180 گرم','url'=>'https://shop.example/tuna','merchant'=>'shop.example',
     'price'=>260130,'currency'=>'TMN','pack_count'=>1,'provider'=>'gemini'],
    $tunaIdentity,$grounding);
check_step4($geminiFuzzy!==null&&($geminiFuzzy['match_path']??'')==='fuzzy',
    '4a: Gemini validation accepts a glued title and stamps match_path=fuzzy');
$ruleFuzzy=molavi_domain_auto99_rule5_classify(
    [['title'=>'تنماهی مکنزی 180 گرم','url'=>'https://shop.example/tuna','merchant'=>'shop.example',
      'pack_count'=>1,'regular_unit_price'=>100000,'unit_price'=>90000]],
    $tunaIdentity,80000.0,1,$now,$now);
check_step4($ruleFuzzy['outcome']==='pick'&&($ruleFuzzy['quote']['match_path']??'')==='fuzzy',
    '4a: Rule 5 picks a fuzzy-matched quote and stamps match_path=fuzzy on the pick');

// --- (b) substring guard: جو in جوان --------------------------------------
check_step4(molavi_domain_market_name_match_path(['terms'=>['جو']],'جوان','')===null,
    '4b: the guard rejects جو inside جوان (substring alone never matches)');
check_step4(molavi_domain_market_name_match_path(['terms'=>['شیر']],'شیرینی','')===null,
    '4b: the guard rejects شیر inside شیرینی');
check_step4(molavi_domain_market_name_match_path(['terms'=>['جو','آب']],'جوان آب','')===null,
    '4b: the guard rejects جو in جوان even when the other term matches');
check_step4(molavi_domain_market_from_page(step4_page('جوان 500 گرم',50000),
    'https://shop.example/sprout',['terms'=>['جو'],'sizes'=>[],'pack_count'=>1])===null,
    '4b: from_page rejects a جوان listing for a جو identity');
check_step4(molavi_domain_market_gemini_title_matches('جوان','shop.example',['terms'=>['جو']])===false,
    '4b: Gemini validation rejects a جوان title for a جو identity');
$ruleGuard=molavi_domain_auto99_rule5_classify(
    [['title'=>'جوان','url'=>'https://shop.example/sprout','merchant'=>'shop.example',
      'pack_count'=>1,'regular_unit_price'=>100000,'unit_price'=>90000]],
    ['terms'=>['جو'],'sizes'=>[],'pack_count'=>1],80000.0,1,$now,$now);
check_step4($ruleGuard['outcome']==='surface'&&$ruleGuard['reason_code']==='no_identity_match',
    '4b: Rule 5 surfaces a جوان quote as no_identity_match for a جو identity');

// --- (c) fuzzy never overrides a pack/size mismatch -----------------------
check_step4(molavi_domain_market_from_page(
    step4_page('تنماهی مکنزی 500 گرم',260130),'https://shop.example/tuna',$tunaIdentity)===null,
    '4c: from_page rejects a fuzzy name with a 500 گرم size against 180 گرم');
check_step4(molavi_domain_market_from_page(
    step4_page('تنماهی مکنزی 180 گرم 12 عددی',260130),'https://shop.example/tuna',$tunaPackIdentity)===null,
    '4c: from_page rejects a fuzzy name with pack 12 against identity pack 24');
check_step4(molavi_domain_market_gemini_title_matches('تنماهی مکنزی 500 گرم','shop.example',$tunaIdentity)===false,
    '4c: Gemini validation rejects a fuzzy name with a size mismatch');
$rulePack=molavi_domain_auto99_rule5_classify(
    [['title'=>'تنماهی مکنزی 180 گرم','url'=>'https://shop.example/tuna','merchant'=>'shop.example',
      'pack_count'=>12,'regular_unit_price'=>100000,'unit_price'=>90000]],
    $tunaPackIdentity,80000.0,24,$now,$now);
check_step4($rulePack['outcome']==='surface'&&$rulePack['reason_code']==='no_identity_match',
    '4c: Rule 5 rejects a fuzzy name with pack 12 against identity pack 24');
$ruleSize=molavi_domain_auto99_rule5_classify(
    [['title'=>'تنماهی مکنزی 500 گرم','url'=>'https://shop.example/tuna','merchant'=>'shop.example',
      'pack_count'=>1,'regular_unit_price'=>100000,'unit_price'=>90000]],
    $tunaIdentity,80000.0,1,$now,$now);
check_step4($ruleSize['outcome']==='surface'&&$ruleSize['reason_code']==='no_identity_match',
    '4c: Rule 5 rejects a fuzzy name with a 500 گرم size against 180 گرم');
// Regression: a strict exact-token pick still stamps strict.
$ruleStrict=molavi_domain_auto99_rule5_classify(
    [['title'=>'تن ماهی مکنزی 180 گرم','url'=>'https://shop.example/tuna','merchant'=>'shop.example',
      'pack_count'=>1,'regular_unit_price'=>100000,'unit_price'=>90000]],
    $tunaIdentity,80000.0,1,$now,$now);
check_step4($ruleStrict['outcome']==='pick'&&($ruleStrict['quote']['match_path']??'')==='strict',
    '4c: a strict exact-token pick stamps match_path=strict');

// --- (d) carton-vs-unit basis ---------------------------------------------
$cartonName='تن ماهی مکنزی 180 گرم باکس 24 عددی';
$confirmed=molavi_domain_market_from_page(
    step4_page($cartonName,5736000,6960000,'<p>قیمت هر عدد: 239,000 تومان</p>'),
    'https://shop.example/tuna',$tunaPackIdentity);
check_step4($confirmed!==null&&$confirmed['unit_price']===239000
    &&($confirmed['price_basis']??'')==='stated_unit'&&$confirmed['current_price']===5736000
    &&($confirmed['regular_unit_price']??0)===290000,
    '4d: a stated per-unit price confirming the pack price is used instead of dividing');
$perUnit=molavi_domain_market_from_page(
    step4_page($cartonName,239000,290000,'<p>قیمت هر عدد: 239,000 تومان</p>'),
    'https://shop.example/tuna',$tunaPackIdentity);
check_step4($perUnit!==null&&$perUnit['unit_price']===239000
    &&($perUnit['price_basis']??'')==='stated_unit'&&$perUnit['current_price']===239000
    &&($perUnit['regular_unit_price']??0)===290000,
    '4d: when the offer price IS the stated per-unit price it is not divided by 24');
check_step4(molavi_domain_market_from_page(
    step4_page($cartonName,5736000,null,'<p>قیمت هر عدد: 100,000 تومان</p>'),
    'https://shop.example/tuna',$tunaPackIdentity)===null,
    '4d: a stated per-unit price matching neither the pack nor the unit price fails closed');
check_step4(molavi_domain_market_from_page(
    step4_page($cartonName,5736000,null,'<p>قیمت هر عدد: 239,000 تومان</p><p>قیمت هر عدد: 200,000 تومان</p>'),
    'https://shop.example/tuna',$tunaPackIdentity)===null,
    '4d: two different stated per-unit prices fail closed');
$divided=molavi_domain_market_from_page(
    step4_page($cartonName,5736000,6960000),'https://shop.example/tuna',$tunaPackIdentity);
check_step4($divided!==null&&$divided['unit_price']===239000
    &&($divided['price_basis']??'')==='pack_divided',
    '4d: with no stated per-unit price the pack price is still divided (no regression)');
check_step4(molavi_domain_title_counts_disagree('رب 800 گرم 24 عددی 12 تایی')===true
    &&molavi_domain_title_count('رب 800 گرم 24 عددی 12 تایی')===null
    &&molavi_domain_title_count('باکس 24 عددی')===24
    &&molavi_domain_title_count('چای 500 گرم 24 تایی',true)===24,
    '4d: two different counts disagree (null) while agreeing repeats still read 24');
// --- (d2) rebase composition: Step 4 disagree detector vs live تیمز pack formats ---
// Live title_count reads `تا` as a count unit and lets a glued carton digit
// through ([^\pL] lookahead), so `48ع20بسته` is one count (48), not two.
// The rebased disagree detector covers `تا` too — but with its own [^\w]
// lookahead, so a glued digit (a word char) never counts there either.
check_step4(molavi_domain_title_count('کاپوچینو تیمز 48ع20بسته')===48
    &&molavi_domain_title_count('کاپوچینو تیمز 20تا12بسته')===20
    &&molavi_domain_title_counts_disagree('کاپوچینو تیمز 48ع20بسته')===false
    &&molavi_domain_title_counts_disagree('کاپوچینو تیمز 20تا12بسته')===false,
    '4d-rebase: live تیمز glued pack+carton formats still read one count (48 / 20)');
check_step4(molavi_domain_title_counts_disagree('کاپوچینو تیمز 20تا 12 عددی')===true
    &&molavi_domain_title_count('کاپوچینو تیمز 20تا 12 عددی')===null,
    '4d-rebase: a spaced Nتا plus a different M عددی disagrees (the تا hole is closed)');
check_step4(molavi_domain_market_from_page(
    step4_page('رب چین چین 800 گرم 24 عددی 12 تایی',290000),
    'https://shop.example/paste',['terms'=>['رب','چین'],'sizes'=>['weight'=>'800 گرم'],'pack_count'=>24])===null,
    '4d: from_page fails closed on a title with two different counts');

// --- (e) empty (ف) parses as absent, not 0 --------------------------------
$emptyTitle='خیارشور چین چین ویژه 670گ (ف) 12ع';
$emptyProduct=['id'=>1,'sku'=>'x','name'=>$emptyTitle,
    'prices'=>['currency_code'=>'IRT','currency_minor_unit'=>0,'price'=>1500000]];
$emptyRow=molavi_domain_reference_row($emptyProduct,1,'2026-12-01');
check_step4($emptyRow[5]===''&&$emptyRow[5]!==0&&$emptyRow[6]===12
    &&!str_contains((string)$emptyRow[1],'ف')
    &&!in_array('ف',molavi_domain_market_terms($emptyTitle),true),
    '4e: an empty (ف) marker parses as NO consumer price (not 0) and leaves no stray ف term');
check_step4(molavi_domain_reference_consumer_price($emptyTitle)==='',
    '4e: the consumer-price reader returns absent for an empty (ف) marker');
$numberedTitle='قندبسته آسایش بزرگ 700گ (138ف) 12ع';
$numberedProduct=['id'=>2,'sku'=>'y','name'=>$numberedTitle,
    'prices'=>['currency_code'=>'IRT','currency_minor_unit'=>0,'price'=>15157500]];
$numberedRow=molavi_domain_reference_row($numberedProduct,1,'2026-12-01');
check_step4($numberedRow[5]===138000&&$numberedRow[6]===12,
    '4e: a numbered (138ف) marker still parses as consumer 138,000 with count 12');
check_step4(!str_contains(molavi_domain_extract_title_identity('خیارشور چین چین (ف) 12ع'),'ف'),
    '4e: the extraction title identity also strips an empty (ف) marker');

// --- (f) a (ف) number never enters a weight/size/count parse ---------------
check_step4(molavi_domain_extract_measurement($numberedTitle,'weight')==='700 گرم',
    '4f: the (138ف) number does not enter the weight parse (700 گرم only)');
check_step4(molavi_domain_extract_measurement($emptyTitle,'weight')==='670 گرم',
    '4f: an empty (ف) marker does not enter the weight parse (670 گرم only)');
check_step4(molavi_domain_measure_key('',$numberedTitle,'weight')==='700',
    '4f: the weight measure key of a (138ف) title is 700, not 138');
check_step4(molavi_domain_match_package(
    ['name'=>'قندبسته 700گ (138ف) 12 عددی','packaging'=>'','package_count'=>''])===12.0,
    '4f: the (138ف) number is not a pack count — the real 12 عددی wins');
check_step4(molavi_domain_review_package_count(
    ['package_count'=>'','packaging'=>'بسته 12 عددی (138ف)'])==12,
    '4f: the review pack count reads 12 عددی, not the (138ف) number');

echo "ALL STEP4 CHECKS PASSED\n";
