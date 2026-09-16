<?php
/**
 * Plugin Name: SEO Content Publisher for 8ight.ai
 * Plugin URI: https://8ight.ai/wordpress-plugin/
 * Description: Connects your WordPress site to the 8ight.ai platform. Automatically publishes SEO-optimized content directly to your site.
 * Version: 1.4.0
 * Author: 8ight.ai
 * Author URI: https://8ight.ai
 * License: GPL v2 or later
 * Text Domain: seo-content-publisher-for-8ight-ai
 */

if (!defined('ABSPATH')) exit;

define('EIGHTAI_VERSION', '1.4.0');
define('EIGHTAI_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('EIGHTAI_PLUGIN_URL', plugin_dir_url(__FILE__));
define('EIGHTAI_API_NAMESPACE', '8ight-ai/v1');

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

// CORS headers for 8ight.ai dashboard
add_action('rest_api_init', function() {
    remove_filter('rest_pre_serve_request', 'rest_send_cors_headers');
    add_filter('rest_pre_serve_request', function($value) {
        $origin = get_http_origin();
        $allowed = ['https://8ight-app.vercel.app', 'https://8ight.ai'];
        if (in_array($origin, $allowed) || strpos($origin, 'vercel.app') !== false) {
            header('Access-Control-Allow-Origin: ' . $origin);
        } else {
            header('Access-Control-Allow-Origin: https://8ight-app.vercel.app');
        }
        header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, X-WP-Nonce');
        header('Access-Control-Allow-Credentials: true');
        if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            status_header(200);
            exit();
        }
        return $value;
    });
}, 15);

add_action('rest_api_init', 'eightai_register_routes');

function eightai_register_routes() {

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
    if (empty($cat_ids)) {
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
    // Categories only apply to posts; pages don't take them.
    if ($post_type === 'post') {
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
    ]);
}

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

        wp_register_style('eightai-admin', false);
        wp_enqueue_style('eightai-admin');
        wp_add_inline_style('eightai-admin', '
            #eightai-wrap{max-width:780px;margin:30px auto;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;}
            .eightai-header{display:flex;align-items:center;gap:14px;margin-bottom:28px;padding-bottom:20px;border-bottom:1px solid #e2e8f0;}
            .eightai-logo{display:flex;align-items:center;gap:10px;}
            .eightai-logo img{width:48px;height:48px;border-radius:12px;display:block;}
            .eightai-logo-text{font-size:24px;font-weight:800;color:#1877F2;letter-spacing:-1px;}
            .eightai-logo-text span{color:#0f172a;}
            .eightai-version{background:#e8f0fe;color:#1877F2;font-size:11px;font-weight:700;padding:3px 10px;border-radius:100px;}
            .eightai-card{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:24px;margin-bottom:20px;}
            .eightai-card h3{font-size:15px;font-weight:700;color:#0f172a;margin-bottom:4px;}
            .eightai-card p{font-size:13px;color:#64748b;margin-bottom:18px;}
            .key-box{display:flex;align-items:center;gap:10px;background:#f8fafc;border:1.5px solid #e2e8f0;border-radius:10px;padding:12px 16px;}
            .key-val{font-family:monospace;font-size:13px;color:#1877F2;flex:1;word-break:break-all;}
            .copy-key-btn{background:#1877F2;color:white;border:none;padding:7px 16px;border-radius:8px;cursor:pointer;font-size:12px;font-weight:700;}
            .copy-key-btn:hover{background:#0d5bbf;}
            .endpoint-box{font-family:monospace;font-size:12px;background:#f1f5f9;padding:10px 14px;border-radius:8px;color:#475569;word-break:break-all;margin-top:12px;}
            .status-connected{display:inline-flex;align-items:center;gap:6px;background:#f0fdf4;color:#16a34a;border:1px solid #bbf7d0;padding:5px 14px;border-radius:100px;font-size:13px;font-weight:600;}
            .status-pending{display:inline-flex;align-items:center;gap:6px;background:#fef3c7;color:#d97706;border:1px solid #fde68a;padding:5px 14px;border-radius:100px;font-size:13px;font-weight:600;}
            .field-row{margin-bottom:16px;}
            .field-row label{display:block;font-size:13px;font-weight:600;color:#0f172a;margin-bottom:6px;}
            .field-row select,.field-row input[type=text]{width:100%;padding:9px 12px;border:1.5px solid #e2e8f0;border-radius:8px;font-size:13px;}
            .toggle-wrap{display:flex;align-items:center;gap:12px;}
            .save-btn{background:#1877F2;color:white;border:none;padding:11px 28px;border-radius:10px;font-size:14px;font-weight:700;cursor:pointer;}
            .save-btn:hover{background:#0d5bbf;}
            .regen-btn{background:none;border:1.5px solid #e2e8f0;color:#64748b;padding:8px 16px;border-radius:8px;font-size:12px;cursor:pointer;}
            .regen-btn:hover{border-color:#dc2626;color:#dc2626;}
            .log-row{display:flex;gap:12px;padding:8px 0;border-bottom:1px solid #f1f5f9;font-size:12px;}
            .log-time{color:#94a3b8;white-space:nowrap;}
            .log-msg{color:#475569;}
            .warn-box{background:#fef3c7;border:1px solid #fde68a;border-radius:10px;padding:14px 16px;font-size:13px;color:#92400e;margin-top:12px;}
        ');

        wp_register_script('eightai-admin', false, array(), EIGHTAI_VERSION, true);
        wp_enqueue_script('eightai-admin');
        wp_add_inline_script('eightai-admin', '
            function copyApiKey() {
                var val = document.getElementById("apiKeyVal").textContent;
                navigator.clipboard.writeText(val);
                event.target.textContent = "Copied!";
                event.target.style.background = "#16a34a";
                setTimeout(function(){ event.target.textContent = "Copy"; event.target.style.background = ""; }, 2000);
            }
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

    if (isset($_POST['eightai_regenerate_key']) && check_admin_referer('eightai_regen')) {
        $new_key = eightai_generate_key();
        update_option('eightai_api_key', $new_key);
        $api_key = $new_key;
        echo '<div class="notice notice-success"><p>✅ New API key generated. Update it in your 8ight.AI dashboard.</p></div>';
    }

    if (isset($_POST['eightai_save']) && check_admin_referer('eightai_save')) {
        update_option('eightai_auto_publish', isset($_POST['eightai_auto_publish']) ? 1 : 0);
        update_option('eightai_default_author', isset($_POST['eightai_default_author']) ? intval($_POST['eightai_default_author']) : 1);
        update_option('eightai_default_category', isset($_POST['eightai_default_category']) ? intval($_POST['eightai_default_category']) : 1);
        $auto       = isset($_POST['eightai_auto_publish']) ? 1 : 0;
        $def_author = isset($_POST['eightai_default_author']) ? intval($_POST['eightai_default_author']) : 1;
        $def_cat    = isset($_POST['eightai_default_category']) ? intval($_POST['eightai_default_category']) : 1;
        echo '<div class="notice notice-success"><p>✅ Settings saved.</p></div>';
    }
    ?>
    <div id="eightai-wrap">
      <div class="eightai-header">
        <div class="eightai-logo">
          <img src="<?php echo esc_url(EIGHTAI_PLUGIN_URL . 'assets/logo.png'); ?>" alt="8ight.AI" />
          <span class="eightai-logo-text">8ight<span>.AI</span></span>
        </div>
        <div class="eightai-version">v<?php echo esc_html(EIGHTAI_VERSION); ?></div>
        <div style="margin-left:auto">
          <?php if(get_option('eightai_connected')): ?>
            <span class="status-connected">● Connected</span>
          <?php else: ?>
            <span class="status-pending">● Awaiting connection</span>
          <?php endif; ?>
        </div>
      </div>

      <!-- API Key -->
      <div class="eightai-card">
        <h3>🔑 Your API Key</h3>
        <p>Copy this key and paste it in your 8ight.AI dashboard under Settings → Integrations.</p>
        <div class="key-box">
          <span class="key-val" id="apiKeyVal"><?php echo esc_html($api_key); ?></span>
          <button class="copy-key-btn" onclick="copyApiKey()">Copy</button>
        </div>
        <div class="endpoint-box">
          📡 Endpoint: <?php echo esc_url($endpoint); ?>
        </div>
        <div class="warn-box" style="margin-top:14px">
          ⚠️ Keep your API key private. Do not share it publicly. If compromised, regenerate it below.
        </div>
        <form method="post" style="margin-top:14px">
          <?php wp_nonce_field('eightai_regen'); ?>
          <button type="submit" name="eightai_regenerate_key" class="regen-btn">↻ Regenerate API Key</button>
        </form>
      </div>

      <!-- Settings -->
      <div class="eightai-card">
        <h3>⚙️ Settings</h3>
        <p>Configure how 8ight.AI publishes content to your site.</p>
        <form method="post">
          <?php wp_nonce_field('eightai_save'); ?>

          <div class="field-row">
            <div class="toggle-wrap">
              <input type="checkbox" id="eightai_auto_publish" name="eightai_auto_publish" value="1" <?php checked($auto, 1); ?> />
              <label for="eightai_auto_publish" style="margin-bottom:0;font-weight:600">Auto-publish articles immediately</label>
            </div>
            <p style="font-size:12px;color:#94a3b8;margin-top:4px;margin-bottom:0">When disabled, articles will be saved as Draft for your review.</p>
          </div>

          <div class="field-row">
            <label for="eightai_default_author">Default Author</label>
            <select id="eightai_default_author" name="eightai_default_author">
              <?php foreach($users as $u): ?>
                <option value="<?php echo esc_attr($u->ID); ?>" <?php selected($def_author, $u->ID); ?>>
                  <?php echo esc_html($u->display_name . ' (' . implode(', ', $u->roles) . ')'); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="field-row">
            <label for="eightai_default_category">Default Category</label>
            <select id="eightai_default_category" name="eightai_default_category">
              <?php foreach($categories as $cat): ?>
                <option value="<?php echo esc_attr($cat->term_id); ?>" <?php selected($def_cat, $cat->term_id); ?>>
                  <?php echo esc_html($cat->name); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <button type="submit" name="eightai_save" class="save-btn">Save Settings</button>
        </form>
      </div>

      <!-- Recent Activity Log -->
      <div class="eightai-card">
        <h3>📋 Activity Log</h3>
        <p>Last 20 events from 8ight.AI.</p>
        <?php if(empty($logs)): ?>
          <p style="color:#94a3b8;font-style:italic">No activity yet. Waiting for first connection from 8ight.AI.</p>
        <?php else: ?>
          <?php foreach(array_slice($logs, 0, 20) as $log): ?>
            <div class="log-row">
              <span class="log-time"><?php echo esc_html($log['time']); ?></span>
              <span class="log-msg"><?php echo esc_html($log['message']); ?></span>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>

      <!-- How it works -->
      <div class="eightai-card">
        <h3>🚀 How to connect</h3>
        <ol style="padding-left:20px;font-size:13px;color:#475569;line-height:2">
          <li>Copy your <strong>API Key</strong> above</li>
          <li>Go to <a href="https://8ight-app.vercel.app" target="_blank" style="color:#1877F2">8ight.AI Dashboard</a></li>
          <li>Navigate to <strong>Settings → Integrations → WordPress</strong></li>
          <li>Paste your API key and your site URL</li>
          <li>Click <strong>Connect</strong> — done! ✅</li>
        </ol>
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
    $logo_url = EIGHTAI_PLUGIN_URL . 'assets/favicon.jpg';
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
        'indexnow'       => eightai_indexnow_status(),
        'blog_public'    => (int) get_option('blog_public'),
        'posts_published'=> (int) $counts->publish,
        'seo_plugin'     => $seo,
        'permalinks'     => get_option('permalink_structure') ?: 'plain',
        'site_url'       => home_url('/'),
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
    if (array_key_exists('blogdescription', $params)) {
        update_option('blogdescription', sanitize_text_field((string) $params['blogdescription']));
        $applied['blogdescription'] = get_option('blogdescription');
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
        'endpoint' => 'https://zpxnmydnjdlfjqzrpngm.supabase.co/functions/v1/lead-capture',
        'key'      => '',   // routes the notification to the business's own inbox
    ], is_array($atts) ? $atts : []);

    $id = 'e8lf' . wp_rand(1000, 9999);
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
    $endpoint = 'https://zpxnmydnjdlfjqzrpngm.supabase.co/functions/v1/track-pageview';
    $anon = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJzdXBhYmFzZSIsInJlZiI6InpweG5teWRuamRsZmpxenJwbmdtIiwicm9sZSI6ImFub24iLCJpYXQiOjE3NzM4ODE5NjgsImV4cCI6MjA4OTQ1Nzk2OH0.PHbEpn5OGDTASdLLyHWSfIzPxcoUeunM9akF8RbfPuQ';
    echo "\n<script>(function(){try{var s=" . json_encode($endpoint) . "+\"?apikey=" . esc_js($anon) . "&u=\"+encodeURIComponent(location.href)+\"&r=\"+encodeURIComponent(document.referrer);var i=new Image();i.src=s;}catch(e){}})();</script>\n";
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
    $endpoint = 'https://zpxnmydnjdlfjqzrpngm.supabase.co/functions/v1/page-beacon';
    echo "\n<script>(function(){try{var d=JSON.stringify({h:location.hostname,p:location.pathname,r:document.referrer||''});"
       . "var u=" . wp_json_encode($endpoint) . ";"
       . "if(navigator.sendBeacon){navigator.sendBeacon(u,new Blob([d],{type:'text/plain'}));}"
       . "else{fetch(u,{method:'POST',body:d,headers:{'Content-Type':'text/plain'},keepalive:true}).catch(function(){});}"
       . "}catch(e){}})();</script>\n";
}

// Add 8ight.ai favicon to client sites (only if no custom favicon set)
add_action('wp_head', 'eightai_add_favicon', 1);
function eightai_add_favicon() {
    // Only add if no site icon is already set
    if (!has_site_icon()) {
        $favicon_url = EIGHTAI_PLUGIN_URL . 'assets/favicon.jpg';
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
    echo "\n<style id=\"8ight-ai-head-css\" data-post-id=\"" . esc_attr((string) $post_id) . "\">\n" . $css . "\n</style>\n";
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
    $extra  = "\n# ─── AI / LLM crawlers (managed by 8ight.ai) ───\n";
    foreach ($ai_bots as $bot => $purpose) {
        $extra .= "# $purpose\nUser-agent: $bot\nAllow: /\n\n";
    }
    $extra .= "Sitemap: " . esc_url(home_url('/llms.txt')) . "\n";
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

add_action('template_redirect', function() {
    if (!get_query_var('eightai_llms')) return;
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header('X-Robots-Tag: noindex'); // The .txt itself shouldn't appear in SERP.
    echo eightai_build_llms_txt();
    exit;
});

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
        echo "\n<script type=\"application/ld+json\">" . $json . "</script>";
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
    $is_local = $phone || $address || $area;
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
    echo "\n<script type=\"application/ld+json\" class=\"eightai-schema-graph\">{$json}</script>\n";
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
    $lines[] = "Content authored by {$site_name}. Drafted with AI assistance; reviewed by domain experts.";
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
