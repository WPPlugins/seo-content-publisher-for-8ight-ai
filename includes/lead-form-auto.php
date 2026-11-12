<?php
/**
 * The callback form at the end of our articles (1.12.0, 2026-11-05, Nadav).
 *
 * Founder, 2026-11-05: the clinics need leads more than anything, so every article this plugin
 * published ends with the callback form. It is added while the page is drawn: post_content stays
 * byte for byte as stored (a published article is never rewritten by a machine), and the only
 * thing written to the database is the one option set through /fix-settings.
 *
 * Off unless the option says otherwise. State lives in the option eightai_lead_form_auto:
 *   mode         off | preview | on      preview = only users who can edit posts see it
 *   heading      the line above the form (plain text)
 *   note         the sentence under the heading (plain text)
 *   phone        printed as "Or call ..." under the button, and named when a send fails
 *   services     the "What do you need?" list; none = no list
 *   key          the routing key the platform's lead door knows (client_key), or ""
 *   accent       #rrggbb for the button and focus line on a site without a skin; the skin's own
 *                colours win where a skin is on. Refused when white text on it is not readable.
 *   agency, approved_at   as for the article skin: an agency client goes "on" only with approved_at
 *
 * Where it prints: single posts this plugin published (the article wrap in the body, or the
 * _8ight_published_at mark), never the owner's own posts, pages, feeds, the REST API or AMP. It sits
 * inside the article, just before the related reading box when there is one, else at the article's
 * end. The markup is the [8ight_lead_form] renderer itself, so the fields, the site's own relay
 * (/wp-json/8ight-ai/v1/lead) and the honeypot are the ones already shipped.
 *
 * Two ways in, one form: the_content (priority 45, the main post only, once per request), and for
 * a theme that prints the body without the_content, a pass over the finished page that adds the
 * form only when the page does not carry it yet.
 *
 * Output carries no vendor name: classes are e8lf-*, as the shortcode's.
 */

if (!defined('ABSPATH')) exit;

// ---------------------------------------------------------------------------
//  State
// ---------------------------------------------------------------------------

/** Names for the list, cleaned: plain text, no commas (the renderer splits on them), at most 12. */
function eightai_lfa_clean_services($v) {
    if (is_string($v)) $v = explode(',', $v);
    if (!is_array($v)) return [];
    $out = [];
    foreach ($v as $one) {
        if (!is_string($one)) continue;
        $one = trim(str_replace(',', ' ', sanitize_text_field($one)));
        $one = function_exists('mb_substr') ? mb_substr($one, 0, 80) : substr($one, 0, 80);
        if ($one !== '' && !in_array($one, $out, true)) $out[] = $one;
    }
    return array_slice($out, 0, 12);
}

/** WCAG contrast of white text on #rrggbb. */
function eightai_lfa_white_contrast($hex) {
    $c = [];
    foreach ([1, 3, 5] as $i) {
        $v = hexdec(substr($hex, $i, 2)) / 255;
        $c[] = $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
    }
    $l = 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    return 1.05 / ($l + 0.05);
}

/** The stored state when the form may render on this site at all, else null. */
function eightai_lfa_state() {
    $o = get_option('eightai_lead_form_auto');
    if (!is_array($o) || empty($o['mode']) || !in_array($o['mode'], ['preview', 'on'], true)) return null;
    if ($o['mode'] === 'on' && !empty($o['agency']) && empty($o['approved_at'])) return null;
    return $o;
}

/** What /health and /fix-settings report. */
function eightai_lfa_public_state() {
    $o = get_option('eightai_lead_form_auto');
    if (!is_array($o) || empty($o['mode'])) return null;
    return [
        'mode'        => $o['mode'],
        'active'      => eightai_lfa_state() !== null,
        'heading'     => $o['heading'] ?? '',
        'note'        => $o['note'] ?? '',
        'phone'       => $o['phone'] ?? '',
        'services'    => $o['services'] ?? [],
        'key'         => $o['key'] ?? '',
        'accent'      => $o['accent'] ?? '',
        'agency'      => !empty($o['agency']),
        'approved_at' => $o['approved_at'] ?? null,
        'updated_at'  => $o['updated_at'] ?? null,
    ];
}

/**
 * Save from /fix-settings. null / false / "off" turns it off. A field left out keeps its stored
 * value. Returns the public state, or WP_Error when the request cannot be honoured (nothing
 * changes then).
 */
function eightai_lfa_save($raw) {
    if ($raw === null || $raw === false || $raw === '' || $raw === 'off' || $raw === []) {
        delete_option('eightai_lead_form_auto');
        return null;
    }
    if (is_object($raw)) $raw = json_decode(wp_json_encode($raw), true);
    if (!is_array($raw)) return new WP_Error('bad_lead_form_auto', 'lead_form_auto must be an object, or null to turn it off.', ['status' => 400]);
    $old  = get_option('eightai_lead_form_auto');
    $old  = is_array($old) ? $old : [];
    $mode = $raw['mode'] ?? ($old['mode'] ?? 'off');
    if (!in_array($mode, ['off', 'preview', 'on'], true)) {
        return new WP_Error('bad_lead_form_auto', 'mode is off, preview or on.', ['status' => 400]);
    }
    if ($mode === 'off') { delete_option('eightai_lead_form_auto'); return null; }

    $pick = function ($k, $max) use ($raw, $old) {
        $v = array_key_exists($k, $raw) ? $raw[$k] : ($old[$k] ?? '');
        $v = is_string($v) ? trim(sanitize_text_field($v)) : '';
        return function_exists('mb_substr') ? mb_substr($v, 0, $max) : substr($v, 0, $max);
    };
    $heading = $pick('heading', 160);
    $note    = $pick('note', 300);
    $phone   = $pick('phone', 40);
    $key     = $pick('key', 40);
    $accent  = strtolower($pick('accent', 7));
    $digits  = strlen(preg_replace('/\D/', '', $phone));
    if ($phone !== '' && ($digits < 10 || $digits > 15)) {
        return new WP_Error('bad_lead_form_auto', 'phone needs 10 to 15 digits, or "" for none.', ['status' => 400]);
    }
    if ($key !== '' && !preg_match('/^[a-z0-9_-]{1,40}$/', $key)) {
        return new WP_Error('bad_lead_form_auto', 'key is lower-case letters, digits, - and _ (at most 40), or "".', ['status' => 400]);
    }
    if ($accent !== '' && !preg_match('/^#[0-9a-f]{6}$/', $accent)) {
        return new WP_Error('bad_lead_form_auto', 'accent is #rrggbb, or "" for the default.', ['status' => 400]);
    }
    // The button carries white text on the accent: below 4.5:1 a visitor cannot read "Request a callback".
    if ($accent !== '' && eightai_lfa_white_contrast($accent) < 4.5) {
        return new WP_Error('bad_lead_form_auto', 'accent is too light for white button text (needs 4.5:1); choose a darker colour.', ['status' => 400]);
    }
    $services = array_key_exists('services', $raw) ? eightai_lfa_clean_services($raw['services']) : ($old['services'] ?? []);

    // An agency client stays one until a call says otherwise (the same rule as the skin).
    $agency   = array_key_exists('agency', $raw) ? (bool) $raw['agency'] : !empty($old['agency']);
    $approved = array_key_exists('approved_at', $raw) ? (string) $raw['approved_at'] : (string) ($old['approved_at'] ?? '');
    if ($approved !== '' && strtotime($approved) === false) {
        return new WP_Error('bad_lead_form_auto', 'approved_at must be a date.', ['status' => 400]);
    }
    if ($mode === 'on' && $agency && $approved === '') {
        return new WP_Error('approval_required', 'This is an agency client: mode "on" needs approved_at (the date the client approved the form). Use mode "preview" until then.', ['status' => 400]);
    }
    update_option('eightai_lead_form_auto', [
        'mode' => $mode, 'heading' => $heading, 'note' => $note, 'phone' => $phone, 'services' => $services,
        'key' => $key, 'accent' => $accent, 'agency' => $agency, 'approved_at' => $approved, 'updated_at' => gmdate('c'),
    ], true);
    return eightai_lfa_public_state();
}

// ---------------------------------------------------------------------------
//  When it applies
// ---------------------------------------------------------------------------

/** A post this plugin published: the mark /publish leaves, or the article wrap in its body. */
function eightai_lfa_is_ours($post) {
    return get_post_meta($post->ID, '_8ight_published_at', true) !== ''
        || preg_match('~\bdata-(?:8ight|sb)=["\']article-wrap["\']~', (string) $post->post_content);
}

/** The state when the page being served is one of our articles and the form shows on it; else null. */
function eightai_lfa_for_request() {
    static $memo = [];
    if (!is_singular('post')) return null;
    $id = (int) get_queried_object_id();
    if (array_key_exists($id, $memo)) return $memo[$id];
    $s = eightai_lfa_state();
    if ($s && (is_admin() || is_feed() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) || is_embed())) $s = null;
    if ($s && function_exists('amp_is_request') && amp_is_request()) $s = null;   // AMP drops the form's script
    if ($s && $s['mode'] === 'preview' && !current_user_can('edit_posts')) $s = null;
    $post = $s ? get_post($id) : null;
    if ($s && (!$post || $post->post_type !== 'post' || $post->post_status !== 'publish' || post_password_required($post) || !eightai_lfa_is_ours($post))) $s = null;
    return $memo[$id] = $s;
}

// ---------------------------------------------------------------------------
//  The form and where it goes
// ---------------------------------------------------------------------------

/**
 * The renderer's own markup, marked as the automatic one; '' when the renderer is missing.
 * Built once per request. It must be built before the page pass below runs: the renderer uses
 * ob_start(), and PHP refuses ob_start() inside an output-buffer callback with a fatal error,
 * which on a theme that prints the body raw took the whole page down in the lab (2026-11-05).
 */
function eightai_lfa_markup($s) {
    static $built = null;
    if ($built !== null) return $built;
    return $built = eightai_lfa_build($s);
}
function eightai_lfa_build($s) {
    if (!function_exists('eightai_lead_form')) return '';
    $html = eightai_lead_form([
        'heading'  => (string) ($s['heading'] ?? ''),
        'note'     => (string) ($s['note'] ?? ''),
        'phone'    => (string) ($s['phone'] ?? ''),
        'services' => implode(',', is_array($s['services'] ?? null) ? $s['services'] : []),
        'key'      => (string) ($s['key'] ?? ''),
    ]);
    if (!is_string($html) || strpos($html, '<div class="e8lf"') === false) return '';
    // The mark lets the stylesheet dress this form only (never a shortcode form on a landing page)
    // and lets the page pass see the form is already there.
    return "\n" . preg_replace('~<div class="e8lf"~', '<div class="e8lf e8lf-auto" data-e8lf="auto"', $html, 1) . "\n";
}

/**
 * $html with $form placed at the end of the article: inside the skinned article (or the article
 * wrap), just before the related reading box when the box is inside it, else before its closing
 * tag. With no article found, $whole_ok decides: append to the end (a the_content body) or give
 * up (a whole page: never a guess). Returns null when nothing was placed.
 */
function eightai_lfa_place($html, $form, $whole_ok) {
    if (!is_string($html) || $html === '' || $form === '') return null;
    $span = null;
    if (preg_match('~<article\b[^>]*\bclass="ed-skin\s~', $html, $m, PREG_OFFSET_CAPTURE)
        || preg_match('~<(?:div|section|article)\b[^>]*\bdata-(?:8ight|sb)=["\']article-wrap["\'][^>]*>~i', $html, $m, PREG_OFFSET_CAPTURE)) {
        $span = function_exists('eightai_skin_element_span') ? eightai_skin_element_span($html, $m[0][1]) : null;
    }
    if ($span) {
        $end = strrpos(substr($html, 0, $span[1]), '</');   // the element's own closing tag
        if ($end === false || $end < $span[0]) return null;
    } elseif ($whole_ok) {
        $span = [0, strlen($html)];
        $end  = strlen($html);
    } else {
        return null;
    }
    $at  = $end;
    $seg = substr($html, $span[0], $end - $span[0]);
    if (preg_match('~<div\b[^>]*\bdata-(?:8ight|sb)=["\']related-box["\']~i', $seg, $r, PREG_OFFSET_CAPTURE)) $at = $span[0] + $r[0][1];
    return substr($html, 0, $at) . $form . substr($html, $at);
}

$GLOBALS['eightai_lfa_printed'] = false;

add_filter('the_content', 'eightai_lfa_content', 45);   // after the skin (30) and the preferred-source button (40)
function eightai_lfa_content($content) {
    if (!empty($GLOBALS['eightai_lfa_printed']) || !is_string($content)) return $content;
    $s = eightai_lfa_for_request();
    if (!$s) return $content;
    // The main post of the page only: not a related-posts widget or an excerpt run through
    // the_content in the same request (the preferred-source button's guard, 1.9.0).
    if (!in_the_loop() || !is_main_query() || (int) get_the_ID() !== (int) get_queried_object_id()) return $content;
    if (strpos($content, 'data-e8lf="auto"') !== false) return $content;
    $out = eightai_lfa_place($content, eightai_lfa_markup($s), true);
    if (!is_string($out)) return $content;   // any failure serves the article as it was
    $GLOBALS['eightai_lfa_printed'] = true;
    return $out;
}

// A theme that prints the body without the_content, or a the_content call whose output the theme
// then threw away: the finished page gets the form once, at the article's end, and only when the
// page does not carry it already. Started first (priority 0), so it runs after the skin's own
// passes and sees the article in its final shape.
add_action('template_redirect', function () {
    $s = eightai_lfa_for_request();
    if (!$s) return;
    $form = eightai_lfa_markup($s);   // built here, never inside the callback (see eightai_lfa_markup)
    if ($form === '') return;
    ob_start(function ($html) use ($form) {
        if (!is_string($html) || $html === '' || strpos($html, 'data-e8lf="auto"') !== false) return $html;
        $out = eightai_lfa_place($html, $form, false);
        return is_string($out) ? $out : $html;
    });
}, 0);

// The form's dress, printed only on the pages that show it. The shortcode's own sheet (printed on
// every page since 1.0) gives the fields; this makes the automatic form a card that belongs at the
// end of a long read, on any theme, and in the fl-beauty skin's own colours where that skin is on.
add_action('wp_head', function () {
    $s = eightai_lfa_for_request();
    if (!$s) return;
    $accent = (!empty($s['accent']) && preg_match('/^#[0-9a-f]{6}$/', $s['accent'])) ? $s['accent'] : '#1f2328';
    $css = '.e8lf.e8lf-auto{--e8-accent:' . $accent . ';--e8-ink:#1f2328;--e8-line:#8a867f;--e8-dim:#575b61;clear:both;box-sizing:border-box;max-width:760px;margin:48px auto 8px;padding:clamp(22px,4vw,36px);background:#fff;border:1px solid #dcd9d3;border-radius:12px;text-align:left}'
        . '.e8lf.e8lf-auto *{box-sizing:border-box}'
        . '.e8lf.e8lf-auto .e8lf-h{font-size:clamp(21px,2.4vw,26px);line-height:1.25;margin:0 0 6px;padding:0;border:0}'
        . '.e8lf.e8lf-auto .e8lf-note{font-size:15px;line-height:1.55;margin:0 0 20px}'
        . '.e8lf.e8lf-auto .e8lf-form{margin:0;padding:0;border:0;background:none}'
        . '.e8lf.e8lf-auto .e8lf-form input,.e8lf.e8lf-auto .e8lf-form select,.e8lf.e8lf-auto .e8lf-form textarea{min-height:48px;max-width:100%}'
        . '.e8lf.e8lf-auto .e8lf-form input:focus-visible,.e8lf.e8lf-auto .e8lf-form select:focus-visible,.e8lf.e8lf-auto .e8lf-form textarea:focus-visible{outline:2px solid var(--e8-accent);outline-offset:1px}'
        . '.e8lf.e8lf-auto .e8lf-form button{min-height:52px;margin:4px 0 0;line-height:1.2;text-transform:none;letter-spacing:.01em;box-shadow:none}'
        . '.e8lf.e8lf-auto .e8lf-form button:focus-visible{outline:2px solid var(--e8-ink);outline-offset:3px}'
        . '.e8lf.e8lf-auto .e8lf-said{margin:10px 0 0;min-height:0}.e8lf.e8lf-auto .e8lf-or{margin:8px 0 0}'
        . '@media (max-width:480px){.e8lf.e8lf-auto .e8lf-form input::placeholder{font-size:14px}}'
        . '@media (min-width:640px){.e8lf.e8lf-auto .e8lf-form{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);column-gap:16px}'
        . '.e8lf.e8lf-auto .e8lf-form>*{grid-column:1/-1;min-width:0}'
        . '.e8lf.e8lf-auto .e8lf-form>label[for$="-n"]{grid-column:1;grid-row:1}.e8lf.e8lf-auto .e8lf-form>input[name="name"]{grid-column:1;grid-row:2}'
        . '.e8lf.e8lf-auto .e8lf-form>label[for$="-p"]{grid-column:2;grid-row:1}.e8lf.e8lf-auto .e8lf-form>input[name="phone"]{grid-column:2;grid-row:2}'
        . '.e8lf.e8lf-auto .e8lf-form button{justify-self:start;width:auto;min-width:240px;padding:15px 32px}}'
        // fl-beauty (The Facial Lounge): cream card, Marcellus heading, the deep brown for anything
        // carrying text (4.5:1 and up on white and cream), the accent for field lines (3:1 and up).
        . 'article.ed-preset-fl-beauty .e8lf.e8lf-auto{--e8-accent:var(--ed-deep,#7a6247);--e8-ink:var(--ed-ink,#2b2e31);--e8-dim:var(--ed-mute,#5e6266);--e8-line:var(--ed-accent,#a38769);max-width:760px;margin:clamp(40px,5vw,64px) auto 0;padding:clamp(24px,4.5vw,44px);background:var(--ed-cream,#faf5ea);border:1px solid var(--ed-line,#ece3d4);border-radius:22px;font-family:var(--ed-text,inherit)}'
        . 'article.ed-preset-fl-beauty .e8lf.e8lf-auto .e8lf-h{font:400 clamp(26px,2.8vw,34px)/1.2 var(--ed-display,Georgia,serif);letter-spacing:0;color:var(--ed-ink,#2b2e31)}'
        . 'article.ed-preset-fl-beauty .e8lf.e8lf-auto .e8lf-note{font-size:16px;color:var(--ed-body,#3b3e42)}'
        . 'article.ed-preset-fl-beauty .e8lf.e8lf-auto .e8lf-form label{font:600 11.5px/1.4 var(--ed-text,inherit);letter-spacing:.14em;color:var(--ed-deep,#7a6247)}'
        . 'article.ed-preset-fl-beauty .e8lf.e8lf-auto .e8lf-form input,article.ed-preset-fl-beauty .e8lf.e8lf-auto .e8lf-form select,article.ed-preset-fl-beauty .e8lf.e8lf-auto .e8lf-form textarea{border-width:1px;border-radius:14px;font-family:var(--ed-text,inherit);background:#fff}'
        . 'article.ed-preset-fl-beauty .e8lf.e8lf-auto .e8lf-form button{border-radius:999px;background:var(--ed-deep,#7a6247);font:600 15px/1.3 var(--ed-text,inherit);letter-spacing:.02em}'
        . 'article.ed-preset-fl-beauty .e8lf.e8lf-auto .e8lf-form button:hover{background:var(--ed-ink,#2b2e31)}'
        . 'article.ed-preset-fl-beauty .e8lf.e8lf-auto .e8lf-or a{color:var(--ed-deep,#7a6247)}';
    echo "\n<style id=\"e8lf-auto-css\">" . str_replace('<', '', $css) . "</style>\n";
}, 100);
