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
    extractFunction(shopJs, 'variantQtyValue') + '\n'
    + extractFunction(shopJs, 'variantRowUnit') + '\n'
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
checkTrue(totalNode.textContent.includes('تومان'), 'footer total price shown, no add button');
check(totalNode.hidden, false, 'footer total shown');
checkTrue(totalNode.textContent.includes('۹ عدد'), 'footer total units in Persian digits');
check(rows[2]._lineTotal.hidden, true, 'zero-qty row has no line total');
rows.forEach(row => { row._input.value = '0'; });
check(variantTableTotals(table, { units: {} }), 0, 'totals reset after sequential add');
checkTrue(totalNode.textContent.includes('۰ عدد'), 'footer total zero at empty cart');

// Sequential ordering: add accumulates into qtys and resets steppers.
checkTrue(shopJs.includes('if (next > 0) qtys[id] = next;'),
    'stepper sets real cart qty directly');
checkTrue(shopJs.includes('input.textContent = digits(inCart)'), 'stepper mirrors real cart qty');
checkTrue(shopJs.includes('data-molavi-variant-chip'), 'chip switcher handler');
checkTrue(shopJs.includes('data-molavi-variant-expand'), 'expand handler');
checkTrue(shopJs.includes('paintVariantTables(quote)'), 'paint updates variant badges/prices');
checkTrue(shopJs.includes('applyVariantQty'), 'stepper auto-writes real cart');

// Renderer: chips + table + shared/range price, disabled reason.
checkTrue(rendererPhp.includes('molavi_render_variant_card'), 'variant archive card');
checkTrue(rendererPhp.includes('از '), 'range price از X تا Y');
checkTrue(variantsPhp.includes('molavi_variant_size_value'), 'size ascending sort');
checkTrue(variantsPhp.includes('data-molavi-variant-row-step'), 'per-size step visible');
checkTrue(!shopJs.includes('"از " + toman('), 'JS range single تومان');
checkTrue(variantsPhp.includes('data-molavi-variant-qty'), 'qty stepper per variant');
checkTrue(variantsPhp.includes('molavi_variant_reason_text'), 'disabled rows carry reason');
checkTrue(variantsPhp.includes('molavi-variant-row-copy'), 'price under flavour name');

// CSS: 44px targets, 16px inputs, native dropdown replaced.
checkTrue(/\.molavi-variant-chip \{[^}]*min-height: 44px/.test(css), 'chips 44px');
checkTrue(!css.includes('.molavi-variant-stepper'), 'no lookalike variant stepper CSS');
checkTrue(variantsPhp.includes('<div class="molavi-step">') && variantsPhp.includes('data-molavi-step="-'), 'drawer stepper is site molavi-step markup');
checkTrue(!variantsPhp.includes('data-molavi-variant-add'), 'no add-all button');
checkTrue(css.includes('body.molavi-has-variant-table .variations_form'),
    'native variation dropdown hidden on variant product page');

// Visual fixes (2026-12-14): deduped shopper display, collapsed panel,
// shared price, Persian notices, independent card heights.
const customerCss = read('shop-wp/molavi-shop/customer.css');
checkTrue(customerCss.includes('is-list-view .molavi-variant-flavours'), 'list pill contained');
checkTrue(customerCss.includes('.molavi-reference-label{flex:0 0 auto')
    && customerCss.includes('.molavi-was{display:inline-block;line-height:1.6;overflow:visible;white-space:nowrap}'),
    'was-price never shrinks/clips over toman label, wraps to own line');
checkTrue(customerCss.includes('.molavi-was .molavi-was-digits{text-decoration:line-through')
    && customerCss.includes('.molavi-was .molavi-was-unit{color:#5f6b70;text-decoration:none}')
    && customerCss.includes('.molavi-reference-label{margin-inline-start:0}'),
    'was-price: digits-only strikethrough, toman unstruck, adjacent not far left');
const pricingPhpWas = read('shop-wp/molavi-shop/includes/pricing.php');
checkTrue(pricingPhpWas.includes('function molavi_was_price_html')
    && pricingPhpWas.includes('<s class="molavi-was-digits">')
    && pricingPhpWas.includes('<span class="molavi-was-unit">تومان</span>'),
    'was-price helper strikes digits only');
checkTrue(!read('shop-wp/molavi-shop/molavi-shop.php').includes('<del>'),
    'no del wrapping was-price digits+toman');
checkTrue(shopJs.includes('querySelector(".molavi-was-digits")'),
    'JS repaints was digits only, unit untouched');
checkTrue(css.includes('.molavi-reference-label {\n    flex: 0 0 auto;'),
    'storefront layer: was-price reference label fixed natural width');
checkTrue(customerCss.includes('.molavi-amount{white-space:nowrap}')
    && customerCss.includes('.molavi-variant-price .molavi-amount{white-space:normal}'),
    'amount+toman one line; variant range may wrap');
checkTrue((rendererPhp.match(/molavi-price-pair/g) || []).length === 2
    && rendererPhp.indexOf('molavi-price-pair') < rendererPhp.indexOf('data-molavi-variant-rate')
    && !/molavi-price-meta">\s*<\?php if \(\$shelf/.test(rendererPhp)
    && customerCss.includes('.molavi-price-pair{display:inline-flex')
    && customerCss.includes('.molavi-current-price{flex-direction:column'),
    'price row: current+was adjacent pair, discount pill after, caption alone (grid+list)');
checkTrue(customerCss.includes('.molavi-price-pair{flex:0 0 auto;gap:10px}')
    && customerCss.includes('.molavi-price-pair .molavi-amount{flex:0 0 auto}')
    && customerCss.includes('.molavi-price-pair .molavi-reference-label{font-size:12.5px}')
    && customerCss.includes('min-height:calc(2*1.85em)')
    && customerCss.includes('is-list-view .molavi-card-price{min-height:73px;'),
    'price pair real gap no shrink, readable was, 2-line title reserve, list reserve');
const customerPhp = read('shop-wp/molavi-shop/includes/customer-experience.php');
const mainPhp = read('shop-wp/molavi-shop/molavi-shop.php');
const { variantIdsTotal } = new Function(
    extractFunction(shopJs, 'variantIdsTotal') + '\nreturn { variantIdsTotal };')();
check(variantIdsTotal('11,12,13', { 11: 3, 13: 6 }), 9,
    'in-cart badge sums duplicate ids of one flavour');
check(variantIdsTotal('11', {}), 0, 'badge zero when flavour not in cart');
checkTrue(variantsPhp.includes('molavi_variant_display_rows'), 'display dedupe helper');
checkTrue(!variantsPhp.includes('molavi-variant-duplicate'),
    'no duplicate flag in shopper variant render');
checkTrue(rendererPhp.includes('data-molavi-variant-panel hidden'),
    'chips+qty collapsed behind toggle on card');
checkTrue(shopJs.includes('data-molavi-variant-panel'), 'toggle opens whole panel');
checkTrue(variantsPhp.includes('molavi_variant_display_price'), 'shared display price helper');
checkTrue(rendererPhp.includes('molavi_variant_display_price'), 'card uses shared price');
checkTrue(customerPhp.includes('molavi_variant_display_price'), 'product page uses shared price');
checkTrue(mainPhp.includes('molavi_variant_display_price'), 'price_html uses shared price');
checkTrue(customerPhp.includes('data-molavi-variant-image'), 'product page renders image');
checkTrue(customerPhp.includes('woocommerce_template_single_add_to_cart'),
    'native variation form removed server-side');
checkTrue(customerPhp.includes("'انتخاب %s لازم است.'"), 'required-field error Persian');
checkTrue(shopJs.includes('is a required field'), 'legacy notice translated/deduped in JS');
checkTrue(css.includes('.molavi-product-grid { align-items: stretch; }'),
    'grid cards uniform row height');
checkTrue(customerCss.includes('align-items: stretch'), 'customer grid cards uniform height');
checkTrue(css.includes('margin-top: auto'), 'card control pinned, no stretched blank');
// Bottom-sheet selector (2026-12-14): collapsed card, sheet with
// backdrop/close/Escape, chips+steppers+total+add-all inside it.
checkTrue(rendererPhp.includes('molavi-variant-sheet'), 'bottom-sheet markup on card');
checkTrue(rendererPhp.includes('data-molavi-variant-close'), 'sheet backdrop/close rendered');
checkTrue(rendererPhp.includes('aria-haspopup="dialog"'), 'expand announces dialog');
checkTrue(shopJs.includes('openVariantSheet'), 'sheet open helper');
checkTrue(shopJs.includes('closeVariantSheets'), 'sheet close helper');
checkTrue(shopJs.includes('"Escape"'), 'Escape closes sheet');
checkTrue(css.includes('.molavi-variant-panel { inset: 0; position: fixed;'),
    'sheet panel is fixed overlay, not inline expansion');
checkTrue(css.includes('max-height: 92dvh'), 'sheet capped, scrolls internally');
checkTrue(css.includes('env(safe-area-inset-bottom)'), 'sheet clears phone safe area');
checkTrue(css.includes('letter-spacing: normal'), 'price digits normal letter-spacing');
checkTrue(css.includes('object-fit: contain'), 'card images not cropped');
checkTrue(css.includes('.molavi-result-label { display: inline; }'),
    'result count label never truncated away');

// Strict round 2: chip visible, contained was, Persian qty/reviews,
// rating gettext, minus disabled, sellable-only alt, workbench flag.
checkTrue(rendererPhp.includes('data-molavi-variant-deal'), 'max-discount chip on variant card');
checkTrue(css.includes('.molavi-card-photo .molavi-deal') && css.includes('visibility: visible'),
    'max-discount chip visible opposite heart');
checkTrue(css.includes('.molavi-reference-label') && css.includes('overflow: hidden'),
    'strikethrough contained inside card');
checkTrue(variantsPhp.includes('molavi_digits((string) $inCart)') && variantsPhp.includes('<b data-molavi-variant-qty>'),
    'site molavi-step qty element displays real cart qty in Persian digits');
checkTrue(shopJs.includes('variantQtyValue') && shopJs.includes('input.textContent = digits(next)'),
    'qty stepper writes Persian digits');
checkTrue(shopJs.includes('minus.disabled = qty < 1'), 'minus disabled at zero');
checkTrue(variantsPhp.includes("$inCart > 0 ? '' : ' disabled'"),
    'minus rendered disabled at zero');
checkTrue(customerPhp.includes('woocommerce_product_tabs')
    && customerPhp.includes('دیدگاه‌ها'), 'reviews tab Persian count');
checkTrue(customerPhp.includes('woocommerce_display_product_attributes')
    && customerPhp.includes("'، '"), 'specs list Persian commas');
checkTrue(customerPhp.includes("'Rate&hellip;'=>'امتیاز بدهید…'")
    && customerPhp.includes("'Perfect'=>'عالی'")
    && customerPhp.includes("'Very poor'=>'خیلی ضعیف'"), 'rating options Persian');
checkTrue(variantsPhp.includes('molavi_variant_image_alt')
    && variantsPhp.includes('های قابل خرید'), 'alt lists sellable flavours only');
const ownerDashboardJs = read('shop-wp/molavi-shop/includes/owner-dashboard.js');
checkTrue(ownerDashboardJs.includes('عکس مشترک گروه'), 'shared-photo mismatch flagged in workbench');
checkTrue(shopJs.includes('setTimeout(sync, 350)'), 'auto-cart debounced sync');

// Real-cart truthfulness: no fake «added» state.
checkTrue(shopJs.includes('pendingVariantAdd'), 'variant add tracked until cart confirms');
checkTrue(shopJs.includes('row.input.textContent = digits(row.qty)'),
    'failed add restores stepper quantities');
checkTrue(shopJs.includes('سبد به\\u200cروز شد'), 'success status ZWNJ explicit, only after server confirms');
checkTrue(!shopJs.includes('بهروز'), 'no بهروز typo without ZWNJ');
checkTrue(shopJs.includes('lastQuote.lines'), 'basket rows fall back to quote lines');
const pricingPhpCart = read('shop-wp/molavi-shop/includes/pricing.php');
checkTrue(pricingPhpCart.includes('molavi_cart_qty($product->get_id()) === $qty'),
    'PHP verifies real cart holds the line before success');
checkTrue(pricingPhpCart.includes("'failed' => $failed"),
    'endpoint errors when a requested line did not enter cart');
checkTrue(pricingPhpCart.includes('woocommerce_update_product_variation'),
    'catalog transient invalidated on variation save');

if (failures.length) {
    console.error('FAIL\n' + failures.join('\n'));
    process.exit(1);
}

// Strict re-inspection fixes (2026-12-14).
checkTrue(css.includes('grid-area: control'), 'variant button in control area, bottom');
checkTrue(css.includes('.molavi-variant-flavours'), 'flavour dots + pill styled');
checkTrue(rendererPhp.includes('molavi_render_variant_flavour_pill'), 'card renders flavour pill');
checkTrue(variantsPhp.includes('molavi_variant_flavour_color'), 'flavour dot colours');
checkTrue(rendererPhp.includes('data-molavi-variant-rate'), 'discount chip on variant card');
checkTrue(!rendererPhp.includes('حداقل خرید هر'), 'no minimum line on variant card');
checkTrue(!variantsPhp.includes('data-molavi-variant-step-note'), 'no dialog step explanation');
checkTrue(variantsPhp.includes('molavi-variant-auto-note'), 'auto-cart note, no add button');
checkTrue(!variantsPhp.includes('افزودن همه (۰ عدد)'), 'no zero-count add-all wording');
checkTrue(!shopJs.includes('افزودن همه'), 'no add-all wording in JS');
checkTrue(shopJs.includes('totalNode.hidden = false'), 'dialog total visible at zero');
checkTrue(!rendererPhp.includes('molavi_render_variant_chips($product'),
    'no dead chips in sheet');
checkTrue(!customerPhp.includes('molavi_render_variant_chips($product'),
    'no dead chips on product page');
checkTrue(customerPhp.includes('woocommerce_template_single_meta'),
    'raw SKU/category meta removed');
checkTrue(css.includes('translate(-50%, -50%)'), 'desktop sheet centred');
checkTrue(css.includes('@media (max-width: 760px)'), 'phone bottom-sheet rules');
checkTrue(shopJs.includes('button.disabled=accountBusy;'),
    'favourite hearts not disabled waiting for account');
checkTrue(shopJs.includes('if(customerId)accountRequest();'),
    'account read starts in background for hearts');
checkTrue(mainPhp.includes("'.' => '٫'"), 'Persian decimal separator');
checkTrue(shopJs.includes('.replace(/\\./g, "٫")'), 'JS Persian decimal separator');

// Percent decimal separator: real percent()+digits() from shop.js.
const { percent } = new Function(
    extractFunction(shopJs, 'digits') + '\n'
    + extractFunction(shopJs, 'percent') + '\nreturn { percent };')();
check(percent(0.203), '۲۰٫۳٪', 'JS percent uses Persian decimal separator');
check(percent(0.2), '۲۰٪', 'JS percent whole number has no separator');
checkTrue(!percent(0.203).includes('.'), 'JS percent has no Latin dot');
const pricingPhp = read('shop-wp/molavi-shop/includes/pricing.php');
checkTrue(pricingPhp.includes("number_format($percent, 1, '٫', '')"),
    'PHP percent uses Persian decimal separator');
const ownerWorkflowsJs = read('shop-wp/molavi-shop/includes/owner-workflows.js');
checkTrue(!/toFixed\([0-9]\)\}٪/.test(ownerWorkflowsJs),
    'owner workflows percent has no Latin-dot toFixed');

checkTrue(css.includes('DESIGN TOKENS'), 'design tokens documented');
checkTrue(!css.includes('.molavi-variant-expand') && !customerCss.includes('.molavi-variant-expand'), 'no duplicate expand CSS, pure molavi-add');
checkTrue(customerCss.includes('body.molavi-site-page .molavi-variant-add{background:#294b40'), 'customer layer harmonised');
checkTrue(css.includes('background: #f7faf6; border: 1px solid #dbe5dc'), 'stepper reuses step well');

// Final harmony (2026-12-14).
checkTrue(!css.includes('.molavi-variant-stepper'),
    'selector stepper is site molavi-step (ltr in shop.css)');
checkTrue(!customerCss.includes('.molavi-variant-stepper'),
    'customer layer no lookalike stepper');
checkTrue(css.includes('.molavi-variant-sheet-head .molavi-variant-sheet-price'),
    'sheet header price full-width line');
checkTrue(rendererPhp.includes('molavi-variant-sheet-price'), 'sheet price class rendered');
checkTrue(rendererPhp.includes('molavi-card-step-help'), 'info beside step on variant card');
checkTrue(!rendererPhp.includes('molavi-reference-caption'),
    'crossed price unlabelled like neighbours');
checkTrue(customerCss.includes('.molavi-bline .molavi-step{background:#f7faf6'),
    'drawer stepper pale-green fill like selector');
checkTrue(css.includes('.molavi-store-basket .molavi-bline .molavi-step'),
    'drawer stepper fill in storefront layer');

checkTrue(rendererPhp.includes('class="molavi-add" data-molavi-variant-expand') && !rendererPhp.includes('molavi-add molavi-variant-expand'),
    'selector button is exact site molavi-add component');
checkTrue(css.includes('height: 64px; min-height: 64px'),
    'variant row fixed height, no layout snap');
checkTrue(shopJs.includes('variantPendingRows'),
    'truthful rollback state for auto-cart');

if (failures.length) {
    console.error('FAIL\n' + failures.join('\n'));
    process.exit(1);
}

checkTrue(shopJs.includes('data-molavi-basket-variant-edit'), 'combined basket line edit button');
checkTrue(shopJs.includes('تاش '), 'combined basket breakdown wording');
checkTrue(shopJs.includes('molavi-bline-variant'), 'combined basket line class');
checkTrue(shopJs.includes('data-variant-members') && shopJs.includes('class="molavi-trash" data-molavi-clear'),
    'combined basket line carries site trash removing all flavours');
checkTrue(shopJs.includes('trashBtn.hidden = qty < 1'),
    'selector trash appears only when flavour in cart, like site card');
checkTrue(customerCss.includes('.molavi-variant-row .molavi-trash[hidden]{display:grid!important;visibility:hidden'),
    'qty-0 trash reserves space, stepper never shifts');
checkTrue(customerCss.includes('.molavi-variant-row .molavi-step{height:36px}')
    && customerCss.includes('.molavi-variant-row .molavi-trash{flex:0 0 30px;height:36px;width:30px}'),
    'selector stepper/trash match site card-control dimensions');
checkTrue(shopJs.includes('function variantIdentity') && shopJs.includes('catalog[id]'),
    'basket grouping identity falls back to catalog/DOM during pending re-add');
checkTrue(shopJs.includes('variantGroups[vpid].length >= 1'),
    'combined line holds even for a single flavour, no transient split');
checkTrue(shopJs.includes('variantUnitFallback'),
    'pending flavour totals use selector unit before server quote returns');
checkTrue(shopJs.includes('molavi-variant-sheet-price') && shopJs.includes('sheetPrice.textContent'),
    'selector header price repaints with quote like rows');
checkTrue(shopJs.includes('data-molavi-variant-incart') && shopJs.includes('familyTotal'),
    'card button shows in-cart family count');
checkTrue(customerCss.includes('.molavi-basket-lines{flex:0 1 auto;min-height:0}'),
    'phone basket lines do not stretch into empty area');
checkTrue(customerCss.includes('.molavi-add[data-molavi-variant-expand]{box-sizing:border-box;flex-wrap:nowrap')
    && customerCss.includes('max-width:100%;overflow:hidden')
    && customerCss.includes('>span:not(.molavi-variant-chip-badge){flex:0 1 auto;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'),
    'variant button contained: label shrinks ellipsis, never protrudes/clips icon');
checkTrue(customerCss.includes('.molavi-variant-chip-badge{display:inline-flex;align-items:center;justify-content:center;flex:0 0 auto;min-width:20px;white-space:nowrap'),
    'in-cart badge count-only nowrap pill inside button');
checkTrue(shopJs.includes('badge.textContent = digits(familyTotal)')
    && shopJs.includes('badge.setAttribute("aria-label", "در سبد: "'),
    'badge count only, full در سبد text in aria-label/title');
checkTrue(customerCss.includes('.molavi-add[data-molavi-variant-expand]{height:38px;min-height:38px}'),
    'variant button height equals neighbour add buttons both states');
console.log(`VARIANT_STOREFRONT_JS PASS ${count} checks`);
