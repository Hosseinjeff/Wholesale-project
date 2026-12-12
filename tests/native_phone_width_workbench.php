<?php
declare(strict_types=1);
// Phone-width workbench defects (owner verdict 2026-12-01 ~00:13, staging
// Products list, "آمادهٔ بررسی", 886×1920): sticky nav floats below the top
// edge, the initial-letter badge is squeezed to a sliver, scrolling to the
// bottom never loads more, and the card tabs / checkbox / dismiss × are too
// small to tap. Static harness: asserts the CSS rules and the JS wiring
// that fix each defect, plus the negative controls (desktop behaviour
// unchanged). Run: php tests/native_phone_width_workbench.php
function phone_check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$css = file_get_contents(__DIR__.'/../shop-wp/molavi-shop/includes/owner-dashboard.css');
$js = file_get_contents(__DIR__.'/../shop-wp/molavi-shop/includes/owner-dashboard.js');
phone_check($css !== false && $js !== false, 'workbench CSS and JS load');

// --- helpers ---------------------------------------------------------------
function rule_body(string $css, string $selector): string {
    // The selector must be followed by "{" (not by "s", ":", "[" ...), so
    // ".md-card-tab" never matches ".md-card-tabs" or "[data-attention]".
    if (!preg_match('/'.preg_quote($selector, '/').'\s*\{/', $css, $m, PREG_OFFSET_CAPTURE)) {
        throw new RuntimeException("rule not found: $selector");
    }
    $open = strpos($css, '{', $m[0][1]);
    phone_check($open !== false, "rule has no body: $selector");
    $depth = 0;
    for ($i = $open; $i < strlen($css); $i++) {
        if ($css[$i] === '{') $depth++;
        if ($css[$i] === '}') { $depth--; if ($depth === 0) return substr($css, $open + 1, $i - $open - 1); }
    }
    throw new RuntimeException("unbalanced braces in rule: $selector");
}
function media_blocks(string $css, string $prelude): array {
    $blocks = [];
    $offset = 0;
    while (($pos = strpos($css, $prelude, $offset)) !== false) {
        $open = strpos($css, '{', $pos);
        phone_check($open !== false, "media query has no body: $prelude");
        $depth = 0;
        for ($i = $open; $i < strlen($css); $i++) {
            if ($css[$i] === '{') $depth++;
            if ($css[$i] === '}') { $depth--; if ($depth === 0) { $blocks[] = substr($css, $open + 1, $i - $open - 1); $offset = $i + 1; break; } }
        }
        if ($depth !== 0) throw new RuntimeException("unbalanced braces in media query: $prelude");
    }
    return $blocks;
}
function px_value(string $body, string $property): ?float {
    if (!preg_match('/'.preg_quote($property, '/').'\s*:\s*([\d.]+)px/', $body, $m)) return null;
    return (float) $m[1];
}

// --- 1. sticky nav ---------------------------------------------------------
$navBase = rule_body($css, 'body.admin-bar #molavi-owner-workflow .md-navigation');
phone_check(px_value($navBase, 'top') === 32.0, 'desktop nav still pins under the fixed 32px admin bar');
$smallBlocks = media_blocks($css, '@media(max-width:782px)');
phone_check($smallBlocks !== [], 'max-width:782px media queries exist');
$navSmall = false;
foreach ($smallBlocks as $block) {
    phone_check(strpos($block, 'top:46px') === false, 'no nav rule still holds the 46px mobile admin-bar gap');
    if (preg_match('/body\.admin-bar\s+#molavi-owner-workflow\s+\.md-navigation\s*\{\s*top:0;?\s*\}/', $block)) $navSmall = true;
}
phone_check($navSmall, 'phone-width (<=782px) nav pins flush: top:0 under body.admin-bar');
$coarseBlocks = media_blocks($css, '@media (hover:none) and (pointer:coarse)');
phone_check($coarseBlocks !== [], 'coarse-pointer (touch) media query exists');
$navCoarse = false;
foreach ($coarseBlocks as $block) {
    if (preg_match('/body\.admin-bar\s+#molavi-owner-workflow\s+\.md-navigation\s*\{\s*top:0;?\s*\}/', $block)) $navCoarse = true;
}
phone_check($navCoarse, 'touch devices above 782px (e.g. 886px phone) nav pins flush: top:0');

// --- 2. initial-letter badge ------------------------------------------------
$mark = rule_body($css, '#molavi-owner-workflow .md-product-mark');
phone_check(px_value($mark, 'width') === 42.0, 'badge has a fixed width:42px so the grid column cannot squeeze it');
phone_check(px_value($mark, 'min-width') === 42.0, 'badge has min-width:42px');
phone_check(px_value($mark, 'height') === 42.0, 'badge stays a 42px square');

// --- 3. auto load-more ------------------------------------------------------
phone_check(strpos($js, 'IntersectionObserver') !== false, 'JS wires an IntersectionObserver for auto load-more');
phone_check(strpos($js, 'moreObserver.observe(more)') !== false, 'observer watches the "show more" button');
phone_check(strpos($js, 'const loadMore=()=>{state.limit+=24;paintList();};') !== false, 'load-more is one named action (limit+=24, repaint)');
phone_check(strpos($js, "button('نمایش بیشتر',loadMore,") !== false, 'the button still calls the same load-more action on tap');
phone_check(strpos($js, '!moreVisible&&!more.hidden') !== false, 'auto load-more fires only on a false→true visibility transition and only while more items remain');
phone_check(strpos($js, "button('نمایش بیشتر',()=>{state.limit+=24;paintList();}") === false, 'old inline tap-only handler is gone');

// --- 4. tap targets ---------------------------------------------------------
$tab = rule_body($css, '#molavi-owner-workflow .md-card-tab');
phone_check(px_value($tab, 'min-height') !== null && px_value($tab, 'min-height') >= 44.0, 'card tabs keep min-height >= 44px');
phone_check(preg_match('/padding:\s*([\d.]+)px\s+([\d.]+)px/', $tab, $pad) === 1 && (float) $pad[1] >= 10.0 && (float) $pad[2] >= 6.0,
    'card tabs have padding >= 10px vertical / 6px horizontal');
phone_check(strpos($css, '.md-card-tab {font-size:11px') === false, 'card tabs are no longer shrunk to 11px at phone width');
$box = rule_body($css, '#molavi-owner-workflow.molavi-dashboard input[type="checkbox"]');
foreach (['width', 'min-width', 'height', 'min-height'] as $prop) {
    phone_check(px_value($box, $prop) !== null && px_value($box, $prop) >= 22.0, "checkbox $prop is >= 22px");
}
$dismiss = rule_body($css, '#molavi-owner-workflow .md-activity-icon');
phone_check(px_value($dismiss, 'width') !== null && px_value($dismiss, 'width') >= 44.0, 'activity dismiss × is >= 44px wide');
phone_check(px_value($dismiss, 'height') !== null && px_value($dismiss, 'height') >= 44.0, 'activity dismiss × is >= 44px tall');
$source = rule_body($css, '#molavi-owner-workflow .md-activity-source');
phone_check(px_value($source, 'min-height') !== null && px_value($source, 'min-height') >= 44.0, 'activity source row is >= 44px tall');

// --- 5. tap targets: scrollable single-row tabs at phone width ----------
// Why scrolling, not a taller wrap: 7–8 tabs total ~680–830px wide
// (12px Tahoma labels + 16px padding + 12px gaps) against ~430px of
// card width at 500px and ~820px at 886px — wrapping is inevitable at
// both widths, so the row must scroll in one 44px row instead.
function media_rule_body(string $block, string $selector): ?string {
    if (!preg_match('/'.preg_quote($selector, '/').'\s*\{/', $block, $m, PREG_OFFSET_CAPTURE)) return null;
    $open = strpos($block, '{', $m[0][1]);
    if ($open === false) return null;
    $depth = 0;
    for ($i = $open; $i < strlen($block); $i++) {
        if ($block[$i] === '{') $depth++;
        if ($block[$i] === '}') { $depth--; if ($depth === 0) return substr($block, $open + 1, $i - $open - 1); }
    }
    return null;
}
$smallJoined = implode("\n", media_blocks($css, '@media(max-width:782px)'));
$coarseJoined = implode("\n", media_blocks($css, '@media (hover:none) and (pointer:coarse)'));
$tabsBase = rule_body($css, '#molavi-owner-workflow .md-card-tabs');
phone_check(strpos($tabsBase, 'flex-wrap:wrap') !== false, 'desktop tab row still wraps (unchanged)');
foreach (['<=782px' => $smallJoined, 'coarse-pointer (886px phone)' => $coarseJoined] as $label => $ctx) {
    $tabs = media_rule_body($ctx, '#molavi-owner-workflow .md-card-tabs');
    phone_check($tabs !== null, "tab row rule exists at phone width ($label)");
    phone_check(strpos($tabs, 'flex-wrap:nowrap') !== false, "tab row does not wrap at phone width ($label)");
    phone_check(strpos($tabs, 'overflow-x:auto') !== false, "tab row scrolls horizontally at phone width ($label)");
    $tab = media_rule_body($ctx, '#molavi-owner-workflow .md-card-tab');
    phone_check($tab !== null, "tab rule exists at phone width ($label)");
    phone_check(strpos($tab, 'white-space:nowrap') !== false, "tab labels never wrap inside a tab ($label)");
    phone_check(strpos($tab, 'flex:0 0 auto') !== false, "tabs keep their natural width in the scroll row ($label)");
    $tabHeight = px_value($tab, 'height') ?? px_value($tab, 'min-height');
    phone_check($tabHeight !== null && $tabHeight >= 44.0, "tabs are 44px tall at phone width ($label)");
    $held = media_rule_body($ctx, '#molavi-owner-workflow .md-filter-held');
    phone_check($held !== null && px_value($held, 'min-height') !== null && px_value($held, 'min-height') >= 44.0,
        '"فقط توقفدار" label row is a 44px tap target ('.$label.')');
    $heldBox = media_rule_body($ctx, '#molavi-owner-workflow.molavi-dashboard .md-filter-held input[type="checkbox"]');
    phone_check($heldBox !== null, 'held-filter checkbox rule exists at phone width ('.$label.')');
    foreach (['width', 'height'] as $prop) {
        phone_check(px_value($heldBox, $prop) !== null && px_value($heldBox, $prop) >= 28.0, "held-filter checkbox $prop is >= 28px ($label)");
    }
    $glyph = media_rule_body($ctx, '#molavi-owner-workflow .md-activity-icon .dashicons');
    phone_check($glyph !== null && px_value($glyph, 'font-size') !== null && px_value($glyph, 'font-size') >= 20.0,
        'dismiss × glyph is >= 20px inside its 44px button ('.$label.')');
}
// Desktop unchanged: the base checkbox stays 22px and the base activity
// glyph stays 16px — only the phone-width contexts grow them.
phone_check(px_value($box, 'width') === 22.0, 'desktop checkbox stays 22px (only the held-filter box grows at phone width)');
$glyphBase = rule_body($css, '#molavi-owner-workflow .md-activity-list .dashicons');
phone_check(px_value($glyphBase, 'font-size') === 16.0, 'desktop activity glyph stays 16px');

// --- 6. live-check polish 2026-12-12 ---------------------------------------
// Group badge: full-width row under heading, never narrow column beside it.
$badge = rule_body($css, '#molavi-owner-workflow .md-variant-group-badge');
phone_check(strpos($badge, 'flex:1 1 100%') !== false, 'group badge takes a full-width row under the heading');
phone_check(strpos($js, 'md-badge md-variant-group-badge') !== false, 'JS tags the group badge');
phone_check(strpos($smallJoined, '.md-variant-group-badge {grid-column:1 / -1') !== false, 'phone grid header: badge spans all columns');
// Held filter: own full filter row at phone width, 44px box, label span nowrap.
phone_check(strpos($smallJoined, '.md-filters .md-filter-held {grid-column:1 / -1') !== false, 'held filter gets its own full filter row at phone width');
phone_check(strpos($js, "el('span','فقط توقف‌دار','md-filter-held-text')") !== false, 'held label text is a nowrap span');
$heldText = rule_body($css, '#molavi-owner-workflow .md-filter-held-text');
phone_check(strpos($heldText, 'white-space:nowrap') !== false, 'held label never wraps under the checkbox');

echo "PASS phone-width workbench: nav flush at phone width + touch, badge fixed square, auto load-more on scroll, tap targets >= 44px/22px, tabs scroll in one 44px row at phone width\n";
