# 07 Work on other GitHub branches

Use this optional chunk for work outside the pinned main snapshot. The other six chunks describe main at `dd7367d`. This inventory covers all 32 other GitHub branch heads observed on December 7, 2026. Git ancestry shows where a branch is included in another branch. Overlapping changes still need a file-level review, and a branch name or commit message does not establish deployment status.

## Where the most recent work diverges

Both the daily price-check branch at `fd0cd4e` and the registry-fix branch at `5fc966e` extend the same consolidation at `fa8cad0`, which starts from `dd7367d`. Review the deltas from that common commit when combining the two follow-ups. Their trees contain overlapping implementation and tests. [Main to consolidation](https://github.com/Hosseinjeff/Wholesale-project/compare/dd7367d8e9026e743dce2efef4f2d9d984e9a681...fa8cad0639c838fa77f563ef2e97881c5016dbb2) · [Daily price-check delta](https://github.com/Hosseinjeff/Wholesale-project/compare/fa8cad0639c838fa77f563ef2e97881c5016dbb2...fd0cd4ed0a5badbeb3a4a511e469267e1155f6ff) · [Model registry delta](https://github.com/Hosseinjeff/Wholesale-project/compare/fa8cad0639c838fa77f563ef2e97881c5016dbb2...5fc966e25b89383017d7ec8d189d72aaafd37bf1)

- Daily market checks use a bounded, resumable lookup cursor across queued, unpriced and stale rows. They keep stored quotes and their evidence dates when a recheck yields nothing. The branch changes the market grounding path and adjusts Basalam retry handling. [Native supplement runner](https://github.com/Hosseinjeff/Wholesale-project/blob/fd0cd4ed0a5badbeb3a4a511e469267e1155f6ff/shop-wp/molavi-shop/runtime-host/molavi-domain-market-supplement.php) · [Market-source tests](https://github.com/Hosseinjeff/Wholesale-project/blob/fd0cd4ed0a5badbeb3a4a511e469267e1155f6ff/tests/native_market_sources.php)
- The registry follow-up changes the supported models and task selections. Its base also includes capability-aware routing, pacing and response caching. [Capability registry](https://github.com/Hosseinjeff/Wholesale-project/blob/5fc966e25b89383017d7ec8d189d72aaafd37bf1/catalog/model_capabilities.py) · [Model router](https://github.com/Hosseinjeff/Wholesale-project/blob/5fc966e25b89383017d7ec8d189d72aaafd37bf1/catalog/model_router.py)
- Review the manual regular-price work and the stale-derived Sheet fix independently when changing price evidence or publication. Manual-entry receipts carry the approved origin and date. [Manual price sync](https://github.com/Hosseinjeff/Wholesale-project/blob/b8db6476c7085484039bbd5da6d3174a79fbaccb/shop-wp/molavi-shop/runtime-host/molavi-domain-regular-price-sync.php) · [Stale-derived reconciliation tests](https://github.com/Hosseinjeff/Wholesale-project/blob/a6a933cecd3ddadc8cc9953b79e6c891d41d309e/tests/native_sheet_conflicts_stale_derived.php)

## Consolidations and release history

- Broad integration snapshot for Auto99, dashboard, model routing, market sources, thumbnail work, storefront help and test harnesses. [`consolidate/all-open-work-2026-12-02`](https://github.com/Hosseinjeff/Wholesale-project/tree/fa8cad0639c838fa77f563ef2e97881c5016dbb2)
- Later daily market checks, direct market-page reads, stale quote refresh, provider retry handling and a checked-at timestamp that advances on saved evidence. [`daily-price-check-2026-12-03`](https://github.com/Hosseinjeff/Wholesale-project/tree/fd0cd4ed0a5badbeb3a4a511e469267e1155f6ff)
- Separate follow-up to the same consolidation that updates the model registry and router selections. [`model-registry-fix-2026-12-05`](https://github.com/Hosseinjeff/Wholesale-project/tree/5fc966e25b89383017d7ec8d189d72aaafd37bf1)
- Admission report, accepted Telegram source pricing, resilient supplier intake, reference backfill and an earlier staging consolidation. [`codex/autonomous-admission-report`](https://github.com/Hosseinjeff/Wholesale-project/tree/65df589c80a57778e59b7be47277ebc72f27551f)
- Earlier snapshot combining runtime, verification harnesses and staging deployment tooling. Its commit is included in the admission-report branch. [`staging/all-local-work-2026-11-29`](https://github.com/Hosseinjeff/Wholesale-project/tree/2844194e8da148bea3b340c8a0be3794842e8fe1)
- Deduplication, publish guards, host hardening, retirement of old importers and an earlier Gemini-grounded market path. [`ruthless/consolidation-2026-11-30`](https://github.com/Hosseinjeff/Wholesale-project/tree/f66c3de20fe534e3c5aeb9934ed580c67a5c5999)
- Historical cPanel GitHub Actions workflow. Project release instructions use GitHub main and the current verified deployer. [`deploy/staging`](https://github.com/Hosseinjeff/Wholesale-project/tree/a8178e8c8e8a34e0aceea82feac2a388ac303636)

## Model selection and quota handling

- Per-task routing, reserve provider, status readout and Telegram photo integration. [`model-pool/capability-aware-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/f5b707683bc6f80810a4e5d123d92afbaa1344ed)
- Task capability registry, request pacing, cache and indexed Google lanes. [`model-pool/capability-registry-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/554d056d72447dd1ec4eaf2d8b6463b2edb9884c)
- Earlier pacing and response cache branch included in the capability-registry history. [`model-pool/rpm-pacing-cache-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/447b559c65f1c84df36c7c295b8b22ff3217eb27)
- Initial two-lane routing configuration and tests. [`google-keys/g1-g2-lanes-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/33695107686687032e77d324829e847db2a6271e)
- Expanded lane routing behavior and tests included in the capability-registry history. [`google-keys/g1-g2-g3-g4-g5-g6-g7-lanes-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/5beb8117738665ecb94a49a064b75b5c934fc3b8)
- Reserves one model for grounding in the earlier market routing path. [`fix/reserve-2-5-flash-grounding-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/9984eb53d25cfcf0388fb17a99ef82a654d59df7)

## Review, source evidence and regular prices

- Auto99 product and pricing rules, including basis, case resolution, price adoption and runtime integration. [`auto/99-percent-2026-11-30`](https://github.com/Hosseinjeff/Wholesale-project/tree/66c6b7212bbc200df3dba6b73d37670311dec232)
- Adds Products and Offers conflict detection to the autopilot tick. [`conflict/detection-wiring-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/3b1a434af393752b80286cb1f2be430e4b4fbb24)
- Skips unlinked, unsellable Woo matches as product holds. [`fix/catalog-rules-skip-ghost-listings`](https://github.com/Hosseinjeff/Wholesale-project/tree/cbaa5bbee80abe0bb2d1bf72f8e6506a5e78a68d)
- Reconciles stale system-derived review and stock status while preserving real Sheet conflicts. [`fix/reconcile-stale-derived-sheet-value`](https://github.com/Hosseinjeff/Wholesale-project/tree/a6a933cecd3ddadc8cc9953b79e6c891d41d309e)
- Owner-submitted shop links are saved for verification and flagged when appropriate. Includes fuzzy Persian matching and image-gate tests. [`fix/shop-link-accept-and-flag`](https://github.com/Hosseinjeff/Wholesale-project/tree/6ad81d9245b258d93505ba8aba49abd5239f523c)
- Quote-to-regular-price conversion. This commit is included in the manual-entry branch. [`regular-price/step3-conversion-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/e08176c711084e5ce70afc2e8417a9ec415029d4)
- Fuzzy fallback, unit and package basis, supplemental market sources and Basalam quote normalization. Its history is included in the manual-entry branch. [`regular-price/step4-5-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/b3fc62220b243578d5c4eee0e16193620ca84ad7)
- Owner-entered regular price on the card, with manual provenance and deadline carried through reconciliation. [`regular-price/manual-entry-2026-12-02`](https://github.com/Hosseinjeff/Wholesale-project/tree/b8db6476c7085484039bbd5da6d3174a79fbaccb)
- Earlier Torob, Digikala, Tavily and Emalls supplements. [`supplement/market-sources-2026-11-30`](https://github.com/Hosseinjeff/Wholesale-project/tree/820d41561e5a052adc53a3f5af5c2ee8b7328fa6)
- Captured Staging autopilot shop-link handling and exact-name linking for AI review. [`live/staging-autopilot-ai-review-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/a20c8959bbed04f987cf0a9dba1221550fd2e061)
- Captured Staging reference-review matching, activity history, shop-link verification, thumbnails and dashboard loading. [`live/staging-manual-entry-bases-2026-12-02`](https://github.com/Hosseinjeff/Wholesale-project/tree/f9c221911b6aca20fed807f9d9ab0b273e40f551)
- Captured Staging regular-price synchronization base used for the manual provenance work. [`live/staging-sync-provenance-base-2026-12-02`](https://github.com/Hosseinjeff/Wholesale-project/tree/c6cdbdc8e5dd13f3a71345448c777215e9ec830e)

## Storefront, thumbnails and test coverage

- Full-pack discount behavior, purchase step help and retained supplier pack counts in WordPress. [`codex/staging-cart-favorites`](https://github.com/Hosseinjeff/Wholesale-project/tree/589fefaec41442b7d0dd8432bef2202d27c08199)
- One customer shopping guide with per-card help removed. [`uplift/guidance`](https://github.com/Hosseinjeff/Wholesale-project/tree/a928a6ddc996fc5f14a74a455be5677500920780)
- Mobile owner dashboard navigation, badges and automatic loading. Its commit is included in the tap-target branch. [`fix/phone-width-workbench-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/7113ab440460e35626e9cf1924c759ce3f3d2970)
- Extends the mobile workbench changes with scrollable tabs and larger touch targets. [`fix/phone-width-tap-targets-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/8268272af82ee6cd8b5bbf39a6c79c794519e398)
- Supplier thumbnail import into native WordPress media through the bot photo route. The follow-up branch includes this commit. [`fix/wp-media-thumbnails-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/ec90ae19b82dd0a780272f5889ecc5aae29f070b)
- Completes native media loading and covers alternate thumbnail sources and publisher rows. [`fix/wp-media-thumbnails-gaps-2026-12-01`](https://github.com/Hosseinjeff/Wholesale-project/tree/ee2996226b428537463ed7ba57661e732cfe97ae)
- Separate Auto99, market search, case-linking, card repair, deferred pricing and step-trace test harnesses. [`tests/unpushed-harnesses-2026-12-03`](https://github.com/Hosseinjeff/Wholesale-project/tree/a0407f57894e52bac4341bfd05cd89d99ba8fb65)
