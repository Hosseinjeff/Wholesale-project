# 03 Catalog publication, inventory and pricing inputs

Source revision `dd7367d`.

Use this chunk for what can be sold, how a supplier offer reaches WooCommerce, how owned stock is handled, and what makes a price eligible. WordPress owns publication and inventory. WooCommerce is the customer-facing product and order system.

## From an offer to the public catalog

- Keep supplier source evidence, each offer, the product identity, and the WooCommerce SKU linked. Do not join variants solely on a similar title or refresh an older supplier timestamp during replay. A missing or mismatched latest offer link must be resolved from source evidence or held. Operator-approved buyer quantity steps can differ from the supplier's procurement pack.
- Supplier freshness follows the original verified source timestamp or an accepted evidence decision. The documented baseline warns at seven days and blocks new requests at fourteen days, subject to the active policy. A verified unavailable offer is held. Unknown stock can be eligible under the request policy, and the storefront should describe only the availability it can substantiate.
- Native publication uses the WordPress records and permissions, chooses the effective eligible offer, and issues a guarded WooCommerce projection. Preserve held products' visibility and purchase gates, stable SKU mapping, and receipt or retry semantics. If authoritative eligibility cannot be read during an active native path, do not expose affected items for sale.
- A supplier quote, independently owned stock and a consumer/reference price are different fields. Keep supplier cost and price floors internal. Reference matches can support source and price checks. They cannot establish a fresh supplier commitment.
- Owned stock is lot-based. Record quantity, cost, dates, expiry and approved adjustments with the receipt and its revision. Reserve eligible stock by lot before purchasing the shortage in whole supplier packs. Track surplus as inventory only after receipt. Clearance uses its separate lot and market evidence rules, with near-cost controls and review when inputs are stale or uncertain.
- Customer basket pricing is implemented in the storefront plugin. Keep the current allowed price band and buyer-policy guards in sync with publication. Chunk 04 covers quantities, caps and the calculation shown to customers.

## Sale offer gates

A dated supplier cost and a current regular price are evaluated independently. Normalize both to the same pack before checking that a discountable spread exists. An eligible offer expires at the earlier of its supplier and regular-price deadlines. Inspect regular-price sync, accepted evidence and source-link receipts when the public blocker is `regular_price`.

Image attachment is a separate publish step with retry receipts. The first 404 or 410 can be transient. Keep the recorded retry due time and the confirmation window before retiring a supplier image.

## Diagnostic order

For an item missing from WooCommerce, inspect its accepted offer and entity IDs, then its publication holds and eligibility, then the recent publication receipt and WooCommerce SKU mapping. For an inventory discrepancy, inspect the lot receipt and reservation history first. A failed connector read and a valid empty projection require different handling.

## Full source

- [Products, permissions and native catalog publisher](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-publisher.php)
- [Publication recovery and receipts](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-publication-recovery.php)
- [Offer state and WooCommerce eligibility](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-sale-offers.php)
- [Accepted price evidence records](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-accepted-source-prices.php)
- [Verification and revision checks](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-supplier-prices.php)
- [Lot events, reservations and stock actions](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-inventory.php)
- [WooCommerce projection and product updates](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/sync.php)
- [Clearance integration](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/clearance-pricing.php)
- [Source-link integrity and freshness evidence](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/docs/products-streamline-integrity.md)
- [Publication recovery scenarios](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/native_publication_recovery.php)
- [Catalog and source integrity](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_public_catalog_integrity.py)
- [Freshness timestamp and evidence behavior](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_supplier_freshness.py)
- [Lot reconciliation and reservations](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_inventory_lots.py)
- [Regular-price verification and synchronization](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-regular-price-sync.php)
- [Recoverable accepted-offer links and evidence](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-source-offer-recovery.php)
- [Regular-price acceptance and provenance](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/native_regular_price_sync.php)
- [Clearance and near-cost policy cases](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_clearance_pricing.py)
- [Supplier image retry and hold tests](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/native_dead_image_holds.php)

## Selected source

These paths show two distinct boundaries. The publication permission check protects product visibility. Pack planning calculates the supplier purchase quantity after allocating owned stock.

### Publication hold lookup

```php
function molavi_domain_publication_blocks(SQLite3 $db,float $now): array {
    $tables=array_column(molavi_domain_rows($db,"SELECT name FROM sqlite_master WHERE type='table'
        AND name IN ('autopilot_log','autopilot_holds')"),'name');
    $blocked=[];
    if(in_array('autopilot_log',$tables,true)) {
        $columns=array_column(molavi_domain_rows($db,'PRAGMA table_info(autopilot_log)'),'name');
        if(!array_diff(['product_id','gate','action','result','verdict','created_at'],$columns)) {
            foreach(molavi_domain_rows($db,"SELECT DISTINCT product_id FROM autopilot_log WHERE verdict='flag'
                AND gate='admission' AND action='live' AND result='admitted' AND created_at>=?",[$now-7*86400]) as $row)
                $blocked[$row['product_id']]='flagged';
        }
    }
    if(in_array('autopilot_holds',$tables,true)) {
        foreach(molavi_domain_rows($db,"SELECT product_id FROM autopilot_holds WHERE gate='admission_owner'") as $row)
            $blocked[$row['product_id']]='owner_hold';
    }
    return $blocked;
}
```

[shop-wp/molavi-shop/runtime-host/molavi-domain-publisher.php, lines 86–103](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-publisher.php#L86-L103)

### Public sale permission

```php
function molavi_domain_storefront_permits_sale(string $productId): bool {
    if($productId===''||!get_option('molavi_state_active',false))return true;
    if(!isset($GLOBALS['molavi_storefront_blocks'])) {
        try {
            $db=new SQLite3(molavi_state_path('pipeline'),SQLITE3_OPEN_READONLY);
            try {
                $db->enableExceptions(true);
                $db->busyTimeout(1000);
                $GLOBALS['molavi_storefront_blocks']=molavi_domain_publication_blocks($db,time());
            } finally { $db->close(); }
        } catch(Throwable $error) {
            error_log('[molavi-publisher] storefront_hold_read_failed');
            $GLOBALS['molavi_storefront_blocks']=false;
        }
    }
    $blocks=$GLOBALS['molavi_storefront_blocks'];
    return is_array($blocks)&&!isset($blocks[$productId]);
}
```

[shop-wp/molavi-shop/runtime-host/molavi-domain-publisher.php, lines 112–129](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-publisher.php#L112-L129)

### Owned stock and supplier pack calculation

```php
function molavi_domain_plan_packs(int $demand,int $stock,int $pack):array {
    molavi_domain_whole($demand,true);molavi_domain_whole($stock,true);molavi_domain_whole($pack);
    $used=min($demand,$stock);$packs=intdiv($demand-$used+$pack-1,$pack);
    return ['customer_units'=>$demand,'owned_stock_used'=>$used,'supplier_packs'=>$packs,'supplier_units'=>$packs*$pack,'unallocated_after_fulfillment'=>$packs*$pack-($demand-$used)];
}
```

[shop-wp/molavi-shop/runtime-host/molavi-domain-inventory.php, lines 6–10](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-inventory.php#L6-L10)

### Independent sale price gates

```php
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
```

[shop-wp/molavi-shop/runtime-host/molavi-domain-sale-offers.php, lines 138–155](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-sale-offers.php#L138-L155)
