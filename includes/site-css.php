<?php
/**
 * Site-wide CSS (1.9.2, 2026-10-13, Nadav).
 *
 * The article skin's site_css prints only on skinned articles. Some fixes belong on every
 * page: National Homes' broken Instagram widget (grey box, placeholder avatar, broken tiles)
 * was hidden on articles and still showed on /blog/. This prints one small stylesheet on
 * every front-end page.
 *
 * Option eightai_site_css_global, set through /fix-settings {"site_css_global": "..."}.
 * Cleaned like the skin's site_css (comments, "<" and @import removed) and refused over
 * 4,000 characters rather than cut, since a cut rule could break the ones before it.
 * Empty, null or false clears it; nothing is printed then.
 * Output carries no vendor name: the style element is #sitewide-css.
 */

if (!defined('ABSPATH')) exit;

if (!defined('EIGHTAI_SITE_CSS_MAX')) define('EIGHTAI_SITE_CSS_MAX', 4000);

function eightai_site_css_clean($css) {
    $css = preg_replace('~/\*.*?\*/~s', '', (string) $css);
    $css = str_replace(['<', '@import'], '', (string) $css);
    return trim((string) $css);
}

/** Save from /fix-settings. Returns the public state, or WP_Error (nothing changes then). */
function eightai_site_css_save($raw) {
    if ($raw === null || $raw === false || (is_string($raw) && trim($raw) === '')) {
        delete_option('eightai_site_css_global');
        return eightai_site_css_public_state();
    }
    if (!is_string($raw)) return new WP_Error('bad_site_css_global', 'site_css_global must be a string of CSS, or null / "" to clear it.', ['status' => 400]);
    $css = eightai_site_css_clean($raw);
    if (strlen($css) > EIGHTAI_SITE_CSS_MAX) {
        return new WP_Error('site_css_global_too_long', 'site_css_global is ' . strlen($css) . ' characters after cleaning; the limit is ' . EIGHTAI_SITE_CSS_MAX . '.', ['status' => 400]);
    }
    if ($css === '') { delete_option('eightai_site_css_global'); return eightai_site_css_public_state(); }
    update_option('eightai_site_css_global', $css, true);
    return eightai_site_css_public_state();
}

/** What /health reports: the size and a fingerprint, never the CSS itself. */
function eightai_site_css_public_state() {
    $css = get_option('eightai_site_css_global');
    if (!is_string($css) || $css === '') return null;
    return ['bytes' => strlen($css), 'sha1' => substr(sha1($css), 0, 12)];
}

add_action('wp_head', function () {
    $css = get_option('eightai_site_css_global');
    if (!is_string($css) || $css === '') return;
    echo "\n<style id=\"sitewide-css\">" . str_replace('<', '', $css) . "</style>\n";
}, 101);   // after the skin's sheet (100), so a site-wide rule can rely on its order
