// Variant V2 workbench group card + phone-width CSS + README cleanup.
// Extracts the real grouping functions from owner-dashboard.js by brace
// matching; no browser, no jsdom. Run: node tests/variant_v2_workbench.cjs
'use strict';
const fs = require('fs');
const path = require('path');
const repoRoot = path.join(__dirname, '..');
const read = p => fs.readFileSync(path.join(repoRoot, p), 'utf8');
const src = read('shop-wp/molavi-shop/includes/owner-dashboard.js');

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
const normalize = value => String(value || '').normalize('NFKC').toLocaleLowerCase('fa')
    .replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').replace(/[۰-۹]/g, c => '۰۱۲۳۴۵۶۷۸۹'.indexOf(c))
    .replace(/[٠-٩]/g, c => '٠١٢٣٤٥٦٧٨٩'.indexOf(c)).replace(/[\s\u200c]+/g, ' ').trim();
const kindLine = src.match(/const variantKindNorm = [^\n]+/)[0];
const pieces = ['variantIdentity', 'variantUnits', 'variantPriceMode']
    .map(name => extractFunction(src, name));
const { variantIdentity, variantUnits, variantPriceMode } = new Function(
    'normalize', kindLine + '\n' + pieces.join('\n')
    + '\nreturn { variantIdentity, variantUnits, variantPriceMode };')(normalize);

const product = (name, status = {}, channel = '@supplier') =>
    ({ key: 'product:' + name, name, channel, status });

// موکوکوکو dedupe proof shape: 5 published flavours, equal supplier
// price, sheet group columns empty -> ONE derived group card, and the
// price mode stays نامشخص (equal prices do not prove shared).
const flavours = ['انبه', 'توت فرنگی', 'طالبی', 'هندوانه', 'پرتقال'];
const mokokoko = flavours.map(label => product(
    `آبمیوه شیشه ای موکوکوکو(تیکه نارگیل) طعم ${label}`, { supplier_price: 55000 }));
const units = variantUnits(mokokoko);
check(units.length, 1, 'موکوکوکو 5 flavours present as ONE group card');
check(units[0].group.members.length, 5, 'group card holds all 5 variants');
check(units[0].group.members[0].id.base, 'آبمیوه شیشه ای موکوکوکو(تیکه نارگیل)', 'base name derived');
check(units[0].group.members[0].id.derived, true, 'grouping marked derived (no sheet write)');
check(variantPriceMode(units[0].group.members), 'نامشخص', 'equal prices do not prove هم‌قیمت');

// Differing supplier prices prove per-variant pricing.
const differing = ['عطری', 'ساده'].map((label, i) => product(
    `چای شهرزاد طعم ${label}`, { supplier_price: i ? 680000 : 780000 }));
check(variantPriceMode(variantUnits(differing)[0].group.members), 'قیمت متفاوت',
    'differing prices show قیمت متفاوت');

// Sheet group columns win, incl. recorded shared price mode.
const sheet = ['انبه', 'انار'].map(label => product(`آبمیوه سون طعم ${label}`, {
    variant_group_id: 'g1', base_name: 'آبمیوه سون', variant_kind: 'طعم',
    variant_label: label, price_mode: 'shared', supplier_price: 18500 }));
const sheetUnits = variantUnits(sheet);
check(sheetUnits.length, 1, 'sheet group id groups');
check(sheetUnits[0].group.members[0].id.derived, false, 'sheet group not derived');
check(variantPriceMode(sheetUnits[0].group.members), 'هم‌قیمت', 'sheet shared mode shows هم‌قیمت');

// Duplicate label: never hide a card behind a group (needs dedupe).
const dup = [product('آبمیوه موکوکوکو طعم انبه'), product('آبمیوه موکوکوکو طعم انبه'),
    product('آبمیوه موکوکوکو طعم انار')];
dup[1].key = 'product:dup2';
check(variantUnits(dup).filter(u => u.group).length, 0, 'duplicate label blocks grouping');

// Mixed assortment / unnamed count / single variant never group.
check(variantIdentity(product('آدامس کیکس مکس در ۴ طعم جور')), null, 'جور assortment not grouped');
check(variantIdentity(product('رانی در ۴ طعم')), null, 'unnamed count not grouped');
check(variantUnits([product('آبمیوه سون طعم انبه')]).filter(u => u.group).length, 0,
    'single variant stays a single card');

// Size family: same channel + title, distinct volume labels.
const sizes = ['1.5 لیتر', '500 میل', '330 میل'].map((volume, i) =>
    product('نوشیدنی آلوورا', { volume, supplier_price: [105000, 60000, 50000][i] }));
sizes.forEach((p, i) => { p.key = 'product:size' + i; });
const sizeUnits = variantUnits(sizes);
check(sizeUnits.length, 1, 'size family groups as one card');
check(sizeUnits[0].group.members[0].id.kind, 'سایز', 'size kind');
check(variantPriceMode(sizeUnits[0].group.members), 'قیمت متفاوت', 'size prices differ');

// Group card is stacked rows, not a table; per-variant card reuse.
checkTrue(src.includes('md-variant-rows') && !src.includes("el('table'"), 'group card uses stacked rows, no table');
checkTrue(src.includes('باز کردن کارت این نوع'), 'per-variant card toggle exists');
checkTrue(src.includes('گروه‌بندی نمایشی از نام کالا؛ هنوز در شیت ثبت نشده است'),
    'derived grouping is labelled as not in the sheet');

// Phone-width CSS: 44px targets, 16px inputs, cascade trap beaten.
const dashCss = read('shop-wp/molavi-shop/includes/owner-dashboard.css');
const flowCss = read('shop-wp/molavi-shop/includes/owner-workflows.css');
for (const needle of ['.md-scope{min-height:44px', '.md-link{display:inline-flex;align-items:center;min-height:44px',
    '.md-card-header>.md-select-product{flex-basis:44px', 'scroll-margin-top:100px',
    'font-size:16px', '.md-table-scroll {overflow-x:auto'])
    checkTrue(dashCss.includes(needle), 'dashboard CSS has ' + needle);
for (const needle of ['details > summary { min-height:44px',
    '.molavi-market-choice { min-height:44px', '.molavi-source-thumbnail { flex-basis:44px'])
    checkTrue(flowCss.includes(needle), 'workflows CSS has ' + needle);
checkTrue(flowCss.lastIndexOf('.molavi-reextract-actions) > button { min-height:44px')
    > flowCss.lastIndexOf('min-height:2.45rem'),
    'phone block beats the 2.45rem cascade trap (later in file)');

// Widefat tables wrapped for horizontal scroll in all three renderers.
for (const file of ['clearance-pricing.php', 'inventory-management.php', 'pipeline-holds.php']) {
    const php = read('shop-wp/molavi-shop/includes/' + file);
    const opens = (php.match(/md-table-scroll/g) || []).length;
    const tables = (php.match(/<table class="widefat/g) || []).length;
    check(opens, tables, file + ' wraps every widefat table');
    check((php.match(/<\/tbody><\/table><\/div>/g) || []).length, tables,
        file + ' closes every table wrapper');
}

// README: deleted files are not referenced.
const readme = read('README.md');
for (const dead of ['channel_to_sheets.py', 'webhook_bot.py', 'demo_forwarding.py', 'channels/', 'sheets/'])
    checkTrue(!readme.includes(dead), 'README does not mention ' + dead);

if (failures.length) {
    console.log(`FAIL ${failures.length}/${count}\n` + failures.join('\n'));
    process.exit(1);
}
console.log(`PASS ${count} checks`);
