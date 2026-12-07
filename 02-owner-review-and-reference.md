# 02 Owner review and reference matching

Source revision `dd7367d`.

Use this chunk for owner workbench cards, reference matching, price confirmation, and publication holds. WordPress owns the decisions and the data shown in the dashboard. Railway may return an extraction, model verdict or suggestion through the existing job and receipt path.

## Workbench and authority

- The owner browser entry point is `includes/owner-browser-api.php`, with the dashboard UI in `includes/owner-workflows.js`. The browser uses authenticated WordPress AJAX. Native workflow routes in the runtime host authorize owners and dispatch the supported methods. Keep protected connectors, credentials and owner records out of browser boot data.
- Build a product card from the current accepted offer and its publication price state. Use source and offer IDs to connect views of the same decision. Keep detected and confirmed price separate, and distinguish the supplier evidence, reference comparison, offer disposition, and publication result. A card reports its next unresolved step. Action errors and partial dashboard loads should stay local to the affected item or section.
- Owner review, publication holds, and accepted prices are persisted by WordPress. A replay or a suggestion should carry the original decision identity. Recheck the expected case, revision, amount, and source before accepting a write. Preserve audit history for changes and reversals.
- Message conflicts are distinct from Sheet edit conflicts. Message conflicts compare competing source evidence, can open source/link checks, and retain settle or reversal receipts and a dashboard digest. The live conflict tick respects the autopilot master switch. Sheet conflicts keep both proposed rows for explicit resolution before projection or publication.
- The latest source fix rejects empty product IDs or gates at the shared autopilot hold writer. An offer-only market case could otherwise re-create a blank-product hold every tick. Count only successfully persisted holds. A batch publication hold may still be source-scoped and must retain enough source context to route the correct cards.

## Price evidence and automation

- Supplier-link rechecks compare the recorded post with current supplier evidence and save the result. A link fetch or a price detected by a model is input to the verification rules. A confirmed revision has its own receipt.
- External retailer quotes are another evidence path. Match the same product and package and validate the normalized unit price, currency, and availability. The owner can select a retailer URL for periodic checks. Market agreement can re-verify an unchanged supplier price when its rules pass. Regular-price evidence remains a separate publication requirement.
- Autopilot has master and per-rule controls, shadow modes, caps, and audit receipts. Preserve those controls when changing admission, source settlement or failed-price recovery. Verify active settings per site before attributing a live action to a default.

## Rezvan reference flow

1. Fetch the canonical Rezvan Store API into reference snapshots. Validate identity and completeness before activation, keep the last accepted snapshot available, and use a resumable fetch or retry path where needed.
2. Match exact or previously approved product identities before model suggestions. Preserve flavor, weight, unit, package level and reference ID. A reference rank or price is supporting evidence and does not overwrite the supplier’s stated cost, stock or original timestamp.
3. Request an AI suggestion explicitly on the current case. The job may combine approved identity, lexical candidates and compatible stored vectors with a qualified model. Review the bounded suggestion against the current reference snapshot and case revision before applying it. A superseded result can be discarded with its receipt intact.

## Full source

- [WordPress dashboard entry point, sections and permissions](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/owner-browser-api.php)
- [Workbench actions, grouping and next-step presentation](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/owner-workflows.js)
- [Current offer and per-product decision trace](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-product-step-trace.php)
- [AI review endpoint and decisions](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-ai-review-api.php)
- [Autopilot settings, gates and hold writer](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-autopilot.php)
- [Source conflict detection, settlement and digest](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-message-conflicts.php)
- [Sheet conflict decisions](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-sheet-conflicts.php)
- [Native reference scheduling and snapshot promotion](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-reference-scheduler.php)
- [Accepted reference IDs and reconciliation](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-reference-matches.php)
- [Reference suggestion jobs and revalidation](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/reference_import/suggestion_tasks.py)
- [Canonical reference source decision](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/docs/reference-source-access.md#current-source-decision--2026-10-30)
- [Conflict detection, gates, settlement and reversal](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/native_message_conflicts.php)
- [Offer-level workbench trace](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/native_product_step_trace.php)
- [Suggestion lifecycle and stale results](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_reference_suggestion_tasks.py)
- [Supplier post recheck and confirmation receipts](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-supplier-link-checks.php)
- [Retail market quotes and verification](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-market-prices.php)
- [Supplier re-verification through agreeing market evidence](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-market-agreement.php)
- [Autopilot admission caps and receipts](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/native_admission_cap_receipts.php)

## Selected source

The route map connects dashboard sections to native workflow paths. The hold writer is the current source checkpoint for the recurring empty-product issue.

### Owner workbench routes

```php
function molavi_owner_dashboard_routes(): array {
    return [
        'product_status'=>'/pipeline/product-status-snapshots',
        'ai_confirmations'=>'/pipeline/ai-confirmations',
        'reference_items'=>'/reference/item-reviews',
        'supplier_prices'=>'/pipeline/supplier-price-evidence',
        'supplier_link_checks'=>'/pipeline/supplier-link-checks',
        'market_agreement'=>'/pipeline/market-agreement',
        'sheet_conflicts'=>'/pipeline/sheet-conflicts',
        'publication_holds'=>'/pipeline/publication-holds',
        'reference_decisions'=>'/reference/decisions',
        'operations'=>'/pipeline/operations-dashboard',
        'autopilot'=>'/pipeline/autopilot',
    ];
}
```

[shop-wp/molavi-shop/includes/owner-browser-api.php, lines 140–154](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/includes/owner-browser-api.php#L140-L154)

### Product-scoped autopilot hold

```php
function molavi_domain_autopilot_hold(SQLite3 $db,string $gate,string $productId,string $reason,
    float $score,float $value,float $ageDays,float $now): bool {
    // Fail closed (slice 3b, slice-2 follow-up): NEVER create a hold with
    // no product. The market rule builds offer-only subjects with
    // product_id '' for offers with no Products row (retired/unlinked
    // offers) and holds them on no_match/quota/provider errors — the
    // observed empty-product market hold, re-stamped every minute by the
    // tick's DELETE + re-derive. Deleting it is futile; the writer must
    // refuse it. Returns false (and logs) when nothing was written, true
    // when the hold landed — callers that count holds must count only
    // written ones. This is the single choke point: every hold writer
    // (all 11 call sites, all gates) funnels through here. A gate must
    // also be non-empty; unknown non-empty gates still write (legacy
    // rows may carry one), only an empty gate is refused.
    $productId=trim($productId);
    if($productId===''||molavi_domain_strlen($productId)>200||trim($gate)==='') {
        error_log('[molavi-autopilot] hold_refused_empty_product gate='.$gate);
        return false;
    }
    // Priority: lower = more urgent. Boundary distance (1 - score) dominates;
    // value and age only reorder holds whose distances are within ~0.013.
    $priority=(1-$score)-0.001*min(10,log10(max(1,$value)))-0.0001*min(30,$ageDays);
    molavi_domain_sql($db,'INSERT OR REPLACE INTO autopilot_holds
        (product_id,gate,reason,priority,score,created_at) VALUES (?,?,?,?,?,?)',
        [$productId,$gate,$reason,$priority,$score,$now]);
    return true;
}
```

[shop-wp/molavi-shop/runtime-host/molavi-domain-autopilot.php, lines 231–257](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-autopilot.php#L231-L257)
