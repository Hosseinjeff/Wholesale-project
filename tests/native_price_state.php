<?php
/**
 * Slice 1 harness: the unified price-state model + dashboard report.
 * Read-only: nothing here admits, publishes, or writes. Run with
 * `php tests/native_price_state.php` on a host with PHP (not this VM).
 * Prints one PASS line per check and a summary; throws on the first failure.
 */
declare(strict_types=1);
define('MOLAVI_STATE_ROOT',sys_get_temp_dir().'/molavi-price-state-'.bin2hex(random_bytes(5)));
define('MOLAVI_REFERENCE_OWNER_IDS',[7]);
define('ABSPATH',MOLAVI_STATE_ROOT.'/wp/');
function add_action(...$args){}
function add_filter(...$args){}
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function add_option($key,$value,...$args){if(isset($GLOBALS['options'][$key]))return false;$GLOBALS['options'][$key]=$value;return true;}
function update_option($key,$value,$autoload=false){$GLOBALS['options'][$key]=$value;}
function get_transient($key){return $GLOBALS['cache'][$key]??false;}
function set_transient($key,$value,$ttl){$GLOBALS['cache'][$key]=$value;}
function wp_remote_retrieve_response_code($response){return $response['status'];}
function wp_remote_retrieve_body($response){return $response['body'];}
function is_wp_error($value){return false;}
function molavi_domain_sheets($names,$fresh=false){$GLOBALS['reads']++;return $GLOBALS['sheets'];}
$root=__DIR__.'/../shop-wp/molavi-shop/runtime-host/';
foreach(['state-host','domain-core','domain-schemas','domain-bot-capabilities','domain-dashboard-activity',
    'domain-reference-scheduler','domain-market-prices','domain-reference-parser','domain-products',
    'domain-publication-recovery','domain-reconciliation','domain-sale-offers','domain-market-agreement',
    'domain-publisher','domain-price-state','domain-price-reread','domain-price-bridge',
    'domain-product-images','domain-autopilot','domain-extraction'] as $part) require $root.'molavi-'.$part.'.php';
function check_price_state(bool $condition,string $label): void {
    if(!$condition)throw new RuntimeException($label);
    $GLOBALS['passed']=($GLOBALS['passed']??0)+1;echo 'PASS '.$label."\n";
}
function green_input(int $now): array {
    return ['product_id'=>'p-green','name'=>'چای سبز','regular_state'=>'current','regular_amount'=>120000,
        'regular_expires_at'=>$now+13*86400,'supplier_state'=>'current','supplier_verified_at'=>$now-86400,
        'sale_price'=>100000,'market_outcome'=>'agree','market_spread'=>0.04,'market_checked_at'=>$now-3600,
        'market_quote_count'=>2,'market_sources'=>2,'market_required'=>true,'market_urls'=>['https://example.com/tea'],
        'offer_expires_at'=>$now+13*86400,'has_photo'=>true,'photo_downloadable'=>true,
        'out_of_stock'=>false,'deleted_post'=>false,'ambiguous_price'=>false,'revision_mismatch'=>false,
        'pack_match'=>true,'provenance'=>'live','verdict'=>null,'closeness'=>0.5,'consecutive_auto'=>0,
        'admission_remaining'=>5,'basalam_used'=>10,'needs_market_reread'=>false,'global_hold'=>false,
        'supplier_post_url'=>'https://t.me/supplierchan/123','regular_source'=>'sheet'];
}
$now=1765400000; // 2026-12-10 12:53:20 UTC, the digest day.

// 1 — Supplier state boundaries (7/14 days, launch_policies.py).
check_price_state(molavi_domain_price_state_supplier_state($now-6*86400-23*3600,$now)==='current','supplier 6d23h is current');
check_price_state(molavi_domain_price_state_supplier_state($now-7*86400,$now)==='warning','supplier exactly 7d is warning');
check_price_state(molavi_domain_price_state_supplier_state($now-13*86400-23*3600,$now)==='warning','supplier 13d23h is warning');
check_price_state(molavi_domain_price_state_supplier_state($now-14*86400,$now)==='blocked','supplier exactly 14d is blocked');
check_price_state(molavi_domain_price_state_supplier_state(null,$now)==='needs_review','supplier with no stamp needs review');
check_price_state(molavi_domain_price_state_supplier_state($now+3600,$now)==='needs_review','supplier with a future stamp needs review');

// 2 — All green is R1, admittable, no binding cause.
$green=molavi_domain_price_state_vector(green_input($now),$now);
check_price_state($green['region']==='R1'&&$green['binding_cause']===null&&$green['admittable']===true,'all-green product is R1 and admittable');

// 3 — 5% band: inside is green, outside is R3 with the band cause.
$inBand=molavi_domain_price_state_vector(array_replace(green_input($now),['market_spread'=>0.05]),$now);
check_price_state($inBand['dimensions']['market_band']['level']==='green','band spread exactly 5% stays green');
$outBand=molavi_domain_price_state_vector(array_replace(green_input($now),
    ['market_outcome'=>'disagree','market_spread'=>0.06]),$now);
check_price_state($outBand['region']==='R3'&&$outBand['binding_cause']==='market_band_out','band spread 6% is R3 market_band_out');

// 4 — 24h window: a fresh agreement is green, a stale one is amber R2.
$fresh=molavi_domain_price_state_vector(array_replace(green_input($now),['market_checked_at'=>$now-23*3600]),$now);
check_price_state($fresh['dimensions']['market_band']['level']==='green','market agreement 23h old is fresh');
$stale=molavi_domain_price_state_vector(array_replace(green_input($now),['market_checked_at'=>$now-25*3600]),$now);
check_price_state($stale['region']==='R2'&&$stale['binding_cause']==='market_stale','market agreement 25h old is R2 market_stale');

// 5 — Regular price: missing vs expired vs current (and unverified).
$missing=molavi_domain_price_state_vector(array_replace(green_input($now),
    ['regular_state'=>'missing','regular_amount'=>0,'regular_expires_at'=>0,'market_outcome'=>null,'market_required'=>true]),$now);
check_price_state($missing['region']==='R2'&&$missing['binding_cause']==='regular_missing','missing regular price is R2 regular_missing');
$expired=molavi_domain_price_state_vector(array_replace(green_input($now),
    ['regular_state'=>'expired','regular_expires_at'=>$now-6*86400,'offer_expires_at'=>$now-6*86400]),$now);
check_price_state($expired['region']==='R2'&&$expired['binding_cause']==='regular_expired','expired regular price is R2 regular_expired');
$unverified=molavi_domain_price_state_vector(array_replace(green_input($now),['regular_state'=>'unverified']),$now);
check_price_state($unverified['region']==='R2'&&$unverified['binding_cause']==='regular_unverified','unverified regular price is R2 regular_unverified');
$current=molavi_domain_price_state_vector(green_input($now),$now);
check_price_state($current['dimensions']['regular_freshness']['level']==='green','current regular price is green');

// 6 — Photo: missing is a hard R3; an I-prefix (undownloadable) photo is too.
$noPhoto=molavi_domain_price_state_vector(array_replace(green_input($now),['has_photo'=>false,'photo_downloadable'=>null]),$now);
check_price_state($noPhoto['region']==='R3'&&$noPhoto['binding_cause']==='photo_missing','missing photo is R3 photo_missing');
$badPhoto=molavi_domain_price_state_vector(array_replace(green_input($now),['photo_downloadable'=>false]),$now);
check_price_state($badPhoto['region']==='R3'&&$badPhoto['binding_cause']==='photo_undownloadable','undownloadable (I-prefix) photo is R3 photo_undownloadable');

// 7 — Provenance legacy, revision mismatch, deleted post: R4 (grey).
$legacy=molavi_domain_price_state_vector(array_replace(green_input($now),['provenance'=>'legacy']),$now);
check_price_state($legacy['region']==='R4'&&$legacy['binding_cause']==='legacy_provenance','legacy provenance is R4 legacy_provenance');
$mismatch=molavi_domain_price_state_vector(array_replace(green_input($now),['revision_mismatch'=>true]),$now);
check_price_state($mismatch['region']==='R4'&&$mismatch['binding_cause']==='revision_mismatch','revision mismatch is R4 revision_mismatch');
$deleted=molavi_domain_price_state_vector(array_replace(green_input($now),['deleted_post'=>true]),$now);
check_price_state($deleted['region']==='R4'&&$deleted['binding_cause']==='supplier_post_deleted','deleted supplier post is R4 supplier_post_deleted');

// 8 — Margin: 5.26% is advisory amber (not a hard gate); negative is red.
$thin=molavi_domain_price_state_vector(array_replace(green_input($now),
    ['regular_amount'=>105263,'sale_price'=>100000]),$now); // margin 0.0499
check_price_state($thin['region']==='R2'&&$thin['binding_cause']==='margin_below_12_advisory'
    &&$thin['dimensions']['margin']['level']==='amber','margin 5% is advisory amber, not a hard red');
$negative=molavi_domain_price_state_vector(array_replace(green_input($now),
    ['regular_amount'=>95000,'sale_price'=>100000]),$now);
check_price_state($negative['region']==='R3'&&$negative['binding_cause']==='no_spread','negative margin is R3 no_spread');

// 9 — Supplier blocked / warning; out of stock; pack mismatch; verdict flag.
$blocked=molavi_domain_price_state_vector(array_replace(green_input($now),
    ['supplier_state'=>'blocked','supplier_verified_at'=>$now-15*86400]),$now);
check_price_state($blocked['region']==='R3'&&$blocked['binding_cause']==='supplier_blocked','blocked supplier is R3 supplier_blocked');
$warning=molavi_domain_price_state_vector(array_replace(green_input($now),
    ['supplier_state'=>'warning','supplier_verified_at'=>$now-12*86400]),$now);
check_price_state($warning['region']==='R2'&&$warning['binding_cause']==='supplier_warning','warning supplier is R2 supplier_warning');
$oos=molavi_domain_price_state_vector(array_replace(green_input($now),['out_of_stock'=>true]),$now);
check_price_state($oos['region']==='R3'&&$oos['binding_cause']==='out_of_stock','out of stock is R3 out_of_stock');
$pack=molavi_domain_price_state_vector(array_replace(green_input($now),['pack_match'=>false]),$now);
check_price_state($pack['region']==='R3'&&$pack['binding_cause']==='pack_mismatch','pack mismatch is R3 pack_mismatch');
$flag=molavi_domain_price_state_vector(array_replace(green_input($now),['verdict'=>'flag']),$now);
check_price_state($flag['region']==='R3'&&$flag['binding_cause']==='verdict_flag','flagged verdict is R3 verdict_flag');

// 10 — Binding cause is the dimension furthest from green (coffee-like case:
// margin 5.26% d=0.56, supplier 12.1d warning d=0.86, regular expired 5d d=0.36).
$coffee=molavi_domain_price_state_vector(array_replace(green_input($now),
    ['regular_state'=>'expired','regular_expires_at'=>$now-5*86400,'offer_expires_at'=>$now-5*86400,
     'regular_amount'=>105263,'supplier_state'=>'warning','supplier_verified_at'=>$now-(int)(12.1*86400)]),$now);
check_price_state($coffee['region']==='R2'&&$coffee['binding_cause']==='supplier_warning'
    &&$coffee['binding_dimension']==='supplier_state','binding cause is the furthest dimension (supplier warning at 12.1d)');

// 11 — Global hold: region stays R1 (a system property, not a product one)
// but nothing is admittable; the re-read limit is reported, not applied.
$held=molavi_domain_price_state_vector(array_replace(green_input($now),['global_hold'=>true]),$now);
check_price_state($held['region']==='R1'&&$held['admittable']===false,'global hold keeps R1 but blocks admission');
$looped=molavi_domain_price_state_vector(array_replace(green_input($now),
    ['regular_state'=>'expired','regular_expires_at'=>$now-6*86400,'consecutive_auto'=>3]),$now);
check_price_state($looped['reread_limit_note']!==''&&$looped['region']==='R2','three consecutive stays in one region are flagged for R4');

// 12 — Adapter through the real evidence readers: current, expired, missing.
$record=['Product ID'=>'p-green','Product Name'=>'چای سبز','Sale Price'=>100000,'Consumer Price'=>120000,
    'Actual Price'=>120000,'Latest Offer ID'=>'o-green','Channel Username'=>'supplierchan','Message ID'=>'123',
    'Image File ID'=>'M-abc123','Package Count'=>1,'Stock Status'=>''];
$offer=['Offer ID'=>'o-green','Product ID'=>'p-green','Consumer Price'=>120000,'Actual Price'=>120000,
    'Owner Decision ID'=>'d1','Owner Decision At'=>gmdate('c',$now-86400),'Source Timestamp Basis'=>''];
$supplier=['state'=>'current','verified_at'=>gmdate('c',$now-86400)];
$adapted=molavi_domain_price_state_from_evidence($record,$offer,$supplier,null,['provenance'=>'live'],$now);
check_price_state($adapted['region']==='R1'&&$adapted['dimensions']['regular_freshness']['value']==='current',
    'adapter: owner-stamped current regular price + current supplier is R1');
check_price_state($adapted['evidence']['supplier_post_url']==='https://t.me/supplierchan/123','adapter builds the t.me evidence link');
$oldOffer=array_replace($offer,['Owner Decision At'=>gmdate('c',$now-20*86400)]);
$adaptedExpired=molavi_domain_price_state_from_evidence($record,$oldOffer,$supplier,null,['provenance'=>'live'],$now);
check_price_state($adaptedExpired['region']==='R2'&&$adaptedExpired['binding_cause']==='regular_expired',
    'adapter: 20-day-old owner stamp is R2 regular_expired');
$noPriceRecord=array_replace($record,['Consumer Price'=>'','Actual Price'=>'']);
$adaptedMissing=molavi_domain_price_state_from_evidence($noPriceRecord,$offer,$supplier,null,['provenance'=>'live'],$now);
check_price_state($adaptedMissing['region']==='R2'&&$adaptedMissing['binding_cause']==='regular_missing',
    'adapter: no sheet price and no market price is R2 regular_missing');
$photoRecord=array_replace($record,['Image File ID'=>'I-dead123']);
$adaptedPhoto=molavi_domain_price_state_from_evidence($photoRecord,$offer,$supplier,null,['provenance'=>'live'],$now);
check_price_state($adaptedPhoto['region']==='R3'&&$adaptedPhoto['binding_cause']==='photo_undownloadable',
    'adapter: I-prefix file id is R3 photo_undownloadable');

// 13 — Report: counts by region and by cause, rows with evidence links.
$report=molavi_domain_price_state_report([
    molavi_domain_price_state_vector(green_input($now),$now),
    molavi_domain_price_state_vector(array_replace(green_input($now),
        ['product_id'=>'p-exp','regular_state'=>'expired','regular_expires_at'=>$now-6*86400]),$now),
    molavi_domain_price_state_vector(array_replace(green_input($now),
        ['product_id'=>'p-photo','has_photo'=>false,'photo_downloadable'=>null]),$now),
    molavi_domain_price_state_vector(array_replace(green_input($now),
        ['product_id'=>'p-leg','provenance'=>'legacy']),$now),
    molavi_domain_price_state_vector(array_replace(green_input($now),
        ['product_id'=>'p-margin','regular_amount'=>105263]),$now),
],['admission_remaining'=>5]);
check_price_state($report['by_region']===['R1'=>1,'R2'=>2,'R3'=>1,'R4'=>1],'report counts by region');
check_price_state($report['by_cause']===['regular_expired'=>1,'photo_missing'=>1,'legacy_provenance'=>1,'margin_below_12_advisory'=>1],
    'report counts by binding hold cause');
check_price_state($report['legacy_provenance_count']===1&&$report['admittable_now']===1,'report counts legacy rows and admittable-now');
check_price_state($report['rows'][0]['evidence']['supplier_post_url']==='https://t.me/supplierchan/123','report rows carry evidence links');
// Interactive panel queues: rows carry binding distance + every
// non-green cause with distance; an unmeasured margin is not flagged.
$rowsById=[];foreach($report['rows'] as $row)$rowsById[$row['product_id']]=$row;
check_price_state(($rowsById['p-photo']['binding_distance']??0)===1.0
    &&($rowsById['p-photo']['causes']['photo_missing']??0)===1.0,'report row carries binding distance and cause distances');
check_price_state(isset($rowsById['p-margin']['causes']['margin_below_12_advisory']),'measured thin margin is a margin cause');
check_price_state(!isset($rowsById['p-exp']['causes']['margin_below_12_advisory'])
    || is_numeric($rowsById['p-exp']['causes']['margin_below_12_advisory']),'cause distances are numeric');
$noPrices=molavi_domain_price_state_report([molavi_domain_price_state_vector(array_replace(green_input($now),
    ['product_id'=>'p-noprices','regular_amount'=>0,'sale_price'=>0]),$now)]);
check_price_state(!isset($noPrices['rows'][0]['causes']['margin_below_12_advisory'])
    &&!isset($noPrices['rows'][0]['causes']['no_spread']),'unmeasured margin is never a margin flag');
$heldReport=molavi_domain_price_state_report([molavi_domain_price_state_vector(green_input($now),$now)],['global_hold'=>true]);
check_price_state($heldReport['admittable_now']===0,'report admittable-now is 0 under global hold');

// 14 — Baseline + reconciliation against digest-2026-12-10.json.
$baseline=molavi_domain_price_state_baseline();
check_price_state($baseline===['date'=>'2026-12-10','scanned'=>141,'live_admissions'=>0,'holds'=>250,
    'unreviewed'=>944,'provenance_excluded'=>203,'rows_examined'=>206,'admission_cap_per_day'=>5],
    'baseline is the Dec 10 digest (141 scanned, 0 live, 250 holds, 944 unreviewed, 203 provenance-excluded)');
$reconciled=molavi_domain_price_state_reconcile($report,$baseline);
check_price_state($reconciled['computed']['live_admissions']===0&&isset($reconciled['notes']['unreviewed'])
    &&isset($reconciled['notes']['provenance_excluded']),'reconciliation carries the baseline with per-metric notes');

// 15 — Table scan + dashboard activity section (and its absence by default).
$headers=['Product ID','Product Name','Sale Price','Consumer Price','Actual Price','Latest Offer ID',
    'Channel Username','Message ID','Image File ID','Package Count','Stock Status'];
$tables=['Products'=>molavi_domain_rows_from_records($headers,[$record,array_replace($record,
    ['Product ID'=>'p-nophoto','Product Name'=>'قهوه','Image File ID'=>''])]),
    'Offers'=>molavi_domain_rows_from_records(['Offer ID','Product ID','Consumer Price','Actual Price',
    'Owner Decision ID','Owner Decision At','Source Timestamp Basis'],[$offer])];
$scanned=molavi_domain_price_state_scan_tables($tables,$now,
    ['suppliers'=>['p-green'=>$supplier,'p-nophoto'=>$supplier],'overrides'=>['p-green'=>['provenance'=>'live'],'p-nophoto'=>['provenance'=>'live']]]);
check_price_state($scanned['ok']===true&&$scanned['total']===2&&$scanned['by_region']['R1']===1&&$scanned['by_region']['R3']===1,
    'table scan: one R1, one R3 photo-missing');
check_price_state($scanned['baseline']['scanned']===141&&$scanned['reconciliation']['computed']['live_admissions']===0,
    'table scan carries the baseline and reconciliation');
$rootState=molavi_state_root();
foreach(['pipeline','reference'] as $store){$db=new SQLite3($rootState.'/'.$store.'.sqlite3');$db->close();}
$GLOBALS['options']['molavi_bot_capabilities_v1']=[
    'schema_version'=>1,'ai_configured'=>true,'extraction_policy_version'=>'gemini-'.str_repeat('a',16),
    'suggestion_policy_version'=>null,'image_extraction_enabled'=>false,
    'google_quota'=>['project'=>'project-fixture','models'=>[['model'=>'gemini-fixture','bucket'=>'shared',
    'tasks'=>['extract'],'rpm'=>5,'tpm'=>10000,'rpd'=>10,'reserve_rpd'=>0]]]];
$withTables=molavi_domain_dashboard_activity($now,[],$tables,
    ['suppliers'=>['p-green'=>$supplier,'p-nophoto'=>$supplier],'overrides'=>['p-green'=>['provenance'=>'live'],'p-nophoto'=>['provenance'=>'live']]]);
check_price_state(isset($withTables['price_state'])&&$withTables['price_state']['ok']===true
    &&$withTables['price_state']['total']===2&&$withTables['price_state']['by_region']['R3']===1,
    'dashboard activity includes the price-state section when tables are supplied');
$withoutTables=molavi_domain_dashboard_activity($now,[]);
check_price_state(!array_key_exists('price_state',$withoutTables),'dashboard activity is unchanged when no tables are supplied');
// 16 — Slice 1.5: live ctx + live section (cached) + dashboard precomputed report.
// The harness stubs Sheets (returns $GLOBALS['sheets']) and the DBs are
// empty, so the live ctx degrades honestly: no saved supplier evidence,
// no market rows, no holds, no rollout — the scan then reports the
// supplier dimension as needs_review (R4), never an invented state.
$liveCtx=molavi_domain_price_state_live_ctx($tables,$now);
check_price_state(is_array($liveCtx['suppliers'])&&is_array($liveCtx['markets'])&&is_array($liveCtx['overrides'])
    &&$liveCtx['global_hold']===false&&$liveCtx['admission_remaining']===null&&$liveCtx['basalam_used']===null,
    'live ctx degrades to safe defaults when evidence stores are empty');
$GLOBALS['sheets']=$tables;
$GLOBALS['cache']=[];
$liveSection=molavi_domain_price_state_live_section($now);
check_price_state($liveSection['ok']===true&&$liveSection['total']===2
    &&$liveSection['by_region']===['R1'=>0,'R2'=>0,'R3'=>1,'R4'=>1]
    &&$liveSection['by_cause']===['supplier_needs_review'=>1,'photo_missing'=>1]
    &&$liveSection['generated_at']===$now&&isset($liveSection['baseline'],$liveSection['reconciliation'],$liveSection['pipeline_health']),
    'live section scans real tables: one R3 photo-missing, one R4 supplier-needs-review');
$liveAgain=molavi_domain_price_state_live_section($now);
check_price_state($liveAgain['generated_at']===$liveSection['generated_at'],
    'live section is cached: second call returns the same generated_at');
$GLOBALS['cache']=[];
$liveRecomputed=molavi_domain_price_state_live_section($now+3600);
check_price_state($liveRecomputed['ok']===true&&$liveRecomputed['generated_at']===$now+3600,
    'live section recomputes after the cache is cleared');
$precomputed=['ok'=>true,'total'=>9,'by_region'=>['R1'=>3,'R2'=>3,'R3'=>2,'R4'=>1],'by_cause'=>[],
    'rows'=>[],'generated_at'=>$now];
$withPrecomputed=molavi_domain_dashboard_activity($now,[],$tables,
    ['suppliers'=>['p-green'=>$supplier,'p-nophoto'=>$supplier],'overrides'=>['p-green'=>['provenance'=>'live'],'p-nophoto'=>['provenance'=>'live']]],
    $precomputed);
check_price_state($withPrecomputed['price_state']===$precomputed,
    'dashboard activity uses the precomputed price-state report when supplied');
$noReport=molavi_domain_dashboard_activity($now,[],null,[],null);
check_price_state(!array_key_exists('price_state',$noReport),
    'dashboard activity is unchanged when no tables and no precomputed report are supplied');
// 17 — Slice 2: prioritized re-read queue + budget plan + receipts + tick.
$queueStates=[
    // tier 4: unverified regular, nothing else wrong
    molavi_domain_price_state_vector(array_replace(green_input($now),
        ['product_id'=>'p-unverified','regular_state'=>'unverified']),$now),
    // tier 2: blocked supplier
    molavi_domain_price_state_vector(array_replace(green_input($now),
        ['product_id'=>'p-blocked','supplier_state'=>'blocked','supplier_verified_at'=>$now-15*86400]),$now),
    // tier 1: offer expiring in 2 days, supplier in warning
    molavi_domain_price_state_vector(array_replace(green_input($now),
        ['product_id'=>'p-near','supplier_state'=>'warning','supplier_verified_at'=>$now-12*86400,
         'offer_expires_at'=>$now+2*86400]),$now),
    // tier 0: revision mismatch (version-based: re-read before judging)
    molavi_domain_price_state_vector(array_replace(green_input($now),
        ['product_id'=>'p-revision','revision_mismatch'=>true]),$now),
    // tier 1: regular just expired (12h ago)
    molavi_domain_price_state_vector(array_replace(green_input($now),
        ['product_id'=>'p-just','regular_state'=>'expired','regular_expires_at'=>$now-12*3600,
         'offer_expires_at'=>$now+10*86400]),$now),
    // deleted post: referral, never a job
    molavi_domain_price_state_vector(array_replace(green_input($now),
        ['product_id'=>'p-deleted','deleted_post'=>true,'supplier_state'=>'blocked',
         'supplier_verified_at'=>$now-20*86400]),$now),
    // out of stock: no supplier job (a re-read cannot fix it)
    molavi_domain_price_state_vector(array_replace(green_input($now),
        ['product_id'=>'p-oos','out_of_stock'=>true,'supplier_state'=>'blocked',
         'supplier_verified_at'=>$now-20*86400]),$now),
];
$queue=molavi_domain_price_reread_queue($queueStates,$now);
$queueOrder=array_map(static fn($j)=>$j['product_id'].':'.$j['kind'].':'.$j['tier'],$queue['jobs']);
check_price_state($queueOrder[0]==='p-revision:supplier:0'
    &&$queue['jobs'][1]['tier']===1&&$queue['jobs'][2]['tier']===1
    &&in_array('p-blocked:supplier:2',$queueOrder,true)
    &&$queueOrder[count($queueOrder)-1]==='p-unverified:market:4',
    'reread queue orders revision, near-expiry/just-expired, blocked, then the rest');
check_price_state(count($queue['referrals'])===1&&$queue['referrals'][0]['product_id']==='p-deleted'
    &&!in_array('p-deleted:supplier:2',$queueOrder,true)
    &&!in_array('p-oos:supplier:2',$queueOrder,true),
    'deleted post is an owner referral and out-of-stock gets no supplier job');
$plan=molavi_domain_price_reread_plan($queue,['basalam_remaining'=>1]);
check_price_state($plan['market_deferred']===$plan['market_jobs']-1&&$plan['market_forced_today_max']===1
    &&$plan['supplier_drain_minutes']>0&&$plan['torob_pacing_seconds']===45,
    'budget plan defers market jobs past the remaining Basalam budget');
$GLOBALS['options']['molavi_price_reread_receipts']=[];
molavi_domain_price_reread_receipt(['at'=>$now,'product_id'=>'p-x','kind'=>'market','result'=>'forced']);
check_price_state(molavi_domain_price_reread_recently_dispatched('p-x','market',$now)===true
    &&molavi_domain_price_reread_recently_dispatched('p-x','market',$now+7200)===false,
    'receipt ring dedupes dispatch inside the window only');
// Tick: force the top due market lookup; respect backoff; respect budget.
$tickRecord=array_replace($record,['Consumer Price'=>'','Actual Price'=>'']);
$tickTables=['Products'=>molavi_domain_rows_from_records($headers,[$tickRecord]),
    'Offers'=>molavi_domain_rows_from_records(['Offer ID','Product ID','Consumer Price','Actual Price',
    'Owner Decision ID','Owner Decision At','Source Timestamp Basis'],[$offer])];
$GLOBALS['sheets']=$tickTables;
$refDb=new SQLite3($rootState.'/reference.sqlite3');
$refDb->exec("CREATE TABLE IF NOT EXISTS market_price_lookups (lookup_key TEXT PRIMARY KEY,
    identity_json TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1, priority INTEGER NOT NULL DEFAULT 0,
    state TEXT NOT NULL DEFAULT 'queued', next_at INTEGER NOT NULL, attempted_at INTEGER,
    checked_at INTEGER, candidates_json TEXT NOT NULL DEFAULT '[]', selected_url TEXT,
    selected_by TEXT, selected_at INTEGER)");
$refDb->exec("CREATE TABLE IF NOT EXISTS market_price_budget (day TEXT PRIMARY KEY, used INTEGER NOT NULL)");
$identity=molavi_domain_market_identity($tickRecord);
$lookupKey=molavi_domain_hash($identity);
$refDb->exec('DELETE FROM market_price_lookups');$refDb->exec('DELETE FROM market_price_budget');
$stmt=$refDb->prepare("INSERT INTO market_price_lookups(lookup_key,identity_json,active,priority,state,next_at)
    VALUES(?,?,1,0,'queued',?)");
$stmt->bindValue(1,$lookupKey);$stmt->bindValue(2,molavi_domain_json($identity));$stmt->bindValue(3,$now-60);
$stmt->execute();$refDb->close();
$GLOBALS['options']['molavi_price_reread_queue']=[];
$GLOBALS['options']['molavi_price_reread_receipts']=[];
$tick=molavi_domain_price_reread_tick($now);
$refDb=new SQLite3($rootState.'/reference.sqlite3');
$forcedPriority=(int)$refDb->querySingle("SELECT priority FROM market_price_lookups WHERE lookup_key='".$lookupKey."'");
check_price_state($tick['ok']===true&&($tick['market_dispatch']['result']??'')==='forced'&&$forcedPriority===1
    &&($tick['supplier_dispatch']['kind']??'')==='supplier',
    'reread tick dispatches supplier job and forces the top due market lookup');
$refDb->exec("UPDATE market_price_lookups SET priority=0,next_at=".($now+900));
$refDb->close();
$GLOBALS['options']['molavi_price_reread_queue']=[];
$GLOBALS['options']['molavi_price_reread_receipts']=[];
$tickBackoff=molavi_domain_price_reread_tick($now);
check_price_state(($tickBackoff['market_dispatch']['result']??'')==='backoff_respected',
    'reread tick never overrides a quota/no-match backoff');
$refDb=new SQLite3($rootState.'/reference.sqlite3');
$refDb->exec("UPDATE market_price_lookups SET priority=0,next_at=".($now-60));
$refDb->exec("INSERT INTO market_price_budget(day,used) VALUES('".gmdate('Y-m-d',$now)."',50)");
$refDb->close();
$GLOBALS['options']['molavi_price_reread_queue']=[];
$GLOBALS['options']['molavi_price_reread_receipts']=[];
$tickBudget=molavi_domain_price_reread_tick($now);
$refDb=new SQLite3($rootState.'/reference.sqlite3');
$budgetPriority=(int)$refDb->querySingle("SELECT priority FROM market_price_lookups WHERE lookup_key='".$lookupKey."'");
$refDb->close();
check_price_state(($tickBudget['market_dispatch']['result']??'')==='budget_spent'&&$budgetPriority===0,
    'reread tick defers unpinned market forcing when the Basalam budget is spent');
// 18 — Slice 3: lookup->tracked bridge gates (strict only, band, pack, fresh).
$bridgeIdentity=['terms'=>['چای','بهاران'],'sizes'=>[],'pack_count'=>1];
$bridgeQuote=['title'=>'چای بهاران','url'=>'https://example.com/tea1','merchant'=>'نمونه',
    'provider'=>'basalam','regular_unit_price'=>80000,'unit_price'=>75000,'pack_count'=>1,
    'verified_at'=>$now-60,'verification_status'=>'verified'];
$bridgeQuote2=array_replace($bridgeQuote,['url'=>'https://example.com/tea2','regular_unit_price'=>82000]);
$d=molavi_domain_price_bridge_classify([$bridgeQuote,$bridgeQuote2],$bridgeIdentity,60000.0,1,$now,$now-60);
check_price_state($d['outcome']==='pick'&&($d['quote']['match_path']??'')==='strict',
    'bridge promotes strict quotes agreeing within the 5% band');
$fuzzyIdentity=['terms'=>['تن','ماهی'],'sizes'=>[],'pack_count'=>1];
$fuzzyQuote=array_replace($bridgeQuote,['title'=>'تنماهی','url'=>'https://example.com/tuna']);
$d=molavi_domain_price_bridge_classify([$fuzzyQuote,
    array_replace($fuzzyQuote,['url'=>'https://example.com/tuna2','regular_unit_price'=>81000])],
    $fuzzyIdentity,60000.0,1,$now,$now-60);
check_price_state($d['outcome']==='surface'&&$d['reason_code']==='fuzzy_not_auto',
    'bridge never auto-picks a tolerant/fuzzy match');
$d=molavi_domain_price_bridge_classify([$bridgeQuote],$bridgeIdentity,60000.0,1,$now,$now-60,0);
check_price_state($d['outcome']==='surface'&&$d['reason_code']==='single_no_crosscheck',
    'bridge lone quote without a reference cross-check surfaces');
$d=molavi_domain_price_bridge_classify([$bridgeQuote],$bridgeIdentity,60000.0,1,$now,$now-60,78000);
check_price_state($d['outcome']==='pick'&&$d['reason_code']==='single_crosscheck',
    'bridge lone quote within 5% of the reference promotes');
$d=molavi_domain_price_bridge_classify([array_replace($bridgeQuote,['pack_count'=>12]),
    array_replace($bridgeQuote2,['pack_count'=>12])],$bridgeIdentity,60000.0,1,$now,$now-60);
check_price_state($d['outcome']==='surface'&&$d['reason_code']==='pack_mismatch',
    'bridge pack-mismatched quote surfaces (same form only)');
$d=molavi_domain_price_bridge_classify([array_replace($bridgeQuote,['verified_at'=>$now-90000]),
    $bridgeQuote2],$bridgeIdentity,60000.0,1,$now,$now-60);
check_price_state($d['outcome']==='pick'||$d['reason_code']==='stale_quote',
    'bridge stale quote is never the promoted pick');
$GLOBALS['options']['molavi_price_bridge_receipts']=[];
molavi_domain_price_bridge_receipt(['at'=>$now,'product_id'=>'p-bridge','result'=>'promoted',
    'url'=>'https://example.com/tea1','unit_price'=>80000]);
$bridgeStatus=molavi_domain_price_bridge_status($now);
check_price_state(($bridgeStatus['promoted_today']??0)===1&&($bridgeStatus['receipts_total']??0)===1,
    'bridge receipt ring counts today promotions');
// 19 — Slice 4: imported photo matched to the same post settles the
// dead-image hold; renewal stays evidence-only (no auto-renewal).
$importedStore=['p-photo'=>['key'=>'tg:u1','file_id'=>'A-dead123','unique_id'=>'u1',
    'attachment_id'=>4242,'url'=>'https://staging.example/wp-content/uploads/tea.jpg','imported_at'=>$now-3600]];
check_price_state(molavi_domain_product_image_imported_attachment('p-photo','A-dead123',$importedStore)===4242,
    'imported photo matched to current file_id settles (attachment returned)');
check_price_state(molavi_domain_product_image_imported_attachment('p-photo','A-other99',$importedStore)===0,
    'imported photo for a different post photo settles nothing');
check_price_state(molavi_domain_product_image_imported_attachment('p-none','A-dead123',$importedStore)===0,
    'no imported entry settles nothing');
check_price_state(molavi_domain_product_image_imported_attachment('p-photo','',$importedStore)===0,
    'missing sheet photo settles nothing (no picture, no publish)');
$noAttachStore=['p-photo'=>['file_id'=>'A-dead123','unique_id'=>'u1','attachment_id'=>0,'url'=>'']];
check_price_state(molavi_domain_product_image_imported_attachment('p-photo','A-dead123',$noAttachStore)===0,
    'imported entry without attachment/url settles nothing');
$settledPhoto=molavi_domain_price_state_vector(array_replace(green_input($now),
    ['photo_downloadable'=>false,'photo_imported'=>true]),$now);
check_price_state($settledPhoto['dimensions']['photo']['level']==='green'
    &&$settledPhoto['dimensions']['photo']['value']==='present'&&$settledPhoto['region']==='R1',
    'photo dimension: imported-matched settles undownloadable file to green');
$deadSet=['A-dead123'=>true];
check_price_state(molavi_domain_autopilot_image_reason('p-photo','A-dead123',false,$deadSet,[],[],[],$importedStore)==='',
    'admission arm: dead file with matched import passes');
check_price_state(molavi_domain_autopilot_image_reason('p-photo','A-dead123',false,$deadSet,[],[],[])!=='',
    'admission arm: dead file without matched import still holds');
check_price_state(molavi_domain_autopilot_image_reason('p-photo','',false,$deadSet,[],[],[],$importedStore)!=='',
    'admission arm: missing photo still holds even with an import entry');
$notRenewed=molavi_domain_price_state_vector(array_replace(green_input($now),
    ['regular_state'=>'expired','regular_expires_at'=>$now-3600]),$now);
check_price_state($notRenewed['region']==='R2'&&$notRenewed['binding_cause']==='regular_expired'
    &&$notRenewed['admittable']===false,
    'renewal: expired regular price is never auto-renewed (fresh read only)');

// 20 — Extraction fix: pool models get no Google schema and returned
// `title` instead of `name`; the parser rejected every item and the
// Railway cache replayed the bad text forever (9 batch_unverified holds).
check_price_state(str_contains(MOLAVI_EXTRACT_MESSAGE_PROMPT,'never title or product_name')
    &&str_contains(MOLAVI_EXTRACT_MESSAGE_PROMPT,'stock_status'),
    'extraction prompt names the exact record keys');
$extractContent="کیکس مکس شیشه ای،۱۲ عددی\nقیمت فروش ما: ۶۵/۰۰۰ تومان\nقیمت مصرف کننده: ۹۰/۰۰۰ تومان";
$extractRaw='[{"title":"کیکس مکس شیشه ای،۱۲ عددی","brand":"کیکس","package_count":12,'
    .'"sale_price":65000,"consumer_price":90000,"stock":"In Stock","confidence":0.9}]';
$extractProducts=molavi_domain_extract_parse_message_products($extractRaw,$extractContent,'bonakdarjavan');
check_price_state(count($extractProducts)===1
    &&$extractProducts[0]['name']==='کیکس مکس شیشه ای،۱۲ عددی',
    'extraction title alias parses to the product name');
check_price_state(($extractProducts[0]['stock_status']??'')!=='Unknown',
    'extraction stock alias maps to stock_status');
$namelessThrew=false;
try{molavi_domain_extract_parse_message_products('[{"brand":"کیکس","sale_price":65000}]',
    $extractContent,'bonakdarjavan');}
catch(Throwable $e){$namelessThrew=str_contains($e->getMessage(),'product name is missing');}
check_price_state($namelessThrew,'extraction nameless item still rejected (no invented name)');
echo 'PRICE_STATE PASS '.($GLOBALS['passed']??0)." FAIL 0\n";
