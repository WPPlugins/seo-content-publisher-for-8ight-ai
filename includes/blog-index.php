<?php
/**
 * Blog index layout (1.10.0, 2026-10-17, Nadav).
 *
 * A render-time layout for the site's posts page (Settings > Reading > Posts page): a
 * masthead, a lead story, the latest stories, a press section and the archive, in the
 * site's own fonts and colours. Nothing here writes to the database except the one option
 * set through /fix-settings, and no post is changed: titles, dates, categories and links
 * are read as they are stored.
 *
 * Off unless the option says otherwise. State lives in the option eightai_blog_index:
 *   mode        off | preview | on      preview = only users who can edit posts see it
 *   preset      a key of eightai_bi_presets()
 *   agency      true for a white-label agency client: mode "on" then needs approved_at
 *   approved_at when the client (or the person who holds that call) approved the design
 *   config      region {start, end}: the theme's own blog block that the layout takes the
 *                 place of, as tag.class of its first and last element; everything before
 *                 and after it (the theme header, menus, footer, scripts) is printed as is
 *               title, dek: masthead words (dek may be empty)
 *               sections: category slugs for the section bar, in order; section_labels
 *                 {slug: label} when the site's menu names one differently (Media: "In the News")
 *               labels: {latest, news, archive, more, search, all, read}
 *               news_category: the slug whose posts are press summaries (source line from
 *                 the post's own article_name meta)
 *               images: {post_id: {url, alt}}: the only pictures the layout prints. A post
 *                 that is not listed is shown as text. Every url must be on this site.
 *               deks: {post_id: text}: the summary under a title. Without one, an article this
 *                 plugin published shows its stored meta description; the site's own posts none.
 *               lead: post_id of the lead story (default: the newest post with a picture)
 *               latest, news, archive, list: how many of each
 *
 * The theme's block is found in the finished page and replaced only when both ends are
 * found exactly once, in order, and the block holds no footer; otherwise the page goes out
 * byte for byte as the theme printed it. Inline styles and scripts inside the block are kept.
 * Output carries no vendor name: classes are mg-*, ids mg-*.
 */

if (!defined('ABSPATH')) exit;

function eightai_bi_presets() {
    $presets = [];
    $presets = apply_filters('eightai_blog_index_presets', $presets);
    return is_array($presets) ? $presets : [];
}

// ---------------------------------------------------------------------------
//  State
// ---------------------------------------------------------------------------

function eightai_bi_clean_config($raw) {
    $raw = is_array($raw) ? $raw : [];
    $c = [];
    $sel = function ($v) { return is_string($v) && preg_match('/^(div|section|main|header|nav|aside|p)\.[A-Za-z0-9_-]{1,80}$/', $v) ? $v : null; };
    if (isset($raw['region']) && is_array($raw['region'])) {
        $s = $sel($raw['region']['start'] ?? null); $e = $sel($raw['region']['end'] ?? null);
        if ($s && $e) $c['region'] = ['start' => $s, 'end' => $e];
    }
    foreach (['title', 'dek'] as $k) if (isset($raw[$k]) && is_string($raw[$k])) $c[$k] = sanitize_text_field($raw[$k]);
    if (!empty($raw['sections']) && is_array($raw['sections'])) {
        $c['sections'] = array_slice(array_values(array_filter(array_map('sanitize_title', array_map('strval', $raw['sections'])))), 0, 10);
    }
    if (!empty($raw['section_labels']) && is_array($raw['section_labels'])) {
        foreach (array_slice($raw['section_labels'], 0, 10, true) as $slug => $t) {
            if (is_string($t) && trim($t) !== '') $c['section_labels'][sanitize_title((string) $slug)] = sanitize_text_field($t);
        }
    }
    if (isset($raw['labels']) && is_array($raw['labels'])) {
        foreach (['latest', 'news', 'archive', 'more', 'search', 'all', 'read', 'results', 'none'] as $k) {
            if (isset($raw['labels'][$k]) && is_string($raw['labels'][$k])) $c['labels'][$k] = sanitize_text_field($raw['labels'][$k]);
        }
    }
    if (!empty($raw['news_category'])) $c['news_category'] = sanitize_title((string) $raw['news_category']);
    if (!empty($raw['lead'])) $c['lead'] = absint($raw['lead']);
    foreach (['latest' => 12, 'news' => 8, 'archive' => 40, 'list' => 60] as $k => $max) {
        if (isset($raw[$k])) $c[$k] = max(0, min($max, (int) $raw[$k]));
    }
    if (!empty($raw['deks']) && is_array($raw['deks'])) {
        $c['deks'] = [];
        foreach ($raw['deks'] as $id => $t) {
            $id = absint($id);
            if ($id && is_string($t) && trim($t) !== '') $c['deks'][$id] = sanitize_text_field(mb_substr($t, 0, 300));
            if (count($c['deks']) >= 200) break;
        }
    }
    if (!empty($raw['images']) && is_array($raw['images'])) {
        $c['images'] = [];
        foreach ($raw['images'] as $id => $img) {
            $id = absint($id);
            if (!$id || !is_array($img) || empty($img['url']) || !is_string($img['url'])) continue;
            $url = esc_url_raw($img['url'], ['https', 'http']);
            if (!$url || !eightai_bi_url_is_local($url)) continue;   // never a picture from another site
            $c['images'][$id] = ['url' => $url, 'alt' => sanitize_text_field((string) ($img['alt'] ?? ''))];
            if (count($c['images']) >= 200) break;
        }
    }
    return $c;
}

/** True when the url is on this site (or a host the site adds through the filter). */
function eightai_bi_url_is_local($url) {
    $h = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
    $home = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    $hosts = apply_filters('eightai_blog_index_image_hosts', array_unique([$home, preg_replace('/^www\./', '', $home), 'www.' . preg_replace('/^www\./', '', $home)]));
    return $h !== '' && in_array($h, (array) $hosts, true);
}

/** The stored state, cleaned, or null when the layout is off or unusable. */
function eightai_bi_state() {
    $o = get_option('eightai_blog_index');
    if (!is_array($o) || empty($o['mode']) || !in_array($o['mode'], ['preview', 'on'], true)) return null;
    $presets = eightai_bi_presets();
    if (empty($o['preset']) || !isset($presets[$o['preset']])) return null;
    if ($o['mode'] === 'on' && !empty($o['agency']) && empty($o['approved_at'])) return null;
    $def = isset($presets[$o['preset']]['defaults']) && is_array($presets[$o['preset']]['defaults']) ? $presets[$o['preset']]['defaults'] : [];
    $base = [
        'title' => 'Blog', 'dek' => '', 'sections' => [], 'section_labels' => [], 'news_category' => '', 'images' => [], 'deks' => [], 'lead' => 0,
        'latest' => 6, 'news' => 4, 'archive' => 12, 'list' => 20,
        'labels' => ['latest' => 'Latest', 'news' => 'In the news', 'archive' => 'From the archive', 'more' => 'More from the archive',
                     'search' => 'Search', 'all' => 'All', 'read' => 'Read the story', 'results' => 'Results for', 'none' => 'Nothing matches that search yet.'],
    ];
    $cfg = is_array($o['config'] ?? null) ? $o['config'] : [];
    $o['config'] = array_merge($base, $def, $cfg);
    $o['config']['labels'] = array_merge($base['labels'], (array) ($def['labels'] ?? []), (array) ($cfg['labels'] ?? []));
    if (empty($o['config']['region'])) return null;   // nothing to take the place of
    return $o;
}

/** What /health and /fix-settings report. */
function eightai_bi_public_state() {
    $o = get_option('eightai_blog_index');
    if (!is_array($o) || empty($o['mode'])) return null;
    return [
        'mode'        => $o['mode'],
        'preset'      => $o['preset'] ?? null,
        'agency'      => !empty($o['agency']),
        'approved_at' => $o['approved_at'] ?? null,
        'active'      => eightai_bi_state() !== null,
        'region'      => $o['config']['region'] ?? null,
        'images'      => isset($o['config']['images']) ? count($o['config']['images']) : 0,
        'updated_at'  => $o['updated_at'] ?? null,
    ];
}

/** Save from /fix-settings. null / false / "off" turns it off. WP_Error changes nothing. */
function eightai_bi_save($raw) {
    if ($raw === null || $raw === false || $raw === '' || $raw === 'off' || $raw === []) {
        delete_option('eightai_blog_index');
        return null;
    }
    if (is_object($raw)) $raw = json_decode(wp_json_encode($raw), true);
    if (!is_array($raw)) return new WP_Error('bad_blog_index', 'blog_index must be an object, or null to turn it off.', ['status' => 400]);
    $old  = get_option('eightai_blog_index');
    $old  = is_array($old) ? $old : [];
    $mode = $raw['mode'] ?? ($old['mode'] ?? 'off');
    if (!in_array($mode, ['off', 'preview', 'on'], true)) return new WP_Error('bad_blog_index', 'mode is off, preview or on.', ['status' => 400]);
    if ($mode === 'off') { delete_option('eightai_blog_index'); return null; }
    $preset = isset($raw['preset']) ? (string) $raw['preset'] : (string) ($old['preset'] ?? '');
    if (!isset(eightai_bi_presets()[$preset])) return new WP_Error('bad_blog_index', 'unknown preset: ' . $preset, ['status' => 400]);
    $agency   = array_key_exists('agency', $raw) ? (bool) $raw['agency'] : !empty($old['agency']);
    $approved = array_key_exists('approved_at', $raw) ? (string) $raw['approved_at'] : (string) ($old['approved_at'] ?? '');
    if ($approved !== '' && strtotime($approved) === false) return new WP_Error('bad_blog_index', 'approved_at must be a date.', ['status' => 400]);
    if ($mode === 'on' && $agency && $approved === '') {
        return new WP_Error('approval_required', 'This is an agency client: mode "on" needs approved_at. Use mode "preview" until then.', ['status' => 400]);
    }
    $config = array_key_exists('config', $raw) ? eightai_bi_clean_config($raw['config']) : ($old['config'] ?? []);
    if (empty($config['region'])) return new WP_Error('bad_blog_index', 'config.region {start, end} is required (tag.class of the first and last element of the theme block to replace).', ['status' => 400]);
    update_option('eightai_blog_index', [
        'mode' => $mode, 'preset' => $preset, 'agency' => $agency, 'approved_at' => $approved,
        'config' => $config, 'updated_at' => gmdate('c'),
    ], true);
    return eightai_bi_public_state();
}

// ---------------------------------------------------------------------------
//  When it applies
// ---------------------------------------------------------------------------

/** The state when this request is the posts page and gets the layout; otherwise null. */
function eightai_bi_for_request() {
    static $memo = false;
    if ($memo !== false) return $memo;
    $s = eightai_bi_state();
    if ($s && (!is_home() || is_404() || is_admin() || is_feed() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) || is_embed())) $s = null;
    if ($s && !get_option('page_for_posts')) $s = null;   // a front-page blog is not this layout's page
    if ($s && $s['mode'] === 'preview' && !current_user_can('edit_posts')) $s = null;
    return $memo = $s;
}

add_filter('body_class', function ($classes) {
    if (eightai_bi_for_request()) $classes[] = 'mg-blog-index';
    return $classes;
});

add_action('wp_head', function () {
    $s = eightai_bi_for_request();
    if (!$s) return;
    $p = eightai_bi_presets()[$s['preset']];
    $css = is_callable($p['css'] ?? null) ? (string) call_user_func($p['css']) : '';
    echo "\n<style id=\"mg-blog-css\">" . str_replace('<', '', $css) . "</style>\n";
}, 100);

/** [start, end) of the theme block in the finished page, or null when it is not certain. */
function eightai_bi_region($html, $region) {
    $find = function ($sel, $from) use ($html) {
        list($tag, $cls) = explode('.', $sel, 2);
        $re = '~<' . $tag . '\b[^>]*\bclass=(["\'])(?:(?!\1).)*?(?<![\w-])' . preg_quote($cls, '~') . '(?![\w-])(?:(?!\1).)*\1[^>]*>~i';
        if (preg_match_all($re, $html, $m, PREG_OFFSET_CAPTURE, $from) !== 1) return null;   // exactly once
        return $m[0][0][1];
    };
    $a = $find($region['start'], 0);
    if ($a === null) return null;
    $b = $find($region['end'], $a);
    if ($b === null || !function_exists('eightai_skin_element_span')) return null;
    $span = eightai_skin_element_span($html, $b);
    if (!$span) return null;
    $block = substr($html, $a, $span[1] - $a);
    // never a block that holds the footer or an inserted page (elements, not words: the
    // theme's inline stylesheet in the block names .insert-page-3238 on nationalhomes.com)
    if (preg_match('~<footer\b|</main\s*>|<[a-z][^>]*\bclass=(["\'])[^"\']*\binsert-page~i', $block)) return null;
    return [$a, $span[1]];
}

add_action('template_redirect', function () {
    if (!eightai_bi_for_request()) return;
    ob_start(function ($html) {
        if (!is_string($html) || $html === '' || strpos($html, 'id="mg-blog"') !== false) return $html;
        $s = eightai_bi_for_request();
        if (!$s) return $html;
        $r = eightai_bi_region($html, $s['config']['region']);
        if (!$r) return $html;
        $out = eightai_bi_render($s);
        if (!is_string($out) || $out === '') return $html;
        // The theme's own inline styles and scripts in the block are kept, in order: on
        // nationalhomes.com the block's stylesheet also sizes the header and the footer, and
        // its script starts the theme's scroll animation.
        preg_match_all('~<style\b[^>]*>.*?</style\s*>|<script\b[^>]*>.*?</script\s*>~is', substr($html, $r[0], $r[1] - $r[0]), $keep);
        return substr($html, 0, $r[0]) . $out . implode("\n", $keep[0]) . substr($html, $r[1]);
    });
}, 4);

// ---------------------------------------------------------------------------
//  The posts
// ---------------------------------------------------------------------------

function eightai_bi_blog_url($args = []) {
    $base = get_permalink((int) get_option('page_for_posts')) ?: home_url('/');
    return $args ? add_query_arg($args, $base) : $base;
}

/** One post as the layout needs it. */
function eightai_bi_item($post, $s) {
    $id = $post->ID;
    $cats = [];
    foreach (get_the_category($id) as $t) {
        if ($t->slug === 'uncategorized') continue;
        $cats[] = ['name' => $t->name, 'slug' => $t->slug, 'url' => eightai_bi_blog_url(['category_name' => $t->slug])];
    }
    // A short summary only for the articles this plugin published: their stored meta
    // description. The site's own posts get none, so nothing they wrote is cut or reworded.
    $dek = (string) ($s['config']['deks'][$id] ?? '');
    if ($dek === '' && preg_match('~\bdata-(?:8ight|sb)=["\']article-wrap["\']~', $post->post_content)) {
        $dek = trim((string) get_post_meta($id, '_yoast_wpseo_metadesc', true));
    }
    $src = trim((string) get_post_meta($id, 'article_name', true));
    if (stripos($src, 'click here') !== false) $src = '';   // a button label, not a source
    return [
        'id' => $id, 'title' => get_the_title($post), 'url' => get_permalink($post),
        'date' => get_the_date('F j, Y', $post), 'iso' => get_the_date('c', $post),
        'cats' => $cats, 'dek' => $dek, 'source' => $src,
        'img' => $s['config']['images'][$id] ?? null,
        'news' => $s['config']['news_category'] !== '' && in_array($s['config']['news_category'], wp_list_pluck($cats, 'slug'), true),
    ];
}

function eightai_bi_posts($s, $args = []) {
    $q = new WP_Query(array_merge([
        'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => 200, 'no_found_rows' => true,
        'ignore_sticky_posts' => true, 'orderby' => 'date', 'order' => 'DESC', 'suppress_filters' => false,
    ], $args));
    $out = [];
    foreach ($q->posts as $p) $out[] = eightai_bi_item($p, $s);
    return $out;
}

// ---------------------------------------------------------------------------
//  The markup
// ---------------------------------------------------------------------------

function eightai_bi_img($it, $sizes, $eager = false) {
    if (empty($it['img'])) return '';
    $url = $it['img']['url']; $alt = $it['img']['alt'];
    $att = attachment_url_to_postid($url);
    $extra = $eager ? ['loading' => 'eager', 'fetchpriority' => 'high', 'decoding' => 'async'] : ['loading' => 'lazy', 'decoding' => 'async'];
    if ($att) {
        $html = wp_get_attachment_image($att, 'full', false, array_merge(['alt' => $alt, 'sizes' => $sizes, 'class' => 'mg-img'], $extra));
        if ($html) return $html;
    }
    $a = '';
    foreach ($extra as $k => $v) $a .= ' ' . $k . '="' . esc_attr($v) . '"';
    return '<img class="mg-img" src="' . esc_url($url) . '" alt="' . esc_attr($alt) . '"' . $a . '>';
}

function eightai_bi_meta($it, $with_cats = true) {
    $bits = [];
    if ($with_cats && $it['cats']) {
        $bits[] = implode(', ', array_map(function ($c) { return '<a href="' . esc_url($c['url']) . '">' . esc_html($c['name']) . '</a>'; }, $it['cats']));
    }
    $bits[] = '<time datetime="' . esc_attr($it['iso']) . '">' . esc_html($it['date']) . '</time>';
    return '<p class="mg-meta">' . implode('<span class="mg-dot" aria-hidden="true"> &middot; </span>', $bits) . '</p>';
}

function eightai_bi_title_link($it, $tag, $class) {
    return '<' . $tag . ' class="' . $class . '"><a href="' . esc_url($it['url']) . '">' . esc_html(wp_strip_all_tags($it['title'])) . '</a></' . $tag . '>';
}

function eightai_bi_masthead($s, $active, $q) {
    $c = $s['config']; $L = $c['labels'];
    $h = '<header class="mg-mast"><div class="mg-wrap mg-mast-in"><div class="mg-mast-text">';
    $h .= '<h1 class="mg-title">' . esc_html($c['title']) . '</h1>';
    if ($c['dek'] !== '') $h .= '<p class="mg-mast-dek">' . esc_html($c['dek']) . '</p>';
    $h .= '</div><form class="mg-search" role="search" method="get" action="' . esc_url(eightai_bi_blog_url()) . '">'
        . '<label class="mg-sr" for="mg-q">' . esc_html($L['search']) . '</label>'
        . '<input id="mg-q" type="search" name="s" value="' . esc_attr($q) . '" placeholder="' . esc_attr($L['search']) . '" autocomplete="off">'
        . '<button type="submit">' . esc_html($L['search']) . '</button></form></div>';
    $links = [['', $L['all'], eightai_bi_blog_url()]];
    foreach ($c['sections'] as $slug) {
        $t = get_category_by_slug($slug);
        if ($t && $t->count > 0) $links[] = [$slug, $c['section_labels'][$slug] ?? $t->name, eightai_bi_blog_url(['category_name' => $slug])];
    }
    $h .= '<nav class="mg-sections" aria-label="' . esc_attr($c['title']) . '"><div class="mg-wrap"><ul>';
    foreach ($links as $l) {
        $cur = ($l[0] === $active && $q === '') ? ' aria-current="page"' : '';
        $h .= '<li><a href="' . esc_url($l[2]) . '"' . $cur . '>' . esc_html($l[1]) . '</a></li>';
    }
    return $h . '</ul></div></nav></header>';
}

function eightai_bi_lead($it, $s) {
    $h = '<section class="mg-lead" aria-label="' . esc_attr(wp_strip_all_tags($it['title'])) . '"><div class="mg-wrap mg-lead-in">';
    $h .= '<a class="mg-lead-media" href="' . esc_url($it['url']) . '" tabindex="-1" aria-hidden="true">' . eightai_bi_img($it, '(max-width: 760px) 100vw, 760px', true) . '</a>';
    $h .= '<div class="mg-lead-text">' . eightai_bi_title_link($it, 'h2', 'mg-lead-title');
    if ($it['dek'] !== '') $h .= '<p class="mg-dek">' . esc_html($it['dek']) . '</p>';
    $h .= eightai_bi_meta($it);
    $h .= '<p class="mg-read"><a href="' . esc_url($it['url']) . '" aria-hidden="true" tabindex="-1">' . esc_html($s['config']['labels']['read']) . '</a></p>';
    return $h . '</div></div></section>';
}

function eightai_bi_cards($items, $heading) {
    if (!$items) return '';
    $h = '<section class="mg-latest"><div class="mg-wrap">';
    if ($heading !== '') $h .= '<h2 class="mg-h">' . esc_html($heading) . '</h2>';
    $h .= '<ul class="mg-grid">';
    foreach ($items as $it) {
        $h .= '<li class="mg-card"><a class="mg-card-media" href="' . esc_url($it['url']) . '" tabindex="-1" aria-hidden="true">'
            . eightai_bi_img($it, '(max-width: 760px) 100vw, 400px') . '</a>'
            . eightai_bi_title_link($it, 'h3', 'mg-card-title');
        if ($it['dek'] !== '') $h .= '<p class="mg-dek">' . esc_html($it['dek']) . '</p>';
        $h .= eightai_bi_meta($it) . '</li>';
    }
    return $h . '</ul></div></section>';
}

function eightai_bi_news($items, $heading) {
    if (!$items) return '';
    $h = '<section class="mg-news"><div class="mg-wrap"><h2 class="mg-h">' . esc_html($heading) . '</h2><ul class="mg-news-list">';
    foreach ($items as $it) {
        $h .= '<li class="mg-news-item">' . eightai_bi_title_link($it, 'h3', 'mg-news-title');
        $h .= $it['source'] !== '' ? '<p class="mg-meta mg-source">' . esc_html($it['source']) . '</p>' : eightai_bi_meta($it, false);
        $h .= '</li>';
    }
    return $h . '</ul></div></section>';
}

function eightai_bi_list($items, $heading, $more = '') {
    if (!$items) return '';
    $h = '<section class="mg-archive"><div class="mg-wrap">';
    if ($heading !== '') $h .= '<h2 class="mg-h">' . esc_html($heading) . '</h2>';
    $h .= '<ul class="mg-list">';
    foreach ($items as $it) $h .= '<li class="mg-row">' . eightai_bi_title_link($it, 'h3', 'mg-row-title') . eightai_bi_meta($it) . '</li>';
    $h .= '</ul>' . $more;
    return $h . '</div></section>';
}

/** The whole layout for this request, or '' to leave the theme's page alone. */
function eightai_bi_render($s) {
    $c = $s['config']; $L = $c['labels'];
    $cat = isset($_GET['category_name']) ? sanitize_title(wp_unslash((string) $_GET['category_name'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification
    $q   = isset($_GET['s']) ? sanitize_text_field(wp_unslash((string) $_GET['s'])) : '';                         // phpcs:ignore WordPress.Security.NonceVerification
    $paged = max(1, (int) get_query_var('paged'));

    $args = [];
    if ($cat !== '') $args['category_name'] = $cat;
    if ($q !== '') $args['s'] = $q;
    $all = eightai_bi_posts($s, $args);

    $h = '<div class="mg mg-preset-' . esc_attr($s['preset']) . '" id="mg-blog">' . eightai_bi_masthead($s, $cat, $q);

    if ($cat !== '' || $q !== '') {
        // A section or a search: what has a picture as cards, the rest as the list.
        $t = $cat !== '' ? get_category_by_slug($cat) : null;
        if ($cat !== '' && !$t) return '';   // a section that does not exist: the theme's own page stays
        $head = $q !== '' ? $L['results'] . " \u{201C}" . $q . "\u{201D}" : ($t ? ($c['section_labels'][$cat] ?? $t->name) : '');
        if (!$all) {
            $h .= '<section class="mg-archive"><div class="mg-wrap"><h2 class="mg-h">' . esc_html($head) . '</h2><p class="mg-none">' . esc_html($L['none'])
                . ' <a href="' . esc_url(eightai_bi_blog_url()) . '">' . esc_html($L['all']) . '</a></p></div></section>';
            return $h . '</div>';
        }
        $pics = array_values(array_filter($all, function ($it) { return !empty($it['img']); }));
        $rest = array_values(array_filter($all, function ($it) { return empty($it['img']); }));
        $h .= '<div class="mg-filtered"><div class="mg-wrap"><h2 class="mg-h mg-h-page">' . esc_html($head) . '</h2></div>';
        $h .= eightai_bi_cards($pics, '') . eightai_bi_list($rest, $pics ? $L['archive'] : '') . '</div>';
        return $h . '</div>';
    }

    // The front page of the blog: lead, latest, the press, the archive.
    list($lead, $latest, $news, $rest) = eightai_bi_front_split($all, $c);

    if ($paged > 1) {
        $per = max(1, (int) $c['list']);
        $from = $c['archive'] + ($paged - 2) * $per;
        $page = array_slice($rest, $from, $per);
        if (!$page) return '';   // nothing for this page: the theme's own page stays
        $more = count($rest) > $from + $per ? '<p class="mg-more"><a href="' . esc_url(get_pagenum_link($paged + 1)) . '">' . esc_html($L['more']) . '</a></p>' : '';
        return $h . eightai_bi_list($page, $L['archive'], $more) . '</div>';
    }
    if ($lead) $h .= eightai_bi_lead($lead, $s);
    $h .= eightai_bi_cards($latest, $L['latest']);
    $h .= eightai_bi_news($news, $L['news']);
    $arch = array_slice($rest, 0, $c['archive']);
    $more = count($rest) > count($arch) ? '<p class="mg-more"><a href="' . esc_url(get_pagenum_link(2)) . '">' . esc_html($L['more']) . '</a></p>' : '';
    $h .= eightai_bi_list($arch, $L['archive'], $more);
    return $h . '</div>';
}

/** The front page's parts, in one place so the render, the redirect and the next link agree. */
function eightai_bi_front_split($all, $c) {
    $pics = array_values(array_filter($all, function ($it) { return !empty($it['img']) && !$it['news']; }));
    $lead = null;
    foreach ($pics as $it) if ($c['lead'] && $it['id'] === $c['lead']) $lead = $it;
    if (!$lead && $pics) $lead = $pics[0];
    $used = $lead ? [$lead['id'] => true] : [];
    $latest = [];
    foreach ($pics as $it) { if (count($latest) >= $c['latest']) break; if (empty($used[$it['id']])) { $latest[] = $it; $used[$it['id']] = true; } }
    $news = [];
    foreach ($all as $it) { if (count($news) >= $c['news']) break; if ($it['news'] && empty($used[$it['id']])) { $news[] = $it; $used[$it['id']] = true; } }
    $rest = array_values(array_filter($all, function ($it) use ($used) { return empty($used[$it['id']]); }));
    return [$lead, $latest, $news, $rest];
}

/** How many pages the layout fills for this request: a section or a search is one page. */
function eightai_bi_page_count($s) {
    static $memo = null;
    if ($memo !== null) return $memo;
    $c = $s['config'];
    if (!empty($_GET['category_name']) || (isset($_GET['s']) && $_GET['s'] !== '')) return $memo = 1;   // phpcs:ignore WordPress.Security.NonceVerification
    list(, , , $rest) = eightai_bi_front_split(eightai_bi_posts($s), $c);
    $extra = max(0, count($rest) - (int) $c['archive']);
    return $memo = 1 + (int) ceil($extra / max(1, (int) $c['list']));
}

// 1.10.1 (2026-10-19, Nadav; Maya found /blog/page/2/ on nationalhomes.com showing the theme's old
// listing, because the layout had nothing for page 2): a page of the posts page that the layout does
// not fill is sent to the first page for good (301), with the section or search kept, and the SEO
// plugin is told there is no next page. Only while the layout is active for everyone (mode on);
// preview never redirects a visitor.
add_action('template_redirect', function () {
    $s = eightai_bi_for_request();
    if (!$s || $s['mode'] !== 'on') return;
    $paged = max(1, (int) get_query_var('paged'));
    if ($paged < 2 || $paged <= eightai_bi_page_count($s)) return;
    $args = [];
    if (!empty($_GET['category_name'])) $args['category_name'] = sanitize_title(wp_unslash((string) $_GET['category_name']));   // phpcs:ignore WordPress.Security.NonceVerification
    if (isset($_GET['s']) && $_GET['s'] !== '') $args['s'] = sanitize_text_field(wp_unslash((string) $_GET['s']));            // phpcs:ignore WordPress.Security.NonceVerification
    wp_safe_redirect(eightai_bi_blog_url($args), 301);
    exit;
}, 2);

function eightai_bi_no_next($link) {
    $s = eightai_bi_for_request();
    if (!$s || $s['mode'] !== 'on') return $link;
    $paged = max(1, (int) get_query_var('paged'));
    return $paged >= eightai_bi_page_count($s) ? '' : $link;
}
add_filter('aioseo_next_link', 'eightai_bi_no_next', 99);
