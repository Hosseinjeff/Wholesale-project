<?php
/** Message conflicts slices 1+2+3 (detect + rank + record; auto-resolve
 * by rule + router judge + owner resolve + reversal; aggregated digest
 * + per-card display + tick wiring): native harness.
 * Run: php tests/native_message_conflicts.php
 * Covers design §(f): Beer 7218, basis, deleted vs live, third price,
 * pack change, availability, and the negative controls — plus a negative
 * control that FAILS on the pre-fix base (the new tables/functions do
 * not exist there). Slice 1 asserts the DECISION, never a price write.
 * Slice 2 asserts the EXECUTION: sheet price + Previous, evidence
 * method 'auto', publish job, link-check confirm, idempotency,
 * reversal, judge advisory-only, and owner accept / keep-confirmed.
 * Slice 3 asserts the AGGREGATION: conflict_digest shape (sections,
 * omitted, empty sections omitted, entries carry reversal + evidence
 * refs), watch discipline (re-lists without a watch, advances with
 * one), per-card payload (unique match only, absent on ambiguous),
 * the tick (seeds a check with none, settles only on a fresh check
 * confirming the detected price, never on stale/no check or a third
 * price), and the same report + actions through the autopilot API GET
 * / POST the dashboard loads.
 * The sheet is a fake in-memory Products sheet (stubs below); the
 * verdict endpoint is a stub controlled by $GLOBALS['gemini_verdict']. */
declare(strict_types=1);
define('ABSPATH','/synthetic/');define('MOLAVI_STATE_ROOT',sys_get_temp_dir().'/molavi-message-conflicts-'.bin2hex(random_bytes(6)));
function add_action(...$args){}function add_filter(...$args){}
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function update_option($key,$value,$autoload=false){$GLOBALS['options'][$key]=$value;}
// Fake Products sheet + sheet-write stub: the settle path writes via the
// existing molavi_domain_sheet_fields() apply pattern; here it lands in
// $GLOBALS['fake_sheet'] and every call is counted.
function molavi_domain_sheets(array $names,bool $fresh=false): array {
    $out=[];foreach($names as $name)$out[$name]=$GLOBALS['fake_sheet']??[];return $out;}
function molavi_domain_sheet_fields(string $name,int $row,array $headers,array $values): void {
    $GLOBALS['sheet_write_calls']=(($GLOBALS['sheet_write_calls']??0)+1);
    $sheet=&$GLOBALS['fake_sheet'];
    foreach($values as $field=>$value){
        $column=array_search($field,$headers,true);
        if($column===false)throw new RuntimeException('sheet_header_missing '.$field);
        $sheet[$row-1][$column]=$value;}}
// Verdict-endpoint stub: null = unreachable/no verdict ('unavailable');
// — the harness flips it to a fixed verdict to test the judge path.
function molavi_domain_gemini_generate(string $prompt,array $opts=[]): ?array {
    return $GLOBALS['gemini_verdict']??null;}
foreach(['state-host','domain-core','domain-schemas','domain-reference-parser','domain-products','domain-autopilot','domain-supplier-prices','domain-supplier-link-checks','domain-gateway','domain-message-conflicts'] as $file)
    require __DIR__.'/../shop-wp/molavi-shop/runtime-host/molavi-'.$file.'.php';
$root=molavi_state_root();foreach(['pipeline','reference'] as $store){$db=new SQLite3($root.'/'.$store.'.sqlite3');$db->close();}
molavi_domain_autopilot_ensure_tables();
$count=0;
function conflict_check($condition,string $label){global $count;if(!$condition)throw new RuntimeException('FAIL '.$label);$count++;}
function conflict_same($actual,$expected,string $label){global $count;if(molavi_domain_json($actual)!==molavi_domain_json($expected))throw new RuntimeException('FAIL '.$label.' '.molavi_domain_json(['actual'=>$actual,'expected'=>$expected]));$count++;}
function conflict_row(string $sql,array $params=[]): ?array {return molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_row($db,$sql,$params));}
function conflict_count(string $table,string $where=''): int {return (int)(conflict_row('SELECT COUNT(*) c FROM '.$table.($where!==''?' WHERE '.$where:''))['c']??0);}
function conflict_reset(): void {molavi_domain_tx('pipeline',static function(SQLite3 $db){foreach(['message_conflicts','message_conflict_events','autopilot_log','auto99_overrides'] as $table)$db->exec('DELETE FROM '.$table);});}
function conflict_reading(array $over=[]): array {return array_merge([
    'product_id'=>'prod-beer-167421','product_name'=>'آب جو بلک لیبل، ۱۲ عددی',
    'brand'=>'بلک لیبل','variant'=>'','volume'=>'','weight'=>'','packaging'=>'۱۲ عددی','pack_count'=>12,
    'price'=>75000,'basis'=>'unit','offer_id'=>'offer-7218','message_id'=>'7218','revision'=>'rev-7218',
    'available'=>true,'live_text'=>''], $over);}
function conflict_confirmed(array $over=[]): array {return conflict_reading(array_merge([
    'price'=>85000,'offer_id'=>'offer-15','message_id'=>'15','revision'=>'rev-15'], $over));}
function conflict_link(array $over=[]): array {return array_merge([
    'outcome'=>'changed','reason_code'=>'price_changed','live_price'=>'75000',
    'live_text'=>'آب جو بلک لیبل ۱۲ عددی 75000 تومان','route'=>'tme',
    'checked_at'=>0,'source_revision'=>'rev-7218','url'=>'https://t.me/supplier/7218',
    'offer_id'=>'offer-7218'], $over);}
function conflict_ctx(array $over=[]): array {return array_merge([
    'now'=>0,'tolerance'=>0.05,'regular_price'=>null,'link_check'=>null,
    'confirmed_evidence'=>null,'kept_match'=>null,'market_agreement'=>null,
    'market_quotes'=>[],'overridden'=>false,'duplicate_product'=>false,
    'source_deleted'=>false,'case_id'=>'ai:beer7218'], $over);}
function conflict_record(array $decision,array $detected,array $confirmed,array $ctx,float $now): array {
    return molavi_domain_tx('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflict_record($db,$decision,$detected,$confirmed,$ctx,$now,'test'));}
function conflict_count_where(string $sql,array $params=[]): int {return (int)(conflict_row($sql,$params)['c']??0);}
function conflict_iso(float $now): string {return gmdate('Y-m-d\TH:i:s+00:00',(int)$now);}
function conflict_reset_sheet(): void {
    $headers=molavi_domain_product_headers();
    $row=array_fill(0,count($headers),'');
    foreach(['Product ID'=>'prod-beer-167421','Product Name'=>'آب جو بلک لیبل، ۱۲ عددی','Sale Price'=>'85000','Previous Sale Price'=>'','Price Changed At'=>'','Latest Offer ID'=>'offer-15','Status'=>'imported','Consumer Price'=>'120000','Currency'=>'IRT'] as $field=>$value){
        $col=array_search($field,$headers,true);
        if($col!==false)$row[$col]=$value;}
    $GLOBALS['fake_sheet']=[$headers,$row];
    $GLOBALS['sheet_write_calls']=0;}
function conflict_sheet_value(string $field) {
    $headers=$GLOBALS['fake_sheet'][0];$col=array_search($field,$headers,true);
    return $col===false?null:$GLOBALS['fake_sheet'][1][$col];}
function conflict_reset_all(): void {
    molavi_domain_tx('pipeline',static function(SQLite3 $db){foreach(['message_conflicts','message_conflict_events','autopilot_log','auto99_overrides','supplier_price_evidence','supplier_price_evidence_history','supplier_price_verification_commands','jobs','supplier_link_checks','supplier_link_check_events','ai_confirmation_decisions','product_message_choices','conflict_digest_watches'] as $table)$db->exec('DELETE FROM '.$table);});
    conflict_reset_sheet();
    $GLOBALS['gemini_verdict']=null;}
function conflict_seed_link_check(array $over=[]): void {
    $check=array_merge(['product_id'=>'prod-beer-167421','offer_id'=>'offer-7218','title'=>'آب جو بلک لیبل، ۱۲ عددی','url'=>'https://t.me/supplier/7218','source_revision'=>'rev-7218','stored_sale_price'=>'85000','stored_message'=>'','outcome'=>'changed','reason_code'=>'price_changed','live_price'=>'75000','live_text'=>'آب جو بلک لیبل ۱۲ عددی 75000 تومان','route'=>'tme','checked_at'=>0,'next_at'=>0,'lease'=>null,'confirmed_at'=>null,'confirmed_verified_at'=>null,'created_at'=>0],$over);
    molavi_domain_tx('pipeline',static function(SQLite3 $db)use($check){molavi_domain_sql($db,'INSERT OR REPLACE INTO supplier_link_checks (product_id,offer_id,title,url,source_revision,stored_sale_price,stored_message,outcome,reason_code,live_price,live_text,route,checked_at,next_at,lease,confirmed_at,confirmed_verified_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',array_values($check));});}
// Slice-2 calls take a read handle, NOT a tx handle: execute/owner/
// reverse call verify_price + queue, which open their own transactions.
function conflict_execute(string $conflictId,array $detected,array $confirmed,array $ctx,float $now): array {
    return molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflict_execute_settle($db,$conflictId,$detected,$confirmed,$ctx,$now,'test'));}
function conflict_reverse(string $conflictId,string $actor,float $now): array {
    return molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflict_reverse($db,$conflictId,$actor,$now,'test'));}
function conflict_owner(string $conflictId,string $choice,string $actor,float $now,array $opts=[]): array {
    return molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflict_owner_resolve($db,$conflictId,$choice,$actor,$now,'test',$opts));}
function conflict_unresolved(): array {
    return molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflicts_unresolved($db));}
function conflict_settled_since(float $since): array {
    return molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflicts_auto_settled_since($db,$since));}
$now=(float)strtotime('2026-11-30 12:00:00 UTC');

// --- Negative control: fails on the pre-fix base (no such tables/functions).
conflict_check(function_exists('molavi_domain_conflict_decide'),'conflict decide exists');
conflict_check(function_exists('molavi_domain_conflict_record'),'conflict record exists');
conflict_check(function_exists('molavi_domain_conflict_judge_stub'),'conflict judge stub exists');
conflict_same(molavi_domain_conflict_judge_stub([]),'unavailable','judge stub unavailable');
conflict_same(molavi_autopilot_settings()['conflict_tolerance']??null,0.05,'conflict_tolerance default 0.05');
foreach(['message_conflicts','message_conflict_events','conflict_digest_watches','auto99_overrides'] as $table)
    conflict_check(conflict_row("SELECT name FROM sqlite_master WHERE type='table' AND name=?",[$table])!==null,'table exists/'.$table);

// --- Identity: same product groups together; a different brand does not.
$idA=molavi_domain_conflict_identity(conflict_reading());
$idB=molavi_domain_conflict_identity(conflict_confirmed());
conflict_same($idA['key'],$idB['key'],'identity groups Beer readings');
conflict_same($idA['pack'],12,'identity pack from ۱۲ عددی');
conflict_check(molavi_domain_conflict_identity(conflict_reading(['brand'=>'دیگر']))['key']!==$idA['key'],'identity differs by brand');

// --- Evidence ranking: fresh link check first, judge last and unavailable.
$rank=molavi_domain_conflict_rank_evidence([
    'link_check'=>conflict_link(['checked_at'=>(int)$now-3600]),
    'confirmed_evidence'=>['method'=>'manual','verified_at'=>'2026-11-29T10:00:00+00:00'],
    'kept_match'=>['reference_id'=>'ref-1'],
    'market_quotes'=>[['url'=>'https://basalam.example/q1']]],$now);
conflict_same($rank[0]['type'],'link_check','rank link check first');
conflict_same($rank[0]['fresh'],true,'rank link check fresh');
conflict_same($rank[1]['type'],'owner_confirmed','rank owner confirmed second');
conflict_same(end($rank)['type'],'model_judgment','rank judge last');
conflict_same(end($rank)['ref'],'unavailable','rank judge unavailable');

// --- (f)1 Beer 7218, no link-check row: stays open, skip no_link_check.
conflict_reset();
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
conflict_same($d['outcome'],'open','beer no check open');
conflict_same($d['kind'],'price_detected_vs_confirmed','beer no check kind');
conflict_same($d['skip_reason'],'no_link_check','beer no check skip');
$r=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
conflict_same($r['recorded'],true,'beer no check recorded');
conflict_same($r['state'],'open','beer no check row open');
$row=conflict_row('SELECT * FROM message_conflicts WHERE conflict_id=?',[$r['conflict_id']]);
conflict_same((int)$row['detected_price'],75000,'beer row detected 75000');
conflict_same((int)$row['confirmed_price'],85000,'beer row confirmed 85000');
conflict_same($row['state'],'open','beer row state open');
$log=conflict_row('SELECT * FROM autopilot_log WHERE id=?',[$r['decision_id']]);
conflict_same($log['gate'],'conflict','beer log gate conflict');
conflict_same($log['rule_id'],'price_detected_vs_confirmed','beer log rule kind');
conflict_same($log['verdict'],'pending','beer log verdict pending');
conflict_same($log['provenance'],'test','beer log provenance test');
conflict_same(conflict_count('message_conflict_events'),1,'beer one event');
conflict_same(conflict_row('SELECT code FROM message_conflict_events WHERE conflict_id=?',[$r['conflict_id']])['code'],'no_link_check','beer event code');
conflict_same(conflict_count('supplier_price_evidence'),0,'beer no price written');

// --- Detection wiring: scan fixtures — Products/Offers-shaped records
// for the scan helper, which takes decoded sheet rows (not the fake
// sheet stub, which returns the same rows for every sheet name).
function conflict_scan_product(array $over=[]): array {return array_merge([
    'Product ID'=>'prod-beer-167421','Product Name'=>'آب جو بلک لیبل، ۱۲ عددی',
    'Sale Price'=>'75000','Previous Sale Price'=>'85000','Price Changed At'=>'',
    'Latest Offer ID'=>'offer-7218','Status'=>'imported','Consumer Price'=>'120000',
    'Actual Price'=>'','Currency'=>'IRT','Channel Username'=>'supplier',
    'Packaging'=>'۱۲ عددی','Package Count'=>'12','Brand'=>'بلک لیبل',
    'Price Type'=>'unit','Source Post URL'=>'https://t.me/supplier/7218'], $over);}
function conflict_scan_offer(array $over=[]): array {return array_merge([
    'Offer ID'=>'offer-7218','Product ID'=>'prod-beer-167421',
    'Product Name'=>'آب جو بلک لیبل، ۱۲ عددی','Sale Price'=>'75000',
    'Message ID'=>'7218','Source Post URL'=>'https://t.me/supplier/7218',
    'Price Type'=>'unit','Package Count'=>'12','Packaging'=>'۱۲ عددی',
    'Brand'=>'بلک لیبل','Stock Status'=>'Available',
    'Original Message'=>'آب جو بلک لیبل ۱۲ عددی 75000 تومان',
    'Message Timestamp'=>'2026-11-30T10:00:00+00:00',
    'Source Post Updated At'=>'2026-11-30T10:00:00+00:00',
    'Source Timestamp Basis'=>'supplier_channel_update','Currency'=>'IRT'], $over);}
function conflict_scan_confirmed_offer(array $over=[]): array {return conflict_scan_offer(array_merge([
    'Offer ID'=>'offer-15','Sale Price'=>'85000','Message ID'=>'15',
    'Source Post URL'=>'https://t.me/supplier/15',
    'Original Message'=>'آب جو بلک لیبل ۱۲ عددی 85000 تومان',
    'Message Timestamp'=>'2026-11-29T10:00:00+00:00',
    'Source Post Updated At'=>'2026-11-29T10:00:00+00:00'], $over));}
function conflict_detect(array $products,array $offers,array $settings,float $now): array {
    return molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflict_detect_new($products,$offers,$db,$settings,$now,'test'));}
function conflict_seed_decision(string $caseId,string $offerId,string $choice,array $fields,float $now): void {
    molavi_domain_tx('pipeline',static function(SQLite3 $db)use($caseId,$offerId,$choice,$fields,$now){
        molavi_domain_sql($db,'INSERT OR IGNORE INTO ai_confirmation_decisions (decision_id,case_id,offer_id,signature,choice,fields_json,actor_id,note,created_at) VALUES (?,?,?,?,?,?,?,?,?)',
            [hash('sha256',$caseId.'|'.$offerId),$caseId,$offerId,hash('sha256',$caseId),$choice,molavi_domain_json($fields),'wp:7','Detection-wiring harness seed.',$now]);});}
function conflict_set_sheet(array $values): void {
    $headers=molavi_domain_product_headers();
    $row=array_fill(0,count($headers),'');
    foreach($values as $field=>$value){
        $col=array_search($field,$headers,true);
        if($col!==false)$row[$col]=$value;}
    $GLOBALS['fake_sheet']=[$headers,$row];
    $GLOBALS['sheet_write_calls']=0;}

// --- Detection wiring (f)1 Beer 7218 scan: Products Sale 75000 vs
// Previous 85000, no link-check row → one open row, detected 75000 /
// confirmed 85000, log gate 'conflict' verdict 'pending', one event
// 'no_link_check'. A second scan of the same sheets creates nothing.
conflict_reset_all();
molavi_domain_verify_price('prod-beer-167421','rev-15','wp:7','Confirmed price evidence for detection test.',conflict_iso($now-86400),hash('sha256','detect-confirmed-evidence'),'manual');
conflict_seed_decision('ai:'.hash('sha256','offer-15'),'offer-15','confirm',['sale_price'=>85000],$now-86400);
$beerProduct=conflict_scan_product();
$beerOffers=[conflict_scan_offer(),conflict_scan_confirmed_offer()];
$scan=conflict_detect([$beerProduct],$beerOffers,[],$now);
conflict_same($scan['scanned'],1,'detect beer scanned 1');
conflict_same($scan['candidates'],1,'detect beer candidates 1');
conflict_same($scan['created'],1,'detect beer created 1');
conflict_same($scan['existing'],0,'detect beer existing 0');
conflict_same($scan['skipped'],0,'detect beer skipped 0');
conflict_same($scan['errors'],[],'detect beer no errors');
conflict_same(conflict_count('message_conflicts'),1,'detect beer one row');
$beerRow=conflict_row('SELECT * FROM message_conflicts');
conflict_same($beerRow['state'],'open','detect beer row open');
conflict_same((int)$beerRow['detected_price'],75000,'detect beer row detected 75000');
conflict_same((int)$beerRow['confirmed_price'],85000,'detect beer row confirmed 85000');
conflict_same($beerRow['detected_offer_id'],'offer-7218','detect beer detected offer');
conflict_same($beerRow['confirmed_offer_id'],'offer-15','detect beer confirmed offer');
conflict_same($beerRow['detected_message_id'],'7218','detect beer detected message');
conflict_same($beerRow['confirmed_message_id'],'15','detect beer confirmed message');
conflict_same($beerRow['conflict_id'],molavi_domain_conflict_id(
    ['product_id'=>'prod-beer-167421','offer_id'=>'offer-7218','revision'=>molavi_domain_source_revision($beerProduct)],
    ['product_id'=>'prod-beer-167421','offer_id'=>'offer-15','revision'=>'rev-15'],
    'price_detected_vs_confirmed'),'detect beer id deterministic');
$beerLog=conflict_row('SELECT * FROM autopilot_log WHERE id=?',[(int)$beerRow['decision_id']]);
conflict_same($beerLog['gate'],'conflict','detect beer log gate conflict');
conflict_same($beerLog['verdict'],'pending','detect beer log verdict pending');
conflict_same($beerLog['provenance'],'test','detect beer log provenance test');
conflict_same(conflict_count('message_conflict_events'),1,'detect beer one event');
conflict_same(conflict_row('SELECT code FROM message_conflict_events WHERE conflict_id=?',[$beerRow['conflict_id']])['code'],'no_link_check','detect beer event code');
conflict_same(conflict_count('supplier_price_evidence'),1,'detect beer evidence untouched');
$scan2=conflict_detect([$beerProduct],$beerOffers,[],$now);
conflict_same($scan2['created'],0,'detect beer rescan created 0');
conflict_same($scan2['existing'],1,'detect beer rescan existing 1');
conflict_same(conflict_count('message_conflicts'),1,'detect beer rescan one row');
conflict_same(conflict_count('message_conflict_events'),1,'detect beer rescan one event');

// --- Detection wiring: a fresh check confirming the detected price
// makes decide() auto_settle — the scan records the row OPEN with
// skip 'awaiting_settle' (it never settles), and the conflict tick
// running right after settles it under the master gate.
conflict_reset_all();
molavi_domain_verify_price('prod-beer-167421','rev-15','wp:7','Confirmed price evidence for detection test.',conflict_iso($now-86400),hash('sha256','detect-settle-evidence'),'manual');
conflict_seed_decision('ai:'.hash('sha256','offer-15'),'offer-15','confirm',['sale_price'=>85000],$now-86400);
$beerProduct=conflict_scan_product();
$beerRevision=molavi_domain_source_revision($beerProduct);
conflict_seed_link_check(['checked_at'=>(int)$now-3600,'source_revision'=>$beerRevision]);
conflict_set_sheet($beerProduct);
$scan=conflict_detect([$beerProduct],[conflict_scan_offer(),conflict_scan_confirmed_offer()],[],$now);
conflict_same($scan['created'],1,'detect settle deferred created 1');
$settleRow=conflict_row('SELECT * FROM message_conflicts');
conflict_same($settleRow['state'],'open','detect settle deferred row open');
conflict_same(molavi_domain_conflict_skip_code((string)$settleRow['note']),'awaiting_settle','detect settle deferred skip');
$settleTick=conflict_tick($now);
conflict_same($settleTick['settled'],1,'detect settle deferred tick settled 1');
conflict_same($settleTick['errors'],[],'detect settle deferred tick no errors');
$settleRow=conflict_row('SELECT * FROM message_conflicts');
conflict_same($settleRow['state'],'auto_settled','detect settle deferred row settled');
conflict_same((int)conflict_sheet_value('Sale Price'),75000,'detect settle deferred sheet 75000');
$settleEv=conflict_row('SELECT * FROM supplier_price_evidence WHERE offer_id=?',['prod-beer-167421']);
conflict_same($settleEv['method'],'auto','detect settle deferred evidence auto');
// Leave the store clean: the (f)1 blocks below assert zero evidence
// rows after a plain conflict_reset(), which does not clear evidence.
conflict_reset_all();

// --- Detection wiring, negative control: decide+record the same
// disagreement twice → same conflict_id, one row. (record() appends
// a new event row with a random mce- id on every call, so the event
// count is deliberately NOT asserted here.)
conflict_reset();
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
$dup1=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
$dup2=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
conflict_same($dup2['conflict_id'],$dup1['conflict_id'],'duplicate ingestion same id');
conflict_same(conflict_count('message_conflicts'),1,'duplicate ingestion one row');

// --- (f)1 Beer 7218, fresh changed check live 75000, revision match:
// would auto-settle — assert the DECISION only, never a price write.
conflict_reset();
$ctx=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['checked_at'=>(int)$now-3600])]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
conflict_same($d['outcome'],'auto_settle','beer fresh check auto-settle');
conflict_same($d['skip_reason'],null,'beer fresh check no skip');
$r=conflict_record($d,conflict_reading(),conflict_confirmed(),$ctx,$now);
conflict_same($r['state'],'auto_settled','beer fresh check row auto_settled');
$row=conflict_row('SELECT * FROM message_conflicts WHERE conflict_id=?',[$r['conflict_id']]);
conflict_check((int)$row['decision_id']===$r['decision_id'],'beer row decision_id links log');
$reversal=molavi_domain_decode($row['reversal'],[]);
conflict_same($reversal['prior_confirmed_price']??null,85000,'beer reversal prior 85000');
conflict_same($reversal['confirmed_offer_id']??null,'offer-15','beer reversal offer ref');
conflict_same($row['decided_by'],'system:conflict','beer decided_by system');
conflict_same(conflict_count('supplier_price_evidence'),0,'beer settle writes no price');
// Re-recording the same decision updates the row instead of duplicating it.
$r2=conflict_record($d,conflict_reading(),conflict_confirmed(),$ctx,$now);
conflict_same($r2['conflict_id'],$r['conflict_id'],'beer re-record same id');
conflict_same(conflict_count('message_conflicts'),1,'beer re-record one row');

// --- Tolerance: ≤5% drift is ledger-only, confirmed stands; >5% is live.
$d=molavi_domain_conflict_decide(conflict_reading(['price'=>84000]),conflict_confirmed(),conflict_ctx(['now'=>$now]));
conflict_same($d['outcome'],'ledger_only','tolerance ledger-only');
conflict_same($d['skip_reason'],'within_tolerance','tolerance skip');
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
conflict_check($d['change_ratio']>0.05,'tolerance beer 11.8pct is live');

// --- Same price after basis conversion: no conflict at all, nothing recorded.
conflict_reset();
$d=molavi_domain_conflict_decide(
    conflict_reading(['price'=>900000,'basis'=>'package']),
    conflict_confirmed(['price'=>75000,'basis'=>'unit']),
    conflict_ctx(['now'=>$now]));
conflict_same($d['outcome'],'no_conflict','basis conversion no conflict');
conflict_same($d['conflict'],false,'basis conversion conflict false');
$r=conflict_record($d,conflict_reading(['price'=>900000,'basis'=>'package']),conflict_confirmed(['price'=>75000,'basis'=>'unit']),conflict_ctx(['now'=>$now]),$now);
conflict_same($r['recorded'],false,'basis conversion nothing recorded');
conflict_same(conflict_count('message_conflicts'),0,'basis conversion zero rows');

// --- (f)2 Basis: both margins plausible → open; only per-unit → per-unit;
// no regular price → default per-unit; neither plausible → open.
$d=molavi_domain_conflict_decide(
    conflict_reading(['price'=>85000,'basis'=>'','pack_count'=>2]),
    conflict_confirmed(['price'=>90000,'basis'=>'unit','pack_count'=>2]),
    conflict_ctx(['now'=>$now,'regular_price'=>100000]));
conflict_same($d['kind'],'basis_unit_vs_pack','basis both plausible kind');
conflict_same($d['outcome'],'open','basis both plausible open');
conflict_same($d['skip_reason'],'basis_ambiguous','basis both plausible skip');
$d=molavi_domain_conflict_decide(
    conflict_reading(['price'=>100000,'basis'=>'']),
    conflict_confirmed(['price'=>110000,'basis'=>'unit']),
    conflict_ctx(['now'=>$now,'regular_price'=>200000]));
conflict_same($d['basis'],'unit','basis only per-unit plausible');
conflict_same($d['outcome'],'open','basis per-unit open (no link check)');
conflict_same($d['skip_reason'],'no_link_check','basis per-unit skip');
$d=molavi_domain_conflict_decide(
    conflict_reading(['price'=>100000,'basis'=>'']),
    conflict_confirmed(['price'=>120000,'basis'=>'unit']),
    conflict_ctx(['now'=>$now]));
conflict_same($d['basis'],'unit','basis no regular defaults per-unit');
conflict_check(str_contains($d['note'],'defaulted'),'basis no regular note');
$d=molavi_domain_conflict_decide(
    conflict_reading(['price'=>50000,'basis'=>'']),
    conflict_confirmed(['price'=>60000,'basis'=>'unit']),
    conflict_ctx(['now'=>$now,'regular_price'=>200000]));
conflict_same($d['outcome'],'open','basis neither plausible open');
conflict_same($d['skip_reason'],'basis_ambiguous','basis neither plausible skip');

// --- (f)3 Deleted vs live: post_not_found never auto-settles.
$d=molavi_domain_conflict_decide(
    conflict_reading(['price'=>450000]),conflict_confirmed(['price'=>800000]),
    conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['outcome'=>'uncheckable','reason_code'=>'post_not_found','live_price'=>'','checked_at'=>(int)$now-3600])]));
conflict_same($d['outcome'],'open','deleted post open');
conflict_same($d['skip_reason'],'deleted_post','deleted post skip');
conflict_same($d['kind'],'price_detected_vs_confirmed','deleted post kind');
$d=molavi_domain_conflict_decide(
    conflict_reading(['price'=>800000]),conflict_confirmed(['price'=>800000]),
    conflict_ctx(['now'=>$now,'source_deleted'=>true]));
conflict_same($d['kind'],'source_deleted_vs_live','source deleted kind');
conflict_same($d['skip_reason'],'deleted_post','source deleted skip');

// --- Cappuccino: confirmed 800,000, detected 450,000, source deleted.
// Variant 1: the link check itself says post_not_found.
$capDetected=conflict_reading(['product_id'=>'prod-cappuccino-9001','product_name'=>'کاپوچینو',
    'brand'=>'','variant'=>'','volume'=>'','weight'=>'','packaging'=>'','pack_count'=>1,
    'price'=>450000,'basis'=>'unit','offer_id'=>'offer-capp-9001','message_id'=>'9001','revision'=>'rev-capp-9001']);
$capConfirmed=conflict_confirmed(['product_id'=>'prod-cappuccino-9001','product_name'=>'کاپوچینو',
    'brand'=>'','variant'=>'','volume'=>'','weight'=>'','packaging'=>'','pack_count'=>1,
    'price'=>800000,'basis'=>'unit','offer_id'=>'offer-capp-9000','message_id'=>'9000','revision'=>'rev-capp-9000']);
conflict_reset_all();
$capCtx=conflict_ctx(['now'=>$now,'case_id'=>'ai:cappuccino9001',
    'link_check'=>conflict_link(['outcome'=>'uncheckable','reason_code'=>'post_not_found','live_price'=>'',
    'checked_at'=>(int)$now-3600,'offer_id'=>'offer-capp-9001','url'=>'https://t.me/supplier/9001'])]);
$d=molavi_domain_conflict_decide($capDetected,$capConfirmed,$capCtx);
conflict_same($d['outcome'],'open','cappuccino deleted check open');
conflict_same($d['skip_reason'],'deleted_post','cappuccino deleted check skip');
$r=conflict_record($d,$capDetected,$capConfirmed,$capCtx,$now);
conflict_same($r['recorded'],true,'cappuccino deleted check recorded');
conflict_same($r['state'],'open','cappuccino deleted check row open');
conflict_same(conflict_count('message_conflicts'),1,'cappuccino deleted check one row');
$row=conflict_row('SELECT * FROM message_conflicts WHERE conflict_id=?',[$r['conflict_id']]);
conflict_same((int)$row['detected_price'],450000,'cappuccino deleted check row detected 450000');
conflict_same((int)$row['confirmed_price'],800000,'cappuccino deleted check row confirmed 800000');
$ex=conflict_execute($r['conflict_id'],$capDetected,$capConfirmed,$capCtx,$now);
conflict_same($ex['executed'],false,'cappuccino deleted check execute refused');
conflict_same($ex['code'],'deleted_post','cappuccino deleted check execute code');
conflict_same(conflict_count('supplier_price_evidence'),0,'cappuccino deleted check no evidence');
conflict_same(conflict_count('jobs'),0,'cappuccino deleted check no job');
// Variant 2: no link-check row at all, source_deleted set directly.
conflict_reset_all();
$capCtx2=conflict_ctx(['now'=>$now,'case_id'=>'ai:cappuccino9001','source_deleted'=>true]);
$d=molavi_domain_conflict_decide($capDetected,$capConfirmed,$capCtx2);
conflict_same($d['outcome'],'open','cappuccino deleted flag open');
conflict_same($d['skip_reason'],'deleted_post','cappuccino deleted flag skip');
$r=conflict_record($d,$capDetected,$capConfirmed,$capCtx2,$now);
conflict_same($r['recorded'],true,'cappuccino deleted flag recorded');
conflict_same($r['state'],'open','cappuccino deleted flag row open');
conflict_same(conflict_count('message_conflicts'),1,'cappuccino deleted flag one row');
$row=conflict_row('SELECT * FROM message_conflicts WHERE conflict_id=?',[$r['conflict_id']]);
conflict_same((int)$row['detected_price'],450000,'cappuccino deleted flag row detected 450000');
conflict_same((int)$row['confirmed_price'],800000,'cappuccino deleted flag row confirmed 800000');
$ex=conflict_execute($r['conflict_id'],$capDetected,$capConfirmed,$capCtx2,$now);
conflict_same($ex['executed'],false,'cappuccino deleted flag execute refused');
conflict_same($ex['code'],'deleted_post','cappuccino deleted flag execute code');
conflict_same(conflict_count('supplier_price_evidence'),0,'cappuccino deleted flag no evidence');
conflict_same(conflict_count('jobs'),0,'cappuccino deleted flag no job');

// --- (f)4 Third price: live equals neither → new price_changed, settle neither.
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),
    conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['live_price'=>'90000','checked_at'=>(int)$now-3600])]));
conflict_same($d['outcome'],'open','third price open');
conflict_same($d['skip_reason'],'third_price','third price skip');
// Live price equals confirmed: the detected price was a mis-read.
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),
    conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['live_price'=>'85000','checked_at'=>(int)$now-3600])]));
conflict_same($d['outcome'],'ledger_only','live confirms confirmed ledger-only');
conflict_same($d['skip_reason'],'live_confirms_confirmed','live confirms confirmed skip');

// --- (f)5 Pack change 12→24: re-derive per-unit, never compare raw prices.
$d=molavi_domain_conflict_decide(
    conflict_reading(['price'=>1800000,'basis'=>'package','pack_count'=>24]),
    conflict_confirmed(['price'=>75000,'basis'=>'unit','pack_count'=>12]),
    conflict_ctx(['now'=>$now]));
conflict_same($d['kind'],'pack_changed','pack change kind');
conflict_same($d['outcome'],'ledger_only','pack change per-unit match ledger-only');
$d=molavi_domain_conflict_decide(
    conflict_reading(['price'=>2000000,'basis'=>'package','pack_count'=>24]),
    conflict_confirmed(['price'=>75000,'basis'=>'unit','pack_count'=>12]),
    conflict_ctx(['now'=>$now]));
conflict_same($d['outcome'],'open','pack change per-unit differs open');
conflict_same($d['skip_reason'],'pack_changed','pack change skip');

// --- (f)6 Available vs out-of-stock: never adopt the price.
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),
    conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['live_text'=>'ناموجود','checked_at'=>(int)$now-3600])]));
conflict_same($d['kind'],'availability_conflict','out-of-stock kind');
conflict_same($d['outcome'],'open','out-of-stock open');
conflict_same($d['skip_reason'],'out_of_stock','out-of-stock skip');
$d=molavi_domain_conflict_decide(
    conflict_reading(['available'=>false]),conflict_confirmed(),conflict_ctx(['now'=>$now]));
conflict_same($d['skip_reason'],'out_of_stock','reading unavailable skip');

// --- (f)7 Negative controls: stale, revision mismatch, owner override,
// ambiguous duplicate — all open with the exact skip reason.
$ctx=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['checked_at'=>(int)$now-25*3600])]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
conflict_same($d['skip_reason'],'stale_check','negative stale check');
$ctx=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['source_revision'=>'rev-old','checked_at'=>(int)$now-3600])]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
conflict_same($d['skip_reason'],'revision_mismatch','negative revision mismatch');
molavi_domain_tx('pipeline',static fn(SQLite3 $db)=>molavi_domain_auto99_record_override($db,'prod-beer-167421','case_resolve','75000','wp:7',$now));
conflict_check(molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflict_has_override($db,'prod-beer-167421','price_detected_vs_confirmed',75000)),'override gate reads case_resolve');
conflict_check(!molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflict_has_override($db,'prod-beer-167421','price_detected_vs_confirmed',76000)),'override gate ignores other price');
$ctx=conflict_ctx(['now'=>$now,'overridden'=>true,'link_check'=>conflict_link(['checked_at'=>(int)$now-3600])]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
conflict_same($d['skip_reason'],'owner_override','negative owner override');
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now,'duplicate_product'=>true]));
conflict_same($d['skip_reason'],'ambiguous_product','negative ambiguous product');
$ctx=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['outcome'=>'uncheckable','reason_code'=>'channel_unavailable','checked_at'=>(int)$now-3600])]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
conflict_same($d['skip_reason'],'uncheckable','negative uncheckable');
$ctx=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['route'=>'','checked_at'=>(int)$now-3600])]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
conflict_same($d['skip_reason'],'no_route','negative no route');
$ctx=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['live_text'=>'','checked_at'=>(int)$now-3600])]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
conflict_same($d['skip_reason'],'no_live_text','negative no live text');
$ctx=conflict_ctx(['now'=>$now,
    'link_check'=>conflict_link(['checked_at'=>(int)$now-3600]),
    'confirmed_evidence'=>['method'=>'manual','verified_at'=>gmdate('c',(int)$now-600)]]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
conflict_same($d['skip_reason'],'evidence_newer','negative evidence newer');

// --- Digest watch: its own table, re-run replaces, risk watch untouched.
molavi_domain_tx('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflict_record_digest_watch($db,'2026-11-30',1,2,'abc123','slice1 harness',$now));
molavi_domain_tx('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflict_record_digest_watch($db,'2026-11-30',2,1,'abc123','re-run',$now));
$watches=molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflict_digest_watches($db));
conflict_same(count($watches),1,'digest watch re-run replaces');
conflict_same((int)$watches[0]['auto_settled'],2,'digest watch latest count');
conflict_same(conflict_count('autopilot_digest_watches'),0,'risk watch untouched');
// --- Slice 2 negative control: the new functions exist (fails on the
// slice-1 base, where none of them exist).
foreach(['molavi_domain_conflict_execute_settle','molavi_domain_conflict_judge','molavi_domain_conflict_reverse','molavi_domain_conflict_owner_resolve','molavi_domain_conflicts_unresolved','molavi_domain_conflicts_auto_settled_since','molavi_domain_conflict_command_id','molavi_domain_conflict_apply_sheet_price'] as $fn)
    conflict_check(function_exists($fn),'slice2 function exists/'.$fn);

// --- Slice 2: verify_price method 'auto' allow-list (deliberate policy
// change) — idempotent on command, out-of-order stamps rejected.
conflict_reset_all();
$iso=conflict_iso($now);
$autoCmd=hash('sha256','slice2-auto-allowlist');
$v=molavi_domain_verify_price('prod-beer-167421','rev-7218','system:conflict','Conflict auto-settlement test.',$iso,$autoCmd,'auto');
conflict_same($v['idempotent'],false,'verify auto first write');
$v2=molavi_domain_verify_price('prod-beer-167421','rev-7218','system:conflict','Conflict auto-settlement test.',$iso,$autoCmd,'auto');
conflict_same($v2['idempotent'],true,'verify auto idempotent on command');
$ev=conflict_row('SELECT * FROM supplier_price_evidence WHERE offer_id=?',['prod-beer-167421']);
conflict_same($ev['method'],'auto','verify auto method');
conflict_same($ev['verified_by'],'system:conflict','verify auto actor');
conflict_same($ev['source_revision'],'rev-7218','verify auto revision');
conflict_same(conflict_count('supplier_price_evidence_history'),1,'verify auto one history row');
try{molavi_domain_verify_price('prod-beer-167421','rev-7218','system:conflict','Older stamp.',conflict_iso($now-3600),null,'auto');conflict_check(false,'verify auto out-of-order rejected');}
catch(MolaviWorkflowError $e){conflict_same($e->getMessage(),'verification_rejected','verify auto out-of-order code');}

// --- Slice 2: settle execution (Beer, fresh check) writes everything.
conflict_reset_all();
conflict_seed_link_check(['checked_at'=>(int)$now-3600]);
$ctx=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['checked_at'=>(int)$now-3600])]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
conflict_same($d['outcome'],'auto_settle','settle decision auto_settle');
$r=conflict_record($d,conflict_reading(),conflict_confirmed(),$ctx,$now);
$callsBefore=$GLOBALS['sheet_write_calls'];
$ex=conflict_execute($r['conflict_id'],conflict_reading(),conflict_confirmed(),$ctx,$now);
conflict_same($ex['executed'],true,'settle executed');
conflict_same($ex['idempotent'],false,'settle not idempotent first run');
conflict_same($ex['price'],75000,'settle price 75000');
conflict_same((int)conflict_sheet_value('Sale Price'),75000,'settle sheet sale 75000');
conflict_same((int)conflict_sheet_value('Previous Sale Price'),85000,'settle sheet previous 85000');
conflict_same($GLOBALS['sheet_write_calls'],$callsBefore+1,'settle one sheet write');
$ev=conflict_row('SELECT * FROM supplier_price_evidence WHERE offer_id=?',['prod-beer-167421']);
conflict_same($ev['method'],'auto','settle evidence method auto');
conflict_same($ev['verified_by'],'system:conflict','settle evidence actor');
conflict_same($ev['source_revision'],'rev-7218','settle evidence revision');
conflict_same(conflict_count('supplier_price_evidence_history'),1,'settle one history row');
conflict_same(conflict_count_where('SELECT COUNT(*) c FROM jobs WHERE id=?',['publish:conflict-settle:'.$r['conflict_id']]),1,'settle publish job queued');
$check=conflict_row('SELECT * FROM supplier_link_checks WHERE product_id=?',['prod-beer-167421']);
conflict_check($check['confirmed_at']!==null,'settle link check confirmed');
conflict_same($check['confirmed_verified_at'],$ex['verified_at'],'settle link check verified_at');
$row=conflict_row('SELECT * FROM message_conflicts WHERE conflict_id=?',[$r['conflict_id']]);
conflict_same($row['state'],'auto_settled','settle row auto_settled');
conflict_check((int)$row['decision_id']===$ex['decision_id'],'settle row decision_id links execution log');
$log=conflict_row('SELECT * FROM autopilot_log WHERE id=?',[$ex['decision_id']]);
conflict_same($log['action'],'auto_settle','settle log action');
conflict_same($log['result'],'settled_to_detected','settle log result');
$inputs=molavi_domain_decode($log['inputs_json'],[]);
conflict_same($inputs['judge']['verdict'],'unavailable','settle judge unavailable recorded');
conflict_same($inputs['command_id'],molavi_domain_conflict_command_id('conflict-settle',$r['conflict_id'],75000,'rev-7218'),'settle command id deterministic');
conflict_same(conflict_count_where("SELECT COUNT(*) c FROM message_conflict_events WHERE conflict_id=? AND code='auto_settled'",[$r['conflict_id']]),1,'settle one event');

// --- Slice 2: idempotency — executing twice does not double-write.
$calls=$GLOBALS['sheet_write_calls'];$hist=conflict_count('supplier_price_evidence_history');$jobs=conflict_count('jobs');
$ex2=conflict_execute($r['conflict_id'],conflict_reading(),conflict_confirmed(),$ctx,$now);
conflict_same($ex2['executed'],true,'settle twice executed');
conflict_same($ex2['idempotent'],true,'settle twice idempotent');
conflict_same($GLOBALS['sheet_write_calls'],$calls,'settle twice no extra sheet write');
conflict_same(conflict_count('supplier_price_evidence_history'),$hist,'settle twice no extra history');
conflict_same(conflict_count('jobs'),$jobs,'settle twice no extra job');

// --- Slice 2: judge — unavailable falls back to deterministic rules
// (no crash, no guess); a returned verdict is recorded as evidence.
conflict_same(molavi_domain_conflict_judge([],[])['verdict'],'unavailable','judge unavailable without endpoint');
$GLOBALS['gemini_verdict']=['verdict'=>'flag','reason'=>'قیمت‌ها مطابقت ندارند.'];
$j=molavi_domain_conflict_judge(['link_check'=>conflict_link(['checked_at'=>(int)$now-3600])],['product_id'=>'prod-beer-167421','detected_price'=>75000,'confirmed_price'=>85000,'outcome'=>'auto_settle']);
conflict_same($j['verdict'],'flag','judge flag passthrough');
$GLOBALS['gemini_verdict']=null;
conflict_reset_all();
$GLOBALS['gemini_verdict']=['verdict'=>'ok','reason'=>'شواهد با تصمیم مطابقت دارد.'];
conflict_seed_link_check(['checked_at'=>(int)$now-3600]);
$ctx=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['checked_at'=>(int)$now-3600])]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
$r=conflict_record($d,conflict_reading(),conflict_confirmed(),$ctx,$now);
$ex=conflict_execute($r['conflict_id'],conflict_reading(),conflict_confirmed(),$ctx,$now);
conflict_same($ex['executed'],true,'judge ok settle executed');
$log=conflict_row('SELECT * FROM autopilot_log WHERE id=?',[$ex['decision_id']]);
$inputs=molavi_domain_decode($log['inputs_json'],[]);
conflict_same($inputs['judge']['verdict'],'ok','judge ok recorded in inputs');
conflict_same($log['verdict'],'ok','judge ok on log row');
$GLOBALS['gemini_verdict']=null;

// --- Slice 2: a judge 'ok' alone never settles a case that fails the
// deterministic bar — negative control.
conflict_reset_all();
$GLOBALS['gemini_verdict']=['verdict'=>'ok','reason'=>'به نظر درست می‌رسد.'];
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
conflict_same($d['outcome'],'open','judge ok no-check still open');
$r=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
$ex=conflict_execute($r['conflict_id'],conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
conflict_same($ex['executed'],false,'judge ok alone never settles');
conflict_same($ex['code'],'no_link_check','judge ok alone skip reason');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'judge ok alone sheet unchanged');
conflict_same(conflict_count('supplier_price_evidence'),0,'judge ok alone no evidence');
conflict_same(conflict_count('jobs'),0,'judge ok alone no job');
$GLOBALS['gemini_verdict']=null;

// --- Slice 2: reversal restores the prior price and blocks re-adoption.
conflict_reset_all();
conflict_seed_link_check(['checked_at'=>(int)$now-3600]);
$ctx=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['checked_at'=>(int)$now-3600])]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
$r=conflict_record($d,conflict_reading(),conflict_confirmed(),$ctx,$now);
$ex=conflict_execute($r['conflict_id'],conflict_reading(),conflict_confirmed(),$ctx,$now);
conflict_same($ex['executed'],true,'reversal setup settled');
$rev=conflict_reverse($r['conflict_id'],'wp:7',$now+60);
conflict_same($rev['reversed'],true,'reversal reversed');
conflict_same($rev['idempotent'],false,'reversal not idempotent first run');
conflict_same($rev['price'],85000,'reversal price 85000');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'reversal sheet sale 85000');
conflict_same((int)conflict_sheet_value('Previous Sale Price'),75000,'reversal sheet previous 75000');
$ev=conflict_row('SELECT * FROM supplier_price_evidence WHERE offer_id=?',['prod-beer-167421']);
conflict_same($ev['source_revision'],'rev-15','reversal evidence revision rev-15');
conflict_same($ev['method'],'auto','reversal evidence method auto');
conflict_same(conflict_count_where("SELECT COUNT(*) c FROM auto99_overrides WHERE product_id=? AND rejected_value='75000'",['prod-beer-167421']),3,'reversal three override rows');
$row=conflict_row('SELECT * FROM message_conflicts WHERE conflict_id=?',[$r['conflict_id']]);
conflict_same($row['state'],'open','reversal row open again');
$overCtx=conflict_ctx(['now'=>$now+60,'overridden'=>true,'link_check'=>conflict_link(['checked_at'=>(int)$now])]);
$d2=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$overCtx);
conflict_same($d2['skip_reason'],'owner_override','reversal blocks re-adoption in decide');
$ex2=conflict_execute($r['conflict_id'],conflict_reading(),conflict_confirmed(),$overCtx,$now+60);
conflict_same($ex2['executed'],false,'reversal re-execute refused');
conflict_same($ex2['code'],'owner_override','reversal re-execute code');
$calls=$GLOBALS['sheet_write_calls'];
$rev2=conflict_reverse($r['conflict_id'],'wp:7',$now+120);
conflict_same($rev2['reversed'],true,'reversal twice reversed');
conflict_same($rev2['idempotent'],true,'reversal twice idempotent');
conflict_same($GLOBALS['sheet_write_calls'],$calls,'reversal twice no extra sheet write');

// --- Slice 2: owner accept (no link check needed — the owner decides).
conflict_reset_all();
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
$r=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
conflict_same($r['state'],'open','owner accept starts open');
$oa=conflict_owner($r['conflict_id'],'accept_detected','wp:7',$now+120,['detected'=>conflict_reading(),'confirmed'=>conflict_confirmed(),'woo_product_id'=>12345,'case_id'=>'ai:beer7218']);
conflict_same($oa['resolved'],true,'owner accept resolved');
conflict_same($oa['price'],75000,'owner accept price 75000');
conflict_same((int)conflict_sheet_value('Sale Price'),75000,'owner accept sheet sale 75000');
conflict_same((int)conflict_sheet_value('Previous Sale Price'),85000,'owner accept sheet previous 85000');
$dec=conflict_row('SELECT * FROM ai_confirmation_decisions WHERE decision_id=?',[$oa['decision_id']]);
conflict_same($dec['choice'],'confirm','owner accept decision confirm');
conflict_same($dec['actor_id'],'wp:7','owner accept decision actor');
$fields=molavi_domain_decode($dec['fields_json'],[]);
conflict_same($fields['sale_price'],75000,'owner accept decision fields price');
$ev=conflict_row('SELECT * FROM supplier_price_evidence WHERE offer_id=?',['prod-beer-167421']);
conflict_same($ev['method'],'manual','owner accept evidence manual');
conflict_same($ev['verified_by'],'wp:7','owner accept evidence actor');
$choice=conflict_row('SELECT * FROM product_message_choices WHERE woo_product_id=? AND offer_id=?',[12345,'offer-7218']);
conflict_same($choice['state'],'used','owner accept choice used');
conflict_same(conflict_count_where('SELECT COUNT(*) c FROM jobs WHERE id=?',['publish:conflict-owner-accept:'.$r['conflict_id']]),1,'owner accept publish job');
$row=conflict_row('SELECT * FROM message_conflicts WHERE conflict_id=?',[$r['conflict_id']]);
conflict_same($row['state'],'owner_resolved','owner accept row owner_resolved');
conflict_same($row['decided_by'],'wp:7','owner accept decided_by owner');
// Owner accept is reversible through the same path.
$rev=conflict_reverse($r['conflict_id'],'wp:7',$now+180);
conflict_same($rev['reversed'],true,'owner accept reversible');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'owner accept reversal sheet 85000');
conflict_same(conflict_count_where("SELECT COUNT(*) c FROM auto99_overrides WHERE product_id=? AND rejected_value='75000'",['prod-beer-167421']),3,'owner accept reversal blocks value');
// An auto-settle must not overwrite an owner resolution.
$ex=conflict_execute($r['conflict_id'],conflict_reading(),conflict_confirmed(),$ctx,$now+180);
conflict_same($ex['executed'],false,'execute after owner reversal stays refused by override');
conflict_same($ex['code'],'owner_override','execute after owner reversal code');

// --- Slice 2: owner keep-confirmed — no price change, detected blocked.
conflict_reset_all();
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
$r=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
$ok=conflict_owner($r['conflict_id'],'keep_confirmed','wp:7',$now+120,['detected'=>conflict_reading(),'confirmed'=>conflict_confirmed(),'woo_product_id'=>12345,'case_id'=>'ai:beer7218']);
conflict_same($ok['resolved'],true,'owner keep resolved');
conflict_same($ok['price'],85000,'owner keep price 85000');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'owner keep sheet unchanged');
conflict_same($GLOBALS['sheet_write_calls'],0,'owner keep no sheet write');
conflict_same(conflict_count('supplier_price_evidence'),0,'owner keep no evidence');
conflict_same(conflict_count('jobs'),0,'owner keep no publish job');
conflict_same(conflict_count_where("SELECT COUNT(*) c FROM auto99_overrides WHERE product_id=? AND rejected_value='75000'",['prod-beer-167421']),3,'owner keep blocks detected');
$dec=conflict_row('SELECT * FROM ai_confirmation_decisions WHERE decision_id=?',[$ok['decision_id']]);
$fields=molavi_domain_decode($dec['fields_json'],[]);
conflict_same($fields['sale_price'],85000,'owner keep decision fields confirmed price');
$row=conflict_row('SELECT * FROM message_conflicts WHERE conflict_id=?',[$r['conflict_id']]);
conflict_same($row['state'],'owner_resolved','owner keep row owner_resolved');
$rev=conflict_reverse($r['conflict_id'],'wp:7',$now+180);
conflict_same($rev['reversed'],false,'owner keep reversal nothing to restore');
conflict_same($rev['reason'],'nothing_to_restore','owner keep reversal reason');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'owner keep reversal sheet unchanged');

// --- Slice 2: third price and deleted post never settle, even via execute.
conflict_reset_all();
$ctx=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['live_price'=>'90000','checked_at'=>(int)$now-3600])]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
$r=conflict_record($d,conflict_reading(),conflict_confirmed(),$ctx,$now);
$ex=conflict_execute($r['conflict_id'],conflict_reading(),conflict_confirmed(),$ctx,$now);
conflict_same($ex['executed'],false,'third price execute refused');
conflict_same($ex['code'],'third_price','third price execute code');
conflict_same(conflict_count('supplier_price_evidence'),0,'third price no evidence');
conflict_same(conflict_count('jobs'),0,'third price no job');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'third price sheet unchanged');
$row=conflict_row('SELECT * FROM message_conflicts WHERE conflict_id=?',[$r['conflict_id']]);
conflict_same($row['state'],'open','third price stays open');
conflict_reset_all();
$ctx=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['outcome'=>'uncheckable','reason_code'=>'post_not_found','live_price'=>'','checked_at'=>(int)$now-3600])]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
$r=conflict_record($d,conflict_reading(),conflict_confirmed(),$ctx,$now);
$ex=conflict_execute($r['conflict_id'],conflict_reading(),conflict_confirmed(),$ctx,$now);
conflict_same($ex['executed'],false,'deleted post execute refused');
conflict_same($ex['code'],'deleted_post','deleted post execute code');
conflict_same(conflict_count('supplier_price_evidence'),0,'deleted post no evidence');
conflict_same(conflict_count('jobs'),0,'deleted post no job');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'deleted post sheet unchanged');

// --- Slice 2: aggregated reads — unresolved + auto-settled-since, §(d) shape.
conflict_reset_all();
$openReading=conflict_reading(['price'=>76000,'offer_id'=>'offer-7219','message_id'=>'7219','revision'=>'rev-7219']);
$d1=molavi_domain_conflict_decide($openReading,conflict_confirmed(),conflict_ctx(['now'=>$now]));
$r1=conflict_record($d1,$openReading,conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
conflict_same($r1['state'],'open','reads open recorded');
conflict_seed_link_check(['checked_at'=>(int)$now-3600]);
$ctx2=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['checked_at'=>(int)$now-3600])]);
$d2=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx2);
$r2=conflict_record($d2,conflict_reading(),conflict_confirmed(),$ctx2,$now);
conflict_same($r2['state'],'auto_settled','reads settled recorded');
$ex=conflict_execute($r2['conflict_id'],conflict_reading(),conflict_confirmed(),$ctx2,$now);
conflict_same($ex['executed'],true,'reads settled executed');
$unresolved=conflict_unresolved();
conflict_same(count($unresolved),1,'reads one unresolved');
conflict_same($unresolved[0]['product_id'],'prod-beer-167421','reads unresolved product');
conflict_same($unresolved[0]['kind'],'price_detected_vs_confirmed','reads unresolved kind');
conflict_same($unresolved[0]['old_price'],85000,'reads unresolved old');
conflict_same($unresolved[0]['new_price'],76000,'reads unresolved new');
conflict_same(round((float)$unresolved[0]['change_ratio'],4),0.1059,'reads unresolved ratio');
conflict_same($unresolved[0]['code'],'no_link_check','reads unresolved code');
conflict_same($unresolved[0]['evidence_refs']['link_check'],'','reads unresolved link ref empty');
conflict_same($unresolved[0]['decided_by'],'','reads unresolved decided_by empty');
$settled=conflict_settled_since($now-3600);
conflict_same(count($settled),1,'reads one settled since');
conflict_same($settled[0]['new_price'],75000,'reads settled new price');
conflict_same($settled[0]['decided_by'],'system:conflict','reads settled decided_by');
conflict_check($settled[0]['reversal']!=='','reads settled reversal present');
$none=conflict_settled_since($now+3600);
conflict_same(count($none),0,'reads none settled after now');

// --- Slice 3 helpers.
function conflict_digest(?float $since=null,int $limit=10,?float $now=null): array {
    return molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflict_digest($db,$since,[],$limit,$now));}
function conflict_tick(float $now): array {return molavi_domain_conflict_tick($now,'test');}
function conflict_attach(array $items,array $ambiguous=[]): array {
    return molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflict_attach_cards($items,$db,$ambiguous));}
function conflict_for_product(string $productId): array {
    return molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflicts_for_product($db,$productId));}
function conflict_sheet_record(): array {return molavi_domain_records($GLOBALS['fake_sheet'])[0];}
function conflict_api_get(): array {return molavi_domain_autopilot_api('GET',[],null,'wp:7');}
function conflict_api_post(array $body): array {return molavi_domain_autopilot_api('POST',[],$body,'wp:7');}
// Four-row digest fixture: one owner-queue (third price), one skipped
// (no link check), one skipped ledger-only (within tolerance), one
// auto-settled (fresh check confirms the detected price, executed).
function conflict_digest_fixture(float $now): array {
    conflict_reset_all();
    $thirdD=conflict_reading(['offer_id'=>'offer-7219','message_id'=>'7219','revision'=>'rev-7219']);
    $d=molavi_domain_conflict_decide($thirdD,conflict_confirmed(),
        conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['live_price'=>'90000','source_revision'=>'rev-7219','checked_at'=>(int)$now-3600])]));
    $third=conflict_record($d,$thirdD,conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
    $noCheckD=conflict_reading(['offer_id'=>'offer-7220','message_id'=>'7220','revision'=>'rev-7220']);
    $d=molavi_domain_conflict_decide($noCheckD,conflict_confirmed(),conflict_ctx(['now'=>$now]));
    $noCheck=conflict_record($d,$noCheckD,conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
    $ledgerD=conflict_reading(['price'=>84000,'offer_id'=>'offer-7221','message_id'=>'7221','revision'=>'rev-7221']);
    $d=molavi_domain_conflict_decide($ledgerD,conflict_confirmed(),conflict_ctx(['now'=>$now]));
    $ledger=conflict_record($d,$ledgerD,conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
    conflict_seed_link_check(['checked_at'=>(int)$now-3600]);
    $ctx=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['checked_at'=>(int)$now-3600])]);
    $d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
    $settled=conflict_record($d,conflict_reading(),conflict_confirmed(),$ctx,$now);
    $ex=conflict_execute($settled['conflict_id'],conflict_reading(),conflict_confirmed(),$ctx,$now);
    if(!$ex['executed'])throw new RuntimeException('fixture settle failed');
    return ['third'=>$third['conflict_id'],'no_check'=>$noCheck['conflict_id'],'ledger'=>$ledger['conflict_id'],'settled'=>$settled['conflict_id']];
}

// --- Slice 3 negative control: the new functions exist (fails on the
// slice-2 base, where none of them exist).
foreach(['molavi_domain_conflict_digest','molavi_domain_conflict_tick','molavi_domain_conflicts_for_product','molavi_domain_conflict_attach_cards','molavi_domain_conflict_card_entry','molavi_domain_conflict_owner_readings','molavi_domain_conflict_skip_code','molavi_domain_conflict_is_owner_action'] as $fn)
    conflict_check(function_exists($fn),'slice3 function exists/'.$fn);

// --- Slice 3: aggregated digest — shape, sections, entries.
$fixture=conflict_digest_fixture($now);
$dg=conflict_digest(null,10,$now);
conflict_same($dg['since_source'],'none','digest first since_source none');
conflict_same($dg['last_digest_date'],null,'digest first last_digest_date null');
conflict_same($dg['total_new'],4,'digest total_new 4');
conflict_same($dg['count'],4,'digest count 4');
conflict_same($dg['omitted'],0,'digest omitted 0');
conflict_same($dg['limit'],10,'digest limit 10');
conflict_check(isset($dg['sections']['auto_settled']),'digest auto_settled section present');
conflict_check(isset($dg['sections']['unresolved']),'digest unresolved section present');
conflict_check(isset($dg['sections']['skipped']),'digest skipped section present');
conflict_same($dg['sections']['auto_settled']['total_new'],1,'digest settled total 1');
conflict_same($dg['sections']['unresolved']['total_new'],1,'digest unresolved total 1');
conflict_same($dg['sections']['skipped']['total_new'],2,'digest skipped total 2');
$settledEntry=$dg['sections']['auto_settled']['entries'][0];
conflict_same($settledEntry['product_id'],'prod-beer-167421','digest settled product');
conflict_same($settledEntry['new_price'],75000,'digest settled new 75000');
conflict_same($settledEntry['old_price'],85000,'digest settled old 85000');
conflict_same($settledEntry['action'],'auto_settle','digest settled action');
conflict_same($settledEntry['section'],'auto_settled','digest settled section');
conflict_same($settledEntry['decided_by'],'system:conflict','digest settled decided_by');
conflict_check($settledEntry['reversal']!=='','digest settled reversal present');
conflict_same(molavi_domain_decode($settledEntry['reversal'],[])['prior_confirmed_price']??null,85000,'digest settled reversal prior 85000');
conflict_same($settledEntry['evidence_refs']['link_check'],'https://t.me/supplier/7218','digest settled link ref');
$unresolvedEntry=$dg['sections']['unresolved']['entries'][0];
conflict_same($unresolvedEntry['code'],'third_price','digest unresolved code third_price');
conflict_same($unresolvedEntry['action'],'owner_review','digest unresolved action owner_review');
conflict_same($unresolvedEntry['section'],'unresolved','digest unresolved section');
$skippedCodes=array_column($dg['sections']['skipped']['entries'],'code');sort($skippedCodes);
conflict_same($skippedCodes,['no_link_check','within_tolerance'],'digest skipped codes');
foreach($dg['sections']['skipped']['entries'] as $entry)
    conflict_same($entry['action'],'awaiting_evidence','digest skipped action awaiting_evidence');
conflict_same(count($dg['entries']),4,'digest flat entries 4');
conflict_same($dg['entries'][0]['section'],'auto_settled','digest flat order settled first');
conflict_same($dg['entries'][1]['section'],'unresolved','digest flat order unresolved second');

// --- Slice 3: empty sections are omitted entirely.
conflict_reset_all();
$dg=conflict_digest(null,10,$now);
conflict_same($dg['total_new'],0,'digest empty total 0');
conflict_same($dg['sections'],[],'digest empty no sections');
conflict_same($dg['entries'],[],'digest empty no entries');
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
$dg=conflict_digest(null,10,$now);
conflict_check(!isset($dg['sections']['auto_settled']),'digest omit settled when 0');
conflict_check(!isset($dg['sections']['unresolved']),'digest omit unresolved when 0');
conflict_same($dg['sections']['skipped']['total_new'],1,'digest only skipped when 1');

// --- Slice 3: omitted count (12 owner-queue conflicts, limit 10).
conflict_reset_all();
for($i=0;$i<12;$i++){
    $det=conflict_reading(['product_id'=>'prod-digest-'.$i,'product_name'=>'کالا '.$i,
        'offer_id'=>'offer-d'.$i,'message_id'=>(string)(7400+$i),'revision'=>'rev-d'.$i]);
    $con=conflict_confirmed(['product_id'=>'prod-digest-'.$i,'offer_id'=>'offer-dc'.$i,'revision'=>'rev-dc'.$i]);
    $d=molavi_domain_conflict_decide($det,$con,conflict_ctx(['now'=>$now,
        'link_check'=>conflict_link(['live_price'=>'90000','source_revision'=>'rev-d'.$i,'checked_at'=>(int)$now-3600])]));
    conflict_same($d['skip_reason'],'third_price','digest omitted fixture skip/'.$i);
    conflict_record($d,$det,$con,conflict_ctx(['now'=>$now]),$now);
}
$dg=conflict_digest(null,10,$now);
conflict_same($dg['sections']['unresolved']['total_new'],12,'digest omitted total 12');
conflict_same($dg['sections']['unresolved']['count'],10,'digest omitted count 10');
conflict_same($dg['sections']['unresolved']['omitted'],2,'digest omitted 2');
conflict_same($dg['total_new'],12,'digest omitted top total 12');
conflict_same($dg['omitted'],2,'digest omitted top omitted 2');

// --- Slice 3: watch discipline — re-lists without a watch, advances with one.
$fixture=conflict_digest_fixture($now);
$d1=conflict_digest(null,10,$now);
conflict_same($d1['sections']['auto_settled']['total_new'],1,'watch first digest settled 1');
$d2=conflict_digest(null,10,$now);
conflict_same($d2['sections']['auto_settled']['total_new'],1,'watch second digest re-lists without watch');
molavi_domain_tx('pipeline',static fn(SQLite3 $db)=>molavi_domain_conflict_record_digest_watch($db,'2026-11-30',1,3,'abc123','slice3 harness',$now+60));
$d3=conflict_digest(null,10,$now+120);
conflict_same($d3['since_source'],'watch','watch digest since_source watch');
conflict_same($d3['last_digest_date'],'2026-11-30','watch digest last date');
conflict_check(!isset($d3['sections']['auto_settled']),'watch settled section gone after watch');
conflict_same($d3['sections']['unresolved']['total_new'],1,'watch open queue still lists unresolved');
conflict_same($d3['sections']['skipped']['total_new'],2,'watch open queue still lists skipped');
conflict_seed_link_check(['checked_at'=>(int)$now+120,'source_revision'=>'rev-7222','live_price'=>'76000','offer_id'=>'offer-7222']);
$det2=conflict_reading(['price'=>76000,'offer_id'=>'offer-7222','message_id'=>'7222','revision'=>'rev-7222']);
$ctx2=conflict_ctx(['now'=>$now+180,'current_revision'=>'rev-7222',
    'link_check'=>conflict_link(['live_price'=>'76000','source_revision'=>'rev-7222','checked_at'=>(int)$now+120])]);
$d=molavi_domain_conflict_decide($det2,conflict_confirmed(),$ctx2);
conflict_same($d['outcome'],'auto_settle','watch new settle decision');
$r2=conflict_record($d,$det2,conflict_confirmed(),$ctx2,$now+180);
$ex2=conflict_execute($r2['conflict_id'],$det2,conflict_confirmed(),$ctx2,$now+180);
conflict_same($ex2['executed'],true,'watch new settle executed');
$d4=conflict_digest(null,10,$now+240);
conflict_same($d4['sections']['auto_settled']['total_new'],1,'watch new settle listed after watch');
conflict_same($d4['sections']['auto_settled']['entries'][0]['new_price'],76000,'watch new settle price 76000');

// --- Slice 3: per-card payload — unique match only, absent on ambiguous.
conflict_reset_all();
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
$cardR=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
$attached=conflict_attach([['product_id'=>'prod-beer-167421','product_name'=>'آب جو بلک لیبل، ۱۲ عددی'],
    ['product_id'=>'prod-other','product_name'=>'دیگر']]);
conflict_check(isset($attached[0]['message_conflicts']),'card payload carries conflicts on unique match');
conflict_same(count($attached[0]['message_conflicts']),1,'card payload one conflict');
$cardEntry=$attached[0]['message_conflicts'][0];
conflict_same($cardEntry['conflict_id'],$cardR['conflict_id'],'card entry id');
conflict_same($cardEntry['old_price'],85000,'card entry old 85000');
conflict_same($cardEntry['new_price'],75000,'card entry new 75000');
conflict_same($cardEntry['code'],'no_link_check','card entry code');
conflict_same($cardEntry['detected_message_id'],'7218','card entry detected message 7218');
conflict_same($cardEntry['confirmed_message_id'],'15','card entry confirmed message 15');
conflict_same($cardEntry['link_check_outcome'],'','card entry no check outcome empty');
conflict_same($cardEntry['source_deleted'],false,'card entry not deleted');
conflict_check(!array_key_exists('message_conflicts',$attached[1]),'card payload absent without conflicts');
$dup=conflict_attach([['product_id'=>'prod-beer-167421'],['product_id'=>'prod-beer-167421']]);
conflict_check(!array_key_exists('message_conflicts',$dup[0]),'card payload absent on duplicate product_id in payload');
conflict_check(!array_key_exists('message_conflicts',$dup[1]),'card payload absent on duplicate product_id in payload 2');
$amb=conflict_attach([['product_id'=>'prod-beer-167421']],['prod-beer-167421']);
conflict_check(!array_key_exists('message_conflicts',$amb[0]),'card payload absent on ambiguous list');
$single=conflict_for_product('prod-beer-167421');
conflict_same(count($single),1,'card for_product one');
conflict_same(conflict_for_product('prod-other'),[],'card for_product none');
$ok=conflict_owner($cardR['conflict_id'],'keep_confirmed','wp:7',$now+120,['detected'=>conflict_reading(),'confirmed'=>conflict_confirmed(),'woo_product_id'=>12345,'case_id'=>'ai:beer7218']);
conflict_same($ok['resolved'],true,'card resolved setup');
$attached=conflict_attach([['product_id'=>'prod-beer-167421']]);
conflict_check(!array_key_exists('message_conflicts',$attached[0]),'card payload absent after owner resolve');

// --- Slice 3: tick seeds a check for a conflicted product with none,
// then does NOT settle on the uncheckable seed (no URL in the fake sheet).
conflict_reset_all();
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
$tickR=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
conflict_same(conflict_count('supplier_link_checks'),0,'tick seed starts with no check row');
$tick=conflict_tick($now);
conflict_same($tick['checked'],1,'tick seed checked 1');
conflict_same($tick['seeded'],1,'tick seed seeded 1');
conflict_same($tick['settled'],0,'tick seed settled 0');
conflict_same($tick['skipped'],1,'tick seed skipped 1');
conflict_same($tick['errors'],[],'tick seed no errors');
conflict_same(conflict_count('supplier_link_checks'),1,'tick seed check row created');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'tick seed sheet unchanged');
conflict_same(conflict_unresolved()[0]['code'],'uncheckable','tick seed skip uncheckable');
conflict_same(conflict_count_where("SELECT COUNT(*) c FROM autopilot_log WHERE action='check_seeded' AND gate='conflict'"),1,'tick seed logged check_seeded');
conflict_same(conflict_count_where("SELECT COUNT(*) c FROM autopilot_log WHERE action='tick_skip' AND gate='conflict'"),1,'tick seed logged tick_skip');
conflict_same(conflict_count('supplier_price_evidence'),0,'tick seed no evidence');
conflict_same(conflict_count('jobs'),0,'tick seed no job');

// --- Slice 3: tick settles ONLY when a fresh check confirms the detected price.
conflict_reset_all();
molavi_domain_verify_price('prod-beer-167421','rev-15','wp:7','Confirmed price evidence for tick test.',conflict_iso($now-86400),hash('sha256','tick-confirmed-evidence'),'manual');
$rev=molavi_domain_source_revision(conflict_sheet_record());
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
$tickR=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
conflict_same($tickR['state'],'open','tick settle starts open');
conflict_seed_link_check(['checked_at'=>(int)$now-3600,'source_revision'=>$rev]);
$tick=conflict_tick($now);
conflict_same($tick['checked'],1,'tick settle checked 1');
conflict_same($tick['seeded'],0,'tick settle seeded 0 (check already exists)');
conflict_same($tick['settled'],1,'tick settle settled 1');
conflict_same($tick['skipped'],0,'tick settle skipped 0');
conflict_same($tick['errors'],[],'tick settle no errors');
conflict_same((int)conflict_sheet_value('Sale Price'),75000,'tick settle sheet sale 75000');
conflict_same((int)conflict_sheet_value('Previous Sale Price'),85000,'tick settle sheet previous 85000');
$ev=conflict_row('SELECT * FROM supplier_price_evidence WHERE offer_id=?',['prod-beer-167421']);
conflict_same($ev['method'],'auto','tick settle evidence method auto');
conflict_same($ev['source_revision'],$rev,'tick settle evidence revision');
$row=conflict_row('SELECT * FROM message_conflicts WHERE conflict_id=?',[$tickR['conflict_id']]);
conflict_same($row['state'],'auto_settled','tick settle row auto_settled');
conflict_same($row['decided_by'],'system:conflict','tick settle decided_by system');
$tickReversal=molavi_domain_decode($row['reversal'],[]);
conflict_same($tickReversal['prior_confirmed_price']??null,85000,'tick settle reversal prior 85000');
conflict_same($tickReversal['confirmed_revision']??null,'rev-15','tick settle reversal confirmed revision');
conflict_same(conflict_count_where("SELECT COUNT(*) c FROM autopilot_log WHERE action='auto_settle' AND gate='conflict'"),1,'tick settle logged auto_settle');
// A tick settle is reversible through the same path.
$tickRev=conflict_reverse($tickR['conflict_id'],'wp:7',$now+60);
conflict_same($tickRev['reversed'],true,'tick settle reversible');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'tick settle reversal sheet 85000');

// --- Slice 3: tick never settles on a stale check, or a third price.
conflict_reset_all();
$rev=molavi_domain_source_revision(conflict_sheet_record());
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
$staleR=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
conflict_seed_link_check(['checked_at'=>(int)$now-25*3600,'source_revision'=>$rev]);
$tick=conflict_tick($now);
conflict_same($tick['settled'],0,'tick stale settled 0');
conflict_same($tick['skipped'],1,'tick stale skipped 1');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'tick stale sheet unchanged');
conflict_same(conflict_unresolved()[0]['code'],'stale_check','tick stale skip stale_check');
conflict_same(conflict_count('supplier_price_evidence'),0,'tick stale no evidence');
conflict_same(conflict_count('jobs'),0,'tick stale no job');
conflict_reset_all();
$rev=molavi_domain_source_revision(conflict_sheet_record());
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
$thirdR=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
conflict_seed_link_check(['checked_at'=>(int)$now-3600,'source_revision'=>$rev,'live_price'=>'90000']);
$tick=conflict_tick($now);
conflict_same($tick['settled'],0,'tick third price settled 0');
conflict_same(conflict_unresolved()[0]['code'],'third_price','tick third price skip');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'tick third price sheet unchanged');
conflict_same(conflict_count('supplier_price_evidence'),0,'tick third price no evidence');
conflict_same(conflict_count('jobs'),0,'tick third price no job');

// --- Slice 3: master gate — a live tick never auto-settles while the
// autopilot master is off (default settings here); it logs a master_off
// skip and leaves the conflict open. With master on, the same live tick
// settles. Test provenance (the settle test above) exercises the settle
// path regardless of master.
conflict_reset_all();
molavi_domain_verify_price('prod-beer-167421','rev-15','wp:7','Confirmed price evidence for master-gate test.',conflict_iso($now-86400),hash('sha256','tick-master-gate-evidence'),'manual');
$rev=molavi_domain_source_revision(conflict_sheet_record());
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
$gateR=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
conflict_same($gateR['state'],'open','master gate starts open');
conflict_seed_link_check(['checked_at'=>(int)$now-3600,'source_revision'=>$rev]);
$tickOff=molavi_domain_conflict_tick($now,'live');
conflict_same($tickOff['settled'],0,'master gate live off settled 0');
conflict_same($tickOff['skipped'],1,'master gate live off skipped 1');
conflict_same($tickOff['master_off'],1,'master gate live off master_off 1');
conflict_same($tickOff['errors'],[],'master gate live off no errors');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'master gate live off sheet unchanged');
conflict_same(conflict_unresolved()[0]['code'],'master_off','master gate live off code master_off');
conflict_same(conflict_count_where("SELECT COUNT(*) c FROM autopilot_log WHERE action='tick_skip' AND gate='conflict'"),1,'master gate live off logged tick_skip');
// A second live tick with master still off does not re-log the same skip.
$tickOff2=molavi_domain_conflict_tick($now,'live');
conflict_same($tickOff2['settled'],0,'master gate live off 2 settled 0');
conflict_same($tickOff2['master_off'],1,'master gate live off 2 master_off 1');
conflict_same(conflict_count_where("SELECT COUNT(*) c FROM autopilot_log WHERE action='tick_skip' AND gate='conflict'"),1,'master gate live off 2 no re-log');
// With master on, the same live tick settles.
$GLOBALS['options']['molavi_autopilot_settings_v1']=['master_enabled'=>true];
$tickOn=molavi_domain_conflict_tick($now,'live');
conflict_same($tickOn['settled'],1,'master gate live on settled 1');
conflict_same($tickOn['master_off'],0,'master gate live on master_off 0');
conflict_same((int)conflict_sheet_value('Sale Price'),75000,'master gate live on sheet 75000');
unset($GLOBALS['options']['molavi_autopilot_settings_v1']);

// --- Slice 3: the aggregated report through the API GET the dashboard
// loads (GET /pipeline/autopilot), the watch POST, and the card actions.
$fixture=conflict_digest_fixture($now);
$api=conflict_api_get();
conflict_same($api['conflict_digest']['total_new'],4,'api digest total 4');
conflict_same($api['conflict_digest']['sections']['auto_settled']['total_new'],1,'api digest settled 1');
conflict_same($api['conflict_digest']['sections']['unresolved']['total_new'],1,'api digest unresolved 1');
conflict_same($api['conflict_digest']['sections']['skipped']['total_new'],2,'api digest skipped 2');
$watch=conflict_api_post(['action'=>'record_conflict_digest_watch','digest_date'=>'2026-11-30','auto_settled'=>1,'open_count'=>3]);
conflict_same($watch['ok'],true,'api watch ok');
conflict_same($watch['digest_date'],'2026-11-30','api watch date');
$api2=conflict_api_get();
conflict_check(!isset($api2['conflict_digest']['sections']['auto_settled']),'api digest settled gone after watch');
conflict_same($api2['conflict_digest']['sections']['skipped']['total_new'],2,'api digest skipped still 2 after watch');
// Owner keep-confirmed through the API (card action path).
conflict_reset_all();
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
$apiR=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
$resolved=conflict_api_post(['action'=>'resolve_conflict','conflict_id'=>$apiR['conflict_id'],'choice'=>'keep_confirmed']);
conflict_same($resolved['ok'],true,'api resolve ok');
conflict_same($resolved['resolved'],true,'api resolve resolved');
conflict_same($resolved['price'],85000,'api resolve price 85000');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'api resolve sheet unchanged');
conflict_same(conflict_count_where("SELECT COUNT(*) c FROM auto99_overrides WHERE product_id=? AND rejected_value='75000'",['prod-beer-167421']),3,'api resolve blocks detected');
// One-click reversal through the API (dashboard report path).
conflict_reset_all();
conflict_seed_link_check(['checked_at'=>(int)$now-3600]);
$ctx=conflict_ctx(['now'=>$now,'link_check'=>conflict_link(['checked_at'=>(int)$now-3600])]);
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),$ctx);
$apiS=conflict_record($d,conflict_reading(),conflict_confirmed(),$ctx,$now);
$ex=conflict_execute($apiS['conflict_id'],conflict_reading(),conflict_confirmed(),$ctx,$now);
conflict_same($ex['executed'],true,'api reverse setup settled');
$reversed=conflict_api_post(['action'=>'reverse_conflict','conflict_id'=>$apiS['conflict_id']]);
conflict_same($reversed['ok'],true,'api reverse ok');
conflict_same($reversed['reversed'],true,'api reverse reversed');
conflict_same($reversed['price'],85000,'api reverse price 85000');
conflict_same((int)conflict_sheet_value('Sale Price'),85000,'api reverse sheet 85000');

// --- Slice 3: the card payload through the product-status API the
// dashboard loads (GET /pipeline/product-status-snapshots?view=current).
conflict_reset_all();
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
$statusR=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
$status=molavi_domain_status_api('GET',['view'=>'current'],null,'wp:7');
$found=null;
foreach($status['products']??[] as $product)
    if((string)($product['product_id']??'')==='prod-beer-167421')$found=$product;
conflict_check($found!==null,'status api product present');
conflict_check(isset($found['message_conflicts']),'status api carries message_conflicts');
conflict_same(count($found['message_conflicts']),1,'status api one conflict');
conflict_same($found['message_conflicts'][0]['conflict_id'],$statusR['conflict_id'],'status api conflict id');
conflict_same($found['message_conflicts'][0]['code'],'no_link_check','status api conflict code');

// --- Slice 3: the tick hook — the conflict tick runs inside the real
// autopilot tick (no new scheduler). g5/g4 fail here on the fake sheet
// (no Offers rows for the rules to read); the tick contains those
// failures per gate and still runs the conflict step, so only the
// conflict summary is asserted.
conflict_reset_all();
$d=molavi_domain_conflict_decide(conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]));
$hookR=conflict_record($d,conflict_reading(),conflict_confirmed(),conflict_ctx(['now'=>$now]),$now);
$GLOBALS['options']['molavi_state_active']=true;
$hookSummary=molavi_domain_autopilot_tick($now,'test');
unset($GLOBALS['options']['molavi_state_active']);
conflict_same($hookSummary['ok'],true,'tick hook autopilot tick ok');
conflict_same($hookSummary['conflict']['checked']??null,1,'tick hook conflict checked 1');
conflict_same($hookSummary['conflict']['seeded']??null,1,'tick hook conflict seeded 1');
conflict_same($hookSummary['conflict']['settled']??null,0,'tick hook conflict settled 0');
conflict_same(conflict_count('supplier_link_checks'),1,'tick hook check row seeded');

foreach(glob($root.'/*') as $file)unlink($file);rmdir($root);echo 'PASS native message conflicts '.$count." checks\n";
