<?php
/** Native harness: stale-derived Stock Status in molavi_domain_reconcile_product.
 * Proves the 2026-12-01 item-10 fix: a sheet 'Out of Stock' the system itself
 * derived from an earlier offer prefix is stale system output, not a manual edit,
 * so the server value wins — while every genuine manual edit stays preserved.
 * Run: php tests/native_sheet_conflicts_stale_derived.php (must print PASS).
 * Mirrors tests/native_sheet_conflicts.php: same a-la-carte requires, in-memory
 * Products sheet stub, temp SQLite state root.
 */
declare(strict_types=1);
define('ABSPATH','/synthetic/');define('MOLAVI_STATE_ROOT',sys_get_temp_dir().'/molavi-sheet-conflicts-stale-'.bin2hex(random_bytes(6)));
function add_action(...$args){}function add_filter(...$args){}
foreach(['state-host','domain-core','domain-schemas','domain-gateway','domain-reference-parser','domain-reference-store','domain-reference-workflow',
    'domain-products','domain-publisher','domain-product-derivation','domain-sheet-conflicts'] as $file)require __DIR__.'/../shop-wp/molavi-shop/runtime-host/molavi-'.$file.'.php';
$root=molavi_state_root();foreach(['pipeline','reference'] as $store){$db=new SQLite3($root.'/'.$store.'.sqlite3');$db->close();}$count=0;
function stale_same($actual,$expected,$label){global $count;if(molavi_domain_json($actual)!==molavi_domain_json($expected))throw new RuntimeException($label.' '.molavi_domain_json(['actual'=>$actual,'expected'=>$expected]));$count++;}
function stale_seed($store,$seed){$db=molavi_domain_db($store);foreach($store==='pipeline'?['jobs','sheet_sync_conflicts']:['reference_snapshots','reference_active','reference_item_decisions','reference_item_inheritances'] as $table)$db->exec('DELETE FROM '.$table);
    foreach($seed as $step)molavi_domain_sql($db,$step['sql'],$step['params']);$db->close();}
function molavi_domain_sheets($names,$fresh=false){
    return $GLOBALS['stale_tables'];
}
function molavi_domain_sheet_fields($name,$row,$headers,$values){
    foreach($values as $field=>$value)$GLOBALS['stale_tables'][$name][$row-1][array_search($field,$headers,true)]=$value;}
function stale_row(array $headers,array $values): array {
    $row=array_fill_keys($headers,'');
    foreach($values as $field=>$value)$row[$field]=$value;
    return $row;
}
function stale_tables(array $headers,array $existing): void {
    $GLOBALS['stale_tables']=['Products'=>[$headers,array_map(static fn($header)=>$existing[$header]??'', $headers)],'Offers'=>[[]]];
}
function stale_conflicts(): array {
    return molavi_domain_read('pipeline',static function($db){$rows=molavi_domain_rows($db,'SELECT field,state FROM sheet_sync_conflicts ORDER BY field');
        foreach($rows as &$row){unset($row['created_at'],$row['resolved_at']);}unset($row);return $rows;});
}
function stale_sheet_stock(): string {
    $headers=$GLOBALS['stale_tables']['Products'][0];
    $records=molavi_domain_records($GLOBALS['stale_tables']['Products']);
    return (string)molavi_domain_py_value($records[0]['Stock Status']??null,'');
}
function stale_sheet_field(string $field): string {
    $records=molavi_domain_records($GLOBALS['stale_tables']['Products']);
    return (string)molavi_domain_py_value($records[0][$field]??null,'');
}

$headers=molavi_domain_product_headers();
$identity=['product_id'=>'___________________471319','product_name'=>'چای شهرزاد ۴۰۰گرمی :','channel'=>'molavi','source_revision'=>'reextract:latest:7318:0'];
$common=['Product ID'=>'___________________471319','Product Name'=>'چای شهرزاد ۴۰۰گرمی :','Channel Username'=>'molavi',
    'Latest Offer ID'=>'reextract:latest:7318:0','Import Timestamp'=>'2026-11-06T14:40:24.000Z','Last Updated'=>'2026-11-06T14:40:24.000Z',
    'Sale Price'=>'645000','Consumer Price'=>'1000000','Status'=>'imported'];

// --- helper: prefix-derived canonical stock states ---
$teaOffers=[];
foreach(['out_of_stock','out_of_stock','out_of_stock','اتمام موجودی','out_of_stock','Out of Stock','Out of Stock','Unknown','Unknown','Unknown','Unknown'] as $stock)
    $teaOffers[]=['Stock Status'=>$stock];
$states=molavi_domain_stale_derived_stock_states($teaOffers);
sort($states);
stale_same($states,['Out of Stock','Unknown'],'helper tea 11-offer history yields Unknown + Out of Stock');
stale_same(molavi_domain_stale_derived_stock_states([['Stock Status'=>'Available'],['Stock Status'=>'Unknown'],['Stock Status'=>'Unknown']]),['Available','Unknown'],'helper history without out-of-stock has no Out of Stock state');
stale_same(molavi_domain_stale_derived_stock_states([['Stock Status'=>'Unknown']]),[],'helper single offer has no strict prefix');
stale_same(molavi_domain_stale_derived_stock_states([]),[],'helper empty history');
$teaStale=['Stock Status'=>['Unknown','Out of Stock']];

// --- case 1: the tea — stale 'outofstock' flips to the server 'Unknown' ---
stale_seed('pipeline',[]);stale_seed('reference',[]);
$existing=stale_row($headers,array_replace($common,['Stock Status'=>'outofstock']));
$base=stale_row($headers,array_replace($common,['Stock Status'=>'Unknown']));
$server=stale_row($headers,array_replace($common,['Stock Status'=>'Unknown']));
stale_tables($headers,$existing);
molavi_domain_reconcile_product($existing,$base,$server,$identity,$teaStale);
stale_same(stale_sheet_stock(),'Unknown','tea stale outofstock flips to Unknown');
stale_same(stale_conflicts(),[],'tea flip records no conflict');
// --- case 2: genuine manual out-of-stock (system never derived it) stays ---
stale_seed('pipeline',[]);stale_seed('reference',[]);
$existing=stale_row($headers,array_replace($common,['Stock Status'=>'Out of Stock']));
stale_tables($headers,$existing);
molavi_domain_reconcile_product($existing,$base,$server,$identity,['Stock Status'=>['Unknown']]);
stale_same(stale_sheet_stock(),'Out of Stock','manual Out of Stock never derived stays preserved');
stale_same(stale_conflicts(),[],'manual Out of Stock records no conflict');
// --- case 3: manual 'Available' stays, even though the server says Unknown ---
stale_seed('pipeline',[]);stale_seed('reference',[]);
$existing=stale_row($headers,array_replace($common,['Stock Status'=>'Available']));
stale_tables($headers,$existing);
molavi_domain_reconcile_product($existing,$base,$server,$identity,$teaStale);
stale_same(stale_sheet_stock(),'Available','manual Available stays preserved');
stale_same(stale_conflicts(),[],'manual Available records no conflict');
// --- case 4: stale-derived 'Available' ALSO stays (narrowed rule: only the blocking state flips) ---
stale_seed('pipeline',[]);stale_seed('reference',[]);
$existing=stale_row($headers,array_replace($common,['Stock Status'=>'Available']));
stale_tables($headers,$existing);
molavi_domain_reconcile_product($existing,$base,$server,$identity,['Stock Status'=>['Available','Unknown']]);
stale_same(stale_sheet_stock(),'Available','stale-derived Available stays preserved by the narrowed rule');
// --- case 5: Persian spelling 'اتمام موجودی' flips via the canonical match ---
stale_seed('pipeline',[]);stale_seed('reference',[]);
$existing=stale_row($headers,array_replace($common,['Stock Status'=>'اتمام موجودی']));
stale_tables($headers,$existing);
molavi_domain_reconcile_product($existing,$base,$server,$identity,$teaStale);
stale_same(stale_sheet_stock(),'Unknown','Persian out-of-stock spelling flips via canonical match');
// --- case 6: server also says out of stock — sheet stays (fail-closed) ---
stale_seed('pipeline',[]);stale_seed('reference',[]);
$existing=stale_row($headers,array_replace($common,['Stock Status'=>'outofstock']));
$baseOut=stale_row($headers,array_replace($common,['Stock Status'=>'Out of Stock']));
$serverOut=stale_row($headers,array_replace($common,['Stock Status'=>'Out of Stock']));
stale_tables($headers,$existing);
molavi_domain_reconcile_product($existing,$baseOut,$serverOut,$identity,$teaStale);
stale_same(stale_sheet_stock(),'outofstock','sheet stays when the server also says out of stock');
// --- case 7: other fields are untouched by the Stock Status scoping ---
stale_seed('pipeline',[]);stale_seed('reference',[]);
$existing=stale_row($headers,array_replace($common,['Stock Status'=>'Unknown','Confidence'=>'1','Extraction Confidence Score'=>'1']));
$baseConf=stale_row($headers,array_replace($common,['Stock Status'=>'Unknown','Confidence'=>'0.95','Extraction Confidence Score'=>'0.95']));
$serverConf=stale_row($headers,array_replace($common,['Stock Status'=>'Unknown','Confidence'=>'0.95','Extraction Confidence Score'=>'0.95']));
stale_tables($headers,$existing);
molavi_domain_reconcile_product($existing,$baseConf,$serverConf,$identity,$teaStale);
stale_same(stale_sheet_field('Confidence'),'1','Confidence manual value stays (fix is Stock Status only)');
stale_same(stale_sheet_field('Extraction Confidence Score'),'1','Extraction Confidence manual value stays (fix is Stock Status only)');
stale_same(stale_sheet_stock(),'Unknown','Stock Status in sync stays Unknown');
stale_same(stale_conflicts(),[],'other-field case records no conflict');
// --- case 8: regression — ordinary server_to_sheet still writes ---
stale_seed('pipeline',[]);stale_seed('reference',[]);
$existing=stale_row($headers,array_replace($common,['Sale Price'=>'0']));
$baseSale=stale_row($headers,array_replace($common,['Sale Price'=>'0']));
$serverSale=stale_row($headers,array_replace($common,['Sale Price'=>'75000']));
stale_tables($headers,$existing);
molavi_domain_reconcile_product($existing,$baseSale,$serverSale,$identity,$teaStale);
stale_same(stale_sheet_field('Sale Price'),'75000','ordinary server_to_sheet still writes the sale price');
// --- case 9: regression — genuine conflict still records, no write ---
stale_seed('pipeline',[]);stale_seed('reference',[]);
$existing=stale_row($headers,array_replace($common,['Sale Price'=>'100']));
stale_tables($headers,$existing);
molavi_domain_reconcile_product($existing,$baseSale,$serverSale,$identity,$teaStale);
stale_same(stale_sheet_field('Sale Price'),'100','genuine conflict does not write');
stale_same(stale_conflicts(),[['field'=>'Sale Price','state'=>'open']],'genuine conflict is recorded open');
// --- case 10: backward compatibility — no 5th arg behaves exactly as before ---
stale_seed('pipeline',[]);stale_seed('reference',[]);
$existing=stale_row($headers,array_replace($common,['Stock Status'=>'outofstock']));
stale_tables($headers,$existing);
molavi_domain_reconcile_product($existing,$base,$server,$identity);
stale_same(stale_sheet_stock(),'outofstock','without the stale set the old sheet_to_server preservation holds');
stale_same(stale_conflicts(),[],'backward-compatible call records no conflict');
foreach(glob($root.'/*') as $file)unlink($file);rmdir($root);echo 'PASS native Sheet conflicts stale-derived '.$count." checks\n";
