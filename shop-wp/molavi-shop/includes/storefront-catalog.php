<?php
/** Bounded public product rendering over a cached, non-personal catalog index. */
declare(strict_types=1);
namespace Molavi\Elementor;
if (!defined('ABSPATH')) { exit; }

function molavi_storefront_search_key(string $value): string {
    $plain=wp_strip_all_tags($value);
    $value=strtr(function_exists('mb_strtolower')?mb_strtolower($plain,'UTF-8'):strtolower($plain),[
        'ي'=>'ی','ى'=>'ی','ك'=>'ک','۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',"\u{200c}"=>' ']);
    return trim((string)preg_replace('/\s+/u',' ',$value));
}
function molavi_storefront_public_index(): array {
    $strict=\molavi_sale_offer_policy_active();
    $cached=get_transient('molavi_public_catalog_v3');
    if(is_array($cached)) {
        $now=time();
        return $strict?array_filter($cached,static fn($row)=>$row['expires_at']>$now):$cached;
    }
    $rows=[];
    foreach(wc_get_products(['status'=>'publish','limit'=>-1,'return'=>'objects']) as $product){
        if(!$product instanceof \WC_Product||!$product->is_purchasable()||!$product->is_in_stock())continue;
        $id=$product->get_id();$category=molavi_storefront_product_category($product);
        $date=$product->get_date_created();
        // Variant family: one card per parent; flavour/size labels are
        // searchable so a variant search finds its family.
        $variantSearch='';
        if((string)$product->get_meta('_molavi_variant_group_key',true)!==''
            &&(string)$product->get_meta('_molavi_variant_label',true)===''){
            foreach(\molavi_variant_children($product) as $variation){
                $variantSearch.=' '.(string)$variation->get_meta('_molavi_variant_label',true)
                    .' '.(string)$variation->get_meta('_molavi_variant_kind',true);
            }
        }
        $rows[(string)$id]=['id'=>$id,'name'=>molavi_storefront_card_product_name($product),
            'search'=>molavi_storefront_search_key($product->get_name().' '.$category.' '.(string)$product->get_meta('_molavi_packaging').$variantSearch),
            'category'=>$category,'created'=>$date?$date->getTimestamp():0,
            'expires_at'=>(int)$product->get_meta('_molavi_sale_offer_expires_at',true)];
    }
    set_transient('molavi_public_catalog_v3',$rows,60);
    return $rows;
}
function molavi_storefront_catalog_page(array $params=[]): array {
    $index=molavi_storefront_public_index();$quote=\molavi_quote();
    $query=isset($params['molavi_q'])&&is_scalar($params['molavi_q'])?molavi_storefront_search_key((function_exists('mb_substr')?mb_substr((string)$params['molavi_q'],0,100):substr((string)$params['molavi_q'],0,200))):'';
    $category=isset($params['category'])&&is_scalar($params['category'])?sanitize_text_field((string)$params['category']):'';
    $sort=isset($params['sort'])&&is_string($params['sort'])?$params['sort']:'newest';
    $page=max(1,min(10000,(int)($params['catalog_page']??1)));
    $favorites=null;
    if(isset($params['ids'])&&is_string($params['ids']))$favorites=array_slice(array_filter(array_map('absint',explode(',',$params['ids']))),0,1000);
    $rows=array_values(array_filter($index,static function(array $row) use($query,$category,$favorites): bool {
        return ($query===''||strpos($row['search'],$query)!==false)
            && ($category===''||$row['category']===$category)
            && ($favorites===null||in_array($row['id'],$favorites,true));
    }));
    $unitOf=static function(int $id) use($quote): int {
        if(isset($quote['units'][(string)$id]))return (int)$quote['units'][(string)$id];
        $min=0;
        foreach(\molavi_catalog_map() as $lineId=>$line){
            if((int)($line['parent_id']??0)===$id&&isset($quote['units'][(string)$lineId])){
                $unit=(int)$quote['units'][(string)$lineId];
                if($min===0||$unit<$min)$min=$unit;
            }
        }
        return $min;
    };
    usort($rows,static function(array $a,array $b) use($sort,$quote,$unitOf): int {
        if(in_array($sort,['cheap','dear'],true)){
            $difference=$unitOf((int)$a['id'])<=>$unitOf((int)$b['id']);
            if($difference!==0)return $sort==='dear'?-$difference:$difference;
        }
        if($sort==='name')return strcmp($a['name'],$b['name']);
        return ($b['created']<=>$a['created'])?:($b['id']<=>$a['id']);
    });
    $products=[];
    foreach(array_slice($rows,($page-1)*24,24) as $row){
        $product=wc_get_product($row['id']);
        // Recheck active eligibility after the index cache, before presenting a purchase action.
        if($product instanceof \WC_Product&&$product->is_purchasable()&&$product->is_in_stock())$products[]=$product;
    }
    $categories=array_values(array_unique(array_filter(array_column($index,'category'))));sort($categories,SORT_STRING);
    return ['products'=>$products,'quote'=>$quote,'page'=>$page,'total'=>count($rows),
        'has_more'=>$page*24<count($rows),'categories'=>$categories];
}
function molavi_catalog_public_rows(array $ids): array {
    $map=\molavi_catalog_map();$public=[];
    $expanded=[];
    foreach(array_unique(array_map('absint',$ids)) as $id){
        $expanded[]=$id;
        $product=wc_get_product($id);
        if($product instanceof \WC_Product
            &&(string)$product->get_meta('_molavi_variant_group_key',true)!==''
            &&(string)$product->get_meta('_molavi_variant_label',true)===''){
            foreach(\molavi_variant_children($product) as $variation)$expanded[]=$variation->get_id();
        }
        // A retired old simple resolves to its migrated variation.
        if($product instanceof \WC_Product){
            $migrated=(int)$product->get_meta('_molavi_migrated_variation_id',true);
            if($migrated>0)$expanded[]=$migrated;
        }
    }
    foreach(array_unique($expanded) as $id){
        $row=$map[(string)$id]??null;$product=wc_get_product($id);
        if(!$product instanceof \WC_Product)continue;
        if(!$row){
            // Parent summary row (favorites/search): priced through its
            // variations, never with a price of its own.
            if((string)$product->get_meta('_molavi_variant_group_key',true)===''
                ||(string)$product->get_meta('_molavi_variant_label',true)!=='')continue;
            $image=wp_get_attachment_image_url($product->get_image_id(),'woocommerce_thumbnail');
            $public[(string)$id]=['name'=>$product->get_name(),'min'=>1,'pack_size'=>0,
                'household_unit'=>1,'shop_unit'=>1,'household_threshold_units'=>1,'shop_threshold_units'=>1,
                'shelf'=>0,'discountable'=>0,'household_max_discount'=>0,'shop_max_discount'=>0,
                'parent_id'=>0,'variant_label'=>'','variant_kind'=>(string)$product->get_meta('_molavi_variant_kind',true),
                'image'=>$image?:wc_placeholder_img_src('woocommerce_thumbnail'),'url'=>$product->get_permalink()];
            continue;
        }
        $image=wp_get_attachment_image_url($product->get_image_id(),'woocommerce_thumbnail');
        if(!$image&&(int)($row['parent_id']??0)>0){
            $parent=wc_get_product((int)$row['parent_id']);
            if($parent instanceof \WC_Product)$image=wp_get_attachment_image_url($parent->get_image_id(),'woocommerce_thumbnail');
        }
        $url=$product->get_permalink();
        if((int)($row['parent_id']??0)>0){
            $parent=wc_get_product((int)$row['parent_id']);
            if($parent instanceof \WC_Product)$url=$parent->get_permalink();
        }
        $public[(string)$id]=array_intersect_key($row,array_flip(['name','min','pack_size','household_unit','shop_unit','household_threshold_units','shop_threshold_units','shelf','discountable','household_max_discount','shop_max_discount','parent_id','variant_label','variant_kind']))
            +['image'=>$image?:wc_placeholder_img_src('woocommerce_thumbnail'),'url'=>$url];
    }
    return $public;
}
function molavi_storefront_catalog_ajax(): void {
    $params=wp_unslash($_GET);
    $result=molavi_storefront_catalog_page(is_array($params)?$params:[]);
    $ids=array_map(static function($p){return $p->get_id();},$result['products']);
    if(($params['format']??'')==='collection'){
        nocache_headers();wp_send_json_success(['catalog'=>molavi_catalog_public_rows($ids),
            'quote'=>$result['quote'],'page'=>$result['page'],'total'=>$result['total'],
            'has_more'=>$result['has_more'],'buyer_type'=>\molavi_buyer_type()]);
    }
    ob_start();foreach($result['products'] as $product)molavi_render_storefront_card($product,$result['quote']);$html=(string)ob_get_clean();
    nocache_headers();wp_send_json_success(['html'=>$html,'catalog'=>molavi_catalog_public_rows($ids),
        'page'=>$result['page'],'total'=>$result['total'],'has_more'=>$result['has_more'],'buyer_type'=>\molavi_buyer_type()]);
}
add_action('wc_ajax_molavi_catalog',__NAMESPACE__.'\\molavi_storefront_catalog_ajax');
add_action('wc_ajax_nopriv_molavi_catalog',__NAMESPACE__.'\\molavi_storefront_catalog_ajax');
function molavi_invalidate_public_index(): void {delete_transient('molavi_public_catalog_v2');delete_transient('molavi_public_catalog_v3');}
add_action('woocommerce_update_product',__NAMESPACE__.'\\molavi_invalidate_public_index');
add_action('woocommerce_new_product',__NAMESPACE__.'\\molavi_invalidate_public_index');
add_action('woocommerce_product_set_stock_status',__NAMESPACE__.'\\molavi_invalidate_public_index');
