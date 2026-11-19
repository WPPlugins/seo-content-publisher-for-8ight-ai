<?php
/**
 * Search titles, descriptions and noindex per page (1.13.3, 2026-11-19).
 *
 * A site that runs All in One SEO prints its own automatic title and description on every
 * page ("Home - Site", the first lines of the body). This lets the platform set, for named
 * pages, the title and description search engines show, and keep utility pages (thank-you
 * pages, footer blocks, old copies) out of search results and out of the sitemap.
 *
 * Off unless the option eightai_seo_pages exists. Set through /fix-settings:
 *   {"seo_pages": {"items": [{"path": "/about-us/", "title": "...", "description": "...", "noindex": false}]}}
 *   items replace the whole list; "seo_pages": null clears it and every page is back to its own.
 * Nothing is written into AIOSEO's settings or tables, and no post is edited: the values are
 * applied only while the page prints. Unknown paths are refused, so a typo changes nothing.
 * On a site without All in One SEO only the noindex part acts (robots header and wp_robots).
 */

if (!defined('ABSPATH')) exit;

function eightai_sp_option() {
    $o = get_option('eightai_seo_pages');
    return (is_array($o) && !empty($o['items']) && is_array($o['items'])) ? $o : null;
}

function eightai_sp_public_state() {
    $o = eightai_sp_option();
    if (!$o) return null;
    $t = 0; $d = 0; $n = 0;
    foreach ($o['items'] as $it) { if (!empty($it['title'])) $t++; if (!empty($it['description'])) $d++; if (!empty($it['noindex'])) $n++; }
    return ['pages' => count($o['items']), 'titles' => $t, 'descriptions' => $d, 'noindex' => $n,
            'aioseo' => defined('AIOSEO_VERSION'), 'updated_at' => $o['updated_at'] ?? null];
}

/** "/about-us/" -> post id, or 0. "/" is the static front page. */
function eightai_sp_resolve($path) {
    $path = '/' . ltrim((string) $path, '/');
    if ($path === '/') return (get_option('show_on_front') === 'page') ? (int) get_option('page_on_front') : 0;
    $id = (int) url_to_postid(home_url($path));
    if (!$id) {
        $p = get_page_by_path(trim($path, '/'), OBJECT, ['page', 'post']);
        if ($p) $id = (int) $p->ID;
    }
    if (!$id) return 0;
    $post = get_post($id);
    return ($post && $post->post_status === 'publish') ? $id : 0;
}

/** Save from /fix-settings. null / false / "off" clears it. WP_Error changes nothing. */
function eightai_sp_save($raw) {
    if ($raw === null || $raw === false || $raw === '' || $raw === 'off' || $raw === []) {
        delete_option('eightai_seo_pages');
        return null;
    }
    if (is_object($raw)) $raw = json_decode(wp_json_encode($raw), true);
    if (!is_array($raw) || !isset($raw['items']) || !is_array($raw['items'])) {
        return new WP_Error('bad_seo_pages', 'seo_pages must be {"items": [...]}, or null to clear it.', ['status' => 400]);
    }
    if (count($raw['items']) > 400) return new WP_Error('bad_seo_pages', 'At most 400 pages.', ['status' => 400]);
    $items = []; $unknown = []; $bad = [];
    foreach ($raw['items'] as $i => $it) {
        if (!is_array($it) || !isset($it['path']) || !is_string($it['path'])) { $bad[] = '#' . $i . ' has no path'; continue; }
        $id = eightai_sp_resolve($it['path']);
        if (!$id) { $unknown[] = $it['path']; continue; }
        $title = isset($it['title']) ? trim(preg_replace('/\s+/', ' ', sanitize_text_field((string) $it['title']))) : '';
        $desc  = isset($it['description']) ? trim(preg_replace('/\s+/', ' ', sanitize_text_field((string) $it['description']))) : '';
        if (strlen($title) > 90) $bad[] = $it['path'] . ' title is ' . strlen($title) . ' characters (limit 90)';
        if (strlen($desc) > 320) $bad[] = $it['path'] . ' description is ' . strlen($desc) . ' characters (limit 320)';
        $noindex = !empty($it['noindex']);
        if ($title === '' && $desc === '' && !$noindex) continue;
        $items[(string) $id] = ['path' => $it['path'], 'title' => $title, 'description' => $desc, 'noindex' => $noindex];
    }
    if ($unknown) return new WP_Error('seo_pages_unknown_path', 'No published page at: ' . implode(', ', $unknown) . '. Nothing was changed.', ['status' => 400]);
    if ($bad) return new WP_Error('bad_seo_pages', implode('; ', $bad) . '. Nothing was changed.', ['status' => 400]);
    if (!$items) { delete_option('eightai_seo_pages'); return null; }
    update_option('eightai_seo_pages', ['items' => $items, 'updated_at' => gmdate('c')], true);
    return eightai_sp_public_state();
}

/** The entry for the page being printed, or null. */
function eightai_sp_current() {
    static $memo = false;
    if ($memo !== false) return $memo;
    $memo = null;
    if (is_admin() || is_feed() || is_404()) return $memo;
    $o = eightai_sp_option();
    if (!$o) return $memo;
    $id = 0;
    if (is_front_page() && get_option('show_on_front') === 'page') $id = (int) get_option('page_on_front');
    elseif (is_singular()) $id = (int) get_queried_object_id();
    // the posts page, when it is a page of its own
    elseif (is_home() && get_option('page_for_posts') && !is_paged()) $id = (int) get_option('page_for_posts');
    if ($id && isset($o['items'][(string) $id])) $memo = $o['items'][(string) $id];
    return $memo;
}

add_filter('aioseo_title', function ($t) {
    $e = eightai_sp_current();
    return ($e && $e['title'] !== '') ? $e['title'] : $t;
}, 100);

// after seo-descriptions.php (99): a page named here wins
add_filter('aioseo_description', function ($d) {
    $e = eightai_sp_current();
    return ($e && $e['description'] !== '') ? $e['description'] : $d;
}, 100);

add_filter('aioseo_facebook_tags', function ($tags) {
    $e = eightai_sp_current();
    if (!$e || !is_array($tags)) return $tags;
    if ($e['title'] !== '') $tags['og:title'] = $e['title'];
    if ($e['description'] !== '') $tags['og:description'] = $e['description'];
    return $tags;
}, 100);

add_filter('aioseo_twitter_tags', function ($tags) {
    $e = eightai_sp_current();
    if (!$e || !is_array($tags)) return $tags;
    if ($e['title'] !== '') $tags['twitter:title'] = $e['title'];
    if ($e['description'] !== '') $tags['twitter:description'] = $e['description'];
    return $tags;
}, 100);

// noindex, links still followed
add_filter('aioseo_robots_meta', function ($attrs) {
    $e = eightai_sp_current();
    if (!$e || empty($e['noindex']) || !is_array($attrs)) return $attrs;
    $attrs['noindex'] = 'noindex';
    return $attrs;
}, 100);

add_filter('wp_robots', function ($robots) {
    $e = eightai_sp_current();
    if ($e && !empty($e['noindex'])) { $robots['noindex'] = true; unset($robots['index']); }
    return $robots;
}, 100);

// a header as well, so the page stays out even if a theme or plugin drops the meta tag
add_action('template_redirect', function () {
    $e = eightai_sp_current();
    if ($e && !empty($e['noindex']) && !headers_sent()) header('X-Robots-Tag: noindex, follow', false);
}, 1);

// out of the All in One SEO sitemap
add_filter('aioseo_sitemap_exclude_posts', function ($ids, $type = '') {
    $o = eightai_sp_option();
    if (!$o) return $ids;
    if (!is_array($ids)) $ids = [];
    foreach ($o['items'] as $id => $it) if (!empty($it['noindex'])) $ids[] = (int) $id;
    return array_values(array_unique(array_map('intval', $ids)));
}, 100, 2);

// out of the core WordPress sitemap too (sites without an SEO plugin)
add_filter('wp_sitemaps_posts_query_args', function ($args) {
    $o = eightai_sp_option();
    if (!$o) return $args;
    $ex = [];
    foreach ($o['items'] as $id => $it) if (!empty($it['noindex'])) $ex[] = (int) $id;
    if ($ex) $args['post__not_in'] = array_merge(isset($args['post__not_in']) ? (array) $args['post__not_in'] : [], $ex);
    return $args;
}, 100);
