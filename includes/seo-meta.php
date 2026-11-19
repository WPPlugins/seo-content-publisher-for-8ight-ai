<?php
/**
 * Search titles and descriptions for the site's own pages (1.13.2, 2026-11-19).
 *
 * The plugin already stores a search title and description for the articles it publishes. The
 * site's own pages (home, services, categories) keep whatever the SEO plugin made automatically,
 * often "Page name - Site name" with no description. This lets the platform set, per address on
 * this site, the title and description printed in the page's <head>, and optionally mark an
 * address "noindex" or add one schema.org JSON-LD block to it.
 *
 * Off unless the option eightai_seo_meta holds items. Set through /fix-settings
 *   {"seo_meta": {"items": {"/": {"title": "...", "description": "...", "noindex": false, "jsonld": {...}},
 *                           "/services/": {...}}}}
 * The map REPLACES the stored one; null clears it. Keys are paths on this site ("/" is the home page).
 *
 * Only what is printed changes: nothing is written to posts, post meta, or the SEO plugin's own
 * settings, so clearing the option restores every page exactly as it was. Works with Yoast SEO,
 * Rank Math, All in One SEO, The SEO Framework, and with no SEO plugin at all. Later pages of a list (page 2 and on),
 * feeds, the admin and the REST API are never touched.
 */

if (!defined('ABSPATH')) exit;

const EIGHTAI_SEOM_MAX_ITEMS = 300;
const EIGHTAI_SEOM_MAX_TITLE = 70;
const EIGHTAI_SEOM_MAX_DESC  = 200;
const EIGHTAI_SEOM_MAX_JSONLD = 6000;

function eightai_seom_option() {
    $o = get_option('eightai_seo_meta');
    return (is_array($o) && !empty($o['items']) && is_array($o['items'])) ? $o : null;
}

function eightai_seom_public_state() {
    $o = eightai_seom_option();
    if (!$o) return null;
    return ['items' => count($o['items']), 'paths' => array_keys($o['items']), 'updated_at' => $o['updated_at'] ?? null];
}

/** "/Service/X?y=1" -> "/service/x/". Returns '' when it is not a plain path on this site. */
function eightai_seom_path($p) {
    if (!is_string($p)) return '';
    $p = trim($p);
    if ($p === '' || $p[0] !== '/' || strlen($p) > 200) return '';
    $p = strtok($p, '?#');
    if ($p === false || preg_match('~[\s"\'<>\\\\]|//|\.\.~', $p)) return '';
    $p = strtolower(rawurldecode($p));
    return rtrim($p, '/') . '/';
}

/** One schema.org block: strings cleaned, at most 6 levels deep. Returns the clean array or null. */
function eightai_seom_clean_jsonld($v, $depth = 0) {
    if ($depth > 6) return null;
    if (is_string($v)) return sanitize_text_field($v);
    if (is_int($v) || is_float($v) || is_bool($v)) return $v;
    if (!is_array($v)) return null;
    $out = [];
    foreach ($v as $k => $one) {
        if (is_string($k)) {
            if (!preg_match('/^@?[A-Za-z][A-Za-z0-9]{0,40}$/', $k)) continue;
        }
        $c = eightai_seom_clean_jsonld($one, $depth + 1);
        if ($c === null || $c === '' || $c === []) continue;
        $out[$k] = $c;
    }
    return $out;
}

/** Save from /fix-settings. null / false / "off" clears it. WP_Error changes nothing. */
function eightai_seom_save($raw) {
    if ($raw === null || $raw === false || $raw === '' || $raw === 'off' || $raw === []) {
        delete_option('eightai_seo_meta');
        return null;
    }
    if (is_object($raw)) $raw = json_decode(wp_json_encode($raw), true);
    $bad = function ($m) { return new WP_Error('bad_seo_meta', 'seo_meta: ' . $m, ['status' => 400]); };
    if (!is_array($raw) || !isset($raw['items']) || !is_array($raw['items'])) return $bad('needs {"items": {"/path/": {...}}}, or null to clear it.');
    if (count($raw['items']) > EIGHTAI_SEOM_MAX_ITEMS) return $bad('at most ' . EIGHTAI_SEOM_MAX_ITEMS . ' addresses.');
    $items = [];
    foreach ($raw['items'] as $path => $it) {
        $p = eightai_seom_path(is_string($path) ? $path : '');
        if ($p === '') return $bad('"' . (is_string($path) ? substr($path, 0, 80) : '?') . '" is not a path on this site (it starts with "/").');
        if (!is_array($it)) return $bad($p . ' must be an object.');
        foreach (array_keys($it) as $k) {
            if (!in_array($k, ['title', 'description', 'noindex', 'jsonld'], true)) return $bad($p . ': unknown field "' . $k . '".');
        }
        $one = [];
        foreach (['title' => EIGHTAI_SEOM_MAX_TITLE, 'description' => EIGHTAI_SEOM_MAX_DESC] as $k => $max) {
            if (!array_key_exists($k, $it) || $it[$k] === null) continue;
            if (!is_string($it[$k])) return $bad($p . ' ' . $k . ' must be text.');
            $t = sanitize_text_field($it[$k]);
            $len = function_exists('mb_strlen') ? mb_strlen($t) : strlen($t);
            if ($len > $max) return $bad($p . ' ' . $k . ' is ' . $len . ' characters; the limit is ' . $max . '.');
            if ($t !== '') $one[$k] = $t;
        }
        if (!empty($it['noindex'])) $one['noindex'] = true;
        if (array_key_exists('jsonld', $it) && $it['jsonld'] !== null && $it['jsonld'] !== '' && $it['jsonld'] !== []) {
            $j = is_array($it['jsonld']) ? eightai_seom_clean_jsonld($it['jsonld']) : null;
            if (!$j || ($j['@context'] ?? '') !== 'https://schema.org' || empty($j['@type'])) {
                return $bad($p . ' jsonld must be one schema.org object with "@context": "https://schema.org" and an "@type".');
            }
            if (strlen((string) wp_json_encode($j)) > EIGHTAI_SEOM_MAX_JSONLD) return $bad($p . ' jsonld is larger than ' . EIGHTAI_SEOM_MAX_JSONLD . ' bytes.');
            $one['jsonld'] = $j;
        }
        if ($one) $items[$p] = $one;
    }
    if (!$items) { delete_option('eightai_seo_meta'); return null; }
    update_option('eightai_seo_meta', ['items' => $items, 'updated_at' => gmdate('c')], true);
    return eightai_seom_public_state();
}

/** The stored item for the page being shown, or [] when there is none. */
function eightai_seom_for_request() {
    static $memo = null;
    if ($memo !== null) return $memo;
    $memo = [];
    $o = eightai_seom_option();
    if (!$o) return $memo;
    if (is_admin() || is_feed() || is_404() || (defined('REST_REQUEST') && REST_REQUEST)) return $memo;
    if (function_exists('is_paged') && is_paged()) return $memo;
    if (function_exists('is_search') && is_search()) return $memo;
    $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';  // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with stored keys only, never printed
    $path = eightai_seom_path((string) strtok($uri, '?#'));
    if ($path === '') return $memo;
    $base = eightai_seom_path((string) wp_parse_url(home_url('/'), PHP_URL_PATH));   // a site in a sub-folder
    if ($base !== '' && $base !== '/' && strpos($path, $base) === 0) $path = '/' . substr($path, strlen($base));
    if (isset($o['items'][$path]) && is_array($o['items'][$path])) $memo = $o['items'][$path];
    return $memo;
}

function eightai_seom_title($t) {
    $it = eightai_seom_for_request();
    return !empty($it['title']) ? $it['title'] : $t;
}
function eightai_seom_desc($d) {
    $it = eightai_seom_for_request();
    return !empty($it['description']) ? $it['description'] : $d;
}

// The title: WordPress itself, then each SEO plugin's own filter (they print their own tag).
add_filter('pre_get_document_title', 'eightai_seom_title', 99);
add_filter('wpseo_title', 'eightai_seom_title', 99);
add_filter('wpseo_opengraph_title', 'eightai_seom_title', 99);
add_filter('wpseo_twitter_title', 'eightai_seom_title', 99);
add_filter('rank_math/frontend/title', 'eightai_seom_title', 99);
add_filter('aioseo_title', 'eightai_seom_title', 99);
// 1.15.1 (2026-11-20): themes without title-tag support (Divi) print the title through wp_title(),
// which The SEO Framework fills at priority 9; this runs after it.
add_filter('wp_title', 'eightai_seom_title', 99);
// The SEO Framework (1.15.1): its own title (also used for its og:title and twitter:title) and description.
// $args === null means the page being shown; any other call (admin columns, sitemaps) is left alone.
foreach (['the_seo_framework_title_from_custom_field', 'the_seo_framework_title_from_generation'] as $eightai_seom_f) {
    add_filter($eightai_seom_f, function ($t, $args = null) { return $args === null ? eightai_seom_title($t) : $t; }, 99, 2);
}
foreach (['the_seo_framework_custom_field_description', 'the_seo_framework_generated_description'] as $eightai_seom_f) {
    add_filter($eightai_seom_f, function ($d, $args = null) { return $args === null ? eightai_seom_desc($d) : $d; }, 99, 2);
}
unset($eightai_seom_f);

// The description.
add_filter('wpseo_metadesc', 'eightai_seom_desc', 99);
add_filter('wpseo_opengraph_desc', 'eightai_seom_desc', 99);
add_filter('wpseo_twitter_description', 'eightai_seom_desc', 99);
add_filter('rank_math/frontend/description', 'eightai_seom_desc', 99);
add_filter('aioseo_description', 'eightai_seom_desc', 99);
foreach (['aioseo_facebook_tags' => ['og:title', 'og:description'], 'aioseo_twitter_tags' => ['twitter:title', 'twitter:description']] as $eightai_seom_tag => $eightai_seom_keys) {
    add_filter($eightai_seom_tag, function ($tags) use ($eightai_seom_keys) {
        $it = eightai_seom_for_request();
        if (!is_array($tags)) return $tags;
        if (!empty($it['title'])) $tags[$eightai_seom_keys[0]] = $it['title'];
        if (!empty($it['description'])) $tags[$eightai_seom_keys[1]] = $it['description'];
        return $tags;
    }, 99);
}
unset($eightai_seom_tag, $eightai_seom_keys);

// "noindex": WordPress's own robots tag and each SEO plugin's.
add_filter('wp_robots', function ($r) {
    $it = eightai_seom_for_request();
    if (!empty($it['noindex']) && is_array($r)) { $r['noindex'] = true; $r['follow'] = true; unset($r['index'], $r['max-image-preview'], $r['max-snippet'], $r['max-video-preview']); }
    return $r;
}, 99);
add_filter('wpseo_robots', function ($s) {
    $it = eightai_seom_for_request();
    return !empty($it['noindex']) ? 'noindex, follow' : $s;
}, 99);
add_filter('wpseo_robots_array', function ($r) {
    $it = eightai_seom_for_request();
    return !empty($it['noindex']) ? ['index' => 'noindex', 'follow' => 'follow'] : $r;
}, 99);
add_filter('rank_math/frontend/robots', function ($r) {
    $it = eightai_seom_for_request();
    return !empty($it['noindex']) ? ['index' => 'noindex', 'follow' => 'follow'] : $r;
}, 99);
add_filter('aioseo_robots_meta', function ($r) {
    $it = eightai_seom_for_request();
    if (!empty($it['noindex']) && is_array($r)) { $r['noindex'] = 'noindex'; $r['nofollow'] = 'follow'; }
    return $r;
}, 99);

// With no SEO plugin nobody prints a description, so this does; and the JSON-LD block on any site.
add_action('wp_head', function () {
    $it = eightai_seom_for_request();
    if (!$it) return;
    $has_seo = defined('WPSEO_VERSION') || defined('RANK_MATH_VERSION') || defined('AIOSEO_VERSION') || defined('THE_SEO_FRAMEWORK_VERSION');
    if (!$has_seo && !empty($it['description'])) {
        echo '<meta name="description" content="' . esc_attr($it['description']) . '" />' . "\n";
    }
    if (!empty($it['jsonld']) && is_array($it['jsonld'])) {
        echo '<script type="application/ld+json">' . wp_json_encode($it['jsonld'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON, tags hex-encoded
    }
}, 5);
