// Funnel strip fit (owner request 2026-11-26): the «مسیر انتشار» 7-step strip
// was wider than the viewport — step 7 (انتشار / فروشگاه) was cut off until
// horizontal scroll (browser check 2026-11-26 19:52-19:54, viewport 1919x998).
// Root cause: the strip's minimum width exceeded the space it lives in.
// The workbench shell caps at max-width:1240px and .md-main pads 28px each
// side, so the funnel has 1184px. The old rules needed
//   7 steps x 150px min-width + 6 arrows (~18px) + 12 gaps x 6px = ~1242px
// — about 58px too wide, so flex could not shrink the steps and the strip
// scrolled. The fix tightens the strip (min-width 120px, gap 4px, no
// horizontal overflow) so the minimum is ~1002px, inside the 1184px.
// This harness reads the CSS and proves the strip fits at desktop width,
// and that the narrow-screen column layout is still intact.
// Run: node tests/funnel_strip_fit.cjs [path-to-owner-dashboard.css]
//   (default: the worktree's own CSS). Negative control: run it against the
//   base CSS (git show 4a401b8:... > /tmp/base.css) — it must FAIL there.
// No browser, no jsdom: pure arithmetic on the parsed stylesheet.
'use strict';
const fs = require('fs');
const path = require('path');

const repoRoot = path.join(__dirname, '..');
const cssPath = process.argv[2]
    || path.join(repoRoot, 'shop-wp', 'molavi-shop', 'includes', 'owner-dashboard.css');
const css = fs.readFileSync(cssPath, 'utf8');

let pass = 0;
let fail = 0;
function check(label, actual, expected) {
    const ok = JSON.stringify(actual) === JSON.stringify(expected);
    if (ok) { pass++; console.log('PASS', label); }
    else { fail++; console.log('FAIL', label, '\n  expected:', JSON.stringify(expected), '\n  actual:  ', JSON.stringify(actual)); }
}
function checkTrue(label, ok, detail) {
    if (ok) { pass++; console.log('PASS', label); }
    else { fail++; console.log('FAIL', label, '\n  detail:', detail); }
}

// --- Helpers: pull a declaration block for a selector, first match only
// (the top-level rule; the narrow-screen overrides live inside @media). ---
function ruleBody(selectorPattern) {
    const re = new RegExp(selectorPattern + '\\s*\\{([^}]*)\\}');
    const m = css.match(re);
    if (!m) throw new Error('rule not found: ' + selectorPattern);
    return m[1];
}
function px(body, prop) {
    const m = body.match(new RegExp(prop + '\\s*:\\s*([\\d.]+)px'));
    if (!m) throw new Error('declaration not found: ' + prop + ' in {' + body + '}');
    return parseFloat(m[1]);
}
function decl(body, prop) {
    const m = body.match(new RegExp(prop + '\\s*:\\s*([^;]+);'));
    if (!m) throw new Error('declaration not found: ' + prop + ' in {' + body + '}');
    return m[1].trim();
}
// Extract the @media(max-width:782px) block that holds the funnel rules
// (there are several 782px blocks; pick the one mentioning .md-funnel).
function mediaBlock() {
    let from = 0;
    for (;;) {
        const start = css.indexOf('@media(max-width:782px)', from);
        if (start < 0) throw new Error('@media(max-width:782px) block with .md-funnel not found');
        const open = css.indexOf('{', start);
        let depth = 0;
        for (let i = open; i < css.length; i++) {
            if (css[i] === '{') depth++;
            else if (css[i] === '}') {
                depth--;
                if (depth === 0) {
                    const block = css.slice(open + 1, i);
                    if (block.includes('.md-funnel')) return block;
                    from = i + 1;
                    break;
                }
            }
        }
        if (from <= start) throw new Error('unbalanced braces in @media block');
    }
}

// --- Step count: the live funnel renders STREAMLINE_STEPS (owner-dashboard.js). ---
const jsPath = path.join(repoRoot, 'shop-wp', 'molavi-shop', 'includes', 'owner-dashboard.js');
const js = fs.readFileSync(jsPath, 'utf8');
const stepsStart = js.indexOf('const STREAMLINE_STEPS=[');
if (stepsStart < 0) throw new Error('STREAMLINE_STEPS not found in owner-dashboard.js');
const stepsEnd = js.indexOf('];', stepsStart);
const stepCount = (js.slice(stepsStart, stepsEnd).match(/key:'/g) || []).length;
check('funnel renders 7 steps (STREAMLINE_STEPS)', stepCount, 7);
const STEPS = stepCount;

// --- The space the strip lives in, read from the same stylesheet. ---
const shellBody = ruleBody('#molavi-owner-workflow\\.molavi-dashboard');
const containerMax = px(shellBody, 'max-width');
check('workbench shell max-width', containerMax, 1240);
const mainBody = ruleBody('#molavi-owner-workflow \\.md-main');
const mainPadMatch = mainBody.match(/padding\s*:\s*([\d.]+)px(?:\s+([\d.]+)px)?/);
if (!mainPadMatch) throw new Error('.md-main padding not found');
const mainPadX = mainPadMatch[2] ? parseFloat(mainPadMatch[2]) : parseFloat(mainPadMatch[1]);
check('.md-main horizontal padding (each side)', mainPadX, 28);
const available = containerMax - 2 * mainPadX;
check('funnel available width (1240 - 2x28)', available, 1184);

// --- The strip itself: top-level .md-funnel / .md-funnel-step rules. ---
const funnelBody = ruleBody('#molavi-owner-workflow \\.md-funnel');
const stepBody = ruleBody('#molavi-owner-workflow \\.md-funnel-step');
const arrowBody = ruleBody('#molavi-owner-workflow \\.md-funnel-arrow');
const gap = px(funnelBody, 'gap');
const minWidth = px(stepBody, 'min-width');
const arrowFont = px(arrowBody, 'font-size');
const overflowX = decl(funnelBody, 'overflow-x');

checkTrue('strip never scrolls horizontally (overflow-x is visible, not auto/scroll)',
    overflowX === 'visible', 'overflow-x: ' + overflowX);
// Items in the row: N steps + (N-1) arrows; gaps between every pair of items.
const items = 2 * STEPS - 1;
const gaps = items - 1;
// The "→" glyph is ~1em wide in Tahoma; use the arrow font-size as its width.
const arrowWidth = arrowFont;
const minStrip = STEPS * minWidth + (STEPS - 1) * arrowWidth + gaps * gap;
console.log(`  strip minimum: ${STEPS}x${minWidth} + ${STEPS - 1}x${arrowWidth} arrows + ${gaps}x${gap} gaps = ${minStrip}px vs ${available}px available`);
checkTrue(`strip minimum (${minStrip}px) fits the ${available}px workbench content width`,
    minStrip <= available, `needs ${minStrip}px, has ${available}px`);
// Worst case: arrows render up to 1.5em wide — the strip must still fit.
const worstStrip = STEPS * minWidth + (STEPS - 1) * arrowWidth * 1.5 + gaps * gap;
checkTrue(`strip still fits with arrows at 1.5em (${worstStrip}px)`,
    worstStrip <= available, `needs ${worstStrip}px, has ${available}px`);
checkTrue('strip keeps slack (>=100px) so step 7 is never clipped',
    available - minStrip >= 100, `slack is ${available - minStrip}px`);

// --- Narrow-screen layout: the @media rule that stacks the steps vertically. ---
const media = mediaBlock();
checkTrue('narrow-screen rule still stacks the strip vertically',
    /#molavi-owner-workflow\s+\.md-funnel\s*\{[^}]*flex-direction\s*:\s*column/.test(media),
    'no flex-direction:column for .md-funnel inside @media(max-width:782px)');
checkTrue('narrow-screen rule still lets steps shrink to full width',
    /#molavi-owner-workflow\s+\.md-funnel-step\s*\{[^}]*min-width\s*:\s*0/.test(media),
    'no min-width:0 for .md-funnel-step inside @media(max-width:782px)');
checkTrue('narrow-screen rule keeps the arrows rotated for the column',
    /#molavi-owner-workflow\s+\.md-funnel-arrow\s*\{[^}]*transform\s*:\s*rotate\(90deg\)/.test(media),
    'no rotate(90deg) for .md-funnel-arrow inside @media(max-width:782px)');

console.log(`\n${pass} PASS, ${fail} FAIL`);
if (fail) process.exit(1);
console.log('ALL FUNNEL-STRIP FIT CHECKS PASSED');
