// Streamline funnel removal («مسیر انتشار» removed 2026-11-26, owner decision,
// voice call ~21:35): Node harness.
// Run: node tests/remove_streamline_funnel.cjs
// The funnel was NOT what the owner intended — the stuck step belongs ON THE
// CARDS themselves (the per-card «مراحل انتشار این کالا» step trace, which
// already exists and is covered by tests/step_trace_render.cjs). This harness
// proves on the CURRENT worktree files that the separate funnel view is gone:
//   (a) the nav list does NOT contain «مسیر انتشار» / 'streamline';
//   (b) ?view=streamline is NOT a known view — the view whitelist is exactly
//       ['products','references','sources','system','pricing'] and an unknown
//       view falls through to 'products' (or 'sources' for a reextract);
//   (c) no funnel CSS class (.md-funnel / .md-streamline) remains in
//       owner-dashboard.css;
//   (d) no 'streamline' string remains in owner-dashboard.js.
'use strict';
const fs = require('fs');
const path = require('path');

const repoRoot = path.join(__dirname, '..');

let pass = 0;
let fail = 0;
function check(label, actual, expected) {
    const ok = JSON.stringify(actual) === JSON.stringify(expected);
    if (ok) { pass++; console.log('PASS ' + label); }
    else { fail++; console.log(`FAIL ${label}: expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`); }
}

const dashboardSrc = fs.readFileSync(path.join(repoRoot, 'shop-wp', 'molavi-shop', 'includes', 'owner-dashboard.js'), 'utf8');
const cssSrc = fs.readFileSync(path.join(repoRoot, 'shop-wp', 'molavi-shop', 'includes', 'owner-dashboard.css'), 'utf8');

// --- (a) the nav list has no funnel entry ---
check('(a) nav does not contain «مسیر انتشار»', dashboardSrc.includes('مسیر انتشار'), false);
check('(a) nav list is exactly the five pre-funnel entries', dashboardSrc.includes(
    "[['products','محصولات'],['references','فهرست مرجع'],['sources','پیام‌های منبع'],['system','وضعیت سیستم']].forEach(([key,label])=>{"), true);

// --- (b) ?view=streamline is not a known view ---
check('(b) view whitelist is exactly the five pre-funnel views', dashboardSrc.includes(
    "view:['products','references','sources','system','pricing'].includes(params.get('view')) ? params.get('view')"), true);
check('(b) unknown view falls through to products', dashboardSrc.includes(
    ": params.get('workbench_action') === 'reextract' || location.hash.includes('reextract') ? 'sources' : 'products'"), true);

// --- (c) no funnel CSS ---
check('(c) no .md-funnel class in owner-dashboard.css', cssSrc.includes('.md-funnel'), false);
check('(c) no .md-streamline class in owner-dashboard.css', cssSrc.includes('.md-streamline'), false);

// --- (d) no 'streamline' string anywhere in the dashboard JS ---
check("(d) no 'streamline' string in owner-dashboard.js", dashboardSrc.toLowerCase().includes('streamline'), false);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
