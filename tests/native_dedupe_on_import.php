<?php
/**
 * Round 4 follow-up — dedupe on import.
 *
 * Gap: the Oct 31 re-extract batch (e1f9fa4f147c49389cfe427aa59e88a8)
 * created NEW Products rows for سویا ۲۰۰گرمی هرول / گیلانی ۲۵۰گرم /
 * چای شهرزاد instead of matching the existing rows — the re-extract
 * spells the name differently (Persian digits, trailing ':') and
 * carries different pack fields, so the exact product-identity match,
 * the Latest-Offer-ID match and the Product-ID match all miss, and a
 * new row is created. The offer rows it wrote carry an EMPTY Product
 * ID — only 1 of 852 Offers rows carries a Product ID at all.
 *
 * Fix: before creating a product row, molavi_domain_restore_source_product()
 * resolves by normalised name (canonical molavi_domain_normalize_name(),
 * mirroring the G-R4-1 case-link resolver): exactly one product with
 * that name (same channel) -> reuse/update it; ambiguous -> fail closed,
 * log, create nothing; no match -> create as today. The offer-import
 * path (molavi_domain_extract_product_id_for_offer()) resolves the same
 * way, so the offer row carries the existing row's Product ID; ambiguous
 * leaves it empty and logs rather than guessing.
 *
 * Negative control: run with MOLAVI_DEDUPE_*_FILE pointing at the
 * pre-fix (main 3fdb913) copies of the three files. The resolver does
 * not exist there, so the re-extract creates a duplicate row and the
 * FIRST assertion below FAILS — proving this harness detects the gap.
 * (Extract the pre-fix copies with e.g.
 *  git show 3fdb913:shop-wp/molavi-shop/runtime-host/<file> > /tmp/<file>)
 */
declare(strict_types=1);
define('ABSPATH','/synthetic/');
define('MOLAVI_STATE_ROOT',sys_get_temp_dir().'/molavi-dedupe-on-import-'.bin2hex(random_bytes(6)));
function add_action(...$args){}function add_filter(...$args){}
$derivation=getenv('MOLAVI_DEDUPE_PRODUCT_DERIVATION_FILE')?:__DIR__.'/../shop-wp/molavi-shop/runtime-host/molavi-domain-product-derivation.php';
$projection=getenv('MOLAVI_DEDUPE_SOURCE_PROJECTION_FILE')?:__DIR__.'/../shop-wp/molavi-shop/runtime-host/molavi-domain-source-projection.php';
$extraction=getenv('MOLAVI_DEDUPE_EXTRACTION_FILE')?:__DIR__.'/../shop-wp/molavi-shop/runtime-host/molavi-domain-extraction.php';
foreach(['state-host','domain-core','domain-schemas','domain-reference-parser','domain-reference-store','domain-products','domain-publisher'] as $file)require __DIR__.'/../shop-wp/molavi-shop/runtime-host/molavi-'.$file.'.php';
require $derivation;
require __DIR__.'/../shop-wp/molavi-shop/runtime-host/molavi-domain-sheet-conflicts.php';
require $projection;
require $extraction;
$root=molavi_state_root();foreach(['pipeline','reference'] as $store){$db=new SQLite3($root.'/'.$store.'.sqlite3');$db->close();}
$count=0;
function dedupe_same($actual,$expected,$label){global $count;if(molavi_domain_json($actual)!==molavi_domain_json($expected))throw new RuntimeException($label.' '.molavi_domain_json(['actual'=>$actual,'expected'=>$expected]));$count++;}
// In-memory sheet stub (connectors.php is not loaded, as in
// native_sheet_conflicts.php): tables live in $GLOBALS, appends/field
// writes are recorded so the harness can prove no row was created.
function molavi_domain_sheet_ensure(string $name,array $headers): void {}
function molavi_domain_sheets(array $names,bool $fresh=false,bool $unformatted=false): array {return $GLOBALS['dedupe_tables'];}
function molavi_domain_sheet_append(string $name,array $rows): array {
    foreach($rows as $row)$GLOBALS['dedupe_tables'][$name][]=$row;
    $GLOBALS['dedupe_appends'][$name]=($GLOBALS['dedupe_appends'][$name]??0)+count($rows);return [];}
function molavi_domain_sheet_fields(string $name,int $row,array $headers,array $values): void {
    foreach($values as $field=>$value)$GLOBALS['dedupe_tables'][$name][$row-1][array_search($field,$headers,true)]=$value;}
function dedupe_tables(array $products,array $offers): array {
    $pHeaders=molavi_domain_product_headers();$oHeaders=molavi_domain_offer_headers();
    $pRows=[$pHeaders];foreach($products as $p)$pRows[]=array_map(static fn($h)=>$p[$h]??'',$pHeaders);
    $oRows=[$oHeaders];foreach($offers as $o)$oRows[]=array_map(static fn($h)=>$o[$h]??'',$oHeaders);
    return ['Products'=>$pRows,'Offers'=>$oRows];
}
function dedupe_product(array $fields): array {
    return array_merge(['Channel ID'=>'top_shop_rahimi','Product ID'=>'','Product Name'=>'','Variation Type'=>'','Sale Price'=>75000,'Actual Price'=>99900,
        'Price Type'=>'unit','Price'=>75000,'Currency'=>'IRT','Consumer Price'=>99900,'Double Pack Price'=>'','Double Pack Consumer Price'=>'',
        'Packaging'=>'','Volume'=>'','Category'=>'','Description'=>'','Stock Status'=>'Available','Location'=>'','Contact Info'=>'','Original Message'=>'',
        'Channel'=>'top_shop_rahimi','Channel Username'=>'top_shop_rahimi','Message Timestamp'=>'1791734121','Source Timestamp Basis'=>'','Forwarded By'=>'',
        'Import Timestamp'=>'2026-10-17T22:27:43+00:00','Last Updated'=>'2026-10-17T23:17:57+00:00','Extraction Confidence Score'=>0.9,'Confidence'=>0.9,
        'Status'=>'imported','Batch ID'=>'1792278939491','Previous Sale Price'=>'','Previous Consumer Price'=>'','Price Changed At'=>'','Latest Offer ID'=>'',
        'Offer Count'=>1,'Min Qty'=>1,'Image File ID'=>'','Image File Unique ID'=>'AQADEBFrG2oOWVJ-','Brand'=>'','Weight'=>'200گرم','Package Count'=>'',
        'Reference Snapshot ID'=>'','Reference Match ID'=>'','Reference Price Role'=>'','Reference Decision ID'=>'','Source Post URL'=>'',
        'Reference Approval State'=>'','Reference Price Change Percent'=>'','Reference Price Checked At'=>'','Reference Review Reason'=>'',
        'Source Post Created At'=>'','Source Post Updated At'=>''],$fields);
}
function dedupe_offer(array $fields): array {
    return array_merge(['Offer ID'=>'','Product ID'=>'','Product Name'=>'','Channel Username'=>'top_shop_rahimi','Channel'=>'top_shop_rahimi',
        'Sale Price'=>75000,'Consumer Price'=>99900,'Price'=>75000,'Actual Price'=>99900,'Price Type'=>'unit','Currency'=>'IRT','Packaging'=>'',
        'Volume'=>'','Category'=>'','Variation Type'=>'','Stock Status'=>'Available','Description'=>'','Status'=>'imported','Review Reason'=>'',
        'Extraction Confidence Score'=>0.9,'Confidence'=>0.9,'Message ID'=>'','Batch ID'=>'','Message Timestamp'=>'1791734121',
        'Source Timestamp Basis'=>'','Forwarded By'=>'','Import Timestamp'=>'','Original Message'=>'','Package Price'=>'','Min Qty'=>1,
        'Image File ID'=>'','Image File Unique ID'=>'AQADEBFrG2oOWVJ-','Brand'=>'','Weight'=>'200گرم','Package Count'=>'','Reference Snapshot ID'=>'',
        'Reference Match State'=>'','Reference Match ID'=>'','Reference Price Role Hint'=>'','Reference Decision ID'=>'','Reference Usage Warning'=>'',
        'Source Post URL'=>'','Reference Approval State'=>'','Reference Price Change Percent'=>'','Reference Price Checked At'=>'',
        'Derived From Offer ID'=>'','Owner Decision ID'=>'','Owner Decision Actor'=>'','Owner Decision At'=>'','Detected Price'=>75000,
        'Price Anchor Type'=>'','Price Anchor ID'=>'','Price Anchor Name'=>'','Price Anchor Match Score'=>'','Price Scale Method'=>'',
        'Price Scale Status'=>'','Price Scale Reason'=>'','Historical Median Unit Price'=>'','Category Reference Count'=>'','Media OCR Text'=>'',
        'Source Post Created At'=>'','Source Post Updated At'=>''],$fields);
}
function dedupe_products(): array {return molavi_domain_records($GLOBALS['dedupe_tables']['Products']);}
function dedupe_product_by_id(string $id): ?array {foreach(dedupe_products() as $p)if(($p['Product ID']??'')===$id)return $p;return null;}
$clock='2026-11-17T00:00:00+00:00';
// --- Fixture: the سویا duplicate pair (see duplicate-pairs-comparison.md).
// Row A is the Oct 17 original (Latin digits, no pack count); the Oct 31
// re-extract offer spells the name with Persian digits + ':' and carries
// Package Count 24, so the exact identity (pack 0 vs 24) misses.
$soyaRow=dedupe_product(['Product ID'=>'prod-soya','Product Name'=>'سویا 200گرمی هرول','Latest Offer ID'=>'off-old-1',
    'Description'=>'دونه‌ای: ۷۵٬۰۰۰تومن، قیمت مصرف: ۹۹٬۹۰۰تومن']);
$soyaOld=dedupe_offer(['Offer ID'=>'off-old-1','Product Name'=>'سویا 200گرمی هرول','Message ID'=>'7193','Batch ID'=>'1792278939491',
    'Import Timestamp'=>'2026-10-17T23:17:57+00:00','Description'=>'دونه‌ای: ۷۵٬۰۰۰تومن، قیمت مصرف: ۹۹٬۹۰۰تومن']);
$soyaNew=dedupe_offer(['Offer ID'=>'off-new-1','Product Name'=>'سویا ۲۰۰گرمی هرول:','Message ID'=>'7263','Batch ID'=>'e1f9fa4f147c49389cfe427aa59e88a8',
    'Import Timestamp'=>'2026-11-01T06:06:40+00:00','Package Count'=>'24','Packaging'=>'کارتن','Weight'=>'200 گرم','Variation Type'=>'۲۰۰گرمی',
    'Category'=>'سویا','Stock Status'=>'Unknown','Status'=>'needs_review','Review Reason'=>'Re-extraction result awaiting owner review']);
$soyaSource=['Product Name'=>'سویا ۲۰۰گرمی هرول:','Channel Username'=>'top_shop_rahimi','Variation Type'=>'۲۰۰گرمی','Volume'=>'',
    'Weight'=>'200 گرم','Package Count'=>'24','Packaging'=>'کارتن'];
// 1. Exact unique name reuses the existing row (no new row created).
$GLOBALS['dedupe_tables']=dedupe_tables([$soyaRow],[$soyaOld,$soyaNew]);$GLOBALS['dedupe_appends']=[];
molavi_domain_restore_source_product($soyaSource,$clock);
dedupe_same(count(dedupe_products()),1,'1 re-extract reuses the existing row, no duplicate created');
dedupe_same($GLOBALS['dedupe_appends']['Products']??0,0,'1 no Products append happened');
$reused=dedupe_product_by_id('prod-soya');
dedupe_same($reused['Latest Offer ID']??null,'off-new-1','1 the reused row is updated to the new offer');
dedupe_same((int)($reused['Offer Count']??0),2,'1 the full name-history is kept (offer count 2, not 1)');
// 2. Ambiguous name fails closed (no row created).
$gilaniA=dedupe_product(['Product ID'=>'prod-g1','Product Name'=>'گیلانی 250گرم','Sale Price'=>295000,'Consumer Price'=>370000,'Price'=>295000,
    'Actual Price'=>370000,'Weight'=>'250گرم','Latest Offer ID'=>'off-g-old-1','Description'=>'']);
$gilaniB=dedupe_product(['Product ID'=>'prod-g2','Product Name'=>'گیلانی ۲۵۰گرم :','Sale Price'=>295000,'Consumer Price'=>370000,'Price'=>295000,
    'Actual Price'=>370000,'Weight'=>'250 گرم','Package Count'=>'12','Latest Offer ID'=>'off-g-old-2','Description'=>'']);
$gilaniNew=dedupe_offer(['Offer ID'=>'off-g-new','Product Name'=>'گیلانی ۲۵۰گرم :','Message ID'=>'7261','Batch ID'=>'e1f9fa4f147c49389cfe427aa59e88a8',
    'Import Timestamp'=>'2026-11-01T06:06:33+00:00','Sale Price'=>295000,'Consumer Price'=>370000,'Price'=>295000,'Actual Price'=>370000,
    'Detected Price'=>295000,'Package Count'=>'24','Packaging'=>'کارتن','Weight'=>'250 گرم','Variation Type'=>'۲۵۰گرم','Status'=>'needs_review',
    'Review Reason'=>'Re-extraction result awaiting owner review']);
$gilaniSource=['Product Name'=>'گیلانی ۲۵۰گرم :','Channel Username'=>'top_shop_rahimi','Variation Type'=>'۲۵۰گرم','Volume'=>'',
    'Weight'=>'250 گرم','Package Count'=>'24','Packaging'=>'کارتن'];
$GLOBALS['dedupe_tables']=dedupe_tables([$gilaniA,$gilaniB],[$gilaniNew]);$GLOBALS['dedupe_appends']=[];
molavi_domain_restore_source_product($gilaniSource,$clock);
dedupe_same(count(dedupe_products()),2,'2 ambiguous name creates no row');
dedupe_same($GLOBALS['dedupe_appends']['Products']??0,0,'2 ambiguous name appends nothing');
dedupe_same(dedupe_product_by_id('prod-g1')['Latest Offer ID']??null,'off-g-old-1','2 the first duplicate row is untouched');
dedupe_same(dedupe_product_by_id('prod-g2')['Latest Offer ID']??null,'off-g-old-2','2 the second duplicate row is untouched');
// 3. Unmatched name creates a row.
$freshOffer=dedupe_offer(['Offer ID'=>'off-fresh','Product Name'=>'کالای تازه','Message ID'=>'8001','Batch ID'=>'fresh-batch',
    'Import Timestamp'=>'2026-11-02T00:00:00+00:00','Sale Price'=>50000,'Consumer Price'=>60000,'Price'=>50000,'Actual Price'=>60000,
    'Detected Price'=>50000,'Weight'=>'','Status'=>'imported','Review Reason'=>'']);
$freshSource=['Product Name'=>'کالای تازه','Channel Username'=>'top_shop_rahimi','Variation Type'=>'','Volume'=>'','Weight'=>'',
    'Package Count'=>'','Packaging'=>''];
$GLOBALS['dedupe_tables']=dedupe_tables([$soyaRow],[$freshOffer]);$GLOBALS['dedupe_appends']=[];
molavi_domain_restore_source_product($freshSource,$clock);
dedupe_same(count(dedupe_products()),2,'3 unmatched name creates a row');
dedupe_same($GLOBALS['dedupe_appends']['Products']??0,1,'3 unmatched name appends exactly one row');
$created=dedupe_products()[1];
dedupe_same($created['Product Name']??null,'کالای تازه','3 the created row carries the new name');
dedupe_same($created['Latest Offer ID']??null,'off-fresh','3 the created row points at the new offer');
dedupe_same(str_starts_with((string)($created['Product ID']??''),'p_'),true,'3 the created row carries a derived product id');
// 4. Offer row gets its Product ID set on import.
$extractProduct=['Product Name'=>'سویا ۲۰۰گرمی هرول:','name'=>'سویا ۲۰۰گرمی هرول:','Channel Username'=>'top_shop_rahimi',
    'Variation Type'=>'۲۰۰گرمی','Volume'=>'','Weight'=>'200 گرم','Package Count'=>'24','Packaging'=>'کارتن','sale_price'=>75000,
    'consumer_price'=>99900,'price'=>75000,'actual_price'=>99900,'price_type'=>'unit','currency'=>'IRT','status'=>'needs_review'];
$soyaRecords=dedupe_tables([$soyaRow],[])['Products'];
$soyaRecords=molavi_domain_records($soyaRecords);
dedupe_same(molavi_domain_extract_product_id_for_offer($extractProduct,'top_shop_rahimi',$soyaRecords),'prod-soya','4 re-extract offer resolves to the existing product id');
$message=['channel_username'=>'top_shop_rahimi','channel'=>'top_shop_rahimi','id'=>'7263','batch_id'=>'e1f9fa4f147c49389cfe427aa59e88a8',
    'timestamp'=>'1791734121','source_timestamp_basis'=>'','content'=>'','source_created_at'=>'','source_update_at'=>'','forwarded_by'=>'','url'=>''];
$fields=molavi_domain_extract_offer_fields($extractProduct,$message,'off-new-1','2026-11-01T06:06:40+00:00','', 'prod-soya');
dedupe_same($fields['Product ID']??null,'prod-soya','4 offer fields carry the resolved product id');
$gilaniRecords=molavi_domain_records(dedupe_tables([$gilaniA,$gilaniB],[])['Products']);
// Arabic-letter variant: raw-matches NEITHER row (g1 is Latin digits,
// g2 is Persian digits + ' :'), but normalises to both — ambiguous.
$gilaniProduct=['Product Name'=>'گیلاني ۲۵۰گرم :','name'=>'گیلاني ۲۵۰گرم :','Channel Username'=>'top_shop_rahimi',
    'Variation Type'=>'۲۵۰گرم','Volume'=>'','Weight'=>'250 گرم','Package Count'=>'24','Packaging'=>'کارتن'];
dedupe_same(molavi_domain_extract_product_id_for_offer($gilaniProduct,'top_shop_rahimi',$gilaniRecords),'','4 ambiguous name leaves the offer product id empty');
$ambFields=molavi_domain_extract_offer_fields($gilaniProduct,$message,'off-g-new','2026-11-01T06:06:33+00:00','', '');
dedupe_same($ambFields['Product ID']??null,'','4 ambiguous offer fields stay empty rather than guessing');
$freshProduct=['Product Name'=>'کالای تازه','name'=>'کالای تازه','Channel Username'=>'top_shop_rahimi',
    'Variation Type'=>'','Volume'=>'','Weight'=>'','Package Count'=>'','Packaging'=>''];
$freshId=molavi_domain_extract_product_id_for_offer($freshProduct,'top_shop_rahimi',$soyaRecords);
dedupe_same(str_starts_with($freshId,'p_'),true,'4 genuinely new product still derives its id');
dedupe_same(molavi_domain_extract_offer_fields($freshProduct,$message,'off-fresh','2026-11-02T00:00:00+00:00','')['Product ID']??null,$freshId,'4 omitted product id still derives as before');
// 5. Already-linked rows are never overridden.
$origRow=dedupe_product(['Product ID'=>'prod-orig','Product Name'=>'چیز دیگر','Sale Price'=>90000,'Consumer Price'=>100000,'Price'=>90000,
    'Actual Price'=>100000,'Weight'=>'','Latest Offer ID'=>'off-orig-old','Description'=>'']);
$gilaniRow=dedupe_product(['Product ID'=>'prod-gilani','Product Name'=>'گیلانی 250گرم','Sale Price'=>295000,'Consumer Price'=>370000,
    'Price'=>295000,'Actual Price'=>370000,'Weight'=>'250گرم','Latest Offer ID'=>'off-g-old','Description'=>'']);
$linkedOffer=dedupe_offer(['Offer ID'=>'off-new-5','Product ID'=>'prod-orig','Product Name'=>'گیلانی ۲۵۰گرم :','Message ID'=>'7261',
    'Batch ID'=>'e1f9fa4f147c49389cfe427aa59e88a8','Import Timestamp'=>'2026-11-01T06:06:33+00:00','Sale Price'=>295000,
    'Consumer Price'=>370000,'Price'=>295000,'Actual Price'=>370000,'Detected Price'=>295000,'Package Count'=>'24','Packaging'=>'کارتن',
    'Weight'=>'250 گرم','Variation Type'=>'۲۵۰گرم','Status'=>'needs_review','Review Reason'=>'Re-extraction result awaiting owner review']);
$GLOBALS['dedupe_tables']=dedupe_tables([$origRow,$gilaniRow],[$linkedOffer]);$GLOBALS['dedupe_appends']=[];
molavi_domain_restore_source_product($gilaniSource,$clock);
dedupe_same(count(dedupe_products()),2,'5 already-linked restore creates no row');
dedupe_same(dedupe_product_by_id('prod-orig')['Latest Offer ID']??null,'off-new-5','5 the offer\'s own product link wins over the name match');
dedupe_same(dedupe_product_by_id('prod-gilani')['Latest Offer ID']??null,'off-g-old','5 the name-matched row is not touched');
$decision=['choice'=>'confirm','decision_id'=>'dec-1','actor_id'=>'wp:7','fields'=>['package_count'=>1,'sale_price'=>75000,'price_role'=>'unit',
    'actual_price'=>99900,'min_qty'=>1,'stock_status'=>'Available']];
$confirmSource=['Product ID'=>'prod-orig','Product Name'=>'گیلانی ۲۵۰گرم :','Channel Username'=>'top_shop_rahimi','Package Count'=>'24',
    'Weight'=>'250 گرم','Sale Price'=>295000,'Consumer Price'=>370000,'Price'=>295000,'Actual Price'=>370000,'Package Price'=>'',
    'Price Type'=>'unit','Currency'=>'IRT','Packaging'=>'کارتن','Volume'=>'','Category'=>'','Variation Type'=>'۲۵۰گرم','Stock Status'=>'Available',
    'Description'=>'','Brand'=>'','Min Qty'=>1,'Message ID'=>'7261','Batch ID'=>'e1f9fa4f147c49389cfe427aa59e88a8','Message Timestamp'=>'1791734121',
    'Source Post URL'=>'','Forwarded By'=>'','Image File ID'=>'','Image File Unique ID'=>'','Reference Snapshot ID'=>'','Reference Match State'=>'',
    'Reference Match ID'=>'','Reference Price Role Hint'=>'','Reference Decision ID'=>'','Reference Usage Warning'=>'','Review Reason'=>'',
    'Offer ID'=>'off-new-5','Extraction Confidence Score'=>0.95,'Confidence'=>0.95];
$confirmed=molavi_domain_confirmed_offer($confirmSource,$decision,'2026-11-02T00:00:00+00:00',[$origRow,$gilaniRow]);
dedupe_same($confirmed['Product ID']??null,'prod-orig','5 owner-confirm keeps the offer\'s existing product id');
// 6. Owner-confirm resolves an unlinked offer to the existing row by name.
$confirmSoya=['Product Name'=>'سویا ۲۰۰گرمی هرول:','Channel Username'=>'top_shop_rahimi','Package Count'=>'24','Weight'=>'200 گرم',
    'Sale Price'=>75000,'Consumer Price'=>99900,'Price'=>75000,'Actual Price'=>99900,'Package Price'=>'','Price Type'=>'unit','Currency'=>'IRT',
    'Packaging'=>'کارتن','Volume'=>'','Category'=>'سویا','Variation Type'=>'۲۰۰گرمی','Stock Status'=>'Available','Description'=>'','Brand'=>'',
    'Min Qty'=>1,'Message ID'=>'7263','Batch ID'=>'e1f9fa4f147c49389cfe427aa59e88a8','Message Timestamp'=>'1791734121','Source Post URL'=>'',
    'Forwarded By'=>'','Image File ID'=>'','Image File Unique ID'=>'','Reference Snapshot ID'=>'','Reference Match State'=>'','Reference Match ID'=>'',
    'Reference Price Role Hint'=>'','Reference Decision ID'=>'','Reference Usage Warning'=>'','Review Reason'=>'','Offer ID'=>'off-new-1',
    'Extraction Confidence Score'=>0.95,'Confidence'=>0.95];
$confirmedSoya=molavi_domain_confirmed_offer($confirmSoya,$decision,'2026-11-02T00:00:00+00:00',molavi_domain_records(dedupe_tables([$soyaRow],[])['Products']));
dedupe_same($confirmedSoya['Product ID']??null,'prod-soya','6 owner-confirm resolves the unlinked offer to the existing row');
$confirmGilani=array_merge($confirmSoya,['Product Name'=>'گیلاني ۲۵۰گرم :','Package Count'=>'24','Weight'=>'250 گرم','Sale Price'=>295000,
    'Consumer Price'=>370000,'Price'=>295000,'Actual Price'=>370000]);
$confirmedGilani=molavi_domain_confirmed_offer($confirmGilani,$decision,'2026-11-02T00:00:00+00:00',$gilaniRecords);
dedupe_same($confirmedGilani['Product ID']??null,'','6 owner-confirm leaves an ambiguous name empty rather than minting a dangling id');
// 7. Resolver units.
$resolved=molavi_domain_resolve_product_by_name($soyaRecords,'سویا ۲۰۰گرمی هرول:','top_shop_rahimi');
dedupe_same($resolved['status']??null,'unique','7 variant spelling resolves unique');
dedupe_same($resolved['product_id']??null,'prod-soya','7 variant spelling resolves to the existing id');
dedupe_same(molavi_domain_resolve_product_by_name($gilaniRecords,'گیلانی ۲۵۰گرم :','top_shop_rahimi')['status']??null,'ambiguous','7 two rows sharing a name are ambiguous');
dedupe_same(molavi_domain_resolve_product_by_name($gilaniRecords,'گیلانی ۲۵۰گرم :','top_shop_rahimi')['product_ids']??null,['prod-g1','prod-g2'],'7 ambiguous lists both product ids');
dedupe_same(molavi_domain_resolve_product_by_name($soyaRecords,'کالای ناموجود','top_shop_rahimi')['status']??null,'none','7 unmatched name resolves to none');
dedupe_same(molavi_domain_resolve_product_by_name($soyaRecords,'سویا ۲۰۰گرمی هرول:','other_channel')['status']??null,'none','7 a name match under another channel does not merge');
dedupe_same(molavi_domain_resolve_product_by_name($soyaRecords,'','top_shop_rahimi')['status']??null,'none','7 empty name resolves to none');
$dupRows=molavi_domain_records(dedupe_tables([
    dedupe_product(['Product ID'=>'prod-tuna','Product Name'=>'تن مرغ','Latest Offer ID'=>'off-t-1']),
    dedupe_product(['Product ID'=>'prod-tuna','Product Name'=>'تن مرغ','Latest Offer ID'=>'off-t-2'])],[])['Products']);
dedupe_same(molavi_domain_resolve_product_by_name($dupRows,'تن مرغ','top_shop_rahimi')['status']??null,'unique','7 duplicate rows for one product still resolve');
foreach(glob($root.'/*') as $file)unlink($file);rmdir($root);
echo 'PASS native dedupe on import '.$count." checks\n";
