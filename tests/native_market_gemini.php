<?php
declare(strict_types=1);
define('MOLAVI_STATE_ROOT',sys_get_temp_dir().'/molavi-market-gemini-test-'.bin2hex(random_bytes(5)));
define('MOLAVI_REFERENCE_OWNER_IDS',[7]);
define('MOLAVI_REFERENCE_SERVER_URL','https://bridge.example');
define('MOLAVI_REFERENCE_BRIDGE_TOKEN','synthetic-bridge-token-0123456789');
define('ABSPATH',MOLAVI_STATE_ROOT.'/wp/');
function add_action(...$args){}
function add_filter(...$args){}
function remove_filter(...$args){}
function get_transient($key){return $GLOBALS['cache'][$key]??false;}
function set_transient($key,$value,$ttl){$GLOBALS['cache'][$key]=$value;}
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function add_option($key,$value,...$args){if(isset($GLOBALS['options'][$key]))return false;$GLOBALS['options'][$key]=$value;return true;}
function update_option($key,$value,$autoload=false){$GLOBALS['options'][$key]=$value;}
function delete_option($key){unset($GLOBALS['options'][$key]);return true;}
function wp_http_validate_url($url){return $url;}
function wp_remote_retrieve_response_code($response){return $response['status'];}
function wp_remote_retrieve_body($response){return $response['body'];}
function wp_remote_retrieve_header($response,$header){return $response['headers'][strtolower($header)]??'';}
function wp_tempnam($name){return tempnam(sys_get_temp_dir(),$name);}
function is_wp_error($value){return false;}
function wp_json_encode($value){return json_encode($value);}
function wp_parse_url($url,$component=-1){return parse_url($url,$component);}
function home_url($path=''){return 'https://staging.molavisale.ir'.$path;}
function get_users($args=[]){return [7];}
function wp_safe_remote_post($url,$args){
    $GLOBALS['bridge_calls'][]=[$url,json_decode($args['body']??'null',true)];
    return $GLOBALS['bridge_response'];
}
function media_handle_sideload($image,$post,$title){
    if (!is_file($image['tmp_name'])||$post!==0) throw new RuntimeException('invalid image attachment');
    unlink($image['tmp_name']);return 88;
}
function wp_get_attachment_image_url($id,$size){return 'https://staging.molavisale.ir/wp-content/uploads/photo-'.$id.'-'.$size.'.png';}
function wp_attachment_is_image($id){return $id===88;}
function molavi_domain_sheets($names,$fresh=false){$GLOBALS['reads']++;return $GLOBALS['sheets'];}
function molavi_domain_ai_review_cases(...$args){return [['offer_id'=>'pending-offer']];}
function molavi_domain_http($method,$url,$args){
    $GLOBALS['requests'][]=[$method,$url,json_decode($args['body']??'null',true)];
    if ($url==='https://openapi.basalam.com/v1/products/search')
        return ['status'=>200,'body'=>json_encode(['products'=>$GLOBALS['basalam_search']??[]])];
    if (str_starts_with($url,'https://openapi.basalam.com/v1/products/')) {
        $id=(int)basename($url);
        return isset($GLOBALS['basalam_products'][$id])
            ?['status'=>200,'body'=>json_encode($GLOBALS['basalam_products'][$id])]:['status'=>404,'body'=>'{}'];
    }
    return ['status'=>200,'body'=>json_encode(['results'=>array_map(static fn($url)=>['url'=>$url],array_keys($GLOBALS['pages']))])];
}
function molavi_domain_http_exact($method,$url,$args){return ['status'=>200,'body'=>$GLOBALS['pages'][$url]??'',
    'headers'=>$GLOBALS['page_headers'][$url]??[]];}
$root=__DIR__.'/../shop-wp/molavi-shop/runtime-host/';
foreach (['state-host','domain-core','domain-schemas','domain-reference-parser','domain-reference-scheduler',
          'domain-publisher','domain-products','domain-market-basalam','domain-market-prices','domain-market-sources',
          'domain-ai','domain-market-gemini','domain-market-supplement'] as $module) require $root.'molavi-'.$module.'.php';
function check_gemini($condition,string $label): void {if(!$condition)throw new RuntimeException($label);echo 'PASS '.$label."\n";}
function gemini_page(string $name,string $price='780000',string $currency='IRR',string $availability='InStock',?string $regular=null): string {
    $product=['@type'=>'Product','name'=>$name,'image'=>['contentUrl'=>'https://img.example/tea.png'],'offers'=>['@type'=>'Offer','price'=>$price,'priceCurrency'=>$currency,
        'availability'=>'https://schema.org/'.$availability]];
    if ($regular!==null) $product['offers']['priceSpecification']=['priceType'=>'https://schema.org/StrikethroughPrice','price'=>$regular,'priceCurrency'=>$currency];
    return '<script type="application/ld+json">'.json_encode(['@graph'=>[$product]],JSON_UNESCAPED_UNICODE).'</script>';
}
function gemini_response(array $records,array $uris=[]): array {
    $chunks=array_map(static fn($uri)=>['web'=>['uri'=>$uri,'title'=>'shop page']],$uris);
    return ['candidates'=>[['finishReason'=>'STOP','content'=>['parts'=>[['text'=>json_encode($records,JSON_UNESCAPED_UNICODE)]]],
        'groundingMetadata'=>['groundingChunks'=>$chunks]]]];
}
function gemini_record(array $overrides=[]): array {
    return array_merge(['product_index'=>0,'title'=>'چای ارل گری بهاران ۰٫۵ کیلوگرم',
        'url'=>'https://retailer-one.example/products/tea','merchant'=>'retailer-one.example',
        'price'=>780000,'regular_price'=>null,'currency'=>'IRR','pack_count'=>24],$overrides);
}
function gemini_seed_lookup(string $key,array $identity,string $state='no_match',int $next=0): void {
    molavi_domain_tx('reference',static function(SQLite3 $db)use($key,$identity,$state,$next): void {
        molavi_domain_sql($db,"INSERT INTO market_price_lookups(lookup_key,identity_json,state,next_at,active) VALUES(?,?,?,?,1)
            ON CONFLICT(lookup_key) DO UPDATE SET state=excluded.state,next_at=excluded.next_at,active=1",
            [$key,molavi_domain_json($identity),$state,$next]);
    });
}
function gemini_lookup(string $key): ?array {
    return molavi_domain_read('reference',static fn(SQLite3 $db)=>molavi_domain_row($db,
        'SELECT * FROM market_price_lookups WHERE lookup_key=?',[$key]));
}

$now=time()-5;
foreach (['reference','pipeline'] as $store) {$db=new SQLite3(molavi_state_root().'/'.$store.'.sqlite3');$db->close();}
mkdir(ABSPATH.'wp-admin/includes/',0755,true);
foreach (['file','image','media'] as $stub) touch(ABSPATH.'wp-admin/includes/'.$stub.'.php');
$record=['Product Name'=>'چای بهاران ارل گری ۵۰۰ گرم، ۲۴ عددی','Brand'=>'بهاران','Variation Type'=>'ارل گری','Weight'=>'۵۰۰ گرم'];
$identity=molavi_domain_market_identity($record);
check_gemini(is_array($identity)&&($identity['pack_count']??0)===24,'identity carries the 24-pack count');
$key=molavi_domain_hash($identity);

// Redirect resolution: a grounding-api-redirect token resolves to the real shop page.
$redirect='https://vertexaisearch.cloud.google.com/grounding-api-redirect/TOKEN';
check_gemini(molavi_domain_market_gemini_resolve_url('https://retailer-one.example/products/tea')==='https://retailer-one.example/products/tea',
    'a normal shop URL passes through without a fetch');
$fetch=static fn($url)=>$url===$redirect
    ?['status'=>302,'body'=>'','headers'=>['location'=>'https://retailer-one.example/products/tea']]
    :['status'=>200,'body'=>'','headers'=>[]];
check_gemini(molavi_domain_market_gemini_resolve_url($redirect,$fetch)==='https://retailer-one.example/products/tea',
    'a grounding redirect resolves to the real shop page');
check_gemini(molavi_domain_market_gemini_resolve_url($redirect,static fn($url)=>['status'=>404,'body'=>'','headers'=>[]])===null,
    'an unresolvable redirect yields null');

// Prompt builder: same Tavily-style query, pack note, never-invent rule.
$prompt=molavi_domain_market_gemini_prompt([$identity]);
check_gemini(str_contains($prompt,'قیمت خرید')&&str_contains($prompt,'(pack of 24 units)')
    &&str_contains($prompt,'never guess or invent a price')
    &&str_contains($prompt,'never a google.com or vertexaisearch redirect link'),'grounded prompt names the product, pack, the never-invent rule and the real-URL rule');
$two=molavi_domain_market_gemini_prompt([$identity,$identity]);
check_gemini(substr_count($two,"0. ")===1&&substr_count($two,"1. ")===1,'one numbered line per product in a batch');

// Validation: a good record normalises (IRR /10; Step 3c: no stated regular
// price means NO regular price — the old fallback manufactured regular =
// current, which is an invented price. A below-current regular is likewise
// dropped to null, not fallen back to the current price.)
$grounding=['uris'=>['https://retailer-one.example/products/tea'],'titles'=>['shop page']];
check_gemini(molavi_domain_market_gemini_validate(gemini_record(['url'=>$redirect]),$identity,$grounding)===null,
    'an unresolved redirect URL is never stored');
$parsedRedirect=molavi_domain_market_gemini_parse(gemini_response([gemini_record(['url'=>$redirect])]),[$identity],$fetch);
check_gemini(count($parsedRedirect[0])===1&&$parsedRedirect[0][0]['url']==='https://retailer-one.example/products/tea',
    'parse resolves the redirect before validation');
$quote=molavi_domain_market_gemini_validate(gemini_record(),$identity,$grounding);
check_gemini($quote!==null&&$quote['provider']==='gemini'&&$quote['verified']==='model'
    &&$quote['current_price']===78000&&$quote['regular_price']===null
    &&$quote['regular_unit_price']===null
    &&$quote['unit_price']===3250&&$quote['image_url']===null
    &&$quote['grounding']===$grounding,'a good record validates with rial converted to toman');
// Validation rejects: bad URL, wrong pack, non-positive price, bad currency, wrong terms, wrong size.
check_gemini(molavi_domain_market_gemini_validate(gemini_record(['url'=>'https://staging.molavisale.ir/quote']),$identity,$grounding)===null,'an internal URL is rejected');
check_gemini(molavi_domain_market_gemini_validate(gemini_record(['pack_count'=>12]),$identity,$grounding)===null,'a different pack count is rejected');
check_gemini(molavi_domain_market_gemini_validate(gemini_record(['price'=>0]),$identity,$grounding)===null,'a non-positive price is rejected');
check_gemini(molavi_domain_market_gemini_validate(gemini_record(['currency'=>'USD']),$identity,$grounding)===null,'an unsupported currency is rejected');
check_gemini(molavi_domain_market_gemini_validate(gemini_record(['title'=>'چای دارچین بهاران ۵۰۰ گرم']),$identity,$grounding)===null,'a different variant is rejected');
check_gemini(molavi_domain_market_gemini_validate(gemini_record(['title'=>'چای ارل گری بهاران ۲۵۰ گرم']),$identity,$grounding)===null,'a different size is rejected');
check_gemini(molavi_domain_market_gemini_validate(gemini_record(['price'=>70000,'regular_price'=>60000]),$identity,$grounding)['regular_price']===null,
    'a regular price below the current price is dropped, not fallen back to the current price');
check_gemini(molavi_domain_market_gemini_validate(gemini_record(['price'=>70000,'regular_price'=>90000]),$identity,$grounding)['regular_price']===9000,
    'a genuine regular price is kept (rial converted to toman)');

// Parse: per-index quotes plus grounding citations; malformed responses are null.
$parsed=molavi_domain_market_gemini_parse(gemini_response([gemini_record()],['https://retailer-one.example/products/tea']),[$identity]);
check_gemini(count($parsed)===1&&count($parsed[0])===1&&$parsed[0][0]['url']==='https://retailer-one.example/products/tea'
    &&$parsed[0][0]['grounding']['uris']==['https://retailer-one.example/products/tea'],'parse extracts the quote and its grounding citation');
check_gemini(molavi_domain_market_gemini_parse(['candidates'=>[]],[$identity])===null,'a response without candidates is malformed');
check_gemini(molavi_domain_market_gemini_parse(gemini_response([gemini_record(['product_index'=>9])]),[$identity])===[[]],'an out-of-range product index yields no quote');

// Store Tier 1: the page check returns a JSON-LD quote, so THAT quote is stored, page-verified.
gemini_seed_lookup($key,$identity);
molavi_domain_tx('reference',static function(SQLite3 $db)use($key,$identity,$quote,$now): void {
    molavi_domain_market_gemini_store($db,$key,$identity,[$quote],$now,
        static fn($url,$id)=>molavi_domain_market_from_page(gemini_page('چای ارل گری بهاران ۰٫۵ کیلوگرم'),$url,$id));
});
$row=gemini_lookup($key);
$stored=molavi_domain_decode($row['candidates_json']);
check_gemini($row['state']==='ready'&&count($stored)===1&&$stored[0]['verified']==='page'
    &&$stored[0]['provider']==='gemini'&&$stored[0]['current_price']===78000
    &&$stored[0]['grounding']['uris']==['https://retailer-one.example/products/tea'],
    'Tier 1 stores the page-verified JSON-LD quote, not the model quote');

// Store Tier 2: no parseable JSON-LD on the page, so the model quote is stored with citations.
$key2=molavi_domain_hash(array_merge($identity,['terms'=>array_merge($identity['terms'],['دوم'])]));
gemini_seed_lookup($key2,$identity);
molavi_domain_tx('reference',static function(SQLite3 $db)use($key2,$identity,$quote,$now): void {
    molavi_domain_market_gemini_store($db,$key2,$identity,[$quote],$now,static fn($url,$id)=>null);
});
$row=gemini_lookup($key2);
$stored=molavi_domain_decode($row['candidates_json']);
check_gemini($row['state']==='ready'&&count($stored)===1&&$stored[0]['verified']==='model'
    &&$stored[0]['provider']==='gemini'&&$stored[0]['current_price']===78000,
    'Tier 2 stores the model-verified quote with its citations');

// Store with no quotes: the row stays no_match with the 7-day backoff.
$key3='gemini-no-quotes-test-key';
gemini_seed_lookup($key3,$identity);
molavi_domain_tx('reference',static function(SQLite3 $db)use($key3,$identity,$now): void {
    molavi_domain_market_gemini_store($db,$key3,$identity,[],$now,static fn($url,$id)=>null);
});
$row=gemini_lookup($key3);
check_gemini($row['state']==='no_match'&&(int)$row['next_at']===$now+MOLAVI_MARKET_NO_MATCH_BACKOFF_SECONDS,
    'no quotes leaves the row no_match with the 7-day backoff');

// Run: two no-match rows in one batch, Tier 1 via the real page check, once per Pacific day.
$GLOBALS['pages']=['https://retailer-one.example/products/tea'=>gemini_page('چای ارل گری بهاران ۰٫۵ کیلوگرم')];
$GLOBALS['options']=[];
$calls=0;
$call=static function(string $prompt)use(&$calls,$identity): array {
    $calls++;
    return gemini_response([gemini_record()],['https://retailer-one.example/products/tea']);
};
gemini_seed_lookup($key,$identity,'no_match',$now);
gemini_seed_lookup($key2,$identity,'no_match',$now);
molavi_domain_market_gemini_run($now,$call);
check_gemini($calls===1,'one batch covers the no-match rows');
check_gemini(gemini_lookup($key)['state']==='ready'&&gemini_lookup($key2)['state']==='ready',
    'the run stores Tier 1 quotes for the batch');
molavi_domain_market_gemini_run($now,$call);
check_gemini($calls===1,'the run happens at most once per Pacific day');

// Run stops on quota deferral and retries tomorrow instead of spinning.
$GLOBALS['options']=[];
gemini_seed_lookup($key,$identity,'no_match',$now);
$deferred=static function(string $prompt): array {throw new MolaviExtractQuotaDeferred('deferred');};
molavi_domain_market_gemini_run($now,$deferred);
check_gemini(gemini_lookup($key)['state']==='no_match','a deferred run leaves the row for tomorrow');
molavi_domain_market_gemini_run($now,$call);
check_gemini($calls===1,'a deferred run does not re-run the same Pacific day');

// Tick hook (daily price-check 2026-12-03): the tick NO LONGER calls the
// grounded route — Google refused it 5 times in a row (429) and the
// day-marker burned the whole day on the first failed call. Basalam/
// Tavily find nothing, the tick makes ZERO /pipeline/market-search calls,
// and the supplement run fills the row via the bridge instead. The
// grounded run function itself is still tested directly above.
$GLOBALS['options']=[];
$GLOBALS['bridge_calls']=[];
$GLOBALS['bridge_response']=['status'=>200,'body'=>json_encode(['ok'=>true,'results'=>[['product_index'=>0,
    'quotes'=>[['title'=>'چای ارل گری بهاران ۰٫۵ کیلوگرم','url'=>'https://retailer-one.example/products/tea',
        'merchant'=>'retailer-one.example','price'=>78000,'currency'=>'TMN','provider'=>'torob','pack_count'=>24]],
    'errors'=>[]]]])];
$GLOBALS['sheets']=['Products'=>[array_merge(array_keys($record),['Latest Offer ID','Consumer Price','Product ID']),
    array_merge(array_values($record),['published-offer','','tea-a'])],
    'Offers'=>[array_merge(array_keys($record),['Offer ID']),array_merge(array_values($record),['pending-offer'])]];
$GLOBALS['reads']=0;$GLOBALS['requests']=[];
putenv('MOLAVI_TAVILY_API_KEY');
molavi_domain_market_tick($now);
$row=gemini_lookup($key);
$stored=molavi_domain_decode($row['candidates_json']);
$marketCalls=array_values(array_filter($GLOBALS['bridge_calls'],static fn($call)=>str_ends_with($call[0],'/pipeline/market-search')));
$supplementCalls=array_values(array_filter($GLOBALS['bridge_calls'],static fn($call)=>str_ends_with($call[0],'/pipeline/market-sources')));
check_gemini(count($marketCalls)===0,'the tick never calls the grounded /pipeline/market-search route');
check_gemini($row['state']==='ready'&&count($stored)===1&&$stored[0]['verified']==='page'
    &&$stored[0]['provider']==='torob'&&count($supplementCalls)===1,
    'the tick fills the row through the supplement pass instead');
check_gemini(is_array($supplementCalls[0][1]['identities']??null)
    &&count($supplementCalls[0][1]['identities'])>=1,
    'the tick posts identities to /pipeline/market-sources');
molavi_domain_market_tick($now);
$supplementCalls=array_values(array_filter($GLOBALS['bridge_calls'],static fn($call)=>str_ends_with($call[0],'/pipeline/market-sources')));
check_gemini(count($supplementCalls)===1,'a second tick the same Pacific day does not repeat the supplement pass');

foreach(glob(ABSPATH.'wp-admin/includes/*.php') as $file) unlink($file);
rmdir(ABSPATH.'wp-admin/includes');rmdir(ABSPATH.'wp-admin');rmdir(ABSPATH);
foreach(glob(MOLAVI_STATE_ROOT.'/*') as $file) unlink($file);
rmdir(MOLAVI_STATE_ROOT);
echo "ALL GEMINI MARKET TESTS PASSED\n";
