# MolaviSale handoff for Claude

Use this file for orientation. Then upload the numbered file that matches your task. Each numbered file includes the relevant contracts, selected original code, and links to the full source at the same revision. For a cross-system task, give Claude one chunk at a time and carry forward its findings.

## Product in one minute

MolaviSale is a Persian-language wholesale grocery shop for households and small shops. An operator forwards supplier posts. The bot extracts offer facts from text or captions. The owner dashboard shows the source, price and stock evidence, reference matches, and decisions that are holding an item. Approved offers and owned stock feed WooCommerce. Eligible basket items unlock better prices within buyer-specific limits. Verified payment enables stock allocation and supplier procurement, then packing, delivery in Tehran, and aftercare.

WordPress owns business state, the durable job records, scheduling, customer transactions, and publication. Railway runs the on-demand Python bot and model work. Google Sheets supports operational projections and reconciliation. A public catalog entry, a supplier offer, and an owned inventory lot have separate meanings. The Rezvan reference catalog helps establish identity and flag discrepancies. A match alone does not verify a supplier price or available stock. [WordPress cutover](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/docs/native-wordpress-workflows.md#final-live-cutover)

## Choose a chunk

| File | Use for |
| --- | --- |
| [01 Supplier bot](01-supplier-bot.md) | Telegram intake, extraction, photos, evidence, model quotas and retries |
| [02 Owner review and reference](02-owner-review-and-reference.md) | Dashboard cards, price decisions, holds, conflicts and reference matching |
| [03 Catalog, stock and pricing](03-catalog-stock-and-pricing.md) | Publication, supplier freshness, inventory, pack sizes and clearance |
| [04 Storefront and checkout](04-storefront-and-checkout.md) | Buyer modes, dynamic prices, cart, favorites, checkout and delivery |
| [05 Orders and fulfillment](05-orders-and-fulfillment.md) | Payment receipts, stock allocation, procurement, shortages and refunds |
| [06 Runtime and release](06-runtime-and-release.md) | WordPress state, Railway wake and sleep, Sheets sync and deployment workflow |

The source is GitHub `main` at `dd7367d8e9026e743dce2efef4f2d9d984e9a681`. Check deployed release receipts independently before investigating live behavior. Work against the full source checkout when preparing patches or running tests. Source excerpts in this handoff are deliberately scoped to the entry point or rule they illustrate. [Pinned source tree](https://github.com/Hosseinjeff/Wholesale-project/tree/dd7367d8e9026e743dce2efef4f2d9d984e9a681)

Suggested prompt to start a Claude upload.

> Use this MolaviSale handoff and its pinned source revision. My task is [task]. Trace the change through the active WordPress or Railway entry point and preserve the business rules and record ownership. Tell me which exact file or numbered chunk you need if the included source is insufficient.

This export includes six source-guided readings. It omits secrets, records and customer data, raw spreadsheets and logs, binary assets, mockups, caches, legacy implementations and bulk test fixtures. The pinned source holds the implementation and the relevant tests.
