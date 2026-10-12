<?php
/**
 * Google "Preferred source" button (1.9.0, 2026-10-11, Nadav).
 *
 * Google lets a reader pick a site as a preferred source; its articles then show up
 * more in Top Stories and carry a "preferred" badge in AI Mode and AI Overviews for
 * that reader. Google's standard button is two lines: publisher.js in the head and an
 * element with the attribute google-add-preferred-source-btn where the button goes.
 * https://developers.google.com/search/docs/appearance/preferred-sources
 *
 * Google renders the button on any site, but it only works for a site that appears
 * in its source preferences tool, which needs a signed-in check. So this stays off
 * until the platform turns it on for a site somebody checked: mode "on" needs
 * eligible_checked_at.
 *
 * Render-time only. Nothing is written into any post: the button is added after the
 * stored body when a single post is shown (the_content, priority 40, after the audio
 * host at 20 and the article skin at 30), and optionally once in the site footer.
 * At most one button per placement, so never more than two on a page.
 *
 * State lives in the option eightai_preferred_source:
 *   mode                off | preview | on    preview = only users who can edit posts see it
 *   theme               light | dark          to match the site (Google's default is light)
 *   lang                "" = the site language; or one of Google's codes (en, fr-CA, iw ...)
 *   placement           post | footer | both  post = after the body of every single post
 *   eligible_checked_at the date somebody saw the site in Google's tool (needed for "on")
 *   agency              true for a white-label agency client: "on" also needs approved_at
 *   approved_at         when the agency's client approved it
 *
 * Output carries no vendor name of ours: the wrapper class is ps-cta.
 */

if (!defined('ABSPATH')) exit;

/** The language codes Google's button accepts (Google's own list, 2026-10-11). */
function eightai_ps_google_langs() {
    return ['ar','bg','bn','cs','da','de','el','en','en-GB','es','es-419','et','fil','fr','fr-CA','gu','hi','hr',
            'hu','id','it','iw','ja','kn','ko','lt','lv','ml','mr','ms','nl','no','pa','pl','pt-BR','pt-PT','ro',
            'ru','sk','sl','sv','ta','te','th','tr','uk','ur','vi','zh-CN','zh-HK','zh-TW'];
}

/**
 * The site's WordPress locale as one of Google's codes, or "" (then the button follows
 * the reader's browser). Google spells Hebrew "iw", not "he".
 */
function eightai_ps_lang_from_locale($locale) {
    $locale = str_replace('_', '-', (string) $locale);
    $langs  = eightai_ps_google_langs();
    $map = ['he' => 'iw', 'nb' => 'no', 'nn' => 'no', 'tl' => 'fil', 'zh-SG' => 'zh-CN'];
    if (isset($map[$locale])) return $map[$locale];
    if (in_array($locale, $langs, true)) return $locale;
    $two = strtolower(substr($locale, 0, strpos($locale . '-', '-')));
    if (isset($map[$two])) return $map[$two];
    if ($two === 'es') return $locale === 'es-ES' ? 'es' : 'es-419';
    if ($two === 'pt') return $locale === 'pt-PT' ? 'pt-PT' : 'pt-BR';
    if ($two === 'zh') return 'zh-CN';
    return in_array($two, $langs, true) ? $two : '';
}

// ---------------------------------------------------------------------------
//  State
// ---------------------------------------------------------------------------

/** The stored state, cleaned, or null when the button is off or not allowed. */
function eightai_ps_state() {
    $o = get_option('eightai_preferred_source');
    if (!is_array($o) || empty($o['mode']) || !in_array($o['mode'], ['preview', 'on'], true)) return null;
    if ($o['mode'] === 'on' && empty($o['eligible_checked_at'])) return null;
    if ($o['mode'] === 'on' && !empty($o['agency']) && empty($o['approved_at'])) return null;
    $o['theme']     = (($o['theme'] ?? '') === 'dark') ? 'dark' : 'light';
    $o['placement'] = in_array($o['placement'] ?? '', ['post', 'footer', 'both'], true) ? $o['placement'] : 'post';
    $o['lang']      = in_array($o['lang'] ?? '', eightai_ps_google_langs(), true) ? $o['lang'] : '';
    return $o;
}

/** What /health and /fix-settings report. */
function eightai_ps_public_state() {
    $o = get_option('eightai_preferred_source');
    if (!is_array($o) || empty($o['mode'])) return null;
    $s = eightai_ps_state();
    return [
        'mode'                => $o['mode'],
        'theme'               => $o['theme'] ?? 'light',
        'lang'                => $o['lang'] ?? '',
        'lang_used'           => $s ? eightai_ps_lang($s) : null,
        'placement'           => $o['placement'] ?? 'post',
        'eligible_checked_at' => $o['eligible_checked_at'] ?? null,
        'agency'              => !empty($o['agency']),
        'approved_at'         => $o['approved_at'] ?? null,
        'active'              => $s !== null,
        'updated_at'          => $o['updated_at'] ?? null,
    ];
}

/**
 * Save from /fix-settings. null / false / "off" turns it off. Returns the public state,
 * or WP_Error when the request cannot be honoured (nothing changes then).
 */
function eightai_ps_save($raw) {
    if ($raw === null || $raw === false || $raw === '' || $raw === 'off' || $raw === []) {
        delete_option('eightai_preferred_source');
        return null;
    }
    if (is_object($raw)) $raw = json_decode(wp_json_encode($raw), true);
    if (!is_array($raw)) return new WP_Error('bad_preferred_source', 'preferred_source must be an object, or null to turn it off.', ['status' => 400]);
    $old  = get_option('eightai_preferred_source');
    $old  = is_array($old) ? $old : [];
    $pick = function ($k, $def = '') use ($raw, $old) { return array_key_exists($k, $raw) ? $raw[$k] : ($old[$k] ?? $def); };

    $mode = (string) $pick('mode', 'off');
    if (!in_array($mode, ['off', 'preview', 'on'], true)) {
        return new WP_Error('bad_preferred_source', 'mode is off, preview or on.', ['status' => 400]);
    }
    if ($mode === 'off') { delete_option('eightai_preferred_source'); return null; }
    $theme = (string) $pick('theme', 'light');
    if (!in_array($theme, ['light', 'dark'], true)) {
        return new WP_Error('bad_preferred_source', 'theme is light or dark.', ['status' => 400]);
    }
    $lang = (string) $pick('lang', '');
    if ($lang === 'he') $lang = 'iw';   // Google's code for Hebrew
    if ($lang !== '' && !in_array($lang, eightai_ps_google_langs(), true)) {
        return new WP_Error('bad_preferred_source', 'lang must be empty (the site language) or one of Google\'s codes: ' . implode(', ', eightai_ps_google_langs()), ['status' => 400]);
    }
    $placement = (string) $pick('placement', 'post');
    if (!in_array($placement, ['post', 'footer', 'both'], true)) {
        return new WP_Error('bad_preferred_source', 'placement is post, footer or both.', ['status' => 400]);
    }
    $checked  = (string) $pick('eligible_checked_at', '');
    $agency   = (bool) $pick('agency', false);   // stays an agency site until a call says otherwise
    $approved = (string) $pick('approved_at', '');
    foreach (['eligible_checked_at' => $checked, 'approved_at' => $approved] as $k => $v) {
        if ($v !== '' && strtotime($v) === false) {
            return new WP_Error('bad_preferred_source', $k . ' must be a date.', ['status' => 400]);
        }
    }
    if ($mode === 'on' && $checked === '') {
        return new WP_Error('eligibility_required', 'Mode "on" needs eligible_checked_at: the date somebody found this site in Google\'s source preferences tool. Use mode "preview" until then.', ['status' => 400]);
    }
    if ($mode === 'on' && $agency && $approved === '') {
        return new WP_Error('approval_required', 'This is an agency client: mode "on" needs approved_at (the date the client approved it). Use mode "preview" until then.', ['status' => 400]);
    }
    update_option('eightai_preferred_source', [
        'mode' => $mode, 'theme' => $theme, 'lang' => $lang, 'placement' => $placement,
        'eligible_checked_at' => $checked, 'agency' => $agency, 'approved_at' => $approved,
        'updated_at' => gmdate('c'),
    ], true);
    return eightai_ps_public_state();
}

// ---------------------------------------------------------------------------
//  When and how it renders
// ---------------------------------------------------------------------------

/** The language the button is given: the override, else the site language. */
function eightai_ps_lang(array $s) {
    if (!empty($s['lang'])) return $s['lang'];
    return eightai_ps_lang_from_locale(function_exists('determine_locale') ? determine_locale() : get_locale());
}

/** The state if this front-end request may show the button at all; otherwise null. */
function eightai_ps_for_request() {
    static $memo = false;
    if ($memo !== false) return $memo;
    $s = eightai_ps_state();
    if ($s && (is_admin() || is_feed() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) || is_embed())) $s = null;
    if ($s && function_exists('amp_is_request') && amp_is_request()) $s = null;   // AMP drops third-party scripts
    if ($s && $s['mode'] === 'preview' && !current_user_can('edit_posts')) $s = null;
    return $memo = $s;
}

function eightai_ps_wants($where) {
    $s = eightai_ps_for_request();
    if (!$s) return false;
    if ($where === 'post') return in_array($s['placement'], ['post', 'both'], true) && is_singular('post');
    return in_array($s['placement'], ['footer', 'both'], true);
}

/** The button markup. Public so a theme that prints post_content itself can call it. */
function eightai_preferred_source_button($where = 'post') {
    static $printed = [];
    $s = eightai_ps_for_request();
    if (!$s || !empty($printed[$where])) return '';
    $printed[$where] = true;
    $lang = eightai_ps_lang($s);
    return "\n" . '<div class="ps-cta ps-cta-' . esc_attr($where) . '"><div google-add-preferred-source-btn data-theme="'
        . esc_attr($s['theme']) . '"' . ($lang !== '' ? ' data-lang="' . esc_attr($lang) . '"' : '') . '></div></div>' . "\n";
}

add_action('wp_head', function () {
    if (!eightai_ps_wants('post') && !eightai_ps_wants('footer')) return;
    // Google's loader, as its documentation gives it, plus a reserved height so the page
    // does not jump when the button paints.
    echo "\n<script async src=\"https://news.google.com/swg/js/v1/publisher.js\"></script>\n";
    echo "<style id=\"ps-cta-css\">.ps-cta{max-width:728px;margin:28px auto;min-height:40px;clear:both}"
       . ".ps-cta-footer{margin:16px auto;text-align:center}.ps-cta-footer [google-add-preferred-source-btn]{display:inline-block}</style>\n";
}, 20);

add_filter('the_content', 'eightai_ps_content', 40);   // after wpautop (10), the audio host (20), the skin (30)
function eightai_ps_content($content) {
    if (!eightai_ps_wants('post')) return $content;
    // The main post of the page only: not a related-posts widget or an excerpt run
    // through the_content inside the same request.
    if (!in_the_loop() || !is_main_query() || get_the_ID() !== get_queried_object_id()) return $content;
    return $content . eightai_preferred_source_button('post');
}

add_action('wp_footer', function () {
    if (eightai_ps_wants('footer')) echo eightai_preferred_source_button('footer');
}, 5);
