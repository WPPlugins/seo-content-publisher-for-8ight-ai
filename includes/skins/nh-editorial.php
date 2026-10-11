<?php
/**
 * Preset nh-editorial (1.8.0, 2026-10-09, Nadav): an editorial layout for a premium
 * new-home builder, set inside the site's own blog column. Colours and fonts are the
 * client's own (red #c4122f, navy #002e57, ink #212121; DM Serif Display and Open Sans,
 * which the theme already loads). Every colour passes WCAG AA on white.
 *
 * Its bodies carry their title as the first h2 and use their own block labels, so this
 * preset brings its own builder (the 'build' key) instead of the shared one. The builder
 * only adds classes and a short header; every stored word stays in place and in order:
 *   - a type-only brand line and an optional dateline (per post slug, set by hand);
 *   - classes on the title, the stored byline, the lede, the hero figure, the contents,
 *     the key takeaways, tables (with data-label for phones), the closing panel, sources
 *     and the questions section;
 *   - a byline "By <name> · Published <date>" only when the body has none of its own.
 * Inline styles are kept; the stylesheet overrides them where it must. Nothing moves.
 * Config (through /fix-settings, config.*): brand, byline, datelines {slug: text}.
 */

if (!defined('ABSPATH')) exit;

add_filter('eightai_article_skin_presets', function ($presets) {
    $presets['nh-editorial'] = [
        'css'      => 'eightai_skin_css_nh_editorial',
        'build'    => 'eightai_skin_build_nh_editorial',
        'defaults' => ['title' => 'none', 'faq_kicker' => 'Questions and answers'],
    ];
    return $presets;
});

// The preset's own config keys, kept by the shared cleaner through its filter.
add_filter('eightai_article_skin_clean_config', function ($c, $raw) {
    if (isset($raw['byline']) && is_string($raw['byline'])) $c['byline'] = sanitize_text_field($raw['byline']);
    if (!empty($raw['datelines']) && is_array($raw['datelines'])) {
        $d = [];
        foreach ($raw['datelines'] as $slug => $text) {
            $slug = sanitize_title((string) $slug);
            $text = sanitize_text_field((string) $text);
            if ($slug !== '' && $text !== '' && strlen($text) <= 40) $d[$slug] = $text;
            if (count($d) >= 500) break;
        }
        $c['datelines'] = $d;
    }
    return $c;
}, 10, 2);

// A skinned post with no real category gets a body class, so the site's own rules can
// hide the theme's "Category: Uncategorized" line on that post only.
add_filter('body_class', function ($classes) {
    $s = function_exists('eightai_skin_for_request') ? eightai_skin_for_request() : null;
    if (!$s || ($s['preset'] ?? '') !== 'nh-editorial') return $classes;
    foreach ((array) get_the_category(get_queried_object_id()) as $t) {
        if ($t->slug !== 'uncategorized') return $classes;
    }
    $classes[] = 'ed-uncategorized';
    return $classes;
});

function eightai_skin_build_nh_editorial($content, $post, $s) {
    $cfg = $s['config'];
    $c = $content;
    $at = strpos($c, 'data-sb="article-wrap"');
    if ($at === false) $at = strpos($c, 'data-8ight="article-wrap"');
    if ($at === false) return $content;
    $open = strrpos(substr($c, 0, $at), '<div');
    if ($open === false) return $content;

    // the title: the body's first h2, right after the wrap opens
    $c = preg_replace('~(<div\b[^>]*\bdata-(?:sb|8ight)="article-wrap"[^>]*>\s*)<h2\b~', '$1<h2 class="ed-title"', $c, 1, $n);
    if (!is_string($c) || !$n) return $content;

    // the byline: the body's own, or one line under the title
    $c2 = preg_replace('~<div style="display:flex;align-items:center;gap:12px[^"]*"(?=>\s*<div[^>]*>\s*<strong[^>]*>By )~', '$0 class="ed-byline"', $c, 1, $n);
    if (is_string($c2) && $n) {
        $c = $c2;
    } elseif (!empty($cfg['byline'])) {
        $by = '<p class="ed-byline">By <b>' . esc_html($cfg['byline']) . '</b>&nbsp;&middot;&nbsp;Published <time datetime="'
            . esc_attr(get_the_date('Y-m-d', $post)) . '">' . esc_html(get_the_date('F j, Y', $post)) . '</time></p>';
        $c2 = preg_replace('~(<h2 class="ed-title".*?</h2>)~s', '$1' . "\n" . str_replace(['\\', '$'], ['\\\\', '\\$'], $by), $c, 1);
        if (is_string($c2)) $c = $c2;
    }

    // the lede: the first plain paragraph of 80+ characters after the title
    $t0 = strpos($c, '</h2>');
    if ($t0 !== false && preg_match_all('~<p>(.*?)</p>~s', $c, $ms, PREG_OFFSET_CAPTURE, $t0)) {
        foreach ($ms[0] as $i => $m) {
            $plain = trim(html_entity_decode(wp_strip_all_tags($ms[1][$i][0]), ENT_QUOTES, 'UTF-8'));
            if (strlen($plain) >= 80) { $c = substr_replace($c, '<p class="ed-lede">', $m[1], 3); break; }
        }
    }

    // classes on the blocks the body already has; nothing moves
    $rep = [
        ['~<figure data-hero=~', '<figure class="ed-lead-fig" data-hero='],
        ['~<div style="([^"]*)">(\s*<p[^>]*>In this article</p>)~', '<div class="ed-toc" style="$1">$2'],
        ['~<div style="([^"]*)">(\s*<p[^>]*>Key takeaways</p>)~', '<div class="ed-keys" style="$1">$2'],
        ['~<div style="(background:#0f172a[^"]*)">~', '<div class="ed-cta" style="$1">'],
        ['~<h2\b([^>]*)>Sources</h2>(\s*)<ul\b~', '<h2 class="ed-sources-h"$1>Sources</h2>$2<ul class="ed-sources"'],
    ];
    foreach ($rep as $r) {
        $c2 = preg_replace($r[0], $r[1], $c, 1);
        if (is_string($c2)) $c = $c2;
    }

    // tables: each cell carries its column head, so phones can stack the rows
    $c2 = preg_replace_callback('~<table\b.*?</table>~s', function ($m) {
        $t = $m[0];
        preg_match_all('~<th\b[^>]*>(.*?)</th>~s', $t, $h);
        $heads = array_map(function ($x) { return trim(html_entity_decode(wp_strip_all_tags($x), ENT_QUOTES, 'UTF-8')); }, $h[1]);
        if (!$heads) return $t;
        $t = preg_replace_callback('~<tr\b.*?</tr>~s', function ($r) use ($heads) {
            $k = 0;
            return preg_replace_callback('~<td(?=[\s>])~', function () use (&$k, $heads) {
                $lab = $heads[$k++] ?? '';
                return $lab === '' ? '<td' : '<td data-label="' . esc_attr($lab) . '"';
            }, $r[0]);
        }, $t);
        return preg_replace('~<table\b~', '<table class="ed-stack"', $t, 1);
    }, $c);
    if (is_string($c2)) $c = $c2;

    // the questions: from their heading to the next h2, in one section; the end mark on
    // the last paragraph of the story before them
    if (preg_match('~<h2\b[^>]*>\s*Frequently asked questions\s*</h2>~i', $c, $fm, PREG_OFFSET_CAPTURE)) {
        $fs  = $fm[0][1];
        $nx  = strpos($c, '<h2', $fs + strlen($fm[0][0]));
        $nx  = $nx === false ? strlen($c) : $nx;
        $sec = '<section class="ed-faq">' . rtrim(substr($c, $fs, $nx - $fs)) . "\n</section>\n\n";
        $c   = substr($c, 0, $fs) . $sec . substr($c, $nx);
        $lp  = strrpos(substr($c, 0, $fs), '<p>');
        if ($lp !== false) $c = substr_replace($c, '<p class="ed-last">', $lp, 3);
    }

    // the header: brand line, then the dateline when this post has one
    $brand = isset($cfg['brand']) && $cfg['brand'] !== '' ? $cfg['brand'] : html_entity_decode(get_bloginfo('name'), ENT_QUOTES, 'UTF-8');
    $dl    = $cfg['datelines'][$post->post_name] ?? '';
    $mast  = '<header class="ed-mast"><p class="ed-name">' . esc_html($brand) . '</p>'
           . ($dl !== '' ? '<p class="ed-dateline">' . esc_html($dl) . '</p>' : '') . '</header>' . "\n";
    $open = strrpos(substr($c, 0, strpos($c, 'article-wrap')), '<div');
    $c = substr($c, 0, $open) . $mast . substr($c, $open);
    return '<div class="ed-skin ed-preset-nh-editorial">' . $c . '</div>';
}

function eightai_skin_css_nh_editorial() {
    return <<<'CSS'
.ed-skin{--ed-accent:#c4122f;--ed-deep:#002e57;--ed-ink:#212121;--ed-body:#333333;--ed-mute:#5c5c5c;--ed-line:#dcd8d0;--ed-paper:#ffffff;--ed-stone:#f6f4f0;--ed-display:"DM Serif Display",Georgia,"Times New Roman",serif;--ed-text:"Open Sans",-apple-system,"Segoe UI",Roboto,sans-serif;color:var(--ed-body);font-family:var(--ed-text);overflow-wrap:break-word}.ed-skin *,.ed-skin *::before,.ed-skin *::after{box-sizing:border-box}.ed-skin [data-sb="article-wrap"]{max-width:760px !important;padding:0 !important;margin:0 auto !important}.ed-mast{border-top:2px solid var(--ed-ink);padding-top:16px;margin:0 0 32px}.ed-name{margin:0 !important;font:400 30px/1.1 var(--ed-display) !important;letter-spacing:.005em;color:var(--ed-deep) !important}.ed-dateline{margin:14px 0 0 !important;padding:10px 0 0 !important;border-top:1px solid var(--ed-line);font:700 11.5px/1.4 var(--ed-text) !important;letter-spacing:.16em;text-transform:uppercase;color:var(--ed-ink) !important}.ed-skin h2.ed-title{font:400 clamp(34px,4.4vw,50px)/1.08 var(--ed-display) !important;letter-spacing:-.005em !important;color:var(--ed-ink) !important;margin:0 0 22px !important;text-wrap:balance}.ed-skin h2.ed-title::after{content:"";display:block;width:56px;height:3px;background:var(--ed-accent);margin-top:22px}.ed-skin .ed-byline{margin:0 0 30px !important;display:block !important}.ed-skin .ed-byline,.ed-skin .ed-byline *{font:600 11.5px/1.6 var(--ed-text) !important;letter-spacing:.14em;text-transform:uppercase;color:var(--ed-mute) !important}.ed-skin .ed-byline strong,.ed-skin .ed-byline b{color:var(--ed-ink) !important;font-weight:700 !important}.ed-skin .ed-byline br{display:none}.ed-skin .ed-byline strong + br + span::before{content:"\00a0\00b7\00a0 "}.ed-skin [data-sb="article-wrap"] p,.ed-skin [data-sb="article-wrap"] li{font-family:var(--ed-text);font-size:17px;line-height:1.75;color:var(--ed-body)}.ed-skin [data-sb="article-wrap"] p{margin:0 0 22px}.ed-skin [data-sb="article-wrap"] strong{color:var(--ed-ink)}.ed-skin [data-sb="article-wrap"] a{color:var(--ed-deep) !important;text-decoration:underline !important;text-decoration-thickness:1px !important;text-underline-offset:3px;font-weight:inherit !important}.ed-skin [data-sb="article-wrap"] a:hover{color:var(--ed-accent) !important}.ed-skin p.ed-lede{font-size:19.5px !important;line-height:1.68 !important;color:var(--ed-ink) !important}.ed-skin p.ed-lede::first-letter{float:left;font:400 4.1em/.8 var(--ed-display);color:var(--ed-accent);margin:.08em .1em 0 0}.ed-skin [data-sb="article-wrap"]>h2:not(.ed-title){font:400 clamp(26px,3.2vw,34px)/1.15 var(--ed-display) !important;letter-spacing:0 !important;color:var(--ed-ink) !important;margin:58px 0 18px !important;scroll-margin-top:90px}.ed-skin [data-sb="article-wrap"]>h2:not(.ed-title)::before{content:"";display:block;width:28px;height:3px;background:var(--ed-accent);margin-bottom:18px}.ed-skin [data-sb="article-wrap"] h3{font:400 22px/1.25 var(--ed-display) !important;color:var(--ed-ink) !important;letter-spacing:0 !important}.ed-skin p.ed-last::after{content:"";display:inline-block;width:.5em;height:.5em;background:var(--ed-accent);margin-left:.45em;vertical-align:baseline}.ed-skin figure{margin:40px 0 !important}.ed-skin figure img{display:block;width:100% !important;max-width:100% !important;height:auto !important;border-radius:0 !important}.ed-skin figcaption{font:400 13px/1.55 var(--ed-text) !important;color:var(--ed-mute) !important;margin-top:10px !important;padding-left:30px;position:relative}.ed-skin figcaption::before{content:"";position:absolute;left:0;top:.75em;width:18px;height:1px;background:var(--ed-accent)}.ed-skin figure.ed-lead-fig{margin:6px 0 40px !important}.ed-skin .ed-toc{background:transparent !important;border:0 !important;border-top:2px solid var(--ed-ink) !important;border-bottom:1px solid var(--ed-line) !important;border-radius:0 !important;padding:18px 0 14px !important;margin:36px 0 !important}.ed-skin .ed-toc>p{font:600 11.5px/1.4 var(--ed-text) !important;letter-spacing:.2em !important;color:var(--ed-accent) !important;margin:0 0 12px !important}.ed-skin .ed-toc ol{list-style:none !important;padding:0 !important;margin:0 !important;counter-reset:edtoc;columns:2 300px;column-gap:36px}.ed-skin .ed-toc li{counter-increment:edtoc;break-inside:avoid;display:flex;gap:12px;padding:7px 0;border-top:1px solid var(--ed-line);font-size:15px !important;line-height:1.45 !important}.ed-skin .ed-toc li::before{content:counter(edtoc);font:400 18px/1.2 var(--ed-display);color:var(--ed-accent);min-width:1.2em}.ed-skin .ed-toc a{color:var(--ed-ink) !important;text-decoration:none !important}.ed-skin .ed-toc a:hover{color:var(--ed-accent) !important;text-decoration:underline !important}.ed-skin .ed-keys{background:var(--ed-stone) !important;border:0 !important;border-left:3px solid var(--ed-accent) !important;box-shadow:none !important;border-radius:0 !important;padding:26px 30px !important;margin:36px 0 !important}.ed-skin .ed-keys>p:first-child{font:400 24px/1.2 var(--ed-display) !important;color:var(--ed-ink) !important;margin:0 0 14px !important}.ed-skin .ed-keys li{font-size:16px !important;line-height:1.7 !important;margin:0 0 8px}.ed-skin [data-sb="article-wrap"] div[style*="overflow-x"]{margin:36px 0 !important;-webkit-overflow-scrolling:touch}.ed-skin table{border-collapse:collapse !important;font-size:15px !important;color:var(--ed-body) !important;border-top:2px solid var(--ed-ink) !important}.ed-skin table thead tr{background:transparent !important}.ed-skin table th{background:transparent !important;border:0 !important;border-bottom:1px solid var(--ed-ink) !important;font:600 11px/1.4 var(--ed-text) !important;letter-spacing:.14em;text-transform:uppercase;color:var(--ed-mute) !important;padding:12px 14px 10px !important;vertical-align:bottom}.ed-skin table td{border:0 !important;border-bottom:1px solid var(--ed-line) !important;padding:13px 14px !important;vertical-align:top;line-height:1.55 !important}.ed-skin table td:first-child{color:var(--ed-ink) !important;font-weight:600}.ed-skin table tr[style*="background"]{background:var(--ed-stone) !important}.ed-skin table + p,.ed-skin div[style*="overflow-x"] + p[style*="font-size:14px"]{font-size:13px !important;color:var(--ed-mute) !important}.ed-skin .ed-faq{background:var(--ed-stone);padding:34px 34px 14px;margin:58px 0 40px;clear:both}.ed-skin .ed-faq>h2{font:400 clamp(26px,3.2vw,34px)/1.15 var(--ed-display) !important;color:var(--ed-ink) !important;letter-spacing:0 !important;margin:0 0 8px !important;scroll-margin-top:90px}.ed-skin .ed-faq>h2::before{content:"Questions and answers";content:"Questions and answers" / "";display:block;width:auto !important;height:auto !important;background:none !important;font:600 11.5px/1.4 var(--ed-text);letter-spacing:.2em;text-transform:uppercase;color:var(--ed-accent);margin-bottom:12px}.ed-skin .ed-faq h3{font-size:21px !important;margin:0 !important;padding:22px 0 8px !important;border-top:1px solid var(--ed-line)}.ed-skin .ed-faq h2 + h3{border-top:0}.ed-skin .ed-faq p{font-size:16px !important;margin:0 0 6px !important}.ed-skin [data-sb="article-wrap"]>h2.ed-sources-h{font:600 12px/1.4 var(--ed-text) !important;letter-spacing:.2em !important;text-transform:uppercase;color:var(--ed-ink) !important;margin:44px 0 12px !important;padding-top:16px;border-top:2px solid var(--ed-ink)}.ed-skin [data-sb="article-wrap"]>h2.ed-sources-h::before{display:none !important}.ed-skin ul.ed-sources{list-style:none !important;padding:0 !important;margin:0 0 30px !important}.ed-skin ul.ed-sources li{font-size:13.5px !important;line-height:1.6 !important;color:var(--ed-mute) !important;padding:6px 0;border-bottom:1px solid var(--ed-line)}.ed-skin ul.ed-sources a{color:var(--ed-mute) !important}.ed-skin .ed-cta{background:var(--ed-deep) !important;border-radius:0 !important;padding:34px 34px 30px !important;margin:44px 0 0 !important}.ed-skin .ed-cta>p:first-child{font:400 clamp(25px,3vw,30px)/1.2 var(--ed-display) !important;color:#ffffff !important}.ed-skin .ed-cta>p:nth-child(2){color:#dfe6ee !important;font-size:16px !important}.ed-skin .ed-cta a{color:#ffffff !important}.ed-skin .ed-cta a[style*="background"]{background:var(--ed-accent) !important;color:#ffffff !important;border-radius:0 !important;text-decoration:none !important;font:600 13px/1 var(--ed-text) !important;letter-spacing:.12em;text-transform:uppercase;padding:16px 22px !important;margin:4px 10px 4px 0}.ed-skin .ed-cta a[style*="background"]:hover{background:#a50f28 !important}.ed-skin [data-sb="related-box"]{background:transparent !important;border:0 !important;border-top:2px solid var(--ed-ink) !important;border-radius:0 !important;padding:18px 0 0 !important;margin:40px 0 !important}.ed-skin [data-sb="related-box"]>div:first-child{font:600 11.5px/1.4 var(--ed-text) !important;letter-spacing:.2em !important;color:var(--ed-accent) !important}.ed-skin [data-sb="related-box"] li{list-style:none;border-bottom:1px solid var(--ed-line);padding:10px 0;margin:0 !important}.ed-skin [data-sb="related-box"] a{font:400 19px/1.3 var(--ed-display) !important;color:var(--ed-ink) !important;text-decoration:none !important}.ed-skin [data-sb="related-box"] a:hover{color:var(--ed-accent) !important}@media (max-width:640px){.ed-name{font-size:26px !important}.ed-skin [data-sb="article-wrap"] p,.ed-skin [data-sb="article-wrap"] li{font-size:16.5px}.ed-skin p.ed-lede{font-size:18px !important}.ed-skin .ed-keys{padding:22px 20px !important}.ed-skin .ed-faq{padding:28px 18px 10px}.ed-skin .ed-cta{padding:28px 22px 24px !important}.ed-skin .ed-cta a[style*="background"]{display:block !important;text-align:center;margin:0 0 6px}.ed-skin .ed-toc ol{columns:1}.ed-skin table.ed-stack{min-width:0 !important;border-top:2px solid var(--ed-ink) !important}.ed-skin table.ed-stack thead{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);clip-path:inset(50%)}.ed-skin table.ed-stack,.ed-skin table.ed-stack tbody,.ed-skin table.ed-stack tr,.ed-skin table.ed-stack td{display:block;width:100% !important}.ed-skin table.ed-stack tr{padding:12px 0;border-bottom:1px solid var(--ed-line)}.ed-skin table.ed-stack td{border:0 !important;padding:3px 0 !important}.ed-skin table.ed-stack td:first-child{font-size:16px !important;padding-bottom:6px !important}.ed-skin table.ed-stack td[data-label]:not(:first-child)::before{content:attr(data-label);display:block;font:600 10.5px/1.5 var(--ed-text);letter-spacing:.14em;text-transform:uppercase;color:var(--ed-mute);margin-top:6px}.ed-skin table.ed-stack tr[style*="background"]{padding-left:12px;padding-right:12px}}
CSS;
}
