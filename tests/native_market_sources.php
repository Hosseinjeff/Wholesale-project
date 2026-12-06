<?php
declare(strict_types=1);
define('MOLAVI_STATE_ROOT',sys_get_temp_dir().'/molavi-market-supplement-test-'.bin2hex(random_bytes(5)));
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
    $GLOBALS['bridge_calls'][]=[$url,json_decode($args['body']??'null',true),$args['timeout']??null];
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
function check_supplement($condition,string $label): void {if(!$condition)throw new RuntimeException($label);echo 'PASS '.$label."\n";}
function supplement_page(string $name,string $price='780000',string $currency='IRR',string $availability='InStock',?string $regular=null): string {
    $product=['@type'=>'Product','name'=>$name,'image'=>['contentUrl'=>'https://img.example/tea.png'],'offers'=>['@type'=>'Offer','price'=>$price,'priceCurrency'=>$currency,
        'availability'=>'https://schema.org/'.$availability]];
    if ($regular!==null) $product['offers']['priceSpecification']=['priceType'=>'https://schema.org/StrikethroughPrice','price'=>$regular,'priceCurrency'=>$currency];
    return '<script type="application/ld+json">'.json_encode(['@graph'=>[$product]],JSON_UNESCAPED_UNICODE).'</script>';
}
function supplement_quote(array $overrides=[]): array {
    return array_merge(['title'=>'چای ارل گری بهاران ۰٫۵ کیلوگرم',
        'url'=>'https://torob.com/p/aaa156c2-0b25-409e-84c7-5c9350ed3dd0/x/',
        'merchant'=>'torob.com','provider'=>'torob','pack_count'=>24,
        'price'=>78000,'currency'=>'TMN'], $overrides);
}
function supplement_result(array $identity, array $quotes=[]): array {
    return ['product_index'=>0,'identity'=>$identity,'found'=>!empty($quotes),'quotes'=>$quotes,'errors'=>[]];
}
function supplement_seed_lookup(string $key,array $identity,string $state='no_match',int $next=0): void {
    molavi_domain_tx('reference',static function(SQLite3 $db)use($key,$identity,$state,$next): void {
        molavi_domain_sql($db,"INSERT INTO market_price_lookups(lookup_key,identity_json,state,next_at,active) VALUES(?,?,?,?,1)
            ON CONFLICT(lookup_key) DO UPDATE SET state=excluded.state,next_at=excluded.next_at,active=1",
            [$key,molavi_domain_json($identity),$state,$next]);
    });
}
function supplement_lookup(string $key): ?array {
    return molavi_domain_read('reference',static fn(SQLite3 $db)=>molavi_domain_row($db,
        'SELECT * FROM market_price_lookups WHERE lookup_key=?',[$key]));
}

$now=time()-5;
foreach (['reference','pipeline'] as $store) {$db=new SQLite3(molavi_state_root().'/'.$store.'.sqlite3');$db->close();}
mkdir(ABSPATH.'wp-admin/includes/',0755,true);
foreach (['file','image','media'] as $stub) touch(ABSPATH.'wp-admin/includes/'.$stub.'.php');
$record=['Product Name'=>'چای بهاران ارل گری ۵۰۰ گرم، ۲۴ عددی','Brand'=>'بهاران','Variation Type'=>'ارل گری','Weight'=>'۵۰۰ گرم'];
$identity=molavi_domain_market_identity($record);
check_supplement(is_array($identity)&&($identity['pack_count']??0)===24,'identity carries the 24-pack count');
$key=molavi_domain_hash($identity);

// Call: posts identities to /pipeline/market-sources with a 600s timeout, returns results.
$GLOBALS['bridge_calls']=[];
$GLOBALS['bridge_response']=['status'=>200,'body'=>json_encode(['ok'=>true,'results'=>[supplement_result($identity,[supplement_quote()])]])];
$results=molavi_domain_market_supplement_call([$identity]);
check_supplement(count($results)===1&&$results[0]['quotes'][0]['provider']==='torob'
    &&str_ends_with($GLOBALS['bridge_calls'][0][0],'/pipeline/market-sources')
    &&is_array($GLOBALS['bridge_calls'][0][1]['identities'])
    &&$GLOBALS['bridge_calls'][0][2]===MOLAVI_MARKET_SUPPLEMENT_CALL_TIMEOUT,
    'the call posts identities to /pipeline/market-sources with a 600s timeout');
$GLOBALS['bridge_response']=['status'=>200,'body'=>json_encode(['ok'=>false,'error'=>'market_sources_unavailable'])];
try {molavi_domain_market_supplement_call([$identity]);check_supplement(false,'a failed host call must throw');}
catch (MolaviExtractError $e) {check_supplement(true,'a failed host call throws');}
$GLOBALS['bridge_response']=['status'=>200,'body'=>json_encode(['ok'=>true])];
try {molavi_domain_market_supplement_call([$identity]);check_supplement(false,'a host call without results must throw');}
catch (MolaviExtractError $e) {check_supplement(true,'a host call without results throws');}

// Validation: a good Torob quote validates with provider kept and verified='source'.
// Step 3b: no invented regular price — this quote carries no explicit RRP,
// so regular_price/regular_unit_price stay null (cf. test_market_sources_regular_price);
// the quote's own price is its current_price, not a regular price.
$quote=molavi_domain_market_supplement_validate(supplement_quote(),$identity);
check_supplement($quote!==null&&$quote['provider']==='torob'&&$quote['verified']==='source'
    &&$quote['current_price']===78000&&$quote['regular_price']===null
    &&$quote['regular_unit_price']===null
    &&$quote['unit_price']===3250&&$quote['image_url']===null,
    'a good Torob quote validates with provider kept and verified source');
// A Tavily quote keeps verified='snippet' — the price came from a snippet, not a fetched page.
$tavily=molavi_domain_market_supplement_validate(supplement_quote(['provider'=>'tavily','verified'=>'snippet',
    'url'=>'https://shop.example/tea']),$identity);
check_supplement($tavily!==null&&$tavily['provider']==='tavily'&&$tavily['verified']==='snippet',
    'a Tavily quote keeps verified snippet');
// Validation rejects: gemini/unknown providers, bad URL, wrong pack, non-positive price, wrong terms, wrong size.
check_supplement(molavi_domain_market_supplement_validate(supplement_quote(['provider'=>'gemini']),$identity)===null,'the gemini provider is not a supplement quote');
check_supplement(molavi_domain_market_supplement_validate(supplement_quote(['provider'=>'scraper']),$identity)===null,'an unknown provider is rejected');
check_supplement(molavi_domain_market_supplement_validate(supplement_quote(['url'=>'https://staging.molavisale.ir/quote']),$identity)===null,'an internal URL is rejected');
check_supplement(molavi_domain_market_supplement_validate(supplement_quote(['pack_count'=>12]),$identity)===null,'a different pack count is rejected');
check_supplement(molavi_domain_market_supplement_validate(supplement_quote(['price'=>0]),$identity)===null,'a non-positive price is rejected');
check_supplement(molavi_domain_market_supplement_validate(supplement_quote(['title'=>'چای دارچین بهاران ۵۰۰ گرم']),$identity)===null,'a different variant is rejected');
check_supplement(molavi_domain_market_supplement_validate(supplement_quote(['title'=>'چای ارل گری بهاران ۲۵۰ گرم']),$identity)===null,'a different size is rejected');

// Store: the shared store keeps provider + verified on the Tier 2 fallback…
supplement_seed_lookup($key,$identity);
molavi_domain_tx('reference',static function(SQLite3 $db)use($key,$identity,$quote,$now): void {
    molavi_domain_market_supplement_store($db,$key,$identity,[$quote],$now,static fn($url,$id)=>null);
});
$row=supplement_lookup($key);
$stored=molavi_domain_decode($row['candidates_json']);
check_supplement($row['state']==='ready'&&count($stored)===1&&$stored[0]['verified']==='source'
    &&$stored[0]['provider']==='torob'&&$stored[0]['current_price']===78000,
    'the shared store keeps the Torob provider and source verification on the fallback');
// …and Tier 1 still upgrades to page-verified, keeping the provider.
$key2=molavi_domain_hash(array_merge($identity,['terms'=>array_merge($identity['terms'],['دوم'])]));
supplement_seed_lookup($key2,$identity);
molavi_domain_tx('reference',static function(SQLite3 $db)use($key2,$identity,$quote,$now): void {
    molavi_domain_market_supplement_store($db,$key2,$identity,[$quote],$now,
        static fn($url,$id)=>molavi_domain_market_from_page(supplement_page('چای ارل گری بهاران ۰٫۵ کیلوگرم'),$url,$id));
});
$row=supplement_lookup($key2);
$stored=molavi_domain_decode($row['candidates_json']);
check_supplement($row['state']==='ready'&&count($stored)===1&&$stored[0]['verified']==='page'
    &&$stored[0]['provider']==='torob',
    'Tier 1 upgrades the Torob quote to page-verified and keeps the provider');

// Run: six no-match rows in two batches, then the pass is done for the day.
$GLOBALS['options']=[];
$extras=['یک','دو','سه','چهار','پنج','شش'];
$keys=[];
$identities=[];
foreach ($extras as $extra) {
    $variant=array_merge($identity,['terms'=>array_merge($identity['terms'],[$extra])]);
    $keys[]=molavi_domain_hash($variant);
    $identities[]=$variant;
    supplement_seed_lookup(end($keys),$variant,'no_match',$now);
}
$calls=0;
$call=static function(array $batch)use(&$calls): array {
    $calls++;
    $results=[];
    foreach ($batch as $item) {
        $title=implode(' ',$item['terms']).' ۰٫۵ کیلوگرم';
        $results[]=supplement_result($item,[supplement_quote(['title'=>$title])]);
    }
    return $results;
};
molavi_domain_market_supplement_run($now,$call,static fn($url,$id)=>null);
check_supplement($calls===2,'six rows take two batches of five');
foreach ($keys as $rowKey) check_supplement(supplement_lookup($rowKey)['state']==='ready','the run stores quotes for every row');
check_supplement((string)get_option('molavi_market_supplement_done_day','')===molavi_domain_market_gemini_pacific_day($now),
    'a finished pass marks the day done');
molavi_domain_market_supplement_run($now,$call,static fn($url,$id)=>null);
check_supplement($calls===2,'a finished pass does not run again the same day');

// Run resumes after the cursor: only rows past it are processed.
// Clean slate: earlier sections leave ready rows behind ($key/$key2,
// stored quotes, no regular), and under slice 3 those ready rows join
// the pool — the section must run against exactly the six rows it
// seeds, or the cursor expectation (pool = six no_match rows) is false.
molavi_domain_tx('reference', static function (SQLite3 $db): void {
    molavi_domain_sql($db, 'DELETE FROM market_price_lookups');
});
$GLOBALS['options']=[];
foreach ($keys as $rowKey) supplement_seed_lookup($rowKey,$identities[array_search($rowKey,$keys)],'no_match',$now);
update_option('molavi_market_supplement_cursor',['day'=>molavi_domain_market_gemini_pacific_day($now),'key'=>$keys[2]],false);
$calls=0;
$seen=[];
$call2=static function(array $batch)use(&$calls,&$seen): array {
    $calls++;
    foreach ($batch as $item) $seen[]=molavi_domain_hash($item);
    $results=[];
    foreach ($batch as $item) {
        $title=implode(' ',$item['terms']).' ۰٫۵ کیلوگرم';
        $results[]=supplement_result($item,[supplement_quote(['title'=>$title])]);
    }
    return $results;
};
molavi_domain_market_supplement_run($now,$call2,static fn($url,$id)=>null);
$expected=array_values(array_filter($keys,static fn($k)=>$k>$keys[2]));
sort($expected);
check_supplement($calls===1&&$seen===$expected,'the run resumes after the cursor and skips earlier rows');
$skipped=array_values(array_filter($keys,static fn($k)=>$k<=$keys[2]));
check_supplement(count($skipped)>0&&count($expected)>0
    &&supplement_lookup($skipped[0])['state']==='no_match'&&supplement_lookup($expected[0])['state']==='ready',
    'resumed rows store while skipped rows stay no_match');

// Run stops on a host error and does not mark the day done.
$GLOBALS['options']=[];
supplement_seed_lookup($key,$identity,'no_match',$now);
$broken=static function(array $batch): array {throw new MolaviExtractError('bridge down');};
molavi_domain_market_supplement_run($now,$broken,static fn($url,$id)=>null);
check_supplement(supplement_lookup($key)['state']==='no_match'
    &&(string)get_option('molavi_market_supplement_done_day','')==='',
    'a host error leaves the row for the next tick and does not mark the day done');

// Tick hook: Basalam/Tavily find nothing, then the supplement run fills
// the row via the bridge (the tick no longer calls the grounded route —
// daily price-check 2026-12-03).
// Clean slate: earlier sections leave rows with stored quotes behind,
// and slice 2a's market_run preserves a stored quote on an empty
// re-check instead of wiping it — the tick must start from a genuine
// no-quote row, or market_run flips it ready with the old quote and
// the supplement never fills it (control failure, Dec 7).
molavi_domain_tx('reference', static function (SQLite3 $db): void {
    molavi_domain_sql($db, 'DELETE FROM market_price_lookups');
});
$GLOBALS['options']=[];
$GLOBALS['bridge_calls']=[];
$GLOBALS['bridge_response']=['status'=>200,'body'=>json_encode(['ok'=>true,'results'=>[supplement_result($identity,[supplement_quote()])]])];
$GLOBALS['pages']=['https://torob.com/p/aaa156c2-0b25-409e-84c7-5c9350ed3dd0/x/'=>supplement_page('چای ارل گری بهاران ۰٫۵ کیلوگرم')];
$GLOBALS['sheets']=['Products'=>[array_merge(array_keys($record),['Latest Offer ID','Consumer Price','Product ID']),
    array_merge(array_values($record),['published-offer','','tea-a'])],
    'Offers'=>[array_merge(array_keys($record),['Offer ID']),array_merge(array_values($record),['pending-offer'])]];
$GLOBALS['reads']=0;$GLOBALS['requests']=[];
putenv('MOLAVI_TAVILY_API_KEY');
supplement_seed_lookup($key,$identity,'no_match',$now);
molavi_domain_market_tick($now);
$row=supplement_lookup($key);
$stored=molavi_domain_decode($row['candidates_json']);
$supplementCalls=array_values(array_filter($GLOBALS['bridge_calls'],static fn($call)=>str_ends_with($call[0],'/pipeline/market-sources')));
check_supplement($row['state']==='ready'&&count($stored)===1&&$stored[0]['verified']==='page'
    &&$stored[0]['provider']==='torob'&&count($supplementCalls)===1,
    'the tick runs the supplement search and stores the page-verified quote');
check_supplement(is_array($supplementCalls[0][1]['identities']??null)
    &&count($supplementCalls[0][1]['identities'])>=1,
    'the tick posts identities to /pipeline/market-sources');
molavi_domain_market_tick($now);
$supplementCalls=array_values(array_filter($GLOBALS['bridge_calls'],static fn($call)=>str_ends_with($call[0],'/pipeline/market-sources')));
check_supplement(count($supplementCalls)===1,'a second tick the same day does not repeat the supplement pass');

// ---------- Slice 3: ready re-reads + store checked_at honesty ----------
// Clean slate: earlier sections leave ready rows behind.
molavi_domain_tx('reference', static function (SQLite3 $db): void {
    molavi_domain_sql($db, 'DELETE FROM market_price_lookups');
});
$GLOBALS['options'] = [];

// Store honesty: an empty re-read keeps the old quotes AND the old
// checked_at (the quotes were not re-verified, so Rule 5's 24 h gate
// must still see their true age). Before the fix the store bumped
// checked_at to $now and a stale row looked fresh.
$oldChecked = $now - 90000;
$readyKey = molavi_domain_hash(array_merge($identity, ['terms' => array_merge($identity['terms'], ['قدیمی'])]));
$storedQuote = supplement_quote(['regular_unit_price' => 78000, 'unit_price' => 3250, 'verified' => 'source', 'verified_at' => $oldChecked]);
molavi_domain_tx('reference', static function (SQLite3 $db) use ($readyKey, $identity, $storedQuote, $now, $oldChecked): void {
    molavi_domain_sql($db, "INSERT INTO market_price_lookups(lookup_key,identity_json,state,next_at,checked_at,candidates_json,active) VALUES(?,?,?,?,?,?,1)",
        [$readyKey, molavi_domain_json($identity), 'ready', $now, $oldChecked, molavi_domain_json([$storedQuote])]);
});
molavi_domain_tx('reference', static function (SQLite3 $db) use ($readyKey, $identity, $now): void {
    molavi_domain_market_supplement_store($db, $readyKey, $identity, [], $now, static fn($url, $id) => null);
});
$row = supplement_lookup($readyKey);
check_supplement($row['state'] === 'ready' && (int)($row['checked_at'] ?? 0) === $oldChecked
    && count(molavi_domain_decode($row['candidates_json'] ?? '[]', [])) === 1,
    'slice 3: an empty re-read keeps the old quotes and the old checked_at (no false freshness)');
// Control: a re-read that stores a new quote still refreshes checked_at.
molavi_domain_tx('reference', static function (SQLite3 $db) use ($readyKey, $identity, $quote, $now): void {
    molavi_domain_market_supplement_store($db, $readyKey, $identity, [$quote], $now, static fn($url, $id) => null);
});
$row = supplement_lookup($readyKey);
check_supplement($row['state'] === 'ready' && (int)($row['checked_at'] ?? 0) === $now,
    'slice 3: a re-read that stores a new quote still refreshes checked_at');

// Pool: stale or regular-less ready rows are re-read; a fresh ready row
// that already holds a regular is skipped.
molavi_domain_tx('reference', static function (SQLite3 $db): void {
    molavi_domain_sql($db, 'DELETE FROM market_price_lookups');
});
$GLOBALS['options'] = [];
$poolSpecs = [
    // [extra term, state, checked_at offset, has regular, searched?]
    ['یک', 'ready', 90000, true, true],    // R1 stale + regular -> searched
    ['دو', 'ready', 3600, true, false],    // R2 fresh + regular -> skipped
    ['سه', 'ready', 3600, false, true],    // R3 fresh, no regular -> searched
    ['چهار', 'ready', 90000, false, true], // R4 stale, no regular -> searched
    ['پنج', 'no_match', 0, false, true],   // control no_match -> searched
];
$poolKeys = [];
$poolExpected = [];
foreach ($poolSpecs as [$extra, $state, $age, $hasRegular, $searched]) {
    $variant = array_merge($identity, ['terms' => array_merge($identity['terms'], [$extra])]);
    $key = molavi_domain_hash($variant);
    $poolKeys[$extra] = $key;
    if ($searched) $poolExpected[] = $key;
    $quotes = $state === 'ready'
        ? [supplement_quote($hasRegular ? ['regular_unit_price' => 78000, 'unit_price' => 3250] : [])]
        : [];
    $checkedAt = $state === 'ready' ? $now - $age : $now;
    molavi_domain_tx('reference', static function (SQLite3 $db) use ($key, $variant, $state, $now, $checkedAt, $quotes): void {
        molavi_domain_sql($db, "INSERT INTO market_price_lookups(lookup_key,identity_json,state,next_at,checked_at,candidates_json,active) VALUES(?,?,?,?,?,?,1)",
            [$key, molavi_domain_json($variant), $state, $now, $checkedAt, molavi_domain_json($quotes)]);
    });
}
$seenPool = [];
$poolCall = static function (array $batch) use (&$seenPool): array {
    $results = [];
    foreach ($batch as $item) {
        $seenPool[] = molavi_domain_hash($item);
        $results[] = supplement_result($item, []);
    }
    return $results;
};
molavi_domain_market_supplement_run($now, $poolCall, static fn($url, $id) => null);
sort($seenPool);
sort($poolExpected);
check_supplement($seenPool === $poolExpected,
    'slice 3: the pool re-reads stale and regular-less ready rows and skips a fresh ready row that holds a regular');
check_supplement((string)get_option('molavi_market_supplement_done_day', '') === molavi_domain_market_gemini_pacific_day($now),
    'slice 3: a pass over the extended pool still marks the day done');

foreach(glob(ABSPATH.'wp-admin/includes/*.php') as $file) unlink($file);
rmdir(ABSPATH.'wp-admin/includes');rmdir(ABSPATH.'wp-admin');rmdir(ABSPATH);
foreach(glob(MOLAVI_STATE_ROOT.'/*') as $file) unlink($file);
rmdir(MOLAVI_STATE_ROOT);
echo "ALL SUPPLEMENT MARKET TESTS PASSED\n";
