<?php
/**
 * Search and AI visibility tools (1.15.0, 2026-11-19).
 *
 * Four small things the platform uses to see and improve how a site is found:
 *
 *  1. Crawler visit counts (option eightai_bot_log; on unless /fix-settings {"bot_log": false}).
 *     When a known search or AI crawler asks this site for a page, robots.txt or llms.txt, one
 *     counter for that crawler and that day goes up. Counts only: no address, no visitor data,
 *     nothing about people. 35 days are kept. A page cache answers many crawler requests before
 *     WordPress runs, so the numbers are a floor, not a total; robots.txt requests are the
 *     reliable part.
 *
 *  2. GET /bot-check (authenticated): this site asks for its own home page with each crawler's
 *     user agent and reports the status and size, plus what robots.txt says to that crawler.
 *     It shows a block made by a security plugin or by robots.txt. A firewall in front of the
 *     server is checked from outside, by the platform.
 *
 *  3. GET /audit (authenticated): the public pages of the site from the database (address, type,
 *     title, date, word count, internal links found in the content) and the term archives with
 *     their post counts. Read only.
 *
 *  4. Related links (option eightai_internal_links; off unless /fix-settings sets it):
 *     {"internal_links": {"heading": "Related", "items": {"/service/x/": [{"url": "/service/y/", "text": "..."}]}}}
 *     On those addresses a short list of links to other pages of THIS site is printed after the
 *     page content. Plain HTML, printed while the page is shown; no post is edited. null clears it.
 */

if (!defined('ABSPATH')) exit;

const EIGHTAI_GEO_LOG_DAYS = 35;
const EIGHTAI_GEO_LINKS_MAX_PATHS = 300;
const EIGHTAI_GEO_LINKS_MAX_PER_PATH = 8;

/** token in the user agent => [name, kind, robots.txt token]. Order matters: the first match wins. */
function eightai_geo_bots() {
    return [
        'oai-searchbot'     => ['OAI-SearchBot', 'ai_search', 'OAI-SearchBot'],
        'chatgpt-user'      => ['ChatGPT-User', 'ai_user', 'ChatGPT-User'],
        'gptbot'            => ['GPTBot', 'ai_training', 'GPTBot'],
        'claude-searchbot'  => ['Claude-SearchBot', 'ai_search', 'Claude-SearchBot'],
        'claude-user'       => ['Claude-User', 'ai_user', 'Claude-User'],
        'claudebot'         => ['ClaudeBot', 'ai_training', 'ClaudeBot'],
        'perplexity-user'   => ['Perplexity-User', 'ai_user', 'Perplexity-User'],
        'perplexitybot'     => ['PerplexityBot', 'ai_search', 'PerplexityBot'],
        'google-extended'   => ['Google-Extended', 'ai_training', 'Google-Extended'],
        'googlebot'         => ['Googlebot', 'search', 'Googlebot'],
        'bingbot'           => ['Bingbot', 'search', 'bingbot'],
        'applebot'          => ['Applebot', 'search', 'Applebot'],
        'duckduckbot'       => ['DuckDuckBot', 'search', 'DuckDuckBot'],
        'meta-externalagent' => ['Meta-ExternalAgent', 'ai_training', 'Meta-ExternalAgent'],
        'amazonbot'         => ['Amazonbot', 'ai_training', 'Amazonbot'],
        'ccbot'             => ['CCBot', 'ai_training', 'CCBot'],
        'bytespider'        => ['Bytespider', 'ai_training', 'Bytespider'],
    ];
}

/** The crawler name for a user agent, or ''. The user agent is only compared, never stored. */
function eightai_geo_bot_name($ua) {
    $ua = strtolower((string) $ua);
    if ($ua === '') return '';
    foreach (eightai_geo_bots() as $token => $b) {
        if (strpos($ua, $token) !== false) return $b[0];
    }
    return '';
}

function eightai_geo_log_on() {
    return get_option('eightai_bot_log_off') !== '1';
}

/** One more visit for this crawler today. $what is page | robots | llms. */
function eightai_geo_count($what) {
    static $done = false;
    if ($done || !eightai_geo_log_on()) return;
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) wp_unslash($_SERVER['HTTP_USER_AGENT']) : '';  // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with a fixed list only
    $bot = eightai_geo_bot_name($ua);
    if ($bot === '') return;
    $done = true;
    $log = get_option('eightai_bot_log');
    if (!is_array($log)) $log = [];
    $day = gmdate('Y-m-d');
    if (!isset($log[$day]) || !is_array($log[$day])) $log[$day] = [];
    if (!isset($log[$day][$bot]) || !is_array($log[$day][$bot])) $log[$day][$bot] = ['page' => 0, 'robots' => 0, 'llms' => 0];
    if (!in_array($what, ['page', 'robots', 'llms'], true)) $what = 'page';
    $log[$day][$bot][$what] = (int) ($log[$day][$bot][$what] ?? 0) + 1;
    if (count($log) > EIGHTAI_GEO_LOG_DAYS) {
        ksort($log);
        $log = array_slice($log, -EIGHTAI_GEO_LOG_DAYS, null, true);
    }
    update_option('eightai_bot_log', $log, false);
}

// Counted on init, before any plugin or theme can answer the request and stop. Front-end GET requests only;
// the site's own /bot-check requests (marked e8check) are left out.
add_action('init', function () {
    if (is_admin() || (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'GET')) return;
    if ((defined('DOING_CRON') && DOING_CRON) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) || (defined('WP_CLI') && WP_CLI)) return;
    if (isset($_GET['e8check'])) return;  // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence only
    $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';  // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- classified, never stored
    $path = strtolower((string) strtok($uri, '?#'));
    if ($path === '' || preg_match('~/(wp-json|wp-admin|wp-login\.php|wp-cron\.php|xmlrpc\.php|feed)(/|$)~', $path)) return;
    if (preg_match('~\.(css|js|map|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|mp4|webm|pdf|xml|json)$~', $path)) return;
    $what = 'page';
    if (preg_match('~/robots\.txt$~', $path)) $what = 'robots';
    elseif (preg_match('~/llms\.txt$~', $path)) $what = 'llms';
    eightai_geo_count($what);
}, 0);

/** What /health reports: the last 35 days of counts, or null when the log is off or empty. */
function eightai_geo_log_state() {
    if (!eightai_geo_log_on()) return ['on' => false];
    $log = get_option('eightai_bot_log');
    return ['on' => true, 'days' => is_array($log) ? $log : [], 'note' => 'A page cache answers many crawler requests before WordPress runs; these counts are a floor.'];
}

// ---------------------------------------------------------------------------
//  robots.txt, read the way a crawler reads it
// ---------------------------------------------------------------------------

/** Is "/" allowed for this robots.txt token? Longest matching rule wins; Allow wins a tie. */
function eightai_geo_robots_allows($robots, $token) {
    $groups = []; $agents = []; $in_rules = false;
    foreach (preg_split('/\r\n|\r|\n/', (string) $robots) as $line) {
        $line = trim(preg_replace('/#.*/', '', $line));
        if ($line === '' || strpos($line, ':') === false) continue;
        list($k, $v) = array_map('trim', explode(':', $line, 2));
        $k = strtolower($k);
        if ($k === 'user-agent') {
            if ($in_rules) { $agents = []; $in_rules = false; }
            $agents[] = strtolower($v);
            foreach ($agents as $a) if (!isset($groups[$a])) $groups[$a] = [];
        } elseif ($k === 'allow' || $k === 'disallow') {
            $in_rules = true;
            foreach ($agents as $a) $groups[$a][] = [$k, $v];
        }
    }
    $t = strtolower($token);
    $rules = isset($groups[$t]) ? $groups[$t] : (isset($groups['*']) ? $groups['*'] : []);
    $group = isset($groups[$t]) ? $token : (isset($groups['*']) ? '*' : '');
    $best = -1; $allow = true;
    foreach ($rules as $r) {
        if ($r[1] === '') continue;                       // "Disallow:" with nothing = allow all
        if (strpos('/', rtrim($r[1], '*')) !== 0 && rtrim($r[1], '*') !== '/') continue;   // only rules that cover "/"
        $len = strlen($r[1]);
        if ($len > $best || ($len === $best && $r[0] === 'allow')) { $best = $len; $allow = ($r[0] === 'allow'); }
    }
    return ['allowed' => $allow, 'group' => $group];
}

function eightai_geo_bot_check($request) {
    $home = home_url('/');
    // robots.txt as this site serves it: the file on disk when there is one, else WordPress's own with every plugin's lines.
    $file = ABSPATH . 'robots.txt';
    if (is_readable($file)) {
        $robots = (string) file_get_contents($file); $robots_from = 'file';
    } else {
        $public = (bool) get_option('blog_public');
        $robots = "User-agent: *\n" . ($public ? "Disallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n" : "Disallow: /\n");
        $robots = (string) apply_filters('robots_txt', $robots, $public); $robots_from = 'wordpress';
    }
    $uas = [
        'browser'          => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36',
        'OAI-SearchBot'    => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot',
        'ChatGPT-User'     => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot',
        'Claude-SearchBot' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Claude-SearchBot/1.0; +https://www.anthropic.com)',
        'PerplexityBot'    => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)',
        'Googlebot'        => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
        'bingbot'          => 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
    ];
    $out = []; $base = 0;
    foreach ($uas as $name => $ua) {
        $r = wp_remote_get(add_query_arg('e8check', (string) wp_rand(1000, 9999999), $home), ['timeout' => 12, 'redirection' => 3, 'user-agent' => $ua, 'headers' => ['Accept' => 'text/html']]);
        if (is_wp_error($r)) { $out[$name] = ['status' => 0, 'error' => $r->get_error_message()]; continue; }
        $body = (string) wp_remote_retrieve_body($r);
        $text = strlen(trim(wp_strip_all_tags($body)));
        if ($name === 'browser') $base = $text;
        $row = ['status' => (int) wp_remote_retrieve_response_code($r), 'bytes' => strlen($body), 'text_bytes' => $text];
        if ($name !== 'browser') {
            $row['same_as_browser'] = ($row['status'] === 200 && $base > 0 && $text >= 0.7 * $base);
            $row['robots'] = eightai_geo_robots_allows($robots, $name);
        }
        $out[$name] = $row;
    }
    $all = ['GPTBot', 'ClaudeBot', 'Claude-User', 'Perplexity-User', 'Google-Extended'];
    $more = [];
    foreach ($all as $t) $more[$t] = eightai_geo_robots_allows($robots, $t);
    return rest_ensure_response([
        'home' => $home, 'robots_from' => $robots_from, 'robots_bytes' => strlen($robots), 'fetches' => $out, 'robots_only' => $more,
        'note' => 'Asked from this server. A firewall or CDN in front of the server treats outside requests differently; check from outside too.',
    ]);
}

// ---------------------------------------------------------------------------
//  The audit: what is on this site, from the database
// ---------------------------------------------------------------------------

function eightai_geo_audit($request) {
    $limit  = max(1, min(200, (int) ($request->get_param('limit') ?: 100)));
    $offset = max(0, (int) $request->get_param('offset'));
    $types = array_values(array_diff(get_post_types(['public' => true]), ['attachment', 'elementor_library', 'e-floating-buttons', 'e-landing-page']));
    $q = new WP_Query([
        'post_type' => $types, 'post_status' => 'publish', 'posts_per_page' => $limit, 'offset' => $offset,
        'orderby' => 'ID', 'order' => 'ASC', 'no_found_rows' => false, 'ignore_sticky_posts' => true,
    ]);
    $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    $rows = [];
    foreach ($q->posts as $p) {
        $links = [];
        if (preg_match_all('~<a\s[^>]*href=["\']([^"\'#]+)["\']~i', (string) $p->post_content, $m)) {
            foreach ($m[1] as $href) {
                $u = wp_parse_url($href);
                if (!is_array($u)) continue;
                $h = strtolower($u['host'] ?? $host);
                if ($h !== $host || empty($u['path'])) continue;
                $links[rtrim($u['path'], '/') . '/'] = true;
                if (count($links) >= 60) break;
            }
        }
        $rows[] = [
            'id' => (int) $p->ID, 'type' => $p->post_type,
            'path' => (string) wp_parse_url(get_permalink($p), PHP_URL_PATH),
            'title' => get_the_title($p),
            'modified' => get_post_modified_time('c', true, $p),
            'words' => str_word_count(wp_strip_all_tags((string) $p->post_content)),
            'links_out' => array_keys($links),
            'noindex' => (get_post_meta($p->ID, '_yoast_wpseo_meta-robots-noindex', true) === '1')
                || in_array('noindex', (array) get_post_meta($p->ID, 'rank_math_robots', true), true),
            'ours' => (bool) preg_match('~\bdata-(?:8ight|sb)=["\']article-wrap["\']~', (string) $p->post_content),
        ];
    }
    $out = ['total' => (int) $q->found_posts, 'offset' => $offset, 'limit' => $limit, 'post_types' => $types, 'items' => $rows];
    if ($offset === 0) {
        $terms = [];
        foreach (get_taxonomies(['public' => true]) as $tax) {
            $list = get_terms(['taxonomy' => $tax, 'hide_empty' => false, 'number' => 200]);
            if (is_wp_error($list)) continue;
            foreach ($list as $t) {
                $link = get_term_link($t);
                if (is_wp_error($link)) continue;
                $terms[] = ['taxonomy' => $tax, 'name' => $t->name, 'path' => (string) wp_parse_url($link, PHP_URL_PATH), 'posts' => (int) $t->count];
            }
        }
        $out['terms'] = $terms;
        $out['seo_plugin'] = defined('WPSEO_VERSION') ? 'yoast' : (defined('RANK_MATH_VERSION') ? 'rank-math' : (defined('AIOSEO_VERSION') ? 'aioseo' : (defined('THE_SEO_FRAMEWORK_VERSION') ? 'the-seo-framework' : 'none')));
        $out['blog_public'] = (int) get_option('blog_public');
        $out['note'] = 'From the database. Pages drawn by a page builder or theme template may hold their text and links outside post content.';
    }
    return rest_ensure_response($out);
}

// ---------------------------------------------------------------------------
//  Related links after the content
// ---------------------------------------------------------------------------

function eightai_geo_links_option() {
    $o = get_option('eightai_internal_links');
    return (is_array($o) && !empty($o['items']) && is_array($o['items'])) ? $o : null;
}

function eightai_geo_links_state() {
    $o = eightai_geo_links_option();
    if (!$o) return null;
    $n = 0; foreach ($o['items'] as $l) $n += count($l);
    return ['paths' => count($o['items']), 'links' => $n, 'heading' => $o['heading'] ?? '', 'updated_at' => $o['updated_at'] ?? null];
}

function eightai_geo_links_save($raw) {
    if ($raw === null || $raw === false || $raw === '' || $raw === 'off' || $raw === []) {
        delete_option('eightai_internal_links');
        return null;
    }
    if (is_object($raw)) $raw = json_decode(wp_json_encode($raw), true);
    $bad = function ($m) { return new WP_Error('bad_internal_links', 'internal_links: ' . $m, ['status' => 400]); };
    if (!is_array($raw) || !isset($raw['items']) || !is_array($raw['items'])) return $bad('needs {"items": {"/path/": [{"url": "/other/", "text": "..."}]}}, or null to clear it.');
    if (count($raw['items']) > EIGHTAI_GEO_LINKS_MAX_PATHS) return $bad('at most ' . EIGHTAI_GEO_LINKS_MAX_PATHS . ' addresses.');
    $heading = isset($raw['heading']) && is_string($raw['heading']) ? sanitize_text_field($raw['heading']) : 'Related';
    if ($heading === '' || strlen($heading) > 60) return $bad('heading is 1 to 60 characters.');
    $items = [];
    foreach ($raw['items'] as $path => $links) {
        $p = function_exists('eightai_seom_path') ? eightai_seom_path(is_string($path) ? $path : '') : '';
        if ($p === '') return $bad('"' . (is_string($path) ? substr($path, 0, 80) : '?') . '" is not a path on this site.');
        if (!is_array($links)) return $bad($p . ' must be a list of links.');
        $clean = [];
        foreach ($links as $l) {
            if (!is_array($l)) return $bad($p . ': each link is {"url": "/path/", "text": "..."}.');
            $u = eightai_seom_path(isset($l['url']) && is_string($l['url']) ? $l['url'] : '');
            $t = isset($l['text']) && is_string($l['text']) ? sanitize_text_field($l['text']) : '';
            if ($u === '') return $bad($p . ': a link url must be a path on this site, starting with "/".');
            if ($t === '' || strlen($t) > 90) return $bad($p . ': link text is 1 to 90 characters.');
            if ($u === $p) continue;                              // a page does not link to itself
            $clean[$u] = ['url' => $u, 'text' => $t];
        }
        if (count($clean) > EIGHTAI_GEO_LINKS_MAX_PER_PATH) return $bad($p . ': at most ' . EIGHTAI_GEO_LINKS_MAX_PER_PATH . ' links.');
        if ($clean) $items[$p] = array_values($clean);
    }
    if (!$items) { delete_option('eightai_internal_links'); return null; }
    update_option('eightai_internal_links', ['heading' => $heading, 'items' => $items, 'updated_at' => gmdate('c')], true);
    return eightai_geo_links_state();
}

/** The request's own path as a stored key, or ''. */
function eightai_geo_request_path() {
    if (!function_exists('eightai_seom_path')) return '';
    $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';  // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with stored keys only
    return eightai_seom_path((string) strtok($uri, '?#'));
}

add_filter('the_content', function ($content) {
    static $printed = false;
    if ($printed || is_admin() || is_feed() || !is_singular() || !in_the_loop() || !is_main_query()) return $content;
    $o = eightai_geo_links_option();
    if (!$o) return $content;
    $path = eightai_geo_request_path();
    if ($path === '' || empty($o['items'][$path])) return $content;
    $printed = true;
    $html = '<nav class="e8-related-links" aria-label="' . esc_attr($o['heading']) . '"><h2 class="e8-related-links-h">' . esc_html($o['heading']) . '</h2><ul>';
    foreach ($o['items'][$path] as $l) {
        $html .= '<li><a href="' . esc_url(home_url($l['url'])) . '">' . esc_html($l['text']) . '</a></li>';
    }
    return $content . $html . '</ul></nav>';
}, 30);

// ---------------------------------------------------------------------------
//  Breadcrumbs: one trail, shown on the page and described in JSON-LD, always the same
// ---------------------------------------------------------------------------
// Off unless /fix-settings {"breadcrumbs": {"visible": true|false, "schema": true|false}}; null clears it.
// Turn "schema" on only where the SEO plugin or the theme prints no BreadcrumbList of its own.

function eightai_geo_bc_option() {
    $o = get_option('eightai_breadcrumbs');
    return (is_array($o) && (!empty($o['visible']) || !empty($o['schema']))) ? $o : null;
}

function eightai_geo_bc_save($raw) {
    if ($raw === null || $raw === false || $raw === '' || $raw === 'off' || $raw === []) { delete_option('eightai_breadcrumbs'); return null; }
    if (is_object($raw)) $raw = json_decode(wp_json_encode($raw), true);
    if (!is_array($raw)) return new WP_Error('bad_breadcrumbs', 'breadcrumbs is {"visible": true|false, "schema": true|false}, or null.', ['status' => 400]);
    foreach (array_keys($raw) as $k) {
        if ($k !== 'visible' && $k !== 'schema') return new WP_Error('bad_breadcrumbs', 'breadcrumbs: unknown field "' . $k . '".', ['status' => 400]);
    }
    $v = !empty($raw['visible']); $s = !empty($raw['schema']);
    if (!$v && !$s) { delete_option('eightai_breadcrumbs'); return null; }
    update_option('eightai_breadcrumbs', ['visible' => $v, 'schema' => $s, 'updated_at' => gmdate('c')], true);
    return eightai_geo_bc_option();
}

/** The trail for the page being shown: [[name, url], ...] from the home page to this page; [] when there is none. */
function eightai_geo_bc_trail() {
    static $memo = null;
    if ($memo !== null) return $memo;
    $memo = [];
    if (is_admin() || is_feed() || !is_singular() || is_front_page()) return $memo;
    $post = get_post(get_queried_object_id());
    if (!$post || $post->post_status !== 'publish') return $memo;
    $trail = [[__('Home', 'default'), home_url('/')]];
    if ($post->post_type === 'page') {
        foreach (array_reverse(get_post_ancestors($post)) as $aid) $trail[] = [get_the_title($aid), get_permalink($aid)];
    } elseif ($post->post_type === 'post') {
        $blog = (int) get_option('page_for_posts');
        if ($blog) $trail[] = [get_the_title($blog), get_permalink($blog)];
    } else {
        $pto = get_post_type_object($post->post_type);
        $arch = ($pto && !empty($pto->has_archive)) ? get_post_type_archive_link($post->post_type) : '';
        if ($arch) $trail[] = [$pto->labels->name, $arch];
    }
    $trail[] = [get_the_title($post), get_permalink($post)];
    foreach ($trail as $t) { if (trim(wp_strip_all_tags((string) $t[0])) === '' || !$t[1]) return $memo; }
    if (count($trail) < 2) return $memo;
    $memo = $trail;
    return $memo;
}

add_action('wp_head', function () {
    $o = eightai_geo_bc_option();
    if (!$o || empty($o['schema'])) return;
    $trail = eightai_geo_bc_trail();
    if (!$trail) return;
    $items = [];
    foreach ($trail as $i => $t) {
        $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => wp_strip_all_tags((string) $t[0]), 'item' => $t[1]];
    }
    echo '<script type="application/ld+json">' . wp_json_encode(['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON, tags hex-encoded
}, 6);

add_filter('the_content', function ($content) {
    static $printed = false;
    if ($printed || !is_singular() || !in_the_loop() || !is_main_query()) return $content;
    $o = eightai_geo_bc_option();
    if (!$o || empty($o['visible'])) return $content;
    $trail = eightai_geo_bc_trail();
    if (!$trail) return $content;
    $printed = true;
    $last = count($trail) - 1; $parts = [];
    foreach ($trail as $i => $t) {
        $name = esc_html(wp_strip_all_tags((string) $t[0]));
        $parts[] = $i === $last ? '<span aria-current="page">' . $name . '</span>' : '<a href="' . esc_url($t[1]) . '">' . $name . '</a>';
    }
    return '<nav class="e8-breadcrumbs" aria-label="Breadcrumb" style="font-size:.875em;margin:0 0 1em">' . implode(' <span aria-hidden="true">&rsaquo;</span> ', $parts) . '</nav>' . $content;
}, 9);
