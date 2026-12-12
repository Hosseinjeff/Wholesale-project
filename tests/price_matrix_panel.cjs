// Price-matrix status summary panel (owner request 2026-12-12).
// Extracts the real priceMatrixModel from owner-dashboard.js by brace
// matching; no browser, no jsdom. Run: node tests/price_matrix_panel.cjs
'use strict';
const fs = require('fs');
const path = require('path');
const repoRoot = path.join(__dirname, '..');
const read = p => fs.readFileSync(path.join(repoRoot, p), 'utf8');
const src = read('shop-wp/molavi-shop/includes/owner-dashboard.js');
const css = read('shop-wp/molavi-shop/includes/owner-dashboard.css');
const php = read('shop-wp/molavi-shop/runtime-host/molavi-domain-price-state.php');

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
const { priceMatrixModel } = new Function(
    extractFunction(src, 'priceMatrixModel') + '\nreturn { priceMatrixModel };')();

// Live-shaped payload (staging 2026-12-12 evening): R1 zero segment.
const live = priceMatrixModel({
    ok: true, total: 176, by_region: { R1: 0, R2: 61, R3: 75, R4: 40 },
    by_cause: { supplier_missing: 34, admission_cap_reached: 30, market_band_out: 21, zero_cause: 0 },
    admission_cap: 5, admission_remaining: 0, publication_holds_count: 0,
    global_hold: false, generated_at: 1765550000,
}, 'staging.molavisale.ir');
check(live.ok, true, 'live payload ok');
check(live.zones.map(z => z.count), [0, 61, 75, 40], 'zone counts from payload, zero kept');
check(live.zones[0].pct, 0, 'zero-count segment pct 0 (graceful)');
check(live.zones.map(z => z.label), ['آماده انتشار', 'بازخوانی خودکار', 'ارجاع مالک', 'نامعلوم'], 'zone labels');
check(live.holds, 176, 'holds = R2+R3+R4');
check(live.causes.map(c => c.cause), ['supplier_missing', 'admission_cap_reached', 'market_band_out'],
    'causes sorted desc, zero dropped');
check(live.causes[0].pct, 100, 'top cause bar full width');
check(live.admissionsUsed, 5, 'admissions used = cap - remaining (5/5)');
check(live.publicationHolds, 0, 'publication holds count from payload');
check(live.environment, 'staging', 'staging host detected');

// Percentages sum to ~100 with a non-zero R1.
const mixed = priceMatrixModel({ ok: true, total: 200, by_region: { R1: 50, R2: 50, R3: 60, R4: 40 }, by_cause: {} }, 'example.test');
check(mixed.zones.map(z => z.pct), [25, 25, 30, 20], 'zone percentages');
check(mixed.admissionsUsed, null, 'missing cap/remaining -> admissions unknown, never invented');
check(mixed.publicationHolds, null, 'missing holds count -> null');
check(mixed.environment, 'unknown', 'non-staging host never claimed live');

// Empty / unavailable payloads degrade honestly.
check(priceMatrixModel(null, 'staging.molavisale.ir').ok, false, 'null payload not ok');
check(priceMatrixModel({ ok: false }, 'staging.molavisale.ir').ok, false, 'ok:false not ok');
// Honesty (judges): availability requires ok===true AND by_region.
check(priceMatrixModel({ by_region: { R1: 1 } }, 'staging.molavisale.ir').ok, false,
    'missing ok -> not ok, never zeroed counts');
check(priceMatrixModel({ ok: true, total: 3 }, 'staging.molavisale.ir').ok, false,
    'ok:true without by_region -> not ok');
check(priceMatrixModel({ ok: true, by_region: null }, 'staging.molavisale.ir').ok, false,
    'ok:true with by_region null -> not ok');
check(priceMatrixModel({ ok: 'true', by_region: {} }, 'staging.molavisale.ir').ok, false,
    'ok as string -> not ok (strict true only)');
const empty = priceMatrixModel({ ok: true, total: 0, by_region: {}, by_cause: {} }, 'staging.molavisale.ir');
check(empty.zones.map(z => z.pct), [0, 0, 0, 0], 'total 0 -> all pct 0, no NaN');

// Render source checks: decisions + judges copy, textContent-only.
const view = extractFunction(src, 'priceMatrixView');
['پنجره قیمت بازار ۲۴ ساعته', 'باند اختلاف ۵٪ اجرا شده', 'حاشیه ۱۲٪ هشدار اجرا شده',
 'بدون عکس بدون انتشار اجرا شده', 'قرنطینه قیمت نامعتبر · استیجینگ (بر اساس دامنه)',
 'توقف انتشار سراسری نامشخص', 'در دسترس نیست',
 'پل قیمت بازار اجرا شده', 'تمدید بدون شاهد ممنوع', 'قیمت ساخته/تغییر بی‌صدا ممنوع',
 'آخرین رأی داوران · ۲۰۲۶-۱۲-۱۲', 'قیمت و اتوپایلوت: سالم با ریسک', 'امنیت: سالم با ریسک',
 'UX/UI: سالم', 'قابلیت اتکا: فلیپ انجام و ثابت شد',
].forEach(text => checkTrue(view.includes(text), 'panel copy: ' + text));
checkTrue(!view.includes('innerHTML'), 'panel render uses textContent only (no innerHTML)');
checkTrue(!view.includes('توقف سراسری خاموش'), 'unknown holds count never claimed global hold off');
checkTrue(!view.includes('استیجینگ ✓'), 'quarantine pill makes no checkmark claim');
checkTrue(!view.includes('تازگی ۲۴ ساعته'), 'old freshness wording replaced by market window');
checkTrue(view.includes('zone.pct>=18'), 'bar segment label threshold ~18%');
checkTrue(src.includes("app.append(head,nav,matrixHost,"), 'panel host at top of workbench');
checkTrue(src.includes('matrixHost.replaceChildren(priceMatrixView(priceState))'),
    'panel fed by activityReport.price_state');

// CSS: phone width, no fixed wide layout, 44px summary target.
checkTrue(css.includes('.md-matrix-zones {grid-template-columns:repeat(2,minmax(0,1fr));}'),
    'zone cards 2-col at phone width');
checkTrue(css.includes('.md-matrix-summary {display:flex;flex-wrap:wrap;'), 'summary wraps');
checkTrue(/\.md-matrix-summary \{[^}]*min-height:44px/.test(css), 'summary 44px target');
// Collapse chevron (judges UX blocking): ::after at inline-end,
// rotates on [open], native marker hidden.
checkTrue(css.includes('.md-matrix-summary::after'), 'chevron ::after on summary');
checkTrue(/\.md-matrix-summary::after \{[^}]*margin-inline-start:auto/.test(css),
    'chevron pushed to inline-end (RTL left)');
checkTrue(/\.md-matrix-summary::after \{[^}]*transform:rotate\(-45deg\)/.test(css),
    'chevron points down when closed (RTL logical borders)');
checkTrue(css.includes('.md-matrix[open] > .md-matrix-summary::after'),
    'chevron rotates on [open]');
checkTrue(/\.md-matrix\[open\] > \.md-matrix-summary::after \{transform:rotate\(135deg\);/.test(css),
    'chevron points up when open');
checkTrue(css.includes('.md-matrix-summary::-webkit-details-marker {display:none;}'),
    'native details marker hidden');
// R4 contrast (judges UX blocking): white segment text >= 4.5:1.
checkTrue(!css.includes('#8a938c'), 'old low-contrast R4 grey gone');
const r4 = css.match(/\.md-matrix-segment\[data-zone="R4"\] \{background:(#[0-9a-f]{6});/i);
checkTrue(r4, 'R4 segment background found');
if (r4) {
    const lum = hex => {
        const c = [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16) / 255)
            .map(x => x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4));
        return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
    };
    const ratio = (lum('#ffffff') + 0.05) / (lum(r4[1]) + 0.05);
    checkTrue(ratio >= 4.5, `R4 white-text contrast ${ratio.toFixed(2)}:1 >= 4.5:1`);
}

// PHP payload extension is read-only display data.
checkTrue(php.includes("'admission_cap' => $admissionCap"), 'payload carries admission_cap');
checkTrue(php.includes("'publication_holds_count' => $publicationHolds"), 'payload carries publication_holds_count');
checkTrue(php.includes('SELECT COUNT(*) AS n FROM publication_holds'), 'holds counted read-only');


// Fake-DOM render of the real priceMatrixView (no browser tooling here):
// proves the panel builds, zero segment has width 0, copy lands as text.
class FakeEl {
    constructor(tag) { this.tag = tag; this.children = []; this.dataset = {}; this.style = {};
        this.className = ''; this._text = ''; this.attrs = {}; }
    set textContent(v) { this._text = String(v); }
    get textContent() { return this._text + this.children.map(c => c.textContent).join(' '); }
    append(...kids) { this.children.push(...kids); }
    appendChild(kid) { this.children.push(kid); return kid; }
    setAttribute(k, v) { this.attrs[k] = v; }
    addEventListener() {}
    find(cls) { const out = [];
        const walk = n => { if ((n.className || '').split(' ').includes(cls)) out.push(n); n.children.forEach(walk); };
        walk(this); return out; }
}
const elStub = (tag, text, name) => { const n = new FakeEl(tag);
    if (text !== undefined && text !== null) n.textContent = text;
    if (name) n.className = name; return n; };
const faStub = v => Number(v || 0).toLocaleString('fa-IR');
const labelsStub = { supplier_missing: 'قیمت فروش نیست' };
const { priceMatrixView } = new Function('el', 'fa', 'localDateTime', 'priceStateCauseLabels', 'location',
    extractFunction(src, 'priceMatrixModel') + '\nlet matrixOpen=true;\n'
    + extractFunction(src, 'priceMatrixView') + '\nreturn { priceMatrixView };')(
    elStub, faStub, new Intl.DateTimeFormat('fa-IR', { timeZone: 'Asia/Tehran' }),
    labelsStub, { hostname: 'staging.molavisale.ir' });
const panel = priceMatrixView({ ok: true, total: 176, by_region: { R1: 0, R2: 61, R3: 75, R4: 40 },
    by_cause: { supplier_missing: 34 }, admission_cap: 5, admission_remaining: 0,
    publication_holds_count: 0, generated_at: 1765550000 });
const segments = panel.find('md-matrix-segment');
check(segments.length, 4, 'render: 4 bar segments');
check(segments[0].style.width, '0%', 'render: zero zone segment width 0');
check(panel.find('md-matrix-zone').length, 4, 'render: 4 zone cards');
checkTrue(panel.textContent.includes('قرنطینه قیمت نامعتبر · استیجینگ (بر اساس دامنه)'),
    'render: staging pill qualified by hostname');
checkTrue(panel.textContent.includes('پنجره قیمت بازار ۲۴ ساعته'), 'render: market window wording');
checkTrue(panel.textContent.includes('پذیرش امروز ۵ از ۵'), 'render: admissions 5/5 in header');
checkTrue(panel.textContent.includes('قیمت فروش نیست'), 'render: cause label');
const panelLive = priceMatrixView({ ok: true, total: 1, by_region: { R1: 1 }, by_cause: {} });
check(panelLive.find('md-matrix-segment')[0].style.width, '100%', 'render: single-zone bar full width');

// Honesty renders: unavailable payloads and unknown holds count.
const panelDown = priceMatrixView({ ok: true, total: 9 });
checkTrue(panelDown.textContent.includes('در دسترس نیست'), 'render: ok without by_region unavailable');
check(panelDown.find('md-matrix-zone').length, 0, 'render: unavailable shows no zeroed zone cards');
const panelNoOk = priceMatrixView({ total: 9, by_region: { R1: 9 } });
checkTrue(panelNoOk.textContent.includes('در دسترس نیست'), 'render: missing ok unavailable');
const panelUnknownHolds = priceMatrixView({ ok: true, total: 10, by_region: { R2: 10 },
    by_cause: {}, publication_holds_count: null, global_hold: false });
checkTrue(panelUnknownHolds.textContent.includes('توقف انتشار سراسری نامشخص'),
    'render: null holds count labelled unknown');
checkTrue(!panelUnknownHolds.textContent.includes('توقف سراسری خاموش'),
    'render: null holds count never claimed off');

// Bar label threshold: below ~18% no segment text (card still
// carries count+%); at 18% the label appears.
const panelThin = priceMatrixView({ ok: true, total: 1000,
    by_region: { R1: 179, R2: 180, R3: 641, R4: 0 }, by_cause: {} });
const thinSegments = panelThin.find('md-matrix-segment');
check(thinSegments[0].textContent, '', 'render: 17.9% segment has no clipped label');
checkTrue(thinSegments[1].textContent.includes('٪'), 'render: 18% segment label shown');
checkTrue(panelThin.find('md-matrix-zone')[0].textContent.includes('۱۷٫۹٪'),
    'render: thin zone card still carries count+%');

if (failures.length) {
    console.log(`FAIL ${failures.length}/${count}`);
    failures.forEach(f => console.log(' - ' + f));
    process.exit(1);
}
console.log(`PASS ${count} price-matrix panel checks`);
