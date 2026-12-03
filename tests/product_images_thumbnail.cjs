// WP-media thumbnail URL choice (thumbnail fix 2026-12-01): a stored WP
// media URL wins over the per-bot Telegram file id; /media/file stays the
// fallback; an invalid media URL and an invalid file id both yield null
// (the card then shows the letter badge, never a broken image).
// Extracts the real molaviThumbnailUrl from includes/owner-workflows.js
// by brace matching and evaluates it — pure function, no DOM, no browser.
// Run: node tests/product_images_thumbnail.cjs
'use strict';
const fs = require('fs');
const path = require('path');

const repoRoot = path.join(__dirname, '..');
const workflowsPath = path.join(repoRoot, 'shop-wp', 'molavi-shop', 'includes', 'owner-workflows.js');
const src = fs.readFileSync(workflowsPath, 'utf8');

function extractFunction(source, name) {
    const start = source.indexOf(`    function ${name}(`);
    if (start === -1) throw new Error(`function ${name} not found`);
    let depth = 0;
    let i = source.indexOf('{', start);
    for (; i < source.length; i++) {
        if (source[i] === '{') depth++;
        if (source[i] === '}') { depth--; if (depth === 0) break; }
    }
    return source.slice(start, i + 1);
}

const fnSrc = extractFunction(src, 'molaviThumbnailUrl');
const molaviThumbnailUrl = eval(`(${fnSrc.replace('function molaviThumbnailUrl', 'function')})`);

let pass = 0, fail = 0;
function check(ok, label, detail) {
    if (ok) { pass++; console.log(`PASS ${label}`); }
    else { fail++; console.log(`FAIL ${label}` + (detail ? ` — ${detail}` : '')); }
}
const API = 'https://setup-unlimited-latter.ngrok-free.dev';
const FILE = 'AgACAgQAAxkBAAAA1';
const MEDIA = 'https://staging.molavisale.ir/wp-content/uploads/molavi-abc.jpg';

check(molaviThumbnailUrl(FILE, MEDIA, API) === MEDIA, 'media url wins over file id');
check(molaviThumbnailUrl(FILE, null, API) === `${API}/media/file/${FILE}`, 'no media url falls back to /media/file');
check(molaviThumbnailUrl(FILE, '', API) === `${API}/media/file/${FILE}`, 'empty media url falls back to /media/file');
check(molaviThumbnailUrl(FILE, 'not a url', API) === `${API}/media/file/${FILE}`, 'invalid media url falls back to /media/file');
check(molaviThumbnailUrl(FILE, 'ftp://example.com/x.jpg', API) === `${API}/media/file/${FILE}`, 'non-http media url falls back to /media/file');
check(molaviThumbnailUrl('bad id!', MEDIA, API) === MEDIA, 'media url wins even with an invalid file id');
check(molaviThumbnailUrl('bad id!', null, API) === null, 'invalid file id and no media url is null');
check(molaviThumbnailUrl('', null, API) === null, 'empty file id and no media url is null');
check(molaviThumbnailUrl(null, null, API) === null, 'null file id and no media url is null');

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail > 0 ? 1 : 0);
