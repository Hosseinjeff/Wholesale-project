// Variant storefront UI (2026-12-14): chips, expandable table, one
// add-to-cart for all qty>0 rows, sequential ordering badges.
// Extracts the real totals function from shop.js; structural checks for
// the handlers/CSS. Run: node tests/variant_storefront.cjs
'use strict';
const fs = require('fs');
const path = require('path');
const repoRoot = path.join(__dirname, '..');
const read = p => fs.readFileSync(path.join(repoRoot, p), 'utf8');
const shopJs = read('shop-wp/molavi-shop/shop.js');
const css = read('shop-wp/molavi-shop/storefront.css');
const variantsPhp = read('shop-wp/molavi-shop/includes/variants.php');
const rendererPhp = read('shop-wp/molavi-shop/includes/storefront-renderer.php');

let count = 0; const failures = [];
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

const digits = v => String(v).replace(/[0-9]/g, c => '۰۱۲۳۴۵۶۷۸۹'[c]);
const toman = v => digits(Number(v).toLocaleString('en-US').replace(/,/g, '٬')) + ' تومان';
const { variantTableTotals } = new Function('digits', 'toman', 'lastQuote',
    extractFunction(shopJs, 'variantRowUnit') + '\n'
    + extractFunction(shopJs, 'variantTableTotals')
    + '\nreturn { variantTableTotals };')(digits, toman, { units: {} });

function fakeRow(id, unit, qty) {
    const input = { value: String(qty) };
    const lineTotal = { hidden: true, textContent: '' };
    return {
        getAttribute: name => ({ 'data-product': String(id), 'data-unit': String(unit) })[name] || null,
        querySelector: sel => sel.includes('qty') ? input : lineTotal,
        _input: input, _lineTotal: lineTotal,
    };
}
const rows = [fakeRow(11, 89425, 3), fakeRow(12, 89425, 6), fakeRow(13, 89425, 0)];
const totalNode = { hidden: true, textContent: '' };
const addButton = { disabled: true };
const table = {
    querySelectorAll: () => rows,
    querySelector: sel => sel.includes('total') ? totalNode : addButton,
};
check(variantTableTotals(table, { units: { 11: 89425, 12: 89425, 13: 89425 } }), 9,
    'multi-variant totals sum every qty>0 row');
check(addButton.disabled, false, 'one add enabled when any row qty>0');
check(totalNode.hidden, false, 'footer total shown');
checkTrue(totalNode.textContent.includes('۹ عدد'), 'footer total units in Persian digits');
check(rows[2]._lineTotal.hidden, true, 'zero-qty row has no line total');
rows.forEach(row => { row._input.value = '0'; });
check(variantTableTotals(table, { units: {} }), 0, 'totals reset after sequential add');
check(addButton.disabled, true, 'add disabled at zero total');

// Sequential ordering: add accumulates into qtys and resets steppers.
checkTrue(shopJs.includes('qtys[id] = (Number(qtys[id]) || 0) + qty'),
    'variant add accumulates (sequential, no lockout)');
checkTrue(shopJs.includes('qtyInput.value = "0"'), 'steppers reset after add');
checkTrue(shopJs.includes('data-molavi-variant-chip'), 'chip switcher handler');
checkTrue(shopJs.includes('data-molavi-variant-expand'), 'expand handler');
checkTrue(shopJs.includes('paintVariantTables(quote)'), 'paint updates variant badges/prices');
checkTrue(shopJs.includes('"در سبد: "'), 'in-cart badge text');

// Renderer: chips + table + shared/range price, disabled reason.
checkTrue(rendererPhp.includes('molavi_render_variant_card'), 'variant archive card');
checkTrue(rendererPhp.includes('از '), 'range price از X تا Y');
checkTrue(variantsPhp.includes('data-molavi-variant-qty'), 'qty stepper per variant');
checkTrue(variantsPhp.includes('molavi_variant_reason_text'), 'disabled rows carry reason');
checkTrue(variantsPhp.includes('در سبد:'), 'server in-cart badge');

// CSS: 44px targets, 16px inputs, native dropdown replaced.
checkTrue(/\.molavi-variant-chip \{[^}]*min-height: 44px/.test(css), 'chips 44px');
checkTrue(/\.molavi-variant-stepper button \{[^}]*min-width: 44px/.test(css), 'stepper buttons 44px');
checkTrue(/\.molavi-variant-stepper input \{[^}]*font-size: 16px/.test(css), 'stepper input 16px');
checkTrue(/\.molavi-variant-add \{[^}]*min-height: 44px/.test(css), 'add button 44px');
checkTrue(css.includes('body.molavi-has-variant-table .variations_form'),
    'native variation dropdown hidden on variant product page');

if (failures.length) {
    console.error('FAIL\n' + failures.join('\n'));
    process.exit(1);
}
console.log(`VARIANT_STOREFRONT_JS PASS ${count} checks`);
