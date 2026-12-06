# 05 Orders, payments and fulfillment

Source revision `dd7367d`.

Use this chunk for WooCommerce order handoff, verified payment, owned stock allocation, supplier procurement, customer choices and delivery. WooCommerce owns the order and gateway events. WordPress owns the operational plan, inventory receipts and follow-up state. Sheets projections and Telegram notices are downstream.

## Order lifecycle

1. At checkout, capture purchase facts on the order lines. Keep the buyer profile and order unit, product and Woo SKU, accepted supplier offer, chosen quantity, final total and currency. Repricing the catalog later must leave the accepted order snapshot intact.
2. Separate order creation from paid-order processing. Procurement requires full verified payment. The accepted Woo payment event supplies evidence; the order handoff writes first and retries the same identified receipt on a transient failure. Record the actual gateway or transaction evidence before marking payment, replacement difference or refund complete.
3. Reserve eligible owned lots against the paid lines. Compute shortages by product and supplier pack size. Round up the supplier purchase to whole packs and track the remainder. A procurement proposal needs current source terms and the required supplier evidence. Record a supplier order only once authorized and keep expected and accepted receipt quantities separately.
4. For a supplier shortage, preserve the original paid quote and delivery agreement while the owner checks valid inventory or a compatible supplier. An explicit customer choice may accept a replacement, request a missing-line refund, or cancel the order. An additional payment needs approval and verification. Record the actual refund receipt before closing the settlement.
5. Received stock, packed, dispatched, delivered and aftercare are distinct states. A line with unresolved shortfall or settlement can block packing. Require a dispatch reference and recorded delivery. Preserve assignable follow-up and the audit of actions.

## Handoff behavior

- `includes/order-handoff.php` captures source facts in WooCommerce and sends the native handoff with a replay-safe event key. It saves a pending payload before retrying and uses the native write receipt to mark completion.
- The paid orders API in the WordPress runtime builds the plan and applies follow-up actions. The stock transitions and state changes must commit consistently. Owners review proposed purchases, shortages, replacements and refunds.
- Existing notices are downstream of order persistence. Validate the operational workflow with synthetic orders and fixtures before any gateway or real messages.

## Full source

- [WooCommerce hooks and verified payment handoff](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/order-handoff.php)
- [Native order receipts and projections](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-order-writer.php)
- [Paid-order plan and action interface](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-order-api.php)
- [Paid-order allocation and procurement](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-orders.php)
- [Substitutions, settlements, dispatch and aftercare](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-order-workflows.php)
- [Lot and reservation operations](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-inventory.php)
- [WooCommerce administration surfaces](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/woocommerce-admin.php)
- [Business decisions for payment, Tehran and shortages](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/docs/decisions.md)
- [Native operational transitions](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/native_order_workflows.php)
- [Order snapshots and projection](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/native_order_writer.php)
- [Procurement, shortage and settlement scenarios](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_order_operations.py)
- [Paid-order stock and fulfillment invariants](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_order_fulfillment.py)

## Selected source

Woo records the buyer and accepted offer facts with the line. The recorded payment event becomes a retryable, deduplicated handoff. The packability guard enforces resolution before dispatch can follow.

### Order lines capture accepted source facts

```php
function molavi_capture_order_line_source($item, string $cartItemKey, array $values, $order): void
{
    $product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
    if (!$product instanceof WC_Product) { return; }
    $sku = (string) $product->get_sku();
    $offerId = (string) $product->get_meta('_molavi_supplier_offer_id', true);
    $buyerType = (string) ($order instanceof WC_Order ? $order->get_meta('_molavi_buyer_type', true) : molavi_buyer_type());
    if (!in_array($buyerType, ['household', 'shop'], true)) { $buyerType = molavi_buyer_type(); }
    $item->add_meta_data('_molavi_buyer_type', $buyerType, true);
    $item->add_meta_data('_molavi_order_unit_size', molavi_profile_order_unit($product, $buyerType), true);
    if ($sku !== '') { $item->add_meta_data('_molavi_order_sku', $sku, true); }
    if ($offerId !== '') { $item->add_meta_data('_molavi_order_supplier_offer_id', $offerId, true); }
}
```

[shop-wp/molavi-shop/includes/order-handoff.php, lines 93–105](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/order-handoff.php#L93-L105)

### Payment event and deduplicated handoff

```php
function molavi_sync_order_snapshot(int $orderId, string $transactionId, bool $paymentVerified): void
{
    $order = wc_get_order($orderId);
    if (!$order) {
        return;
    }
    if ($transactionId !== '' && $order->get_transaction_id() === '') {
        $order->set_transaction_id($transactionId);
        $order->save();
    }
    // This hook is emitted by Woo after it accepts payment completion. Use the event
    // as the verification signal; a cached order object may still expose old status.
    $payload = molavi_order_handoff_payload($order, false, $paymentVerified, $transactionId);
    $paidOrder = $payload['order'];
    $eventKey = hash('sha256', wp_json_encode([
        $paidOrder['id'], $paidOrder['payment_status'], $paidOrder['transaction_id'],
        $paidOrder['total'], $paidOrder['currency'], $paidOrder['woo_status'],
    ]));
    if ($order->get_meta('_molavi_paid_handoff_complete') === $eventKey) {
        return;
    }
    $savedKey = (string) $order->get_meta('_molavi_paid_handoff_pending_key');
    $savedPayload = $order->get_meta('_molavi_paid_handoff_pending_payload');
    if ($savedKey !== $eventKey || !is_array($savedPayload)) {
        $order->update_meta_data('_molavi_paid_handoff_pending_key', $eventKey);
        $order->update_meta_data('_molavi_paid_handoff_pending_payload', $payload);
        $order->save();
    } else {
        $payload = $savedPayload;
    }
    if (molavi_post_order_handoff($payload)) {
        molavi_mark_paid_handoff_complete($order, $eventKey, $payload);
        return;
    }
    molavi_schedule_paid_handoff_retry($order, 0);
}
```

[shop-wp/molavi-shop/includes/order-handoff.php, lines 168–203](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/order-handoff.php#L168-L203)

### Packability gate

```php
function molavi_domain_order_packable(array $plan,array $workflow): void {
    if(in_array($workflow['state'],['cancelled_refund_pending','cancelled','closed'],true))molavi_domain_fail('order_not_packable');
    foreach($plan['lines']??[] as $line)if(($line['shortfall_units']??0)>0&&!in_array($workflow['resolutions'][$line['sku']]['state']??null,['replacement_accepted','partial_refund'],true))molavi_domain_fail('unresolved_order_shortfall');
    foreach($workflow['refunds']??[] as $refund)if($refund['status']==='requested')molavi_domain_fail('confirm_open_refund');
    foreach($workflow['resolutions']??[] as $resolution)if(($resolution['settlement_status']??null)==='additional_payment_required')molavi_domain_fail('confirm_replacement_payment');
}
```

[shop-wp/molavi-shop/runtime-host/molavi-domain-order-workflows.php, lines 50–55](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-order-workflows.php#L50-L55)
