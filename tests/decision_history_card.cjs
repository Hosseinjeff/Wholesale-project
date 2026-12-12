// Slice B card harness: sparkline geometry + judgment UI needles.
// Run: node tests/decision_history_card.cjs
'use strict';
const fs = require('fs');
const path = require('path');
const repoRoot = path.join(__dirname, '..');
const read = p => fs.readFileSync(path.join(repoRoot, p), 'utf8');
const src = read('shop-wp/molavi-shop/includes/owner-dashboard.js');
const css = read('shop-wp/molavi-shop/includes/owner-dashboard.css');
const workflows = read('shop-wp/molavi-shop/includes/owner-workflows.js');
const api = read('shop-wp/molavi-shop/includes/owner-browser-api.php');

let count = 0; const failures = [];
function check(actual, expected, label) {
    count++;
    if (JSON.stringify(actual) !== JSON.stringify(expected))
        failures.push(`${label} — actual: ${JSON.stringify(actual)} expected: ${JSON.stringify(expected)}`);
}
function checkTrue(actual, label) { check(Boolean(actual), true, label); }

function extractFunction(source, name) {
    const start = source.indexOf(`        function ${name}(`);
    if (start < 0) throw new Error('function not found: ' + name);
    const open = source.indexOf('{', source.indexOf(')', start));
    let depth = 0, quote = null, escaped = false;
    for (let j = open; j < source.length; j++) {
        const ch = source[j];
        if (quote) {
            if (escaped) escaped = false;
            else if (ch === '\\') escaped = true;
            else if (ch === quote) quote = null;
            continue;
        }
        if (ch === "'" || ch === '"' || ch === '`') { quote = ch; continue; }
        if (ch === '{') depth++;
        else if (ch === '}' && --depth === 0) return source.slice(start, j + 1);
    }
    throw new Error('unbalanced braces in ' + name);
}
const { historySparklinePoints } = new Function(
    extractFunction(src, 'historySparklinePoints') + '\nreturn { historySparklinePoints };')();

check(historySparklinePoints([], 280, 56), [], 'empty sparkline');
const points = historySparklinePoints([
    { at: 300, value: 120, tombstoned: true },
    { at: 100, value: 100 },
    { at: 200, value: 110 },
    { at: 0, value: 999 },
    { at: 400, value: 0 },
], 280, 56);
check(points.map(p => p.value), [100, 110, 120], 'sparkline chronological, invalid dropped');
check(points.map(p => p.tombstoned), [false, false, true], 'tombstone point kept visible');
checkTrue(points[0].x < points[1].x && points[1].x < points[2].x, 'sparkline x increasing');
checkTrue(points[0].y > points[2].y, 'higher price is higher on chart');
const flat = historySparklinePoints([{ at: 1, value: 50 }, { at: 2, value: 50 }], 280, 56);
check(flat.map(p => p.y), [28, 28], 'flat series centered, no NaN');

for (const needle of ['سابقهٔ تصمیم و قیمت', 'چرا این قیمت', 'تأیید', 'قیمت غلط',
    'استخراج غلط', 'منبع ناموثق', 'اصلاح دستی', 'نشان‌های تصمیم',
    'قیمت منتشرشده مستقیم عوض نمی‌شود', 'decisionHistorySection(product)']) {
    checkTrue(src.includes(needle), `dashboard needle: ${needle}`);
}
checkTrue(!src.includes('innerHTML'), 'no innerHTML in dashboard (XSS discipline)');
for (const needle of ['.md-history-judge{min-height:44px', '.md-history-summary{min-height:44px',
    '.md-history-tombstoned']) {
    checkTrue(css.includes(needle), `css needle: ${needle}`);
}
checkTrue(workflows.includes('readProductHistory') && workflows.includes('judgeObservation')
    && workflows.includes('/pipeline/product-history'), 'workflow hooks wired');
checkTrue(api.includes("'/pipeline/product-history'")
    && api.includes('molavi_price_judgment:')
    && api.includes('wp_verify_nonce($judgeNonce'), 'endpoint owner+per-observation nonce');
checkTrue(api.indexOf('molavi_reference_owner()') < api.indexOf("'/pipeline/product-history'"),
    'owner check precedes history handler');

// Calm workbench (20:21): default closed except primary, persisted,
// back-to-top 44px after scroll, reduced-motion aware.
const { sectionDefaultOpen } = new Function(
    extractFunction(src, 'sectionDefaultOpen') + '\nreturn { sectionDefaultOpen };')();
check(sectionDefaultOpen(false, null), false, 'non-primary section default closed');
check(sectionDefaultOpen(true, null), true, 'primary section default open');
check(sectionDefaultOpen(false, true), true, 'persisted open wins');
check(sectionDefaultOpen(true, false), false, 'persisted closed wins over primary');
for (const needle of ['bindPersistedSection(panel,\'matrix\',false)',
    "bindPersistedSection(conflictSection,'message-conflicts',false)",
    'md-back-to-top', 'بازگشت به بالا', 'prefers-reduced-motion',
    'window.scrollY<600', 'localStorage.setItem(sectionStoreKey']) {
    checkTrue(src.includes(needle), `ux needle: ${needle}`);
}
checkTrue(css.includes('.md-back-to-top{position:fixed;inset-inline-end:16px')
    && css.includes('width:44px;height:44px'), 'back-to-top floating 44px RTL-safe');

if (failures.length) {
    console.error(failures.join('\n'));
    console.error(`DECISION_HISTORY_CARD FAIL ${failures.length}/${count}`);
    process.exit(1);
}
console.log(`DECISION_HISTORY_CARD PASS ${count} FAIL 0`);
