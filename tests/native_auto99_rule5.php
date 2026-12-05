<?php
/**
 * auto99 Rule 5 — market quote auto-pick.
 *
 * Rule: auto-pick when exactly ONE quote is identity-matched (same item,
 * same form: name + brand + variant + pack + volume/weight agree) AND its
 * price is within the 5% agreement band vs the other quotes, or it is the
 * only quote. The picked quote becomes the market source (via
 * molavi_domain_market_choose_source — the same writer an owner pick and
 * the G4 live pick use) + the kept market match (reference_product_matches,
 * source 'market', basis 'auto_discovery'). Fail-closed: 0 identity-matched,
 * 2+ identity-matched disagreeing beyond 5%, stale quotes, regular at/below
 * sale, spread under 12% (thin), owner override.
 *
 * Negative control: on pre-fix bf1bee6 the rule functions do not exist,
 * so the FIRST check below FAILS — proving this harness detects the gap.
 * (Run it against a pristine bf1bee6 checkout: the harness exits 1 at
 * the function_exists gate.)
 */
declare(strict_types=1);
define('MOLAVI_STATE_ROOT', sys_get_temp_dir().'/molavi-auto99-rule5-'.bin2hex(random_bytes(5)));
define('MOLAVI_REFERENCE_OWNER_IDS', [7]);
define('ABSPATH', MOLAVI_STATE_ROOT.'/wp/');
function add_action(...$args) {}
function add_filter(...$args) {}
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['cache'][$key] = $value; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function add_option($key, $value, ...$args) { if (isset($GLOBALS['options'][$key])) return false; $GLOBALS['options'][$key] = $value; return true; }
function update_option($key, $value, $autoload = false) { $GLOBALS['options'][$key] = $value; }
function wp_http_validate_url($url) { return $url; }
function molavi_domain_sheets($names, $fresh = false) { $GLOBALS['reads']++; return $GLOBALS['sheets']; }
function molavi_domain_ai_review_cases(...$args) { return [['offer_id' => 'pending-offer']]; }
$GLOBALS['reads'] = 0;

$root = __DIR__.'/../shop-wp/molavi-shop/runtime-host/';
foreach (['state-host', 'domain-core', 'domain-schemas', 'domain-reference-parser', 'domain-reference-scheduler',
          'domain-publisher', 'domain-products', 'domain-market-basalam', 'domain-market-prices', 'domain-market-sources',
          'domain-reference-matches', 'domain-sale-offers'] as $module) require $root.'molavi-'.$module.'.php';

function check_rule5(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label."\n";
}

// Negative control: the rule must exist. On pre-fix bf1bee6 it does not.
check_rule5(function_exists('molavi_domain_auto99_rule5_classify')
    && function_exists('molavi_domain_auto99_rule5_tick')
    && function_exists('molavi_domain_auto99_rule5_quote_matches_identity')
    && function_exists('molavi_domain_auto99_overridden')
    && function_exists('molavi_domain_auto99_record_override'),
    'rule 5 functions exist (negative control: fails on pre-fix bf1bee6)');

$now = time();
$record = ['Product Name' => 'چای بهاران ارل گری ۵۰۰ گرم، ۲۴ عددی', 'Brand' => 'بهاران',
    'Variation Type' => 'ارل گری', 'Weight' => '۵۰۰ گرم'];
$identity = molavi_domain_market_identity($record);
check_rule5(($identity['pack_count'] ?? 0) === 24, 'identity carries the 24 pack');
$salePack = 1500000; // supplier Sale Price, pack basis (24 x 62500)

$matchQuote = ['title' => 'چای ارل گری بهاران ۵۰۰ گرم', 'url' => 'https://basalam.com/p/111',
    'merchant' => 'باسلام · فروشگاه نمونه', 'provider' => 'basalam', 'listing_id' => 111,
    'regular_unit_price' => 78000, 'unit_price' => 70000, 'pack_count' => 24, 'verified_at' => $now - 60];
$otherVariant = ['title' => 'چای دارچین بهاران ۵۰۰ گرم', 'url' => 'https://basalam.com/p/222',
    'merchant' => 'باسلام · فروشگاه نمونه', 'provider' => 'basalam', 'listing_id' => 222,
    'regular_unit_price' => 82000, 'unit_price' => 74000, 'pack_count' => 24, 'verified_at' => $now - 60];

// --- identity-match unit checks (the vitamin C serum / face cream correction) ---
check_rule5(molavi_domain_auto99_rule5_quote_matches_identity($matchQuote, $identity),
    'same title, size and pack is identity-matched');
check_rule5(!molavi_domain_auto99_rule5_quote_matches_identity($otherVariant, $identity),
    'a different variant title is not identity-matched');
check_rule5(!molavi_domain_auto99_rule5_quote_matches_identity(
    array_replace($matchQuote, ['title' => 'چای ارل گری بهاران ۲۵۰ گرم']), $identity),
    'a different size is not identity-matched');
check_rule5(!molavi_domain_auto99_rule5_quote_matches_identity(
    array_replace($matchQuote, ['title' => 'چای ارل گری بهاران ۵۰۰ گرم ۱۲ عددی', 'pack_count' => 12]), $identity),
    'a different pack is not identity-matched');
check_rule5(!molavi_domain_auto99_rule5_quote_matches_identity(
    array_replace($matchQuote, ['title' => '']), $identity),
    'a quote with no title never matches (fail-closed)');
check_rule5(!molavi_domain_auto99_rule5_quote_matches_identity(
    array_replace($matchQuote, ['title' => 'چای ارل گری بهاران ۵۰۰ گرم کارتن ۲۴ عددی', 'pack_count' => 1]), $identity),
    'a carton-worded single is not identity-matched');

// --- sanity unit checks ---
check_rule5(molavi_domain_auto99_rule5_quote_sanity($matchQuote, $salePack, 24) === 'ok',
    'healthy spread passes sanity');
check_rule5(molavi_domain_auto99_rule5_quote_sanity(
    array_replace($matchQuote, ['regular_unit_price' => 60000]), $salePack, 24) === 'reject',
    'regular at/below sale is rejected (Basalam prices are regular prices)');
check_rule5(molavi_domain_auto99_rule5_quote_sanity(
    array_replace($matchQuote, ['regular_unit_price' => 66000]), $salePack, 24) === 'thin',
    'implied spread under 12% is thin and excluded from auto-picks');
check_rule5(molavi_domain_auto99_rule5_quote_sanity(
    array_replace($matchQuote, ['regular_unit_price' => 0]), $salePack, 24) === 'reject',
    'an unpriced quote is rejected');

// --- classifier: the five required cases + agreement ---
$decide = static fn(array $quotes, int $checked = 0, array $overridden = []) =>
    molavi_domain_auto99_rule5_classify($quotes, $identity, (float)$salePack, 24, $now, $checked ?: $now - 60, $overridden);

$d = $decide([$matchQuote, $otherVariant]);
check_rule5($d['outcome'] === 'pick' && $d['reason_code'] === 'single_quote'
    && ($d['quote']['url'] ?? '') === 'https://basalam.com/p/111',
    'unique identity-matched quote within the band is picked');
$d = $decide([array_replace($matchQuote, ['regular_unit_price' => 78000]),
    array_replace($matchQuote, ['url' => 'https://basalam.com/p/333', 'listing_id' => 333, 'regular_unit_price' => 90000])]);
check_rule5($d['outcome'] === 'surface' && $d['reason_code'] === 'multiple_disagree',
    '2+ identity-matched quotes disagreeing beyond 5% surface');
$d = $decide([$otherVariant]);
check_rule5($d['outcome'] === 'surface' && $d['reason_code'] === 'no_identity_match',
    '0 identity-matched quotes surface');
$d = $decide([$matchQuote], $now - 90000);
check_rule5($d['outcome'] === 'surface' && $d['reason_code'] === 'stale_quote',
    'a stale quote surfaces');
$d = $decide([array_replace($matchQuote, ['regular_unit_price' => 60000])]);
check_rule5($d['outcome'] === 'surface' && $d['reason_code'] === 'regular_le_sale',
    'regular at/below sale surfaces');
$d = $decide([$matchQuote]);
check_rule5($d['outcome'] === 'pick' && $d['reason_code'] === 'single_quote',
    'the only quote is picked');
$d = $decide([array_replace($matchQuote, ['regular_unit_price' => 78000]),
    array_replace($matchQuote, ['url' => 'https://basalam.com/p/333', 'listing_id' => 333, 'regular_unit_price' => 80000])]);
check_rule5($d['outcome'] === 'pick' && $d['reason_code'] === 'agreement'
    && ($d['quote']['regular_unit_price'] ?? 0) === 80000,
    '2+ identity-matched quotes agreeing within 5% pick the median-ranked one');
$d = $decide([$matchQuote], $now - 60, ['https://basalam.com/p/111']);
check_rule5($d['outcome'] === 'surface' && $d['reason_code'] === 'owner_override',
    'an owner-rejected URL is never re-picked');
$d = $decide([$matchQuote,
    array_replace($otherVariant, ['regular_unit_price' => 100000]),
    array_replace($otherVariant, ['url' => 'https://basalam.com/p/444', 'listing_id' => 444, 'regular_unit_price' => 105000])]);
check_rule5($d['outcome'] === 'surface' && $d['reason_code'] === 'unique_outside_band',
    'a unique matched quote far from the other quotes surfaces');
$d = $decide([]);
check_rule5($d['outcome'] === 'surface' && $d['reason_code'] === 'no_quotes',
    'no priced quotes surface');

// --- override helpers ---
foreach (['reference', 'pipeline'] as $store) { $db = new SQLite3(molavi_state_root().'/'.$store.'.sqlite3'); $db->close(); }
molavi_domain_tx('pipeline', static fn(SQLite3 $db) => molavi_domain_auto99_record_override(
    $db, 'other-1', 'market_pick', 'https://basalam.com/p/999', 'owner:test', $now));
$overridden = molavi_domain_read('pipeline', static fn(SQLite3 $db) =>
    molavi_domain_auto99_overridden($db, 'other-1', 'market_pick', 'https://basalam.com/p/999'));
check_rule5($overridden === true, 'an owner-rejected URL is gated for that product+rule');
$notOverridden = molavi_domain_read('pipeline', static fn(SQLite3 $db) =>
    molavi_domain_auto99_overridden($db, 'other-1', 'market_pick', 'https://basalam.com/p/111'));
check_rule5($notOverridden === false, 'a different URL for the same product is not gated');

// --- tick: dry-run writes nothing, live run writes source + kept match ---
$teaRow = array_merge($record, ['Latest Offer ID' => 'tea-offer', 'Consumer Price' => '', 'Product ID' => 'tea-1', 'Sale Price' => (string)$salePack]);
$coffeeRow = ['Product Name' => 'قهوه بلک تیمز ۴۰ عددی', 'Brand' => 'تیمز', 'Variation Type' => '',
    'Weight' => '', 'Latest Offer ID' => 'coffee-offer', 'Consumer Price' => '', 'Product ID' => 'coffee-1', 'Sale Price' => '900000'];
$headers = array_keys($teaRow);
$GLOBALS['sheets'] = ['Products' => [$headers, array_values($teaRow), array_values($coffeeRow)],
    'Offers' => [['Offer ID', 'Product Name'], ['tea-offer', 'چای بهاران ارل گری ۵۰۰ گرم، ۲۴ عددی'], ['coffee-offer', 'قهوه بلک تیمز ۴۰ عددی']]];
$coffeeIdentity = molavi_domain_market_identity($coffeeRow);
$coffeeQuote = ['title' => 'قهوه بلک تیمز ۴۰ عددی', 'url' => 'https://basalam.com/p/555',
    'merchant' => 'باسلام · فروشگاه نمونه', 'provider' => 'basalam', 'listing_id' => 555,
    'regular_unit_price' => 30000, 'unit_price' => 27000, 'pack_count' => 40, 'verified_at' => $now - 60];
molavi_domain_tx('reference', static function (SQLite3 $db) use ($identity, $matchQuote, $otherVariant, $coffeeIdentity, $coffeeQuote, $now): void {
    foreach ([[$identity, [$matchQuote, $otherVariant]], [$coffeeIdentity, [$coffeeQuote]]] as [$idn, $quotes]) {
        foreach ($quotes as &$quote) $quote['verified_at'] = $now - 60;
        unset($quote);
        molavi_domain_sql($db, "INSERT INTO market_price_lookups(lookup_key,identity_json,state,next_at,checked_at,candidates_json)
            VALUES(?,?,'ready',?,?,?)",
            [molavi_domain_hash($idn), molavi_domain_json($idn), $now, $now - 60, molavi_domain_json($quotes)]);
    }
});

$dry = molavi_domain_auto99_rule5_tick($now, true, 5);
check_rule5(count($dry['adopted']) === 2 && ($dry['adopted'][0]['dry_run'] ?? false) === true
    && $dry['scanned'] === 2 && empty($dry['errors']),
    'dry-run picks both quotes and writes nothing');
check_rule5(molavi_domain_market_source_rows() === [], 'dry-run leaves no market source behind');

// Cap: two pickable products, cap 1 adopts one and counts the other as capped.
$capOne = molavi_domain_auto99_rule5_tick($now, true, 1);
check_rule5(count($capOne['adopted']) === 1 && ($capOne['skipped']['cap'] ?? 0) === 1,
    'cap 1 adopts one and counts the other as capped');
$capZero = molavi_domain_auto99_rule5_tick($now, true, 0);
check_rule5($capZero['adopted'] === [] && ($capZero['skipped']['cap'] ?? 0) === 2,
    'cap 0 adopts nothing');

$live = molavi_domain_auto99_rule5_tick($now, false, 5);
check_rule5(count($live['adopted']) === 2 && ($live['adopted'][0]['event'] ?? null) !== null
    && ($live['adopted'][0]['reference_id'] ?? '') === 'basalam-111',
    'live tick picks both quotes with a source event and a Basalam reference id');
$source = molavi_domain_market_source_rows()['product:tea-1'] ?? null;
check_rule5(($source['url'] ?? '') === 'https://basalam.com/p/111'
    && (int)($source['regular_price'] ?? 0) === 78000,
    'the picked quote becomes the market source with the per-unit regular price');
$match = molavi_domain_read('reference', static fn(SQLite3 $db) =>
    molavi_domain_row($db, "SELECT * FROM reference_product_matches WHERE product_id='tea-1' AND source='market'"));
check_rule5($match !== null && ($match['status'] ?? '') === 'active'
    && ($match['match_basis'] ?? '') === 'auto_discovery'
    && ($match['signature'] ?? '') === molavi_domain_hash($identity)
    && (int)($match['regular_price'] ?? 0) === 78000
    && ($match['url'] ?? '') === 'https://basalam.com/p/111',
    'the picked quote becomes the kept market match (active, auto_discovery, identity signature)');
$events = molavi_domain_read('reference', static fn(SQLite3 $db) => molavi_domain_rows($db,
    "SELECT * FROM market_source_events WHERE kind='selected' AND product_id='tea-1'"));
check_rule5(count($events) === 1 && (int)($events[0]['regular_price'] ?? 0) === 78000,
    'the pick is recorded as a selected market-source event');

// A second tick finds nothing left to pick (sourced products leave the eligible set).
$again = molavi_domain_auto99_rule5_tick($now, false, 5);
check_rule5($again['adopted'] === [] && $again['scanned'] === 0,
    'a second tick finds nothing left to pick');
// The already_picked branch: a disagree hold on a sourced product is
// reached via scan set (b) and skipped as already picked.
molavi_domain_tx('pipeline', static function (SQLite3 $db) use ($now): void {
    molavi_domain_sql($db, "CREATE TABLE IF NOT EXISTS autopilot_holds (
        product_id TEXT NOT NULL, gate TEXT NOT NULL, reason TEXT NOT NULL,
        priority REAL NOT NULL, score REAL NOT NULL, created_at REAL NOT NULL,
        PRIMARY KEY(product_id,gate))");
    molavi_domain_sql($db, "INSERT INTO autopilot_holds (product_id, gate, reason, priority, score, created_at)
        VALUES(?,?,?,?,?,?)", ['tea-1', 'market', 'نقل‌قول‌ها 15.7٪ با هم اختلاف دارند (سقف 5٪).', 0.0, 0.0, $now]);
});
$held = molavi_domain_auto99_rule5_tick($now, true, 5);
check_rule5($held['adopted'] === [] && ($held['skipped']['already_picked'] ?? 0) === 1,
    'a disagree hold on an already-picked product is skipped as already picked');

// Override gate in the tick: a fresh product whose only quote the owner rejected surfaces.
$raniRow = ['Product Name' => 'آبمیوه رانی هلو ۲۴۰ میل', 'Brand' => 'رانی', 'Variation Type' => 'هلو',
    'Weight' => '۲۴۰ میل', 'Latest Offer ID' => 'rani-offer', 'Consumer Price' => '', 'Product ID' => 'rani-1', 'Sale Price' => '8000'];
$GLOBALS['sheets']['Products'][] = array_values($raniRow);
$GLOBALS['sheets']['Offers'][] = ['rani-offer', 'آبمیوه رانی هلو ۲۴۰ میل'];
$raniIdentity = molavi_domain_market_identity($raniRow);
$raniQuote = ['title' => 'آبمیوه رانی هلو ۲۴۰ میل', 'url' => 'https://basalam.com/p/777',
    'merchant' => 'باسلام · فروشگاه نمونه', 'provider' => 'basalam', 'listing_id' => 777,
    'regular_unit_price' => 11000, 'unit_price' => 10000, 'pack_count' => 1, 'verified_at' => $now - 60];
molavi_domain_tx('reference', static function (SQLite3 $db) use ($raniIdentity, $raniQuote, $now): void {
    molavi_domain_sql($db, "INSERT INTO market_price_lookups(lookup_key,identity_json,state,next_at,checked_at,candidates_json)
        VALUES(?,?,'ready',?,?,?)",
        [molavi_domain_hash($raniIdentity), molavi_domain_json($raniIdentity), $now, $now - 60, molavi_domain_json([$raniQuote])]);
});
molavi_domain_tx('pipeline', static fn(SQLite3 $db) => molavi_domain_auto99_record_override(
    $db, 'rani-1', 'market_pick', 'https://basalam.com/p/777', 'owner:test', $now));
$overriddenTick = molavi_domain_auto99_rule5_tick($now, true, 5);
check_rule5($overriddenTick['adopted'] === [] && ($overriddenTick['skipped']['owner_override'] ?? 0) === 1,
    'the tick surfaces (does not pick) an owner-rejected quote');

// --- promotion-gap fix (2026-12-05, Step-2 slice 1): an EXPIRED regular
// price joins the pick scan exactly like a missing one. Rule 6 fix 2
// already seeds the renewal search for it, but the tick scanned
// records() without $now, so the renewal quote was never adopted.
// Negative control: on pre-fix code this live tick adopts nothing here
// (the expired product is not scanned and holds no disagree/single
// market hold), so the first check below FAILS — proving the harness
// detects the gap. The quote is a Torob page quote (verified='page',
// regular_price_basis 'page_listing') — the Dec 3 design's validated
// supplement quote — proving it becomes a tracked source.
$oldStamp = gmdate('Y-m-d\TH:i:s+00:00', $now - 20 * 86400);
$freshStamp = gmdate('Y-m-d\TH:i:s+00:00', $now - 86400);
$expRow = ['Product Name' => 'رب شیشه چین چین ۸۰۰ گرم', 'Brand' => 'چین چین', 'Variation Type' => '',
    'Weight' => '۸۰۰ گرم', 'Latest Offer ID' => 'exp-offer', 'Consumer Price' => '100000', 'Product ID' => 'exp-1', 'Sale Price' => '50000'];
$curRow = ['Product Name' => 'رب خوشاب ۸۰۰ گرم', 'Brand' => 'خوشاب', 'Variation Type' => '',
    'Weight' => '۸۰۰ گرم', 'Latest Offer ID' => 'cur-offer', 'Consumer Price' => '120000', 'Product ID' => 'cur-1', 'Sale Price' => '60000'];
$GLOBALS['sheets']['Products'][] = array_values($expRow);
$GLOBALS['sheets']['Products'][] = array_values($curRow);
// The Offers sheet needs the full timestamp columns for the evidence
// judgement (14-day clock); short rows map missing columns to ''.
$offerHeaders = ['Offer ID', 'Product Name', 'Consumer Price', 'Actual Price', 'Message Timestamp',
    'Source Timestamp Basis', 'Source Post Updated At', 'Owner Decision ID', 'Owner Decision At'];
$GLOBALS['sheets']['Offers'] = [$offerHeaders,
    ['tea-offer', 'چای بهاران ارل گری ۵۰۰ گرم، ۲۴ عددی', '', '', '', '', '', '', ''],
    ['coffee-offer', 'قهوه بلک تیمز ۴۰ عددی', '', '', '', '', '', '', ''],
    ['rani-offer', 'آبمیوه رانی هلو ۲۴۰ میل', '', '', '', '', '', '', ''],
    ['exp-offer', 'رب شیشه چین چین ۸۰۰ گرم', '100000', '', $oldStamp, 'supplier_channel_update', $oldStamp, '', ''],
    ['cur-offer', 'رب خوشاب ۸۰۰ گرم', '120000', '', $freshStamp, 'supplier_channel_update', $freshStamp, '', '']];
$expIdentity = molavi_domain_market_identity($expRow);
$curIdentity = molavi_domain_market_identity($curRow);
check_rule5(molavi_domain_auto99_market_expired_price($expRow,
    ['Offer ID' => 'exp-offer', 'Consumer Price' => '100000', 'Actual Price' => '',
     'Message Timestamp' => $oldStamp, 'Source Timestamp Basis' => 'supplier_channel_update',
     'Source Post Updated At' => $oldStamp, 'Owner Decision ID' => '', 'Owner Decision At' => ''], $now) === true,
    'the 20-day-old fixture price is expired (14-day clock)');
check_rule5(molavi_domain_auto99_market_expired_price($curRow,
    ['Offer ID' => 'cur-offer', 'Consumer Price' => '120000', 'Actual Price' => '',
     'Message Timestamp' => $freshStamp, 'Source Timestamp Basis' => 'supplier_channel_update',
     'Source Post Updated At' => $freshStamp, 'Owner Decision ID' => '', 'Owner Decision At' => ''], $now) === false,
    'the 1-day-old fixture price is not expired');
$expQuote = ['title' => 'رب شیشه چین چین ۸۰۰ گرم', 'url' => 'https://torob.com/p/11111111-2222-3333-4444-555555555555/x/',
    'merchant' => 'torob', 'provider' => 'torob', 'pack_count' => 1,
    'price' => 70000, 'current_price' => 70000, 'regular_price' => 70000, 'regular_unit_price' => 70000, 'unit_price' => 70000,
    'regular_price_basis' => 'page_listing', 'verified' => 'page', 'verified_at' => $now - 60];
$curQuote = ['title' => 'رب خوشاب ۸۰۰ گرم', 'url' => 'https://torob.com/p/22222222-3333-4444-5555-666666666666/x/',
    'merchant' => 'torob', 'provider' => 'torob', 'pack_count' => 1,
    'price' => 80000, 'current_price' => 80000, 'regular_price' => 80000, 'regular_unit_price' => 80000, 'unit_price' => 80000,
    'regular_price_basis' => 'page_listing', 'verified' => 'page', 'verified_at' => $now - 60];
molavi_domain_tx('reference', static function (SQLite3 $db) use ($expIdentity, $expQuote, $curIdentity, $curQuote, $now): void {
    foreach ([[$expIdentity, [$expQuote]], [$curIdentity, [$curQuote]]] as [$idn, $quotes]) {
        molavi_domain_sql($db, "INSERT INTO market_price_lookups(lookup_key,identity_json,state,next_at,checked_at,candidates_json)
            VALUES(?,?,'ready',?,?,?)",
            [molavi_domain_hash($idn), molavi_domain_json($idn), $now, $now - 60, molavi_domain_json($quotes)]);
    }
});
$renewal = molavi_domain_auto99_rule5_tick($now, false, 5);
$renewedIds = array_column($renewal['adopted'] ?? [], 'product_id');
check_rule5($renewedIds === ['exp-1'],
    'live tick adopts the expired-price product (and only it) from a verified page quote');
$expSource = molavi_domain_market_source_rows()['product:exp-1'] ?? null;
check_rule5(($expSource['url'] ?? '') === 'https://torob.com/p/11111111-2222-3333-4444-555555555555/x/'
    && (int)($expSource['regular_price'] ?? 0) === 70000,
    'the expired-price pick becomes the market source with the page-listing regular price');
check_rule5(!isset(molavi_domain_market_source_rows()['product:cur-1']),
    'no market source is written for the current-price product');
$expMatch = molavi_domain_read('reference', static fn(SQLite3 $db) =>
    molavi_domain_row($db, "SELECT * FROM reference_product_matches WHERE product_id='exp-1' AND source='market'"));
check_rule5($expMatch !== null && ($expMatch['status'] ?? '') === 'active'
    && ($expMatch['match_basis'] ?? '') === 'auto_discovery'
    && (int)($expMatch['regular_price'] ?? 0) === 70000,
    'the expired-price pick becomes the kept market match (active, auto_discovery)');

foreach (glob(MOLAVI_STATE_ROOT.'/*') as $file) unlink($file);
rmdir(MOLAVI_STATE_ROOT);
echo "ALL RULE5 CHECKS PASSED\n";
