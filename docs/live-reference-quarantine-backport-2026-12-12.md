# Live reference-quarantine backport (2026-12-12)

Live `molavisale.ir` does **not** run this branch. Its six reference files
were old (snapshots/read-models/scheduler `086adb3` 2026-11-19, fetch
`41a6e34` 2026-11-21, parser/store `20dd1b9` 2026-12-05), so wholesale
promotion of the quarantine fix (`09ae382`) was refused at drift preflight:
it would have smuggled ~817 insertions of two-price/Step-4/scheduler-fetch
changes onto live untested against live's older code.

Mohammad chose a minimal backport (2026-12-12 19:43 Tehran). The quarantine
semantics of `09ae382` were applied onto live's exact bytes:

- per-product quarantine of missing/invalid effective Rezvan price with a
  durable receipt (`quarantined_products`, `source_catalog_total`,
  `change_summary.quarantined_count/quarantined`), owner notice in the
  reference UI, `error_log` line;
- cap `min(10, max(1, total/100))`, beyond it fail-closed
  `woocommerce_price_invalid_systemic`, previous snapshot stays;
- unsupported currency / invalid precision still hard-fail;
- no price invented or carried over; a previously active quarantined
  product reconciles as removed (owner review via reconciliation);
- the classifier mirrors live's old `molavi_domain_reference_price()`
  validation exactly (live parser predates the two-price model).

Patched live file SHA-256 (prefixes): reference-snapshots.js `316899f7a635`,
read-models `b5cf00b76190`, fetch `9a05bd80392b`, parser `40240db5a346`,
scheduler `a54642ad7c9a`, store `3569735f1016`. On-host backup:
`/home/h434558/molavi-backup-reference-quarantine-backport-20261212`.
Upload order parser → store → read-models → scheduler → JS → fetch last
(reliability judge condition); OPcache reset after.

**Live divergence remains:** everything else on this branch (variant V1/V2,
phone-width, price-state, security fixes) is staging-only until a planned
full live promotion. Do not assume live == branch for these six files
either: live = old bytes + this backport only.
