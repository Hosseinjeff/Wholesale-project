<?php
/** Plugin Name: Molavi Accepted Offer Recovery */
declare(strict_types=1);
defined('ABSPATH') || exit;

function molavi_domain_offer_recovery_receipt(SQLite3 $db,string $productId,string $missingOffer): ?array {
    if(!molavi_domain_row($db,"SELECT 1 FROM sqlite_master WHERE name='source_offer_recoveries' AND type='table'"))return null;
    return molavi_domain_row($db,'SELECT * FROM source_offer_recoveries WHERE product_id=? AND missing_offer_id=?',
        [$productId,$missingOffer]);
}

/** Reconstruct facts only from the accepted, independently reread post. */
function molavi_domain_offer_recovery_plan(array $product,string $liveText,int $checkedAt): array {
    $id=(string)($product['Product ID']??'');
    $missing=(string)($product['Latest Offer ID']??'');
    $url=trim((string)($product['Source Post URL']??''));
    $caption=trim((string)($product['Original Message']??''));
    $title=trim((string)($product['Product Name']??''));
    $channel=strtolower(ltrim(trim((string)($product['Channel Username']??'')),'@'));
    $previous=molavi_domain_positive_price($product['Sale Price']??null);
    $post=molavi_domain_supplier_link_check_url($url);
    if($id===''||$missing===''||$title===''||$caption===''||$previous<=0||$liveText===''||strlen($liveText)>60000
        ||($post['kind']??'')!=='telegram'
        ||$channel!==strtolower($post['channel'])
        ||!in_array(strtoupper(trim((string)($product['Currency']??''))),['IRT','TOMAN'],true)
        ||in_array(($product['Status']??''),['not_product','skipped'],true))molavi_domain_fail('offer_recovery_source_unverified',409);
    if(molavi_domain_extract_explicit_stock_status($liveText)==='Out of Stock')
        molavi_domain_fail('offer_recovery_stock_review',409);
    $check=molavi_domain_supplier_link_check_classify(['url'=>$url,'message'=>$caption,'sale_price'=>$previous,'name'=>$title],
        ['text'=>$liveText,'route'=>'telegram']);
    if(!in_array($check['reason_code'],['identical','price_changed'],true))molavi_domain_fail('offer_recovery_source_unverified',409);
    $before=$after=[];
    $oldQuotes=molavi_domain_supplier_item_prices($caption,$title,$before,true);
    $quotes=molavi_domain_supplier_item_prices($liveText,$title,$after,true);
    if(!$before||$before!==$after)molavi_domain_fail('offer_recovery_identity_changed',409);
    $sale=molavi_domain_positive_price($check['live_price']??null);
    $role=null;
    foreach(['unit','package','sale','stated'] as $candidate){
        if(array_keys($oldQuotes[$candidate]??[])!==[$previous]||array_keys($quotes[$candidate]??[])!==[$sale])continue;
        if($role!==null)molavi_domain_fail('offer_recovery_price_ambiguous',409);
        $role=$candidate;
    }
    if($sale<=0||$role===null)molavi_domain_fail('offer_recovery_price_ambiguous',409);
    $retail=array_keys($quotes['consumer']??[]);
    if(count($retail)>1||($retail&&$retail[0]<=$sale))molavi_domain_fail('offer_recovery_price_ambiguous',409);
    $regular=$retail[0]??0;
    $stamp=gmdate('c',$checkedAt);
    $digest=molavi_domain_hash([$id,$missing,molavi_domain_hash($product),hash('sha256',$liveText),$sale,$regular]);
    $offerId='source-recovery:'.$digest;
    $offer=array_intersect_key($product,array_flip(molavi_domain_offer_headers()));
    $offer=array_replace($offer,[
        'Offer ID'=>$offerId,'Message ID'=>$post['message_id'],'Import Timestamp'=>$stamp,'Original Message'=>$liveText,
        'Sale Price'=>$sale,'Consumer Price'=>$regular?:'','Actual Price'=>$regular?:'',
        'Package Price'=>count($quotes['package']??[])===1?array_key_first($quotes['package']):'',
    ]);
    $fields=['Latest Offer ID'=>$offerId,'Original Message'=>$liveText];
    if((int)($product['Offer Count']??0)<1)$fields['Offer Count']=1;
    if($sale!==$previous){
        $fields+=['Sale Price'=>$sale,'Previous Sale Price'=>$previous,'Price Changed At'=>$stamp];
        if(molavi_domain_positive_price($product['Price']??null)===$previous)$offer['Price']=$fields['Price']=$sale;
    }
    $oldRegular=molavi_domain_positive_price($product['Consumer Price']??null);
    if($regular>0&&$regular!==$oldRegular){
        $fields+=['Consumer Price'=>$regular,'Previous Consumer Price'=>$oldRegular?:'','Price Changed At'=>$stamp];
        if($oldRegular>0&&molavi_domain_positive_price($product['Actual Price']??null)===$oldRegular)
            $fields['Actual Price']=$regular;
    }
    return ['digest'=>$digest,'product_id'=>$id,'missing_offer_id'=>$missing,'offer_id'=>$offerId,
        'before'=>$product,'fields'=>$fields,'offer'=>$offer,'sale_price'=>$sale,'regular_price'=>$regular,
        'checked_at'=>$checkedAt,'name'=>$title];
}

function molavi_domain_offer_recovery_same_cells(array $actual,array $expected): bool {
    foreach($expected as $field=>$value)if(!molavi_domain_cells_equal($field,$actual[$field]??'',$value))return false;
    return true;
}

function molavi_domain_offer_recovery_prepare(array $plan,string $actor): void {
    molavi_domain_tx('pipeline',static function(SQLite3 $db)use($plan,$actor):void {
        $db->exec("CREATE TABLE IF NOT EXISTS source_offer_recoveries (
            product_id TEXT NOT NULL,missing_offer_id TEXT NOT NULL,offer_id TEXT NOT NULL UNIQUE,
            digest TEXT NOT NULL,checked_at INTEGER NOT NULL,regular_price INTEGER NOT NULL,actor TEXT NOT NULL,
            state TEXT NOT NULL,plan TEXT NOT NULL,receipt TEXT,PRIMARY KEY(product_id,missing_offer_id))");
        molavi_domain_sql($db,"INSERT OR IGNORE INTO source_offer_recoveries VALUES (?,?,?,?,?,?,?,'prepared',?,NULL)",
            [$plan['product_id'],$plan['missing_offer_id'],$plan['offer_id'],$plan['digest'],$plan['checked_at'],
                $plan['regular_price'],$actor,molavi_domain_json($plan)]);
    });
}

function molavi_domain_offer_recovery_apply(array $plan,string $actor): array {
    return molavi_domain_lock('publication',static function()use($plan,$actor):array {
        $id=$plan['product_id'];$missing=$plan['missing_offer_id'];$new=$plan['offer_id'];
        $saved=molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_offer_recovery_receipt($db,$id,$missing));
        if(!$saved||$saved['digest']!==$plan['digest'])molavi_domain_fail('offer_recovery_changed',409);
        if($saved['state']==='done')return molavi_domain_decode($saved['receipt'])+['idempotent'=>true];
        $plan=molavi_domain_decode($saved['plan']);
        $tables=molavi_domain_sheets(['Products','Offers'],true,true);
        $products=molavi_domain_records($tables['Products']);
        $matches=array_filter($products,static fn($row)=>($row['Product ID']??null)===$id);
        if(count($matches)!==1)molavi_domain_fail('offer_recovery_changed',409);
        $index=array_key_first($matches);$row=$products[$index];
        $target=array_replace($plan['before'],$plan['fields']);
        $stillMissing=molavi_domain_offer_recovery_same_cells($row,$plan['before']);
        if(!$stillMissing&&!molavi_domain_offer_recovery_same_cells($row,$target))molavi_domain_fail('offer_recovery_changed',409);
        $offers=molavi_domain_records($tables['Offers']);
        $linked=array_values(array_filter($offers,static fn($r)=>($r['Offer ID']??null)===$new));
        if($stillMissing){
            $issues=array_values(array_filter(molavi_domain_source_issues($products,$offers),static fn($item)=>$item['product_id']===$id));
            if(!$issues||$issues[0]['codes']!==['offer_not_found'])
                molavi_domain_fail('offer_recovery_changed',409);
        }
        if(array_filter($offers,static fn($r)=>($r['Offer ID']??null)===$missing
                    ||(($r['Product ID']??null)===$id&&($r['Offer ID']??null)!==$new)))
            molavi_domain_fail('offer_recovery_changed',409);

        $offerHeaders=$tables['Offers'][0]??[];
        $productHeaders=$tables['Products'][0]??[];
        if(array_diff(array_keys($plan['offer']),$offerHeaders)||array_diff(array_keys($plan['fields']),$productHeaders))
            molavi_domain_fail('sheet_header_missing',409);
        if(!$linked){
            molavi_domain_sheet_append('Offers',[array_map(static fn($field)=>$plan['offer'][$field]??'',$offerHeaders)]);
            $freshOffers=molavi_domain_records(molavi_domain_sheets(['Offers'],true,true)['Offers']);
            $linked=array_values(array_filter($freshOffers,static fn($r)=>($r['Offer ID']??null)===$new));
        }
        if(count($linked)!==1||!molavi_domain_offer_recovery_same_cells($linked[0],$plan['offer']))
            molavi_domain_fail('offer_recovery_unconfirmed',503);
        $rows=molavi_domain_records(molavi_domain_sheets(['Products'],true,true)['Products']);
        $index=molavi_domain_find_product($rows,$id);
        if($index===null)molavi_domain_fail('offer_recovery_changed',409);
        if(!molavi_domain_offer_recovery_same_cells($rows[$index],$target)){
            if(!molavi_domain_offer_recovery_same_cells($rows[$index],$plan['before']))molavi_domain_fail('offer_recovery_changed',409);
            molavi_domain_sheet_fields('Products',$index+2,$productHeaders,$plan['fields']);
            $rows=molavi_domain_records(molavi_domain_sheets(['Products'],true,true)['Products']);
            $index=molavi_domain_find_product($rows,$id);
        }
        if($index===null||!molavi_domain_offer_recovery_same_cells($rows[$index],$target))
            molavi_domain_fail('offer_recovery_unconfirmed',503);
        $revision=molavi_domain_source_revision($rows[$index]);
        $result=molavi_domain_tx('pipeline',static function(SQLite3 $db)use($plan,$id,$missing,$new,$actor,$revision):array {
            $evidence=molavi_domain_row($db,'SELECT source_revision,verified_at FROM supplier_price_evidence WHERE offer_id=?',[$id]);
            $alreadyCurrent=($evidence['source_revision']??'')===$revision
                &&(molavi_domain_timestamp($evidence['verified_at']??null)??0)>=$plan['checked_at'];
            if(!$alreadyCurrent)molavi_domain_verify_price_in_transaction($db,$id,$revision,$actor,
                'Supplier price confirmed from the recovered accepted Telegram post.',
                gmdate('c',$plan['checked_at']),$plan['digest'],'auto');
            $job=molavi_domain_queue_in_transaction($db,'publish',$new,['product_id'=>$id,'source_revision'=>$revision]);
            $result=['ok'=>true,'product_id'=>$id,'offer_id'=>$new,'name'=>$plan['name'],'sale_price'=>$plan['sale_price'],
                'regular_price'=>$plan['regular_price'],'publish_job'=>$job];
            molavi_domain_sql($db,"UPDATE source_offer_recoveries SET state='done',receipt=? WHERE product_id=? AND missing_offer_id=?",
                [molavi_domain_json($result),$id,$missing]);
            return $result;
        });
        try{
            molavi_domain_status_capture(molavi_domain_sheets(['Products','Offers'],true),'accepted_offer_recovery:'.$new);
        }catch(Throwable $e){
            error_log('[molavi-native] offer_recovery_status_capture_pending '.get_class($e));
        }
        return $result;
    });
}

function molavi_domain_offer_recovery_api(array $body,string $actor,?callable $fetch=null): array {
    molavi_domain_body_keys($body,['action','product_id','expected_offer_id','preview_digest']);
    $id=molavi_domain_required_text($body,'product_id',200);
    $missing=molavi_domain_required_text($body,'expected_offer_id',300);
    $expected=$body['preview_digest'];
    if($expected!==null)$expected=molavi_domain_required_hash($body,'preview_digest');
    if(!molavi_domain_owner_actor($actor))molavi_domain_fail('owner_required',403);
    $saved=molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_offer_recovery_receipt($db,$id,$missing));
    if($saved){
        if($expected!==null&&$saved['digest']!==$expected)molavi_domain_fail('offer_recovery_changed',409);
        if($expected!==null)return molavi_domain_offer_recovery_apply(molavi_domain_decode($saved['plan']),$actor);
        $plan=molavi_domain_decode($saved['plan']);
    }else{
        $tables=molavi_domain_sheets(['Products','Offers'],true,true);
        $products=molavi_domain_records($tables['Products']);
        $offers=molavi_domain_records($tables['Offers']);
        $matches=array_values(array_filter($products,static fn($row)=>($row['Product ID']??null)===$id));
        if(count($matches)!==1||($matches[0]['Latest Offer ID']??null)!==$missing
            ||array_filter($offers,static fn($row)=>($row['Offer ID']??null)===$missing||($row['Product ID']??null)===$id))
            molavi_domain_fail('offer_recovery_changed',409);
        $product=$matches[0];
        $url=trim((string)($product['Source Post URL']??''));
        $post=molavi_domain_supplier_link_check_url($url);
        if(($post['kind']??'')!=='telegram')molavi_domain_fail('offer_recovery_source_unverified',409);
        $live=$fetch?$fetch($url):molavi_domain_supplier_link_check_fetch_tme($url);
        if(empty($live['text'])||!is_string($live['text']))molavi_domain_fail('offer_recovery_source_unavailable',503);
        $plan=molavi_domain_offer_recovery_plan($product,$live['text'],time());
        if($expected!==null){
            if($plan['digest']!==$expected)molavi_domain_fail('offer_recovery_changed',409);
            // Preserve the verified read before taking the shared publication
            // lock so a busy writer cannot force another Telegram fetch.
            molavi_domain_offer_recovery_prepare($plan,$actor);
            return molavi_domain_offer_recovery_apply($plan,$actor);
        }
    }
    return ['ok'=>true,'product_id'=>$id,'name'=>$plan['name'],'expected_offer_id'=>$missing,'preview_digest'=>$plan['digest'],
        'sale_price'=>$plan['sale_price'],'regular_price'=>$plan['regular_price']];
}

function molavi_domain_offer_recovery_regular_deadline(array $product,int $regular): int {
    $offer=(string)($product['Latest Offer ID']??'');
    if(!str_starts_with($offer,'source-recovery:')||$regular<=0)return 0;
    return molavi_domain_read('pipeline',static function(SQLite3 $db)use($product,$offer,$regular):int {
        if(!molavi_domain_row($db,"SELECT 1 FROM sqlite_master WHERE name='source_offer_recoveries' AND type='table'"))return 0;
        $row=molavi_domain_row($db,"SELECT checked_at,regular_price,plan FROM source_offer_recoveries
            WHERE product_id=? AND offer_id=? AND state='done'",[$product['Product ID']??'',$offer]);
        if(!$row||(int)$row['regular_price']!==$regular)return 0;
        $plan=molavi_domain_decode($row['plan']);
        if(($plan['offer']['Source Post URL']??'')!==($product['Source Post URL']??'')
            ||($plan['offer']['Original Message']??'')!==($product['Original Message']??''))return 0;
        return (int)$row['checked_at']+14*86400;
    });
}
