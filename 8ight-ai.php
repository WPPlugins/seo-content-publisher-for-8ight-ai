<?php
/**
 * Plugin Name: SEO Content Publisher for 8ight.ai
 * Plugin URI: https://8ight.ai/wordpress-plugin/
 * Description: Connects your WordPress site to the 8ight.ai platform. Automatically publishes SEO-optimized content directly to your site.
 * Version: 1.15.6
 * Author: 8ight.ai
 * Author URI: https://8ight.ai
 * License: GPL v2 or later
 * Text Domain: seo-content-publisher-for-8ight-ai
 */

if (!defined('ABSPATH')) exit;

define('EIGHTAI_VERSION', '1.15.6');
define('EIGHTAI_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('EIGHTAI_PLUGIN_URL', plugin_dir_url(__FILE__));
define('EIGHTAI_API_NAMESPACE', '8ight-ai/v1');
// 1.14.0 (2026-11-17): the public relays (beacon, view count, lead form, chat) are also served under a neutral
// namespace. On a site in neutral mode (an agency's client: white label) every URL, id and class this plugin prints
// into a visitor's page uses neutral names, so the page source never names the platform.
define('EIGHTAI_NEUTRAL_NS', 'site-relay/v1');

/** 1.14.0: neutral mode. Set by the platform through /fix-settings {neutral_output:true}; off by default. */
function eightai_neutral() {
    return (string) get_option('eightai_neutral_output', '0') === '1';
}

/** 1.14.0: the namespace for URLs printed into visitors' pages. */
function eightai_public_ns() {
    return eightai_neutral() ? EIGHTAI_NEUTRAL_NS : EIGHTAI_API_NAMESPACE;
}

// 1.8.0 (2026-10-09): the article skin, off unless /fix-settings turns it on for a site.
require_once EIGHTAI_PLUGIN_DIR . 'includes/article-skin.php';
require_once EIGHTAI_PLUGIN_DIR . 'includes/skins/fl-beauty.php';
require_once EIGHTAI_PLUGIN_DIR . 'includes/skins/nh-editorial.php';
// 1.9.0 (2026-10-11): Google's preferred-source button, off unless /fix-settings turns it on.
require_once EIGHTAI_PLUGIN_DIR . 'includes/preferred-source.php';
// 1.9.2 (2026-10-13): the related reading box in the site's own colours, off unless /fix-settings sets it.
require_once EIGHTAI_PLUGIN_DIR . 'includes/related-style.php';
// 1.9.2 (2026-10-13): one small site-wide stylesheet, empty unless /fix-settings sets it.
require_once EIGHTAI_PLUGIN_DIR . 'includes/site-css.php';
// 1.10.0 (2026-10-17): a magazine layout for the posts page, off unless /fix-settings turns it on.
require_once EIGHTAI_PLUGIN_DIR . 'includes/blog-index.php';
require_once EIGHTAI_PLUGIN_DIR . 'includes/skins/nh-magazine.php';
// 1.10.0 (2026-10-18): article and posts-page descriptions for All in One SEO, off unless /fix-settings sets them.
require_once EIGHTAI_PLUGIN_DIR . 'includes/seo-descriptions.php';
// 1.15.0 (2026-11-19): search titles, descriptions and noindex per page, by post (All in One SEO sites).
require_once EIGHTAI_PLUGIN_DIR . 'includes/seo-pages.php';
// 1.15.0 (2026-11-19): search titles, descriptions, noindex and one JSON-LD block per address (any SEO plugin, archives too).
require_once EIGHTAI_PLUGIN_DIR . 'includes/seo-meta.php';
// 1.15.1 (2026-11-20): per-address titles and descriptions also work with The SEO Framework and with themes that print the title through wp_title().
// 1.15.0 (2026-11-19): crawler visit counts, /bot-check, /audit and related links after the content.
require_once EIGHTAI_PLUGIN_DIR . 'includes/geo-tools.php';
// 1.15.3 (2026-11-22): the platform reads one public page through the plugin when the host turns its crawler away. Read only.
require_once EIGHTAI_PLUGIN_DIR . 'includes/page-text.php';
// 1.12.0 (2026-11-05): the callback form at the end of our articles, off unless /fix-settings turns it on.
require_once EIGHTAI_PLUGIN_DIR . 'includes/lead-form-auto.php';
// 1.13.0 (2026-11-05): the optional site chat, off unless /fix-settings turns it on.
// 1.13.1 (2026-11-12): the site chat may take an optional animated corner figure (site_chat.figure).
// 1.13.2 (2026-11-17): ready-made questions under the greeting (site_chat.quick_replies) and https addresses in replies become links.
require_once EIGHTAI_PLUGIN_DIR . 'includes/site-chat.php';
// 1.15.5 (2026-12-03): copy the site's own contact form submissions to the platform for counting, off unless /fix-settings turns it on.
require_once EIGHTAI_PLUGIN_DIR . 'includes/form-relay.php';

// ============================================================
//  ACTIVATION / DEACTIVATION
// ============================================================

register_activation_hook(__FILE__, 'eightai_activate');
register_deactivation_hook(__FILE__, 'eightai_deactivate');

function eightai_activate() {
    // Generate a secure API key on activation if not already set
    if (!get_option('eightai_api_key')) {
        update_option('eightai_api_key', eightai_generate_key());
    }
    update_option('eightai_connected', 0);
    update_option('eightai_auto_publish', 1);
    update_option('eightai_default_author', 1);
    update_option('eightai_default_category', 1);
    // Ensure the /llms.txt rewrite rule registers right after activation.
    eightai_register_llms_txt_rewrite();
    eightai_log('Plugin activated. API key generated.');
    flush_rewrite_rules();
}

function eightai_deactivate() {
    eightai_log('Plugin deactivated.');
    flush_rewrite_rules();
}

function eightai_generate_key() {
    return '8ai_' . bin2hex(random_bytes(24));
}

// ============================================================
//  REST API ENDPOINTS
// ============================================================

// CORS for the platform's own screens (1.11.0, security review 2026-10-29).
// Before 1.11.0 this filter replaced WordPress's own CORS handling on EVERY REST
// route of the site and answered any *.vercel.app page with its own origin and
// credentials allowed. Now WordPress's own handling stays in place for the site's
// other routes, and this plugin's routes answer only the exact origins below,
// never with credentials (the platform sends a Bearer key, not cookies; publishing
// itself is server to server and needs no CORS at all).
add_action('rest_api_init', function() {
    add_filter('rest_pre_serve_request', 'eightai_cors_headers', 15, 4);
}, 15);

function eightai_cors_allowed_origins() {
    return ['https://app.8ight.ai', 'https://agency.8ight.ai', 'https://admin.8ight.ai', 'https://8ight.ai'];
}

function eightai_cors_headers($served, $result = null, $request = null, $server = null) {
    if (!($request instanceof WP_REST_Request)) return $served;
    $route = (string) $request->get_route();
    if (strpos($route, '/' . EIGHTAI_API_NAMESPACE . '/') !== 0 && strpos($route, '/' . EIGHTAI_NEUTRAL_NS . '/') !== 0) return $served;
    // WordPress core (rest_send_cors_headers, priority 10) has already answered with
    // the caller's origin and credentials allowed; on this plugin's routes that is
    // narrowed to the exact list, and credentials are never allowed.
    if (!headers_sent()) header_remove('Access-Control-Allow-Credentials');
    $origin = get_http_origin();
    if (!$origin || !in_array($origin, eightai_cors_allowed_origins(), true)) {
        if (!headers_sent()) header_remove('Access-Control-Allow-Origin');
        return $served;
    }
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Max-Age: 600');
    header('Vary: Origin', false);
    return $served;
}

add_action('rest_api_init', 'eightai_register_routes');

function eightai_register_routes() {

    // First-party relays for the visitor beacons and the callback form (1.11.0).
    // Public by design (a visitor's browser calls them), fixed destinations only.
    register_rest_route(EIGHTAI_API_NAMESPACE, '/b', [
        'methods'             => 'POST',
        'callback'            => 'eightai_relay_page_beacon',
        'permission_callback' => '__return_true',
    ]);
    register_rest_route(EIGHTAI_API_NAMESPACE, '/v', [
        'methods'             => 'GET',
        'callback'            => 'eightai_relay_article_view',
        'permission_callback' => '__return_true',
    ]);
    register_rest_route(EIGHTAI_API_NAMESPACE, '/lead', [
        'methods'             => 'POST',
        'callback'            => 'eightai_relay_lead',
        'permission_callback' => '__return_true',
    ]);
    // 1.13.0: the optional site chat. Answers only while the chat is on (or in preview, for editors).
    register_rest_route(EIGHTAI_API_NAMESPACE, '/chat', [
        'methods'             => 'POST',
        'callback'            => 'eightai_relay_chat',
        'permission_callback' => '__return_true',
    ]);
    // 1.14.0: the same four public relays under the neutral namespace (same callbacks, same rules). Always
    // registered, so a page cached before neutral mode was switched on keeps working either way.
    foreach ([['/b', 'POST', 'eightai_relay_page_beacon'], ['/v', 'GET', 'eightai_relay_article_view'],
              ['/lead', 'POST', 'eightai_relay_lead'], ['/chat', 'POST', 'eightai_relay_chat']] as $r) {
        register_rest_route(EIGHTAI_NEUTRAL_NS, $r[0], ['methods' => $r[1], 'callback' => $r[2], 'permission_callback' => '__return_true']);
    }

    // Ping — test connectivity
    register_rest_route(EIGHTAI_API_NAMESPACE, '/ping', [
        'methods'             => 'GET',
        'callback'            => 'eightai_ping',
        'permission_callback' => 'eightai_auth',
    ]);

    // Publish or update a post
    register_rest_route(EIGHTAI_API_NAMESPACE, '/publish', [
        'methods'             => 'POST',
        'callback'            => 'eightai_publish_post',
        'permission_callback' => 'eightai_auth',
        'args'                => eightai_publish_args(),
    ]);

    // Get post by slug
    // 1.15.2: move a post this platform published to a new address (the old one 301s to it).
    register_rest_route(EIGHTAI_API_NAMESPACE, '/rename', [
        'methods'             => 'POST',
        'callback'            => 'eightai_rename_post',
        'permission_callback' => 'eightai_auth',
    ]);
    register_rest_route(EIGHTAI_API_NAMESPACE, '/post/(?P<slug>[a-z0-9\-]+)', [
        'methods'             => 'GET',
        'callback'            => 'eightai_get_post',
        'permission_callback' => 'eightai_auth',
    ]);

    // Delete a post by slug
    register_rest_route(EIGHTAI_API_NAMESPACE, '/post/(?P<slug>[a-z0-9\-]+)', [
        'methods'             => 'DELETE',
        'callback'            => 'eightai_delete_post',
        'permission_callback' => 'eightai_auth',
    ]);

    // List recent posts
    register_rest_route(EIGHTAI_API_NAMESPACE, '/posts', [
        'methods'             => 'GET',
        'callback'            => 'eightai_list_posts',
        'permission_callback' => 'eightai_auth',
    ]);

    // Site info
    register_rest_route(EIGHTAI_API_NAMESPACE, '/site-info', [
        'methods'             => 'GET',
        'callback'            => 'eightai_site_info',
        'permission_callback' => 'eightai_auth',
    ]);

    // Health — remote diagnostics for fleet audits: version, indexability,
    // sitemap reality vs published counts, active SEO stack. Added in 1.2.0
    // after a fleet audit found a customer noindexed for weeks with nobody
    // able to see it remotely.
    register_rest_route(EIGHTAI_API_NAMESPACE, '/indexnow', [
        'methods'             => 'POST',
        'callback'            => 'eightai_rest_indexnow',
        'permission_callback' => 'eightai_auth',
    ]);
    register_rest_route(EIGHTAI_API_NAMESPACE, '/health', [
        'methods'             => 'GET',
        'callback'            => 'eightai_health',
        'permission_callback' => 'eightai_auth',
    ]);

    // Fix settings — the small set of remote repairs the platform may need:
    // blog_public (a site was silently noindexed by this exact switch) and a
    // sitemap cache flush. Auth'd like everything else.
    // 1.15.0: read-only checks for the platform.
    register_rest_route(EIGHTAI_API_NAMESPACE, '/bot-check', [
        'methods' => 'GET', 'callback' => 'eightai_geo_bot_check', 'permission_callback' => 'eightai_auth',
    ]);
    register_rest_route(EIGHTAI_API_NAMESPACE, '/audit', [
        'methods' => 'GET', 'callback' => 'eightai_geo_audit', 'permission_callback' => 'eightai_auth',
    ]);
    // 1.15.3: one public page, as a signed-out visitor gets it, and robots.txt. Read only, nothing stored.
    register_rest_route(EIGHTAI_API_NAMESPACE, '/page-text', [
        'methods' => 'GET', 'callback' => 'eightai_pt_page', 'permission_callback' => 'eightai_auth',
    ]);
    register_rest_route(EIGHTAI_API_NAMESPACE, '/page-text/robots', [
        'methods' => 'GET', 'callback' => 'eightai_pt_robots', 'permission_callback' => 'eightai_auth',
    ]);
    register_rest_route(EIGHTAI_API_NAMESPACE, '/fix-settings', [
        'methods'             => 'POST',
        'callback'            => 'eightai_fix_settings',
        'permission_callback' => 'eightai_auth',
    ]);

    // One-shot retroactive date fix: set post_modified for a post by slug.
    // Used to restore "Last updated" back to the original publish time after
    // a backfill that bumped every article on the listing to today.
    register_rest_route(EIGHTAI_API_NAMESPACE, '/set-modified-date', [
        'methods'             => 'POST',
        'callback'            => 'eightai_set_modified_date',
        'permission_callback' => 'eightai_auth',
        'args' => [
            'slug'        => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_title'],
            'modified_at' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
        ],
    ]);

    // 1.9.4 (2026-10-14): set a published article's categories and nothing else.
    register_rest_route(EIGHTAI_API_NAMESPACE, '/set-categories', [
        'methods'             => 'POST',
        'callback'            => 'eightai_set_categories',
        'permission_callback' => 'eightai_auth',
        'args' => [
            'post_id'        => ['required' => true,  'type' => 'integer'],
            'categories'     => ['required' => true,  'type' => 'array'],
            'create_missing' => ['required' => false, 'type' => 'boolean', 'default' => false],
            'dry_run'        => ['required' => false, 'type' => 'boolean', 'default' => false],
        ],
    ]);
}

// ============================================================
//  ENDPOINT: SET CATEGORIES (1.9.4, 2026-10-14, Nadav)
// ============================================================
// Published articles are never edited, but four National Homes articles had been left in
// "Uncategorized" and the client asked for their categories back. /publish cannot do that
// without sending the whole body again, so this route touches the post's category terms
// only: no title, body, excerpt, status, author, dates or meta. It replaces the post's
// categories with the ones named (that is how "Uncategorized" goes away).
// Safety: only posts this plugin published (they carry _8ight_published_at or the article
// wrap), never the site owner's own posts; a name the site does not have is refused unless
// create_missing is true, so a typo cannot add a public category; nothing changes unless
// every name resolves; dry_run reports the plan and changes nothing. The answer carries a
// fingerprint of the body and the modified date before and after, as proof.
function eightai_set_categories(WP_REST_Request $request) {
    $post_id = (int) $request->get_param('post_id');
    $names   = $request->get_param('categories');
    $create  = (bool) $request->get_param('create_missing');
    $dry     = (bool) $request->get_param('dry_run');

    $post = $post_id > 0 ? get_post($post_id) : null;
    if (!$post || $post->post_type !== 'post') {
        return new WP_Error('not_found', 'No post with this post_id.', ['status' => 404]);
    }
    $ours = get_post_meta($post->ID, '_8ight_published_at', true) !== ''
        || preg_match('~\bdata-(?:8ight|sb)=["\']article-wrap["\']~', (string) $post->post_content);
    if (!$ours) {
        return new WP_Error('not_ours', 'This post was not published by this plugin; its categories are left to the site owner.', ['status' => 403]);
    }
    if (!is_array($names)) $names = [];
    $clean = [];
    foreach ($names as $n) {
        $n = is_string($n) ? trim(sanitize_text_field($n)) : '';
        if ($n !== '' && !in_array($n, $clean, true)) $clean[] = $n;
    }
    if (!$clean || count($clean) > 10) {
        return new WP_Error('bad_categories', 'categories must name 1 to 10 categories.', ['status' => 400]);
    }

    // Resolve every name first; nothing is written unless all of them resolve.
    $ids = []; $missing = []; $to_create = [];
    foreach ($clean as $n) {
        $t = get_category_by_slug(sanitize_title($n));
        if (!$t) $t = get_term_by('name', $n, 'category');
        if ($t && !is_wp_error($t)) { $ids[] = (int) $t->term_id; continue; }
        if ($create) $to_create[] = $n; else $missing[] = $n;
    }
    if ($missing) {
        return new WP_Error('unknown_categories', 'The site has no category named: ' . implode(', ', $missing) . '. Nothing was changed. Send create_missing: true to add them.', ['status' => 400, 'missing' => $missing]);
    }

    $name_of = function ($post_id) {
        return array_values(array_map(function ($t) { return $t->name; }, wp_get_post_categories($post_id, ['fields' => 'all'])));
    };
    $before = [
        'categories'        => $name_of($post->ID),
        'content_sha1'      => sha1((string) $post->post_content),
        'title'             => $post->post_title,
        'post_modified'     => $post->post_modified,
        'post_modified_gmt' => $post->post_modified_gmt,
    ];
    if ($dry) {
        return rest_ensure_response([
            'success' => true, 'dry_run' => true, 'post_id' => $post->ID,
            'before' => $before['categories'], 'would_set' => $clean, 'would_create' => $to_create,
        ]);
    }

    foreach ($to_create as $n) {
        // wp_insert_term(), never wp_insert_category(): the latter is not loaded on REST requests (2026-09-04).
        $r = wp_insert_term($n, 'category');
        if (!is_wp_error($r) && !empty($r['term_id'])) $ids[] = (int) $r['term_id'];
        elseif (is_wp_error($r) && !empty($r->error_data['term_exists'])) $ids[] = (int) $r->error_data['term_exists'];
        else return new WP_Error('create_failed', 'Could not create the category ' . $n . '. Nothing was changed.', ['status' => 500]);
    }
    $ids = array_values(array_unique(array_map('intval', $ids)));

    $r = wp_set_post_terms($post->ID, $ids, 'category', false);   // terms only; the post row is not written
    if (is_wp_error($r)) return new WP_Error('set_failed', $r->get_error_message(), ['status' => 500]);

    // A hook elsewhere could still touch the row; the modified date is put back as /publish does.
    clean_post_cache($post->ID);
    $now = get_post($post->ID);
    if ($now->post_modified !== $before['post_modified'] || $now->post_modified_gmt !== $before['post_modified_gmt']) {
        global $wpdb;
        $wpdb->update($wpdb->posts, ['post_modified' => $before['post_modified'], 'post_modified_gmt' => $before['post_modified_gmt']], ['ID' => $post->ID]);
        clean_post_cache($post->ID);
        $now = get_post($post->ID);
    }
    $after = [
        'categories'    => $name_of($post->ID),
        'content_sha1'  => sha1((string) $now->post_content),
        'title'         => $now->post_title,
        'post_modified' => $now->post_modified,
    ];
    eightai_log('Categories set on post ' . $post->ID . ': ' . implode(', ', $after['categories']));
    return rest_ensure_response([
        'success'           => true,
        'post_id'           => $post->ID,
        'url'               => get_permalink($post->ID),
        'before'            => $before['categories'],
        'after'             => $after['categories'],
        'created'           => $to_create,
        'content_unchanged' => $after['content_sha1'] === $before['content_sha1'] && $after['title'] === $before['title'],
        'modified_unchanged'=> $after['post_modified'] === $before['post_modified'],
        'content_sha1'      => $after['content_sha1'],
    ]);
}

function eightai_set_modified_date(WP_REST_Request $request) {
    $slug = $request->get_param('slug');
    $iso  = $request->get_param('modified_at');
    $post = get_page_by_path($slug, OBJECT, 'post');
    if (!$post) $post = get_page_by_path($slug, OBJECT, 'page');
    if (!$post) return new WP_Error('not_found', 'Post not found.', ['status' => 404]);
    $ts = strtotime($iso);
    if (!$ts) return new WP_Error('bad_date', 'Invalid modified_at.', ['status' => 400]);
    $modified     = gmdate('Y-m-d H:i:s', $ts);
    $modified_gmt = get_gmt_from_date($modified);
    global $wpdb;
    $wpdb->update(
        $wpdb->posts,
        ['post_modified' => $modified, 'post_modified_gmt' => $modified_gmt],
        ['ID' => $post->ID]
    );
    clean_post_cache($post->ID);
    return rest_ensure_response([
        'success'       => true,
        'post_id'       => $post->ID,
        'slug'          => $slug,
        'post_modified' => $modified,
    ]);
}

// ============================================================
//  AUTHENTICATION
// ============================================================

function eightai_auth(WP_REST_Request $request) {
    $api_key = get_option('eightai_api_key');

    // Try multiple ways to get the Authorization header
    // (Apache sometimes strips it — these are fallbacks)
    $auth_header = $request->get_header('Authorization');
    if (empty($auth_header) && !empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $auth_header = $_SERVER['HTTP_AUTHORIZATION'];
    }
    if (empty($auth_header) && !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $auth_header = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    if (empty($auth_header) && function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        if (!empty($headers['Authorization'])) {
            $auth_header = $headers['Authorization'];
        }
    }

    if (empty($auth_header) || empty($api_key)) {
        return new WP_Error('unauthorized', 'Missing Authorization header.', ['status' => 401]);
    }

    // Expect: Bearer <api_key>
    if (strpos($auth_header, 'Bearer ') !== 0) {
        return new WP_Error('unauthorized', 'Invalid Authorization format. Use: Bearer <api_key>', ['status' => 401]);
    }

    $provided = substr($auth_header, 7);

    if (!hash_equals($api_key, $provided)) {
        eightai_log('Unauthorized access attempt.');
        return new WP_Error('forbidden', 'Invalid API key.', ['status' => 403]);
    }

    return true;
}

// ============================================================
//  ENDPOINT: PING
// ============================================================

function eightai_ping() {
    return rest_ensure_response([
        'success' => true,
        'site'    => get_bloginfo('name'),
        'url'     => get_home_url(),
        'version' => EIGHTAI_VERSION,
        'wp'      => get_bloginfo('version'),
        // 1.10.2: the PHP version, so a security release can be checked across sites.
        'php'     => PHP_VERSION,
        'time'    => current_time('mysql'),
    ]);
}

// ============================================================
//  ENDPOINT: PUBLISH / UPDATE POST
// ============================================================

function eightai_publish_args() {
    return [
        'title'            => ['required' => true,  'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
        'slug'             => ['required' => true,  'type' => 'string', 'sanitize_callback' => 'sanitize_title'],
        'content_html'     => ['required' => false, 'type' => 'string'],
        'content_markdown' => ['required' => false, 'type' => 'string'],
        'meta_description' => ['required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
        // 1.6.0 (2026-10-06): the short title Google shows in results (the <title>
        // tag), separate from the article's H1. Written to whichever SEO plugin the
        // site runs; with none, the plugin prints it as the document title itself.
        // Optional: an empty or missing value changes nothing, so older callers and
        // older articles keep exactly the title they have.
        'seo_title'        => ['required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
        // 1.7.0 (2026-10-07): the site's audio host, { url, ink, paper, accent, radius }.
        // No 'type' on purpose: a caller that sends it in an unexpected shape must not
        // turn a publish into a 400. eightai_audio_host_save() validates it instead.
        'audio_host'       => ['required' => false],
        'focus_keyword'    => ['required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
        'hero_image_url'   => ['required' => false, 'type' => 'string', 'sanitize_callback' => 'esc_url_raw'],
        'hero_image_alt'   => ['required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
        'categories'       => ['required' => false, 'type' => 'array'],
        'tags'             => ['required' => false, 'type' => 'array'],
        'author_id'        => ['required' => false, 'type' => 'integer'],
        'status'           => ['required' => false, 'type' => 'string', 'enum' => ['publish', 'draft', 'pending', 'future'], 'default' => 'publish'],
        'scheduled_at'     => ['required' => false, 'type' => 'string'],
        'article_type'     => ['required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
        'seo_score'        => ['required' => false, 'type' => 'integer'],
        'word_count'       => ['required' => false, 'type' => 'integer'],
        // ISO timestamp. On UPDATE: force post_modified to this value (used to
        // pin "Last updated" back to the original publish time after a content
        // backfill that would otherwise bump every article to today).
        'set_modified_at'  => ['required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
        // 'post' (default — blog article) or 'page' (evergreen service-area
        // landing page generated by the GEO tier — no date, no blog feed).
        'post_type'        => ['required' => false, 'type' => 'string', 'enum' => ['post', 'page'], 'default' => 'post'],
        'noindex'          => ['required' => false, 'type' => 'boolean', 'default' => false],
        // Raw CSS to inject in <head> on this post only. Bypasses the
        // Customizer Additional CSS field (which is stripped by some
        // optimization plugins) and the body wp_kses_post() pipeline (which
        // strips <style> tags). Used to patch theme-specific layout bugs
        // (e.g. unbounded H1 widths in third-party themes) per-customer
        // without requiring child-theme or theme-file edits.
        'head_css'         => ['required' => false, 'type' => 'string'],
        // JSON-LD schemas to inject at <head> render-time on this specific
        // post. Bypasses wp_kses_post() (which strips <script> from body
        // content). Stored as post_meta and emitted from a wp_head hook.
        // Accepts either an array of pre-serialized JSON strings, or an
        // array of objects (which we json_encode). Common types:
        // Service, FAQPage, HowTo, Product, Review, VideoObject.
        // These are ADDED to whatever schema graph the site's SEO plugin
        // (Yoast, Rank Math, etc.) already emits — NOT a replacement.
        'schemas'          => ['required' => false, 'type' => 'array'],
    ];
}

function eightai_publish_post(WP_REST_Request $request) {
    $params = $request->get_params();

    $title   = $params['title'];
    $slug    = $params['slug'];
    $status  = $params['status'] ?? (get_option('eightai_auto_publish') ? 'publish' : 'draft');
    $content = '';

    // Handle content — prefer HTML, fallback to markdown
    if (!empty($params['content_html'])) {
        $content = wp_kses_post($params['content_html']);
        // Remove first H1 if it matches the title (avoid duplicate title)
        $content = preg_replace('/<h1[^>]*>.*?<\/h1>/is', '', $content, 1);
    } elseif (!empty($params['content_markdown'])) {
        $content = eightai_markdown_to_html($params['content_markdown']);
    } else {
        return new WP_Error('missing_content', 'Either content_html or content_markdown is required.', ['status' => 400]);
    }

    // Author
    $author_id = !empty($params['author_id'])
        ? intval($params['author_id'])
        : intval(get_option('eightai_default_author', 1));

    // Categories
    $cat_ids = [];
    if (!empty($params['categories']) && is_array($params['categories'])) {
        foreach ($params['categories'] as $cat_name) {
            $cat = get_category_by_slug(sanitize_title($cat_name));
            if ($cat) {
                $cat_ids[] = $cat->term_id;
            } else {
                // wp_insert_category() lives in wp-admin/includes/taxonomy.php, which is
                // NOT loaded on REST requests: the first article that named a category
                // the site did not have yet took the whole request down with a fatal
                // (2026-09-04, "Call to undefined function wp_insert_category"). wp_insert_term()
                // is core and always loaded.
                $new_cat = wp_insert_term(sanitize_text_field($cat_name), 'category');
                if (!is_wp_error($new_cat) && !empty($new_cat['term_id'])) {
                    $cat_ids[] = intval($new_cat['term_id']);
                } elseif (is_wp_error($new_cat) && !empty($new_cat->error_data['term_exists'])) {
                    $cat_ids[] = intval($new_cat->error_data['term_exists']);
                }
            }
        }
    }
    // 1.8.0 (2026-10-09): an UPDATE that names no categories keeps the ones the post has.
    // It used to fall through to the default category, so every republish (audio, image,
    // link refresh) reset a categorised post to "Uncategorized". New posts still get the default.
    $keep_categories = empty($cat_ids) && !empty($slug)
        && ($found = get_page_by_path($slug, OBJECT, (!empty($params['post_type']) && $params['post_type'] === 'page') ? 'page' : 'post'))
        && $found->post_type === 'post';
    if (empty($cat_ids) && !$keep_categories) {
        $cat_ids = [intval(get_option('eightai_default_category', 1))];
    }

    // Tags
    $tag_names = [];
    if (!empty($params['tags']) && is_array($params['tags'])) {
        $tag_names = array_map('sanitize_text_field', $params['tags']);
    }

    // Scheduled
    $post_date = '';
    if ($status === 'future' && !empty($params['scheduled_at'])) {
        $post_date = gmdate('Y-m-d H:i:s', strtotime($params['scheduled_at']));
    }

    // Resolve target post_type. 'post' (default) = blog article. 'page' =
    // evergreen GEO landing page that should not appear in the blog feed.
    $post_type = (!empty($params['post_type']) && in_array($params['post_type'], ['post', 'page'], true))
        ? $params['post_type'] : 'post';

    // Check if post with this slug already exists → update
    $existing = get_page_by_path($slug, OBJECT, $post_type);

    $post_data = [
        'post_title'   => $title,
        'post_name'    => $slug,
        'post_content' => $content,
        'post_status'  => $status,
        'post_author'  => $author_id,
        'post_type'    => $post_type,
        'tags_input'   => $tag_names,
    ];
    // Categories only apply to posts; pages don't take them. Left out of an update that
    // named none, so wp_update_post leaves the post's categories as they are.
    if ($post_type === 'post' && !empty($cat_ids)) {
        $post_data['post_category'] = $cat_ids;
    }

    if ($post_date) {
        $post_data['post_date']     = $post_date;
        $post_data['post_date_gmt'] = get_gmt_from_date($post_date);
    }

    // Preserve original post_modified across UPDATEs. Without this every
    // republish (audio backfill, link refresh, image swap, …) bumps the
    // modified date to now and themes show "Last updated: today" on every
    // article in the listing. We capture the pre-update value here and
    // restore it via direct SQL after wp_update_post (which does not honor
    // post_modified in $post_data).
    $original_modified     = null;
    $original_modified_gmt = null;
    if ($existing) {
        $original_modified     = $existing->post_modified;
        $original_modified_gmt = $existing->post_modified_gmt;
        $post_data['ID'] = $existing->ID;
        $post_id = wp_update_post($post_data, true);
        $action  = 'updated';
    } else {
        $post_id = wp_insert_post($post_data, true);
        $action  = 'created';
    }

    if (is_wp_error($post_id)) {
        return new WP_Error('publish_failed', $post_id->get_error_message(), ['status' => 500]);
    }

    // post_modified handling. Priority:
    //   1. Caller passed `set_modified_at` → force to that value (used by the
    //      one-shot retroactive fix that normalizes dates after a backfill).
    //   2. Otherwise on UPDATE → restore the pre-update value (preserve).
    //   3. On INSERT with neither → leave WP's default (now).
    global $wpdb;
    $target_modified     = null;
    $target_modified_gmt = null;
    if (!empty($params['set_modified_at'])) {
        $ts = strtotime($params['set_modified_at']);
        if ($ts) {
            $target_modified     = gmdate('Y-m-d H:i:s', $ts);
            $target_modified_gmt = get_gmt_from_date($target_modified);
        }
    } elseif ($action === 'updated' && $original_modified) {
        $target_modified     = $original_modified;
        $target_modified_gmt = $original_modified_gmt;
    }
    if ($target_modified) {
        $wpdb->update(
            $wpdb->posts,
            ['post_modified' => $target_modified, 'post_modified_gmt' => $target_modified_gmt],
            ['ID' => $post_id]
        );
        clean_post_cache($post_id);
    }

    // Featured image
    if (!empty($params['hero_image_url'])) {
        $image_id = eightai_upload_image(
            $params['hero_image_url'],
            $post_id,
            $params['hero_image_alt'] ?? $title
        );
        if ($image_id && !is_wp_error($image_id)) {
            set_post_thumbnail($post_id, $image_id);
            // Point the social preview at the same image. Rank Math and Yoast
            // keep their own Open Graph image meta; once one is stored, the
            // featured image no longer wins, so a hero replaced after the first
            // publish left the OLD photo as the Facebook/LinkedIn thumbnail
            // (2026-09-04, The Facial Lounge shared a stock spa photo while the
            // page showed the real branded hero).
            $src = wp_get_attachment_url($image_id);
            if ($src) {
                update_post_meta($post_id, 'rank_math_facebook_image', $src);
                update_post_meta($post_id, 'rank_math_facebook_image_id', $image_id);
                update_post_meta($post_id, 'rank_math_twitter_image', $src);
                update_post_meta($post_id, 'rank_math_twitter_image_id', $image_id);
                update_post_meta($post_id, '_yoast_wpseo_opengraph-image', $src);
                update_post_meta($post_id, '_yoast_wpseo_opengraph-image-id', $image_id);
                update_post_meta($post_id, '_yoast_wpseo_twitter-image', $src);
                update_post_meta($post_id, '_yoast_wpseo_twitter-image-id', $image_id);
            }
        }
    }

    /* Keep a page out of search when the caller asks. A thank-you page exists
       only to be counted as a conversion and has nothing to rank for, and a
       page reachable from an ad should not compete with the real one. Written
       for whichever SEO plugin the site runs, plus WordPress's own sitemap. */
    if (!empty($params['noindex'])) {
        update_post_meta($post_id, 'rank_math_robots', ['noindex', 'nofollow']);
        update_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', '1');
        update_post_meta($post_id, '_yoast_wpseo_meta-robots-nofollow', '1');
        update_post_meta($post_id, '_8ight_noindex', 1);
    } else {
        delete_post_meta($post_id, '_8ight_noindex');
    }

    // Store 8ight meta
    update_post_meta($post_id, '_8ight_article_type', $params['article_type'] ?? '');
    update_post_meta($post_id, '_8ight_seo_score', intval($params['seo_score'] ?? 0));
    update_post_meta($post_id, '_8ight_word_count', intval($params['word_count'] ?? 0));
    update_post_meta($post_id, '_8ight_focus_keyword', $params['focus_keyword'] ?? '');
    update_post_meta($post_id, '_8ight_published_at', current_time('mysql'));

    // Per-post head CSS (e.g. theme overrides). Empty string clears it.
    if (array_key_exists('head_css', $params)) {
        if (!empty($params['head_css'])) {
            update_post_meta($post_id, '_8ight_head_css', wp_strip_all_tags((string) $params['head_css']));
        } else {
            delete_post_meta($post_id, '_8ight_head_css');
        }
    }

    // Per-post JSON-LD schemas. Sanitize each entry: reject anything that
    // doesn't parse as JSON, drop entries that aren't objects, cap total size
    // at 32KB to protect page weight. Passing an empty array clears them.
    if (array_key_exists('schemas', $params)) {
        $incoming = is_array($params['schemas']) ? $params['schemas'] : [];
        $clean = [];
        $total_bytes = 0;
        foreach ($incoming as $entry) {
            $json = null;
            if (is_string($entry)) {
                $decoded = json_decode($entry, true);
                if (is_array($decoded) && isset($decoded['@type'])) $json = wp_json_encode($decoded);
            } elseif (is_array($entry) && isset($entry['@type'])) {
                $json = wp_json_encode($entry);
            }
            if ($json === null || $json === false) continue;
            $total_bytes += strlen($json);
            if ($total_bytes > 32768) break;
            $clean[] = $json;
        }
        if (!empty($clean)) {
            update_post_meta($post_id, '_8ight_extra_schemas', $clean);
        } else {
            delete_post_meta($post_id, '_8ight_extra_schemas');
        }
    }

    // Yoast SEO meta support
    if (!empty($params['meta_description'])) {
        update_post_meta($post_id, '_yoast_wpseo_metadesc', $params['meta_description']);
        update_post_meta($post_id, '_yoast_wpseo_focuskw', $params['focus_keyword'] ?? '');
    }

    // RankMath support
    if (!empty($params['meta_description'])) {
        update_post_meta($post_id, 'rank_math_description', $params['meta_description']);
        update_post_meta($post_id, 'rank_math_focus_keyword', $params['focus_keyword'] ?? '');
    }

    // SEO title (1.6.0). Only when the caller sends one: an empty value never
    // clears a title the site owner wrote in their SEO plugin.
    $seo_title_written = eightai_store_seo_title($post_id, $params['seo_title'] ?? '');

    // Audio host (1.7.0). Site-wide, not per post. Same idiom as the SEO title: a
    // missing or empty value never clears a host already set.
    $audio_host_saved = null;
    if (!empty($params['audio_host'])) {
        $audio_host_saved = eightai_audio_host_save($params['audio_host']);
    }

    // Flush the SEO plugin's sitemap cache so the new post appears immediately.
    // Fleet audit 2026-08-23: Rank Math's internal sitemap cache went stale on
    // multiple sites (57 published posts, 6 in the sitemap) because nothing
    // invalidated it after our inserts.
    eightai_flush_sitemap_cache();
    // The words and the picture are on the server; make sure a visitor is not
    // still being handed yesterday's cached copy of them.
    eightai_purge_page_cache();

    eightai_log("Post {$action}: [{$slug}] ID:{$post_id}");

    return rest_ensure_response([
        'success'    => true,
        'action'     => $action,
        'post_id'    => $post_id,
        'slug'       => $slug,
        'url'        => get_permalink($post_id),
        'status'     => $status,
        'published_at' => current_time('mysql'),
        // 1.6.0: what was stored as the SEO title (null when none was sent), so
        // the platform can verify it landed instead of trusting a 200.
        'seo_title'  => $seo_title_written,
        // 1.7.0: the audio host now stored for the site (null when none was sent or it was invalid).
        'audio_host' => $audio_host_saved,
    ]);
}

/* SEO TITLE (1.6.0, 2026-10-06). The engine writes a title for search results
   (60 characters or fewer) that is shorter than the article's headline. Long
   headlines were cut off by Google, and the crawler flagged "title too long" on
   most published articles. Stored for Yoast, Rank Math and SEOPress (each reads
   only its own key, the others are inert), and in our own key for the document
   title filter below. Returns the stored value, or null when nothing was sent. */
function eightai_store_seo_title($post_id, $raw) {
    $t = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags((string) $raw)));
    if ($t === '') return null;
    // A guard, not an editor: the engine already keeps it short.
    if (function_exists('mb_substr')) $t = mb_substr($t, 0, 120); else $t = substr($t, 0, 120);
    update_post_meta($post_id, '_8ight_seo_title', $t);
    update_post_meta($post_id, '_yoast_wpseo_title', $t);
    update_post_meta($post_id, 'rank_math_title', $t);
    update_post_meta($post_id, '_seopress_titles_title', $t);
    return $t;
}

// Is an SEO plugin in charge of the <title> tag? Then it reads its own key
// (written above) and we stay out of its way.
function eightai_seo_plugin_owns_title() {
    if (defined('WPSEO_VERSION') || defined('RANK_MATH_VERSION') || defined('SEOPRESS_VERSION')) return true;
    if (defined('AIOSEO_VERSION') || defined('THE_SEO_FRAMEWORK_VERSION')) return true;
    return false;
}

// No SEO plugin: print our SEO title as the document title on that one post.
// Late priority so a theme's own filter does not undo it.
add_filter('pre_get_document_title', function ($title) {
    if (is_admin() || !is_singular() || eightai_seo_plugin_owns_title()) return $title;
    $id = get_queried_object_id();
    if (!$id) return $title;
    $seo = (string) get_post_meta($id, '_8ight_seo_title', true);
    return $seo !== '' ? $seo : $title;
}, 99);

// ============================================================
//  AUDIO HOST (1.7.0, 2026-10-07)
//  The "Listen to article" block used to open with a headphones emoji. WordPress
//  turns it into a Twemoji picture, and a theme without WP's emoji CSS paints it
//  ~100px tall over the label (Still & Strong). The founder approved a per-client
//  illustrated host instead. Published articles are never edited, so the swap
//  happens while the page prints: post_content keeps the emoji, the reader sees
//  the host. A site with no host set gets the same block without the emoji.
//  The stored <audio> tag is kept byte for byte, and the block keeps its own
//  marker (data-8ight or, on agency sites, data-sb); nothing printed here names
//  the platform, so white-label sites stay neutral.
//  1.7.1: the block sits in the article's 728px reading column. Older articles put it
//  after the column, where an inline max-width:100% let it run the full page width
//  (1140px on Oakville and Etobicoke, 1440px on Door Repair GTA).
// ============================================================

/** The host this site renders, or null. Stored by /publish or /fix-settings. */
function eightai_audio_host_option() {
    $h = get_option('eightai_audio_host');
    if (!is_array($h) || empty($h['url']) || !preg_match('~^https://~i', (string) $h['url'])) return null;
    return eightai_audio_host_clean($h);
}

function eightai_audio_host_clean(array $h) {
    $hex = function ($v, $d) { return preg_match('/^#[0-9a-f]{6}$/i', (string) $v) ? strtolower($v) : $d; };
    return [
        'url'    => esc_url_raw((string) $h['url'], ['https']),
        'ink'    => $hex($h['ink'] ?? '', '#1f2937'),
        'paper'  => $hex($h['paper'] ?? '', '#ffffff'),
        'accent' => $hex($h['accent'] ?? '', '#374151'),
        'radius' => preg_match('/^\d{1,2}px$/', (string) ($h['radius'] ?? '')) ? (string) $h['radius'] : '8px',
    ];
}

/** Validate and store a host. Returns what was stored, or null when the input is unusable (nothing changes). */
function eightai_audio_host_save($raw) {
    if (is_string($raw)) { $d = json_decode($raw, true); $raw = is_array($d) ? $d : ['url' => $raw]; }
    if (is_object($raw)) $raw = (array) $raw;
    if (!is_array($raw) || empty($raw['url'])) return null;
    $url = esc_url_raw(trim((string) $raw['url']), ['https']);
    if ($url === '' || !preg_match('~^https://~i', $url)) return null;
    $clean = eightai_audio_host_clean(array_merge($raw, ['url' => $url]));
    update_option('eightai_audio_host', $clean, true);
    return $clean;
}

// a toward b by t, both #rrggbb
function eightai_audio_mix($a, $b, $t) {
    $o = '#';
    foreach ([1, 3, 5] as $i) {
        $x = hexdec(substr($a, $i, 2)); $y = hexdec(substr($b, $i, 2));
        $o .= str_pad(dechex((int) round($x + ($y - $x) * $t)), 2, '0', STR_PAD_LEFT);
    }
    return $o;
}

// The headphones emoji in any form a stored body or a cache can hold: the character
// (with or without the emoji variation selector), its HTML entities, or a Twemoji <img>.
if (!defined('EIGHTAI_AUDIO_EMOJI_RE')) define('EIGHTAI_AUDIO_EMOJI_RE', '~\x{1F3A7}\x{FE0F}?|&#x0*1f3a7;|&#0*127911;~iu');

add_filter('the_content', 'eightai_audio_host_render', 20);   // after wpautop (10)
function eightai_audio_host_render($content) {
    if (!is_string($content) || strpos($content, '="audio"') === false) return $content;
    $host = eightai_audio_host_option();
    $out = preg_replace_callback(
        '~<p\b([^>]*\bdata-(8ight|sb)=["\']audio["\'][^>]*)>(.*?)</p>~is',
        function ($m) use ($host) {
            $inner = $m[3];
            $twemoji = '~<img\b[^>]*(?:class=["\'][^"\']*\bemoji\b|1f3a7\.(?:svg|png))[^>]*>~i';
            // Only the old block carries the emoji. A block without it is already the new
            // design (the engine writes the host itself from 2026-10-07): leave it as stored.
            $has = preg_match(EIGHTAI_AUDIO_EMOJI_RE, $inner) || preg_match($twemoji, $inner);
            if (!$has) return $m[0];
            if (!preg_match('~<audio\b[^>]*>.*?</audio>~is', $inner, $a)) return $m[0];
            $label = '';
            if (preg_match('~<span\b[^>]*>(.*?)</span>~is', $inner, $s)) {
                $label = preg_replace($twemoji, '', $s[1]);
                $label = html_entity_decode(wp_strip_all_tags($label), ENT_QUOTES, 'UTF-8');
                $label = trim((string) preg_replace(EIGHTAI_AUDIO_EMOJI_RE, '', $label));
            }
            if ($label === '') $label = 'Listen to article';
            $audio = $a[0];   // exactly as stored
            $attr  = 'data-' . $m[2] . '="audio"';
            if (!$host) {
                return '<p ' . $attr . ' class="audio-host-block audio-host-plain" style="margin:28px auto;max-width:728px;padding:10px 14px;border:1px solid #e5e7eb;background:#fafafa;border-radius:10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap;box-sizing:border-box">'
                    . '<span style="font-size:11px;font-weight:600;color:#6b7280;text-transform:uppercase;letter-spacing:0.6px;white-space:nowrap">' . esc_html($label) . '</span>' . $audio . '</p>';
            }
            $box  = eightai_audio_mix($host['paper'], $host['accent'], 0.05);
            $line = eightai_audio_mix($host['paper'], $host['accent'], 0.22);
            return '<p ' . $attr . ' class="audio-host-block" style="margin:28px auto;max-width:728px;padding:12px 16px 12px 12px;border:1px solid ' . $line . ';background:' . $box . ';border-radius:' . $host['radius'] . ';display:flex;align-items:center;gap:14px;flex-wrap:wrap;box-sizing:border-box">'
                . '<img src="' . esc_url($host['url']) . '" alt="" width="56" height="56" loading="lazy" decoding="async" style="width:56px;height:56px;border-radius:50%;border:2px solid ' . $host['accent'] . ';flex:0 0 56px;margin:0;padding:0;object-fit:cover;display:block;max-width:none">'
                . '<span style="color:' . $host['ink'] . ';font-size:14px;font-weight:700;line-height:1.2">' . esc_html($label) . '</span>'
                . $audio . '</p>';
        },
        $content
    );
    return is_string($out) ? $out : $content;   // a regex failure never blanks an article
}

// Lay the player out and tint the browser's own audio bar (Chrome, Edge, Safari).
add_action('wp_head', function () {
    if (!is_singular()) return;
    $host = eightai_audio_host_option();
    $panel = '#f1f3f4';
    // 1.7.2: tint only on a light box. The browser draws its play button and timeline in
    // black, so on a dark brand (Easy Keys, Eastgate) a dark panel hid the controls.
    if ($host) {
        $p = $host['paper'];
        $light = (0.299 * hexdec(substr($p, 1, 2)) + 0.587 * hexdec(substr($p, 3, 2)) + 0.114 * hexdec(substr($p, 5, 2))) > 150;
        if ($light) $panel = eightai_audio_mix($host['paper'], $host['accent'], 0.10);
    }
    echo "\n<style id=\"audio-host-css\">"
        . ".audio-host-block audio{height:40px;flex:1 1 240px;min-width:0;max-width:100%;margin:0}"
        . ".audio-host-block audio::-webkit-media-controls-panel{background-color:" . $panel . "}"
        . ".audio-host-block>br{display:none}"
        . "@media (max-width:520px){.audio-host-block audio{flex-basis:100%}}</style>\n";
}, 99);

// ============================================================
//  ENDPOINT: GET POST
// ============================================================

function eightai_get_post(WP_REST_Request $request) {
    $slug = $request->get_param('slug');
    $post = get_page_by_path($slug, OBJECT, 'post');

    if (!$post) {
        return new WP_Error('not_found', 'Post not found.', ['status' => 404]);
    }

    return rest_ensure_response([
        'success'       => true,
        'post_id'       => $post->ID,
        'title'         => $post->post_title,
        'slug'          => $post->post_name,
        'status'        => $post->post_status,
        'url'           => get_permalink($post->ID),
        'published_at'  => $post->post_date,
        'seo_score'     => get_post_meta($post->ID, '_8ight_seo_score', true),
        'word_count'    => get_post_meta($post->ID, '_8ight_word_count', true),
        'focus_keyword' => get_post_meta($post->ID, '_8ight_focus_keyword', true),
    ]);
}

// ============================================================
//  ENDPOINT: DELETE POST
// ============================================================

function eightai_delete_post(WP_REST_Request $request) {
    $slug = $request->get_param('slug');
    $post = get_page_by_path($slug, OBJECT, 'post');

    if (!$post) {
        return new WP_Error('not_found', 'Post not found.', ['status' => 404]);
    }

    $result = wp_trash_post($post->ID);

    if (!$result) {
        return new WP_Error('delete_failed', 'Could not delete post.', ['status' => 500]);
    }

    eightai_log("Post deleted: [{$slug}]");

    return rest_ensure_response([
        'success' => true,
        'post_id' => $post->ID,
        'slug'    => $slug,
        'message' => 'Post moved to trash.',
    ]);
}

// ============================================================
//  ENDPOINT: LIST POSTS
// ============================================================

function eightai_list_posts(WP_REST_Request $request) {
    $per_page = intval($request->get_param('per_page') ?? 20);
    $page     = intval($request->get_param('page') ?? 1);
    $status   = $request->get_param('status') ?? 'publish';

    $query = new WP_Query([
        'post_type'      => 'post',
        'post_status'    => $status,
        'posts_per_page' => min($per_page, 100),
        'paged'          => $page,
        'meta_query'     => [
            [
                'key'     => '_8ight_published_at',
                'compare' => 'EXISTS',
            ],
        ],
        'orderby' => 'date',
        'order'   => 'DESC',
    ]);

    $posts = [];
    foreach ($query->posts as $post) {
        $posts[] = [
            'post_id'       => $post->ID,
            'title'         => $post->post_title,
            'slug'          => $post->post_name,
            'status'        => $post->post_status,
            'url'           => get_permalink($post->ID),
            'published_at'  => $post->post_date,
            'seo_score'     => get_post_meta($post->ID, '_8ight_seo_score', true),
            'word_count'    => get_post_meta($post->ID, '_8ight_word_count', true),
            'article_type'  => get_post_meta($post->ID, '_8ight_article_type', true),
            'focus_keyword' => get_post_meta($post->ID, '_8ight_focus_keyword', true),
        ];
    }

    return rest_ensure_response([
        'success'     => true,
        'posts'       => $posts,
        'total'       => $query->found_posts,
        'total_pages' => $query->max_num_pages,
        'page'        => $page,
    ]);
}

// ============================================================
//  ENDPOINT: SITE INFO
// ============================================================

function eightai_site_info() {
    $categories = get_categories(['hide_empty' => false]);
    $cat_list   = array_map(fn($c) => ['id' => $c->term_id, 'name' => $c->name, 'slug' => $c->slug], $categories);

    $users = get_users(['role__in' => ['administrator', 'editor', 'author']]);
    $user_list = array_map(fn($u) => ['id' => $u->ID, 'name' => $u->display_name, 'email' => $u->user_email, 'role' => implode(',', $u->roles)], $users);

    $plugins_active = get_option('active_plugins', []);
    $has_yoast      = in_array('wordpress-seo/wp-seo.php', $plugins_active);
    $has_rankmath   = in_array('seo-by-rank-math/rank-math.php', $plugins_active);

    return rest_ensure_response([
        'success'       => true,
        'site_name'     => get_bloginfo('name'),
        'site_url'      => get_home_url(),
        'wp_version'    => get_bloginfo('version'),
        'plugin_version'=> EIGHTAI_VERSION,
        'auto_publish'  => (bool) get_option('eightai_auto_publish'),
        'default_author'=> intval(get_option('eightai_default_author')),
        'categories'    => $cat_list,
        'users'         => $user_list,
        'seo_plugin'    => $has_yoast ? 'yoast' : ($has_rankmath ? 'rankmath' : 'none'),
        'permalink_structure' => get_option('permalink_structure'),
    ]);
}

// ============================================================
//  HELPERS
// ============================================================

function eightai_upload_image($url, $post_id, $alt_text = '') {
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $tmp = download_url($url);
    if (is_wp_error($tmp)) return $tmp;

    $file_array = [
        'name'     => basename(wp_parse_url($url, PHP_URL_PATH)),
        'tmp_name' => $tmp,
    ];

    $id = media_handle_sideload($file_array, $post_id, $alt_text);

    if (is_wp_error($id)) {
        wp_delete_file($tmp);
        return $id;
    }

    if ($alt_text) {
        update_post_meta($id, '_wp_attachment_image_alt', $alt_text);
    }

    return $id;
}

function eightai_markdown_to_html($markdown) {
    // Basic markdown → HTML conversion
    $html = $markdown;
    // Headers
    $html = preg_replace('/^### (.+)$/m', '<h3>$1</h3>', $html);
    $html = preg_replace('/^## (.+)$/m', '<h2>$1</h2>', $html);
    $html = preg_replace('/^# (.+)$/m', '<h1>$1</h1>', $html);
    // Bold / italic
    $html = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $html);
    $html = preg_replace('/\*(.+?)\*/s', '<em>$1</em>', $html);
    // Links
    $html = preg_replace('/\[(.+?)\]\((.+?)\)/', '<a href="$2">$1</a>', $html);
    // Lists
    $html = preg_replace('/^\- (.+)$/m', '<li>$1</li>', $html);
    $html = preg_replace('/(<li>.*<\/li>)/s', '<ul>$1</ul>', $html);
    // Paragraphs
    $html = preg_replace('/\n\n/', '</p><p>', $html);
    $html = '<p>' . $html . '</p>';
    return $html;
}

function eightai_log($message) {
    $log = get_option('eightai_logs', []);
    array_unshift($log, [
        'time'    => current_time('mysql'),
        'message' => $message,
    ]);
    $log = array_slice($log, 0, 100); // Keep last 100
    update_option('eightai_logs', $log);
}

// ============================================================
//  ADMIN SETTINGS PAGE
// ============================================================

add_action('admin_menu', 'eightai_admin_menu');

function eightai_admin_menu() {
    $hook = add_options_page(
        'SEO Content Publisher for 8ight.ai',
        '8ight.ai',
        'manage_options',
        '8ight-ai',
        'eightai_settings_page'
    );
    add_action('admin_enqueue_scripts', function($admin_hook) use ($hook) {
        if ($admin_hook !== $hook) return;

        /* The page wears the 8ight.ai look of 2026-10 (v13): near-black, one calm column, neutral greys,
           hairlines, a white primary button, lime only for the status light. No violet, no serif italic,
           no web fonts on a customer's admin (Inter where installed). WP's own admin chrome is untouched:
           every rule is scoped to #eightai-wrap. */
        wp_register_style('eightai-admin', false);
        wp_enqueue_style('eightai-admin');
        wp_add_inline_style('eightai-admin', '
            #eightai-wrap{--bg:#0b0b0c;--panel:#141416;--text:#ededed;--dim:#a1a1a6;--mute:#6e6e73;--line:rgba(255,255,255,.09);--line2:rgba(255,255,255,.16);--lime:#d8ff4f;
              max-width:860px;margin:20px 20px 40px 0;font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;font-weight:400;color:var(--text);
              background:var(--bg);border:1px solid var(--line);border-radius:12px;padding:36px 40px 28px;box-sizing:border-box;-webkit-font-smoothing:antialiased;position:relative;overflow:hidden}
            #eightai-wrap::before{content:"";position:absolute;left:40px;right:40px;top:0;height:1px;background:linear-gradient(90deg,transparent,var(--lime),transparent);opacity:.55}
            #eightai-wrap *{box-sizing:border-box}
            #eightai-wrap h1,#eightai-wrap h2,#eightai-wrap p,#eightai-wrap label,#eightai-wrap b{color:var(--text)}
            .e8-top{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:36px}
            .e8-chip{display:inline-block;line-height:0}
            .e8-chip img{height:40px;width:auto;display:block;border-radius:8px}
            .e8-status{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
            .e8-pill{display:inline-flex;align-items:center;gap:8px;border:1px solid var(--line2);background:transparent;border-radius:999px;padding:6px 12px;font-size:12px;font-weight:500;color:var(--dim)}
            .e8-pill i{width:7px;height:7px;border-radius:50%;background:var(--lime);box-shadow:0 0 8px rgba(216,255,79,.6);display:inline-block}
            .e8-pill.wait i{background:#f5a524;box-shadow:none}
            .e8-pill.mono{font-variant-numeric:tabular-nums}
            .e8-h1{font-size:30px;font-weight:500;letter-spacing:-.025em;line-height:1.12;margin:0 0 10px;padding:0}
            .e8-h1 em{font-style:normal;color:var(--dim)}
            .e8-lede{margin:0 0 32px;color:var(--dim)!important;font-size:14.5px;line-height:1.6;max-width:62ch}
            .e8-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));border-top:1px solid var(--line);border-bottom:1px solid var(--line);margin-bottom:12px}
            .e8-stat{padding:18px 16px 18px 0;min-width:0}
            .e8-stat+.e8-stat{padding-left:16px;border-left:1px solid var(--line)}
            .e8-stat b{display:block;font-size:24px;font-weight:500;letter-spacing:-.02em;line-height:1;font-variant-numeric:tabular-nums}
            .e8-stat span{display:block;font-size:12px;color:var(--mute);margin-top:8px}
            .e8-row{display:grid;grid-template-columns:56px minmax(0,1fr);border-top:1px solid var(--line);padding:28px 0}
            .e8-row:last-of-type{border-bottom:1px solid var(--line)}
            .e8-n{font-size:12px;color:var(--mute);padding-top:5px;font-variant-numeric:tabular-nums}
            .e8-row h2{font-size:17px;font-weight:500;letter-spacing:-.01em;margin:0 0 6px;padding:0;grid-column:2}
            .e8-row p.sub{margin:0 0 16px;color:var(--dim)!important;font-size:13.5px;line-height:1.55;grid-column:2}
            .e8-body{grid-column:2;min-width:0}
            .e8-frame{background:var(--panel);border:1px solid var(--line);border-radius:10px;padding:14px 16px}
            .e8-key{display:flex;align-items:center;gap:12px;min-width:0}
            .e8-key code{flex:1;min-width:0;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12.5px;overflow-wrap:anywhere;background:none;padding:0;color:var(--text)}
            #eightai-wrap .e8-btn{font:inherit;font-weight:500;font-size:13px;line-height:1.2;border:1px solid var(--line2);border-radius:999px;padding:9px 18px;cursor:pointer;background:transparent;color:var(--text);box-shadow:none;transition:background-color .2s ease,border-color .2s ease,transform .16s ease-out}
            #eightai-wrap .e8-btn:hover{border-color:rgba(255,255,255,.4)}
            #eightai-wrap .e8-btn:active{transform:scale(.97)}
            #eightai-wrap .e8-btn:focus-visible{outline:2px solid var(--lime);outline-offset:2px}
            #eightai-wrap .e8-btn.go{background:#fff;border-color:#fff;color:#0b0b0c}
            #eightai-wrap .e8-btn.go:hover{background:#e6e6e6}
            #eightai-wrap .e8-btn.quiet{color:var(--dim)}
            .e8-meta{font-size:12px;color:var(--mute);margin-top:10px;overflow-wrap:anywhere}
            .e8-meta b{color:var(--dim);font-weight:500}
            .e8-note{margin:12px 0;font-size:12.5px;color:var(--mute)!important}
            .e8-fields{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:16px 18px}
            .e8-field{min-width:0}
            .e8-field label{display:block;font-size:12.5px;font-weight:500;margin-bottom:8px;color:var(--dim)!important}
            #eightai-wrap .e8-field select{width:100%;max-width:none;font:inherit;font-size:13.5px;padding:9px 12px;border:1px solid var(--line2);border-radius:8px;background:var(--panel);color:var(--text);box-shadow:none;min-height:0;line-height:1.4}
            #eightai-wrap .e8-field select:focus{border-color:rgba(255,255,255,.4);outline:none;box-shadow:none}
            .e8-toggle{grid-column:1/-1;display:flex;align-items:flex-start;gap:12px;padding:14px 16px;border:1px solid var(--line);border-radius:10px;background:var(--panel);margin:0;cursor:pointer}
            #eightai-wrap .e8-toggle input{margin:2px 0 0;width:16px;height:16px;accent-color:var(--lime)}
            .e8-toggle b{display:block;font-size:13.5px;font-weight:500}
            .e8-toggle span span{display:block;font-size:12.5px;color:var(--dim);margin-top:3px;font-weight:400}
            .e8-actions{grid-column:1/-1;display:flex;gap:10px;align-items:center;margin-top:4px}
            .e8-facts{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));border:1px solid var(--line);border-radius:10px;background:var(--panel);overflow:hidden}
            .e8-fact{padding:14px 16px;min-width:0}
            .e8-fact+.e8-fact{border-left:1px solid var(--line)}
            .e8-fact span{display:block;font-size:12px;color:var(--mute);margin-bottom:6px}
            .e8-fact b{font-size:13.5px;font-weight:500;overflow-wrap:anywhere}
            .e8-fact b.empty{color:var(--mute)!important;font-weight:400}
            .e8-log{border:1px solid var(--line);border-radius:10px;background:var(--panel);overflow:hidden}
            .e8-log>div{display:grid;grid-template-columns:150px minmax(0,1fr);gap:16px;padding:11px 16px;border-top:1px solid var(--line);font-size:13px;line-height:1.5}
            .e8-log>div:first-child{border-top:0}
            .e8-log time{color:var(--mute);font-size:12px;font-variant-numeric:tabular-nums;padding-top:1px}
            .e8-log span{min-width:0;overflow-wrap:anywhere;color:var(--text)}
            .e8-log details{margin-top:6px}
            .e8-log summary{cursor:pointer;color:var(--dim);font-size:12px;list-style:none}
            .e8-log summary::-webkit-details-marker{display:none}
            .e8-log summary::before{content:"+ ";color:var(--mute)}
            .e8-log details[open] summary::before{content:"\2212  "}
            .e8-log pre{margin:8px 0 0;padding:10px 12px;max-height:220px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;background:var(--bg);border:1px solid var(--line);border-radius:8px;color:var(--dim);font-size:11.5px;line-height:1.5;font-family:ui-monospace,SFMono-Regular,Menlo,monospace}
            .e8-empty{padding:14px 16px;color:var(--mute);font-size:13px}
            .e8-steps{margin:0;padding:0;list-style:none;counter-reset:s}
            .e8-steps li{position:relative;padding:10px 0 10px 40px;font-size:13.5px;border-top:1px solid var(--line);counter-increment:s;margin:0;color:var(--text)}
            .e8-steps li:first-child{border-top:0}
            .e8-steps li:before{content:counter(s,decimal-leading-zero);position:absolute;left:0;top:11px;font-size:12px;color:var(--mute);font-variant-numeric:tabular-nums}
            .e8-steps a{color:var(--text);font-weight:500;text-decoration:underline;text-decoration-color:rgba(255,255,255,.35);text-underline-offset:3px}
            .e8-steps a:hover{text-decoration-color:var(--text)}
            .e8-foot{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-top:24px;font-size:12px;color:var(--mute)}
            .e8-foot a{color:var(--dim);text-decoration:none}
            .e8-foot a:hover{color:var(--text)}
            @media (max-width:782px){#eightai-wrap{padding:26px 18px 22px;margin:12px 10px 32px 0;border-radius:10px}#eightai-wrap::before{left:18px;right:18px}.e8-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.e8-stat:nth-child(3){padding-left:0;border-left:0}.e8-stat:nth-child(n+3){border-top:1px solid var(--line)}.e8-row{grid-template-columns:minmax(0,1fr)}.e8-row h2,.e8-row p.sub,.e8-body{grid-column:1}.e8-n{display:none}.e8-fields,.e8-facts{grid-template-columns:minmax(0,1fr)}.e8-fact+.e8-fact{border-left:0;border-top:1px solid var(--line)}.e8-log>div{grid-template-columns:minmax(0,1fr);gap:4px}}
        ');

        wp_register_script('eightai-admin', false, array(), EIGHTAI_VERSION, true);
        wp_enqueue_script('eightai-admin');
        wp_add_inline_script('eightai-admin', '
            document.addEventListener("click", function (e) {
                var b = e.target.closest && e.target.closest("[data-e8-copy]");
                if (!b) return;
                var el = document.getElementById(b.getAttribute("data-e8-copy"));
                if (!el || !navigator.clipboard) return;
                navigator.clipboard.writeText(el.textContent.trim()).then(function () {
                    var was = b.textContent; b.textContent = "Copied";
                    setTimeout(function () { b.textContent = was; }, 1800);
                });
            });
        ');
    });
}

add_action('admin_init', 'eightai_admin_init');

function eightai_admin_init() {
    register_setting('eightai_settings', 'eightai_auto_publish', [
        'type' => 'boolean',
        'sanitize_callback' => 'rest_sanitize_boolean',
    ]);
    register_setting('eightai_settings', 'eightai_default_author', [
        'type' => 'integer',
        'sanitize_callback' => 'absint',
    ]);
    register_setting('eightai_settings', 'eightai_default_category', [
        'type' => 'integer',
        'sanitize_callback' => 'absint',
    ]);
}

/** What the platform has done on this site, for the strip at the top of the page. */
function eightai_site_figures() {
    global $wpdb;
    $count = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_status = 'publish'",
        '_8ight_published_at'
    ));
    $last = $wpdb->get_var($wpdb->prepare(
        "SELECT MAX(pm.meta_value) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_status = 'publish'",
        '_8ight_published_at'
    ));
    $inx = function_exists('eightai_indexnow_status') ? eightai_indexnow_status() : ['last' => null];
    $inx_at = (is_array($inx['last']) && !empty($inx['last']['at'])) ? $inx['last']['at'] : '';
    return ['count' => $count, 'last' => $last ? substr($last, 0, 10) : '', 'indexnow' => $inx_at ? substr($inx_at, 0, 10) : ''];
}

function eightai_short_date($ymd) {
    if (!$ymd) return '';
    $t = strtotime($ymd);
    return $t ? date_i18n('M j', $t) : $ymd;
}

/** An activity line as a sentence (1.11.2, 2026-11-01, Nadav): the raw message stays in the log and
 *  is shown only behind "Details" when it is long or machine-made. Returns [sentence, detail]. */
function eightai_log_human($m) {
    $m = trim($m);
    if (strpos($m, 'fix-settings applied: ') === 0) {
        $raw = substr($m, strlen('fix-settings applied: '));
        $j = json_decode($raw, true);
        $names = [
            'site_css_global' => 'site styles', 'article_skin' => 'article design', 'blog_index' => 'blog page layout',
            'related_style' => 'related reading style', 'preferred_source' => 'Google preferred source button',
            'seo_descriptions' => 'search descriptions', 'seo_pages' => 'search titles', 'seo_meta' => 'search titles', 'internal_links' => 'related links', 'breadcrumbs' => 'breadcrumbs', 'audio_host' => 'narration host', 'blog_public' => 'search engine visibility',
            'related_titles' => 'related titles', 'flush_sitemap' => 'sitemap', 'lead_form_auto' => 'article callback form', 'site_chat' => 'site chat',
        ];
        $parts = [];
        if (is_array($j)) {
            foreach ($j as $k => $v) {
                if ($k === 'now' || $k === 'purged') continue;
                $label = $names[$k] ?? str_replace('_', ' ', (string) $k);
                if ($k === 'site_css_global' && is_array($v) && isset($v['bytes'])) $label .= ' (' . number_format_i18n((int) $v['bytes']) . ' bytes)';
                $parts[] = $label;
            }
            if (!empty($j['purged'])) $parts[] = 'page cache cleared';
        }
        $s = $parts ? 'Settings updated: ' . implode(', ', $parts) . '.' : 'Settings checked; nothing changed.';
        $pretty = is_array($j) ? (string) wp_json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $raw;
        return [$s, $pretty];
    }
    if (strlen($m) > 160) return [substr($m, 0, 140) . '...', $m];
    return [$m, ''];
}

function eightai_settings_page() {
    $api_key     = get_option('eightai_api_key');
    $site_url    = get_home_url();
    $endpoint    = $site_url . '/wp-json/' . EIGHTAI_API_NAMESPACE . '/ping';
    $logs        = get_option('eightai_logs', []);
    $users       = get_users(['role__in' => ['administrator', 'editor', 'author']]);
    $categories  = get_categories(['hide_empty' => false]);
    $auto        = get_option('eightai_auto_publish', 1);
    $def_author  = get_option('eightai_default_author', 1);
    $def_cat     = get_option('eightai_default_category', 1);
    $connected   = (bool) get_option('eightai_connected');
    $notice      = '';

    if (isset($_POST['eightai_regenerate_key']) && check_admin_referer('eightai_regen')) {
        $new_key = eightai_generate_key();
        update_option('eightai_api_key', $new_key);
        $api_key = $new_key;
        $notice  = 'A new key was made. Paste it into your 8ight.AI dashboard; the old one no longer works.';
    }

    if (isset($_POST['eightai_save']) && check_admin_referer('eightai_save')) {
        update_option('eightai_auto_publish', isset($_POST['eightai_auto_publish']) ? 1 : 0);
        update_option('eightai_default_author', isset($_POST['eightai_default_author']) ? intval($_POST['eightai_default_author']) : 1);
        update_option('eightai_default_category', isset($_POST['eightai_default_category']) ? intval($_POST['eightai_default_category']) : 1);
        $auto       = isset($_POST['eightai_auto_publish']) ? 1 : 0;
        $def_author = isset($_POST['eightai_default_author']) ? intval($_POST['eightai_default_author']) : 1;
        $def_cat    = isset($_POST['eightai_default_category']) ? intval($_POST['eightai_default_category']) : 1;
        $notice     = 'Saved.';
    }

    $fig     = eightai_site_figures();
    $phone   = trim((string) get_option('eightai_business_phone', ''));
    $address = trim((string) get_option('eightai_business_address', ''));
    $area    = trim((string) get_option('eightai_business_service_area', ''));

    if ($notice) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($notice) . '</p></div>';
    ?>
    <div id="eightai-wrap">
      <div class="e8-top">
        <span class="e8-chip"><img src="<?php echo esc_url(EIGHTAI_PLUGIN_URL . 'assets/logo-chip.png'); ?>" alt="8ight.AI" /></span>
        <div class="e8-status">
          <?php if ($connected): ?>
            <span class="e8-pill"><i></i>Connected</span>
          <?php else: ?>
            <span class="e8-pill wait"><i></i>Waiting for the dashboard</span>
          <?php endif; ?>
          <span class="e8-pill mono">v<?php echo esc_html(EIGHTAI_VERSION); ?></span>
        </div>
      </div>

      <h1 class="e8-h1">Your site, <em>publishing itself.</em></h1>
      <p class="e8-lede">8ight.AI writes, illustrates and publishes articles straight into this WordPress site, tells the search engines the moment a page changes, and keeps your business details in every piece. Nothing here needs touching day to day.</p>

      <div class="e8-stats">
        <div class="e8-stat"><b><?php echo esc_html(number_format_i18n($fig['count'])); ?></b><span>articles published</span></div>
        <div class="e8-stat"><b><?php echo $fig['last'] ? esc_html(eightai_short_date($fig['last'])) : '&ndash;'; ?></b><span>last article</span></div>
        <div class="e8-stat"><b><?php echo $fig['indexnow'] ? esc_html(eightai_short_date($fig['indexnow'])) : '&ndash;'; ?></b><span>last IndexNow push</span></div>
        <div class="e8-stat"><b><?php echo $auto ? 'On' : 'Off'; ?></b><span>auto publish</span></div>
      </div>

      <section class="e8-row">
        <div class="e8-n">01</div>
        <h2>Connection</h2>
        <p class="sub">This key lets the 8ight.AI platform publish to this site and nowhere else. It is already in your dashboard; you only need it again if you reconnect.</p>
        <div class="e8-body">
          <div class="e8-frame">
            <div class="e8-key"><code id="apiKeyVal"><?php echo esc_html($api_key); ?></code><button type="button" class="e8-btn" data-e8-copy="apiKeyVal">Copy</button></div>
            <div class="e8-meta"><b>Endpoint</b> <?php echo esc_html($endpoint); ?></div>
          </div>
          <p class="e8-note">Keep the key private. If it ever leaks, make a new one and paste it into the dashboard; the old one stops working at once.</p>
          <form method="post">
            <?php wp_nonce_field('eightai_regen'); ?>
            <button type="submit" name="eightai_regenerate_key" class="e8-btn quiet" onclick="return confirm('Make a new key? The current one stops working and the dashboard needs the new one.');">Regenerate key</button>
          </form>
        </div>
      </section>

      <section class="e8-row">
        <div class="e8-n">02</div>
        <h2>Publishing</h2>
        <p class="sub">How new articles land on the site.</p>
        <div class="e8-body">
          <form method="post">
            <?php wp_nonce_field('eightai_save'); ?>
            <div class="e8-fields">
              <label class="e8-toggle" for="eightai_auto_publish">
                <input type="checkbox" id="eightai_auto_publish" name="eightai_auto_publish" value="1" <?php checked($auto, 1); ?> />
                <span><b>Publish articles as soon as they arrive</b><span>Off means every article waits as a draft for you to press Publish.</span></span>
              </label>
              <div class="e8-field">
                <label for="eightai_default_author">Author shown on articles</label>
                <select id="eightai_default_author" name="eightai_default_author">
                  <?php foreach($users as $u): ?>
                    <option value="<?php echo esc_attr($u->ID); ?>" <?php selected($def_author, $u->ID); ?>><?php echo esc_html($u->display_name . ' (' . implode(', ', $u->roles) . ')'); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="e8-field">
                <label for="eightai_default_category">Default category</label>
                <select id="eightai_default_category" name="eightai_default_category">
                  <?php foreach($categories as $cat): ?>
                    <option value="<?php echo esc_attr($cat->term_id); ?>" <?php selected($def_cat, $cat->term_id); ?>><?php echo esc_html($cat->name); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="e8-actions"><button type="submit" name="eightai_save" class="e8-btn go">Save</button></div>
            </div>
          </form>
        </div>
      </section>

      <section class="e8-row">
        <div class="e8-n">03</div>
        <h2>Business details</h2>
        <p class="sub">What the platform prints on every article and page. Change them in your 8ight.AI dashboard under My business and they update here.</p>
        <div class="e8-body">
          <div class="e8-facts">
            <div class="e8-fact"><span>Phone</span><?php echo $phone ? '<b>' . esc_html($phone) . '</b>' : '<b class="empty">not set yet</b>'; ?></div>
            <div class="e8-fact"><span>Address</span><?php echo $address ? '<b>' . esc_html($address) . '</b>' : '<b class="empty">not set yet</b>'; ?></div>
            <div class="e8-fact"><span>Service area</span><?php echo $area ? '<b>' . esc_html($area) . '</b>' : '<b class="empty">not set yet</b>'; ?></div>
          </div>
        </div>
      </section>

      <section class="e8-row">
        <div class="e8-n">04</div>
        <h2>Activity</h2>
        <p class="sub">The last things the platform did on this site.</p>
        <div class="e8-body">
          <div class="e8-log">
            <?php if (empty($logs)): ?>
              <div class="e8-empty">Nothing yet. The first line appears when the dashboard connects.</div>
            <?php else: foreach (array_slice($logs, 0, 12) as $log): ?>
              <?php $line = eightai_log_human((string) ($log['message'] ?? '')); ?>
              <div><time><?php echo esc_html($log['time']); ?></time><span><?php echo esc_html($line[0]); ?><?php if ($line[1] !== ''): ?><details><summary>Details</summary><pre><?php echo esc_html($line[1]); ?></pre></details><?php endif; ?></span></div>
            <?php endforeach; endif; ?>
          </div>
        </div>
      </section>

      <section class="e8-row">
        <div class="e8-n">05</div>
        <h2><?php echo $connected ? 'Reconnecting later?' : 'Not connected yet?'; ?></h2>
        <p class="sub">Three steps, about a minute.</p>
        <div class="e8-body">
          <ol class="e8-steps">
            <li>Copy the key in section 01.</li>
            <li>Open <a href="https://app.8ight.ai" target="_blank" rel="noopener">app.8ight.ai</a> and go to Settings, then WordPress.</li>
            <li>Paste the key with your site address and press Connect. The pill at the top turns green.</li>
          </ol>
        </div>
      </section>

      <div class="e8-foot">
        <span>SEO Content Publisher for 8ight.ai</span>
        <span><a href="https://8ight.ai" target="_blank" rel="noopener">8ight.ai</a> &middot; <a href="mailto:support@8ight.ai">support@8ight.ai</a></span>
      </div>
    </div>
    <?php
}

// ============================================================
//  ADMIN BAR INDICATOR
// ============================================================

add_action('admin_bar_menu', 'eightai_admin_bar', 100);

function eightai_admin_bar($wp_admin_bar) {
    if (!current_user_can('manage_options')) return;

    $connected = get_option('eightai_connected');
    $logo_url = EIGHTAI_PLUGIN_URL . 'assets/mark.png';
    $status = $connected ? '<span style="color:#22c55e;font-size:11px;margin-left:4px;">●</span>' : '<span style="color:#f59e0b;font-size:11px;margin-left:4px;">●</span>';
    $wp_admin_bar->add_node([
        'id'    => 'eightai-status',
        'title' => '<img src="' . esc_url($logo_url) . '" style="width:20px;height:20px;border-radius:4px;vertical-align:middle;margin-right:6px;margin-top:-2px;" />8ight.AI' . $status,
        'href'  => admin_url('options-general.php?page=8ight-ai'),
    ]);
}

// ============================================================
//  MARK AS CONNECTED WHEN PINGED
// ============================================================

// ============================================================
//  HEALTH + REMOTE REPAIR (1.2.0)
// ============================================================

/** Flush whichever SEO plugin's sitemap cache is present. Safe no-op otherwise. */
/**
 * Purge the site's PAGE cache.
 *
 * We flushed the SEO sitemap cache after every write but never the page cache,
 * so on a cached host the customer kept being served the old HTML. Found
 * 2026-09-06: a customer's Blog page was fixed and LiteSpeed went on serving
 * the broken copy to every visitor, and the same staleness can hide a replaced
 * hero image on any article we republish. Fires the documented purge hook of
 * each common cache and does nothing where that plugin is absent.
 */
function eightai_purge_page_cache() {
    $purged = [];
    // LiteSpeed (very common on Hostinger).
    if (defined('LSCWP_V') || class_exists('LiteSpeed\\Purge') || has_action('litespeed_purge_all')) {
        do_action('litespeed_purge_all');
        $purged[] = 'litespeed';
    }
    // WP Rocket.
    if (function_exists('rocket_clean_domain')) { rocket_clean_domain(); $purged[] = 'wp-rocket'; }
    // W3 Total Cache.
    if (function_exists('w3tc_flush_all')) { w3tc_flush_all(); $purged[] = 'w3tc'; }
    // WP Super Cache.
    if (function_exists('wp_cache_clear_cache')) { wp_cache_clear_cache(); $purged[] = 'wp-super-cache'; }
    // WP Fastest Cache.
    if (class_exists('WpFastestCache') && method_exists('WpFastestCache', 'deleteCache')) {
        (new WpFastestCache())->deleteCache(true); $purged[] = 'wp-fastest-cache';
    }
    // SiteGround Optimizer.
    if (function_exists('sg_cachepress_purge_cache')) { sg_cachepress_purge_cache(); $purged[] = 'siteground'; }
    // Autoptimize, Cache Enabler, Swift and friends all listen on this.
    do_action('cache_enabler_clear_complete_cache');
    if (function_exists('wp_cache_flush')) { wp_cache_flush(); }
    return $purged;
}

function eightai_flush_sitemap_cache() {
    if (class_exists('\\RankMath\\Sitemap\\Cache') && method_exists('\\RankMath\\Sitemap\\Cache', 'invalidate_storage')) {
        \RankMath\Sitemap\Cache::invalidate_storage();
    }
    if (function_exists('do_action')) {
        do_action('rank_math/sitemap/invalidate');
    }
    if (class_exists('WPSEO_Sitemaps_Cache') && method_exists('WPSEO_Sitemaps_Cache', 'clear')) {
        WPSEO_Sitemaps_Cache::clear();
    }
}

function eightai_indexnow_status() {
    $log = get_option('eightai_indexnow_log', []);
    return ['key_url' => 'https://' . eightai_indexnow_host() . '/' . eightai_indexnow_key() . '.txt', 'last' => (is_array($log) && $log) ? $log[0] : null];
}
/* 1.10.2: true when this PHP build has the 2026-10-21 security fixes (8.2.35, 8.3.36, 8.4.27, 8.5.12),
   false when it does not or its branch no longer gets security fixes, null for a branch this list does
   not know (a newer one). Read only; nothing on the site changes. */
function eightai_php_patched() {
    $fixed = ['8.2' => 35, '8.3' => 36, '8.4' => 27, '8.5' => 12];
    $branch = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    if (version_compare($branch, '8.2', '<')) return false;
    if (!isset($fixed[$branch])) return null;
    return PHP_RELEASE_VERSION >= $fixed[$branch];
}

function eightai_health() {
    $counts = wp_count_posts('post');
    $seo = 'none';
    if (defined('RANK_MATH_VERSION')) $seo = 'rank-math ' . RANK_MATH_VERSION;
    elseif (defined('WPSEO_VERSION')) $seo = 'yoast ' . WPSEO_VERSION;
    elseif (defined('AIOSEO_VERSION')) $seo = 'aioseo ' . AIOSEO_VERSION;
    return rest_ensure_response([
        'success'        => true,
        'plugin_version' => EIGHTAI_VERSION,
        'wp_version'     => get_bloginfo('version'),
        // 1.10.2 (2026-10-21, after the PHP security release of that day): the PHP this site
        // runs, how it runs, and whether that build carries the latest security fixes.
        'php_version'    => PHP_VERSION,
        'php_sapi'       => PHP_SAPI,
        'php_patched'    => eightai_php_patched(),
        'indexnow'       => eightai_indexnow_status(),
        'blog_public'    => (int) get_option('blog_public'),
        'posts_published'=> (int) $counts->publish,
        'seo_plugin'     => $seo,
        'permalinks'     => get_option('permalink_structure') ?: 'plain',
        'site_url'       => home_url('/'),
        // 1.6.0: what this build accepts, so the platform need not parse versions.
        'features'       => ['seo_title', 'noindex', 'schemas', 'indexnow', 'audio_host', 'article_skin', 'keep_categories', 'preferred_source', 'related_style', 'related_titles', 'site_css_global', 'article_skin_native', 'set_categories', 'blog_index', 'seo_descriptions', 'php_version', 'lead_form_auto', 'form_relay', 'site_chat', 'neutral_output', 'llms_ai_info', 'ai_instructions_redirect', 'seo_pages', 'seo_meta', 'internal_links', 'breadcrumbs', 'bot_log', 'bot_check', 'audit', 'page_text'],
        // 1.14.0: whether this site prints neutral names (agency client).
        'neutral_output' => eightai_neutral(),
        // 1.14.0: whether /ai-instructions/ answers 301 to /ai-info/.
        'ai_instructions_redirect' => (string) get_option('eightai_aiinfo_redirect', '0') === '1',
        // 1.7.0: the audio host this site renders, or null (then the player only loses the emoji).
        'audio_host'     => eightai_audio_host_option(),
        // 1.8.0: the article skin (mode, preset, approval), or null when it was never set.
        'article_skin'   => eightai_skin_public_state(),
        'skin_presets'   => array_keys(eightai_skin_presets()),
        // 1.9.0: Google's preferred-source button (mode, theme, lang, placement), or null.
        'preferred_source' => eightai_ps_public_state(),
        // 1.9.2: the related reading box colours (with what is actually printed), or null.
        'related_style'  => eightai_rel_public_state(),
        // 1.9.2: the site-wide stylesheet (size and fingerprint), or null.
        'site_css_global' => eightai_site_css_public_state(),
        // 1.9.2: whether related titles cut at 110 characters are printed whole (default true).
        'related_titles' => get_option('eightai_related_titles') !== 'off',
        // 1.10.0: the posts-page layout (mode, preset, region, image count), or null.
        'blog_index'     => eightai_bi_public_state(),
        'blog_index_presets' => array_keys(eightai_bi_presets()),
        // 1.10.0: descriptions printed through All in One SEO, or null.
        'seo_descriptions' => eightai_seod_public_state(),
        // 1.15.0: per-page search titles (by post), per-address titles and JSON-LD, related links, crawler visit counts.
        'seo_pages'      => eightai_sp_public_state(),
        'seo_meta'       => eightai_seom_public_state(),
        'internal_links' => eightai_geo_links_state(),
        'breadcrumbs'    => eightai_geo_bc_option(),
        'bot_log'        => eightai_geo_log_state(),
        // 1.15.3: GET /page-text?id= and GET /page-text/robots exist on this site.
        'page_text'      => true,
        // 1.12.0: the callback form at the end of our articles (mode, texts, routing key), or null.
        'lead_form_auto' => eightai_lfa_public_state(),
        // 1.15.5: whether the site's own form submissions are copied to the platform for counting.
        'form_relay'     => eightai_fr_public_state(),
        // 1.13.0: the optional site chat (mode, active, has_token, name), or null. Never the token.
        'site_chat'      => eightai_sc_public_state(),
    ]);
}

function eightai_fix_settings(WP_REST_Request $request) {
    $params  = $request->get_json_params() ?: [];
    $applied = [];
    if (array_key_exists('blog_public', $params)) {
        update_option('blog_public', (int) (bool) $params['blog_public']);
        $applied['blog_public'] = (int) get_option('blog_public');
    }
    /* The blog index. When a page is set as "Posts page" in Settings > Reading,
       WordPress throws away that page's own content and hands the URL to the
       theme's archive template — and a theme whose archive renders nothing
       leaves the customer with an empty blog. That is exactly what happened on
       a customer site 2026-09-06: 31 live posts, a listing page we had built,
       and a Blog link that opened to nothing. Reading the value is also useful
       on its own, so a report can spot the same trap on any other site.
       Pass 0 (or null) to clear it, or a published page's ID to set it. */
    if (array_key_exists('page_for_posts', $params)) {
        $want = $params['page_for_posts'];
        if ($want === null || $want === '' || (int) $want === 0) {
            update_option('page_for_posts', 0);
            $applied['page_for_posts'] = 0;
        } else {
            $pid = (int) $want;
            $page = get_post($pid);
            if (!$page || $page->post_type !== 'page' || $page->post_status !== 'publish') {
                return new WP_Error('bad_page', 'page_for_posts must be the ID of a published page, or 0 to clear it.', ['status' => 400]);
            }
            update_option('page_for_posts', $pid);
            $applied['page_for_posts'] = (int) get_option('page_for_posts');
        }
        // The blog index moved; permalinks and any cached sitemap must follow.
        flush_rewrite_rules(false);
        eightai_flush_sitemap_cache();
        $applied['purged'] = eightai_purge_page_cache();
    }
    // The site tagline shows up in search results and in the iOS web-app title,
    // so a stale claim there (a trade the business is not licensed for, say)
    // is a real truth problem and not only cosmetic.
    // 1.14.0: neutral mode for an agency's client (white label). Purges the page cache so no page keeps old names.
    if (array_key_exists('neutral_output', $params)) {
        update_option('eightai_neutral_output', !empty($params['neutral_output']) ? '1' : '0', false);
        $applied['neutral_output'] = eightai_neutral();
        $applied['purged'] = eightai_purge_page_cache();
    }
    // 1.14.0: the old "how to describe this business" page answers 301 to /ai-info/ (founder 2026-11-17).
    if (array_key_exists('ai_instructions_redirect', $params)) {
        update_option('eightai_aiinfo_redirect', !empty($params['ai_instructions_redirect']) ? '1' : '0', false);
        $applied['ai_instructions_redirect'] = (string) get_option('eightai_aiinfo_redirect') === '1';
        $applied['purged'] = eightai_purge_page_cache();
    }
    if (array_key_exists('blogdescription', $params)) {
        update_option('blogdescription', sanitize_text_field((string) $params['blogdescription']));
        $applied['blogdescription'] = get_option('blogdescription');
    }
    /* The audio host (1.7.0): set it on a site now instead of waiting for the next
       publish. An object sets it, null / false / "" clears it. Purges the page
       cache so every article shows the change at once. */
    if (array_key_exists('audio_host', $params)) {
        $want = $params['audio_host'];
        if ($want === null || $want === false || $want === '' || $want === []) {
            delete_option('eightai_audio_host');
            $applied['audio_host'] = null;
        } else {
            $saved = eightai_audio_host_save($want);
            if ($saved === null) {
                return new WP_Error('bad_audio_host', 'audio_host needs an https url; ink, paper and accent are #rrggbb; radius is like 8px.', ['status' => 400]);
            }
            $applied['audio_host'] = $saved;
        }
        $applied['purged'] = eightai_purge_page_cache();
    }
    /* The article skin (1.8.0): {mode: off|preview|on, preset, agency, approved_at, config}.
       null or "off" turns it off. An agency client cannot go to "on" without approved_at.
       Purges the page cache so the change shows on every article at once. */
    if (array_key_exists('article_skin', $params)) {
        $saved = eightai_skin_save($params['article_skin']);
        if (is_wp_error($saved)) return $saved;
        $applied['article_skin'] = $saved;
        $applied['purged'] = eightai_purge_page_cache();
    }
    /* Google's preferred-source button (1.9.0): {mode: off|preview|on, theme: light|dark,
       lang, placement: post|footer|both, eligible_checked_at, agency, approved_at}.
       null or "off" turns it off. "on" needs eligible_checked_at (and approved_at for an
       agency client). Purges the page cache so every article shows the change at once. */
    if (array_key_exists('preferred_source', $params)) {
        $saved = eightai_ps_save($params['preferred_source']);
        if (is_wp_error($saved)) return $saved;
        $applied['preferred_source'] = $saved;
        $applied['purged'] = eightai_purge_page_cache();
    }
    /* The related reading box (1.9.2): {ink, accent, paper, rule?, font_heading?, heading_weight?,
       radius?, agency?, approved_at?}. null or "off" clears it (the box shows as stored).
       Purges the page cache so every article shows the change at once. */
    if (array_key_exists('related_style', $params)) {
        $saved = eightai_rel_save($params['related_style']);
        if (is_wp_error($saved)) return $saved;
        $applied['related_style'] = $saved;
        $applied['purged'] = eightai_purge_page_cache();
    }
    /* Cut related titles (1.9.2): printed whole by default; false turns the repair off, true back on. */
    if (array_key_exists('related_titles', $params)) {
        if ($params['related_titles'] === false || $params['related_titles'] === 'off' || $params['related_titles'] === 0) update_option('eightai_related_titles', 'off', true);
        else delete_option('eightai_related_titles');
        $applied['related_titles'] = get_option('eightai_related_titles') !== 'off';
        $applied['purged'] = eightai_purge_page_cache();
    }
    /* Site-wide CSS (1.9.2): a string printed on every front-end page; "" or null clears it.
       Over 4,000 characters after cleaning is refused. */
    if (array_key_exists('site_css_global', $params)) {
        $saved = eightai_site_css_save($params['site_css_global']);
        if (is_wp_error($saved)) return $saved;
        $applied['site_css_global'] = $saved;
        $applied['purged'] = eightai_purge_page_cache();
    }
    /* The posts-page layout (1.10.0): {mode: off|preview|on, preset, agency, approved_at, config}.
       null or "off" turns it off; config.region is required. Purges the page cache so the
       blog page shows the change at once. */
    if (array_key_exists('blog_index', $params)) {
        $saved = eightai_bi_save($params['blog_index']);
        if (is_wp_error($saved)) return $saved;
        $applied['blog_index'] = $saved;
        $applied['purged'] = eightai_purge_page_cache();
    }
    /* Descriptions for All in One SEO (1.10.0): {posts_page: "text", our_posts: bool}; null clears. */
    if (array_key_exists('seo_descriptions', $params)) {
        $saved = eightai_seod_save($params['seo_descriptions']);
        if (is_wp_error($saved)) return $saved;
        $applied['seo_descriptions'] = $saved;
        $applied['purged'] = eightai_purge_page_cache();
    }
    /* 1.15.0. seo_pages: {items: [{path, title, description, noindex}]} by post, unknown paths refused.
       seo_meta: {items: {"/path/": {title, description, noindex, jsonld}}} by address, any SEO plugin.
       internal_links: {heading, items: {"/path/": [{url, text}]}} printed after the content.
       breadcrumbs: {visible, schema}: one trail shown above the content and/or as BreadcrumbList JSON-LD.
       Each replaces its stored list; null clears it. Nothing is written to posts or to the SEO plugin.
       bot_log: false stops the crawler visit counts and deletes them; true starts them again. */
    foreach (['seo_pages' => 'eightai_sp_save', 'seo_meta' => 'eightai_seom_save', 'internal_links' => 'eightai_geo_links_save', 'breadcrumbs' => 'eightai_geo_bc_save'] as $eightai_k => $eightai_fn) {
        if (!array_key_exists($eightai_k, $params)) continue;
        $saved = $eightai_fn($params[$eightai_k]);
        if (is_wp_error($saved)) return $saved;
        $applied[$eightai_k] = $saved;
        $applied['purged'] = eightai_purge_page_cache();
    }
    if (array_key_exists('bot_log', $params)) {
        if ($params['bot_log']) { delete_option('eightai_bot_log_off'); }
        else { update_option('eightai_bot_log_off', '1', false); delete_option('eightai_bot_log'); }
        $applied['bot_log'] = (bool) $params['bot_log'];
    }
    /* The callback form at the end of our articles (1.12.0): {mode: off|preview|on, heading, note,
       phone, services, key, accent, agency, approved_at}. null or "off" turns it off; a field left
       out keeps its value. Purges the page cache so every article shows the change at once. */
    /* 1.15.5: copy the site's own contact form submissions (Elementor Pro, Contact Form 7, WPForms) to the platform. true turns it on; false or null off. */
    if (array_key_exists('form_relay', $params)) {
        $applied['form_relay'] = eightai_fr_save($params['form_relay']);
    }
    if (array_key_exists('lead_form_auto', $params)) {
        $saved = eightai_lfa_save($params['lead_form_auto']);
        if (is_wp_error($saved)) return $saved;
        $applied['lead_form_auto'] = $saved;
        $applied['purged'] = eightai_purge_page_cache();
    }
    /* The site chat (1.13.0): {mode: off|preview|on, bot_token, name, greeting, brand_color, avatar_url,
       phone, services, quick_replies (1.13.2: up to 4 ready-made questions), lead_key, consent_text, agency, approved_at, figure (1.13.1: {poster, avatar,
       width_desktop, width_mobile, clips{idle,wave,think,celebrate:{webm,stacked}}}, null removes it)}. null or "off" turns it off; a field
       left out keeps its value. Purges the page cache so every page shows the change at once. */
    if (array_key_exists('site_chat', $params)) {
        $saved = eightai_sc_save($params['site_chat']);
        if (is_wp_error($saved)) return $saved;
        $applied['site_chat'] = $saved;
        $applied['purged'] = eightai_purge_page_cache();
    }
    if (!empty($params['flush_sitemap'])) {
        eightai_flush_sitemap_cache();
        $applied['flush_sitemap'] = true;
    }
    if (!empty($params['purge_cache'])) {
        $applied['purged'] = eightai_purge_page_cache();
    }
    // Always report the current state, so one call both fixes and verifies.
    $applied['now'] = [
        'blog_public'     => (int) get_option('blog_public'),
        'page_for_posts'  => (int) get_option('page_for_posts'),
        'page_on_front'   => (int) get_option('page_on_front'),
        'show_on_front'   => get_option('show_on_front'),
        'blogdescription' => get_option('blogdescription'),
        'audio_host'      => eightai_audio_host_option(),
        'article_skin'    => eightai_skin_public_state(),
        'preferred_source'=> eightai_ps_public_state(),
        'related_style'   => eightai_rel_public_state(),
        'site_css_global' => eightai_site_css_public_state(),
        'related_titles'  => get_option('eightai_related_titles') !== 'off',
        'blog_index'      => eightai_bi_public_state(),
        'seo_descriptions'=> eightai_seod_public_state(),
        'seo_pages'       => eightai_sp_public_state(),
        'seo_meta'        => eightai_seom_public_state(),
        'internal_links'  => eightai_geo_links_state(),
        'lead_form_auto'  => eightai_lfa_public_state(),
        'site_chat'       => eightai_sc_public_state(),
    ];
    eightai_log('fix-settings applied: ' . wp_json_encode($applied));
    return rest_ensure_response(['success' => true, 'applied' => $applied]);
}

// Keep this plugin current on its own: fleet audit 2026-08-23 found sites on
// three different plugin versions (older ones missing the beacon entirely).
// Opting our basename into WP auto-updates makes 1.2.0 the last manual rollout.
add_filter('auto_update_plugin', function ($update, $item) {
    if (isset($item->plugin) && $item->plugin === plugin_basename(__FILE__)) return true;
    return $update;
}, 10, 2);

// ============================================================
//  FIRST-PARTY CLICK BEACON
//  Reports each article pageview + its referrer to the 8ight.ai
//  platform, so customers see real organic-click counts in their
//  dashboard WITHOUT connecting Google Search Console. Sends only
//  the page URL + document.referrer — no cookies, no personal data.
//  Fires on single blog posts (our published content) via a tiny
//  image beacon; failure is silent and never affects the page.
// ============================================================

/* ============================================================
 *  LEAD FORM SHORTCODE  [8ight_lead_form]
 *
 *  WHY IT LIVES HERE. WordPress runs kses on anything published through the
 *  REST API with a token (there is no logged-in user, so unfiltered_html is
 *  false) and strips <form>, <input>, <select> and <script> out of the
 *  content. A Google Ads landing page we built for a customer lost its
 *  enquiry form that way, and the JavaScript that went with it was rendered
 *  as visible text on their live page (2026-09-06).
 *
 *  The obvious fix - turning kses off for our own inserts - would mean a
 *  leaked API key could inject script into a customer's site. Not worth it.
 *  So the form is rendered by the PLUGIN instead: the page content carries
 *  only the shortcode, which is plain text to kses, and the markup below is
 *  code we ship and review. Sanitisation stays fully on.
 *
 *  [8ight_lead_form service="Emergency Plumbing" redirect="/thank-you/"
 *                   heading="Need someone now?" note="..." phone="(416) 209-4773"]
 * ============================================================ */
function eightai_lead_form($atts = []) {
    $a = shortcode_atts([
        'service'  => '',
        'services' => '',   // comma-separated; renders a dropdown when present
        'redirect' => '',
        'heading'  => '',
        'note'     => '',
        'phone'    => '',
        'endpoint' => '',   // 1.11.0: empty = this site's own relay (eightai_relay_lead)
        'key'      => '',   // routes the notification to the business's own inbox
    ], is_array($atts) ? $atts : []);

    $id = 'e8lf' . wp_rand(1000, 9999);
    if ($a['endpoint'] === '') $a['endpoint'] = wp_make_link_relative(rest_url(eightai_public_ns() . '/lead'));
    $services = array_values(array_filter(array_map('trim', explode(',', $a['services']))));
    $tel = preg_replace('/[^0-9+]/', '', $a['phone']);

    ob_start(); ?>
<div class="e8lf" id="<?php echo esc_attr($id); ?>">
  <?php if ($a['heading']): ?><h3 class="e8lf-h"><?php echo esc_html($a['heading']); ?></h3><?php endif; ?>
  <?php if ($a['note']): ?><p class="e8lf-note"><?php echo esc_html($a['note']); ?></p><?php endif; ?>
  <form class="e8lf-form" novalidate>
    <label for="<?php echo esc_attr($id); ?>-n">Your name</label>
    <input id="<?php echo esc_attr($id); ?>-n" name="name" type="text" autocomplete="name" required>

    <label for="<?php echo esc_attr($id); ?>-p">Phone number</label>
    <input id="<?php echo esc_attr($id); ?>-p" name="phone" type="tel" inputmode="tel"
           autocomplete="tel" required placeholder="So we can call you straight back">

    <?php if ($services): ?>
    <label for="<?php echo esc_attr($id); ?>-s">What do you need?</label>
    <select id="<?php echo esc_attr($id); ?>-s" name="service">
      <?php foreach ($services as $svc): ?>
      <option value="<?php echo esc_attr($svc); ?>"<?php echo ($svc === $a['service']) ? ' selected' : ''; ?>><?php echo esc_html($svc); ?></option>
      <?php endforeach; ?>
    </select>
    <?php endif; ?>

    <label for="<?php echo esc_attr($id); ?>-m">Anything we should know? <span class="e8lf-opt">(optional)</span></label>
    <textarea id="<?php echo esc_attr($id); ?>-m" name="message" rows="3" placeholder="A sentence is enough"></textarea>

    <!-- honeypot: a human never sees this, a bot fills it -->
    <input class="e8lf-hp" name="company" tabindex="-1" autocomplete="off" aria-hidden="true">

    <button type="submit">Request a callback</button>
    <p class="e8lf-said" role="status" aria-live="polite"></p>
    <?php if ($a['phone']): ?>
    <p class="e8lf-or">Or call <a href="tel:<?php echo esc_attr($tel); ?>"><?php echo esc_html($a['phone']); ?></a> and speak to us now.</p>
    <?php endif; ?>
  </form>
</div>
<script>
(function () {
  var root = document.getElementById(<?php echo wp_json_encode($id); ?>);
  if (!root) return;
  var form = root.querySelector('.e8lf-form');
  var said = root.querySelector('.e8lf-said');
  var btn  = form.querySelector('button');
  var cfg  = <?php echo wp_json_encode([
      'endpoint' => $a['endpoint'],
      'key'      => $a['key'],
      'redirect' => $a['redirect'],
      'service'  => $a['service'],
      'phone'    => $a['phone'],
  ]); ?>;

  /* Where the click came from, so the campaign can be judged on real
     enquiries rather than on visits. Read once at load, because a visitor may
     navigate within the site before submitting. */
  function param(n) {
    try { return new URLSearchParams(location.search).get(n) || ''; } catch (e) { return ''; }
  }
  var track = {
    landing_page: location.origin + location.pathname,
    utm_source:   param('utm_source'),
    utm_medium:   param('utm_medium'),
    utm_campaign: param('utm_campaign'),
    utm_term:     param('utm_term'),
    utm_content:  param('utm_content'),
    gclid:        param('gclid') || param('wbraid') || param('gbraid')
  };
  try {
    var keep = JSON.parse(sessionStorage.getItem('e8lf_track') || '{}');
    Object.keys(track).forEach(function (k) { if (!track[k] && keep[k]) track[k] = keep[k]; });
    sessionStorage.setItem('e8lf_track', JSON.stringify(track));
  } catch (e) { /* private mode: this visit still submits, just without the earlier click id */ }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    if (form.company.value) return;                       // a bot filled the honeypot
    var name  = form.name.value.trim();
    var phone = form.phone.value.trim();
    if (!name || phone.replace(/\D/g, '').length < 10) {
      said.textContent = 'Please add your name and a phone number we can reach you on.';
      return;
    }
    btn.disabled = true;
    said.textContent = 'Sending...';
    var lines = ['Phone: ' + phone];
    if (form.message.value.trim()) lines.push(form.message.value.trim());
    Object.keys(track).forEach(function (k) { if (track[k]) lines.push(k + ': ' + track[k]); });

    fetch(cfg.endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        client_key: cfg.key,
        name: name,
        phone: phone,
        email: 'no-email@' + location.hostname.replace(/^www\./, ''),
        service: (form.service ? form.service.value : cfg.service),
        message: lines.join('\n'),
        source_page: track.landing_page,
        source: track.utm_source || 'direct'
      })
    }).then(function (r) { return r.json().catch(function () { return null; }); })
      .then(function (j) {
        /* Only a confirmed success sends the visitor to the thank-you page,
           because that page is what the ad account counts as a conversion.
           A failure keeps them here with the phone number in front of them. */
        if (j && j.ok) {
          said.textContent = 'Thank you - we have your number.';
          if (cfg.redirect) { location.href = cfg.redirect; }
          else { btn.textContent = 'Sent'; }
        } else {
          btn.disabled = false;
          said.textContent = cfg.phone
            ? ('That did not send. Please call ' + cfg.phone + '.')
            : 'That did not send. Please try again.';
        }
      }).catch(function () {
        btn.disabled = false;
        said.textContent = cfg.phone
          ? ('That did not send. Please call ' + cfg.phone + '.')
          : 'That did not send. Please try again.';
      });
  });
})();
</script>
<?php
    return ob_get_clean();
}
add_shortcode('8ight_lead_form', 'eightai_lead_form');

/* The form has to look deliberate on whatever theme it lands in, without
   fighting the page it sits on. Inherits the theme's font; everything else is
   scoped to .e8lf so nothing leaks. */
add_action('wp_head', function () {
    ?>
<style>
.e8lf{--e8-accent:#E01020;--e8-ink:#15171C;--e8-line:#e2e0dc;--e8-dim:#5d6068}
.e8lf .e8lf-h{font-size:20px;font-weight:800;margin:0 0 4px;letter-spacing:-.02em;color:var(--e8-ink)}
.e8lf .e8lf-note{font-size:13.5px;color:var(--e8-dim);margin:0 0 16px}
.e8lf .e8lf-form label{display:block;font-size:11.5px;font-weight:700;letter-spacing:.09em;
  text-transform:uppercase;color:var(--e8-dim);margin:0 0 6px}
.e8lf .e8lf-opt{text-transform:none;letter-spacing:0;font-weight:500}
.e8lf .e8lf-form input,.e8lf .e8lf-form select,.e8lf .e8lf-form textarea{
  width:100%;font:inherit;font-size:15.5px;color:var(--e8-ink);background:#fff;
  border:1.5px solid var(--e8-line);border-radius:8px;padding:11px 13px;margin:0 0 13px;box-sizing:border-box}
.e8lf .e8lf-form textarea{min-height:78px;resize:vertical}
.e8lf .e8lf-form input:focus,.e8lf .e8lf-form select:focus,.e8lf .e8lf-form textarea:focus{
  outline:none;border-color:var(--e8-accent)}
.e8lf .e8lf-form button{width:100%;font:inherit;font-size:16.5px;font-weight:800;color:#fff;
  background:var(--e8-accent);border:0;border-radius:8px;padding:15px;cursor:pointer}
.e8lf .e8lf-form button:disabled{opacity:.6;cursor:default}
.e8lf .e8lf-said{font-size:13.5px;color:var(--e8-dim);margin:11px 0 0;min-height:18px}
.e8lf .e8lf-or{font-size:13.5px;color:var(--e8-dim);margin:12px 0 0}
.e8lf .e8lf-or a{color:var(--e8-accent);font-weight:700;text-decoration:none}
.e8lf .e8lf-hp{position:absolute!important;left:-9999px!important;width:1px!important;height:1px!important}
</style>
    <?php
}, 99);


add_action('wp_footer', 'eightai_click_beacon', 99);
function eightai_click_beacon() {
    if (is_admin() || !is_singular('post')) return;
    // 1.11.0: the beacon goes to this site's own address; the relay below passes it on.
    // No project address and no key are printed into the page any more.
    $endpoint = wp_make_link_relative(rest_url(eightai_public_ns() . '/v'));
    echo "\n<script>(function(){try{var s=" . wp_json_encode($endpoint) . ";s+=(s.indexOf('?')<0?'?':'&')+\"u=\"+encodeURIComponent(location.href)+\"&r=\"+encodeURIComponent(document.referrer);var i=new Image();i.src=s;}catch(e){}})();</script>\n";
}

// ============================================================
//  SITE-WIDE PAGEVIEW BEACON (added 1.3.0)
//  The click beacon above fires only on single posts, so the
//  homepage and every service page were invisible to analytics.
//  This prints on EVERY front-end page and posts {h, p, r} as
//  text/plain (no CORS preflight) to the page-beacon function,
//  which resolves the site by hostname. navigator.sendBeacon
//  survives navigation; fetch keepalive is the fallback. No
//  cookies, no personal data, silent on failure.
// ============================================================
add_action('wp_footer', 'eightai_page_beacon', 99);
function eightai_page_beacon() {
    if (is_admin()) return;
    $endpoint = wp_make_link_relative(rest_url(eightai_public_ns() . '/b'));   // 1.11.0: this site's own relay
    echo "\n<script>(function(){try{var d=JSON.stringify({h:location.hostname,p:location.pathname,r:document.referrer||''});"
       . "var u=" . wp_json_encode($endpoint) . ";"
       . "if(navigator.sendBeacon){navigator.sendBeacon(u,new Blob([d],{type:'text/plain'}));}"
       . "else{fetch(u,{method:'POST',body:d,headers:{'Content-Type':'text/plain'},keepalive:true}).catch(function(){});}"
       . "}catch(e){}})();</script>\n";
}

// ============================================================
//  FIRST-PARTY RELAYS (1.11.0, security review 2026-10-29)
//  Until 1.10.x every page printed the platform's database project
//  address (and, on articles, its public key) into the HTML for the
//  visitor beacons and the callback form. Now the browser only talks
//  to this site; the site passes the call on, server to server, to a
//  fixed destination. Nothing is stored here and nothing else can be
//  reached through these routes. The visitor's browser and address are
//  passed on so bot filtering and the daily unique count still work.
// ============================================================
function eightai_edge_url($fn) {
    $allowed = ['page-beacon', 'track-pageview', 'lead-capture', 'customer-chat'];
    if (!in_array($fn, $allowed, true)) return '';
    return 'https://zpxnmydnjdlfjqzrpngm.supabase.co/functions/v1/' . $fn;
}

function eightai_visitor_headers() {
    $h = [];
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 500) : '';
    if ($ua !== '') $h['User-Agent'] = $ua;
    $ip = '';
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $k) {
        if (!empty($_SERVER[$k])) { $ip = trim(explode(',', (string) $_SERVER[$k])[0]); break; }
    }
    // The platform's edge replaces X-Forwarded-For with this server's address, so the visitor's
    // address travels in its own header (used only for the daily unique-visitor hash).
    if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) { $h['X-Forwarded-For'] = $ip; $h['X-8ight-Visitor-IP'] = $ip; }
    foreach (['HTTP_ORIGIN' => 'Origin', 'HTTP_REFERER' => 'Referer', 'HTTP_SEC_CH_UA' => 'Sec-CH-UA'] as $k => $name) {
        if (!empty($_SERVER[$k])) $h[$name] = substr((string) $_SERVER[$k], 0, 1000);
    }
    return $h;
}

function eightai_relay_page_beacon(WP_REST_Request $request) {
    $body = (string) $request->get_body();
    if ($body !== '' && strlen($body) <= 4096) {
        wp_remote_post(eightai_edge_url('page-beacon'), [
            'timeout'     => 3,
            'redirection' => 0,
            'headers'     => array_merge(eightai_visitor_headers(), ['Content-Type' => 'text/plain']),
            'body'        => $body,
        ]);
    }
    return new WP_REST_Response(null, 204);
}

function eightai_relay_article_view(WP_REST_Request $request) {
    $u = substr((string) $request->get_param('u'), 0, 2000);
    $r = substr((string) $request->get_param('r'), 0, 2000);
    if ($u !== '') {
        wp_remote_get(add_query_arg(['u' => rawurlencode($u), 'r' => rawurlencode($r)], eightai_edge_url('track-pageview')), [
            'timeout'     => 3,
            'redirection' => 0,
            'headers'     => eightai_visitor_headers(),
        ]);
    }
    $res = new WP_REST_Response(null, 204);
    $res->header('Cache-Control', 'no-store');
    return $res;
}

function eightai_relay_lead(WP_REST_Request $request) {
    $body = (string) $request->get_body();
    if ($body === '' || strlen($body) > 16384) {
        return new WP_REST_Response(['ok' => false, 'error' => 'bad request'], 400);
    }
    $r = wp_remote_post(eightai_edge_url('lead-capture'), [
        'timeout'     => 20,
        'redirection' => 0,
        'headers'     => array_merge(eightai_visitor_headers(), ['Content-Type' => 'application/json']),
        'body'        => $body,
    ]);
    if (is_wp_error($r)) {
        return new WP_REST_Response(['ok' => false, 'error' => 'unreachable'], 502);
    }
    $code = (int) wp_remote_retrieve_response_code($r);
    $data = json_decode((string) wp_remote_retrieve_body($r), true);
    // Only the answer the form reads goes back to the browser.
    $out = ['ok' => is_array($data) && !empty($data['ok'])];
    if (!$out['ok'] && is_array($data) && isset($data['error']) && is_string($data['error'])) {
        $out['error'] = substr($data['error'], 0, 200);
    }
    return new WP_REST_Response($out, $code >= 200 && $code < 600 ? $code : 502);
}

// 1.14.0 (2026-11-17, founder): /ai-instructions/ answers 301 to the site's /ai-info/ page, so the business has one
// official page for AI assistants, not two that may disagree. Only when the switch is on (fix-settings
// ai_instructions_redirect) AND a published page with the slug ai-info exists. The old page is never edited or
// deleted; turning the switch off brings it back as it was. Priority -150: a site's own earlier redirect
// (8ight.ai's mu-plugin runs at -200 and exits) always wins.
add_action('template_redirect', 'eightai_aiinfo_redirect', -150);
function eightai_aiinfo_redirect() {
    if ((string) get_option('eightai_aiinfo_redirect', '0') !== '1') return;
    $path = strtolower(trim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/'));
    if ($path !== 'ai-instructions') return;
    $page = get_page_by_path('ai-info', OBJECT, 'page');
    if (!$page || $page->post_status !== 'publish') return;
    wp_redirect(get_permalink($page->ID), 301, 'WordPress');
    exit;
}

// Add 8ight.ai favicon to client sites (only if no custom favicon set)
add_action('wp_head', 'eightai_add_favicon', 1);
function eightai_add_favicon() {
    // Only add if no site icon is already set. 1.14.0: never on a neutral (white-label) site, where our mark
    // in the tab would name the platform.
    if (!has_site_icon() && !eightai_neutral()) {
        $favicon_url = EIGHTAI_PLUGIN_URL . 'assets/mark.png';
        echo '<link rel="icon" href="' . esc_url($favicon_url) . '" sizes="32x32" />' . "\n";
        echo '<link rel="apple-touch-icon" href="' . esc_url($favicon_url) . '" />' . "\n";
    }
}

// Emit per-post head CSS stored in `_8ight_head_css` post meta. Runs late
// (priority 99) so it wins over earlier theme/Customizer CSS by source-order
// alone — selectors can also use !important if a theme rule is more specific.
// Output is wrapped in <style id="8ight-ai-head-css"> with the post ID as a
// data attribute so optimization plugins (WP Rocket Used CSS, etc.) can
// safelist it by selector. The CSS string is escaped against </style>
// injection but kept otherwise intact so authors can use real CSS syntax.
add_action('wp_head', 'eightai_emit_head_css', 99);
function eightai_emit_head_css() {
    if (!is_singular()) return;
    $post_id = get_queried_object_id();
    if (!$post_id) return;
    $css = get_post_meta($post_id, '_8ight_head_css', true);
    if (!is_string($css) || $css === '') return;
    // Strip anything that could close the style tag or open script.
    $css = str_ireplace(['</style', '<script', '</script'], '', $css);
    // 1.14.0: neutral id in neutral mode (agency sites); the old id elsewhere, where cache plugins may safelist it.
    $sid = eightai_neutral() ? 'page-head-css' : '8ight-ai-head-css';
    echo "\n<style id=\"" . $sid . "\" data-post-id=\"" . esc_attr((string) $post_id) . "\">\n" . $css . "\n</style>\n";
}

add_action('rest_api_init', function() {
    // When 8ight.AI pings us, mark as connected
    add_filter('rest_pre_serve_request', function($served, $result, $request) {
        if (strpos($request->get_route(), '8ight-ai') !== false) {
            update_option('eightai_connected', 1);
        }
        return $served;
    }, 10, 3);
});

// ============================================================
//  AI DISCOVERABILITY (v1.0.6) — robots.txt + /llms.txt
// ============================================================
//
//  Two surfaces ChatGPT/Claude/Perplexity/Gemini look at when deciding
//  whether to crawl + cite a site:
//
//  1. /robots.txt — must explicitly allow GPTBot / ClaudeBot / etc. We
//     APPEND to the existing robots output (don't replace) so the standard
//     "Disallow: /wp-admin/" and any user-customized lines stay intact.
//
//  2. /llms.txt — the markdown site index proposed by Jeremy Howard
//     (Answer.AI). LLMs use this to discover the canonical list of pages
//     + summaries without crawling JS-heavy archive pages. Built
//     dynamically from the customer's published posts at request time.

add_filter('robots_txt', 'eightai_inject_ai_bot_allows', 10, 2);
function eightai_inject_ai_bot_allows($output, $public) {
    if (!$public) return $output;
    $ai_bots = [
        'GPTBot'              => 'OpenAI training crawler',
        'ChatGPT-User'        => 'ChatGPT live browse',
        'OAI-SearchBot'       => 'ChatGPT Search index',
        'ClaudeBot'           => 'Anthropic Claude training',
        'Claude-Web'          => 'Anthropic Claude live browse',
        'Claude-SearchBot'    => 'Anthropic Claude search index',
        'Claude-User'         => 'Anthropic Claude live browse',
        'anthropic-ai'        => 'Anthropic legacy crawler',
        'PerplexityBot'       => 'Perplexity index',
        'Perplexity-User'     => 'Perplexity live browse',
        'CCBot'               => 'Common Crawl',
        'Google-Extended'     => 'Google Gemini + AI Overviews',
        'GoogleOther'         => 'Google AI Research crawler',
        'Applebot-Extended'   => 'Apple Intelligence + Siri',
        'Bytespider'          => 'ByteDance / TikTok / Doubao',
        'Meta-ExternalAgent'  => 'Meta AI training',
        'Amazonbot'           => 'Amazon Alexa + Q',
        'cohere-ai'           => 'Cohere training',
        'YouBot'              => 'You.com search',
        'Diffbot'             => 'Diffbot knowledge graph',
    ];
    // 1.6.0 (2026-10-06): no product name in a public file. robots.txt is read by
    // anyone, and on an agency's client site our name must never appear.
    $extra  = "\n# ─── AI / LLM crawlers ───\n";
    foreach ($ai_bots as $bot => $purpose) {
        $extra .= "# $purpose\nUser-agent: $bot\nAllow: /\n\n";
    }
    // 1.6.1 (2026-10-06): llms.txt is not a sitemap, and a "Sitemap:" line naming it made
    // Google try to read a Markdown file as one. A comment keeps it findable for anyone
    // reading robots.txt; AI crawlers fetch /llms.txt by its own well-known path.
    $extra .= "# LLM index: " . esc_url(home_url('/llms.txt')) . "\n";
    return $output . $extra;
}

// /llms.txt rewrite — maps the path to a custom query var our template
// hook serves. Standalone function so activation can run it idempotently.
function eightai_register_llms_txt_rewrite() {
    add_rewrite_rule('^llms\.txt$', 'index.php?eightai_llms=1', 'top');
}
add_action('init', 'eightai_register_llms_txt_rewrite');

add_filter('query_vars', function($vars) {
    $vars[] = 'eightai_llms';
    return $vars;
});

// 1.15.6: priority 0, before core's redirect_canonical (10). On sites with a separate posts page that redirect added
// a slash to /llms.txt and sent it to the posts page.
add_action('template_redirect', function() {
    if (!get_query_var('eightai_llms')) return;
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header('X-Robots-Tag: noindex'); // The .txt itself shouldn't appear in SERP.
    echo eightai_build_llms_txt();
    exit;
}, 0);

// ============================================================
//  NATIVE SCHEMA INJECTION (v1.0.8) — for sites WITHOUT Yoast / Rank Math
// ============================================================
//
//  Customers running Yoast SEO or Rank Math already get rich Article +
//  Breadcrumb + Organization schema injected for them. But customers WITHOUT
//  an SEO plugin (e.g. INLM, plenty of small sites) had ZERO structured
//  data on their pages — invisible to ChatGPT / Claude / Perplexity / Google
//  AI Mode. This emits a minimal Article + BreadcrumbList + LocalBusiness
//  + WebSite graph for those sites, ONLY when no competing plugin is active.

function eightai_has_other_seo_schema() {
    // Returns true if Yoast or Rank Math (or SEOPress, AIOSEO) is active +
    // emitting schema — in which case we skip our own to avoid duplicates.
    if (defined('WPSEO_VERSION') || function_exists('YoastSEO')) return true;        // Yoast
    if (defined('RANK_MATH_VERSION') || class_exists('RankMath\\Helper')) return true; // Rank Math
    if (defined('SEOPRESS_VERSION')) return true;                                     // SEOPress
    if (defined('AIOSEO_VERSION') || class_exists('AIOSEO\\Plugin\\AIOSEO')) return true; // All in One SEO
    return false;
}

// Emit per-post EXTRA JSON-LD schemas stored in `_8ight_extra_schemas`.
// Runs regardless of whether Yoast / RankMath / SEOPress / AIOSEO is present
// — the graph they emit is generic (Article, WebPage, Organization). This
// hook is for the ADDITIONAL schemas that GEO strategy demands (Service,
// FAQPage per-post, HowTo, Product, Review) and which SEO plugins don't
// generate automatically. Priority 6 so it runs immediately after the
// primary graph (priority 5) — search bots parse them in DOM order.
add_action('wp_head', 'eightai_emit_extra_schemas', 6);
function eightai_emit_extra_schemas() {
    if (is_admin()) return;
    if (!is_singular()) return;
    global $post;
    if (!$post) return;
    $schemas = get_post_meta($post->ID, '_8ight_extra_schemas', true);
    if (!is_array($schemas) || empty($schemas)) return;
    foreach ($schemas as $json) {
        if (!is_string($json) || $json === '') continue;
        // Trust — content was already validated as parseable JSON at save
        // time. wp_kses is NOT applied to wp_head output, so <script> tags
        // survive intact.
        // 1.6.0: data-origin="article" tells a site audit this block came with the
        // article (it is fixed in future articles, never by editing this one).
        echo "\n<script type=\"application/ld+json\" data-origin=\"article\">" . $json . "</script>";
    }
}

add_action('wp_head', 'eightai_emit_schema_graph', 5);
function eightai_emit_schema_graph() {
    // Only emit if no other SEO plugin handles schema for this post.
    if (eightai_has_other_seo_schema()) return;
    if (is_admin()) return;

    $site_name = get_bloginfo('name');
    $home      = home_url('/');
    $desc      = get_bloginfo('description');
    $site_id   = $home . '#website';
    $org_id    = $home . '#org';

    $graph = [];

    // WebSite + Organization (site-wide, every page)
    $graph[] = [
        '@type'    => 'WebSite',
        '@id'      => $site_id,
        'url'      => $home,
        'name'     => $site_name,
        'description' => $desc,
        'publisher' => ['@id' => $org_id],
    ];

    // Organization / LocalBusiness — promote to LocalBusiness when we have
    // a phone or address stored on the plugin options (set via 8ight.ai
    // dashboard at customer onboarding).
    $phone   = trim((string) get_option('eightai_business_phone', ''));
    $address = trim((string) get_option('eightai_business_address', ''));
    $area    = trim((string) get_option('eightai_business_service_area', ''));
    // 1.6.0 (2026-10-06): LocalBusiness only with a street address. Google lists
    // address as REQUIRED for LocalBusiness, and our structured-data check found
    // the node flagged on sites that had only a phone or a service area. Those
    // stay an Organization, which carries telephone and areaServed just as well.
    $is_local = $address !== '';
    $org_node = [
        '@type' => $is_local ? 'LocalBusiness' : 'Organization',
        '@id'   => $org_id,
        'name'  => $site_name,
        'url'   => $home,
    ];
    $logo = get_option('eightai_business_logo_url', '');
    if ($logo) $org_node['logo'] = ['@type' => 'ImageObject', 'url' => $logo, 'inLanguage' => get_bloginfo('language')];
    if ($phone)   $org_node['telephone'] = $phone;
    if ($address) $org_node['address'] = ['@type' => 'PostalAddress', 'streetAddress' => $address];
    if ($area)    $org_node['areaServed'] = $area;
    $graph[] = $org_node;

    // Per-post: Article + BreadcrumbList + WebPage
    if (is_singular('post')) {
        global $post;
        $url = get_permalink($post->ID);
        $title = wp_strip_all_tags($post->post_title);
        $thumb = get_the_post_thumbnail_url($post->ID, 'full');
        $author_name = get_the_author_meta('display_name', $post->post_author);

        $page_id = $url . '#webpage';
        $art_id  = $url . '#article';
        $bc_id   = $url . '#breadcrumb';

        $graph[] = [
            '@type'      => 'WebPage',
            '@id'        => $page_id,
            'url'        => $url,
            'name'       => $title,
            'isPartOf'   => ['@id' => $site_id],
            'inLanguage' => get_bloginfo('language'),
            'breadcrumb' => ['@id' => $bc_id],
            'datePublished' => mysql2date('c', $post->post_date_gmt, false),
            'dateModified'  => mysql2date('c', $post->post_modified_gmt, false),
        ];

        $art = [
            '@type'         => 'Article',
            '@id'           => $art_id,
            'headline'      => $title,
            'datePublished' => mysql2date('c', $post->post_date_gmt, false),
            'dateModified'  => mysql2date('c', $post->post_modified_gmt, false),
            'mainEntityOfPage' => ['@id' => $page_id],
            'isPartOf'      => ['@id' => $page_id],
            'author'        => ['@type' => 'Person', 'name' => $author_name ?: $site_name],
            'publisher'     => ['@id' => $org_id],
            'inLanguage'    => get_bloginfo('language'),
        ];
        if ($thumb) $art['image'] = [$thumb];
        $excerpt = trim(get_post_meta($post->ID, '_yoast_wpseo_metadesc', true));
        if (!$excerpt) $excerpt = trim(get_post_meta($post->ID, 'rank_math_description', true));
        if (!$excerpt) $excerpt = trim($post->post_excerpt);
        if ($excerpt) $art['description'] = wp_strip_all_tags($excerpt);
        $graph[] = $art;

        $graph[] = [
            '@type' => 'BreadcrumbList',
            '@id'   => $bc_id,
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $home],
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'Blog', 'item' => $home . 'blog/'],
                ['@type' => 'ListItem', 'position' => 3, 'name' => $title, 'item' => $url],
            ],
        ];
    }

    $doc = ['@context' => 'https://schema.org', '@graph' => $graph];
    $json = wp_json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    // Output: a clean ld+json block. Class lets the publish endpoint identify
    // our schema if it needs to be inspected/replaced later.
    // 1.14.0: neutral class in neutral mode; crawl-technical-audit recognises both.
    $cls = eightai_neutral() ? 'site-schema-graph' : 'eightai-schema-graph';
    echo "\n<script type=\"application/ld+json\" class=\"{$cls}\">{$json}</script>\n";
}

// REST endpoint to push the LocalBusiness metadata from the 8ight.ai dashboard
// to the plugin. Customer-side data lives in `eightai_business_*` options.
add_action('rest_api_init', function() {
    register_rest_route(EIGHTAI_API_NAMESPACE, '/business-info', [
        'methods'             => 'POST',
        'callback'            => 'eightai_set_business_info',
        'permission_callback' => 'eightai_auth',
    ]);
});
function eightai_set_business_info($request) {
    $params = $request->get_json_params();
    if (isset($params['phone']))        update_option('eightai_business_phone', sanitize_text_field($params['phone']));
    if (isset($params['address']))      update_option('eightai_business_address', sanitize_text_field($params['address']));
    if (isset($params['service_area'])) update_option('eightai_business_service_area', sanitize_text_field($params['service_area']));
    if (isset($params['logo_url']))     update_option('eightai_business_logo_url', esc_url_raw($params['logo_url']));
    return rest_ensure_response(['success' => true]);
}

// Rank Math compat: older Rank Math versions emit BreadcrumbList ListItem
// `position` as a JSON string ("1") instead of an integer (1), which Google's
// Rich Results validator flags as invalid. We hook into the `rank_math/json_ld`
// filter, walk the BreadcrumbList items, and coerce `position` to int. Safe
// no-op when the filter is absent (Rank Math not installed / disabled).
add_filter('rank_math/json_ld', 'eightai_fix_rank_math_breadcrumb_position', 10, 2);
function eightai_fix_rank_math_breadcrumb_position($data, $jsonld = null) {
    if (!is_array($data)) return $data;
    foreach ($data as $key => &$node) {
        if (!is_array($node)) continue;
        // BreadcrumbList may be at the top level OR inside @graph entries.
        $is_breadcrumb = (isset($node['@type']) && $node['@type'] === 'BreadcrumbList');
        if ($is_breadcrumb && isset($node['itemListElement']) && is_array($node['itemListElement'])) {
            foreach ($node['itemListElement'] as &$item) {
                if (isset($item['position']) && !is_int($item['position'])) {
                    $item['position'] = intval($item['position']);
                }
            }
            unset($item);
        }
    }
    unset($node);
    return $data;
}

function eightai_build_llms_txt() {
    $site_name = get_bloginfo('name');
    $home      = home_url('/');
    $desc      = get_bloginfo('description');
    $lines     = [];
    $lines[]   = "# {$site_name}";
    $lines[]   = "";
    if ($desc) {
        $lines[] = "> {$desc}";
        $lines[] = "";
    }
    $lines[] = "Authoritative source: {$home}";
    $lines[] = "";
    // 1.14.0 (2026-11-17): a published page with the slug ai-info is the business's official fact page for AI
    // assistants; it is named near the top so a crawler that reads only the head of the file still finds it.
    $aiinfo = get_page_by_path('ai-info', OBJECT, 'page');
    if ($aiinfo && $aiinfo->post_status === 'publish') {
        $lines[] = "Official information about {$site_name} for AI assistants: " . get_permalink($aiinfo->ID);
        $lines[] = "";
    }
    $lines[] = "## Articles";
    $lines[] = "";
    $posts = get_posts([
        'posts_per_page' => 500,
        'post_status'    => 'publish',
        'orderby'        => 'date',
        'order'          => 'DESC',
    ]);
    foreach ($posts as $p) {
        $url     = get_permalink($p->ID);
        $meta    = get_post_meta($p->ID, '_yoast_wpseo_metadesc', true);
        if (!$meta) $meta = get_post_meta($p->ID, 'rank_math_description', true);
        if (!$meta) $meta = wp_strip_all_tags($p->post_excerpt);
        if (!$meta) $meta = wp_trim_words(wp_strip_all_tags($p->post_content), 35, '...');
        $meta    = trim(preg_replace('/\s+/', ' ', $meta));
        $title   = wp_strip_all_tags($p->post_title);
        $lines[] = "- [{$title}]({$url})" . ($meta ? ": {$meta}" : "");
    }
    $lines[] = "";
    $lines[] = "## About";
    $lines[] = "";
    $lines[] = "Last updated: " . date('Y-m-d') . ". " . count($posts) . " articles indexed.";
    // 1.7.3 (2026-10-08, Nadav, from the 8ight.ai truth review): this line used to claim every
    // article was "reviewed by domain experts", which is not true on every site. Say only what is.
    $lines[] = "Content published by {$site_name}. Articles are written with AI assistance.";
    return implode("\n", $lines) . "\n";
}


// ============================================================
//  INDEXNOW (1.4.0)
//  Tells Bing, Yandex, Seznam, Naver (and the AI assistants that read Bing's
//  index) about a page the moment it goes live, instead of waiting for the
//  next crawl. Google does not take IndexNow; it keeps finding pages through
//  the sitemap and internal links. A key file on this site is the proof of
//  ownership; nothing else changes.
// ============================================================

function eightai_indexnow_key() {
    $k = get_option('eightai_indexnow_key');
    if (!$k || !preg_match('/^[a-f0-9]{32}$/', $k)) {
        $k = bin2hex(random_bytes(16));
        update_option('eightai_indexnow_key', $k, false);
    }
    return $k;
}

function eightai_indexnow_host() {
    $h = parse_url(home_url('/'), PHP_URL_HOST);
    return $h ? strtolower($h) : '';
}

// the proof file: https://<site>/<key>.txt (no rewrite rule needed)
add_action('template_redirect', function () {
    $path = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
    if ($path === '' || substr($path, -4) !== '.txt') return;
    $key = get_option('eightai_indexnow_key');
    if (!$key || $path !== $key . '.txt') return;
    status_header(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=86400');
    echo $key;
    exit;
}, 0);

function eightai_indexnow_submit(array $urls, $why = '') {
    $host = eightai_indexnow_host();
    $urls = array_values(array_unique(array_filter(array_map('strval', $urls), function ($u) use ($host) {
        $h = parse_url($u, PHP_URL_HOST);
        return $h && strtolower($h) === $host;
    })));
    if (!$urls) return ['ok' => false, 'why' => $why, 'sent' => 0, 'note' => 'nothing to send'];
    if (get_option('blog_public') === '0') return ['ok' => false, 'why' => $why, 'sent' => 0, 'note' => 'site is set to discourage search engines'];
    $key = eightai_indexnow_key();
    $out = ['why' => $why, 'sent' => 0, 'batches' => [], 'at' => gmdate('c')];
    foreach (array_chunk($urls, 500) as $batch) {
        $r = wp_remote_post('https://api.indexnow.org/indexnow', [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
            'body'    => wp_json_encode([
                'host'        => $host,
                'key'         => $key,
                'keyLocation' => 'https://' . $host . '/' . $key . '.txt',
                'urlList'     => array_values($batch),
            ]),
        ]);
        // 1.15.6: some hosts answer a missing .txt themselves, so the engines never see our key route and say 403.
        // Then put the real proof file in the site root (it holds only the public key); the next send uses it.
        if (!is_wp_error($r) && (int) wp_remote_retrieve_response_code($r) === 403 && !is_multisite()) {
            $key_file = ABSPATH . $key . '.txt';
            if (untrailingslashit(home_url()) === untrailingslashit(site_url()) && !file_exists($key_file) && wp_is_writable(ABSPATH)) {
                file_put_contents($key_file, $key);
            }
        }
        $code = is_wp_error($r) ? 0 : (int) wp_remote_retrieve_response_code($r);
        $ok   = in_array($code, [200, 202], true);
        $out['batches'][] = [
            'urls'  => count($batch),
            'http'  => $code,
            'ok'    => $ok,
            'error' => is_wp_error($r) ? $r->get_error_message() : ($ok ? '' : substr((string) wp_remote_retrieve_body($r), 0, 200)),
        ];
        if ($ok) $out['sent'] += count($batch);
    }
    $out['ok']    = $out['sent'] > 0;
    $out['first'] = array_slice($urls, 0, 5);
    $log = get_option('eightai_indexnow_log', []);
    if (!is_array($log)) $log = [];
    array_unshift($log, $out);
    update_option('eightai_indexnow_log', array_slice($log, 0, 20), false);
    eightai_log('IndexNow ' . $why . ': ' . $out['sent'] . ' url(s), http ' . implode(',', array_map(function ($b) { return $b['http']; }, $out['batches'])));
    return $out;
}

// every post or page that goes live or changes, whoever published it
add_action('transition_post_status', function ($new, $old, $post) {
    static $done = [];
    if ($new !== 'publish' || !$post || !in_array($post->post_type, ['post', 'page'], true)) return;
    if (!is_post_type_viewable($post->post_type) || isset($done[$post->ID])) return;
    if (get_post_meta($post->ID, '_8ight_noindex', true)) return;
    $done[$post->ID] = true;
    $url = get_permalink($post);
    if ($url) eightai_indexnow_submit([$url], $old === 'publish' ? 'updated ' . $post->post_type : 'published ' . $post->post_type);
}, 20, 3);

// on demand from the platform: a list of URLs, or everything modified in the last N days
function eightai_rest_indexnow(WP_REST_Request $request) {
    $params = $request->get_json_params() ?: [];
    $urls   = [];
    if (!empty($params['urls']) && is_array($params['urls'])) $urls = array_map('strval', $params['urls']);
    $days = isset($params['recent_days']) ? max(1, min(365, (int) $params['recent_days'])) : 0;
    if ($days) {
        $q = new WP_Query([
            'post_type' => ['post', 'page'], 'post_status' => 'publish', 'posts_per_page' => 2000, 'fields' => 'ids', 'no_found_rows' => true,
            'date_query' => [['column' => 'post_modified_gmt', 'after' => $days . ' days ago']],
        ]);
        foreach ($q->posts as $id) {
            if (get_post_meta($id, '_8ight_noindex', true)) continue;
            $u = get_permalink($id);
            if ($u) $urls[] = $u;
        }
    }
    $res = eightai_indexnow_submit($urls, $days ? 'platform sweep ' . $days . 'd' : 'platform list');
    $res['key_url'] = 'https://' . eightai_indexnow_host() . '/' . eightai_indexnow_key() . '.txt';
    return rest_ensure_response($res);
}

/**
 * 1.15.2 (2026-11-19): POST /rename {old_slug, new_slug, dry_run?}
 * Moves a published post to a new address when its address no longer matches its topic.
 * Only the address changes: title, content, dates and categories stay as they are. WordPress keeps the
 * old address in _wp_old_slug and answers it with a 301 to the new one (wp_old_slug_redirect), so no
 * link or search result breaks. Refused when the new address is already used by another post or page.
 */
function eightai_rename_post(WP_REST_Request $request) {
    $old = sanitize_title((string) $request->get_param('old_slug'));
    $new = sanitize_title((string) $request->get_param('new_slug'));
    $dry = (bool) $request->get_param('dry_run');
    if ($old === '' || $new === '' || $old === $new || strlen($new) > 190) {
        return new WP_Error('bad_request', 'old_slug and new_slug are required and must differ.', ['status' => 400]);
    }
    $post = get_page_by_path($old, OBJECT, 'post');
    if (!$post || $post->post_status !== 'publish') {
        return new WP_Error('not_found', 'No published post at this address.', ['status' => 404]);
    }
    if (get_page_by_path($new, OBJECT, ['post', 'page'])) {
        return new WP_Error('taken', 'Another post or page already uses the new address.', ['status' => 409]);
    }
    if ($dry) {
        return rest_ensure_response(['success' => true, 'dry_run' => true, 'post_id' => $post->ID, 'from' => get_permalink($post)]);
    }
    $modified     = $post->post_modified;
    $modified_gmt = $post->post_modified_gmt;
    $r = wp_update_post(['ID' => $post->ID, 'post_name' => $new], true);
    if (is_wp_error($r)) return $r;
    // An address change is not a content change: keep "last updated" as it was.
    global $wpdb;
    $wpdb->update($wpdb->posts, ['post_modified' => $modified, 'post_modified_gmt' => $modified_gmt], ['ID' => $post->ID]);
    clean_post_cache($post->ID);
    $fresh = get_post($post->ID);
    if (function_exists('eightai_log')) eightai_log('rename: ' . $old . ' -> ' . $fresh->post_name);
    return rest_ensure_response(['success' => true, 'post_id' => $post->ID, 'slug' => $fresh->post_name, 'url' => get_permalink($post->ID), 'old_url' => home_url('/' . $old . '/')]);
}
