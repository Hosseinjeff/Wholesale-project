<?php
/**
 * Round 4 — AI case link by exact product name.
 *
 * Gap: a re-extract offer whose Product ID field is empty leaves its AI
 * case without product_id, so the workbench cannot merge the case onto
 * its product card — the owner sees the hold but no case to act on.
 * Fix: molavi_domain_ai_review_cases() resolves the case's product by
 * exact (normalised) product name, but ONLY when the name matches
 * exactly one product in the Products sheet.
 *
 * Negative control: run with MOLAVI_AI_REVIEW_MODEL_FILE pointing at
 * the pre-fix (main 3fdb913) copy of molavi-domain-ai-review-model.php.
 * The helper does not exist there, so the link never happens and the
 * assertions below FAIL — proving this harness detects the gap.
 */
declare(strict_types=1);
define('ABSPATH','/synthetic/');
define('MOLAVI_STATE_ROOT',sys_get_temp_dir().'/molavi-ai-case-link-'.bin2hex(random_bytes(6)));
function add_action(...$args){}function add_filter(...$args){}
$aiReviewModel=getenv('MOLAVI_AI_REVIEW_MODEL_FILE')?:__DIR__.'/../shop-wp/molavi-shop/runtime-host/molavi-domain-ai-review-model.php';
foreach(['state-host','domain-core','domain-schemas','domain-reference-parser','domain-reference-store','domain-products','domain-publisher','domain-product-derivation','domain-sheet-conflicts',
    'domain-reference-matching','domain-reference-reviews','domain-publication-recovery'] as $file)require __DIR__.'/../shop-wp/molavi-shop/runtime-host/molavi-'.$file.'.php';
require $aiReviewModel;
$root=molavi_state_root();foreach(['pipeline','reference'] as $store){$db=new SQLite3($root.'/'.$store.'.sqlite3');$db->close();}
$count=0;
function link_same($actual,$expected,$label){global $count;if(molavi_domain_json($actual)!==molavi_domain_json($expected))throw new RuntimeException($label.' '.molavi_domain_json(['actual'=>$actual,'expected'=>$expected]));$count++;}
function link_offer(array $fields): array {
    $base=['Offer ID'=>'','Product ID'=>'','Product Name'=>'','Channel Username'=>'bonakdarjavan','Channel'=>'bonakdarjavan','Sale Price'=>100000,'Consumer Price'=>'',
        'Status'=>'needs_review','Review Reason'=>'Historical price needs current supplier verification','Message ID'=>'1001','Batch ID'=>'reextract:test',
        'Message Timestamp'=>'2026-10-01T00:00:00+00:00','Source Timestamp Basis'=>'','Source Post Created At'=>'2026-10-01T00:00:00+00:00',
        'Source Post Updated At'=>'2026-10-01T00:00:00+00:00','Source Post URL'=>'','Original Message'=>'','Detected Price'=>100000,'Actual Price'=>'',
        'Price Type'=>'','Currency'=>'تومان','Packaging'=>'','Volume'=>'','Category'=>'','Variation Type'=>'','Stock Status'=>'','Brand'=>'','Weight'=>'',
        'Package Count'=>'','Package Price'=>'','Min Qty'=>'','Image File ID'=>'','Image File Unique ID'=>'','Reference Match State'=>'',
        'Reference Match ID'=>'','Reference Price Role Hint'=>'','Media OCR Text'=>''];
    return array_merge($base,$fields);
}
function link_tables(array $offers,array $products): array {
    $offerHeaders=['Offer ID','Product ID','Product Name','Channel Username','Channel','Sale Price','Consumer Price','Status','Review Reason','Message ID','Batch ID',
        'Message Timestamp','Source Timestamp Basis','Source Post Created At','Source Post Updated At','Source Post URL','Original Message','Detected Price','Actual Price',
        'Price Type','Currency','Packaging','Volume','Category','Variation Type','Stock Status','Brand','Weight','Package Count','Package Price','Min Qty',
        'Image File ID','Image File Unique ID','Reference Match State','Reference Match ID','Reference Price Role Hint','Media OCR Text'];
    $productHeaders=['Product ID','Product Name','Sale Price'];
    $offerRows=[$offerHeaders];foreach($offers as $offer)$offerRows[]=array_map(static fn($h)=>$offer[$h]??'',$offerHeaders);
    $productRows=[$productHeaders];foreach($products as $product)$productRows[]=array_map(static fn($h)=>$product[$h]??'',$productHeaders);
    return ['Offers'=>$offerRows,'Products'=>$productRows];
}
function link_first_case(array $tables): array {
    $clock=molavi_domain_timestamp('2026-11-17T00:00:00+00:00');
    [$cases]=molavi_domain_ai_review_cases($tables,null,true,200,$clock);
    if(count($cases)!==1)throw new RuntimeException('expected exactly 1 case, got '.count($cases));
    return $cases[0];
}
$clock=molavi_domain_timestamp('2026-11-17T00:00:00+00:00');
// A. Unlinked offer, exact unique name match -> product_id + confirmed price.
$case=link_first_case(link_tables(
    [link_offer(['Offer ID'=>'off-a','Product Name'=>'گیلانی ۲۵۰گرم :','Message ID'=>'1001','Batch ID'=>'reextract:a'])],
    [['Product ID'=>'prod-gilani','Product Name'=>'گیلانی ۲۵۰گرم :','Sale Price'=>85000]]));
link_same($case['product_id']??null,'prod-gilani','A exact unique name links the case');
link_same($case['confirmed_sale_price']??null,85000,'A confirmed price comes from the matched product');
// B. Ambiguous name (two products share it) -> no link (fail closed).
$case=link_first_case(link_tables(
    [link_offer(['Offer ID'=>'off-b','Product Name'=>'شکر دولیتل','Message ID'=>'1002','Batch ID'=>'reextract:b'])],
    [['Product ID'=>'prod-s1','Product Name'=>'شکر دولیتل','Sale Price'=>140000],
     ['Product ID'=>'prod-s2','Product Name'=>'شکر دولیتل','Sale Price'=>145000]]));
link_same($case['product_id']??null,null,'B ambiguous name does not link');
link_same($case['confirmed_sale_price']??null,null,'B ambiguous name sets no confirmed price');
// C. No name match at all -> no link.
$case=link_first_case(link_tables(
    [link_offer(['Offer ID'=>'off-c','Product Name'=>'کالای ناموجود','Message ID'=>'1003','Batch ID'=>'reextract:c'])],
    [['Product ID'=>'prod-other','Product Name'=>'چیز دیگر','Sale Price'=>1000]]));
link_same($case['product_id']??null,null,'C unmatched name does not link');
// D. Already linked -> the offer's own Product ID wins, never overridden.
$case=link_first_case(link_tables(
    [link_offer(['Offer ID'=>'off-d','Product ID'=>'prod-orig','Product Name'=>'گیلانی ۲۵۰گرم :','Message ID'=>'1004','Batch ID'=>'reextract:d'])],
    [['Product ID'=>'prod-gilani','Product Name'=>'گیلانی ۲۵۰گرم :','Sale Price'=>85000],
     ['Product ID'=>'prod-orig','Product Name'=>'چیز دیگر','Sale Price'=>90000]]));
link_same($case['product_id']??null,'prod-orig','D existing product_id is kept');
link_same($case['confirmed_sale_price']??null,90000,'D confirmed price follows the kept product_id');
// E. Name variant (Arabic ي/ك + trailing punctuation) still links.
$case=link_first_case(link_tables(
    [link_offer(['Offer ID'=>'off-e','Product Name'=>'کاپوچینو تیمز','Message ID'=>'1005','Batch ID'=>'reextract:e'])],
    [['Product ID'=>'prod-cap','Product Name'=>'کاپوچينو تيمز:','Sale Price'=>800000]]));
link_same($case['product_id']??null,'prod-cap','E Arabic-letter/punctuation variant links');
// F. Matched name but no confirmed price -> product_id set, price absent.
$case=link_first_case(link_tables(
    [link_offer(['Offer ID'=>'off-f','Product Name'=>'تن مرغ','Message ID'=>'1006','Batch ID'=>'reextract:f'])],
    [['Product ID'=>'prod-tuna','Product Name'=>'تن مرغ','Sale Price'=>'']]));
link_same($case['product_id']??null,'prod-tuna','F matched name links even without a price');
link_same($case['confirmed_sale_price']??null,null,'F no confirmed price when the product has none');
// G. Same product name on two rows for the SAME product_id is not ambiguous.
$case=link_first_case(link_tables(
    [link_offer(['Offer ID'=>'off-g','Product Name'=>'تن مرغ','Message ID'=>'1007','Batch ID'=>'reextract:g'])],
    [['Product ID'=>'prod-tuna','Product Name'=>'تن مرغ','Sale Price'=>120000],
     ['Product ID'=>'prod-tuna','Product Name'=>'تن مرغ','Sale Price'=>120000]]));
link_same($case['product_id']??null,'prod-tuna','G duplicate rows for one product still link');
foreach(glob($root.'/*') as $file)unlink($file);rmdir($root);
echo 'PASS native AI case link by name '.$count." checks\n";
