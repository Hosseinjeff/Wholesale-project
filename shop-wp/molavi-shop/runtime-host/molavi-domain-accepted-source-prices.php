<?php
/** Plugin Name: Molavi Accepted Supplier Post Price Authority */
declare(strict_types=1);
defined('ABSPATH') || exit;

function molavi_domain_accepted_price_watch_ensure(SQLite3 $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS accepted_price_watches (
        product_id TEXT PRIMARY KEY, offer_id TEXT NOT NULL, post_key TEXT NOT NULL,
        reference_id TEXT NOT NULL, snapshot_id TEXT NOT NULL, requested_at INTEGER NOT NULL,
        catalogue_price INTEGER NOT NULL, state TEXT NOT NULL, baseline_text TEXT NOT NULL,
        source_checked_at INTEGER NOT NULL DEFAULT 0, plan TEXT, applied_at INTEGER,
        regular_price INTEGER NOT NULL DEFAULT 0
    )");
}

function molavi_domain_accepted_price_post_key(string $url): string {
    $parsed=molavi_domain_supplier_link_check_url(trim($url));
    return ($parsed['kind']??'')==='telegram'
        ?strtolower($parsed['channel']).':'.$parsed['message_id']:'';
}

/** A check can only stand for the accepted offer, on its current price revision. */
function molavi_domain_accepted_price_current_check(array $product, ?array $check): bool {
    if(!$check)return false;
    $offer=(string)($product['Latest Offer ID']??'');
    $revision=molavi_domain_source_revision($product);
    $url=(string)($product['Source Post URL']??'');
    $key=molavi_domain_accepted_price_post_key((string)($check['url']??''));
    return $offer!==''&&$revision!==''&&$key!==''
        &&($check['offer_id']??null)===$offer&&($check['source_revision']??null)===$revision
        &&($url===''||molavi_domain_accepted_price_post_key($url)===$key);
}

function molavi_domain_accepted_price_watch_request(array $product,string $reference,string $snapshot,int $price,int $now): bool {
    $id=(string)($product['Product ID']??'');
    $offer=(string)($product['Latest Offer ID']??'');
    $text=trim((string)($product['Original Message']??''));
    $url=trim((string)($product['Source Post URL']??''));
    $cost=molavi_domain_positive_price($product['Sale Price']??null);
    if($id===''||$offer===''||$text===''||$cost<=0||$price<=$cost||$reference===''||$snapshot===''
        ||($url!==''&&molavi_domain_accepted_price_post_key($url)===''))return false;
    return molavi_domain_tx('pipeline',static function(SQLite3 $db)use($product,$id,$offer,$text,$reference,$snapshot,$price,$now):bool {
        molavi_domain_accepted_price_watch_ensure($db);
        $check=molavi_domain_supplier_link_check_row($db,$id);
        $post=molavi_domain_accepted_price_post_key((string)($product['Source Post URL']??''));
        if($post===''&&molavi_domain_accepted_price_current_check($product,$check))$post=molavi_domain_accepted_price_post_key($check['url']);
        $watch=molavi_domain_row($db,'SELECT * FROM accepted_price_watches WHERE product_id=?',[$id]);
        if($watch){
            $samePost=$post!==''&&$post===$watch['post_key'];
            $sameOffer=$offer===$watch['offer_id']&&($post===''||$watch['post_key']===''||$samePost);
            if($samePost||$sameOffer){
                if($watch['state']==='watching'||$watch['snapshot_id']===$snapshot)return true;
                if($watch['plan']!==null&&($product['Reference Snapshot ID']??'')===$watch['snapshot_id'])
                    return true; // Finalize an already written catalog adoption.
            }
        }
        molavi_domain_sql($db,"INSERT OR REPLACE INTO accepted_price_watches
            (product_id,offer_id,post_key,reference_id,snapshot_id,requested_at,catalogue_price,state,baseline_text)
            VALUES(?,?,?,?,?,?,?,'pending',?)",[$id,$offer,$post,$reference,$snapshot,$now,$price,$text]);
        if($check&&molavi_domain_accepted_price_current_check($product,$check)&&$check['lease']===null)
            molavi_domain_sql($db,'UPDATE supplier_link_checks SET next_at=MIN(next_at,?) WHERE product_id=?',[$now,$id]);
        return true;
    });
}

/** Decide from the completed Telegram receipt, never from preserved evidence of an unsuccessful reread. */
function molavi_domain_accepted_price_plan(array $watch,array $product,?array $check,int $now): ?array {
    if(!molavi_domain_accepted_price_current_check($product,$check)||!empty($check['lease'])
        ||!empty($check['consecutive_failures'])||empty($check['route'])||empty($check['live_text']))return null;
    $post=molavi_domain_accepted_price_post_key($check['url']);
    $at=(int)($check['checked_at']??0);
    if($at<=(int)$watch['requested_at']||$at<=(int)$watch['source_checked_at']||$at>$now||$at+86400<=$now
        ||($watch['post_key']!==''&&$watch['post_key']!==$post)
        ||($watch['post_key']===''&&$check['offer_id']!==$watch['offer_id'])
        ||trim((string)$check['stored_message'])!==trim((string)$watch['baseline_text']))return null;

    $cost=molavi_domain_positive_price($product['Sale Price']??null);
    $regular=molavi_domain_positive_price($product['Consumer Price']??null);
    $live=(string)$check['live_text'];
    $plan=['at'=>$at,'post'=>$post,'offer'=>$check['offer_id'],'text'=>$live,
        'original'=>hash('sha256',(string)($product['Original Message']??'')),
        'revision'=>$check['source_revision'],'cost'=>$cost,'regular'=>$regular,
        'old_cost'=>$cost,'old_regular'=>$regular,'origin'=>'telegram',
        'regular_proven'=>$regular>0&&$regular===(int)$watch['regular_price']];
    if($check['outcome']==='unchanged'&&$check['reason_code']==='identical'){
        if($watch['state']==='following')return null;
        // Slice B standing rule: Rezvan is a supplier; an unchanged
        // post proves the POST's own prices, never the catalogue
        // price. The catalogue candidate is supply evidence only and
        // must not become the regular price here.
        return array_replace($plan,['regular_proven'=>$regular>0]);
    }
    if(!in_array($check['outcome'],['changed','unchanged'],true))return null;
    $beforeSpec=$afterSpec=[];
    $name=(string)($product['Product Name']??'');
    $before=molavi_domain_supplier_item_prices($watch['baseline_text'],$name,$beforeSpec,true);
    $after=molavi_domain_supplier_item_prices($live,$name,$afterSpec,true);
    if(!$beforeSpec||$beforeSpec!==$afterSpec)return null;
    $newCost=$check['reason_code']==='price_changed'?molavi_domain_positive_price($check['live_price']):$cost;
    if($newCost<=0)return null;
    $values=array_keys($after['consumer']??[]);
    $newRegular=count($values)===1?(int)$values[0]:$regular;
    if(count($values)>1||($newRegular>0&&$newRegular<=$newCost))return null;
    if($newCost===$cost&&$newRegular===$regular&&count($values)!==1)return null;
    return array_replace($plan,['cost'=>$newCost,'regular'=>$newRegular,'regular_proven'=>count($values)===1]);
}

function molavi_domain_accepted_price_watches(SQLite3 $db): array {
    if(!molavi_domain_row($db,"SELECT 1 FROM sqlite_master WHERE type='table' AND name='accepted_price_watches'"))return [];
    return array_column(molavi_domain_rows($db,'SELECT * FROM accepted_price_watches ORDER BY requested_at,product_id'),null,'product_id');
}

function molavi_domain_accepted_price_watch(SQLite3 $db,string $id): ?array {
    if(!molavi_domain_row($db,"SELECT 1 FROM sqlite_master WHERE type='table' AND name='accepted_price_watches'"))return null;
    return molavi_domain_row($db,'SELECT * FROM accepted_price_watches WHERE product_id=?',[$id]);
}

function molavi_domain_accepted_price_deadline(array $product,int $price): int {
    $id=(string)($product['Product ID']??'');
    if($id===''||$price<=0)return 0;
    $watch=molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_accepted_price_watch($db,$id));
    $url=(string)($product['Source Post URL']??'');
    if(!$watch||$watch['state']!=='watching'||$watch['offer_id']!==($product['Latest Offer ID']??null)
        ||($url!==''&&$watch['post_key']!==molavi_domain_accepted_price_post_key($url))
        ||(int)$watch['regular_price']!==$price)return 0;
    return (int)$watch['source_checked_at']+14*86400;
}

/** Keep a prepared write durable until Sheets, the price evidence and the notice agree. */
function molavi_domain_accepted_price_apply(string $id,string $activeSnapshot,int $now): bool {
    return molavi_domain_lock('publication',static function()use($id,$activeSnapshot,$now):bool {
        $tables=molavi_domain_sheets(['Products','Offers'],true,true);
        $rows=molavi_domain_records($tables['Products']);
        $index=molavi_domain_find_product($rows,$id);
        if($index===null)return false;
        $record=$rows[$index];
        $offerId=(string)($record['Latest Offer ID']??'');
        $offers=array_values(array_filter(molavi_domain_records($tables['Offers']),
            static fn($row)=>($row['Offer ID']??null)===$offerId));
        if($offerId===''||count($offers)!==1||empty($record['Original Message'])
            ||($offers[0]['Original Message']??null)!==$record['Original Message']
            ||($offers[0]['Channel Username']??null)!==($record['Channel Username']??null)
            ||in_array(($record['Status']??''),['not_product','skipped'],true)
            ||molavi_domain_stock_status($record['Stock Status']??null)==='Out of Stock')return false;
        [$watch,$check,$saved]=molavi_domain_read('pipeline',static fn(SQLite3 $db)=>[
            molavi_domain_row($db,'SELECT * FROM accepted_price_watches WHERE product_id=?',[$id]),
            molavi_domain_supplier_link_check_row($db,$id),
            molavi_domain_row($db,'SELECT source_revision,verified_at FROM supplier_price_evidence WHERE offer_id=?',[$id]),
        ]);
        if(!$watch||!$check)return false;
        $post=molavi_domain_accepted_price_post_key((string)($check['url']??''));
        if($watch['offer_id']!==$offerId&&molavi_domain_accepted_price_current_check($record,$check)){
            // A newly accepted source is authoritative. An accepted edit of
            // the same post keeps the existing watch and its catalog history.
            if($watch['post_key']!==''&&$post===$watch['post_key']){
                molavi_domain_tx('pipeline',static fn(SQLite3 $db)=>molavi_domain_sql($db,
                    'UPDATE accepted_price_watches SET offer_id=?,baseline_text=?,requested_at=?,plan=NULL WHERE product_id=?',
                    [$offerId,trim((string)$record['Original Message']),$now,$id]));
                if($check['lease']===null)molavi_domain_tx('pipeline',static fn(SQLite3 $db)=>molavi_domain_sql($db,
                    'UPDATE supplier_link_checks SET next_at=MIN(next_at,?) WHERE product_id=?',[$now+1,$id]));
            }else{
                molavi_domain_tx('pipeline',static function(SQLite3 $db)use($id,$offerId,$post,$record,$watch,$now):void {
                    molavi_domain_sql($db,"INSERT OR REPLACE INTO accepted_price_watches
                        (product_id,offer_id,post_key,reference_id,snapshot_id,requested_at,catalogue_price,state,baseline_text)
                        VALUES(?,?,?,?,?,?,0,'following',?)",
                        [$id,$offerId,$post,(string)($record['Reference Match ID']??''),$watch['snapshot_id'],$now,trim((string)$record['Original Message'])]);
                    molavi_domain_sql($db,'UPDATE supplier_link_checks SET next_at=MIN(next_at,?) WHERE product_id=? AND lease IS NULL',[$now+1,$id]);
                });
            }
            return false;
        }
        $plan=$watch['plan']!==null?molavi_domain_decode($watch['plan']):null;
        if($plan===null){
            $plan=molavi_domain_accepted_price_plan($watch,$record,$check,$now);
            if(!$plan||($plan['origin']==='catalogue'&&($watch['snapshot_id']!==$activeSnapshot
                    ||($record['Reference Match ID']??'')!==$watch['reference_id']
                    ||!in_array($record['Reference Approval State']??'',MOLAVI_REGULAR_PRICE_SYNC_REFERENCE_STATES,true))))return false;
            molavi_domain_tx('pipeline',static fn(SQLite3 $db)=>molavi_domain_sql($db,
                'UPDATE accepted_price_watches SET plan=? WHERE product_id=? AND plan IS NULL',[molavi_domain_json($plan),$id]));
        }
        if($plan['offer']!==$offerId||$post!==$plan['post']
            ||$plan['original']!==hash('sha256',(string)$record['Original Message'])
            ||($plan['origin']==='catalogue'&&$watch['snapshot_id']!==$activeSnapshot
                &&($record['Reference Snapshot ID']??'')!==$watch['snapshot_id']))return false;
        $actualCost=molavi_domain_positive_price($record['Sale Price']??null);
        $actualRegular=molavi_domain_positive_price($record['Consumer Price']??null);
        if(!in_array($actualCost,[$plan['old_cost'],$plan['cost']],true)
            ||!in_array($actualRegular,[$plan['old_regular'],$plan['regular']],true))return false;
        $alreadyWritten=($plan['cost']!==$plan['old_cost']&&$actualCost===$plan['cost'])
            ||($plan['regular']!==$plan['old_regular']&&$actualRegular===$plan['regular']);
        $savedAt=molavi_domain_timestamp($saved['verified_at']??null)??0;
        if(!$alreadyWritten&&((int)$check['checked_at']>$plan['at']||!empty($check['consecutive_failures'])
                ||($plan['cost']!==$plan['old_cost']&&$savedAt>$plan['at']))){
            molavi_domain_tx('pipeline',static fn(SQLite3 $db)=>molavi_domain_sql($db,
                'UPDATE accepted_price_watches SET plan=NULL,source_checked_at=MAX(source_checked_at,?) WHERE product_id=?',
                [$plan['at'],$id]));
            return false;
        }
        $fields=[];
        if($actualCost!==$plan['cost'])$fields=['Sale Price'=>$plan['cost'],'Previous Sale Price'=>$actualCost];
        if($actualRegular!==$plan['regular'])$fields+=['Consumer Price'=>$plan['regular'],'Previous Consumer Price'=>$actualRegular];
        if($fields)$fields['Price Changed At']=gmdate('c',$plan['at']);
        if($plan['origin']==='catalogue'){
            $fields+=['Reference Snapshot ID'=>$watch['snapshot_id'],'Reference Approval State'=>'approved_auto_adopted',
                'Reference Price Checked At'=>gmdate('c',$plan['at']),'Reference Review Reason'=>''];
        }
        if($fields){
            $headers=$tables['Products'][0];
            if(array_diff(array_keys($fields),$headers))molavi_domain_fail('sheet_header_missing',409);
            molavi_domain_sheet_fields('Products',$index+2,$headers,$fields);
            $fresh=molavi_domain_records(molavi_domain_sheets(['Products'],true,true)['Products']);
            $record=$fresh[$index]??[];
            if(($record['Product ID']??null)!==$id||($record['Latest Offer ID']??null)!==$offerId)
                molavi_domain_fail('accepted_price_receipt_mismatch',503);
            foreach($fields as $field=>$value)if(!molavi_domain_cells_equal($field,$record[$field]??null,$value))
                molavi_domain_fail('accepted_price_receipt_mismatch',503);
        }
        if($plan['origin']==='catalogue'){
            $eventId=substr(molavi_domain_hash([$id,$offerId,$watch['snapshot_id'],$plan['at'],'accepted_post_catalogue']),0,32);
            $price=(int)$plan['regular'];
            $old=(int)$plan['old_regular'];
            $ratio=$old>0?($price-$old)/$old:null;
            molavi_domain_tx('reference',static fn(SQLite3 $db)=>molavi_domain_sql($db,
                'INSERT OR IGNORE INTO reference_match_events
                (id,product_id,offer_id,title,kind,source,old_reference_id,new_reference_id,old_price,new_price,change_ratio,code,occurred_at,publish_pending)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,0)',
                [$eventId,$id,$offerId,$record['Product Name']??'','price_changed','catalog',$watch['reference_id'],$watch['reference_id'],
                    $old?:null,$price,$ratio,'outside_margin_auto_adopted',$plan['at']]));
        }
        molavi_domain_tx('pipeline',static function(SQLite3 $db)use($id,$offerId,$plan,$record,$fields,$saved,$savedAt,$now):void {
            $revision=molavi_domain_source_revision($record);
            $sameNewerReceipt=$savedAt>$plan['at']&&($saved['source_revision']??null)===$revision;
            if($plan['cost']!==$plan['old_cost']&&!$sameNewerReceipt){
                $ref=molavi_domain_supplier_link_check_ref($id,$plan['at']);
                // Keep the supplier evidence and the Woo job in the same receipt.
                molavi_domain_verify_price_in_transaction($db,$id,$revision,'system:accepted-post',
                    'Verified supplier amount from the current accepted Telegram post · '.$ref,
                    gmdate('c',$plan['at']),molavi_domain_hash(['accepted-post',$ref,$plan['post'],$revision]),'auto');
            }
            molavi_domain_sql($db,"UPDATE accepted_price_watches SET state='watching',post_key=?,offer_id=?,baseline_text=?,
                source_checked_at=?,applied_at=?,regular_price=?,plan=NULL WHERE product_id=?",
                [$plan['post'],$offerId,$plan['text'],$plan['at'],$now,$plan['regular_proven']?$plan['regular']:0,$id]);
            if($fields||$plan['cost']!==$plan['old_cost']||$plan['regular']!==$plan['old_regular'])
                molavi_domain_queue_in_transaction($db,'publish','accepted-post:'.molavi_domain_hash([$id,$offerId,$plan['at'],$plan['origin']]),
                    ['product_id'=>$id,'source_revision'=>$revision]);
        });
        return true;
    });
}
