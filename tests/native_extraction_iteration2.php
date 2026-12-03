<?php
/** Extraction iteration 2 (a) harness — catalog-extraction iteration 2, item (a):
 * unlabeled consumer amounts must be SURFACED (needs_review + unverified
 * amount + review reason), never silently dropped; a labelled amount still
 * flows as before; the Gemini prompt must define "brand".
 *
 * Runs the REAL PHP adapter (molavi_domain_extract_product, the canonical
 * WP path) on worker-C's simulated messages, plus the prompt text in both
 * the PHP const and catalog/gemini.py.
 *
 * Run: php tests/native_extraction_iteration2.php
 * Negative control (pristine deployed base 2f3ed59): cases A, B, D and the
 * prompt-brand cases FAIL there — consumer=None + needs_review=False with
 * no reason (the silent drop), and the prompt never mentions brand.
 * Cases C, E, F, I pass on the pristine base (unchanged behaviour).
 * No price is ever adopted from an unlabeled amount: consumer_price /
 * actual_price stay null in every flagged case. */
declare(strict_types=1);
define('ABSPATH', '/synthetic/');
function add_action(...$args) {}
function add_filter(...$args) {}
function get_option($key, $default = null) { return $default; }

foreach (['domain-core', 'domain-reference-parser', 'domain-products', 'domain-extraction'] as $file)
    require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-' . $file . '.php';

$count = 0;
$failures = [];
function check($actual, $expected, $label) {
    global $count, $failures;
    $count++;
    if ($actual !== $expected)
        $failures[] = $label . ' — actual: ' . molavi_domain_json($actual) . ' expected: ' . molavi_domain_json($expected);
}
function check_true($actual, $label) { check($actual, true, $label); }
function check_false($actual, $label) { check($actual, false, $label); }
function check_contains($haystack, $needle, $label) {
    global $count, $failures;
    $count++;
    if (!str_contains((string) $haystack, $needle))
        $failures[] = $label . ' — missing: ' . $needle . ' in: ' . mb_substr((string) $haystack, 0, 120);
}
function product(array $item, string $content): array {
    return molavi_domain_extract_product($item, $content, '@supplier');
}

/* --- (i) A: zafaran, worker-C sim (e) — labelled sale + UNLABELED consumer amount.
 * The amount (319900) is in the message with no consumer label. Old behaviour:
 * consumer=None, needs_review=False, reason=''. New: flagged, never adopted. */
$zaf = product(
    ['name' => 'زعفران قائنات', 'sale_price' => 110000, 'consumer_price' => 319900, 'currency' => 'IRT', 'confidence' => 0.99],
    "زعفران قائنات\nقیمت فروش ما: ۱۱۰/۰۰۰ تومان\n۳۱۹/۹۰۰ تومان");
check($zaf['sale_price'], 110000, 'A sale still flows');
check($zaf['consumer_price'], null, 'A unlabeled consumer amount is NOT adopted as consumer_price');
check($zaf['actual_price'], null, 'A unlabeled consumer amount is NOT adopted as actual_price');
check_true($zaf['needs_review'], 'A unlabeled consumer amount forces review');
check_contains($zaf['review_reason'], 'unlabeled consumer amount 319900', 'A review reason names the unlabeled amount');
check_contains($zaf['review_reason'], 'regular price unverified', 'A review reason says the regular price is unverified');
check(($zaf['unverified_consumer_price'] ?? null), 319900, 'A unlabeled consumer amount is kept as unverified_consumer_price');
check(($zaf['unverified_consumer_package_price'] ?? null), null, 'A no package amount stays null');

/* --- (i) B: unlabeled CONSUMER PACKAGE amount with a labelled unit sale. */
$pkg = product(
    ['name' => 'محصول نمونه', 'unit_price' => 50000, 'consumer_package_price' => 984000, 'package_count' => 24, 'currency' => 'IRT', 'confidence' => 0.99],
    "محصول نمونه\nدونه ای: ۵۰/۰۰۰ تومان\n۹۸۴/۰۰۰ تومان");
check($pkg['sale_price'], 50000, 'B sale still flows');
check($pkg['consumer_price'], null, 'B unlabeled consumer package amount is NOT adopted as consumer_price');
check($pkg['double_pack_consumer_price'], null, 'B unlabeled consumer package amount is NOT adopted as double_pack_consumer_price');
check_true($pkg['needs_review'], 'B unlabeled consumer package amount forces review');
check_contains($pkg['review_reason'], 'unlabeled consumer package amount 984000', 'B review reason names the unlabeled package amount');
check(($pkg['unverified_consumer_package_price'] ?? null), 984000, 'B unlabeled package amount is kept as unverified_consumer_package_price');
check(($pkg['unverified_consumer_price'] ?? null), null, 'B no unit amount stays null');

/* --- (i) C: rob, worker-C sim (b) — SOLE unlabeled amount, no sale at all.
 * Existing rescue behaviour is preserved: the amount surfaces as the
 * sale-basis review (detected_price), NOT double-flagged as unverified. */
$rob = product(
    ['name' => 'رب خوشاب ۱۲ عددی', 'sale_price' => 19583, 'package_count' => 12, 'currency' => 'IRT', 'confidence' => 0.99],
    "رب خوشاب ۱۲ عددی\n۱۹۵۸۳ تومان");
check($rob['sale_price'], 0, 'C sole unlabeled amount is not adopted as sale');
check_true($rob['needs_review'], 'C sole unlabeled amount still forces review');
check_contains($rob['review_reason'], 'supplier sale amount has no confirmed unit/package basis', 'C sale-basis reason preserved');
check($rob['detected_price'], 19583, 'C rescued amount still visible as detected_price');
check(($rob['unverified_consumer_price'] ?? null), null, 'C rescued amount is not double-flagged as unverified');
check(($rob['unverified_consumer_package_price'] ?? null), null, 'C no package amount stays null');

/* --- (i) D: model-only consumer amount (not in the source text at all).
 * Still surfaced as unverified, never adopted — the flag is the honesty. */
$ghost = product(
    ['name' => 'محصول نمونه', 'sale_price' => 50000, 'consumer_price' => 999999, 'currency' => 'IRT', 'confidence' => 0.99],
    "محصول نمونه\nقیمت فروش ما: ۵۰/۰۰۰ تومان");
check($ghost['sale_price'], 50000, 'D sale still flows');
check($ghost['consumer_price'], null, 'D model-only consumer amount is NOT adopted');
check_true($ghost['needs_review'], 'D model-only consumer amount forces review');
check(($ghost['unverified_consumer_price'] ?? null), 999999, 'D model-only amount kept as unverified');

/* --- (ii) E: aloe, worker-C sim (a) — fully LABELLED message still flows. */
$aloeContent = "نوشيدنى آلوورا بر پايه عسل\n۱/۵ لیتر تعداد ۶ عددی\nقیمت فروش ما: ۱۰۵/۰۰۰ تومان\nقیمت مصرف کننده: ۱۵۰/۰۰۰ تومان\n۵۰۰ میل تعداد ۲۰ عددی\nقیمت فروش ما: ۶۰/۰۰۰ تومان\nقیمت مصرف کننده: ۹۰/۰۰۰ تومان";
$aloe15 = product(
    ['name' => 'نوشيدنى آلوورا بر پايه عسل', 'volume' => '1.5 لیتر', 'package_count' => 6, 'unit_price' => 105000, 'sale_price' => 105000, 'consumer_price' => 150000, 'currency' => 'IRT', 'confidence' => 0.99],
    $aloeContent);
check($aloe15['sale_price'], 105000, 'E labelled sale flows');
check($aloe15['consumer_price'], 150000, 'E labelled consumer flows');
check_false($aloe15['needs_review'], 'E labelled message needs no review');
check($aloe15['review_reason'], '', 'E labelled message has no review reason');
check(($aloe15['unverified_consumer_price'] ?? null), null, 'E labelled message has no unverified amount');
check($aloe15['brand'], '', 'E brand stays empty when the message names none (not hallucinated)');

/* --- (ii) F: rob, worker-C sim (c) — labelled unit price + volunteered brand. */
$robLabelled = product(
    ['name' => 'رب خوشاب ۱۲ عددی', 'brand' => 'خوشاب', 'unit_price' => 19583, 'sale_price' => 19583, 'package_count' => 12, 'currency' => 'IRT', 'confidence' => 0.99],
    "رب خوشاب ۱۲ عددی\nقیمت واحد: ۱۹۵۸۳ تومان");
check($robLabelled['sale_price'], 19583, 'F labelled unit sale flows');
check($robLabelled['brand'], 'خوشاب', 'F volunteered brand passes through verbatim');
check_false($robLabelled['needs_review'], 'F labelled message needs no review');
check(($robLabelled['unverified_consumer_price'] ?? null), null, 'F no consumer amount means no unverified amount');

/* --- (ii) I: reshte, worker-C sim (d) — labelled sale, NO consumer amount at all.
 * Absence of a consumer amount must NOT flag: "optional" still means optional. */
$reshte = product(
    ['name' => 'رشته آش حميد', 'sale_price' => 75000, 'currency' => 'IRT', 'confidence' => 0.99],
    "رشته آش حميد\nقیمت فروش ما: ۷۵/۰۰۰ تومان");
check($reshte['sale_price'], 75000, 'I labelled sale flows');
check($reshte['consumer_price'], null, 'I absent consumer stays null');
check_false($reshte['needs_review'], 'I absent consumer does NOT force review');
check($reshte['review_reason'], '', 'I absent consumer gives no review reason');
check(($reshte['unverified_consumer_price'] ?? null), null, 'I absent consumer gives no unverified amount');

/* --- (iii) Prompt defines "brand" — PHP const + Python mirror, byte-identical. */
$prompt = MOLAVI_EXTRACT_MESSAGE_PROMPT;
check_contains($prompt, 'Brand is the manufacturer name on the product', 'G prompt defines what a brand is');
check_contains($prompt, 'روژین', 'G prompt gives روژین as a brand example');
check_contains($prompt, 'تحفه', 'G prompt gives تحفه as a brand example');
check_contains($prompt, 'تیمز', 'G prompt gives تیمز as a brand example');
check_contains($prompt, 'Leave brand null when the message names no brand', 'G prompt says to leave brand empty when absent');
check_contains($prompt, 'Never guess a brand', 'G prompt forbids guessing a brand');
$py = file_get_contents(__DIR__ . '/../catalog/gemini.py');
if (!preg_match('/_MESSAGE_PROMPT = """(.*?)"""/s', $py, $m)) {
    $failures[] = 'G could not find _MESSAGE_PROMPT in catalog/gemini.py';
    $count++;
} else {
    // Pre-existing quirk (not this change): the Python prompt is the PHP
    // prompt plus one trailing newline (heredoc strips it, triple-quote
    // keeps it). Pin the difference to exactly that; the visible text must
    // otherwise be identical, so a brand edit in one file but not the other
    // still fails here.
    check(rtrim($m[1]), rtrim($prompt), 'G PHP prompt matches the Python mirror prompt');
    check($m[1], $prompt . "\n", 'G prompts differ only by the Python trailing newline');
}

if ($failures) {
    echo 'FAIL (' . count($failures) . '/' . $count . " checks failed):\n";
    foreach ($failures as $f) echo ' - ' . $f . "\n";
    exit(1);
}
echo "PASS: extraction iteration 2 harness — {$count} checks\n";
