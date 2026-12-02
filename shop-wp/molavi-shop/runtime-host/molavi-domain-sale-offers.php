<?php
/** Plugin Name: Molavi Sale Offer Eligibility */
declare(strict_types=1);
defined('ABSPATH') || exit;

function molavi_domain_reference_price_agrees(int $catalog, int $displayed): bool {
    return $catalog > 0 && $displayed > 0 && abs($catalog - $displayed) <= $displayed / 20;
}

function molavi_domain_reference_regular_deadline(array $record,int $price,int $now): int {
    $id=(string)($record['Reference Match ID']??'');
    if ($id===''||empty($record['Reference Snapshot ID'])||!in_array(($record['Reference Approval State']??''),['owner_approved','approved_compatible','approved_within_margin','approved_auto_adopted'],true)) return 0;
    static $source=null,$prices=[];
    if ($source===null) {
        $source=molavi_domain_reference_active()??[];
        foreach ($source['rows']??[] as $row) {
            if (count($row)<17) continue;
            $entry=molavi_domain_matching_reference($row);
            $regular = count($row) === 26 ? $row[23] : ($entry['consumer_price'] ?? 0);
            $prices[$entry['reference_id']]=molavi_domain_positive_price($regular);
        }
    }
    if (!molavi_domain_reference_price_agrees($prices[$id]??0,$price)) return 0;
    $at=molavi_domain_timestamp($source['last_checked_at']??$source['extracted_at']??null);
    return $at!==null&&$at<=$now?(int)$at+MOLAVI_REFERENCE_REFRESH_SECONDS:0;
}

function molavi_domain_link_check_regular_deadline(array $record,array $offer,int $now,?array $check=null): int {
    // Identical-link renewal (FIX-1, 2026-11-26): a link check with outcome
    // 'unchanged' and reason 'identical' proves the whole live post text —
    // including any consumer price stated in it — is identical to the stored
    // message. When that check is fresh (within the same 14-day window as
    // the direct deadline), the stored sale price still equals the sheet
    // Sale Price, the offer is the latest and its Consumer Price equals the
    // sheet Consumer Price, the direct deadline renews to checked_at + 14
    // days. Returns 0 when any condition fails. Read-only: loads the
    // product's link-check row (or uses the row passed in) and never writes.
    $id=trim((string)($record['Product ID']??($offer['Product ID']??'')));
    if ($id==='') return 0;
    if ($check===null) {
        if (!function_exists('molavi_domain_read')||!function_exists('molavi_domain_supplier_link_check_row')) return 0;
        $check=molavi_domain_read('pipeline',static fn(SQLite3 $db)=>molavi_domain_supplier_link_check_row($db,$id));
    }
    if (!$check) return 0;
    $checkedAt=(int)($check['checked_at']??0);
    if ($checkedAt<=0||$checkedAt>$now||$checkedAt+14*86400<=$now) return 0;
    $sheetSale=(string)molavi_domain_py_value($record['Sale Price']??null);
    $raw=molavi_domain_positive_price($record['Consumer Price']??null)?:molavi_domain_positive_price($record['Actual Price']??null);
    $offerPrice=molavi_domain_positive_price($offer['Consumer Price']??null)?:molavi_domain_positive_price($offer['Actual Price']??null);
    if ($raw<=0||$offerPrice!==$raw) return 0;
    if (($offer['Offer ID']??null)!==($record['Latest Offer ID']??'')) return 0;
    $deadline=$checkedAt+14*86400;
    if(($check['outcome']??'')==='unchanged'&&($check['reason_code']??'')==='identical')
        return (string)($check['stored_sale_price']??'')===$sheetSale?$deadline:0;

    // The accepted post can change its supplier amount while explicitly
    // repeating the same regular amount. Renew the displayed regular
    // value only when the exact checked supplier transition has landed.
    if(($check['outcome']??'')!=='changed'||($check['reason_code']??'')!=='price_changed'
        ||!empty($check['lease'])||!empty($check['consecutive_failures'])||empty($check['route'])
        ||empty($check['live_text'])||empty($check['stored_message'])
        ||($check['offer_id']??null)!==$offer['Offer ID']
        ||!function_exists('molavi_domain_accepted_price_post_key'))return 0;
    $sourceUrl=(string)(($record['Source Post URL']??'')?:($offer['Source Post URL']??''));
    $checkedPost=molavi_domain_accepted_price_post_key((string)($check['url']??''));
    if($checkedPost===''||($sourceUrl!==''&&molavi_domain_accepted_price_post_key($sourceUrl)!==$checkedPost))return 0;
    $original=trim((string)($record['Original Message']??''));
    if($original===''||trim((string)$check['stored_message'])!==$original
        ||trim((string)($offer['Original Message']??''))!==$original)return 0;
    $previous=molavi_domain_positive_price($record['Previous Sale Price']??null);
    $sale=molavi_domain_positive_price($sheetSale);
    if($previous<=0||$sale<=0||$sale>=$raw||$previous===$sale
        ||$previous!==molavi_domain_positive_price($check['stored_sale_price']??null)
        ||$sale!==molavi_domain_positive_price($check['live_price']??null))return 0;
    $before=array_replace($record,['Sale Price'=>$check['stored_sale_price']]);
    if(($check['source_revision']??'')!==molavi_domain_source_revision($before))return 0;
    $spec=[];
    $prices=molavi_domain_supplier_item_prices((string)$check['live_text'],(string)($record['Product Name']??''),$spec,true);
    return array_keys($prices['consumer']??[])===[$raw]?$deadline:0;
}

function molavi_domain_reference_catalog_regular(array $record,int $now): array {
    // Step 3b (2026-12-01) — بلک ولف: a kept catalog match whose sheet
    // Consumer Price was never written. The evidence function below only
    // ever *deadlines* a sheet price against the catalog — it never takes
    // an amount from the catalog — so an owner-approved match with an
    // empty sheet price reads as MISSING even though the catalog row
    // carries the regular price. This helper returns the active
    // snapshot's consumer price for the record's Reference Match ID, with
    // the same guards as molavi_domain_reference_regular_deadline (the
    // approval must be an owner-approved state, the snapshot must be the
    // active one and fresh) plus one more: the catalog price must clear
    // the supplier price, or it is not a functioning regular price.
    // Returns ['price'=>int,'expires_at'=>int], both 0 when it does not apply.
    $id=(string)($record['Reference Match ID']??'');
    if ($id===''||empty($record['Reference Snapshot ID'])||!in_array(($record['Reference Approval State']??''),['owner_approved','approved_compatible','approved_within_margin','approved_auto_adopted'],true)) return ['price'=>0,'expires_at'=>0];
    static $source=null,$prices=[];
    if ($source===null) {
        $source=molavi_domain_reference_active()??[];
        foreach ($source['rows']??[] as $row) {
            if (count($row)<17) continue;
            $entry=molavi_domain_matching_reference($row);
            $regular = count($row) === 26 ? $row[23] : ($entry['consumer_price'] ?? 0);
            $prices[$entry['reference_id']]=molavi_domain_positive_price($regular);
        }
    }
    $price=$prices[$id]??0;
    if ($price<=0) return ['price'=>0,'expires_at'=>0];
    $sale=molavi_domain_positive_price($record['Sale Price']??null);
    if ($sale>0&&$price<=$sale) return ['price'=>0,'expires_at'=>0];
    $at=molavi_domain_timestamp($source['last_checked_at']??$source['extracted_at']??null);
    $deadline=$at!==null&&$at<=$now?(int)$at+MOLAVI_REFERENCE_REFRESH_SECONDS:0;
    return ['price'=>$price,'expires_at'=>$deadline];
}

function molavi_domain_regular_price_evidence(array $record,array $offer,?array $market,int $now): array {
    $raw=molavi_domain_positive_price($record['Consumer Price']??null)?:molavi_domain_positive_price($record['Actual Price']??null);
    // The market regular price is per single item (regular_unit_price), while the
    // record's sale price is per sellable unit (one pack). Scale the market price
    // to the pack basis before comparing, or every packed product looks spreadless.
    $pack=max(1,molavi_domain_positive_price($offer['Package Count']??null)?:molavi_domain_positive_price($record['Package Count']??null));
    $marketPrice=(int)($market['regular_price']??null);
    $price=$marketPrice>0?$marketPrice*$pack:$raw;
    if ($price<=0) {
        // Step 3b: no market price and no sheet price — but an
        // owner-approved kept catalog match may still carry the regular
        // price (بلک ولف: match active + owner_approved, sheet Consumer
        // Price empty, amount 0). The catalog price is the amount the
        // owner approved; it is current only while the snapshot is fresh.
        // When the snapshot row carries no price, or the approval is not
        // an owner-approved state, this stays missing — nothing is
        // invented, and no other evidence path changes.
        $catalog=molavi_domain_reference_catalog_regular($record,$now);
        if ($catalog['price']>0&&$catalog['expires_at']>$now)
            return ['amount'=>$catalog['price'],'state'=>'current','expires_at'=>$catalog['expires_at']];
        return ['amount'=>0,'state'=>'missing','expires_at'=>0];
    }
    $deadline=0;
    if (!empty($market['regular_price'])) {
        $at=(int)($market['verified_at']??0);
        if ($at>0&&$at<=$now) $deadline=$at+MOLAVI_MARKET_SOURCE_CHECK_SECONDS;
        if ($deadline>$now) return ['amount'=>$price,'state'=>'current','expires_at'=>$deadline];
    }
    if ($raw>0) {
        $directDeadline=0;
        $offerPrice=molavi_domain_positive_price($offer['Consumer Price']??null)?:molavi_domain_positive_price($offer['Actual Price']??null);
        if ($offerPrice===$raw && ($offer['Offer ID']??null)===($record['Latest Offer ID']??'')) {
            $stamp=null;
            if (!empty($offer['Owner Decision ID'])) $stamp=molavi_domain_timestamp($offer['Owner Decision At']??null);
            if ($stamp===null && in_array($offer['Source Timestamp Basis']??'',['supplier_channel_update','supplier_channel_forward'],true)) {
                $stamp=molavi_domain_timestamp(($offer['Source Post Updated At']??'')?:($offer['Message Timestamp']??null));
            }
            if ($stamp===null && trim((string)($offer['Source Timestamp Basis']??''))==='') {
                // Empty basis: fall back to the Message Timestamp, but only
                // to date an already-stale price — an unknown-basis stamp
                // is not trusted to make a price current.
                $fallback=molavi_domain_timestamp($offer['Message Timestamp']??null);
                if ($fallback!==null&&$fallback<=$now&&(int)$fallback+14*86400<=$now) $directDeadline=(int)$fallback+14*86400;
            }
            if ($stamp!==null&&$stamp<=$now) $directDeadline=(int)$stamp+14*86400;
        }
        if ($directDeadline<=$now) $directDeadline=max($directDeadline,molavi_domain_reference_regular_deadline($record,$raw,$now));
        // Regular-price sync ledger (owner-decided 2026-11-26): a price the
        // sync recorded — catalogue-written or human-won — is current while
        // its deadline holds and the sheet price still equals it. The sync
        // records the exact amount it verified. The catalog comparison
        // above independently allows the owner's 5% tolerance.
        if ($directDeadline<=$now&&function_exists('molavi_domain_regular_price_sync_deadline'))
            $directDeadline=max($directDeadline,molavi_domain_regular_price_sync_deadline($record,$raw,$now));
        if ($directDeadline<=$now&&function_exists('molavi_domain_accepted_price_deadline'))
            $directDeadline=max($directDeadline,molavi_domain_accepted_price_deadline($record,$raw));
        if ($directDeadline<=$now&&function_exists('molavi_domain_offer_recovery_regular_deadline'))
            $directDeadline=max($directDeadline,molavi_domain_offer_recovery_regular_deadline($record,$raw));
        // Identical-link renewal (FIX-1): a fresh 'identical' link check
        // proves the stored message — including its consumer price — is
        // unchanged, so the direct deadline renews to checked_at + 14 days.
        if ($directDeadline<=$now)
            $directDeadline=max($directDeadline,molavi_domain_link_check_regular_deadline($record,$offer,$now));
        if ($directDeadline>$now) return ['amount'=>$raw,'state'=>'current','expires_at'=>$directDeadline];
        $deadline=max($deadline,$directDeadline);
    }
    return ['amount'=>$price,'state'=>$deadline>$now?'current':($deadline?'expired':'unverified'),'expires_at'=>$deadline];
}

function molavi_domain_sale_offer_evidence(array $record,array $offer,array $supplier,?array $market,int $now): array {
    $regular=molavi_domain_regular_price_evidence($record,$offer,$market,$now);
    $cost=molavi_domain_positive_price($record['Sale Price']??null);
    $supplierAt=molavi_domain_timestamp($supplier['verified_at']??null);
    $supplierState=$cost>0?($supplier['state']??'needs_review'):'missing';
    if ($supplierAt===null||$supplierAt>$now||$supplierAt+14*86400<=$now) {
        if (in_array($supplierState,['warning','current'],true)) $supplierState=$supplierAt===null?'needs_review':'blocked';
    }
    $reason=match(true){
        !in_array($supplierState,['current','warning'],true)=>'supplier_price',
        $regular['state']!=='current'=>'regular_price',
        $regular['amount']<=$cost=>'no_spread',
        $regular['amount']>$cost&&$cost>0&&function_exists('molavi_band')&&!molavi_band($cost,$regular['amount'])['discountable']=>'thin_spread',
        default=>'',
    };
    return ['supplier_price_state'=>$supplierState,'regular_price_state'=>$regular['state'],'regular_price'=>$regular['amount'],
        'sale_offer_blocker'=>$reason,'sale_offer_expires_at'=>$reason===''?min((int)$supplierAt+14*86400,$regular['expires_at']):0];
}
