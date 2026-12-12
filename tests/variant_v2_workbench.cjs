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

// Partial shared evidence never proves هم‌قیمت: one member recorded
// shared, the rest blank, equal prices -> نامشخص.
const partialShared = ['انبه', 'انار', 'هلو'].map((label, i) => product(`آبمیوه سون طعم ${label}`, {
    variant_group_id: 'g2', base_name: 'آبمیوه سون', variant_kind: 'طعم',
    variant_label: label, price_mode: i === 0 ? 'shared' : '', supplier_price: 18500 }));
check(variantPriceMode(variantUnits(partialShared)[0].group.members), 'نامشخص',
    'partial shared evidence stays نامشخص, never هم‌قیمت');

// Recorded shared contradicted by visibly differing prices is a
// conflict badge, never هم‌قیمت.
const sharedDiffering = ['انبه', 'انار'].map((label, i) => product(`آبمیوه سون طعم ${label}`, {
    variant_group_id: 'g3', base_name: 'آبمیوه سون', variant_kind: 'طعم',
    variant_label: label, price_mode: 'shared', supplier_price: i ? 19500 : 18500 }));
check(variantPriceMode(variantUnits(sharedDiffering)[0].group.members), 'تعارض قیمت',
    'shared record vs differing prices shows تعارض قیمت');
// Same for a shared record beside a per-variant record.
const sharedPerVariant = ['انبه', 'انار'].map((label, i) => product(`آبمیوه سون طعم ${label}`, {
    variant_group_id: 'g4', base_name: 'آبمیوه سون', variant_kind: 'طعم',
    variant_label: label, price_mode: i ? 'per_variant' : 'shared', supplier_price: 18500 }));
check(variantPriceMode(variantUnits(sharedPerVariant)[0].group.members), 'تعارض قیمت',
    'shared record vs per-variant record shows تعارض قیمت');
// Every member recorded shared with a missing price still هم‌قیمت
// (complete recorded evidence, nothing visibly differing).
const sharedMissingPrice = ['انبه', 'انار'].map((label, i) => product(`آبمیوه سون طعم ${label}`, {
    variant_group_id: 'g5', base_name: 'آبمیوه سون', variant_kind: 'طعم',
    variant_label: label, price_mode: 'shared', supplier_price: i ? '' : 18500 }));
check(variantPriceMode(variantUnits(sharedMissingPrice)[0].group.members), 'هم‌قیمت',
    'all-shared with one missing price stays هم‌قیمت');

// Sheet group key carries the channel: same group id, two suppliers,
// never one card.
const crossChannel = [
    product('آبمیوه سون طعم انبه', { variant_group_id: 'g6', base_name: 'آبمیوه سون',
        variant_kind: 'طعم', variant_label: 'انبه' }, '@supplier-a'),
    product('آبمیوه سون طعم انار', { variant_group_id: 'g6', base_name: 'آبمیوه سون',
        variant_kind: 'طعم', variant_label: 'انار' }, '@supplier-b')];
check(variantUnits(crossChannel).filter(u => u.group).length, 0,
    'same sheet group id across channels does not group');
check(variantUnits(crossChannel).length, 2, 'cross-channel rows stay individual cards');

// Base/kind mismatch inside one sheet group: refuse to merge.
const baseMismatch = ['انبه', 'انار'].map((label, i) => product(`کالا طعم ${label}`, {
    variant_group_id: 'g7', base_name: i ? 'آبمیوه رانی' : 'آبمیوه سون',
    variant_kind: 'طعم', variant_label: label }));
check(variantUnits(baseMismatch).filter(u => u.group).length, 0,
    'base-name mismatch inside sheet group blocks grouping');
const kindMismatch = ['انبه', 'قرمز'].map((label, i) => product(`کالا ${label}`, {
    variant_group_id: 'g8', base_name: 'آبمیوه سون',
    variant_kind: i ? 'رنگ' : 'طعم', variant_label: label }));
check(variantUnits(kindMismatch).filter(u => u.group).length, 0,
    'kind mismatch inside sheet group blocks grouping');
// Empty base/kind is unrecorded, not a mismatch: sheet group still groups.
const emptyBase = ['انبه', 'انار'].map(label => product(`آبمیوه سون طعم ${label}`, {
    variant_group_id: 'g9', variant_label: label }));
check(variantUnits(emptyBase).filter(u => u.group).length, 1,
    'sheet group with empty base/kind still groups');

// Duplicate or missing product.key: never silently drop a card.
const dupKey = ['انبه', 'انار', 'هلو'].map(label => product(`آبمیوه سون طعم ${label}`));
dupKey[1].key = dupKey[0].key;
const dupKeyUnits = variantUnits(dupKey);
check(dupKeyUnits.length, 3, 'duplicate product.key keeps every card');
check(dupKeyUnits.filter(u => u.group).length, 0, 'duplicate product.key blocks grouping');
const missingKey = ['انبه', 'انار'].map(label => product(`آبمیوه سون طعم ${label}`));
delete missingKey[0].key;
const missingKeyUnits = variantUnits(missingKey);
check(missingKeyUnits.length, 2, 'missing product.key keeps every card');
check(missingKeyUnits.filter(u => u.group).length, 0, 'missing product.key blocks grouping');

// Duplicate label (live موکوکوکو 2026-12-12: طعم نارگیل ×2 refused the
// whole family): the family groups, duplicates stay visible rows
// flagged duplicate, nothing merged or hidden.
const dup = [product('آبمیوه موکوکوکو طعم انبه'), product('آبمیوه موکوکوکو طعم انبه'),
    product('آبمیوه موکوکوکو طعم انار')];
dup[1].key = 'product:dup2';
const dupUnits = variantUnits(dup);
check(dupUnits.length, 1, 'duplicate label still groups the family');
check(dupUnits[0].group.members.length, 3, 'duplicate rows all kept, none hidden');
check(dupUnits[0].group.members.map(m => Boolean(m.duplicate)), [true, true, false],
    'duplicate members flagged, unique member not');
checkTrue(src.includes('برچسب تکراری') && src.includes('· تکراری'),
    'duplicate flag rendered on group card and rows');
// A family with a single distinct label has no variant distinction.
const sameOnly = [product('آبمیوه موکوکوکو طعم انبه'), product('آبمیوه موکوکوکو طعم انبه')];
sameOnly[1].key = 'product:same2';
check(variantUnits(sameOnly).filter(u => u.group).length, 0,
    'single distinct label stays individual cards');
check(variantUnits(sameOnly).length, 2, 'single-label duplicates both visible');

// Live موکوکوکو fixture (staging probe 2026-12-12 ~19:05, names only):
// 6 «طعم X» rows + 7 bare-label rows (variation_type=X, no طعم word,
// incl. نارگیل) + 1 base row whose variation_type lists the flavours
// + 2 rows from another channel. Empty group columns throughout.
const liveBase = 'آبمیوه شیشه ای موکوکوکو(تیکه نارگیل)';
const liveMoko = [];
['انبه', 'بلوبری', 'توت فرنگی', 'طالبی', 'هندوانه', 'پرتقال'].forEach(label =>
    liveMoko.push(product(`${liveBase} طعم ${label}`, { variation_type: label })));
['انبه', 'بلوبری', 'توت فرنگی', 'طالبی', 'نارگیل', 'هندوانه', 'پرتقال'].forEach(label =>
    liveMoko.push(product(`${liveBase} ${label}`, { variation_type: label })));
liveMoko.push(product(liveBase,
    { variation_type: 'های موجود : بلوبری،هندوانه،نارگیل،پرتقال،طالبی،توت فرنگی و انبه' }));
liveMoko.push(product('موکو کوکو', {}, '@top_shop_rahimi'));
liveMoko.push(product('موکو کوکو با تیکه نارگیل:', {}, '@top_shop_rahimi'));
liveMoko.forEach((p, i) => { p.key = 'product:live-moko-' + i; });
const liveUnits = variantUnits(liveMoko);
const liveGroups = liveUnits.filter(u => u.group);
check(liveGroups.length, 1, 'live موکوکوکو presents as ONE group card');
check(liveGroups[0].group.members.length, 13, 'live group holds 6 طعم + 7 bare rows');
check(liveGroups[0].group.members.filter(m => m.duplicate).length, 12,
    'six duplicated flavours flagged on both rows');
check(liveGroups[0].group.members.filter(m => !m.duplicate).map(m => m.id.label),
    ['نارگیل'], 'نارگیل is the only non-duplicate member');
check(liveUnits.length, 4, 'base-list row + 2 other-channel rows stay individual');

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

// DOM interaction regression (judges 2026-12-12): render the real
// variantGroupCard against a minimal fake DOM and drive the group
// select-all checkbox. The old bug: the group checkbox carried class
// md-select-product with no value (defaults "on"), so value-based
// sync unchecked it while members were selected and it could never
// deselect the group; per-variant toggles never resynced it.
class FakeEl {
    constructor(tag) {
        this.tagName = tag; this.children = []; this.dataset = {};
        this.className = ''; this.textContent = ''; this.hidden = false;
        this.checked = false; this.indeterminate = false; this.value = 'on';
        this.listeners = {}; this.attrs = {};
    }
    get childNodes() { return this.children; }
    get classList() {
        const self = this;
        return { contains: c => self.className.split(/\s+/).includes(c) };
    }
    append(...nodes) { nodes.forEach(n => this.children.push(n)); }
    setAttribute(k, v) { this.attrs[k] = v; }
    addEventListener(t, fn) { (this.listeners[t] = this.listeners[t] || []).push(fn); }
    dispatch(t) { (this.listeners[t] || []).forEach(fn => fn({ currentTarget: this })); }
    click() {
        if (this.tagName === 'input' && this.type === 'checkbox') this.checked = !this.checked;
        this.dispatch('click');
        if (this.tagName === 'input' && this.type === 'checkbox') this.dispatch('change');
    }
    querySelectorAll(sel) {
        const m = sel.match(/^\.([\w-]+)(?::not\(\.([\w-]+)\))?$/);
        if (!m) throw new Error('fake DOM selector unsupported: ' + sel);
        const out = [];
        const walk = n => n.children.forEach(c => {
            if (c.classList.contains(m[1]) && !(m[2] && c.classList.contains(m[2]))) out.push(c);
            walk(c);
        });
        walk(this);
        return out;
    }
    findAll(pred) {
        const out = [];
        const walk = n => n.children.forEach(c => { if (pred(c)) out.push(c); walk(c); });
        walk(this);
        return out;
    }
}
{
    const domState = { selected: new Set() };
    const fa = value => Number(value || 0).toLocaleString('fa-IR');
    const el = (tag, text, name) => {
        const item = new FakeEl(tag);
        if (text !== undefined && text !== null) item.textContent = String(text);
        if (name) item.className = name;
        return item;
    };
    const button = (text, onClick, name = 'md-button') => {
        const item = el('button', text, name);
        item.addEventListener('click', onClick);
        return item;
    };
    // Minimal faithful productCard stub: real checkbox semantics
    // (value = product.key, change updates selection + callback).
    const productCard = (product, selectionChanged) => {
        const card = el('article', null, 'md-product-card');
        if (selectionChanged) {
            const checkbox = el('input', null, 'md-select-product');
            checkbox.type = 'checkbox'; checkbox.value = product.key;
            checkbox.checked = domState.selected.has(product.key);
            checkbox.addEventListener('change', () => {
                if (checkbox.checked) domState.selected.add(product.key);
                else domState.selected.delete(product.key);
                selectionChanged();
            });
            card.append(checkbox);
        }
        return card;
    };
    const domPieces = ['variantHoldCause', 'syncVariantGroupSelection', 'variantGroupCard']
        .map(name => extractFunction(src, name));
    const { syncVariantGroupSelection, variantGroupCard } = new Function(
        'el', 'button', 'fa', 'state', 'published', 'next', 'actionLabels', 'model',
        'productCard', 'variantPriceMode', 'normalize',
        domPieces.join('\n') + '\nreturn { syncVariantGroupSelection, variantGroupCard };')(
        el, button, fa, domState, () => false, () => 'references',
        { references: 'بررسی مشخصات' }, { autopilotHold: null }, productCard, variantPriceMode, normalize);

    const domProducts = flavours.map((label, i) => product(
        `آبمیوه شیشه ای موکوکوکو(تیکه نارگیل) طعم ${label}`,
        { supplier_price: 55000, has_photo: i === 0 }));
    const domGroup = variantUnits(domProducts)[0].group;
    const eligibleKeys = new Set(domProducts.slice(0, 2).map(p => p.key));
    const listRoot = new FakeEl('div');
    // Same callback shape paintList passes; refresh = paintSelection,
    // whose group sync is syncVariantGroupSelection.
    const selectionChanged = (product, refresh) => {
        if (refresh) { syncVariantGroupSelection(listRoot, domState.selected); return true; }
        return eligibleKeys.has(product.key);
    };
    const card = variantGroupCard(domGroup, selectionChanged);
    listRoot.append(card);
    const groupBox = listRoot.querySelectorAll('.md-select-group')[0];
    checkTrue(groupBox, 'group card renders a group select-all checkbox');
    check(groupBox.checked, false, 'group checkbox starts unchecked');
    check(groupBox.indeterminate, false, 'group checkbox starts not indeterminate');
    const label = card.findAll(n => n.classList.contains('md-variant-select-label'))[0];
    checkTrue(label, 'group select-all has a visible label');
    check(label && label.textContent, 'انتخاب ۲ نوع قابل اقدام از ۵',
        'label names eligible count out of group size');
    check(label && label.htmlFor, groupBox.id, 'label is bound to the group checkbox');
    // Value-based sync must exclude the group checkbox entirely.
    check(listRoot.querySelectorAll('.md-select-product:not(.md-select-group)')
        .includes(groupBox), false, 'value sync selector excludes group checkbox');
    checkTrue(src.includes("querySelectorAll('.md-select-product:not(.md-select-group)')"),
        'select-all handler excludes group checkbox from value sync');
    checkTrue(src.includes('syncVariantGroupSelection(list,state.selected)'),
        'paintSelection syncs group checkboxes from eligible members');
    // Photo flag rendering: has_photo true/false, no raw id involved.
    const factsText = card.findAll(n => n.classList.contains('md-variant-facts'))
        .map(n => n.children.map(c => c.textContent).join(' '));
    checkTrue(factsText[0].includes('عکس دارد'), 'has_photo true row shows عکس دارد');
    checkTrue(factsText[1].includes('عکس ندارد'), 'has_photo false row shows عکس ندارد');
    checkTrue(!src.includes('image_file_id_record'), 'dashboard never reads raw image_file_id_record');

    groupBox.click(); // select all eligible
    check([...domState.selected].sort(), [...eligibleKeys].sort(),
        'group checkbox selects exactly the eligible members');
    check(groupBox.checked, true, 'group checkbox stays checked after sync (desync regression)');
    check(groupBox.indeterminate, false, 'fully selected group is not indeterminate');
    groupBox.click(); // deselect all — impossible under the old bug
    check(domState.selected.size, 0, 'group checkbox deselects the group');
    check(groupBox.checked, false, 'group checkbox unchecked after deselect');

    domState.selected.add(domProducts[0].key);
    syncVariantGroupSelection(listRoot, domState.selected);
    check(groupBox.checked, false, 'partial selection: group unchecked');
    check(groupBox.indeterminate, true, 'partial selection: group indeterminate');
    domState.selected.add(domProducts[1].key);
    syncVariantGroupSelection(listRoot, domState.selected);
    check(groupBox.checked, true, 'completing selection checks the group box');
    check(groupBox.indeterminate, false, 'completing selection clears indeterminate');

    // Per-variant toggle resyncs the group box through paintSelection.
    const toggle = card.findAll(n => n.tagName === 'button'
        && n.textContent === 'باز کردن کارت این نوع')[0];
    toggle.click();
    const memberBox = card.querySelectorAll('.md-select-product:not(.md-select-group)')[0];
    checkTrue(memberBox, 'expanded variant card has its own checkbox');
    check(memberBox.checked, true, 'member checkbox reflects selection');
    memberBox.click(); // uncheck one member
    check(domState.selected.has(domProducts[0].key), false, 'member toggle deselects member');
    check(groupBox.checked, false, 'member toggle unchecks group box');
    check(groupBox.indeterminate, true, 'member toggle sets group indeterminate');
}

// Render-error isolation + label CSS are wired in paintList/CSS.
checkTrue(src.includes('catch (_) {') && src.includes('unit.group.members.forEach(member=>'),
    'paintList falls back to individual cards on group render error');

// Phone-width CSS: 44px targets, 16px inputs, cascade trap beaten.
const dashCss = read('shop-wp/molavi-shop/includes/owner-dashboard.css');
const flowCss = read('shop-wp/molavi-shop/includes/owner-workflows.css');
for (const needle of ['.md-scope{min-height:44px', '.md-link{display:inline-flex;align-items:center;min-height:44px',
    '.md-card-header>.md-select-product{flex-basis:44px', 'scroll-margin-top:100px',
    '.md-variant-select-label{min-height:44px;}',
    '.md-filter-held input[type="checkbox"] {flex-basis:44px;width:44px',
    '.md-nav-item {font-size:12px;min-height:44px',
    '.molavi-dashboard-page .notice-dismiss,body[class*="molavi-operations"] .notice-dismiss{width:44px;height:44px',
    '.md-filters :is(input:not([type="checkbox"]),select){height:44px',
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
