<?php
/**
 * Descriptions for All in One SEO (1.10.0, 2026-10-18, Nadav).
 *
 * The plugin stores each article's meta description under the Yoast and Rank Math keys.
 * All in One SEO reads neither, so on an AIOSEO site the page's description was AIOSEO's
 * own automatic text: the start of the body, title and byline included (nationalhomes.com,
 * found 2026-10-17). The posts page there carried the description "TESTING".
 *
 * Off unless the option eightai_seo_descriptions says otherwise. Set through /fix-settings
 * {"seo_descriptions": {"posts_page": "text" | "", "our_posts": true | false}}; null clears it.
 *   posts_page  the description of the posts page (Settings > Reading > Posts page)
 *   our_posts   articles this plugin published show their stored meta description
 * Only the printed description, og:description and twitter:description change; nothing in
 * AIOSEO's own settings or tables is written. Sites without AIOSEO are not touched.
 */

if (!defined('ABSPATH')) exit;

function eightai_seod_option() {
    $o = get_option('eightai_seo_descriptions');
    return is_array($o) ? $o : null;
}

function eightai_seod_public_state() {
    $o = eightai_seod_option();
    if (!$o) return null;
    return [
        'posts_page' => (string) ($o['posts_page'] ?? ''),
        'our_posts'  => !empty($o['our_posts']),
        'aioseo'     => defined('AIOSEO_VERSION'),
        'updated_at' => $o['updated_at'] ?? null,
    ];
}

/** Save from /fix-settings. null / false / "off" clears it. WP_Error changes nothing. */
function eightai_seod_save($raw) {
    if ($raw === null || $raw === false || $raw === '' || $raw === 'off' || $raw === []) {
        delete_option('eightai_seo_descriptions');
        return null;
    }
    if (is_object($raw)) $raw = json_decode(wp_json_encode($raw), true);
    if (!is_array($raw)) return new WP_Error('bad_seo_descriptions', 'seo_descriptions must be an object, or null to clear it.', ['status' => 400]);
    $old = eightai_seod_option() ?: [];
    $pp = array_key_exists('posts_page', $raw) ? $raw['posts_page'] : ($old['posts_page'] ?? '');
    if (!is_string($pp)) return new WP_Error('bad_seo_descriptions', 'posts_page must be a string.', ['status' => 400]);
    $pp = sanitize_text_field($pp);
    if (strlen($pp) > 320) return new WP_Error('seo_description_too_long', 'posts_page is ' . strlen($pp) . ' characters; the limit is 320.', ['status' => 400]);
    $ours = array_key_exists('our_posts', $raw) ? (bool) $raw['our_posts'] : !empty($old['our_posts']);
    if ($pp === '' && !$ours) { delete_option('eightai_seo_descriptions'); return null; }
    update_option('eightai_seo_descriptions', ['posts_page' => $pp, 'our_posts' => $ours, 'updated_at' => gmdate('c')], true);
    return eightai_seod_public_state();
}

/** The description this request should print, or '' to leave AIOSEO's own. */
function eightai_seod_for_request() {
    static $memo = null;
    if ($memo !== null) return $memo;
    $memo = '';
    $o = eightai_seod_option();
    if (!$o || is_admin() || is_feed()) return $memo;
    // the posts page in every view the theme serves there (section, search, page 2): one page, one canonical
    if (is_home() && get_option('page_for_posts') && !is_404()) {
        $memo = (string) ($o['posts_page'] ?? '');
        return $memo;
    }
    if (!empty($o['our_posts']) && is_singular('post')) {
        $post = get_post(get_queried_object_id());
        if ($post && preg_match('~\bdata-(?:8ight|sb)=["\']article-wrap["\']~', $post->post_content)) {
            $memo = trim((string) get_post_meta($post->ID, '_yoast_wpseo_metadesc', true));
        }
    }
    return $memo;
}

add_filter('aioseo_description', function ($d) {
    $mine = eightai_seod_for_request();
    return $mine !== '' ? $mine : $d;
}, 99);

add_filter('aioseo_facebook_tags', function ($tags) {
    $mine = eightai_seod_for_request();
    if ($mine !== '' && is_array($tags)) $tags['og:description'] = $mine;
    return $tags;
}, 99);

add_filter('aioseo_twitter_tags', function ($tags) {
    $mine = eightai_seod_for_request();
    if ($mine !== '' && is_array($tags)) $tags['twitter:description'] = $mine;
    return $tags;
}, 99);
