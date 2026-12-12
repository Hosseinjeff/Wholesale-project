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
check('environment' in live, false, 'model carries no hostname-inferred environment (REL2)');

// Percentages sum to ~100 with a non-zero R1.
const mixed = priceMatrixModel({ ok: true, total: 200, by_region: { R1: 50, R2: 50, R3: 60, R4: 40 }, by_cause: {} }, 'example.test');
check(mixed.zones.map(z => z.pct), [25, 25, 30, 20], 'zone percentages');
check(mixed.admissionsUsed, null, 'missing cap/remaining -> admissions unknown, never invented');
check(mixed.publicationHolds, null, 'missing holds count -> null');
checkTrue(!src.includes("host.includes('staging')"), 'no hostname inference anywhere (REL2)');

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
['پنجره قیمت بازار ۲۴ ساعته', 'عدم توافق بازار · باند ۵٪ اجرا شده', 'حاشیه ۱۲٪ هشدار اجرا شده',
 'بدون عکس یا عکس نامشخص، بدون انتشار اجرا شده',
 'قرنطینه قیمت نامعتبر اجرا شده · روی زنده هم اعمال شده (۱۹:۴۳)',
 '۰ توقف انتشار سراسری · هیچ توقفی فعال نیست', 'detail.scrollIntoView',
 'توقف انتشار سراسری نامشخص', 'در دسترس نیست',
 'پل قیمت بازار اجرا شده', 'تمدید بدون شاهد ممنوع', 'قیمت ساخته/تغییر بی‌صدا ممنوع',
 'آخرین رأی داوران · ۲۰۲۶-۱۲-۱۲', 'قیمت و اتوپایلوت: سالم با ریسک', 'امنیت: سالم با ریسک',
 'UX/UI: سالم', 'قابلیت اتکا: فلیپ انجام و ثابت شد',
].forEach(text => checkTrue(view.includes(text), 'panel copy: ' + text));
checkTrue(!view.includes('innerHTML'), 'panel render uses textContent only (no innerHTML)');
checkTrue(!view.includes('توقف سراسری خاموش'), 'unknown holds count never claimed global hold off');
checkTrue(!view.includes('استیجینگ ✓'), 'quarantine pill makes no checkmark claim');
checkTrue(!view.includes('بر اساس دامنه'), 'quarantine pill no hostname inference (REL2)');
checkTrue(!view.includes('فلیپ تولید هنوز انجام نشده'), 'reliability detail no stale flip claim (REL1)');
checkTrue(view.includes('فلیپ تولید ساعت ۱۹:۱۳ تهران ۲۰۲۶-۱۲-۱۲ انجام و ثابت شد'),
    'reliability detail: production flip done 19:13 Tehran, proven (REL1)');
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
        this.className = ''; this._text = ''; this.attrs = {}; this.hidden = false;
        this.classList = { add: c => { this.className = (this.className + ' ' + c).trim(); },
            contains: c => this.className.split(' ').includes(c) }; }
    set textContent(v) { this._text = String(v); }
    get textContent() { return this._text + this.children.map(c => c.textContent).join(' '); }
    append(...kids) { this.children.push(...kids); }
    appendChild(kid) { this.children.push(kid); return kid; }
    setAttribute(k, v) { this.attrs[k] = v; }
    replaceChildren(...kids) { this.children = [...kids]; this._text = ''; }
    querySelectorAll() { return []; }
    addEventListener() {}
    scrollIntoView() { this.scrolled = (this.scrolled || 0) + 1; }
    find(cls) { const out = [];
        const walk = n => { if ((n.className || '').split(' ').includes(cls)) out.push(n); n.children.forEach(walk); };
        walk(this); return out; }
}
const elStub = (tag, text, name) => { const n = new FakeEl(tag);
    if (text !== undefined && text !== null) n.textContent = text;
    if (name) n.className = name; return n; };
const faStub = v => Number(v || 0).toLocaleString('fa-IR');
const labelsStub = { supplier_missing: 'قیمت فروش نیست' };
const queueConstOld = src.slice(src.indexOf('        const matrixQueueCauses='),
    src.indexOf('        function priceMatrixQueue('));
const { priceMatrixView } = new Function('el', 'fa', 'localDateTime', 'priceStateCauseLabels', 'causeLabel', 'location',
    'state', 'applyMatrixFilter', 'clearMatrixFilter', 'navigate', 'reviewHold',
    extractFunction(src, 'priceMatrixModel') + '\n' + queueConstOld
    + extractFunction(src, 'priceMatrixQueue') + '\n'
    + extractFunction(src, 'matrixSpecLabel') + '\nconst matrixSpecKey=spec=>spec?`${spec.kind}:${spec.key}`:\'\';\nconst bindPersistedSection=(details,key,isPrimary)=>{details.open=Boolean(isPrimary);return details;};\n'
    + extractFunction(src, 'priceMatrixView') + '\nreturn { priceMatrixView };')(
    elStub, faStub, new Intl.DateTimeFormat('fa-IR', { timeZone: 'Asia/Tehran' }),
    labelsStub, k => labelsStub[k] || k, { hostname: 'staging.molavisale.ir' },
    { matrix: null }, () => {}, () => {}, () => {}, () => {});
const panel = priceMatrixView({ ok: true, total: 176, by_region: { R1: 0, R2: 61, R3: 75, R4: 40 },
    by_cause: { supplier_missing: 34 }, admission_cap: 5, admission_remaining: 0,
    publication_holds_count: 0, generated_at: 1765550000 });
const segments = panel.find('md-matrix-segment');
check(segments.length, 4, 'render: 4 bar segments');
check(segments[0].style.flexGrow, '0', 'render: zero zone segment flex share 0');
check(panel.find('md-matrix-zone').length, 4, 'render: 4 zone cards');
checkTrue(panel.textContent.includes('قرنطینه قیمت نامعتبر اجرا شده · روی زنده هم اعمال شده (۱۹:۴۳)'),
    'render: quarantine pill honest backport text, no hostname (REL2)');
checkTrue(panel.textContent.includes('۰ توقف انتشار سراسری · هیچ توقفی فعال نیست'),
    'render: publication holds zero-state text (UX1)');
check(panel.find('md-matrix-fact').length, 3,
    'render: zero publication holds is not a dead button (UX1)');
checkTrue(panel.textContent.includes('پنجره قیمت بازار ۲۴ ساعته'), 'render: market window wording');
checkTrue(panel.textContent.includes('پذیرش امروز ۵ از ۵'), 'render: admissions 5/5 in header');
checkTrue(panel.textContent.includes('قیمت فروش نیست'), 'render: cause label');
const panelLive = priceMatrixView({ ok: true, total: 1, by_region: { R1: 1 }, by_cause: {} });
check(panelLive.find('md-matrix-segment')[0].style.flexGrow, '100', 'render: single-zone bar full share');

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
check(thinSegments[3].textContent, '۰', 'render: zero segment labelled ۰');
checkTrue(thinSegments[1].textContent.includes('٪'), 'render: 18% segment label shown');
checkTrue(panelThin.find('md-matrix-zone')[0].textContent.includes('۱۷٫۹٪'),
    'render: thin zone card still carries count+%');


// ---- Interactive queues: filtered count == panel count, ordering ----
const queueConst = src.slice(src.indexOf('        const matrixQueueCauses='),
    src.indexOf('        function priceMatrixQueue('));
const { priceMatrixQueue } = new Function(queueConst
    + extractFunction(src, 'priceMatrixQueue') + '\nreturn { priceMatrixQueue };')();

// Live-shaped fixture (staging 2026-12-12 ~19:54): 177 total,
// R1 0/R2 61/R3 76/R4 40; top causes as reported. Rows are generated
// deterministically so every zone/cause count must match the panel.
function liveShaped() {
    const rows = []; let n = 0;
    const add = (region, cause, count, distance, extraCauses) => {
        for (let i = 0; i < count; i++) rows.push({
            product_id: 'p' + (++n), name: 'کالا ' + n, region,
            binding_cause: cause, binding_distance: distance,
            causes: { [cause]: distance, ...(extraCauses || {}) },
        });
    };
    add('R2', 'supplier_missing', 0, 1); // placeholder keeps shape clear
    // R3 76: supplier_missing 35 (red), market_band_out 21, photo_unknown is amber -> R2 below
    add('R3', 'supplier_missing', 35, 1);
    add('R3', 'market_band_out', 21, 0.9, { photo_unknown: 0.5 });
    add('R3', 'no_spread', 20, 1, { margin_below_12_advisory: 0.2 });
    // R4 40: supplier_needs_review 24, provenance_unknown 12, legacy 4
    add('R4', 'supplier_needs_review', 24, 0.8);
    add('R4', 'provenance_unknown', 12, 0.8);
    add('R4', 'legacy_provenance', 4, 0.8);
    // R2 61: admission_cap_reached 30, photo_unknown 15, market_stale 10, margin 6
    add('R2', 'admission_cap_reached', 30, 0.5);
    add('R2', 'photo_unknown', 15, 0.5);
    add('R2', 'market_stale', 10, 0.5, { regular_expired: 0.4 });
    add('R2', 'margin_below_12_advisory', 6, 0.3);
    const by_region = { R1: 0, R2: 61, R3: 76, R4: 40 };
    const by_cause = {};
    rows.forEach(r => { by_cause[r.binding_cause] = (by_cause[r.binding_cause] || 0) + 1; });
    return { ok: true, total: 177, by_region, by_cause, rows,
        admission_cap: 5, admission_remaining: 0, publication_holds_count: 0 };
}
const livePs = liveShaped();
for (const zone of ['R1', 'R2', 'R3', 'R4']) {
    const q = priceMatrixQueue(livePs, { kind: 'zone', key: zone });
    check(q.rows.length, livePs.by_region[zone], `zone ${zone} filtered == panel count`);
    check(q.expected, livePs.by_region[zone], `zone ${zone} expected == panel count`);
}
check(priceMatrixQueue(livePs, { kind: 'zone', key: 'holds' }).rows.length, 177,
    'holds queue == R2+R3+R4');
for (const [cause, count] of Object.entries(livePs.by_cause)) {
    const q = priceMatrixQueue(livePs, { kind: 'cause', key: cause });
    check(q.rows.length, count, `cause ${cause} filtered == panel count`);
    check(q.expected, count, `cause ${cause} expected == panel count`);
}
// Decision-pill queues include non-binding dimension causes.
check(priceMatrixQueue(livePs, { kind: 'queue', key: 'photo' }).rows.length, 36,
    'photo queue = binding photo_unknown 15 + non-binding 21');
check(priceMatrixQueue(livePs, { kind: 'queue', key: 'band' }).rows.length, 21, 'band queue');
check(priceMatrixQueue(livePs, { kind: 'queue', key: 'stale' }).rows.length, 10, 'stale queue');
check(priceMatrixQueue(livePs, { kind: 'queue', key: 'margin' }).rows.length, 26,
    'margin queue = advisory 6 + no_spread 20');
check(priceMatrixQueue(livePs, { kind: 'queue', key: 'renewal' }).rows.length, 10,
    'renewal queue = regular_expired non-binding');
check(priceMatrixQueue(livePs, { kind: 'queue', key: 'admission' }).rows.length, 30,
    'admission queue = binding cap only');
check(priceMatrixQueue(livePs, { kind: 'queue', key: 'bridge' }).rows.length, 0,
    'bridge queue empty is honest zero');
// Ordering: severity desc, deterministic under input shuffle.
const zoneR3 = priceMatrixQueue(livePs, { kind: 'zone', key: 'R3' }).rows;
checkTrue(zoneR3.every((r, i) => i === 0 || zoneR3[i - 1].severity >= r.severity),
    'zone ordering severity descending');
const shuffled = { ...livePs, rows: [...livePs.rows].reverse() };
check(priceMatrixQueue(shuffled, { kind: 'zone', key: 'R3' }).rows.map(r => r.product_id),
    zoneR3.map(r => r.product_id), 'ordering deterministic under shuffle');
// Duplicate product_id never inflates the count; old payload fallback.
const dupPs = { by_region: { R3: 1 }, by_cause: { photo_missing: 1 }, rows: [
    { product_id: 'x', name: 'الف', region: 'R3', binding_cause: 'photo_missing' },
    { product_id: 'x', name: 'الف', region: 'R3', binding_cause: 'photo_missing' }] };
check(priceMatrixQueue(dupPs, { kind: 'zone', key: 'R3' }).rows.length, 1,
    'duplicate product_id deduped (old payload, no distances)');
check(priceMatrixQueue(dupPs, { kind: 'queue', key: 'photo' }).rows.length, 1,
    'photo queue falls back to binding cause on old payload');

// ---- Interactive render: real buttons, clicks, aria ----
class FakeEl2 {
    constructor(tag) { this.tag = tag; this.children = []; this.dataset = {}; this.style = {};
        this.className = ''; this._text = ''; this.attrs = {}; this.listeners = {};
        this.hidden = false; this.isConnected = true;
        this.classList = { add: c => { this.className = (this.className + ' ' + c).trim(); },
            contains: c => this.className.split(' ').includes(c) }; }
    set textContent(v) { this._text = String(v); this.children = []; }
    get textContent() { return this._text + this.children.map(c => c.textContent).join(' '); }
    append(...kids) { this.children.push(...kids); }
    appendChild(kid) { this.children.push(kid); return kid; }
    replaceChildren(...kids) { this.children = [...kids]; this._text = ''; }
    setAttribute(k, v) { this.attrs[k] = String(v); }
    getAttribute(k) { return this.attrs[k]; }
    addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); }
    click() { (this.listeners.click || []).forEach(fn => fn({ currentTarget: this })); }
    scrollIntoView() { this.scrolled = (this.scrolled || 0) + 1; }
    querySelectorAll(sel) { const out = [];
        const walk = n => { if (sel === '[aria-expanded="true"]' && n.attrs['aria-expanded'] === 'true') out.push(n);
            n.children.forEach(walk); };
        walk(this); return out; }
    find(cls) { const out = [];
        const walk = n => { if ((n.className || '').split(' ').includes(cls)) out.push(n); n.children.forEach(walk); };
        walk(this); return out; }
}
const elStub2 = (tag, text, name) => { const n = new FakeEl2(tag);
    if (text !== undefined && text !== null) n.textContent = text;
    if (name) n.className = name; return n; };
const applied = []; const navigated = []; let holdsOpened = 0; let cleared = 0;
const stateStub = { matrix: { kind: 'zone', key: 'R3' } };
const { priceMatrixView: interactiveView } = new Function(
    'el', 'fa', 'localDateTime', 'priceStateCauseLabels', 'causeLabel', 'location', 'state',
    'applyMatrixFilter', 'clearMatrixFilter', 'navigate', 'reviewHold',
    extractFunction(src, 'priceMatrixModel') + '\n' + queueConst
    + extractFunction(src, 'priceMatrixQueue') + '\n'
    + extractFunction(src, 'matrixSpecLabel') + '\nconst matrixSpecKey=spec=>spec?`${spec.kind}:${spec.key}`:\'\';\nconst bindPersistedSection=(details,key,isPrimary)=>{details.open=Boolean(isPrimary);return details;};\n'
    + extractFunction(src, 'priceMatrixView') + '\nreturn { priceMatrixView };')(
    elStub2, faStub, new Intl.DateTimeFormat('fa-IR', { timeZone: 'Asia/Tehran' }),
    { supplier_missing: 'قیمت فروش نیست', admission_cap_reached: 'سقف پذیرش پر شده',
      supplier_needs_review: 'تأمین‌کننده نیازمند بازبینی', market_band_out: 'عدم توافق بازار',
      photo_unknown: 'عکس نامشخص', provenance_unknown: 'منشأ نامشخص' },
    k => ({ supplier_missing: 'قیمت فروش نیست', market_band_out: 'عدم توافق بازار' })[k] || k,
    { hostname: 'staging.molavisale.ir' }, stateStub,
    spec => applied.push(spec), () => { cleared++; },
    view => navigated.push(view), () => { holdsOpened++; });
const ipanel = interactiveView(livePs);
const isegments = ipanel.find('md-matrix-segment');
check(isegments.map(s => s.tag), ['button', 'button', 'button', 'button'], 'bar segments are real buttons');
check(isegments[0].style.flexGrow, '0', 'zero zone segment flex share 0');
checkTrue(isegments[0].classList.contains('md-matrix-segment-empty'), 'zero zone segment dashed empty style');
check(isegments[0].textContent, '۰', 'zero zone segment labelled ۰, still clickable');
check(isegments[2].attrs['aria-pressed'], 'true', 'active zone segment aria-pressed');
check(isegments[1].attrs['aria-pressed'], 'false', 'inactive zone segment aria-pressed false');
isegments[0].click();
check(applied[applied.length - 1], { kind: 'zone', key: 'R1' }, 'empty R1 segment click filters (honest empty)');
const izones = ipanel.find('md-matrix-zone');
check(izones.every(z => z.tag === 'button'), true, 'zone cards are real buttons');
izones[3].click();
check(applied[applied.length - 1], { kind: 'zone', key: 'R4' }, 'zone card click filters zone');
const icauses = ipanel.find('md-matrix-cause');
checkTrue(icauses.length >= 6 && icauses.every(c => c.tag === 'button'), 'cause rows are real buttons');
icauses[0].click();
check(applied[applied.length - 1].kind, 'cause', 'cause row click filters cause');
const ipills = ipanel.find('md-matrix-pill');
check(ipills.length, 12, '8 decision pills + 4 judge pills');
checkTrue(ipills.every(p => p.tag === 'button'), 'all pills are real buttons');
const pillByText = text => ipills.find(p => p.textContent.includes(text));
pillByText('بدون عکس یا عکس نامشخص').click();
check(applied[applied.length - 1], { kind: 'queue', key: 'photo' }, 'no-photo pill -> photo queue');
checkTrue(pillByText('بدون عکس یا عکس نامشخص').textContent.includes('۰ بدون عکس/دانلودناشدنی + ۳۶ نامشخص'),
    'photo pill splits known-missing vs unknown sub-count');
pillByText('عدم توافق بازار').click();
check(applied[applied.length - 1], { kind: 'queue', key: 'band' }, 'band pill -> band queue');
pillByText('پنجره قیمت بازار').click();
check(applied[applied.length - 1], { kind: 'queue', key: 'stale' }, '24h pill -> stale queue');
checkTrue(pillByText('حاشیه ۱۲٪').textContent.includes('۶ مشورتی + ۲۰ مسدودکننده'),
    'margin pill splits measured advisory vs blocking');
pillByText('حاشیه ۱۲٪').click();
check(applied[applied.length - 1], { kind: 'queue', key: 'margin' }, 'margin pill -> margin queue');
pillByText('پل قیمت بازار').click();
check(applied[applied.length - 1], { kind: 'queue', key: 'bridge' }, 'bridge pill -> bridge queue');
pillByText('قرنطینه').click();
check(navigated, ['references'], 'quarantine pill -> reference view');
// Rule pills expand explanation instead of dead click.
const renewalPill = pillByText('تمدید بدون شاهد');
check(renewalPill.attrs['aria-expanded'], 'false', 'renewal pill aria-expanded false');
renewalPill.click();
check(renewalPill.attrs['aria-expanded'], 'true', 'renewal pill expands explanation');
const detail = ipanel.find('md-matrix-detail')[0];
checkTrue(!detail.hidden && detail.textContent.includes('شاهد تازه'), 'renewal explanation visible');
const detailAction = ipanel.find('md-matrix-detail-action')[0];
checkTrue(detailAction && detailAction.tag === 'button', 'renewal detail offers queue button');
detailAction.click();
check(applied[applied.length - 1], { kind: 'queue', key: 'renewal' }, 'renewal detail -> renewal queue');
const silentPill = pillByText('قیمت ساخته');
silentPill.click();
check(silentPill.attrs['aria-expanded'], 'true', 'no-silent pill expands explanation');
check(renewalPill.attrs['aria-expanded'], 'false', 'opening one explanation closes the other');
checkTrue(detail.textContent.includes('بی‌صدا'), 'no-silent explanation visible');
// Judge pills expand dated verdict detail.
const judgePill = pillByText('امنیت: سالم با ریسک');
judgePill.click();
check(judgePill.attrs['aria-expanded'], 'true', 'judge pill expands');
const judgeDetail = ipanel.find('md-matrix-detail')[1];
checkTrue(!judgeDetail.hidden && judgeDetail.textContent.includes('۲۰۲۶-۱۲-۱۲'),
    'judge detail dated 2026-12-12');
checkTrue(judgeDetail.textContent.includes('کلید قدیمی'), 'security judge top risk shown');
pillByText('قابلیت اتکا').click();
checkTrue(judgeDetail.textContent.includes('فلیپ تولید ساعت ۱۹:۱۳ تهران ۲۰۲۶-۱۲-۱۲ انجام و ثابت شد'),
    'reliability detail: production flip done 19:13 Tehran (REL1)');
checkTrue(judgeDetail.scrolled >= 1, 'judge detail scrolls into view on open (UX2)');
checkTrue(detail.scrolled >= 1, 'decision detail scrolls into view on open (UX2)');
// Header facts clickable.
const facts = ipanel.find('md-matrix-fact');
check(facts.length, 3, 'header facts: total/holds/admissions (zero pub holds is text, UX1)');
checkTrue(facts.every(f => f.tag === 'button'), 'header facts are buttons');
checkTrue(ipanel.textContent.includes('هیچ توقفی فعال نیست'), 'zero pub holds honest zero-state (UX1)');
facts[1].click();
check(applied[applied.length - 1], { kind: 'zone', key: 'holds' }, 'holds fact -> holds filter');
facts[2].click();
check(applied[applied.length - 1], { kind: 'queue', key: 'admission' }, 'admissions fact -> admission queue');
facts[0].click();
check(cleared, 1, 'total fact clears panel filter to full list');

// Source wiring: composition, restore, scroll, manual exit, chip.
['function applyMatrixFilter', 'function clearMatrixFilter', 'function exitMatrixForManualFilter',
 'state.matrixPrior=matrixPriorSnapshot()', 'Object.assign(state,state.matrixPrior)',
 "document.getElementById('md-matrix-chip')", 'chip.scrollIntoView', 'chip.focus',
 'حذف فیلتر و بازگشت به نمای قبلی', 'مرتب بر اساس شدت اقدام بعدی، بدترین اول',
 'مشمول فیلتر پنل', "url.searchParams.set('matrix',matrixSpecKey(state.matrix))",
].forEach(text => checkTrue(src.includes(text), 'wiring: ' + text));
checkTrue((src.match(/exitMatrixForManualFilter\(\);/g) || []).length >= 6,
    'manual scope/search/action/channel/risk/held exit panel mode');
// CSS: 44px targets + pressed + chip + phone.
['.md-matrix-segment {display:grid;place-items:center;min-width:44px;min-height:44px',
 '.md-matrix-pill {min-height:44px', '.md-matrix-cause {display:grid',
 'min-height:44px;padding:6px 10px', '.md-matrix-zone {display:grid;gap:2px;align-content:start;min-height:44px',
 '.md-matrix-fact {min-height:44px', '.md-matrix [aria-pressed="true"]',
 '.md-matrix-chip {display:flex', '.md-matrix-chip-clear {width:100%;}',
 '.md-matrix-detail[hidden] {display:none;}', '.md-matrix-match {outline:',
].forEach(text => checkTrue(css.includes(text), 'css: ' + text));
// PHP payload: per-cause distances + transient bump.
checkTrue(php.includes("'binding_distance' =>"), 'payload rows carry binding_distance');
checkTrue(php.includes("'causes' => $causes"), 'payload rows carry cause distances');
checkTrue(php.includes('molavi_price_state_section_v5'), 'transient bumped so new fields show');


// ---- Slice A judge fixes: SEC1 allowlist, REL3 unavailable, labels ----
// SEC1: crafted matrix keys never reach lookups.
const allowlistSrc = src.slice(src.indexOf('        const matrixZoneKeys='),
    src.indexOf('        const focusType='));
const { matrixSpecFromParam } = new Function(allowlistSrc
    + '\nreturn { matrixSpecFromParam };')();
check(matrixSpecFromParam('queue:__proto__'), null, 'SEC1 queue:__proto__ rejected');
check(matrixSpecFromParam('queue:constructor'), null, 'SEC1 queue:constructor rejected');
check(matrixSpecFromParam('cause:__proto__'), null, 'SEC1 cause:__proto__ rejected');
check(matrixSpecFromParam('zone:__proto__'), null, 'SEC1 zone:__proto__ rejected');
check(matrixSpecFromParam('queue:band'), { kind: 'queue', key: 'band' }, 'valid queue key accepted');
check(matrixSpecFromParam('zone:holds'), { kind: 'zone', key: 'holds' }, 'valid zone key accepted');
check(matrixSpecFromParam('cause:market_band_out'), { kind: 'cause', key: 'market_band_out' },
    'valid cause key accepted');
check(matrixSpecFromParam('queue:photo;drop'), null, 'crafted punctuation rejected');
check(matrixSpecFromParam(''), null, 'empty matrix param rejected');
// Allowlist cause set == label keys (no drift).
const labelKeys = [...src.slice(src.indexOf('const priceStateCauseLabels={'),
    src.indexOf('const causeLabel=')).matchAll(/(?:^|[,{])\s*([a-z0-9_]+):/gm)].map(m => m[1]);
const allowKeys = [...allowlistSrc.slice(allowlistSrc.indexOf('matrixCauseKeys'),
    allowlistSrc.indexOf('function matrixSpecFromParam')).matchAll(/'([a-z0-9_]+)'/g)].map(m => m[1]);
check([...allowKeys].sort(), [...labelKeys].sort(), 'SEC1 cause allowlist mirrors label keys');
// Queue/label lookups hardened even if a bad spec slips through.
check(priceMatrixQueue(livePs, { kind: 'queue', key: '__proto__' }).rows.length, 0,
    'SEC1 queue __proto__ no crash, empty');
check(priceMatrixQueue(livePs, { kind: 'queue', key: 'constructor' }).rows.length, 0,
    'SEC1 queue constructor no crash, empty');
const { matrixSpecLabel: specLabel } = new Function(
    'causeLabel', extractFunction(src, 'matrixSpecLabel') + '\nreturn { matrixSpecLabel };')(k => k);
check(specLabel({ kind: 'queue', key: '__proto__' }), '__proto__', 'SEC1 label __proto__ no crash');
check(specLabel({ kind: 'zone', key: 'constructor' }), 'constructor', 'SEC1 zone label constructor no crash');
checkTrue(src.includes('CSS.escape(key)'), 'SEC1 CSS.escape on focus selector');
// Honest queue labels (price judge).
check(specLabel({ kind: 'queue', key: 'band' }),
    'عدم توافق بازار (همهٔ عدم توافق‌ها، نه فقط عبور از باند ۵٪)',
    'band queue labelled all disagreement, not only 5% breaches');
checkTrue(specLabel({ kind: 'queue', key: 'stale' }).includes('فقط توافق بازار'),
    'stale scope honest: market agreement only');
checkTrue(specLabel({ kind: 'queue', key: 'margin' }).includes('مشورتی')
    && specLabel({ kind: 'queue', key: 'margin' }).includes('مسدودکننده'),
    'margin label splits advisory vs blocking');
checkTrue(src.includes("market_band_out:'عدم توافق بازار'"), 'cause label renamed عدم توافق بازار');
// REL3: unavailable payload + active filter is honest, never empty-list lie.
const { matrixQueueState } = new Function(queueConst
    + extractFunction(src, 'priceMatrixQueue') + '\n'
    + extractFunction(src, 'matrixQueueState') + '\nreturn { matrixQueueState };')();
for (const [ps, label] of [[null, 'null'], [{ ok: false }, 'ok:false'],
        [{ ok: true, by_region: {} }, 'no rows'], [{ by_region: {}, rows: [] }, 'missing ok']]) {
    const q = matrixQueueState(ps, { kind: 'zone', key: 'R3' });
    checkTrue(q.unavailable, `REL3 ${label} payload -> unavailable state`);
}
check(matrixQueueState(undefined, { kind: 'zone', key: 'R3' }).pending, true,
    'REL3 not-loaded payload is pending, told apart');
check(matrixQueueState({ ok: false }, { kind: 'zone', key: 'R3' }).pending, false,
    'REL3 failed payload is unavailable, not pending');
check(matrixQueueState(livePs, { kind: 'zone', key: 'R3' }).rows.length, 76,
    'REL3 healthy payload filters normally');
['if(queue?.unavailable) return true;',
 'وضعیت قیمت‌ها در دسترس نیست؛ فیلتر اعمال نشده و فهرست کامل نشان داده می‌شود',
 'در انتظار دریافت وضعیت قیمت‌ها…',
].forEach(text => checkTrue(src.includes(text), 'REL3 wiring: ' + text));
// UX1 positive path: >0 publication holds still opens system holds.
const ipanelHolds = interactiveView({ ...livePs, publication_holds_count: 2 });
const holdFacts = ipanelHolds.find('md-matrix-fact');
check(holdFacts.length, 4, 'UX1 positive holds count is a button again');
holdFacts[2].click();
check(holdsOpened, 1, 'UX1 positive publication holds opens system holds');

if (failures.length) {
    console.log(`FAIL ${failures.length}/${count}`);
    failures.forEach(f => console.log(' - ' + f));
    process.exit(1);
}
console.log(`PASS ${count} price-matrix panel checks`);
