// Variant V1 workbench (JS side): AI-review grouping relaxes price/stock/
// reason, prefers the sheet Variant Group ID, header wording names the
// price mode (هم‌قیمت / قیمت متفاوت / نامشخص), per-variant price fields
// exist, طرح/سایز regexes are present, and the three href sinks are
// https-only. Extracts the real grouping functions from owner-workflows.js
// by brace matching; no browser, no jsdom.
// Run: node tests/variant_v1_workbench.cjs
'use strict';
const fs = require('fs');
const path = require('path');

const repoRoot = path.join(__dirname, '..');
const src = fs.readFileSync(
    path.join(repoRoot, 'shop-wp', 'molavi-shop', 'includes', 'owner-workflows.js'), 'utf8');

let count = 0;
const failures = [];
function check(actual, expected, label) {
    count++;
    if (JSON.stringify(actual) !== JSON.stringify(expected))
        failures.push(`${label} — actual: ${JSON.stringify(actual)} expected: ${JSON.stringify(expected)}`);
}
function checkTrue(actual, label) { check(Boolean(actual), true, label); }

function extractFunction(source, name) {
    const start = source.indexOf(`    function ${name}(`);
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

const pieces = ['normalizedAiInteger', 'cleanAiVariantToken', 'splitAiVariantValues',
    'normalizeAiVariant', 'aiProductAttributes', 'aiVariantBaseName',
    'aiCaseGroupTerms', 'groupAiVariantCases'].map(name => extractFunction(src, name));
const { groupAiVariantCases, aiCaseGroupTerms } = new Function(
    pieces.join('\n') + '\nreturn { groupAiVariantCases, aiCaseGroupTerms };')();

const base = {
    channel: '@supplier', message_id: '7', batch_id: 'b1', source_channel: 'telegram',
    product_name: 'چای شهرزاد طعم عطری', variation_type: 'عطری', variant_label: 'عطری',
    sheet_variant_group_id: 'g1', sale_price: 780000, reason: 'a',
    stock_status: 'Available', case_id: 'c1',
};
const sibling = {
    ...base, case_id: 'c2', product_name: 'چای شهرزاد طعم ساده',
    variation_type: 'ساده', variant_label: 'ساده', sale_price: 680000,
    reason: 'b', stock_status: 'Out of Stock',
};

// Sheet group: different price/stock/reason still one group case.
check(groupAiVariantCases([base, sibling]).map(g => g.length), [2],
    'sheet group keeps different-price siblings together');
// Same sheet group id in another message must not merge.
check(groupAiVariantCases([base, { ...sibling, message_id: '8' }]).map(g => g.length),
    [1, 1], 'sheet group scoped to same message');
// Legacy fallback: price/stock/reason are not grouping terms.
const legacyA = { ...base, sheet_variant_group_id: '' };
const legacyB = { ...sibling, sheet_variant_group_id: '' };
check(groupAiVariantCases([legacyA, legacyB]).map(g => g.length), [2],
    'legacy fallback groups despite price/stock/reason');
checkTrue(!aiCaseGroupTerms(base).includes('780000'), 'group terms exclude price');
// Ambiguous layout: sheet group with a missing price still groups.
check(groupAiVariantCases([base, { ...sibling, sale_price: '' }]).map(g => g.length), [2],
    'sheet group tolerates a missing variant price');
// Duplicate labels never group.
check(groupAiVariantCases([base, { ...sibling, variation_type: 'عطری', variant_label: 'عطری' }])
    .map(g => g.length), [1, 1], 'duplicate labels stay separate');

// Header wording + per-variant fields + kind regexes (static, rendered card
// is covered by the browser harness on staging).
for (const needle of ['هم‌قیمت', 'قیمت متفاوت', 'نامشخص', 'variantPriceMode',
    'molavi-ai-variant-price-fields', 'sale_price_${row.case_id}',
    'طرح|تم|سایز']) {
    checkTrue(src.includes(needle), `owner-workflows contains ${needle}`);
}
// https-only href guards at the three sinks.
checkTrue(!src.includes('sourceLink.href = String(relatedDecision.source_post_url)'),
    'conflict source link guarded');
checkTrue(!src.includes('link.href=result.url'), 'Rezvan result link guarded');
checkTrue(src.includes("if (parsed.protocol === 'https:') url = parsed"),
    'market quote link guarded');

if (failures.length) {
    console.log(`FAIL ${failures.length}/${count}\n` + failures.join('\n'));
    process.exit(1);
}
console.log(`PASS ${count} checks`);
