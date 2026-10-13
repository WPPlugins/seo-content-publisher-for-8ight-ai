<?php
/**
 * Related reading box in the site's own colours (1.9.2, 2026-10-13, Nadav).
 *
 * Every article carries a "Related reading" box written with generic inline styles
 * (grey panel, blue links). The founder asked that every site's box speak the site's
 * own language (2026-10-13). Published articles are never edited, so this happens while
 * the page prints: post_content keeps the stored box byte for byte, the reader sees the
 * brand. Only the box's own tags change (their style and class attributes); every word,
 * link and data attribute stays as stored.
 *
 * Off unless the option eightai_related_style is set through /fix-settings:
 *   ink          #rrggbb  the brand's dark text colour (link titles, the top rule)
 *   accent       #rrggbb  the brand's accent (label, arrow, hover, focus ring)
 *   paper        #rrggbb  the article background the box sits on
 *   rule         #rrggbb  optional colour of the top rule (default: ink)
 *   font_heading optional CSS font-family of the site's headings (default: inherit)
 *   heading_weight optional 300..900 (default 600)
 *   radius       optional like 0px..24px (default 0px)
 *   agency, approved_at   a white-label agency client needs approved_at to be set
 * Colours are held to WCAG AA (4.5:1) against the paper at render time, so a brand row
 * with dark ink on a dark paper still prints readable links.
 *
 * The article skin owns the box on a skinned article (National Homes styles it through its
 * site_css), so this stands aside wherever the skin is active.
 *
 * Separately, and on by default: related titles that were cut at 110 characters are printed
 * whole (eightai_rel_fix_titles). /fix-settings {"related_titles": false} turns that off.
 *
 * Output carries no vendor name: classes are rbx-*, the style element is #rbx-css.
 */

if (!defined('ABSPATH')) exit;

// ---------------------------------------------------------------------------
//  State
// ---------------------------------------------------------------------------

function eightai_rel_hex($v) {
    return preg_match('/^#[0-9a-f]{6}$/i', (string) $v) ? strtolower((string) $v) : null;
}

/** Validate an input; returns the clean array or null when ink, accent or paper is missing. */
function eightai_rel_clean($raw) {
    if (is_object($raw)) $raw = json_decode(wp_json_encode($raw), true);
    if (!is_array($raw)) return null;
    $ink = eightai_rel_hex($raw['ink'] ?? ''); $accent = eightai_rel_hex($raw['accent'] ?? ''); $paper = eightai_rel_hex($raw['paper'] ?? '');
    if (!$ink || !$accent || !$paper) return null;
    $c = ['ink' => $ink, 'accent' => $accent, 'paper' => $paper];
    if ($r = eightai_rel_hex($raw['rule'] ?? '')) $c['rule'] = $r;
    // A family list only: letters, digits, spaces, commas, quotes, hyphens. Nothing that can
    // close the style attribute or start a url().
    $f = trim((string) ($raw['font_heading'] ?? ''));
    if ($f !== '' && preg_match('/^[A-Za-z0-9 ,"\'\-]{1,160}$/', $f)) $c['font_heading'] = $f;
    $w = (int) ($raw['heading_weight'] ?? 0);
    if ($w >= 300 && $w <= 900 && $w % 100 === 0) $c['heading_weight'] = $w;
    if (preg_match('/^(\d|1\d|2[0-4])px$/', (string) ($raw['radius'] ?? ''))) $c['radius'] = (string) $raw['radius'];
    $c['agency'] = !empty($raw['agency']);
    $ap = (string) ($raw['approved_at'] ?? '');
    $c['approved_at'] = ($ap !== '' && strtotime($ap) !== false) ? $ap : '';
    return $c;
}

/** The stored style, or null (off). */
function eightai_rel_option() {
    static $memo = false;
    if ($memo !== false) return $memo;
    $o = get_option('eightai_related_style');
    $c = is_array($o) ? eightai_rel_clean($o) : null;
    if ($c && $c['agency'] && $c['approved_at'] === '') $c = null;
    return $memo = $c;
}

/**
 * Save from /fix-settings. null / false / "" / "off" clears it. Returns the public state
 * (with the colours actually printed), or WP_Error (nothing changes then).
 */
function eightai_rel_save($raw) {
    if ($raw === null || $raw === false || $raw === '' || $raw === 'off' || $raw === []) {
        delete_option('eightai_related_style');
        return null;
    }
    $old = get_option('eightai_related_style');
    if (is_object($raw)) $raw = json_decode(wp_json_encode($raw), true);
    if (!is_array($raw)) return new WP_Error('bad_related_style', 'related_style must be an object, or null to turn it off.', ['status' => 400]);
    // An agency client stays one until a call says otherwise (same rule as the article skin).
    if (!array_key_exists('agency', $raw) && is_array($old) && !empty($old['agency'])) $raw['agency'] = true;
    if (!array_key_exists('approved_at', $raw) && is_array($old) && !empty($old['approved_at'])) $raw['approved_at'] = $old['approved_at'];
    $c = eightai_rel_clean($raw);
    if (!$c) return new WP_Error('bad_related_style', 'related_style needs ink, accent and paper as #rrggbb.', ['status' => 400]);
    if ($c['agency'] && $c['approved_at'] === '') {
        return new WP_Error('approval_required', 'This is an agency client: related_style needs approved_at (the date the client approved the design).', ['status' => 400]);
    }
    $c['updated_at'] = gmdate('c');
    update_option('eightai_related_style', $c, true);
    return eightai_rel_public_state();
}

function eightai_rel_public_state() {
    $o = get_option('eightai_related_style');
    if (!is_array($o)) return null;
    $c = eightai_rel_clean($o);
    if (!$c) return null;
    $active = !($c['agency'] && $c['approved_at'] === '');
    return array_merge($c, ['active' => $active, 'printed' => eightai_rel_palette($c), 'updated_at' => $o['updated_at'] ?? null]);
}

// ---------------------------------------------------------------------------
//  Colours (the same guard as sync_audio_hosts.py: WCAG relative luminance, AA 4.5:1)
// ---------------------------------------------------------------------------

function eightai_rel_lum($h) {
    $l = [];
    foreach ([1, 3, 5] as $i) {
        $x = hexdec(substr($h, $i, 2)) / 255;
        $l[] = $x <= 0.03928 ? $x / 12.92 : pow(($x + 0.055) / 1.055, 2.4);
    }
    return 0.2126 * $l[0] + 0.7152 * $l[1] + 0.0722 * $l[2];
}
function eightai_rel_contrast($a, $b) {
    $x = eightai_rel_lum($a); $y = eightai_rel_lum($b);
    return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}
/** $fg moved toward black or white (whichever the paper needs) until it reads at 4.5:1. */
function eightai_rel_readable($fg, $bg) {
    if (eightai_rel_contrast($fg, $bg) >= 4.5) return $fg;
    $to = eightai_rel_contrast('#000000', $bg) >= eightai_rel_contrast('#ffffff', $bg) ? '#000000' : '#ffffff';
    for ($t = 0.1; $t <= 1.0001; $t += 0.1) {
        $c = eightai_audio_mix($fg, $to, $t);
        if (eightai_rel_contrast($c, $bg) >= 4.5) return $c;
    }
    return $to;
}

/** What gets printed: every text colour readable on the paper. */
function eightai_rel_palette(array $c) {
    $paper = $c['paper'];
    // Link titles: the brand ink, or near-black / white when the ink does not read on the paper
    // (brand rows that pair a dark ink with a dark paper: Eastgate, Easy Keys).
    $link = $c['ink'];
    if (eightai_rel_contrast($link, $paper) < 4.5) {
        $link = eightai_rel_contrast('#111111', $paper) >= eightai_rel_contrast('#ffffff', $paper) ? '#111111' : '#ffffff';
    }
    $accent = eightai_rel_readable($c['accent'], $paper);
    $rule = $c['rule'] ?? $c['ink'];
    if (eightai_rel_contrast($rule, $paper) < 3) $rule = $link;   // a 3px bar is a graphic: 3:1
    return [
        'paper'  => $paper,
        'link'   => $link,
        'accent' => $accent,
        'rule'   => $rule,
        'line'   => eightai_audio_mix($paper, $link, 0.16),
        'hair'   => eightai_audio_mix($paper, $link, 0.09),
    ];
}

// ---------------------------------------------------------------------------
//  When it applies
// ---------------------------------------------------------------------------

function eightai_rel_page_ok() {
    return !(is_admin() || is_feed() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) || is_embed());
}

/** The colours apply on this request (opt-in per site). */
function eightai_rel_on_request() {
    if (!eightai_rel_option() || !eightai_rel_page_ok()) return false;
    // The article skin owns the box on a skinned article (and National Homes' site_css styles it).
    if (function_exists('eightai_skin_for_request') && eightai_skin_for_request()) return false;
    return true;
}

/** Cut titles are repaired on this request: on unless /fix-settings sent related_titles:false. */
function eightai_rel_titles_on_request() {
    return get_option('eightai_related_titles') !== 'off' && eightai_rel_page_ok();
}

// ---------------------------------------------------------------------------
//  The rewrite
// ---------------------------------------------------------------------------

/** One opening tag with its style dropped and our class and style set; every other attribute kept. */
function eightai_rel_tag($tag, $name, $attrs, $class, $style) {
    $attrs = preg_replace('~\sstyle\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $attrs);
    if (preg_match('~\sclass\s*=\s*(["\'])(.*?)\1~is', $attrs, $m)) {
        $attrs = str_replace($m[0], ' class="' . esc_attr(trim($m[2] . ' ' . $class)) . '"', $attrs);
        $cls = '';
    } else {
        $cls = ' class="' . $class . '"';
    }
    $attrs = rtrim((string) $attrs);
    return '<' . $name . $attrs . $cls . ' style="' . esc_attr($style) . '">';
}

/** True when the opening tag at the start of $open is a box this request already restyled. */
function eightai_rel_done($open) {
    return (bool) preg_match('~\bclass\s*=\s*["\'][^"\']*(?<![\w-])rbx(?![\w-])~i', $open);
}

/** Restyle one box: $box is the whole element, from its opening <div to its closing </div>. */
function eightai_rel_restyle($box, array $c) {
    if (!preg_match('~^<div\b([^>]*)>~i', $box, $open)) return $box;
    if (eightai_rel_done($open[0])) return $box;
    $p = eightai_rel_palette($c);
    $font = isset($c['font_heading']) ? $c['font_heading'] : 'inherit';
    $wt = isset($c['heading_weight']) ? $c['heading_weight'] : 600;
    $rad = isset($c['radius']) ? $c['radius'] : '0px';
    $inner = substr($box, strlen($open[0]));
    $lis = preg_match_all('~<li\b~i', $inner);
    $seen_label = false; $li_n = 0;
    $inner = preg_replace_callback('~<(div|ul|ol|li|a)\b([^>]*)>~i', function ($m) use ($p, $font, $wt, $lis, &$seen_label, &$li_n) {
        $name = strtolower($m[1]);
        if ($name === 'div') {
            if ($seen_label) return $m[0];
            $seen_label = true;
            return eightai_rel_tag($m[0], $m[1], $m[2], 'rbx-l',
                'color:' . $p['accent'] . ';font-size:12px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;line-height:1.4;margin:0 0 4px;padding:0 0 12px;border-bottom:1px solid ' . $p['line']);
        }
        if ($name === 'ul' || $name === 'ol') {
            return eightai_rel_tag($m[0], $m[1], $m[2], 'rbx-u', 'list-style:none;padding:0;margin:0');
        }
        if ($name === 'li') {
            $li_n++;
            $last = $li_n >= $lis;
            return eightai_rel_tag($m[0], $m[1], $m[2], 'rbx-i',
                'list-style:none;margin:0;padding:0;position:relative' . ($last ? '' : ';border-bottom:1px solid ' . $p['hair']));
        }
        // a
        return eightai_rel_tag($m[0], $m[1], $m[2], 'rbx-a',
            'display:block;padding:14px 30px 14px 0;color:' . $p['link'] . ';font-family:' . $font . ';font-weight:' . $wt . ';font-size:19px;line-height:1.3;text-decoration:none;overflow-wrap:break-word');
    }, $inner);
    if (!is_string($inner)) return $box;
    $outer = eightai_rel_tag($open[0], 'div', $open[1], 'rbx',
        '--rbx-accent:' . $p['accent'] . ';background:' . $p['paper'] . ';color:' . $p['link'] . ';border:1px solid ' . $p['line'] . ';border-top:3px solid ' . $p['rule']
        . ';border-radius:' . $rad . ';padding:22px 24px 8px;margin-top:36px;margin-bottom:36px;box-sizing:border-box');
    // Left/right margin and max-width stay the theme's: block themes centre a post's blocks with
    // margin auto and a max-width, and an inline value broke the box out of the column (TT25 lab).
    return $outer . $inner;
}

/** Lower-case, straight quotes, single spaces: how a stored link text and a post title are compared. */
function eightai_rel_norm($t) {
    $t = str_replace(["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", "\u{2032}", "\u{2033}"], ["'", "'", '"', '"', "'", '"'], (string) $t);
    $t = trim((string) preg_replace('/\s+/u', ' ', $t));
    return function_exists('mb_strtolower') ? mb_strtolower($t, 'UTF-8') : strtolower($t);
}

/**
 * Related titles cut at 110 characters (link-related-articles sliced them until 2026-10-13:
 * 1,179 links in 661 articles). For a related link on this site whose text is the start of
 * its target post's title, print the whole title. Only link texts of 100 characters or more
 * are looked at, so a box with whole titles is never queried and never changes. Anything
 * that does not match exactly stays as stored.
 */
function eightai_rel_fix_titles($box) {
    static $memo = [];
    $home = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    $home = preg_replace('/^www\./', '', $home);
    $out = preg_replace_callback('~(<a\b[^>]*\bdata-(?:8ight|sb)=["\']related["\'][^>]*>)([^<]*)(</a>)~i', function ($m) use (&$memo, $home) {
        $text = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $len = function_exists('mb_strlen') ? mb_strlen(trim($text), 'UTF-8') : strlen(trim($text));
        if ($len < 100) return $m[0];
        if (!preg_match('~\bhref\s*=\s*(["\'])(.*?)\1~is', $m[1], $h)) return $m[0];
        $href = html_entity_decode($h[2], ENT_QUOTES, 'UTF-8');
        $host = preg_replace('/^www\./', '', strtolower((string) wp_parse_url($href, PHP_URL_HOST)));
        if ($host === '' || $host !== $home) return $m[0];
        if (!array_key_exists($href, $memo)) {
            $pid = url_to_postid($href);
            $p = $pid ? get_post($pid) : null;
            $memo[$href] = ($p && $p->post_status === 'publish') ? html_entity_decode(wp_strip_all_tags($p->post_title), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        }
        $title = $memo[$href];
        if ($title === '') return $m[0];
        $nt = eightai_rel_norm($title); $nx = eightai_rel_norm($text);
        if ($nx === '' || strlen($nt) <= strlen($nx) || strpos($nt, $nx) !== 0) return $m[0];
        // Printed the way WordPress prints a title (curly quotes), like the text around it.
        return $m[1] . wptexturize(htmlspecialchars($title, ENT_NOQUOTES, 'UTF-8')) . $m[3];
    }, $box);
    return is_string($out) ? $out : $box;
}

/** Repair titles and/or restyle every box in $html (a box already restyled is not restyled again). */
function eightai_rel_restyle_all($html, $style = true, $titles = true) {
    $c = $style ? eightai_rel_option() : null;
    if ((!$c && !$titles) || !is_string($html) || strpos($html, '="related-box"') === false) return $html;
    $out = ''; $copied = 0; $pos = 0;
    while (preg_match('~<div\b[^>]*\bdata-(?:8ight|sb)=["\']related-box["\'][^>]*>~i', $html, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $at = $m[0][1];
        $span = function_exists('eightai_skin_element_span') ? eightai_skin_element_span($html, $at) : null;
        if (!$span) { $pos = $at + strlen($m[0][0]); continue; }   // unbalanced: leave it as stored
        $box = $new = substr($html, $span[0], $span[1] - $span[0]);
        if ($titles) $new = eightai_rel_fix_titles($new);
        if ($c) $new = eightai_rel_restyle($new, $c);
        $out .= substr($html, $copied, $at - $copied) . (is_string($new) && $new !== '' ? $new : $box);
        $copied = $pos = $span[1];
    }
    return $copied === 0 ? $html : $out . substr($html, $copied);
}

add_filter('the_content', 'eightai_rel_content', 25);   // after the audio host (20), before the skin (30)
function eightai_rel_content($content) {
    if (!is_string($content) || strpos($content, '="related-box"') === false) return $content;
    $style = eightai_rel_on_request(); $titles = eightai_rel_titles_on_request();
    if (!$style && !$titles) return $content;
    $out = eightai_rel_restyle_all($content, $style, $titles);
    return is_string($out) && $out !== '' ? $out : $content;   // any failure serves the box as stored
}

/** Hover, focus and the arrow need a stylesheet; colours come from the box's own --rbx-accent. */
function eightai_rel_css() {
    return '<style id="rbx-css">'
        . '.rbx .rbx-i::before{content:none!important;display:none!important}'
        . '.rbx .rbx-i::marker{content:none}'
        . '.rbx .rbx-i::after{content:"\2192";content:"\2192"/"";position:absolute;right:4px;top:50%;transform:translateY(-50%);color:var(--rbx-accent);font-weight:700;line-height:1;transition:transform .15s;pointer-events:none}'
        . '.rbx .rbx-i:hover::after{transform:translate(4px,-50%)}'
        . '.rbx .rbx-a:hover,.rbx .rbx-a:focus-visible{color:var(--rbx-accent)!important;text-decoration:underline!important;text-underline-offset:3px}'
        . '.rbx .rbx-a:focus-visible{outline:2px solid var(--rbx-accent)!important;outline-offset:2px}'
        . '@media (max-width:600px){.rbx{padding:18px 16px 6px!important}.rbx .rbx-a{font-size:17px!important}}'
        . '@media (prefers-reduced-motion:reduce){.rbx .rbx-i::after{transition:none}}'
        . "</style>\n";
}

// One buffer per front-end page while either part is on. At the end it (1) restyles or repairs
// any box still as stored, for themes that print the body without the_content (the gap 1.9.1
// closed for the skin), and (2) adds the stylesheet only when the finished page really shows a
// restyled box: an excerpt can run the_content and then strip it, so a flag set while
// filtering would print the sheet on pages without a box.
add_action('template_redirect', function () {
    $style = eightai_rel_on_request(); $titles = eightai_rel_titles_on_request();
    if (!$style && !$titles) return;
    ob_start(function ($html) use ($style, $titles) {
        if (!is_string($html) || $html === '' || strpos($html, '="related-box"') === false) return $html;
        $out = eightai_rel_restyle_all($html, $style, $titles);
        if (!is_string($out) || $out === '') return $html;   // any failure serves the page as it was
        if ($style && strpos($out, 'class="rbx"') !== false && strpos($out, 'id="rbx-css"') === false) {
            $at = strripos($out, '</body>');
            $out = $at === false ? $out . eightai_rel_css() : substr($out, 0, $at) . eightai_rel_css() . substr($out, $at);
        }
        return $out;
    });
}, 3);
