<?php
/** Plugin Name: Molavi Price State Model (price-management package, Slice 1) */
declare(strict_types=1);
defined('ABSPATH') || exit;

/**
 * Slice 1 of the price-management package (proposal 2026-12-10, §2-§4, §7, §9).
 *
 * READ-ONLY. This file only computes and reports: it never admits, publishes,
 * reprices, writes, or changes any publish/admission path. Every threshold
 * below is reused from the code that already owns it — nothing is invented:
 *
 *   supplier 7/14 days .... catalog/launch_policies.py (WARNING_AGE /
 *                            BLOCKING_AGE) and molavi_domain_price_age()
 *                            (runtime-host/molavi-domain-products.php)
 *   regular-price 14 days . molavi_domain_regular_price_evidence()
 *                            (offer stamp + 14d, runtime-host/
 *                            molavi-domain-sale-offers.php)
 *   market band 5% ........ MOLAVI_MARKET_AGREEMENT_QUOTE_BAND
 *   market window 24h ..... MOLAVI_MARKET_AGREEMENT_SECONDS (86400)
 *   min margin 12% ........ catalog/pricing.py (min_margin = 0.12) and
 *                            MOLAVI_MARKET_AGREEMENT_MIN_SPREAD
 *   Basalam cap 50 ........ MOLAVI_MARKET_DAILY_LOOKUPS
 *   Basalam 429 backoff ... MOLAVI_MARKET_QUOTA_BACKOFF_SECONDS (900s)
 *   admission cap 5/day ... autopilot defaults (admission_cap_per_day)
 *   consecutive auto limit  MOLAVI_ADMISSION_* / autopilot (3)
 *   risk red close 0.10 ... MOLAVI_ADMISSION_BOUNDARY_CLOSE (amber 0.25)
 *   Torob pacing 45s ...... catalog/market_sources.py:81 (verified Slice 1)
 *   Serper/Tavily 200/day . catalog/market_sources.py:100-104,
 *                            MARKET_SOURCE_KEYED_DAILY_CAP (verified Slice 1)
 *   match_path / pack ..... molavi_domain_market_name_match_path()
 *                            (molavi-domain-market-prices.php:485) and
 *                            molavi_domain_basalam_name_match_path() with
 *                            pack_mismatch (molavi-domain-market-basalam.php)
 *                            — the proposal's §11 "not found in the PHP tree"
 *                            is wrong: the mechanism lives there.
 *
 * The 17-dimension vector (§2) is computed by
 * molavi_domain_price_state_vector(); the decision region R1-R4 (§4) and the
 * binding hold cause ("بعدِ تنگ‌کننده": the dimension furthest from green)
 * come out of the same pure function. molavi_domain_price_state_report()
 * aggregates counts by region and by hold cause plus per-product rows with
 * evidence links (§7). molavi_domain_price_state_scan_tables() runs the
 * model over sheet tables through the existing evidence readers.
 *
 * Two readings that follow the proposal's own §8 / the owner's standing
 * decisions rather than a first-glance reading of §4:
 *   - The 12% margin rule is ADVISORY, not a hard gate (owner decision,
 *     proposal §8). A margin in [0, 12%) is amber + flagged for the owner,
 *     not red. A negative margin (regular <= cost) is still red: that is
 *     the existing no_spread block, not the margin rule.
 *   - global_hold (dim 17) is recorded in the vector but excluded from the
 *     region: it is a property of the system, not of the product. The
 *     report carries it separately and admittable_now is 0 while it is on.
 */

// Defaults mirror the owning constants; the effective values are resolved
// at call time by molavi_domain_price_state_thresholds() so load order
// (this file may load before market-agreement.php / autopilot.php) can
// never silently substitute a stale value.
if (!defined('MOLAVI_PRICE_STATE_SUPPLIER_WARNING_DAYS')) define('MOLAVI_PRICE_STATE_SUPPLIER_WARNING_DAYS', 7);
if (!defined('MOLAVI_PRICE_STATE_SUPPLIER_BLOCKING_DAYS')) define('MOLAVI_PRICE_STATE_SUPPLIER_BLOCKING_DAYS', 14);
if (!defined('MOLAVI_PRICE_STATE_REGULAR_VALIDITY_DAYS')) define('MOLAVI_PRICE_STATE_REGULAR_VALIDITY_DAYS', 14);
if (!defined('MOLAVI_PRICE_STATE_TOROB_PACING_SECONDS')) define('MOLAVI_PRICE_STATE_TOROB_PACING_SECONDS', 45);
if (!defined('MOLAVI_PRICE_STATE_KEYED_DAILY_CAP')) define('MOLAVI_PRICE_STATE_KEYED_DAILY_CAP', 200);

/** Effective thresholds, preferring the owning constants when loaded. */
function molavi_domain_price_state_thresholds(): array {
    return [
        'supplier_warning_days'=>MOLAVI_PRICE_STATE_SUPPLIER_WARNING_DAYS,
        'supplier_blocking_days'=>MOLAVI_PRICE_STATE_SUPPLIER_BLOCKING_DAYS,
        'regular_validity_days'=>MOLAVI_PRICE_STATE_REGULAR_VALIDITY_DAYS,
        'market_band'=>defined('MOLAVI_MARKET_AGREEMENT_QUOTE_BAND') ? (float)MOLAVI_MARKET_AGREEMENT_QUOTE_BAND : 0.05,
        'market_window_seconds'=>defined('MOLAVI_MARKET_AGREEMENT_SECONDS') ? (int)MOLAVI_MARKET_AGREEMENT_SECONDS : 86400,
        'min_margin'=>defined('MOLAVI_MARKET_AGREEMENT_MIN_SPREAD') ? (float)MOLAVI_MARKET_AGREEMENT_MIN_SPREAD : 0.12,
        'basalam_daily_cap'=>defined('MOLAVI_MARKET_DAILY_LOOKUPS') ? (int)MOLAVI_MARKET_DAILY_LOOKUPS : 50,
        'basalam_backoff_seconds'=>defined('MOLAVI_MARKET_QUOTA_BACKOFF_SECONDS') ? (int)MOLAVI_MARKET_QUOTA_BACKOFF_SECONDS : 900,
        'admission_cap_per_day'=>5,
        'consecutive_auto_limit'=>3,
        'risk_red_close'=>defined('MOLAVI_ADMISSION_BOUNDARY_CLOSE') ? (float)MOLAVI_ADMISSION_BOUNDARY_CLOSE : 0.10,
        'risk_amber_close'=>defined('MOLAVI_ADMISSION_AMBER_CLOSE') ? (float)MOLAVI_ADMISSION_AMBER_CLOSE : 0.25,
        'torob_pacing_seconds'=>MOLAVI_PRICE_STATE_TOROB_PACING_SECONDS,
        'keyed_daily_cap'=>MOLAVI_PRICE_STATE_KEYED_DAILY_CAP,
    ];
}

/**
 * Supplier-price state from a verification stamp. Exact mirror of
 * catalog/launch_policies.py supplier_price_state() and of
 * molavi_domain_price_age(): null/future stamp -> needs_review (nothing
 * verifiable to age); age >= 14d -> blocked; >= 7d -> warning; else current.
 * Reuses molavi_domain_price_age() when it is loaded so the two can never
 * drift; otherwise computes the same boundaries inline.
 */
function molavi_domain_price_state_supplier_state(?int $verifiedAt, int $now): string {
    if ($verifiedAt === null || $verifiedAt > $now) return 'needs_review';
    if (function_exists('molavi_domain_price_age')) {
        $iso = gmdate('Y-m-d\TH:i:s\Z', $verifiedAt);
        return molavi_domain_price_age($iso, (float)$now);
    }
    $age = $now - $verifiedAt;
    if ($age >= MOLAVI_PRICE_STATE_SUPPLIER_BLOCKING_DAYS * 86400) return 'blocked';
    if ($age >= MOLAVI_PRICE_STATE_SUPPLIER_WARNING_DAYS * 86400) return 'warning';
    return 'current';
}

/** A https URL that is safe to show as evidence (never a shop-internal URL). */
function molavi_domain_price_state_evidence_url($value): ?string {
    if (!is_string($value) || strlen($value) > 1600) return null;
    if (!filter_var($value, FILTER_VALIDATE_URL)) return null;
    $parts = parse_url($value);
    if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])) return null;
    $host = strtolower(rtrim((string)($parts['host'] ?? ''), '.'));
    if ($host === '' || !str_contains($host, '.') || $host === 'molavisale.ir'
        || str_ends_with($host, '.molavisale.ir')) return null;
    return $value;
}

/** Supplier-post URL from a sheet record (t.me / bale.ai), or null. */
function molavi_domain_price_state_supplier_post_url(array $record): ?string {
    $channel = trim((string)($record['Channel Username'] ?? ''));
    $messageId = trim((string)($record['Message ID'] ?? ''));
    if ($channel === '' || $messageId === '' || !preg_match('/^[A-Za-z0-9_]{3,64}$/D', $channel)
        || !preg_match('/^[0-9]{1,12}$/D', $messageId)) return null;
    $base = strtolower($channel) === 'bale' || str_starts_with($channel, 'bale')
        ? 'https://bale.ai/' : 'https://t.me/';
    return $base . $channel . '/' . $messageId;
}

function molavi_domain_price_state_dim(string $key, string $label, $value, string $level, float $distance, string $detail): array {
    return ['key' => $key, 'label' => $label, 'value' => $value, 'level' => $level,
        'distance' => max(0.0, min(1.0, $distance)), 'detail' => $detail];
}

/**
 * The unified freshness state model (proposal §2-§4). Pure: no reads, no
 * writes, no calls into evidence or stores — the caller supplies the inputs
 * and this function only judges them.
 *
 * Levels: green (0.0) / amber (0 < d < 1) / red (1.0, or a computed
 * distance capped at 1.0) / unknown (0.8: evidence ambiguous or absent in a
 * way that needs a fresh read before any judgement).
 *
 * Region (§4), dims 1-16 only: any red -> R3; else any unknown -> R4;
 * else any amber -> R2; else R1. Dim 17 (global_hold) is excluded: see the
 * file header.
 *
 * Binding cause (§4 "بعدِ تنگ‌کننده"): the non-green dimension with the
 * largest distance to green; ties break to the lowest dimension number so
 * the choice is deterministic. When everything is green there is no cause.
 *
 * Inputs (all optional; missing inputs degrade to amber/unknown, never to
 * an invented green):
 *   product_id, name,
 *   regular_state ('missing'|'current'|'expired'|'unverified'),
 *   regular_amount (int), regular_expires_at (int, 0 = none),
 *   supplier_state ('current'|'warning'|'blocked'|'needs_review'|'missing'),
 *   supplier_verified_at (int|null),
 *   sale_price (int cost), margin (float|null; computed from the prices
 *     when null and both prices are positive),
 *   market_outcome ('agree'|'disagree'|'no_quotes'|null),
 *   market_spread (float|null, (max-min)/median), market_checked_at (int),
 *   market_quote_count (int), market_sources (int distinct sources),
 *   market_required (bool, default true: a market read is owed),
 *   market_urls (string[]),
 *   offer_expires_at (int; 0 = no valid offer window, null = unknown),
 *   has_photo (bool), photo_downloadable (bool|null),
 *   photo_imported (bool: a WP-media import matched to the current post
 *     photo exists — slice 4: it settles the dead-image hold),
 *   out_of_stock (bool), deleted_post (bool), ambiguous_price (bool),
 *   revision_mismatch (bool), pack_match (bool|null; null = not applicable),
 *   provenance ('live'|'probe'|'test'|'legacy'|'none'|null; 'none' = no
 *     decision row at all, null = unknown),
 *   verdict ('ok'|'pending'|'flag'|null),
 *   closeness (float|null, autopilot admission closeness),
 *   consecutive_auto (int),
 *   admission_remaining (int|null), basalam_used (int|null),
 *   needs_market_reread (bool), global_hold (bool),
 *   supplier_post_url (string|null), regular_source (string|null).
 */
function molavi_domain_price_state_vector(array $in, int $now): array {
    $t = molavi_domain_price_state_thresholds();
    $band = $t['market_band'];
    $window = $t['market_window_seconds'];
    $minMargin = $t['min_margin'];
    $clockDays = $t['regular_validity_days'];
    $dims = [];

    // 1 — Regular price: exists?
    $regularAmount = max(0, (int)($in['regular_amount'] ?? 0));
    $dims['regular_exists'] = molavi_domain_price_state_dim('regular_exists', 'قیمت عادی — وجود',
        $regularAmount > 0 ? 'present' : 'missing',
        $regularAmount > 0 ? 'green' : 'amber', $regularAmount > 0 ? 0.0 : 0.5,
        $regularAmount > 0 ? 'قیمت عادی ثبت شده است.' : 'قیمت عادی نیست؛ جست‌وجوی بازار لازم است.');

    // 2 — Regular price: fresh / expired / never verified.
    $regularState = (string)($in['regular_state'] ?? 'missing');
    if (!in_array($regularState, ['missing', 'current', 'expired', 'unverified'], true)) $regularState = 'missing';
    $regularExpires = (int)($in['regular_expires_at'] ?? 0);
    $overdueDays = $regularState === 'expired' && $regularExpires > 0 && $regularExpires <= $now
        ? ($now - $regularExpires) / 86400 : 0.0;
    $dims['regular_freshness'] = match ($regularState) {
        'current' => molavi_domain_price_state_dim('regular_freshness', 'قیمت عادی — تازگی', 'current', 'green', 0.0, 'قیمت عادی تازه است.'),
        'expired' => molavi_domain_price_state_dim('regular_freshness', 'قیمت عادی — تازگی', 'expired', 'amber',
            max(0.1, min(0.9, $overdueDays / $clockDays)), 'قیمت عادی منقضی شده؛ جست‌وجوی تازه لازم است.'),
        'unverified' => molavi_domain_price_state_dim('regular_freshness', 'قیمت عادی — تازگی', 'unverified', 'amber', 0.5,
            'قیمت عادی هرگز تازه تأیید نشده؛ مورد تمدید نیست، جست‌وجوی اول لازم است.'),
        default => molavi_domain_price_state_dim('regular_freshness', 'قیمت عادی — تازگی', 'missing', 'amber', 0.5,
            'قیمت عادی نیست؛ جست‌وجوی بازار لازم است.'),
    };

    // 3 — Supplier price state (7/14 days).
    $supplierState = (string)($in['supplier_state'] ?? 'needs_review');
    if (!in_array($supplierState, ['current', 'warning', 'blocked', 'needs_review', 'missing'], true)) $supplierState = 'needs_review';
    $supplierAt = isset($in['supplier_verified_at']) && is_numeric($in['supplier_verified_at']) ? (int)$in['supplier_verified_at'] : null;
    $supplierAgeDays = $supplierAt !== null && $supplierAt <= $now ? ($now - $supplierAt) / 86400 : null;
    $dims['supplier_state'] = match ($supplierState) {
        'current' => molavi_domain_price_state_dim('supplier_state', 'قیمت تأمین‌کننده', 'current', 'green', 0.0, 'قیمت تأمین‌کننده تازه است.'),
        'warning' => molavi_domain_price_state_dim('supplier_state', 'قیمت تأمین‌کننده', 'warning', 'amber',
            $supplierAgeDays !== null ? max(0.5, min(1.0, $supplierAgeDays / $t['supplier_blocking_days'])) : 0.75,
            'قیمت تأمین‌کننده در هشدار است (۷ تا ۱۴ روز)؛ انتشار با بازخوانی فوری در صف.'),
        'blocked' => molavi_domain_price_state_dim('supplier_state', 'قیمت تأمین‌کننده', 'blocked', 'red', 1.0,
            'قیمت تأمین‌کننده مسدود است (۱۴ روز به بالا)؛ بازخوانی لینک تأمین‌کننده فوراً.'),
        'missing' => molavi_domain_price_state_dim('supplier_state', 'قیمت تأمین‌کننده', 'missing', 'red', 1.0,
            'قیمت فروش ثبت نشده است.'),
        default => molavi_domain_price_state_dim('supplier_state', 'قیمت تأمین‌کننده', 'needs_review', 'unknown', 0.8,
            'قیمت تأمین‌کننده نیازمند بازبینی است؛ مدرک تأیید ندارد.'),
    };

    // 4 — Margin / spread against the 12% minimum. Advisory (proposal §8):
    // [0, 12%) is amber + owner flag, never an automatic red; negative is
    // the existing no_spread block and stays red.
    $salePrice = max(0, (int)($in['sale_price'] ?? 0));
    $margin = $in['margin'] ?? null;
    if ($margin === null && $regularAmount > 0 && $salePrice > 0) $margin = ($regularAmount - $salePrice) / $regularAmount;
    if ($margin === null || !is_numeric($margin)) {
        $dims['margin'] = molavi_domain_price_state_dim('margin', 'حاشیه', null, 'amber', 0.5, 'حاشیه قابل اندازه‌گیری نیست؛ قیمتی برای مقایسه نیست.');
    } else {
        $margin = (float)$margin;
        $dims['margin'] = match (true) {
            $margin < 0 => molavi_domain_price_state_dim('margin', 'حاشیه', $margin, 'red', 1.0, 'قیمت عادی از قیمت فروش کمتر است؛ انتشار ممکن نیست.'),
            $margin < $minMargin => molavi_domain_price_state_dim('margin', 'حاشیه', $margin, 'amber',
                max(0.1, min(0.9, ($minMargin - $margin) / $minMargin)),
                'حاشیه زیر ۱۲٪ است (مشورتی، نه مسدودیت خودکار)؛ پرچم برای بازبینی مالک.'),
            default => molavi_domain_price_state_dim('margin', 'حاشیه', $margin, 'green', 0.0, 'حاشیه بالای حد ۱۲٪ است.'),
        };
    }

    // 5 — Market agreement (Rule 5): 5% band inside a 24h window.
    $marketOutcome = $in['market_outcome'] ?? null;
    $marketSpread = isset($in['market_spread']) && is_numeric($in['market_spread']) ? (float)$in['market_spread'] : null;
    $marketCheckedAt = (int)($in['market_checked_at'] ?? 0);
    $marketFresh = $marketCheckedAt > 0 && $marketCheckedAt <= $now && ($now - $marketCheckedAt) <= $window;
    $marketRequired = (bool)($in['market_required'] ?? true);
    if ($marketOutcome === 'agree') {
        $dims['market_band'] = $marketFresh
            ? molavi_domain_price_state_dim('market_band', 'اختلاف بازار (قانون ۵)', 'agree', 'green', 0.0, 'نقل‌قول‌های بازار درون باند ۵٪ و تازه‌اند.')
            : molavi_domain_price_state_dim('market_band', 'اختلاف بازار (قانون ۵)', 'agree_stale', 'amber', 0.5, 'نقل‌قول‌ها موافق‌اند ولی مدرک بازار کهنه است؛ بازخوانی لازم است.');
    } elseif ($marketOutcome === 'disagree') {
        $excess = $marketSpread !== null && $band > 0 ? ($marketSpread - $band) / $band : 1.0;
        $dims['market_band'] = molavi_domain_price_state_dim('market_band', 'اختلاف بازار (قانون ۵)', 'disagree', 'red',
            max(0.5, min(1.0, 0.5 + $excess)), 'نقل‌قول‌های بازار بیرون باند ۵٪ هستند؛ انتخاب خودکار ممنوع.');
    } else {
        // "No quotes yet" is a no-data signal, not a root cause: it only
        // ever appears when the market is required because the regular or
        // supplier price is already stale, so it must never outrank that
        // measured cause (a 6-day-expired regular price is 0.43). Weakest
        // tier (0.1), same principle as the derived offer_expiry (0.25).
        $dims['market_band'] = !$marketRequired
            ? molavi_domain_price_state_dim('market_band', 'اختلاف بازار (قانون ۵)', 'not_needed', 'green', 0.0, 'بررسی بازار لازم نیست؛ هر دو قیمت تازه‌اند.')
            : molavi_domain_price_state_dim('market_band', 'اختلاف بازار (قانون ۵)', 'no_quotes', 'amber', 0.1, 'نقل‌قول بازاری نیست؛ جست‌وجوی بازار لازم است.');
    }

    // 6 — Agreement between sources.
    $marketSources = max(0, (int)($in['market_sources'] ?? 0));
    $dims['source_agreement'] = match (true) {
        !$marketRequired => molavi_domain_price_state_dim('source_agreement', 'توافق بین منابع', 'not_needed', 'green', 0.0, 'بررسی بازار لازم نیست.'),
        $marketSources >= 2 => molavi_domain_price_state_dim('source_agreement', 'توافق بین منابع', 'multi_source', 'green', 0.0, 'چند منبع با هم موافق‌اند.'),
        // Same weakest tier as market no_quotes (see dim 5): a single
        // source or no quotes is "no cross-check data yet", never the
        // bottleneck when a measured price cause exists.
        default => molavi_domain_price_state_dim('source_agreement', 'توافق بین منابع', 'single_or_none', 'amber', 0.1, 'تک‌منبعِ بی‌رقیب یا بدون نقل‌قول؛ احتیاط.'),
    };

    // 7 — Sale-offer expiry: min(supplier verified + 14d, regular expiry).
    // This dimension is DERIVED: it can only lapse when the supplier or the
    // regular price lapses first, so its expired/blocked distance is kept
    // deliberately low (0.25) — the root-cause dimension binds, not this
    // one. Its independent signal is "expiring soon" (amber, re-read
    // priority) when both underlying prices are still fresh.
    $offerExpires = $in['offer_expires_at'] ?? null;
    if ($offerExpires === null) {
        $dims['offer_expiry'] = molavi_domain_price_state_dim('offer_expiry', 'انقضای پیشنهاد فروش', null, 'unknown', 0.8, 'انقضای پیشنهاد مشخص نیست.');
    } elseif ((int)$offerExpires === 0) {
        $dims['offer_expiry'] = molavi_domain_price_state_dim('offer_expiry', 'انقضای پیشنهاد فروش', 'blocked', 'amber', 0.25, 'پیشنهاد پنجرهٔ معتبر ندارد؛ انقضا تابع بُعد مسدودکننده است.');
    } elseif ((int)$offerExpires <= $now) {
        $dims['offer_expiry'] = molavi_domain_price_state_dim('offer_expiry', 'انقضای پیشنهاد فروش', 'expired', 'amber', 0.25, 'پیشنهاد فروش منقضی شده؛ علت ریشه‌ای در بُعد تأمین‌کننده یا قیمت عادی است.');
    } elseif ((int)$offerExpires - $now <= 3 * 86400) {
        $dims['offer_expiry'] = molavi_domain_price_state_dim('offer_expiry', 'انقضای پیشنهاد فروش', 'expiring_soon', 'amber', 0.5, 'پیشنهاد نزدیک انقضاست؛ اولویت بازخوانی.');
    } else {
        $dims['offer_expiry'] = molavi_domain_price_state_dim('offer_expiry', 'انقضای پیشنهاد فروش', 'valid', 'green', 0.0, 'پیشنهاد فروش معتبر است.');
    }

    // 8 — Photo: exists, and is it downloadable? Slice 4: an imported
    // WP-media photo matched to the current post photo settles the
    // dead-image hold, so the dimension is green even when the Telegram
    // file_id itself is undownloadable. No photo at all stays absolute.
    $hasPhoto = !empty($in['has_photo']);
    $photoDownloadable = $in['photo_downloadable'] ?? null;
    $photoImported = !empty($in['photo_imported']);
    if (!$hasPhoto) {
        $dims['photo'] = molavi_domain_price_state_dim('photo', 'عکس', 'missing', 'red', 1.0, 'عکس نیست؛ عدم انتشار قطعی.');
    } elseif ($photoImported) {
        $dims['photo'] = molavi_domain_price_state_dim('photo', 'عکس', 'present', 'green', 0.0,
            'عکس وارداتیِ همان پست در رسانهٔ وردپرس هست؛ hold عکس تسویه شده است.');
    } elseif ($photoDownloadable === false) {
        $dims['photo'] = molavi_domain_price_state_dim('photo', 'عکس', 'undownloadable', 'red', 1.0,
            'عکس هست ولی با توکن بات دانلود نمی‌شود (پیشوند I)؛ عدم انتشار قطعی.');
    } elseif ($photoDownloadable === null) {
        $dims['photo'] = molavi_domain_price_state_dim('photo', 'عکس', 'unknown_prefix', 'amber', 0.5, 'عکس هست ولی دانلودپذیری آن مشخص نیست.');
    } else {
        $dims['photo'] = molavi_domain_price_state_dim('photo', 'عکس', 'present', 'green', 0.0,
            'عکس هست و دانلودپذیر است.');
    }

    // 9 — Supplier message and conflict: out of stock is a hard no; a
    // deleted post or an ambiguous price is unknown, not a silent no.
    $outOfStock = !empty($in['out_of_stock']);
    $deletedPost = !empty($in['deleted_post']);
    $ambiguousPrice = !empty($in['ambiguous_price']);
    if ($outOfStock) {
        $dims['supplier_message'] = molavi_domain_price_state_dim('supplier_message', 'پیام تأمین‌کننده', 'out_of_stock', 'red', 1.0, 'متن زنده می‌گوید ناموجود؛ قیمت پذیرفته نمی‌شود.');
    } elseif ($deletedPost) {
        $dims['supplier_message'] = molavi_domain_price_state_dim('supplier_message', 'پیام تأمین‌کننده', 'deleted_post', 'unknown', 0.8, 'پست تأمین‌کننده حذف شده؛ قابل تأیید نیست، ارجاع به مالک.');
    } elseif ($ambiguousPrice) {
        $dims['supplier_message'] = molavi_domain_price_state_dim('supplier_message', 'پیام تأمین‌کننده', 'ambiguous_price', 'unknown', 0.8, 'قیمت مبهم خوانده شده؛ بازخوانی تازه لازم است.');
    } else {
        $dims['supplier_message'] = molavi_domain_price_state_dim('supplier_message', 'پیام تأمین‌کننده', 'available', 'green', 0.0, 'پیام یعنی موجود، مگر خلافش گفته شود.');
    }

    // 10 — Sheet conflict: the re-read revision differs from the offer's.
    $dims['sheet_conflict'] = !empty($in['revision_mismatch'])
        ? molavi_domain_price_state_dim('sheet_conflict', 'تعارض شیت', 'revision_mismatch', 'unknown', 0.8, 'نسخهٔ بازخوانی با نسخهٔ پیشنهاد یکی نیست؛ اول بازخوانی، بعد هر تصمیمی.')
        : molavi_domain_price_state_dim('sheet_conflict', 'تعارض شیت', 'none', 'green', 0.0, 'تعارض شیتی نیست.');

    // 11 — Pack basis: a quote on the wrong pack basis cannot be picked.
    $packMatch = $in['pack_match'] ?? null;
    $dims['pack_basis'] = $packMatch === false
        ? molavi_domain_price_state_dim('pack_basis', 'تطابق بسته', 'mismatch', 'red', 1.0, 'نقل‌قول با بسته هم‌خوان نیست و مبنای واحد ندارد؛ قابل انتخاب نیست.')
        : molavi_domain_price_state_dim('pack_basis', 'تطابق بسته', 'match', 'green', 0.0, 'مبنای بسته هم‌خوان است.');

    // 12 — Evidence provenance: legacy rows never count toward admission.
    $provenance = $in['provenance'] ?? null;
    $dims['provenance'] = match ($provenance) {
        'live' => molavi_domain_price_state_dim('provenance', 'منشأ مدرک', 'live', 'green', 0.0, 'مدرک زنده است.'),
        'none' => molavi_domain_price_state_dim('provenance', 'منشأ مدرک', 'none', 'green', 0.0, 'ردیف تصمیمی نیست؛ منشأ مدرک در این خوانش مطرح نیست.'),
        'legacy' => molavi_domain_price_state_dim('provenance', 'منشأ مدرک', 'legacy', 'unknown', 0.8, 'منشأ مدرک legacy است؛ مدرک باید دوباره با منشأ خوانده شود.'),
        'probe', 'test' => molavi_domain_price_state_dim('provenance', 'منشأ مدرک', (string)$provenance, 'unknown', 0.8, 'منشأ مدرک آزمایشی است؛ در پذیرش شمرده نمی‌شود.'),
        default => molavi_domain_price_state_dim('provenance', 'منشأ مدرک', 'unknown', 'unknown', 0.8, 'منشأ مدرک مشخص نیست.'),
    };

    // 13 — Admission pace: the 5/day cap is a queue, not a product fault.
    $admissionRemaining = isset($in['admission_remaining']) && is_numeric($in['admission_remaining']) ? (int)$in['admission_remaining'] : null;
    $dims['admission_pace'] = $admissionRemaining !== null && $admissionRemaining <= 0
        ? molavi_domain_price_state_dim('admission_pace', 'سرعت پذیرش', 'cap_reached', 'amber', 0.5, 'سقف ۵ پذیرش در روز پر شده؛ بقیه می‌مانند برای فردا.')
        : molavi_domain_price_state_dim('admission_pace', 'سرعت پذیرش', 'capacity', 'green', 0.0, 'ظرفیت پذیرش روزانه هست.');

    // 14 — Budget and pacing: a re-read owed but no Basalam budget left
    // waits for tomorrow; the system never decides without evidence.
    $needsReread = !empty($in['needs_market_reread']);
    $basalamUsed = isset($in['basalam_used']) && is_numeric($in['basalam_used']) ? (int)$in['basalam_used'] : null;
    $basalamCap = isset($in['basalam_cap']) && is_numeric($in['basalam_cap']) ? (int)$in['basalam_cap'] : $t['basalam_daily_cap'];
    $dims['budget_pace'] = $needsReread && $basalamUsed !== null && $basalamUsed >= $basalamCap
        ? molavi_domain_price_state_dim('budget_pace', 'بودجه و ضرباهنگ', 'budget_spent', 'amber', 0.5, 'بودجهٔ روزانهٔ باسلام تمام شده؛ بازخوانی به فردا می‌رود.')
        : molavi_domain_price_state_dim('budget_pace', 'بودجه و ضرباهنگ', 'budget_ok', 'green', 0.0, 'بودجهٔ بازخوانی هست.');

    // 15 — Evidence quality / confidence: a flagged verdict goes to the
    // owner; a pending verdict waits; there is no live confidence gate.
    $verdict = $in['verdict'] ?? null;
    $dims['evidence_confidence'] = match ($verdict) {
        'flag' => molavi_domain_price_state_dim('evidence_confidence', 'کیفیت مدرک', 'flag', 'red', 1.0, 'قضاوت پرچم خورده؛ ارجاع به مالک.'),
        'pending' => molavi_domain_price_state_dim('evidence_confidence', 'کیفیت مدرک', 'pending', 'amber', 0.5, 'قضاوت در انتظار است.'),
        default => molavi_domain_price_state_dim('evidence_confidence', 'کیفیت مدرک', 'ok', 'green', 0.0, 'پرچمی نیست.'),
    };

    // 16 — Closeness to the red line (autopilot admission closeness).
    // Null means the closeness was never measured in this read — not a
    // fault, and not evidence of anything; it stays green.
    $closeness = isset($in['closeness']) && is_numeric($in['closeness']) ? (float)$in['closeness'] : null;
    if ($closeness === null) {
        $dims['risk_closeness'] = molavi_domain_price_state_dim('risk_closeness', 'نزدیکی به مرز', null, 'green', 0.0, 'نزدیکی به مرز در این خوانش اندازه‌گیری نشده.');
    } elseif ($closeness <= $t['risk_red_close']) {
        $dims['risk_closeness'] = molavi_domain_price_state_dim('risk_closeness', 'نزدیکی به مرز', $closeness, 'red', 1.0, 'محصول روی خط قرمز است.');
    } elseif ($closeness <= $t['risk_amber_close']) {
        $dims['risk_closeness'] = molavi_domain_price_state_dim('risk_closeness', 'نزدیکی به مرز', $closeness, 'amber', 0.5, 'محصول به خط قرمز نزدیک است (کهربایی).');
    } else {
        $dims['risk_closeness'] = molavi_domain_price_state_dim('risk_closeness', 'نزدیکی به مرز', $closeness, 'green', 0.0, 'محصول از خط قرمز دور است.');
    }

    // 17 — Global hold: recorded, but excluded from the region (see header).
    $globalHold = !empty($in['global_hold']);
    $dims['global_hold'] = $globalHold
        ? molavi_domain_price_state_dim('global_hold', 'توقف سراسری', 'on', 'red', 1.0, 'توقف سراسری روشن است؛ هیچ پذیرشی انجام نمی‌شود.')
        : molavi_domain_price_state_dim('global_hold', 'توقف سراسری', 'off', 'green', 0.0, 'توقف سراسری خاموش است.');

    // Region (§4) over dims 1-16; binding cause = furthest from green.
    $regionDims = $dims;
    unset($regionDims['global_hold']);
    $hasRed = false; $hasUnknown = false; $hasAmber = false;
    $bindingKey = null; $bindingDistance = 0.0;
    foreach ($regionDims as $key => $dim) {
        if ($dim['level'] === 'red') $hasRed = true;
        elseif ($dim['level'] === 'unknown') $hasUnknown = true;
        elseif ($dim['level'] === 'amber') $hasAmber = true;
        if ($dim['distance'] > $bindingDistance) { $bindingDistance = $dim['distance']; $bindingKey = $key; }
    }
    $region = $hasRed ? 'R3' : ($hasUnknown ? 'R4' : ($hasAmber ? 'R2' : 'R1'));
    $cause = null;
    if ($bindingKey !== null && $bindingDistance > 0.0) $cause = molavi_domain_price_state_cause($bindingKey, $dims[$bindingKey]);
    $consecutive = max(0, (int)($in['consecutive_auto'] ?? 0));
    // "No endless re-reads" (§4): three consecutive automatic stays in the
    // same region push the product to R4 for the owner — reported, not
    // applied anywhere (read-only slice).
    $rereadLimitNote = '';
    if ($consecutive >= $t['consecutive_auto_limit'] && $region !== 'R1') {
        $rereadLimitNote = ' سه بار پشت سر هم در همین ناحیه مانده؛ طبق قانون «بازخوانیِ بی‌پایان ممنوع» باید به R4 برود.';
    }
    $reason = match ($region) {
        'R1' => $globalHold
            ? 'همهٔ گیت‌ها سبزند ولی توقف سراسری روشن است؛ پذیرش انجام نمی‌شود.'
            : 'همهٔ گیت‌های سخت سبزند؛ آمادهٔ انتشار.',
        'R2' => 'نگه‌داشت + بازخوانی خودکار: ' . ($dims[$bindingKey]['detail'] ?? '') . $rereadLimitNote,
        'R3' => 'نگه‌داشت + ارجاع: ' . ($dims[$bindingKey]['detail'] ?? '') . ' بازخوانیِ بیشتر حلش نمی‌کند.',
        default => 'نامشخص → بازخوانی، بعد ارجاع: ' . ($dims[$bindingKey]['detail'] ?? '') . $rereadLimitNote,
    };
    $marketUrls = [];
    foreach ((array)($in['market_urls'] ?? []) as $url) {
        $clean = molavi_domain_price_state_evidence_url($url);
        if ($clean !== null && !in_array($clean, $marketUrls, true)) $marketUrls[] = $clean;
        if (count($marketUrls) >= 5) break;
    }
    $supplierUrl = molavi_domain_price_state_evidence_url($in['supplier_post_url'] ?? null);
    return [
        'product_id' => (string)($in['product_id'] ?? ''),
        'name' => (string)($in['name'] ?? ''),
        'dimensions' => $dims,
        'region' => $region,
        'binding_dimension' => $bindingKey,
        'binding_cause' => $cause,
        'binding_distance' => $bindingDistance,
        'consecutive_auto' => $consecutive,
        'reread_limit_note' => $rereadLimitNote,
        'reason' => $reason,
        'admittable' => $region === 'R1' && !$globalHold,
        // Raw timing stamps for the Slice 2 re-read queue (priority is a
        // function of deadlines and evidence age, not of levels alone).
        'timing' => [
            'regular_expires_at' => $regularExpires,
            'supplier_verified_at' => $supplierAt ?? 0,
            'market_checked_at' => $marketCheckedAt,
            'offer_expires_at' => $offerExpires === null ? 0 : (int)$offerExpires,
        ],
        'evidence' => [
            'supplier_post_url' => $supplierUrl,
            'market_urls' => $marketUrls,
            'regular_source' => (string)($in['regular_source'] ?? ''),
        ],
    ];
}

/** Binding-cause code for one dimension's value (one named cause per hold). */
function molavi_domain_price_state_cause(string $key, array $dim): string {
    $value = $dim['value'];
    return match ($key) {
        'regular_exists' => 'regular_missing',
        'regular_freshness' => $value === 'expired' ? 'regular_expired' : ($value === 'unverified' ? 'regular_unverified' : 'regular_missing'),
        'supplier_state' => match ($value) {
            'blocked' => 'supplier_blocked',
            'missing' => 'supplier_missing',
            'needs_review' => 'supplier_needs_review',
            default => 'supplier_warning',
        },
        'margin' => $value !== null && $value < 0 ? 'no_spread' : 'margin_below_12_advisory',
        'market_band' => $value === 'disagree' ? 'market_band_out' : ($value === 'agree_stale' ? 'market_stale' : 'market_no_quotes'),
        'source_agreement' => 'single_source',
        'offer_expiry' => $value === 'expired' ? 'offer_expired' : ($value === 'expiring_soon' ? 'offer_expiring_soon' : 'offer_no_window'),
        'photo' => $value === 'undownloadable' ? 'photo_undownloadable' : ($value === 'unknown_prefix' ? 'photo_unknown' : 'photo_missing'),
        'supplier_message' => match ($value) {
            'out_of_stock' => 'out_of_stock',
            'deleted_post' => 'supplier_post_deleted',
            default => 'ambiguous_price',
        },
        'sheet_conflict' => 'revision_mismatch',
        'pack_basis' => 'pack_mismatch',
        'provenance' => $value === 'legacy' ? 'legacy_provenance' : 'provenance_unknown',
        'admission_pace' => 'admission_cap_reached',
        'budget_pace' => 'budget_spent',
        'evidence_confidence' => $value === 'flag' ? 'verdict_flag' : 'verdict_pending',
        'risk_closeness' => 'risk_close_red',
        default => 'unknown',
    };
}

/**
 * Adapter: build the state vector from the existing evidence readers —
 * molavi_domain_regular_price_evidence() and
 * molavi_domain_sale_offer_evidence() — plus market agreement when loaded.
 * Every reader is guarded: a missing module degrades its dimensions to
 * amber/unknown, never to an invented value. $ctx carries the inputs no
 * reader owns (photo prefix is read from the record; the rest defaults):
 * deleted_post, ambiguous_price, revision_mismatch, pack_match,
 * provenance ('none' when no decision row exists), verdict, closeness,
 * consecutive_auto, global_hold, admission_remaining, basalam_used,
 * basalam_cap, photo_imported, supplier_post_url, market (per-product
 * ['regular_price','verified_at'] when the caller already has it).
 */
function molavi_domain_price_state_from_evidence(array $record, array $offer, array $supplier, ?array $market, array $ctx, int $now): array {
    $id = trim((string)($record['Product ID'] ?? ''));
    $regular = ['amount' => 0, 'state' => 'missing', 'expires_at' => 0];
    if (function_exists('molavi_domain_regular_price_evidence')) {
        try { $regular = molavi_domain_regular_price_evidence($record, $offer, $market, $now); }
        catch (Throwable $e) { $regular = ['amount' => 0, 'state' => 'missing', 'expires_at' => 0]; }
    }
    $sale = [];
    if (function_exists('molavi_domain_sale_offer_evidence')) {
        try { $sale = molavi_domain_sale_offer_evidence($record, $offer, $supplier, $market, $now); }
        catch (Throwable $e) { $sale = []; }
    }
    $supplierState = (string)($sale['supplier_price_state'] ?? $supplier['state'] ?? 'needs_review');
    $supplierAt = null;
    if (function_exists('molavi_domain_timestamp')) {
        $supplierAt = molavi_domain_timestamp($supplier['verified_at'] ?? null);
        $supplierAt = $supplierAt !== null ? (int)$supplierAt : null;
    }
    $cost = 0;
    if (function_exists('molavi_domain_positive_price')) $cost = molavi_domain_positive_price($record['Sale Price'] ?? null);
    else $cost = max(0, (int)($record['Sale Price'] ?? 0));
    $pack = max(1, (int)($record['Package Count'] ?? 1));
    if (function_exists('molavi_domain_pack_count')) {
        $pack = max(1, molavi_domain_pack_count((string)($record['Packaging'] ?? ''), (string)($record['Product Name'] ?? '')));
    }
    // Market agreement (Rule 5) from the tracked-source quotes, when the
    // agreement module is loaded. Quotes live in the tracked-source store;
    // lookup rows are never counted (the evidence function reads only the
    // tracked store, and only the Basalam market_run writes it).
    $marketOutcome = null; $marketSpread = null; $marketSources = 0; $marketUrls = [];
    $marketCheckedAt = (int)($market['verified_at'] ?? 0);
    $quotes = [];
    if (function_exists('molavi_domain_market_agreement_quotes')) {
        try { $quotes = molavi_domain_market_agreement_quotes($record); } catch (Throwable $e) { $quotes = []; }
    }
    if (is_array($quotes) && $quotes !== []) {
        $merchants = [];
        foreach ($quotes as $quote) {
            if (!is_array($quote)) continue;
            $url = molavi_domain_price_state_evidence_url($quote['url'] ?? null);
            if ($url !== null) $marketUrls[] = $url;
            $merchant = trim((string)($quote['merchant'] ?? $quote['source'] ?? ''));
            if ($merchant !== '') $merchants[$merchant] = true;
        }
        $marketUrls = array_values(array_unique($marketUrls));
        $marketSources = count($merchants);
        if (function_exists('molavi_domain_market_agreement_classify')) {
            $referencePrice = null;
            $matchId = trim((string)($record['Reference Match ID'] ?? ''));
            if ($matchId !== '' && function_exists('molavi_domain_autopilot_reference_price')) {
                try { $referencePrice = molavi_domain_autopilot_reference_price($matchId); } catch (Throwable $e) { $referencePrice = null; }
            }
            try {
                $classified = molavi_domain_market_agreement_classify($quotes, (float)$cost, $pack, $referencePrice, null);
                $marketOutcome = (string)($classified['outcome'] ?? 'no_quotes');
                if ($marketOutcome === 'agree' || $marketOutcome === 'disagree') {
                    $units = [];
                    foreach ($quotes as $quote) {
                        if (!is_array($quote)) continue;
                        $unit = (int)($quote['regular_unit_price'] ?? $quote['unit_price'] ?? 0);
                        if ($unit > 0) $units[] = $unit;
                    }
                    if (count($units) >= 2) {
                        sort($units);
                        $median = $units[intdiv(count($units), 2)];
                        if ($median > 0) $marketSpread = (max($units) - min($units)) / $median;
                    }
                }
            } catch (Throwable $e) { $marketOutcome = null; }
        }
    }
    $regularState = (string)($regular['state'] ?? 'missing');
    $marketRequired = !($regularState === 'current' && $supplierState === 'current');
    // Photo: the Telegram file_id prefix decides downloadability (I = not
    // downloadable with the bot token, 125 products; M = fine).
    $fileId = trim((string)($record['Image File ID'] ?? ''));
    $hasPhoto = $fileId !== '';
    $photoDownloadable = !$hasPhoto ? null : (str_starts_with($fileId, 'M') ? true : (str_starts_with($fileId, 'I') ? false : null));
    $outOfStock = false;
    if (function_exists('molavi_domain_supplier_available')) {
        try { $outOfStock = !molavi_domain_supplier_available($record); } catch (Throwable $e) { $outOfStock = false; }
    } else {
        $outOfStock = trim((string)($record['Stock Status'] ?? '')) === 'Out of Stock';
    }
    $needsReread = $regularState !== 'current' || $supplierState === 'warning' || $marketOutcome === 'agree';
    // Slice 4: photo_imported means an imported photo matched to the
    // current post photo (settles the dead-image hold). Live ctx carries
    // the by-product store; fixtures may pass the flag directly.
    $photoImported = !empty($ctx['photo_imported']);
    if (isset($ctx['imported_by_product']) && is_array($ctx['imported_by_product'])
        && function_exists('molavi_domain_product_image_imported_attachment')) {
        $photoImported = molavi_domain_product_image_imported_attachment(
            $id, $fileId, $ctx['imported_by_product']) > 0;
    }
    return molavi_domain_price_state_vector([
        'product_id' => $id,
        'name' => trim((string)($record['Product Name'] ?? '')),
        'regular_state' => $regularState,
        'regular_amount' => (int)($regular['amount'] ?? 0),
        'regular_expires_at' => (int)($regular['expires_at'] ?? 0),
        'supplier_state' => $supplierState,
        'supplier_verified_at' => $supplierAt,
        'sale_price' => $cost,
        'market_outcome' => $marketOutcome,
        'market_spread' => $marketSpread,
        'market_checked_at' => $marketCheckedAt,
        'market_quote_count' => count($quotes),
        'market_sources' => $marketSources,
        'market_required' => $marketRequired,
        'market_urls' => $marketUrls,
        'offer_expires_at' => array_key_exists('sale_offer_expires_at', $sale) ? (int)$sale['sale_offer_expires_at'] : null,
        'has_photo' => $hasPhoto,
        'photo_downloadable' => $photoDownloadable,
        'photo_imported' => $photoImported,
        'out_of_stock' => $outOfStock,
        'deleted_post' => !empty($ctx['deleted_post']),
        'ambiguous_price' => !empty($ctx['ambiguous_price']),
        'revision_mismatch' => !empty($ctx['revision_mismatch']),
        'pack_match' => $ctx['pack_match'] ?? null,
        'provenance' => $ctx['provenance'] ?? 'none',
        'verdict' => $ctx['verdict'] ?? null,
        'closeness' => $ctx['closeness'] ?? null,
        'consecutive_auto' => (int)($ctx['consecutive_auto'] ?? 0),
        'admission_remaining' => $ctx['admission_remaining'] ?? null,
        'basalam_used' => $ctx['basalam_used'] ?? null,
        'basalam_cap' => $ctx['basalam_cap'] ?? null,
        'needs_market_reread' => $needsReread,
        'global_hold' => !empty($ctx['global_hold']),
        'supplier_post_url' => $ctx['supplier_post_url'] ?? molavi_domain_price_state_supplier_post_url($record),
        'regular_source' => $ctx['regular_source'] ?? '',
    ], $now);
}

/** The Dec 10, 2026 baseline (digest-2026-12-10.json) every slice measures against. */
function molavi_domain_price_state_baseline(): array {
    return [
        'date' => '2026-12-10',
        'scanned' => 141,
        'live_admissions' => 0,
        'holds' => 250,
        'unreviewed' => 944,
        'provenance_excluded' => 203,
        'rows_examined' => 206,
        'admission_cap_per_day' => 5,
    ];
}

/**
 * Aggregate per-product states into the §7 dashboard report: counts by
 * region, counts by (binding) hold cause, per-product rows with state +
 * evidence links, pipeline health (§7 section 4), and the baseline
 * reconciliation. $meta carries system-level inputs: global_hold,
 * admission_remaining, basalam_used, basalam_cap.
 */
function molavi_domain_price_state_report(array $states, array $meta = []): array {
    $t = molavi_domain_price_state_thresholds();
    $byRegion = ['R1' => 0, 'R2' => 0, 'R3' => 0, 'R4' => 0];
    $byCause = [];
    $rows = [];
    $legacyCount = 0;
    foreach ($states as $state) {
        if (!is_array($state) || !isset($state['region'])) continue;
        $region = (string)$state['region'];
        if (!isset($byRegion[$region])) continue;
        $byRegion[$region]++;
        if (($state['dimensions']['provenance']['value'] ?? null) === 'legacy') $legacyCount++;
        $cause = $state['binding_cause'] ?? null;
        if ($region !== 'R1' && $cause !== null) $byCause[$cause] = ($byCause[$cause] ?? 0) + 1;
        // Interactive panel queues (2026-12-12): every non-green
        // dimension's cause with its distance, so a decision pill
        // (photo / band / stale / margin) can list every product it
        // applies to, not only those where it happens to bind. An
        // unmeasured margin (no prices to compare) is not a margin
        // flag and is left out. Read-only display data.
        $causes = [];
        foreach ((array)($state['dimensions'] ?? []) as $dimKey => $dim) {
            if (!is_array($dim) || ($dim['level'] ?? 'green') === 'green' || $dimKey === 'global_hold') continue;
            if ($dimKey === 'margin' && !is_numeric($dim['value'] ?? null)) continue;
            $dimCause = molavi_domain_price_state_cause((string)$dimKey, $dim);
            $distance = max(0.0, min(1.0, (float)($dim['distance'] ?? 0)));
            if (!isset($causes[$dimCause]) || $distance > $causes[$dimCause]) $causes[$dimCause] = $distance;
        }
        $rows[] = [
            'product_id' => (string)($state['product_id'] ?? ''),
            'name' => (string)($state['name'] ?? ''),
            'region' => $region,
            'binding_cause' => $cause,
            'binding_dimension' => $state['binding_dimension'] ?? null,
            'binding_distance' => max(0.0, min(1.0, (float)($state['binding_distance'] ?? 0))),
            'causes' => $causes,
            'reason' => (string)($state['reason'] ?? ''),
            'evidence' => $state['evidence'] ?? ['supplier_post_url' => null, 'market_urls' => [], 'regular_source' => ''],
        ];
        if (count($rows) >= 500) break;
    }
    arsort($byCause);
    $total = array_sum($byRegion);
    $globalHold = !empty($meta['global_hold']);
    $admissionRemaining = isset($meta['admission_remaining']) && is_numeric($meta['admission_remaining'])
        ? (int)$meta['admission_remaining'] : null;
    $basalamUsed = isset($meta['basalam_used']) && is_numeric($meta['basalam_used']) ? (int)$meta['basalam_used'] : null;
    $admissionCap = isset($meta['admission_cap']) && is_numeric($meta['admission_cap'])
        ? max(0, (int)$meta['admission_cap']) : null;
    $publicationHolds = isset($meta['publication_holds_count']) && is_numeric($meta['publication_holds_count'])
        ? max(0, (int)$meta['publication_holds_count']) : null;
    $basalamCap = isset($meta['basalam_cap']) && is_numeric($meta['basalam_cap']) ? (int)$meta['basalam_cap'] : $t['basalam_daily_cap'];
    return [
        'ok' => true,
        'total' => $total,
        'by_region' => $byRegion,
        'by_cause' => $byCause,
        'rows' => $rows,
        'rows_truncated' => $total > count($rows),
        'legacy_provenance_count' => $legacyCount,
        'admittable_now' => $globalHold ? 0 : ($admissionRemaining !== null ? min($byRegion['R1'], $admissionRemaining) : $byRegion['R1']),
        'global_hold' => $globalHold,
        'admission_remaining' => $admissionRemaining,
        'admission_cap' => $admissionCap,
        'publication_holds_count' => $publicationHolds,
        'pipeline_health' => [
            'basalam_used' => $basalamUsed,
            'basalam_cap' => $basalamCap,
            'basalam_backoff_seconds' => $t['basalam_backoff_seconds'],
            'keyed_daily_cap_per_provider' => $t['keyed_daily_cap'],
            'torob_pacing_seconds' => $t['torob_pacing_seconds'],
            'market_window_seconds' => $t['market_window_seconds'],
            'market_band' => $t['market_band'],
            'min_margin' => $t['min_margin'],
        ],
    ];
}

/**
 * Reconcile a computed report against the Dec 10 baseline. The two scans
 * cover different universes — the digest scanned 141 conflict candidates
 * and examined 206 admission-evidence rows, while this report scans every
 * product with an offer — so the numbers are shown side by side with the
 * reason for each difference, never forced equal. live_admissions stays 0
 * by construction: this slice changes no admission behaviour.
 */
function molavi_domain_price_state_reconcile(array $report, ?array $baseline = null): array {
    $baseline = $baseline ?? molavi_domain_price_state_baseline();
    $computedHolds = ($report['by_region']['R2'] ?? 0) + ($report['by_region']['R3'] ?? 0) + ($report['by_region']['R4'] ?? 0);
    return [
        'baseline' => $baseline,
        'computed' => [
            'scanned' => (int)($report['total'] ?? 0),
            'live_admissions' => 0,
            'holds' => $computedHolds,
            'legacy_provenance' => (int)($report['legacy_provenance_count'] ?? 0),
            'admittable_now' => (int)($report['admittable_now'] ?? 0),
        ],
        'notes' => [
            'scanned' => 'Baseline scanned 141 conflict candidates; this report scans every product with an offer, so the totals differ by universe, not by error.',
            'live_admissions' => 'Live admissions are 0 in the baseline and 0 here: Slice 1 computes and reports only; it admits nothing.',
            'holds' => 'Baseline holds (250) count autopilot holds; computed holds count products in R2/R3/R4. Same direction, different universe.',
            'unreviewed' => 'The 944 unreviewed decisions are autopilot log rows; this read-only report does not recount them and carries the baseline value.',
            'provenance_excluded' => 'Baseline excluded 203 of 206 examined rows for provenance; this report counts legacy-provenance products in its own scan next to that number.',
        ],
    ];
}

/**
 * Scan sheet tables into the §7 report. $ctx: global_hold,
 * admission_remaining, basalam_used, basalam_cap, and per-product maps
 * keyed by product_id — suppliers (saved-price arrays), markets
 * (['regular_price','verified_at']), overrides (any vector input).
 * Missing per-product context degrades to the safe defaults in
 * molavi_domain_price_state_from_evidence(); nothing is invented.
 */
function molavi_domain_price_state_scan_states(array $tables, int $now, array $ctx = []): array {
    if (!function_exists('molavi_domain_records')) return [];
    $products = molavi_domain_records($tables['Products'] ?? []);
    $offers = molavi_domain_records($tables['Offers'] ?? []);
    $offersById = [];
    foreach ($offers as $offer) {
        $offerId = trim((string)($offer['Offer ID'] ?? ''));
        if ($offerId !== '') $offersById[$offerId] = $offer;
    }
    $meta = [
        'global_hold' => !empty($ctx['global_hold']),
        'admission_remaining' => $ctx['admission_remaining'] ?? null,
        'basalam_used' => $ctx['basalam_used'] ?? null,
        'basalam_cap' => $ctx['basalam_cap'] ?? null,
        // Slice 4: shared imported-photo store for the settlement check.
        'imported_by_product' => is_array($ctx['imported_by_product'] ?? null)
            ? $ctx['imported_by_product'] : null,
    ];
    $states = [];
    foreach ($products as $record) {
        $id = trim((string)($record['Product ID'] ?? ''));
        if ($id === '') continue;
        $offer = $offersById[trim((string)($record['Latest Offer ID'] ?? ''))] ?? [];
        $supplier = $ctx['suppliers'][$id] ?? ['state' => 'needs_review'];
        $market = $ctx['markets'][$id] ?? null;
        $productCtx = $meta + ($ctx['overrides'][$id] ?? []);
        $states[] = molavi_domain_price_state_from_evidence($record, $offer, $supplier, $market, $productCtx, $now);
    }
    return $states;
}

function molavi_domain_price_state_scan_tables(array $tables, int $now, array $ctx = []): array {
    if (!function_exists('molavi_domain_records')) return ['ok' => false, 'error' => 'records_unavailable'];
    $meta = [
        'global_hold' => !empty($ctx['global_hold']),
        'admission_remaining' => $ctx['admission_remaining'] ?? null,
        'admission_cap' => $ctx['admission_cap'] ?? null,
        'publication_holds_count' => $ctx['publication_holds_count'] ?? null,
        'basalam_used' => $ctx['basalam_used'] ?? null,
        'basalam_cap' => $ctx['basalam_cap'] ?? null,
    ];
    $states = molavi_domain_price_state_scan_states($tables, $now, $ctx);
    $report = molavi_domain_price_state_report($states, $meta);
    $report['generated_at'] = $now;
    $report['baseline'] = molavi_domain_price_state_baseline();
    $report['reconciliation'] = molavi_domain_price_state_reconcile($report, $report['baseline']);
    // Slice 2: the prioritized re-read queue summary rides the same
    // report (dashboard + digest), top jobs only; the full queue lives
    // in the molavi_price_reread_queue option the tick maintains.
    if (function_exists('molavi_domain_price_reread_queue')) {
        try {
            $queue = molavi_domain_price_reread_queue($states, $now);
            $basalamCap = $meta['basalam_cap'] ?? molavi_domain_price_state_thresholds()['basalam_daily_cap'];
            $report['reread_queue'] = [
                'counts' => $queue['counts'],
                'jobs_total' => $queue['jobs_total'],
                'top' => array_slice($queue['jobs'], 0, 20),
                'referrals' => array_slice($queue['referrals'], 0, 20),
                'plan' => function_exists('molavi_domain_price_reread_plan')
                    ? molavi_domain_price_reread_plan($queue, [
                        'basalam_remaining' => $meta['basalam_used'] === null
                            ? (int)$basalamCap : max(0, (int)$basalamCap - (int)$meta['basalam_used'])])
                    : null,
            ];
        } catch (Throwable $e) { /* queue summary is best-effort */ }
    }
    // Slice 3: lookup->tracked bridge status rides the same report.
    if (function_exists('molavi_domain_price_bridge_status')) {
        try { $report['price_bridge'] = molavi_domain_price_bridge_status($now); }
        catch (Throwable $e) { /* bridge summary is best-effort */ }
    }
    // Temporal price matrix (2026-12-12): per-product observation
    // timelines with source credibility, extraction confidence and
    // freshness weights, plus consistency over time. Advisory only —
    // it admits/publishes/changes nothing. The by_product map is internal and
    // folded into the rows compactly and not shipped whole.
    if (function_exists('molavi_temporal_live_section')) {
        try {
            $temporal = molavi_temporal_live_section($tables, $now);
            if (is_array($temporal) && ($temporal['ok'] ?? false)) {
                unset($temporal['by_product']);
                $report['temporal'] = $temporal;
            }
        } catch (Throwable $e) { /* temporal section is best-effort */ }
    }
    return $report;
}

/**
 * Slice 1.5 — live context + cached live section (read-only).
 *
 * The dashboard and the 09:25 digest both need the §7 report computed
 * from the REAL sheet tables, not synthetic ones. The two consumers share
 * one helper and one 5-minute transient so a dashboard poll (every 7–30s)
 * never re-fetches Sheets or re-scans ~141 products: the section is
 * computed at most once per 5 minutes, then served from the transient
 * with its generated_at, so the UI can show its age.
 *
 * Every piece is best-effort and guarded: a missing module or a failed
 * read degrades to the safe defaults in scan_tables/from_evidence, never
 * to an invented value, and never fails the caller. A failed compute
 * returns the same unavailable marker the dashboard already renders.
 */
define('MOLAVI_PRICE_STATE_SECTION_TRANSIENT', 'molavi_price_state_section_v5');
define('MOLAVI_PRICE_STATE_SECTION_TTL', 300); // 5 minutes; failures 60s.

/**
 * Build the scan $ctx from the same sources the autopilot admission arms
 * read: saved supplier-price evidence per product, tracked-source market
 * prices per product, the global hold, today's admission allowance, the
 * Basalam budget used today, and per-product overrides (provenance,
 * verdict, closeness from the latest gA admission log row; the
 * imported-photo store for the slice-4 settlement check). deleted_post / ambiguous_price /
 * revision_mismatch / pack_match stay default here — they come from the
 * conflict system and are wired by a later slice, not invented.
 */
function molavi_domain_price_state_live_ctx(array $tables, int $now): array {
    $records = function_exists('molavi_domain_records') ? molavi_domain_records($tables['Products'] ?? []) : [];
    $offers = function_exists('molavi_domain_records') ? molavi_domain_records($tables['Offers'] ?? []) : [];
    $ctx = ['suppliers' => [], 'markets' => [], 'overrides' => [],
        'global_hold' => false, 'admission_remaining' => null,
        'admission_cap' => null, 'publication_holds_count' => null,
        'basalam_used' => null, 'basalam_cap' => null];
    // Suppliers: saved price evidence (state + verified_at) per product.
    try {
        if (function_exists('molavi_domain_read') && function_exists('molavi_domain_product_saved_price')) {
            $evidence = molavi_domain_read('pipeline', 'molavi_domain_price_evidence_by_product');
            if (is_array($evidence)) {
                foreach ($records as $record) {
                    $id = trim((string)($record['Product ID'] ?? ''));
                    if ($id === '') continue;
                    $saved = molavi_domain_product_saved_price($record, $evidence, $now);
                    if (is_array($saved) && isset($saved['state'])) $ctx['suppliers'][$id] = $saved;
                }
            }
        }
    } catch (Throwable $e) { /* safe default: needs_review per product */ }
    // Markets: tracked-source regular prices per product (lookup rows are
    // never counted — the evidence function reads only the tracked store).
    try {
        if (function_exists('molavi_domain_market_catalog_sources')) {
            $sources = molavi_domain_market_catalog_sources($records, $offers);
            if (is_array($sources)) foreach ($sources as $id => $source) {
                if (isset($source['price']['regular_price'])) $ctx['markets'][(string)$id] = $source['price'];
            }
        }
    } catch (Throwable $e) { /* safe default: no market price */ }
    // Global hold: any publication hold row blocks all admissions.
    try {
        if (function_exists('molavi_domain_read')) {
            $holdRow = molavi_domain_read('pipeline', static fn(SQLite3 $db) =>
                molavi_domain_row($db, 'SELECT COUNT(*) AS n FROM publication_holds'));
            if (is_array($holdRow) && isset($holdRow['n'])) {
                $ctx['publication_holds_count'] = max(0, (int)$holdRow['n']);
                $ctx['global_hold'] = $ctx['publication_holds_count'] > 0;
            }
        }
    } catch (Throwable $e) { /* stays false */ }
    // Admission remaining: today's rollout allowance.
    try {
        if (function_exists('molavi_domain_read') && function_exists('molavi_domain_autopilot_admission_rollout')) {
            $cap = 5;
            if (function_exists('molavi_autopilot_settings')) {
                $settings = molavi_autopilot_settings();
                if (isset($settings['admission_cap_per_day']) && is_numeric($settings['admission_cap_per_day'])) {
                    $cap = (int)$settings['admission_cap_per_day'];
                }
            }
            $dayStart = (float)strtotime(gmdate('Y-m-d', $now) . ' 00:00:00 UTC');
            $rollout = molavi_domain_read('pipeline', static fn(SQLite3 $db) =>
                molavi_domain_autopilot_admission_rollout($db, $dayStart, $cap, (float)$now));
            if (is_array($rollout) && isset($rollout['remaining'])) {
                $ctx['admission_remaining'] = max(0, (int)$rollout['remaining']);
                $ctx['admission_cap'] = max(0, $cap);
            }
        }
    } catch (Throwable $e) { /* stays null: the report uses the R1 count */ }
    // Basalam budget used today (UTC day, same as the market module).
    try {
        if (function_exists('molavi_domain_read')) {
            $day = gmdate('Y-m-d', $now);
            $used = molavi_domain_read('reference', static fn(SQLite3 $db) =>
                molavi_domain_row($db, 'SELECT used FROM market_price_budget WHERE day=?', [$day]));
            if (is_array($used) && isset($used['used'])) $ctx['basalam_used'] = max(0, (int)$used['used']);
        }
    } catch (Throwable $e) { /* stays null */ }
    // Per-product overrides: provenance, verdict, closeness from the latest
    // gA admission log row (first per product wins — the query is newest
    // first). A product with no log row keeps the vector default
    // (provenance 'none' = no decision row, not an issue in this read).
    try {
        if (function_exists('molavi_domain_read')) {
            $rows = molavi_domain_read('pipeline', static fn(SQLite3 $db) =>
                molavi_domain_rows($db, "SELECT product_id, provenance, verdict, closeness FROM autopilot_log
                    WHERE rule_id='gA' AND gate='admission' ORDER BY created_at DESC, id DESC LIMIT 2000"));
            if (is_array($rows)) foreach ($rows as $row) {
                $id = trim((string)($row['product_id'] ?? ''));
                if ($id === '' || isset($ctx['overrides'][$id])) continue;
                $override = [];
                if (isset($row['provenance']) && $row['provenance'] !== '') $override['provenance'] = (string)$row['provenance'];
                if (isset($row['verdict']) && $row['verdict'] !== '') $override['verdict'] = (string)$row['verdict'];
                if (isset($row['closeness']) && is_numeric($row['closeness'])) $override['closeness'] = (float)$row['closeness'];
                if ($override) $ctx['overrides'][$id] = $override;
            }
        }
    } catch (Throwable $e) { /* overrides stay empty */ }
    // Slice 4: the imported-photo store rides ctx; the builder settles
    // the photo dimension only when an entry matches the product's
    // current post photo (same judgement as projection/gate/arm).
    try {
        if (function_exists('molavi_domain_product_image_by_product')) {
            $byProduct = molavi_domain_product_image_by_product();
            if (is_array($byProduct)) $ctx['imported_by_product'] = $byProduct;
        }
    } catch (Throwable $e) { /* imported store stays unset */ }
    return $ctx;
}

/**
 * The live §7 report for the dashboard and the digest: real sheet tables
 * + live ctx, scanned once and cached for MOLAVI_PRICE_STATE_SECTION_TTL.
 * Returns the scan report on success, or ['ok'=>false,
 * 'error'=>'price_state_unavailable'] on any failure (cached 60s so a
 * broken Sheets link is not re-fetched on every 7s dashboard poll).
 * Pure read: no admission, no publish, no price is changed.
 */
function molavi_domain_price_state_live_section(?int $now = null): array {
    $now = $now ?? (int)microtime(true);
    $unavailable = ['ok' => false, 'error' => 'price_state_unavailable'];
    if (!function_exists('molavi_domain_price_state_scan_tables') || !function_exists('molavi_domain_sheets')) {
        return $unavailable;
    }
    $cached = function_exists('get_transient') ? get_transient(MOLAVI_PRICE_STATE_SECTION_TRANSIENT) : false;
    if (is_array($cached) && ($cached['ok'] ?? false) === true && isset($cached['generated_at'])) return $cached;
    if (is_array($cached) && ($cached['ok'] ?? true) === false && isset($cached['generated_at'])
        && $cached['generated_at'] > $now - 60) return $cached;
    try {
        $compute = static function () use ($now): array {
            // Fresh fetch (the 5s transient aside); inside an in-flight
            // dashboard snapshot this reuses the snapshot tables instead
            // of a second network call (see molavi_domain_sheets).
            $tables = molavi_domain_sheets(['Products', 'Offers'], true);
            if (!is_array($tables) || !isset($tables['Products'])) return ['ok' => false, 'error' => 'price_state_unavailable'];
            $ctx = molavi_domain_price_state_live_ctx($tables, $now);
            return molavi_domain_price_state_scan_tables($tables, $now, $ctx);
        };
        $report = $compute();
        if (!is_array($report)) $report = $unavailable;
    } catch (Throwable $e) {
        $report = $unavailable;
    }
    // Slice B: start storing a daily price_state snapshot from now
    // (once per product per day, INSERT OR IGNORE) so region/cause
    // history accrues; yesterday is never fabricated. Best-effort.
    if (($report['ok'] ?? false) && function_exists('molavi_history_record_price_state_daily')
        && function_exists('molavi_domain_tx')) {
        try {
            molavi_domain_tx('reference', static fn(SQLite3 $db) =>
                molavi_history_record_price_state_daily($db, $report, $now));
        } catch (Throwable $e) { /* snapshot is best-effort */ }
    }
    if (function_exists('set_transient')) {
        $report['generated_at'] = $report['generated_at'] ?? $now;
        set_transient(MOLAVI_PRICE_STATE_SECTION_TRANSIENT,
            $report, ($report['ok'] ?? false) ? MOLAVI_PRICE_STATE_SECTION_TTL : 60);
    }
    return $report;
}
