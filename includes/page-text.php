<?php
/**
 * Public page reader (1.15.3, 2026-11-22).
 *
 * Some hosts turn away the platform's crawler before WordPress runs, so the website assistant cannot learn
 * what the site says. These two read-only routes let the platform read, through the plugin, what any
 * visitor can already read:
 *
 *  GET /page-text?id=<post id>   (authenticated)
 *     One public page per call. The site asks for the page's own address the way a signed-out visitor
 *     does (no cookies, no login) and returns the status, content type, final address and the HTML.
 *     When the host does not let the site reach itself (no answer, 502 or 504), the page content is
 *     rendered from the database instead and the answer says so ("source": "database").
 *     Refused with a 4xx: an id that is not a published page of a public post type, a page with a
 *     password, a page marked noindex (by the site, the SEO plugin or this plugin).
 *
 *  GET /page-text/robots         (authenticated)
 *     robots.txt as this site serves it, so the platform's crawl rule still applies.
 *
 * Nothing is written: no option, no transient, no log line. Nothing recursive: one page, at most three
 * redirects on this site's own host.
 */

if (!defined('ABSPATH')) exit;

const EIGHTAI_PT_MAX_HTML   = 716800;    // 700 KB of HTML in one answer
const EIGHTAI_PT_MAX_FETCH  = 4194304;   // never pull more than 4 MB from the page
const EIGHTAI_PT_MAX_ROBOTS = 102400;
const EIGHTAI_PT_TIMEOUT    = 10;
const EIGHTAI_PT_REDIRECTS  = 3;

/** The post types a visitor can open: the list /audit uses, and only types WordPress shows on the front end. */
function eightai_pt_types() {
    $types = array_diff(get_post_types(['public' => true]), ['attachment', 'elementor_library', 'e-floating-buttons', 'e-landing-page']);
    return array_values(array_filter($types, 'is_post_type_viewable'));
}

function eightai_pt_refuse($code, $message, $status, $reason = '') {
    $data = ['status' => $status];
    if ($reason !== '') $data['reason'] = $reason;
    return new WP_Error($code, $message, $data);
}

/** Does "noindex" (or "none") appear in a robots value such as "noindex, follow"? */
function eightai_pt_robots_value_noindex($value) {
    return (bool) preg_match('~(^|[\s,])(noindex|none)([\s,]|$)~i', (string) $value);
}

/**
 * Is this page marked noindex in the database? Returns who says so, or ''.
 * Covers the site switch, this plugin's own settings, Yoast SEO, Rank Math, All in One SEO,
 * The SEO Framework and SEOPress. The live page is checked again after it is fetched.
 */
function eightai_pt_noindex_db($post, $path) {
    if ((string) get_option('blog_public') === '0') return 'site';
    $id = (int) $post->ID; $type = $post->post_type;

    // this plugin
    if (get_post_meta($id, '_8ight_noindex', true)) return 'plugin';
    $sp = function_exists('eightai_sp_option') ? eightai_sp_option() : null;
    if ($sp && !empty($sp['items'][(string) $id]['noindex'])) return 'plugin';
    $sm = function_exists('eightai_seom_option') ? eightai_seom_option() : null;
    if ($sm && function_exists('eightai_seom_path')) {
        $key = eightai_seom_path((string) $path);
        if ($key !== '' && !empty($sm['items'][$key]['noindex'])) return 'plugin';
    }

    // Yoast SEO: '1' noindex, '2' index, anything else follows the post type's default
    $y = (string) get_post_meta($id, '_yoast_wpseo_meta-robots-noindex', true);
    if ($y === '1') return 'yoast';
    if ($y !== '2' && defined('WPSEO_VERSION')) {
        $o = get_option('wpseo_titles');
        if (is_array($o) && !empty($o['noindex-' . $type])) return 'yoast';
    }

    // Rank Math: the page's own list, else the post type's default when one is set
    $rm = get_post_meta($id, 'rank_math_robots', true);
    if (is_array($rm) && $rm) {
        if (in_array('noindex', $rm, true)) return 'rank-math';
    } elseif (defined('RANK_MATH_VERSION')) {
        $o = get_option('rank-math-options-titles');
        if (is_array($o) && !empty($o['pt_' . $type . '_custom_robots']) && in_array('noindex', (array) ($o['pt_' . $type . '_robots'] ?? []), true)) return 'rank-math';
    }

    // The SEO Framework: above 0 noindex, below 0 index, 0 follows the site settings
    $t = (int) get_post_meta($id, '_genesis_noindex', true);
    if ($t > 0) return 'the-seo-framework';
    if ($t === 0 && defined('THE_SEO_FRAMEWORK_VERSION')) {
        $o = get_option(defined('THE_SEO_FRAMEWORK_SITE_OPTIONS') ? THE_SEO_FRAMEWORK_SITE_OPTIONS : 'autodescription-site-settings');
        if (is_array($o)) {
            if (!empty($o['site_noindex'])) return 'the-seo-framework';
            if (!empty($o['noindex_post_types'][$type])) return 'the-seo-framework';
            if (!empty($o['homepage_noindex']) && get_option('show_on_front') === 'page' && (int) get_option('page_on_front') === $id) return 'the-seo-framework';
        }
    }

    // SEOPress
    if ((string) get_post_meta($id, '_seopress_robots_index', true) === 'yes') return 'seopress';

    // All in One SEO keeps its page settings in its own table
    if (defined('AIOSEO_VERSION')) {
        global $wpdb;
        $table = $wpdb->prefix . 'aioseo_posts';
        $was = $wpdb->suppress_errors(true);
        $row = $wpdb->get_row($wpdb->prepare("SELECT robots_default, robots_noindex FROM `{$table}` WHERE post_id = %d LIMIT 1", $id));  // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- the table name is the site's own prefix; read only
        $wpdb->suppress_errors($was);
        if ($row && (string) $row->robots_default === '0' && (string) $row->robots_noindex === '1') return 'aioseo';
    }
    return '';
}

/** Does the fetched page itself say noindex, in its X-Robots-Tag header or in a robots meta tag? */
function eightai_pt_noindex_live($response, $html) {
    $h = wp_remote_retrieve_header($response, 'x-robots-tag');
    foreach ((array) $h as $v) {
        // "googlebot: noindex" names one crawler; any noindex is reason enough to stay out.
        if (eightai_pt_robots_value_noindex(preg_replace('~^[a-z0-9_-]+\s*:~i', '', trim((string) $v)))) return true;
    }
    if (preg_match_all('~<meta\b[^>]*>~i', substr((string) $html, 0, 300000), $m)) {
        foreach ($m[0] as $tag) {
            if (!preg_match('~\bname\s*=\s*["\']?\s*robots\b~i', $tag)) continue;
            if (preg_match('~\bcontent\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $tag, $c)) {
                $val = ($c[1] ?? '') . ($c[2] ?? '') . ($c[3] ?? '');
                if (eightai_pt_robots_value_noindex($val)) return true;
            }
        }
    }
    return false;
}

/** This site's host and its www twin, lower case. */
function eightai_pt_hosts() {
    $h = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    if ($h === '') return [];
    $twin = strpos($h, 'www.') === 0 ? substr($h, 4) : 'www.' . $h;
    return [$h, $twin];
}

function eightai_pt_own_url($url) {
    $u = wp_parse_url((string) $url);
    if (!is_array($u) || empty($u['host']) || empty($u['scheme'])) return false;
    if (!in_array(strtolower($u['scheme']), ['http', 'https'], true)) return false;
    if (isset($u['user']) || isset($u['pass'])) return false;
    return in_array(strtolower($u['host']), eightai_pt_hosts(), true);
}

/** Cut to a byte limit and keep the text valid UTF-8, so the JSON answer never fails on half a character. */
function eightai_pt_clip($text, $max, &$truncated) {
    $text = (string) $text;
    $truncated = strlen($text) > $max;
    if ($truncated) $text = substr($text, 0, $max);
    if (function_exists('mb_scrub')) return mb_scrub($text, 'UTF-8');
    if (function_exists('mb_convert_encoding')) return mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    return (string) preg_replace('~[\x80-\xFF]~', '', $text);
}

/**
 * Ask for one address of this site as a signed-out visitor. Redirects are followed by hand, and only while
 * they stay on this site's own host.
 * Returns ['response' => ..., 'url' => final address, 'redirects' => n] or ['error' => message]
 * or ['offsite' => address, 'status' => 3xx, 'url' => ..., 'redirects' => n] or ['loop' => true, 'status' => 3xx, ...].
 */
function eightai_pt_fetch($url) {
    $hops = 0;
    while (true) {
        $r = wp_remote_get($url, [
            'timeout'             => EIGHTAI_PT_TIMEOUT,
            'redirection'         => 0,
            'cookies'             => [],
            'headers'             => ['Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.5'],
            'limit_response_size' => EIGHTAI_PT_MAX_FETCH,
            /** This filter is documented in wp-includes/class-wp-http-streams.php */
            'sslverify'           => apply_filters('https_local_ssl_verify', false),  // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter for a site's request to itself
        ]);
        if (is_wp_error($r)) return ['error' => $r->get_error_message(), 'url' => $url, 'redirects' => $hops];
        $code = (int) wp_remote_retrieve_response_code($r);
        $loc = wp_remote_retrieve_header($r, 'location');
        if (is_array($loc)) $loc = (string) reset($loc);
        if (in_array($code, [301, 302, 303, 307, 308], true) && $loc !== '') {
            $next = WP_Http::make_absolute_url($loc, $url);
            if (!eightai_pt_own_url($next)) return ['offsite' => (string) $next, 'status' => $code, 'url' => $url, 'redirects' => $hops];
            if (++$hops > EIGHTAI_PT_REDIRECTS) return ['loop' => true, 'status' => $code, 'url' => $url, 'redirects' => $hops - 1];
            $url = $next;
            continue;
        }
        return ['response' => $r, 'url' => $url, 'redirects' => $hops];
    }
}

/**
 * Plugins that show a published page to members only. With one of them active the database copy of a page
 * may hold text a visitor never sees, so the database fallback is not used.
 */
function eightai_pt_members_plugin() {
    if (defined('MEPR_VERSION')) return 'memberpress';
    if (defined('RCP_PLUGIN_VERSION')) return 'restrict-content';
    if (defined('PMPRO_VERSION')) return 'paid-memberships-pro';
    if (defined('LEARNDASH_VERSION')) return 'learndash';
    if (defined('WS_PLUGIN__S2MEMBER_VERSION')) return 's2member';
    if (defined('WPMEM_VERSION')) return 'wp-members';
    if (defined('MEMBERFUL_VERSION')) return 'memberful';
    if (defined('UM_VERSION') || defined('ultimatemember_version')) return 'ultimate-member';
    if (defined('SWPM_VERSION') || class_exists('SimpleWpMembership', false)) return 'simple-membership';
    if (class_exists('WC_Memberships', false)) return 'woocommerce-memberships';
    if (class_exists('MemberMouse', false)) return 'membermouse';
    if (class_exists('Members_Plugin', false)) return 'members';
    if (defined('WISHLISTMEMBER_VERSION') || class_exists('WishListMember', false)) return 'wishlist-member';
    if (function_exists('content_control') || defined('JP_CONTENT_CONTROL_VERSION')) return 'content-control';
    if (function_exists('tutor') || defined('LLMS_VERSION') || defined('LP_PLUGIN_FILE')) return 'course-plugin';
    return '';
}

/** The page content from the database, rendered the way WordPress's own REST API renders it for a signed-out reader. */
function eightai_pt_from_database($p) {
    $keep = isset($GLOBALS['post']) ? $GLOBALS['post'] : null;
    $GLOBALS['post'] = $p;                           // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- set and restored below, as the core posts controller does
    setup_postdata($p);
    /** This filter is documented in wp-includes/post-template.php */
    $content = (string) apply_filters('the_content', $p->post_content);  // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter
    $title = esc_html(wp_strip_all_tags(get_the_title($p)));
    $GLOBALS['post'] = $keep;                        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
    if ($keep) setup_postdata($keep); else wp_reset_postdata();
    return '<!doctype html><html><head><meta charset="utf-8"><title>' . $title . '</title></head><body><h1>' . $title . '</h1>' . $content . '</body></html>';
}

function eightai_pt_answer($data) {
    $res = rest_ensure_response($data);
    $res->header('Cache-Control', 'no-store, private');   // never kept by a page cache in front of the site
    return $res;
}

function eightai_pt_page($request) {
    $raw = $request->get_param('id');
    if (!is_scalar($raw) || !preg_match('/^[1-9][0-9]{0,18}$/', (string) $raw)) {
        return eightai_pt_refuse('bad_id', 'Give one post id: /page-text?id=123', 400);
    }
    $post = get_post((int) $raw);
    if (!$post) return eightai_pt_refuse('not_found', 'No page with this id.', 404);

    // Only what a signed-out visitor can open. The order runs from the widest refusal to the narrowest.
    if (!in_array($post->post_type, eightai_pt_types(), true)) return eightai_pt_refuse('not_public', 'This id is not a public page.', 403, 'type');
    if ($post->post_status !== 'publish') return eightai_pt_refuse('not_public', 'This page is not published.', 403, 'status');
    if ((string) $post->post_password !== '') return eightai_pt_refuse('not_public', 'This page has a password.', 403, 'password');

    $url = get_permalink($post);
    if (!$url || !eightai_pt_own_url($url)) return eightai_pt_refuse('not_public', 'This page has no address on this site.', 403, 'address');
    $path = (string) wp_parse_url($url, PHP_URL_PATH);
    $by = eightai_pt_noindex_db($post, $path);
    if ($by !== '') return eightai_pt_refuse('noindex', 'This page is marked noindex.', 403, 'noindex:' . $by);

    $out = [
        'ok' => true, 'id' => (int) $post->ID, 'type' => $post->post_type, 'url' => $url,
        'modified' => get_post_modified_time('c', true, $post),
    ];
    $f = eightai_pt_fetch($url);

    if (isset($f['offsite'])) {
        // The public is sent to another site; that site is not ours to read.
        return eightai_pt_answer($out + ['source' => 'live', 'fallback' => false, 'status' => (int) $f['status'], 'content_type' => '',
            'final_url' => $f['url'], 'redirects' => (int) $f['redirects'], 'redirect_offsite' => $f['offsite'], 'bytes' => 0, 'truncated' => false, 'html' => '']);
    }

    if (isset($f['loop'])) {
        // Visitors are sent round and round; there is no page to read.
        return eightai_pt_answer($out + ['source' => 'live', 'fallback' => false, 'status' => (int) $f['status'], 'content_type' => '',
            'final_url' => $f['url'], 'redirects' => (int) $f['redirects'], 'too_many_redirects' => true, 'bytes' => 0, 'truncated' => false, 'html' => '']);
    }

    $status = 0; $why = '';
    if (isset($f['error'])) {
        $why = 'no_answer';
    } else {
        $status = (int) wp_remote_retrieve_response_code($f['response']);
        if ($status === 502 || $status === 504) $why = 'gateway_' . $status;
    }

    if ($why !== '') {
        // The host did not let the site reach itself. A gateway error comes from the server in front of
        // WordPress, not from the page, so the published content in the database is what visitors get.
        $members = eightai_pt_members_plugin();
        if ($members !== '' || get_current_user_id() !== 0) {
            return eightai_pt_refuse('unreachable', 'The site could not reach its own page, and the database copy is not used on this site.', 502,
                $members !== '' ? 'members:' . $members : 'signed_in');
        }
        $trunc = false;
        $html = eightai_pt_clip(eightai_pt_from_database($post), EIGHTAI_PT_MAX_HTML, $trunc);
        return eightai_pt_answer($out + ['source' => 'database', 'fallback' => true, 'fallback_reason' => $why,
            'fetch_error' => isset($f['error']) ? substr((string) $f['error'], 0, 200) : '', 'status' => $status,
            'content_type' => 'text/html; charset=utf-8', 'final_url' => $url, 'redirects' => (int) $f['redirects'],
            'bytes' => strlen($html), 'truncated' => $trunc, 'html' => $html,
            'note' => 'Rendered from the database: the page content only, without the theme header, footer or widgets.']);
    }

    $ctype = wp_remote_retrieve_header($f['response'], 'content-type');
    if (is_array($ctype)) $ctype = (string) reset($ctype);
    $body = (string) wp_remote_retrieve_body($f['response']);
    $is_html = (bool) preg_match('~^\s*(text/html|application/xhtml\+xml)\b~i', (string) $ctype);
    if ($status === 200 && $is_html && eightai_pt_noindex_live($f['response'], $body)) {
        return eightai_pt_refuse('noindex', 'This page is marked noindex.', 403, 'noindex:page');
    }
    $trunc = false;
    // Only a page that answered 200 with HTML is passed on; anything else is reported by its status alone.
    $html = ($status === 200 && $is_html) ? eightai_pt_clip($body, EIGHTAI_PT_MAX_HTML, $trunc) : '';
    return eightai_pt_answer($out + ['source' => 'live', 'fallback' => false, 'status' => $status, 'content_type' => (string) $ctype,
        'final_url' => $f['url'], 'redirects' => (int) $f['redirects'], 'bytes' => strlen($html), 'truncated' => $trunc, 'html' => $html]);
}

/** robots.txt as this site serves it: the file on disk when there is one, else WordPress's own with every plugin's lines. */
function eightai_pt_robots($request) {
    $file = ABSPATH . 'robots.txt';
    $public = (string) get_option('blog_public') !== '0';
    if (is_file($file) && is_readable($file)) {
        $robots = (string) file_get_contents($file, false, null, 0, EIGHTAI_PT_MAX_ROBOTS + 1);
        $from = 'file';
    } else {
        $robots = "User-agent: *\n" . ($public ? "Disallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n" : "Disallow: /\n");
        /** This filter is documented in wp-includes/functions.php */
        $robots = (string) apply_filters('robots_txt', $robots, $public);  // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter
        $from = 'wordpress';
    }
    $trunc = false;
    $robots = eightai_pt_clip($robots, EIGHTAI_PT_MAX_ROBOTS, $trunc);
    return eightai_pt_answer(['ok' => true, 'robots_from' => $from, 'blog_public' => $public ? 1 : 0, 'url' => home_url('/robots.txt'),
        'bytes' => strlen($robots), 'truncated' => $trunc, 'robots' => $robots]);
}
