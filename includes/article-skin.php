<?php
/**
 * Article skin (1.8.0, 2026-10-09, Nadav).
 *
 * A render-time layout for the articles this plugin publishes. Nothing here writes to
 * the database except the one option set through /fix-settings: post_content stays
 * byte for byte as stored, and every word of it reaches the page. The skin only tags,
 * wraps and reorders the blocks of the stored body, drops their inline styles and
 * prints one stylesheet.
 *
 * Off unless the option says otherwise. State lives in the option eightai_article_skin:
 *   mode        off | preview | on      preview = only users who can edit posts see it
 *   preset      a key of eightai_skin_presets()
 *   agency      true for a white-label agency client: mode "on" then needs approved_at
 *   approved_at when the client signed off the design (Y-m-d or ISO time)
 *   config      brand, title (h1|none), since (Y-m-d), strip (tag.class list),
 *               site_css (theme rules for this site), faq_kicker, read_label,
 *               native (true: also dress the site's own posts, when the preset can; 1.9.3)
 *
 * Presets plug in through the filter eightai_article_skin_presets:
 *   'key' => ['css' => callable returning the preset's CSS, 'defaults' => [config]]
 * The shared builder gives every preset the same classes (ed-*), so a preset is CSS.
 * A preset whose bodies do not fit it may add 'build' => callable($content, $post, $state),
 * and keep config keys of its own through the filter eightai_article_skin_clean_config.
 * A preset that can dress the site's OWN posts (bodies without the article wrap) adds
 * 'native' => callable($body, $post, $state) for the body, 'native_head' => callable($h1, $post,
 * $state) for the title block and 'native_css' => callable. Off unless config.native is true.
 *
 * Output carries no vendor name: classes are ed-*, ids ed-skin-*.
 */

if (!defined('ABSPATH')) exit;

function eightai_skin_presets() {
    $presets = [
        'fl-beauty' => [
            'css'      => 'eightai_skin_css_fl_beauty',
            'defaults' => ['title' => 'h1', 'faq_kicker' => 'Questions and answers', 'read_label' => 'min read'],
        ],
    ];
    $presets = apply_filters('eightai_article_skin_presets', $presets);
    return is_array($presets) ? $presets : [];
}

// ---------------------------------------------------------------------------
//  State
// ---------------------------------------------------------------------------

function eightai_skin_clean_config($raw) {
    $raw = is_array($raw) ? $raw : [];
    $c = [];
    if (isset($raw['brand']) && is_string($raw['brand'])) $c['brand'] = sanitize_text_field($raw['brand']);
    if (isset($raw['title']) && in_array($raw['title'], ['h1', 'none'], true)) $c['title'] = $raw['title'];
    if (!empty($raw['since']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $raw['since'])) $c['since'] = (string) $raw['since'];
    if (!empty($raw['native'])) $c['native'] = true;
    if (isset($raw['faq_kicker']) && is_string($raw['faq_kicker'])) $c['faq_kicker'] = sanitize_text_field($raw['faq_kicker']);
    if (isset($raw['read_label']) && is_string($raw['read_label'])) $c['read_label'] = sanitize_text_field($raw['read_label']);
    if (!empty($raw['strip']) && is_array($raw['strip'])) {
        // Only elements that cannot nest inside themselves, so a non-greedy match is exact.
        $c['strip'] = array_values(array_filter(array_map('strval', $raw['strip']), function ($s) {
            return (bool) preg_match('/^(h[1-6]|a|span|p|time)\.[A-Za-z0-9_-]{1,80}$/', $s);
        }));
        $c['strip'] = array_slice($c['strip'], 0, 8);
    }
    if (isset($raw['site_css']) && is_string($raw['site_css'])) {
        $css = preg_replace('~/\*.*?\*/~s', '', $raw['site_css']);
        $css = str_replace(['<', '@import'], '', (string) $css);
        $c['site_css'] = trim(substr($css, 0, 8000));
    }
    // A preset may keep config keys of its own (nh-editorial: byline, datelines). 2026-10-11.
    $c = apply_filters('eightai_article_skin_clean_config', $c, $raw);
    return is_array($c) ? $c : [];
}

/** The stored state, cleaned, or null when the skin is off or unusable. */
function eightai_skin_state() {
    $o = get_option('eightai_article_skin');
    if (!is_array($o) || empty($o['mode']) || !in_array($o['mode'], ['preview', 'on'], true)) return null;
    $presets = eightai_skin_presets();
    if (empty($o['preset']) || !isset($presets[$o['preset']])) return null;
    if ($o['mode'] === 'on' && !empty($o['agency']) && empty($o['approved_at'])) return null;
    $def = isset($presets[$o['preset']]['defaults']) && is_array($presets[$o['preset']]['defaults']) ? $presets[$o['preset']]['defaults'] : [];
    $o['config'] = array_merge(['title' => 'h1', 'faq_kicker' => '', 'read_label' => 'min read'], $def, is_array($o['config'] ?? null) ? $o['config'] : []);
    return $o;
}

/** What /health and /fix-settings report: never the site CSS itself, only its size. */
function eightai_skin_public_state() {
    $o = get_option('eightai_article_skin');
    if (!is_array($o) || empty($o['mode'])) return null;
    return [
        'mode'        => $o['mode'],
        'preset'      => $o['preset'] ?? null,
        'agency'      => !empty($o['agency']),
        'approved_at' => $o['approved_at'] ?? null,
        'active'      => eightai_skin_state() !== null,
        'since'       => $o['config']['since'] ?? null,
        'native'      => !empty($o['config']['native']),
        'strip'       => $o['config']['strip'] ?? [],
        'site_css_bytes' => isset($o['config']['site_css']) ? strlen($o['config']['site_css']) : 0,
        'updated_at'  => $o['updated_at'] ?? null,
    ];
}

/**
 * Save from /fix-settings. null / false / "off" turns it off. Returns the public state,
 * or WP_Error when the request cannot be honoured (nothing changes then).
 */
function eightai_skin_save($raw) {
    if ($raw === null || $raw === false || $raw === '' || $raw === 'off' || $raw === []) {
        delete_option('eightai_article_skin');
        return null;
    }
    if (is_object($raw)) $raw = json_decode(wp_json_encode($raw), true);
    if (!is_array($raw)) return new WP_Error('bad_article_skin', 'article_skin must be an object, or null to turn it off.', ['status' => 400]);
    $old  = get_option('eightai_article_skin');
    $old  = is_array($old) ? $old : [];
    $mode = $raw['mode'] ?? ($old['mode'] ?? 'off');
    if (!in_array($mode, ['off', 'preview', 'on'], true)) {
        return new WP_Error('bad_article_skin', 'mode is off, preview or on.', ['status' => 400]);
    }
    if ($mode === 'off') { delete_option('eightai_article_skin'); return null; }
    $preset = isset($raw['preset']) ? (string) $raw['preset'] : (string) ($old['preset'] ?? '');
    if (!isset(eightai_skin_presets()[$preset])) {
        return new WP_Error('bad_article_skin', 'unknown preset: ' . $preset, ['status' => 400]);
    }
    // An agency client stays one until a call says otherwise, so a later call cannot
    // switch a white-label site on just by leaving the flag out.
    $agency   = array_key_exists('agency', $raw) ? (bool) $raw['agency'] : !empty($old['agency']);
    $approved = array_key_exists('approved_at', $raw) ? (string) $raw['approved_at'] : (string) ($old['approved_at'] ?? '');
    if ($approved !== '' && strtotime($approved) === false) {
        return new WP_Error('bad_article_skin', 'approved_at must be a date.', ['status' => 400]);
    }
    if ($mode === 'on' && $agency && $approved === '') {
        return new WP_Error('approval_required', 'This is an agency client: mode "on" needs approved_at (the date the client approved the design). Use mode "preview" until then.', ['status' => 400]);
    }
    $config = array_key_exists('config', $raw) ? eightai_skin_clean_config($raw['config']) : ($old['config'] ?? []);
    $state = [
        'mode' => $mode, 'preset' => $preset, 'agency' => $agency, 'approved_at' => $approved,
        'config' => $config, 'updated_at' => gmdate('c'),
    ];
    update_option('eightai_article_skin', $state, true);
    return eightai_skin_public_state();
}

// ---------------------------------------------------------------------------
//  When it applies
// ---------------------------------------------------------------------------

/** The state if this post, on this request, gets the skin; otherwise null. */
function eightai_skin_for_post($post) {
    static $memo = [];
    $post = get_post($post);
    if (!$post || $post->post_type !== 'post' || $post->post_status !== 'publish') return null;
    if (array_key_exists($post->ID, $memo)) return $memo[$post->ID];
    $s = eightai_skin_state();
    if ($s && (is_admin() || is_feed() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) || is_embed())) $s = null;
    if ($s && $s['mode'] === 'preview' && !current_user_can('edit_posts')) $s = null;
    if ($s && !empty($s['config']['since']) && get_post_time('Y-m-d', true, $post) < $s['config']['since']) $s = null;
    // Only bodies this plugin published (they carry the article wrap). A post the owner
    // wrote by hand keeps the theme's own look, unless the site asked for its own posts too
    // (config.native) and the preset can dress them (1.9.3, 2026-10-13, Nadav).
    if ($s && !preg_match('~\bdata-(?:8ight|sb)=["\']article-wrap["\']~', $post->post_content)) {
        $p = eightai_skin_presets()[$s['preset']] ?? [];
        $ok = !empty($s['config']['native']) && trim((string) $post->post_content) !== ''
            && is_callable($p['native'] ?? null) && is_callable($p['native_head'] ?? null);
        if ($ok) $s['native'] = true; else $s = null;
    }
    return $memo[$post->ID] = $s;
}

/** The skin state for the page being served, when it is a single skinned article. */
function eightai_skin_for_request() {
    if (!is_singular('post')) return null;
    return eightai_skin_for_post(get_queried_object_id());
}

add_filter('body_class', function ($classes) {
    $s = eightai_skin_for_request();
    if ($s) $classes[] = 'ed-skinned';
    if ($s && !empty($s['native'])) $classes[] = 'ed-native';   // the site's own post (1.9.3)
    return $classes;
});

add_action('wp_head', function () {
    $s = eightai_skin_for_request();
    if (!$s) return;
    $p = eightai_skin_presets()[$s['preset']];
    $css = is_callable($p['css'] ?? null) ? (string) call_user_func($p['css']) : '';
    if (!empty($s['native']) && is_callable($p['native_css'] ?? null)) $css .= (string) call_user_func($p['native_css']);
    $site = (string) ($s['config']['site_css'] ?? '');
    echo "\n<style id=\"ed-skin-css\">" . str_replace('<', '', $css . $site) . "</style>\n";
}, 100);

// Theme elements this site asks to drop on skinned articles (their title and category
// label, when the skin prints the one H1 inside the article). Removed from the HTML, not
// only hidden, so the page keeps a single H1.
add_action('template_redirect', function () {
    $s = eightai_skin_for_request();
    if (!$s || empty($s['config']['strip'])) return;
    $sel = $s['config']['strip'];
    ob_start(function ($html) use ($sel) {
        if (!is_string($html) || $html === '') return $html;
        foreach ($sel as $one) {
            list($tag, $cls) = explode('.', $one, 2);
            $re = '~<' . $tag . '\b[^>]*\bclass=(["\'])(?:(?!\1).)*?(?<![\w-])' . preg_quote($cls, '~') . '(?![\w-])(?:(?!\1).)*\1[^>]*>.*?</' . $tag . '\s*>~is';
            $out = preg_replace($re, '', $html, 1);
            if (is_string($out)) $html = $out;
        }
        return $html;
    });
}, 1);

// Some themes print the stored body raw and never run the_content (nationalhomes.com,
// 2026-10-12: the body class and stylesheet arrived, the builder never ran). When the page
// is finished and carries no skinned article, the same builder runs on the article wrap
// in the final HTML. Nothing else on the page is touched. The test is the printed page,
// not whether the_content ran: an SEO plugin may run it in <head> for a description and
// print nothing of it. 1.9.1, Nadav.
/** [start, end) of the element that opens at $at, by counting its own tag name; null if unbalanced. */
function eightai_skin_element_span($html, $at) {
    if (!preg_match('~^<([a-z][a-z0-9]*)\b~i', substr($html, $at, 20), $t)) return null;
    $re = '~<(/?)' . preg_quote(strtolower($t[1]), '~') . '\b[^>]*>~i';
    $depth = 0; $pos = $at;
    while (preg_match($re, $html, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $depth += $m[1][0] === '/' ? -1 : 1;
        $pos = $m[0][1] + strlen($m[0][0]);
        if ($depth === 0) return [$at, $pos];
    }
    return null;
}

add_action('template_redirect', function () {
    $s0 = eightai_skin_for_request();
    if (!$s0 || !empty($s0['native'])) return;   // the site's own posts have their own pass below (1.9.3)
    ob_start(function ($html) {
        if (!is_string($html) || $html === '' || strpos($html, 'class="ed-skin ') !== false) return $html;
        $s = eightai_skin_for_request();
        $post = get_post(get_queried_object_id());
        if (!$s || !$post) return $html;
        if (!preg_match('~<(div|section|article)\b[^>]*\bdata-(?:8ight|sb)=["\']article-wrap["\'][^>]*>~i', $html, $m, PREG_OFFSET_CAPTURE)) return $html;
        $span = eightai_skin_element_span($html, $m[0][1]);
        if (!$span) return $html;
        $body = substr($html, $span[0], $span[1] - $span[0]);
        $p = eightai_skin_presets()[$s['preset']] ?? [];
        $build = (isset($p['build']) && is_callable($p['build'])) ? $p['build'] : 'eightai_skin_build';
        $out = call_user_func($build, $body, $post, $s);
        if (!is_string($out) || $out === '' || $out === $body) return $html;   // any failure serves the page as it was
        return substr($html, 0, $span[0]) . $out . substr($html, $span[1]);
    });
}, 2);

// Which the_content call is the post's own body (1.9.4, 2026-10-14, Nadav). The post-ID test
// alone was not enough: nationalhomes.com prints the body raw, and the first the_content call
// on its pages is the footer (an inserted page, filtered while the global post is still the
// article). The footer got the body's wrapper, drop cap and echo hider; the article got
// nothing. So, before any other filter runs, each call is compared with the post's own body
// (get_the_content() is exactly what the_content() passes in), and the answer waits on a stack
// until eightai_skin_content() takes it at priority 30. A nested call (a shortcode filtering an
// inserted page) pushes and pops its own entry inside the outer one. Only native posts pay
// for the comparison; on every other page the answer is false and nothing else changes.
$GLOBALS['eightai_skin_native_calls'] = [];
add_filter('the_content', 'eightai_skin_native_mark', -100000);
function eightai_skin_native_mark($content) {
    $main = false;
    if (is_string($content) && trim($content) !== '' && is_singular('post') && is_main_query()
        && (int) get_the_ID() === (int) get_queried_object_id()) {
        $s = eightai_skin_for_request();
        if ($s && !empty($s['native']) && !post_password_required()) {
            $main = trim($content) === trim((string) get_the_content());
        }
    }
    if (!isset($GLOBALS['eightai_skin_native_calls']) || !is_array($GLOBALS['eightai_skin_native_calls'])) $GLOBALS['eightai_skin_native_calls'] = [];
    $GLOBALS['eightai_skin_native_calls'][] = $main;
    return $content;
}

add_filter('the_content', 'eightai_skin_content', 30);   // after wpautop (10) and the audio host (20)
function eightai_skin_content($content) {
    $own_body = !empty($GLOBALS['eightai_skin_native_calls']) && is_array($GLOBALS['eightai_skin_native_calls'])
        && array_pop($GLOBALS['eightai_skin_native_calls']) === true;   // this call's entry (1.9.4)
    if (!is_string($content)) return $content;
    if (strpos($content, 'article-wrap') === false) return $own_body ? eightai_skin_native_content($content) : $content;
    $s = eightai_skin_for_request();
    if (!$s || (int) get_the_ID() !== (int) get_queried_object_id()) return $content;
    // A preset whose bodies do not fit the shared builder brings its own (nh-editorial, 2026-10-11).
    // Such a builder has no adopt path, so a body that already carries the skin (a theme
    // running the_content twice) is served as it is, never skinned a second time.
    $p = eightai_skin_presets()[$s['preset']] ?? [];
    if (isset($p['build']) && is_callable($p['build'])) {
        if (strpos($content, 'class="ed-skin') !== false) return $content;
        $out = call_user_func($p['build'], $content, get_post(), $s);
        return is_string($out) && $out !== '' ? $out : $content;
    }
    // The shared builder: a body that already carries the skin (the publish-time bridge, or
    // this filter run twice by a theme) is adopted, never skinned a second time: see eightai_skin_adopt().
    $out = eightai_skin_build($content, get_post(), $s);
    return is_string($out) && $out !== '' ? $out : $content;   // any failure serves the article as stored
}

// ---------------------------------------------------------------------------
//  The site's own posts (1.9.3, 2026-10-13, Nadav)
// ---------------------------------------------------------------------------
// National Homes asked that its own older posts wear the same layout as ours. Those bodies
// have no article wrap and carry no title, so the preset dresses them in two parts: the body
// (classes and one wrapper, no words added) and the title block (the theme's own H1, given a
// masthead above and a byline below). Nothing is stored; the H1 count never changes. No body
// found: the page is served as the theme printed it. No single H1 matching the title: the
// body keeps its dress and the title block is left to the theme.

/**
 * the_content for a native post: the body only. The title block is added on the final page.
 * Called only for the call eightai_skin_native_mark() found to be the post's own body (1.9.4).
 */
function eightai_skin_native_content($content) {
    if (strpos($content, 'ed-native-body') !== false) return $content;   // a theme running the_content twice
    $s = eightai_skin_for_request();
    if (!$s || empty($s['native']) || (int) get_the_ID() !== (int) get_queried_object_id()) return $content;
    $p = eightai_skin_presets()[$s['preset']] ?? [];
    $out = is_callable($p['native'] ?? null) ? call_user_func($p['native'], $content, get_post(), $s) : '';
    return is_string($out) && $out !== '' ? $out : $content;
}

/** Text of a fragment for comparing titles: no tags, entities decoded, quotes and dashes plain. */
function eightai_skin_plain_title($html) {
    $t = html_entity_decode(wp_strip_all_tags((string) $html), ENT_QUOTES, 'UTF-8');
    $t = str_replace(["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", "\u{2013}", "\u{2014}", "\u{00A0}"], ["'", "'", '"', '"', '-', '-', ' '], $t);
    return strtolower(trim(preg_replace('/\s+/u', ' ', $t)));
}

add_action('template_redirect', function () {
    $s0 = eightai_skin_for_request();
    if (!$s0 || empty($s0['native'])) return;
    ob_start(function ($html) {
        // the element, not the word: the stylesheet in <head> names .ed-native-head too
        if (!is_string($html) || $html === '' || strpos($html, ' ed-native-head">') !== false) return $html;
        $s = eightai_skin_for_request();
        $post = get_post(get_queried_object_id());
        $p = $s ? (eightai_skin_presets()[$s['preset']] ?? []) : [];
        if (!$s || !$post || !is_callable($p['native'] ?? null) || !is_callable($p['native_head'] ?? null)) return $html;

        // 1. the body: dressed already by the_content, or printed raw by the theme (nationalhomes.com)
        $at = strpos($html, 'class="ed-skin ed-preset-' . $s['preset'] . ' ed-native-body"');
        if ($at !== false) {
            $at = strrpos(substr($html, 0, $at), '<div');
        } else {
            $raw = trim((string) $post->post_content);
            if ($raw === '' || substr_count($html, $raw) !== 1) return $html;
            $at  = strpos($html, $raw);
            $out = call_user_func($p['native'], $raw, $post, $s);
            if (!is_string($out) || $out === '' || $out === $raw) return $html;
            $html = substr($html, 0, $at) . $out . substr($html, $at + strlen($raw));
        }
        if ($at === false) return $html;

        // 2. the title block: the one H1 before the body that reads as this post's title
        $want = array_unique([eightai_skin_plain_title(get_the_title($post)), eightai_skin_plain_title($post->post_title)]);
        preg_match_all('~<h1\b[^>]*>.*?</h1\s*>~is', substr($html, 0, $at), $hs, PREG_OFFSET_CAPTURE);
        $hit = [];
        foreach ($hs[0] as $h) if (in_array(eightai_skin_plain_title($h[0]), $want, true)) $hit[] = $h;
        if (count($hit) !== 1) return $html;   // no title block without a sure match; the body keeps its dress
        $head = call_user_func($p['native_head'], $hit[0][0], $post, $s);
        if (!is_string($head) || $head === '') return $html;
        return substr($html, 0, $hit[0][1]) . $head . substr($html, $hit[0][1] + strlen($hit[0][0]));
    });
}, 3);

// ---------------------------------------------------------------------------
//  The builder (shared by every preset)
// ---------------------------------------------------------------------------

function eightai_skin_text($n) { return trim(preg_replace('/\s+/u', ' ', (string) $n->textContent)); }
function eightai_skin_add_class($el, $c) {
    $have = trim((string) $el->getAttribute('class'));
    $el->setAttribute('class', $have === '' ? $c : $have . ' ' . $c);
}
function eightai_skin_kids($el) {
    $k = [];
    foreach ($el->childNodes as $n) if ($n->nodeType === XML_ELEMENT_NODE) $k[] = $n;
    return $k;
}

function eightai_skin_build($content, $post, $s) {
    if (!class_exists('DOMDocument') || !function_exists('libxml_use_internal_errors')) return $content;
    $prev = libxml_use_internal_errors(true);
    $doc  = new DOMDocument('1.0', 'UTF-8');
    $ok   = $doc->loadHTML('<?xml encoding="utf-8"?><div id="ed-skin-root">' . $content . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if (!$ok) return $content;
    $xp   = new DOMXPath($doc);
    $root = $xp->query('//div[@id="ed-skin-root"]')->item(0);
    if (!$root) return $content;
    $wrap = $xp->query('.//*[@data-8ight="article-wrap" or @data-sb="article-wrap"]', $root)->item(0);
    if (!$wrap) return $content;
    $done = $xp->query('.//article[contains(concat(" ", normalize-space(@class), " "), " ed-skin ")]', $root)->item(0);
    if ($done) return eightai_skin_adopt($doc, $xp, $root, $done, $post, $s);
    $m  = $wrap->hasAttribute('data-8ight') ? 'data-8ight' : 'data-sb';
    $by = function ($v, $ctx = null) use ($xp, $root, $m) { return $xp->query('.//*[@' . $m . '="' . $v . '"]', $ctx ?: $root)->item(0); };
    $cfg = $s['config'];

    // Inline presentation goes; the stylesheet decides. The reader pixel keeps its own
    // style, or a 1x1 image would show.
    foreach ($xp->query('.//*[@style]', $root) as $el) {
        if ($el->getAttribute($m) === 'px') continue;
        $el->removeAttribute('style');
    }

    $updated = $by('last-updated', $wrap);
    $short   = $by('tldr', $wrap);
    $audio   = $by('audio');
    $related = $by('related-box');
    $byline  = null;
    foreach (eightai_skin_kids($wrap) as $c) {
        $t = eightai_skin_text($c);
        if ($c->nodeName === 'div' && strpos($t, 'By ') === 0 && strpos($t, 'Published') !== false) { $byline = $c; break; }
    }

    // The lead picture: the stored hero, or a figure the body marks as the hero.
    $lead = null;
    $hero = $xp->query('.//figure[@data-hero]', $wrap)->item(0);
    if ($hero) {
        $lead = $hero;
        $lead->parentNode->removeChild($lead);
    } else {
        foreach ($xp->query('.//img', $wrap) as $img) {
            if (strpos($img->getAttribute('src'), '/hero/') === false) continue;
            $holder = $img->parentNode;
            $holder->removeChild($img);
            if ($holder->nodeName === 'p' && eightai_skin_text($holder) === '' && !$xp->query('.//*', $holder)->length) {
                $holder->parentNode->removeChild($holder);
            }
            $lead = $doc->createElement('figure');
            $lead->appendChild($img);
            break;
        }
    }
    if ($lead) {
        eightai_skin_add_class($lead, 'ed-lead');
        $img = $lead->nodeName === 'img' ? $lead : $xp->query('.//img', $lead)->item(0);
        if ($img) { $img->setAttribute('fetchpriority', 'high'); $img->removeAttribute('loading'); }
    }

    // The logo the body carries above its first paragraph: the article header already
    // names the brand in type.
    foreach ($xp->query('.//img[contains(@src,"/brand-logos/")]', $wrap) as $img) {
        $p = $img->parentNode;
        while ($p && $p !== $wrap && $p->nodeName !== 'div') $p = $p->parentNode;
        if ($p !== $wrap) continue;
        $h = ($img->parentNode->nodeName === 'p' && eightai_skin_text($img->parentNode) === '') ? $img->parentNode : $img;
        eightai_skin_add_class($h, 'ed-mark-top');
        break;
    }

    foreach ([$updated, $short, $byline, $audio, $related] as $el) if ($el && $el->parentNode) $el->parentNode->removeChild($el);
    if ($updated) eightai_skin_add_class($updated, 'ed-updated');
    if ($short)   eightai_skin_add_class($short, 'ed-short');
    if ($byline)  eightai_skin_add_class($byline, 'ed-byline');
    if ($audio)   eightai_skin_add_class($audio, 'ed-audio');
    if ($related) {
        eightai_skin_add_class($related, 'ed-related');
        $lab = $xp->query('./div', $related)->item(0);
        if ($lab) eightai_skin_add_class($lab, 'ed-related-label');
    }

    $first_strong = function ($el) use ($xp) {
        $st = $xp->query('.//strong', $el)->item(0);
        return $st ? eightai_skin_text($st) : '';
    };
    $lede = false;
    foreach (eightai_skin_kids($wrap) as $c) {
        $name = $c->nodeName;
        $txt  = eightai_skin_text($c);
        if ($name === 'p' && $txt !== '' && !$lede) { eightai_skin_add_class($c, 'ed-lede'); $lede = true; continue; }
        if ($name === 'div') {
            $lab = $first_strong($c);
            if ($c->getAttribute('role') === 'list') {
                eightai_skin_add_class($c, 'ed-steps');
                foreach (eightai_skin_kids($c) as $it) {
                    if ($it->getAttribute('role') !== 'listitem') continue;
                    eightai_skin_add_class($it, 'ed-step');
                    $n = $xp->query('./span', $it)->item(0);
                    if ($n && ctype_digit(eightai_skin_text($n))) eightai_skin_add_class($n, 'ed-num');
                }
            } elseif (strpos($lab, 'Key Takeaways') === 0) {
                eightai_skin_add_class($c, 'ed-keys');
            } elseif ($lab === 'Contents' || $lab === 'In This Answer') {
                eightai_skin_add_class($c, 'ed-toc');
            } elseif ($lab === 'In short') {
                eightai_skin_add_class($c, 'ed-note');
            } elseif ($xp->query('.//h2', $c)->length && $xp->query('.//a[@href]', $c)->length && ($xp->query('.//img', $c)->length || strpos($txt, 'Book') !== false)) {
                eightai_skin_add_class($c, 'ed-cta');
            } elseif ($lab !== '') {
                eightai_skin_add_class($c, 'ed-callout');
                if (strpos($lab, 'The Question') === 0 || strpos($lab, 'Related Question') === 0) {
                    eightai_skin_add_class($c, 'ed-ask');
                    $st = $xp->query('.//strong', $c)->item(0);
                    $q  = [];
                    for ($n = $st->nextSibling; $n; $n = $n->nextSibling) {
                        if ($n->nodeType === XML_ELEMENT_NODE && in_array($n->nodeName, ['p', 'div', 'ul', 'ol'], true)) break;
                        $q[] = $n;
                    }
                    if ($q) {
                        $span = $doc->createElement('span');
                        $span->setAttribute('class', 'ed-q');
                        $st->parentNode->insertBefore($span, $st->nextSibling);
                        foreach ($q as $n) $span->appendChild($n);
                    }
                }
            }
        } elseif ($name === 'table') {
            $box = $doc->createElement('div');
            $box->setAttribute('class', 'ed-table');
            $wrap->insertBefore($box, $c);
            $box->appendChild($c);
            $heads = [];
            foreach ($xp->query('.//th', $c) as $th) $heads[] = eightai_skin_text($th);
            foreach ($xp->query('.//tr', $c) as $tr) {
                $k = 0;
                foreach (eightai_skin_kids($tr) as $td) {
                    if ($td->nodeName !== 'td') continue;
                    if (isset($heads[$k])) $td->setAttribute('data-label', $heads[$k]);
                    $k++;
                }
            }
        } elseif ($name === 'figure' && $xp->query('.//video', $c)->length) {
            eightai_skin_add_class($c, 'ed-media');
        } elseif ($name === 'h2' && $txt === 'Sources') {
            eightai_skin_add_class($c, 'ed-sources-h');
            $nx = $c->nextSibling;
            while ($nx && $nx->nodeType !== XML_ELEMENT_NODE) $nx = $nx->nextSibling;
            if ($nx && $nx->nodeName === 'ol') eightai_skin_add_class($nx, 'ed-sources');
        }
    }

    // Questions and answers: the heading plus each question with its answer as one card.
    $faq = $xp->query('./h2[@id="faq"]', $wrap)->item(0);
    if ($faq) {
        $sec = $doc->createElement('section');
        $sec->setAttribute('class', 'ed-faq');
        $wrap->insertBefore($sec, $faq);
        for ($pv = $sec->previousSibling; $pv; $pv = $pv->previousSibling) {
            if ($pv->nodeType === XML_ELEMENT_NODE && $pv->nodeName === 'p') { eightai_skin_add_class($pv, 'ed-end'); break; }
        }
        if (($cfg['faq_kicker'] ?? '') !== '') {
            $kick = $doc->createElement('p');
            $kick->setAttribute('class', 'ed-kicker');
            $kick->appendChild($doc->createTextNode($cfg['faq_kicker']));
            $sec->appendChild($kick);
        }
        $sec->appendChild($faq);
        $grid = $doc->createElement('div');
        $grid->setAttribute('class', 'ed-qa-grid');
        $card = null;
        while (true) {
            $nx = $sec->nextSibling;
            while ($nx && $nx->nodeType !== XML_ELEMENT_NODE) {
                $skip = $nx; $nx = $nx->nextSibling;
                if (trim($skip->textContent) === '') $skip->parentNode->removeChild($skip); else break;
            }
            if (!$nx || $nx->nodeType !== XML_ELEMENT_NODE || !in_array($nx->nodeName, ['h3', 'p'], true)) break;
            if ($nx->nodeName === 'h3') {
                $card = $doc->createElement('div');
                $card->setAttribute('class', 'ed-qa');
                $grid->appendChild($card);
            }
            ($card ?: $grid)->appendChild($nx);
        }
        $sec->appendChild($grid);
    }

    eightai_skin_add_class($wrap, 'ed-body');

    // Read time from the article's own words.
    $words = preg_split('/\s+/u', eightai_skin_text($wrap), -1, PREG_SPLIT_NO_EMPTY);
    $read  = max(1, (int) ceil(count($words) / 230));

    $brand = isset($cfg['brand']) && $cfg['brand'] !== '' ? $cfg['brand'] : html_entity_decode(get_bloginfo('name'), ENT_QUOTES, 'UTF-8');
    $title = html_entity_decode(wp_strip_all_tags(get_the_title($post)), ENT_QUOTES, 'UTF-8');
    $cat   = '';
    foreach ((array) get_the_category($post->ID) as $t) {
        if ($t->slug !== 'uncategorized') { $cat = $t->name; break; }
    }

    $html = function ($n) use ($doc) { return $n ? $doc->saveHTML($n) : ''; };
    $before = $after = '';
    $seen = false;
    foreach (iterator_to_array($root->childNodes) as $n) {
        if ($n === $wrap) { $seen = true; continue; }
        if ($seen) $after .= $html($n); else $before .= $html($n);
    }

    $o  = '<article class="ed-skin ed-preset-' . esc_attr($s['preset']) . '">' . $before;
    $o .= '<header class="ed-top"><p class="ed-brand">' . esc_html($brand) . '</p>' . $html($updated) . '</header>';
    $o .= '<div class="ed-head"><div class="ed-head-main">';
    if (($cfg['title'] ?? 'h1') === 'h1') $o .= '<h1 class="ed-title">' . esc_html($title) . '</h1>';
    $o .= '<div class="ed-meta">' . ($cat !== '' ? '<span class="ed-cat">' . esc_html($cat) . '</span>' : '') . $html($byline)
        . '<span class="ed-read">' . $read . ' ' . esc_html($cfg['read_label'] ?? 'min read') . '</span></div></div>';
    if ($short) $o .= '<aside class="ed-head-side">' . $html($short) . '</aside>';
    $o .= '</div>' . $html($lead) . $html($audio) . $html($wrap) . $html($related) . $after . '</article>';
    return $o;
}

/**
 * Adopt a body that left the platform already in the skin's structure (2026-10-09: the skin
 * bridge writes the layout as inline styles for sites whose plugin could not render the skin
 * yet, The Facial Lounge on 1.0.2 first). Same classes, same order, so the stylesheet takes
 * over once the inline look is dropped. Adds only what the bridge could not: the in-sheet H1
 * (the bridge leaves the theme's own) and the audio class the audio host render replaces.
 * Idempotent, so a theme that runs the_content twice gets the same page.
 */
function eightai_skin_adopt($doc, $xp, $root, $art, $post, $s) {
    $m = $xp->query('.//*[@data-8ight="article-wrap"]', $art)->length ? 'data-8ight' : 'data-sb';
    foreach ($xp->query('.//*[@style]', $root) as $el) {
        if ($el->getAttribute($m) === 'px') continue;
        $el->removeAttribute('style');
    }
    // wpautop runs on the stored bridge body: it wraps the read time in a <p> and the hidden
    // logo in a <p>. Undo the first, and hide the paragraph rather than only the image.
    foreach (iterator_to_array($xp->query('.//*[contains(concat(" ", normalize-space(@class), " "), " ed-meta ")]/p[not(@class)]', $art)) as $p) {
        while ($p->firstChild) $p->parentNode->insertBefore($p->firstChild, $p);
        $p->parentNode->removeChild($p);
    }
    foreach ($xp->query('.//img[contains(concat(" ", normalize-space(@class), " "), " ed-mark-top ")]', $art) as $img) {
        $p = $img->parentNode;
        if ($p && $p->nodeName === 'p' && !$p->hasAttribute('class') && eightai_skin_text($p) === '') eightai_skin_add_class($p, 'ed-mark-top');
    }
    $audio = $xp->query('.//*[@' . $m . '="audio"]', $art)->item(0);
    if ($audio && strpos(' ' . $audio->getAttribute('class') . ' ', ' ed-audio ') === false) eightai_skin_add_class($audio, 'ed-audio');
    $cfg = $s['config'];
    $has_title = $xp->query('.//*[contains(concat(" ", normalize-space(@class), " "), " ed-title ")]', $art)->length;
    $main = $xp->query('.//*[contains(concat(" ", normalize-space(@class), " "), " ed-head-main ")]', $art)->item(0);
    if (($cfg['title'] ?? 'h1') === 'h1' && !$has_title && $main) {
        $h1 = $doc->createElement('h1');
        $h1->setAttribute('class', 'ed-title');
        $h1->appendChild($doc->createTextNode(html_entity_decode(wp_strip_all_tags(get_the_title($post)), ENT_QUOTES, 'UTF-8')));
        $main->insertBefore($h1, $main->firstChild);
    }
    $out = '';
    foreach (iterator_to_array($root->childNodes) as $n) $out .= $doc->saveHTML($n);
    return $out;
}
