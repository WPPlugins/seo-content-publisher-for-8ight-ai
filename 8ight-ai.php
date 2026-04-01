<?php
/**
 * Plugin Name: SEO Content Publisher for 8ight.ai
 * Plugin URI: https://8ight.ai/wordpress-plugin/
 * Description: Connects your WordPress site to the 8ight.ai platform. Automatically publishes SEO-optimized content directly to your site.
 * Version: 1.0.2
 * Author: 8ight.ai
 * Author URI: https://8ight.ai
 * License: GPL v2 or later
 * Text Domain: seo-content-publisher-for-8ight-ai
 */

if (!defined('ABSPATH')) exit;

define('EIGHTAI_VERSION', '1.0.2');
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
                $new_cat = wp_insert_category(['cat_name' => sanitize_text_field($cat_name)]);
                if (!is_wp_error($new_cat)) $cat_ids[] = $new_cat;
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

    // Check if post with this slug already exists → update
    $existing = get_page_by_path($slug, OBJECT, 'post');

    $post_data = [
        'post_title'   => $title,
        'post_name'    => $slug,
        'post_content' => $content,
        'post_status'  => $status,
        'post_author'  => $author_id,
        'post_type'    => 'post',
        'post_category'=> $cat_ids,
        'tags_input'   => $tag_names,
    ];

    if ($post_date) {
        $post_data['post_date']     = $post_date;
        $post_data['post_date_gmt'] = get_gmt_from_date($post_date);
    }

    if ($existing) {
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

    // Featured image
    if (!empty($params['hero_image_url'])) {
        $image_id = eightai_upload_image(
            $params['hero_image_url'],
            $post_id,
            $params['hero_image_alt'] ?? $title
        );
        if ($image_id && !is_wp_error($image_id)) {
            set_post_thumbnail($post_id, $image_id);
        }
    }

    // Store 8ight meta
    update_post_meta($post_id, '_8ight_article_type', $params['article_type'] ?? '');
    update_post_meta($post_id, '_8ight_seo_score', intval($params['seo_score'] ?? 0));
    update_post_meta($post_id, '_8ight_word_count', intval($params['word_count'] ?? 0));
    update_post_meta($post_id, '_8ight_focus_keyword', $params['focus_keyword'] ?? '');
    update_post_meta($post_id, '_8ight_published_at', current_time('mysql'));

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
            .eightai-logo{font-size:24px;font-weight:800;color:#1877F2;letter-spacing:-1px;}
            .eightai-logo span{color:#0f172a;}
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
        <div class="eightai-logo">8ight<span>.AI</span></div>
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

      <!-- Ninja Banner -->
      <div style="text-align:center;margin-top:10px;margin-bottom:30px">
        <img src="<?php echo esc_url(EIGHTAI_PLUGIN_URL); ?>assets/ninja.jpg" alt="8ight.ai SEO Ninja" style="max-width:100%;border-radius:16px;" />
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
    $wp_admin_bar->add_node([
        'id'    => 'eightai-status',
        'title' => '8ight.AI ' . ($connected ? '✅' : '🥷'),
        'href'  => admin_url('options-general.php?page=8ight-ai'),
    ]);
}

// ============================================================
//  MARK AS CONNECTED WHEN PINGED
// ============================================================

add_action('rest_api_init', function() {
    // When 8ight.AI pings us, mark as connected
    add_filter('rest_pre_serve_request', function($served, $result, $request) {
        if (strpos($request->get_route(), '8ight-ai') !== false) {
            update_option('eightai_connected', 1);
        }
        return $served;
    }, 10, 3);
});
