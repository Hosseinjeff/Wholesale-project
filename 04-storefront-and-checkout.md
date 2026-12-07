# 04 Storefront, basket and checkout

Source revision `dd7367d`.

Use this chunk for the Persian storefront, price display, buyer profiles, cart changes, favorites, checkout and Tehran delivery. The WordPress plugin extends WooCommerce and Elementor. WooCommerce handles the actual cart, checkout, orders, shipping and gateway events.

## Customer behavior

- Keep the household and small-shop buyer modes. They have distinct price caps, qualifying quantities and allowed order increments. Show the maximum discount a customer could reach and the current discount the basket actually receives. The quoted price already contains the current discount. Fixed-price lines do not contribute to the qualifying value. Buyer mode and an approved full-pack quantity can change the effective line price.
- Measure discount progress from the eligible basket at the profile's active unlock setting. Keep the supplier cost and internal floors on the server. WooCommerce recomputes checkout eligibility and prices. Front-end quotes must use the server's current buyer mode, cart revision and allowed quantities.
- The catalog uses a short-lived public index, paginated results, Persian-normalized search, and a fresh eligibility check for returned products. The UI discards stale responses after cart/profile changes. Return only public product facts and the current quote. Preserve stable loading and retry behavior on mobile and desktop.
- The heart library manages favorites and saved carts independently of the active basket. A saved cart stores product IDs and quantities, and restores against current eligibility, quantity rules and prices. Add and replace are distinct operations with replay receipts. A failed replacement restores the previous Woo cart. The browser holds no historic prices or contact details in the library.
- Guest checkout is enabled. Mobile is required and email is optional subject to the gateway's required fields. Use WooCommerce's native checkout, payment handling and secure order receipt. A successful page render or a received order is insufficient evidence of paid status. Chunk 05 covers the verified payment and fulfillment handoff.
- Tehran shipping uses the applicable WooCommerce zone and configured threshold on the discounted goods subtotal. Keep the free-shipping threshold separate from the discount unlock threshold. The address determines the actual method and final rate. The source includes approved launch defaults, which are estimates until the configured methods and currency are checked.

Current code reads fixed household and shop targets and cap settings from the WordPress discount policy. The source defaults are 5,280,000 and 21,120,000 toman, with cap shares of 45% and 70% of the permitted discount range. The owner can change each independently. The policy queues repricing with a persisted progress receipt. Check the active settings for a live quote. Full-pack-priced lines use their pack treatment and are excluded from the shared qualifying basket total.

## Full source

- [Plugin bootstrap and WooCommerce and Elementor hooks](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/molavi-shop.php)
- [Buyer modes, quantity rules, price curves and server quotes](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/pricing.php)
- [Discount policy and repricing](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/discount-policy.php)
- [Public product index, search and pagination](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/storefront-catalog.php)
- [Shop cards, basket and favorites rendering](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/storefront-renderer.php)
- [Native Woo pages, quote and library integration](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/customer-experience.php)
- [WooCommerce Tehran shipping method](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/delivery.php)
- [Cart and catalog browser interactions](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/shop.js)
- [Catalog, cards and responsive storefront styles](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/storefront.css)
- [Native Woo page styles](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/customer.css)
- [Customer UI decisions and existing checks](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/docs/storefront-customer-upgrade.md)
- [Customer shell and checkout behavior](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/customer_storefront_runtime.php)
- [Profile and pack-level discount calculation](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_full_pack_discount.php)
- [Favorites, saved-cart writes and retry behavior](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_customer_library.php)
- [Browser cart and storefront behavior](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/storefront_interactions.browser.cjs)
- [Discount policy defaults, repricing and idempotency tests](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/discount_policy_runtime.php)

## Selected source

The server-side product quote applies buyer units, available progress, and the full-pack case. The delivery preview is a separate calculation and reads the native shipping configuration when it can.

### Buyer-specific quote

```php
function molavi_catalog_product_price(array $row, int $quantity, string $buyerType, ?float $cartProgress = null): array
{
    $unit = max(1, (int) ($row[$buyerType . '_unit'] ?? $row['min'] ?? 1));
    $thresholdUnits = max(1, (int) ($row[$buyerType . '_threshold_units'] ?? 1));
    $profiled = molavi_profile_curve($row, $row, $buyerType);
    $progress = $cartProgress === null
        ? min(1.0, max(0, $quantity) / ($unit * $thresholdUnits))
        : min(1.0, max(0.0, $cartProgress));
    if (molavi_full_pack_size($row, $quantity, $buyerType) > 0) {
        $progress = 1.0;
    }
    return [
        'price' => molavi_unit_price($profiled, $progress),
        'progress' => $progress,
        'order_unit' => $unit,
        'threshold_units' => $thresholdUnits,
        'threshold_quantity' => $unit * $thresholdUnits,
        'curve' => $profiled,
    ];
}
```

[shop-wp/molavi-shop/includes/pricing.php, lines 246–265](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/pricing.php#L246-L265)

### Delivery estimate

```php
function molavi_delivery_preview(int $goods): array {
    $policy = ['fee'=>250000,'threshold'=>5000000,'configured'=>false,'scope'=>'تهران'];
    if (class_exists('WC_Shipping_Zones')) {
        $choices = [];
        foreach (WC_Shipping_Zones::get_zones() as $zone) {
            foreach (($zone['shipping_methods'] ?? []) as $method) {
                if (($method->id ?? '') !== 'molavi_tehran_delivery' || ($method->enabled ?? '') !== 'yes') { continue; }
                $fee = (string) $method->get_option('fee_toman', '250000');
                $threshold = (string) $method->get_option('threshold_toman', '5000000');
                if (ctype_digit($fee) && ctype_digit($threshold) && (int) $threshold > 0) {
                    $choices[$fee . ':' . $threshold] = ['fee'=>(int)$fee,'threshold'=>(int)$threshold,'configured'=>true,'scope'=>'تهران'];
                }
            }
        }
        if (count($choices) === 1) { $policy = reset($choices); }
    }
    $remaining = max(0, $policy['threshold'] - $goods);
    return $policy + ['remaining'=>$remaining,'qualifies'=>$remaining===0,
        'estimate'=>$remaining===0?0:$policy['fee'],
        'basis'=>'جمع کالاها پس از تخفیف؛ مبلغ قطعی ارسال با نشانی در تسویه‌حساب مشخص می‌شود.'];
}
```

[shop-wp/molavi-shop/includes/customer-experience.php, lines 28–48](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/customer-experience.php#L28-L48)
