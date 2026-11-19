<?php
/**
 * The optional site chat (1.13.0, 2026-11-05, Nadav; optional corner figure added in 1.13.1, 2026-11-12).
 *
 * A round bubble at the bottom corner of the site that opens a chat with the business's own
 * assistant, and turns a "yes, call me" into a callback request. Off unless /fix-settings turns it
 * on. State lives in the option eightai_site_chat:
 *   mode          off | preview | on     preview = only signed-in users who can edit posts see it
 *   bot_token     lo_ + 32 hex           the business's chat bot on the platform (public by design)
 *   name          the name in the chat header and on the bubble's label
 *   greeting      the small bubble that shows once per visit after a few seconds
 *   brand_color   #rrggbb for the bubble and the visitor's messages; text colour is chosen for 4.5:1
 *   avatar_url    https picture for the bubble (optional); without it the name's first letter
 *   phone         the call button and the fallback when a send fails
 *   services      the treatment list in the callback form (at most 12)
 *   quick_replies (1.13.2, optional) ready-made questions shown as buttons under the greeting (at most 4, 60 characters each)
 *   lead_key      the routing key the platform's lead door knows (client_key)
 *   consent_text  the wording next to the unticked consent box in the callback form (CASL)
 *   agency, approved_at   as for the article skin: an agency client goes "on" only with approved_at
 *   figure        (1.13.1, optional) an animated corner figure instead of the round bubble:
 *                 {poster (https image, required), avatar (https image for the chat header),
 *                  the media is COPIED into this site's media library when saved (webp, png, mp4, webm; 6 MB a file,
 *                  20 MB in all) and only the local URLs are stored and printed; replacing or clearing the figure
 *                  deletes the attachments the plugin imported,
 *                  width_desktop 100-220 (150), width_mobile 70-140 (100),
 *                  clips {idle, wave, think, celebrate}, each {webm, stacked} https media URLs}.
 *                 The clips are MEDIA files on a host the site owner chose (a webm with alpha for Chrome and
 *                 Firefox, a stacked H.264 mp4 for Safari and iOS); no code is ever loaded from them.
 *                 null / "" / [] removes the figure; leaving the key out keeps the stored one.
 *
 * The visitor's browser talks ONLY to this site (the 1.11.0 rule): the chat goes to
 * /wp-json/8ight-ai/v1/chat, which passes it server to server to the platform's chat service, and
 * the callback form goes through the EXISTING /lead relay. The bot token is read from the option
 * on the server, never from the request, so the route cannot be pointed at another bot.
 *
 * WordPress.org: the script and the stylesheet ship inside the plugin and are enqueued from it; the
 * settings reach the script through wp_add_inline_script. Nothing is loaded from a remote host.
 *
 * Caching: in mode "on" the page is the same for everyone (no nonce, no per-user value), so any page
 * cache may keep it. In mode "preview" the chat is printed only for signed-in editors, whose pages
 * page caches do not store; the page is also marked DONOTCACHEPAGE and no-store for them.
 */

if (!defined('ABSPATH')) exit;

// ---------------------------------------------------------------------------
//  State
// ---------------------------------------------------------------------------

function eightai_sc_clean_text($v, $max) {
    $v = is_string($v) ? trim(sanitize_text_field($v)) : '';
    return function_exists('mb_substr') ? mb_substr($v, 0, $max) : substr($v, 0, $max);
}

function eightai_sc_clean_services($v) {
    if (is_string($v)) $v = explode(',', $v);
    if (!is_array($v)) return [];
    $out = [];
    foreach ($v as $one) {
        $one = eightai_sc_clean_text($one, 80);
        if ($one !== '' && !in_array($one, $out, true)) $out[] = $one;
    }
    return array_slice($out, 0, 12);
}

/** 1.13.2: the ready-made questions under the greeting: at most 4, each at most 60 characters. */
function eightai_sc_clean_quick($v) {
    if (!is_array($v)) return [];
    $out = [];
    foreach ($v as $one) {
        $one = eightai_sc_clean_text($one, 60);
        if ($one !== '' && !in_array($one, $out, true)) $out[] = $one;
    }
    return array_slice($out, 0, 4);
}

/** WCAG contrast of the text colour $ink ('#ffffff' or '#111111') on the background #rrggbb. */
function eightai_sc_contrast($bg, $ink) {
    $lum = function ($hex) {
        $c = [];
        foreach ([1, 3, 5] as $i) {
            $v = hexdec(substr($hex, $i, 2)) / 255;
            $c[] = $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
        }
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    };
    $a = $lum($bg); $b = $lum($ink);
    return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
}

/** The text colour on the brand colour: white when it reads at 4.5:1, else near-black, else black.
 *  (Mid greys such as #777777 fail 4.5:1 with white and with #111111; black always clears it.) */
function eightai_sc_ink_on($bg) {
    foreach (['#ffffff', '#111111'] as $ink) if (eightai_sc_contrast($bg, $ink) >= 4.5) return $ink;
    return '#000000';
}

/** One https media URL (at most 2048 bytes), or '' when empty. Returns false when it is not acceptable. */
function eightai_sc_media_url($v) {
    if ($v === null || $v === '') return '';
    if (!is_string($v)) return false;
    $v = trim($v);
    if ($v === '') return '';
    if (strlen($v) > 2048 || preg_match('/[\s"\'<>\\\\`]/', $v)) return false;
    $p = wp_parse_url($v);
    if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])) return false;
    return $v;
}

/**
 * Validate the optional figure (1.13.1). Returns the clean array, null for "no figure", or WP_Error.
 * Strict on purpose: an unknown key, a wrong type or an out-of-range width is refused, not repaired.
 */
function eightai_sc_clean_figure($f) {
    if ($f === null || $f === false || $f === '' || $f === []) return null;
    if (is_object($f)) $f = json_decode(wp_json_encode($f), true);
    $bad = function ($m) { return new WP_Error('bad_site_chat', 'figure: ' . $m, ['status' => 400]); };
    if (!is_array($f)) return $bad('must be an object, or null to remove it.');
    $known = ['poster', 'avatar', 'width_desktop', 'width_mobile', 'clips'];
    foreach (array_keys($f) as $k) if (!in_array($k, $known, true)) return $bad('unknown field "' . $k . '".');
    $poster = eightai_sc_media_url($f['poster'] ?? '');
    if ($poster === false || $poster === '') return $bad('poster is required: an https address (at most 2048 characters).');
    $avatar = eightai_sc_media_url($f['avatar'] ?? '');
    if ($avatar === false) return $bad('avatar must be an https address (at most 2048 characters), or empty.');
    $w = [];
    foreach (['width_desktop' => [100, 220, 150], 'width_mobile' => [70, 140, 100]] as $k => $r) {
        if (!array_key_exists($k, $f) || $f[$k] === null || $f[$k] === '') { $w[$k] = $r[2]; continue; }
        if (!is_int($f[$k]) && !(is_string($f[$k]) && ctype_digit($f[$k]))) return $bad($k . ' must be a whole number.');
        $n = (int) $f[$k];
        if ($n < $r[0] || $n > $r[1]) return $bad($k . ' is ' . $r[0] . ' to ' . $r[1] . '.');
        $w[$k] = $n;
    }
    $clips = [];
    if (array_key_exists('clips', $f) && $f['clips'] !== null && $f['clips'] !== '' && $f['clips'] !== []) {
        if (!is_array($f['clips'])) return $bad('clips must be an object.');
        foreach ($f['clips'] as $name => $c) {
            if (!in_array($name, ['idle', 'wave', 'think', 'celebrate'], true)) return $bad('unknown clip "' . $name . '" (idle, wave, think, celebrate).');
            if (!is_array($c)) return $bad('clip ' . $name . ' must be an object {webm, stacked}.');
            foreach (array_keys($c) as $k) if ($k !== 'webm' && $k !== 'stacked') return $bad('clip ' . $name . ': unknown field "' . $k . '".');
            $one = [];
            foreach (['webm', 'stacked'] as $k) {
                $u = eightai_sc_media_url($c[$k] ?? '');
                if ($u === false) return $bad('clip ' . $name . ' ' . $k . ' must be an https address (at most 2048 characters).');
                if ($u !== '') $one[$k] = $u;
            }
            if ($one) $clips[$name] = $one;
        }
    }
    return ['poster' => $poster, 'avatar' => $avatar, 'width_desktop' => $w['width_desktop'], 'width_mobile' => $w['width_mobile'], 'clips' => $clips];
}

// ---------------------------------------------------------------------------
//  The figure's media is copied into this site's own media library (1.13.1)
// ---------------------------------------------------------------------------
// Why: the stacked clips are read back into a canvas, which needs same-origin media (or CORS headers a
// SiteGround host cannot send), and a visitor's browser then contacts no third-party host at all.
// The source address is used once, when /fix-settings saves the figure; the option keeps only this
// site's own URLs plus a map source address -> attachment id so a re-save never imports twice.

const EIGHTAI_SC_MEDIA_MAX_FILE  = 6291456;    //  6 MB per file
const EIGHTAI_SC_MEDIA_MAX_TOTAL = 20971520;   // 20 MB for the whole figure

function eightai_sc_media_mimes() {
    return ['image/webp' => 'webp', 'image/png' => 'png', 'video/mp4' => 'mp4', 'video/webm' => 'webm'];
}

/** The real mime type of a downloaded file (by content, not by its name), or ''. */
function eightai_sc_real_mime($path) {
    $m = '';
    if (function_exists('finfo_open')) {
        $fi = @finfo_open(FILEINFO_MIME_TYPE);
        if ($fi) $m = (string) @finfo_file($fi, $path);   // freed with $fi (finfo_close is deprecated in PHP 8.5)
    }
    if ($m === '' && function_exists('mime_content_type')) $m = (string) @mime_content_type($path);
    return strtolower($m);
}

/** Every attachment this plugin imported for the figure, from an option's figure array. */
function eightai_sc_import_ids($figure) {
    $ids = [];
    if (is_array($figure) && !empty($figure['imports']) && is_array($figure['imports'])) {
        foreach ($figure['imports'] as $id) $ids[(int) $id] = true;
    }
    return array_keys($ids);
}

/** Delete attachments, only ones that carry this plugin's marker. */
function eightai_sc_delete_imports($ids) {
    foreach ($ids as $id) {
        $id = (int) $id;
        if ($id > 0 && get_post_meta($id, '_eightai_sc_figure', true) === '1') wp_delete_attachment($id, true);
    }
}

/**
 * One source address -> a local attachment [id, url, bytes, new?] or WP_Error. Reuses $have[source] when
 * that attachment still exists. Same calls as eightai_upload_image(): download_url + media_handle_sideload, post 0.
 */
function eightai_sc_import_one($src, $have, $used) {
    $fail = function ($m) use ($src) { return new WP_Error('figure_import_failed', 'figure: could not import ' . $src . ' - ' . $m, ['status' => 400]); };
    // Already imported (the stored source) or a local URL handed back from a previous response.
    foreach ($have as $hsrc => $hid) {
        $hid = (int) $hid;
        if (!$hid || get_post_meta($hid, '_eightai_sc_figure', true) !== '1') continue;
        $local = wp_get_attachment_url($hid);
        if ($hsrc === $src || ($local && $local === $src)) {
            $f = get_attached_file($hid);
            return ['id' => $hid, 'url' => $local, 'bytes' => $f && file_exists($f) ? (int) filesize($f) : 0, 'new' => false, 'src' => $hsrc];
        }
    }
    if (!function_exists('download_url')) require_once ABSPATH . 'wp-admin/includes/file.php';
    if (!function_exists('media_handle_sideload')) {
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
    }
    $cap = function ($a) { $a['limit_response_size'] = EIGHTAI_SC_MEDIA_MAX_FILE + 1; return $a; };
    add_filter('http_request_args', $cap, 99);
    $tmp = download_url($src, 60);
    remove_filter('http_request_args', $cap, 99);
    if (is_wp_error($tmp)) return $fail($tmp->get_error_message());
    $bytes = (int) @filesize($tmp);
    $mime  = eightai_sc_real_mime($tmp);
    $exts  = eightai_sc_media_mimes();
    if ($bytes <= 0 || $bytes > EIGHTAI_SC_MEDIA_MAX_FILE) { wp_delete_file($tmp); return $fail('the file is larger than 6 MB.'); }
    if (!isset($exts[$mime])) { wp_delete_file($tmp); return $fail('the file type "' . $mime . '" is not allowed (webp, png, mp4, webm).'); }
    $base = sanitize_file_name(pathinfo((string) wp_parse_url($src, PHP_URL_PATH), PATHINFO_FILENAME));
    $name = ($base !== '' ? $base : 'figure') . '.' . $exts[$mime];     // the name always matches the real type
    $id = media_handle_sideload(['name' => $name, 'tmp_name' => $tmp], 0, '');
    if (is_wp_error($id)) { wp_delete_file($tmp); return $fail($id->get_error_message()); }
    update_post_meta($id, '_eightai_sc_figure', '1');
    $url = wp_get_attachment_url($id);
    if (!$url) { wp_delete_attachment($id, true); return $fail('the imported file has no address.'); }
    return ['id' => (int) $id, 'url' => $url, 'bytes' => $bytes, 'new' => true, 'src' => $src];
}

/**
 * Turn a validated figure (source addresses) into the stored figure (this site's own URLs + imports map).
 * Returns [stored, new_ids, drop_ids] or WP_Error; on error everything imported by this call is already gone.
 */
function eightai_sc_import_figure($clean, $oldFigure) {
    $have = (is_array($oldFigure) && !empty($oldFigure['imports']) && is_array($oldFigure['imports'])) ? $oldFigure['imports'] : [];
    $done = []; $new = []; $total = 0; $imports = [];
    $abort = function ($e) use (&$new) { eightai_sc_delete_imports($new); return $e; };
    $get = function ($src) use (&$done, &$new, &$total, &$imports, $have) {
        if ($src === '') return '';
        if (isset($done[$src])) return $done[$src]['url'];
        $r = eightai_sc_import_one($src, $have, $total);
        if (is_wp_error($r)) return $r;
        if ($r['new']) $new[] = $r['id'];
        $total += $r['bytes'];
        if ($total > EIGHTAI_SC_MEDIA_MAX_TOTAL) return new WP_Error('figure_import_failed', 'figure: the files together are larger than 20 MB.', ['status' => 400]);
        $done[$src] = $r; $imports[$r['src']] = $r['id'];
        return $r['url'];
    };
    $out = ['width_desktop' => $clean['width_desktop'], 'width_mobile' => $clean['width_mobile'], 'clips' => []];
    foreach (['poster', 'avatar'] as $k) {
        $u = $get($clean[$k]); if (is_wp_error($u)) return $abort($u); $out[$k] = $u;
    }
    foreach ($clean['clips'] as $name => $c) {
        foreach ($c as $k => $src) {
            $u = $get($src); if (is_wp_error($u)) return $abort($u);
            $out['clips'][$name][$k] = $u;
        }
    }
    $out['imports'] = $imports;
    $drop = array_values(array_diff(eightai_sc_import_ids($oldFigure), array_values($imports)));
    return [$out, $new, $drop];
}

/** The stored state when the chat may render on this site at all, else null. */
function eightai_sc_state() {
    $o = get_option('eightai_site_chat');
    if (!is_array($o) || empty($o['mode']) || !in_array($o['mode'], ['preview', 'on'], true)) return null;
    if (empty($o['bot_token']) || !preg_match('/^lo_[0-9a-f]{32}$/', $o['bot_token'])) return null;
    if ($o['mode'] === 'on' && !empty($o['agency']) && empty($o['approved_at'])) return null;
    return $o;
}

/** What /health and /fix-settings report: small on purpose, no token, no texts. */
function eightai_sc_public_state() {
    $o = get_option('eightai_site_chat');
    if (!is_array($o) || empty($o['mode'])) return null;
    return [
        'mode'      => $o['mode'],
        'active'    => eightai_sc_state() !== null,
        'has_token' => !empty($o['bot_token']),
        'name'      => $o['name'] ?? '',
    ] + (!empty($o['figure']) ? ['figure' => [   // 1.13.1: the key exists only when a figure is set; this site's own URLs
        'poster' => (string) ($o['figure']['poster'] ?? ''),
        'clips'  => array_keys((array) ($o['figure']['clips'] ?? [])),
    ]] : []);
}

/**
 * Save from /fix-settings. null / false / "off" turns it off. A field left out keeps its stored
 * value. Returns the public state, or WP_Error (nothing changes then).
 */
function eightai_sc_save($raw) {
    if ($raw === null || $raw === false || $raw === '' || $raw === 'off' || $raw === []) {
        $was = get_option('eightai_site_chat');
        delete_option('eightai_site_chat');
        if (is_array($was)) eightai_sc_delete_imports(eightai_sc_import_ids($was['figure'] ?? null));
        return null;
    }
    if (is_object($raw)) $raw = json_decode(wp_json_encode($raw), true);
    if (!is_array($raw)) return new WP_Error('bad_site_chat', 'site_chat must be an object, or null to turn it off.', ['status' => 400]);
    $old  = get_option('eightai_site_chat');
    $old  = is_array($old) ? $old : [];
    $mode = $raw['mode'] ?? ($old['mode'] ?? 'off');
    if (!in_array($mode, ['off', 'preview', 'on'], true)) {
        return new WP_Error('bad_site_chat', 'mode is off, preview or on.', ['status' => 400]);
    }
    if ($mode === 'off') { delete_option('eightai_site_chat'); eightai_sc_delete_imports(eightai_sc_import_ids($old['figure'] ?? null)); return null; }

    $pick = function ($k, $max) use ($raw, $old) {
        return eightai_sc_clean_text(array_key_exists($k, $raw) ? $raw[$k] : ($old[$k] ?? ''), $max);
    };
    $token = strtolower($pick('bot_token', 40));
    $name  = $pick('name', 60);
    $greet = $pick('greeting', 200);
    $color = strtolower($pick('brand_color', 7));
    $avatar = array_key_exists('avatar_url', $raw) ? (is_string($raw['avatar_url']) ? trim($raw['avatar_url']) : '') : (string) ($old['avatar_url'] ?? '');
    $phone = $pick('phone', 40);
    $key   = $pick('lead_key', 40);
    $consent = $pick('consent_text', 300);

    if (!preg_match('/^lo_[0-9a-f]{32}$/', $token)) {
        return new WP_Error('bad_site_chat', 'bot_token is "lo_" and 32 lower-case hex characters.', ['status' => 400]);
    }
    if ($name === '') return new WP_Error('bad_site_chat', 'name is required (at most 60 characters).', ['status' => 400]);
    if ($color === '') $color = '#1f2328';
    if (!preg_match('/^#[0-9a-f]{6}$/', $color)) {
        return new WP_Error('bad_site_chat', 'brand_color is #rrggbb.', ['status' => 400]);
    }
    if ($avatar !== '') {
        $p = wp_parse_url($avatar);
        if (strlen($avatar) > 300 || !is_array($p) || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || preg_match('/[\s"\'<>]/', $avatar)) {
            return new WP_Error('bad_site_chat', 'avatar_url must be an https address (at most 300 characters), or "" for none.', ['status' => 400]);
        }
    }
    $digits = strlen(preg_replace('/\D/', '', $phone));
    if ($phone !== '' && ($digits < 10 || $digits > 15)) {
        return new WP_Error('bad_site_chat', 'phone needs 10 to 15 digits, or "" for none.', ['status' => 400]);
    }
    if ($key !== '' && !preg_match('/^[a-z0-9_-]{1,40}$/', $key)) {
        return new WP_Error('bad_site_chat', 'lead_key is lower-case letters, digits, - and _ (at most 40), or "".', ['status' => 400]);
    }
    if ($consent === '') {
        return new WP_Error('bad_site_chat', 'consent_text is required: it is the wording next to the unticked box in the callback form.', ['status' => 400]);
    }
    $services = array_key_exists('services', $raw) ? eightai_sc_clean_services($raw['services']) : ($old['services'] ?? []);
    $quick = array_key_exists('quick_replies', $raw) ? eightai_sc_clean_quick($raw['quick_replies']) : (isset($old['quick_replies']) && is_array($old['quick_replies']) ? $old['quick_replies'] : []);

    $agency   = array_key_exists('agency', $raw) ? (bool) $raw['agency'] : !empty($old['agency']);
    $approved = array_key_exists('approved_at', $raw) ? (string) $raw['approved_at'] : (string) ($old['approved_at'] ?? '');
    if ($approved !== '' && strtotime($approved) === false) {
        return new WP_Error('bad_site_chat', 'approved_at must be a date.', ['status' => 400]);
    }
    if ($mode === 'on' && $agency && $approved === '') {
        return new WP_Error('approval_required', 'This is an agency client: mode "on" needs approved_at (the date the client approved the chat). Use mode "preview" until then.', ['status' => 400]);
    }
    // 1.13.1: the optional figure. Key absent = keep the stored one; null / "" / [] = remove it.
    // A changed figure is checked first, then copied into the media library; any failure refuses the save and the old option stays.
    $figure = !empty($old['figure']) ? $old['figure'] : null; $newIds = []; $dropIds = [];
    if (array_key_exists('figure', $raw)) {
        $clean = eightai_sc_clean_figure($raw['figure']);
        if (is_wp_error($clean)) return $clean;
        $dropIds = eightai_sc_import_ids($old['figure'] ?? null);
        $figure = null;
        if ($clean) {
            $imp = eightai_sc_import_figure($clean, $old['figure'] ?? null);
            if (is_wp_error($imp)) return $imp;
            list($figure, $newIds, $dropIds) = $imp;
        }
    }
    $save = [
        'mode' => $mode, 'bot_token' => $token, 'name' => $name, 'greeting' => $greet, 'brand_color' => $color,
        'avatar_url' => $avatar, 'phone' => $phone, 'services' => $services, 'lead_key' => $key,
        'consent_text' => $consent, 'agency' => $agency, 'approved_at' => $approved, 'updated_at' => gmdate('c'),
    ];
    if ($figure) $save['figure'] = $figure;
    if ($quick) $save['quick_replies'] = $quick;
    update_option('eightai_site_chat', $save, true);
    eightai_sc_delete_imports($dropIds);   // only after the new option is stored: the plugin's own earlier imports that are no longer used
    return eightai_sc_public_state();
}

// ---------------------------------------------------------------------------
//  When it shows
// ---------------------------------------------------------------------------

/** The state when this request is a front-end page that shows the chat; else null. */
function eightai_sc_for_request() {
    static $memo = false;
    if ($memo !== false) return $memo;
    $s = eightai_sc_state();
    if ($s && (is_admin() || is_feed() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) || is_embed())) $s = null;
    if ($s && function_exists('is_customize_preview') && is_customize_preview()) $s = null;
    if ($s && function_exists('amp_is_request') && amp_is_request()) $s = null;   // AMP drops the script
    if ($s && ($GLOBALS['pagenow'] ?? '') === 'wp-login.php') $s = null;
    if ($s && $s['mode'] === 'preview' && !current_user_can('edit_posts')) $s = null;
    return $memo = $s;
}

// A page an editor sees in preview must never be stored by a page cache.
add_action('template_redirect', function () {
    $s = eightai_sc_for_request();
    if (!$s || $s['mode'] !== 'preview') return;
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    if (function_exists('nocache_headers')) nocache_headers();
}, 1);

add_action('wp_enqueue_scripts', function () {
    $s = eightai_sc_for_request();
    if (!$s) return;
    wp_enqueue_style('eightai-site-chat', EIGHTAI_PLUGIN_URL . 'assets/site-chat.css', [], EIGHTAI_VERSION);
    wp_enqueue_script('eightai-site-chat', EIGHTAI_PLUGIN_URL . 'assets/site-chat.js', [], EIGHTAI_VERSION, ['in_footer' => true, 'strategy' => 'defer']);
    $color = $s['brand_color'] ?? '#1f2328';
    $cfg = [
        'name'     => (string) ($s['name'] ?? ''),
        'greeting' => (string) ($s['greeting'] ?? ''),
        'color'    => $color,
        'ink'      => eightai_sc_ink_on($color),
        'avatar'   => (string) ($s['avatar_url'] ?? ''),
        'phone'    => (string) ($s['phone'] ?? ''),
        'services' => array_values($s['services'] ?? []),
        'quick'    => array_values(isset($s['quick_replies']) && is_array($s['quick_replies']) ? $s['quick_replies'] : []),
        'leadKey'  => (string) ($s['lead_key'] ?? ''),
        'consent'  => (string) ($s['consent_text'] ?? ''),
        'chat'     => wp_make_link_relative(rest_url(eightai_public_ns() . '/chat')),
        'lead'     => wp_make_link_relative(rest_url(eightai_public_ns() . '/lead')),
        'rtl'      => function_exists('is_rtl') ? (bool) is_rtl() : false,
        // Only in preview (never cached): lets the relay see which editor is previewing.
        'nonce'    => ($s['mode'] === 'preview' && function_exists('wp_create_nonce')) ? wp_create_nonce('wp_rest') : '',
    ];
    // 1.13.1: only when a figure is stored; without one the config is exactly what 1.13.0 printed.
    if (!empty($s['figure']) && is_array($s['figure'])) {
        $f = $s['figure'];
        $cfg['figure'] = [   // this site's own URLs (imported on save): the visitor's browser contacts no other host
            'poster' => (string) ($f['poster'] ?? ''),
            'avatar' => (string) ($f['avatar'] ?? ''),
            'wd'     => (int) ($f['width_desktop'] ?? 150),
            'wm'     => (int) ($f['width_mobile'] ?? 100),
            'clips'  => !empty($f['clips']) ? (object) $f['clips'] : new stdClass(),
        ];
    }
    wp_add_inline_script('eightai-site-chat', 'window.e8scConfig=' . wp_json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
}, 20);

// ---------------------------------------------------------------------------
//  The chat relay (server to server, fixed destination)
// ---------------------------------------------------------------------------

function eightai_sc_reply($message, $code = 200, $cta = null, $call = null) {
    $r = new WP_REST_Response(['message' => (string) $message, 'cta' => $cta, 'call' => $call], $code);
    $r->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    $r->header('Pragma', 'no-cache');
    return $r;
}

function eightai_relay_chat(WP_REST_Request $request) {
    $o = eightai_sc_state();
    if (!$o) return eightai_sc_reply('The chat is not available.', 404);
    if ($o['mode'] === 'preview' && !current_user_can('edit_posts')) return eightai_sc_reply('The chat is not available.', 403);

    $body = (string) $request->get_body();
    if ($body === '' || strlen($body) > 32768) return eightai_sc_reply('That message is too long.', 400);
    $in = json_decode($body, true);
    if (!is_array($in) || !isset($in['messages']) || !is_array($in['messages'])) return eightai_sc_reply('Bad request.', 400);

    $sid = isset($in['session_id']) ? (string) $in['session_id'] : '';
    if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $sid)) return eightai_sc_reply('Bad request.', 400);
    $msgs = [];
    foreach (array_slice($in['messages'], -24) as $m) {
        if (!is_array($m) || !isset($m['role'], $m['content']) || !is_string($m['content'])) continue;
        if ($m['role'] !== 'user' && $m['role'] !== 'assistant') continue;
        $c = function_exists('mb_substr') ? mb_substr($m['content'], 0, 2000) : substr($m['content'], 0, 2000);
        if (trim($c) === '') continue;
        $msgs[] = ['role' => $m['role'], 'content' => $c];
    }
    if (!$msgs || end($msgs)['role'] !== 'user') return eightai_sc_reply('Bad request.', 400);
    $page = isset($in['source_page']) && is_string($in['source_page']) ? substr(esc_url_raw($in['source_page']), 0, 300) : '';

    // One visitor, one budget. The platform limits per address too, but it sees this server's
    // address on a relayed call, so the limit that tells visitors apart has to be kept here.
    $vh  = eightai_visitor_headers();
    $key = 'e8sc_rl_' . md5($vh['X-8ight-Visitor-IP'] ?? 'unknown');
    $n   = (int) get_transient($key);
    if ($n >= 30) return eightai_sc_reply('I need a short break. Please try again in a few minutes.', 429);
    set_transient($key, $n + 1, 600);

    $r = wp_remote_post(eightai_edge_url('customer-chat'), [
        'timeout'     => 30,
        'redirection' => 0,
        'headers'     => array_merge($vh, ['Content-Type' => 'application/json']),
        'body'        => wp_json_encode([
            'bot_token'   => $o['bot_token'],   // from the option, never from the request
            'session_id'  => $sid,
            'messages'    => $msgs,
            'source_page' => $page,
        ]),
    ]);
    if (is_wp_error($r) || (int) wp_remote_retrieve_response_code($r) !== 200) {
        return eightai_sc_reply('The chat is not available right now.', 502);
    }
    $d = json_decode((string) wp_remote_retrieve_body($r), true);
    if (!is_array($d) || !isset($d['message']) || !is_string($d['message']) || trim($d['message']) === '') {
        return eightai_sc_reply('The chat is not available right now.', 502);
    }
    // Only the text of a button goes back; the address behind it is never passed to the browser
    // (the call button uses this site's own stored phone number).
    $label = function ($x) {
        if (!is_array($x) || !isset($x['text']) || !is_string($x['text'])) return null;
        $t = eightai_sc_clean_text($x['text'], 60);
        return $t === '' ? null : ['text' => $t];
    };
    $msg = function_exists('mb_substr') ? mb_substr($d['message'], 0, 4000) : substr($d['message'], 0, 4000);
    return eightai_sc_reply($msg, 200, $label($d['cta'] ?? null), $label($d['call'] ?? null));
}
