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

echo "PASS phone-width workbench: nav flush at phone width + touch, badge fixed square, auto load-more on scroll, tap targets >= 44px/22px\n";
