<?php
/**
 * Form relay (1.15.5, 2026-12-03): copy every submission of the site's OWN contact forms to the platform,
 * so the business can see how many enquiries its website brings in.
 *
 * Off by default. Turned on per site through /fix-settings {"form_relay": true}; false or null turns it off.
 * Turn it on only for a site the platform already routes as a client site (lead-capture's SITE_ROUTES), so the
 * enquiry is counted for that business and never treated as an enquiry to the platform itself.
 *
 * What it reads: Elementor Pro forms, Contact Form 7 and WPForms, AFTER the form plugin has accepted the
 * submission (its own validation and spam checks passed). The form itself is never changed: the visitor sees the
 * same form, the same message and the same redirect, and the owner gets the same email as before. The copy is sent
 * from this server without waiting for an answer, so a slow platform can never slow the form down.
 */
if (!defined('ABSPATH')) exit;

function eightai_fr_on() {
    return (string) get_option('eightai_form_relay', '0') === '1';
}

function eightai_fr_public_state() {
    return ['on' => eightai_fr_on(), 'sources' => ['elementor_pro', 'contact_form_7', 'wpforms']];
}

function eightai_fr_save($raw) {
    $on = ($raw === true || $raw === 1 || $raw === '1' || $raw === 'on' || (is_array($raw) && !empty($raw['on'])));
    if ($on) update_option('eightai_form_relay', '1', false); else delete_option('eightai_form_relay');
    return eightai_fr_public_state();
}

/** One field: [label, type, value]. Returns the lead body lead-capture reads. */
function eightai_fr_body(array $fields, $form_name) {
    $out = ['name' => '', 'email' => '', 'phone' => '', 'website' => '', 'business' => '', 'message' => ''];
    $first = ''; $last = ''; $extra = [];
    foreach ($fields as $f) {
        list($label, $type, $value) = $f;
        if (is_array($value)) $value = implode(', ', array_map('strval', $value));
        $value = trim(wp_strip_all_tags((string) $value));
        if ($value === '') continue;
        $l = strtolower((string) $label . ' ' . (string) $type);
        if ($out['email'] === '' && ($type === 'email' || strpos($l, 'email') !== false) && is_email($value)) { $out['email'] = $value; continue; }
        if ($out['phone'] === '' && ($type === 'tel' || preg_match('/phone|tel|mobile|cell/', $l))) { $out['phone'] = substr($value, 0, 40); continue; }
        if ($out['website'] === '' && ($type === 'url' || preg_match('/website|site|url|domain/', $l))) { $out['website'] = substr($value, 0, 300); continue; }
        if ($first === '' && preg_match('/first.?name/', $l)) { $first = $value; continue; }
        if ($last === '' && preg_match('/last.?name|surname/', $l)) { $last = $value; continue; }
        if ($out['name'] === '' && preg_match('/\bname\b|full.?name/', $l) && strpos($l, 'company') === false && strpos($l, 'business') === false) { $out['name'] = substr($value, 0, 120); continue; }
        if ($out['business'] === '' && preg_match('/company|business|organi[sz]ation|firm/', $l)) { $out['business'] = substr($value, 0, 160); continue; }
        if (in_array($type, ['hidden', 'honeypot', 'recaptcha', 'recaptcha_v3', 'turnstile', 'submit', 'step', 'html', 'acceptance'], true)) continue;
        $extra[] = ($label !== '' ? $label . ': ' : '') . $value;
    }
    if ($out['name'] === '') $out['name'] = trim($first . ' ' . $last);
    if ($out['name'] === '') $out['name'] = $out['email'] !== '' ? strstr($out['email'], '@', true) : 'Website visitor';
    $out['message'] = substr(implode("\n", $extra), 0, 4000);
    $out['source'] = substr('form:' . ($form_name !== '' ? $form_name : 'contact'), 0, 60);
    $ref = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash((string) $_SERVER['HTTP_REFERER'])) : '';
    $home = home_url('/');
    $out['source_page'] = ($ref !== '' && wp_parse_url($ref, PHP_URL_HOST) === wp_parse_url($home, PHP_URL_HOST)) ? substr($ref, 0, 500) : $home;
    return $out;
}

function eightai_fr_send(array $fields, $form_name) {
    if (!eightai_fr_on()) return;
    $body = eightai_fr_body($fields, (string) $form_name);
    if ($body['email'] === '' && $body['phone'] === '') return;          // nothing a business could answer
    $url = eightai_edge_url('lead-capture');
    if ($url === '') return;
    $home = home_url('/');
    $origin = wp_parse_url($home, PHP_URL_SCHEME) . '://' . wp_parse_url($home, PHP_URL_HOST);
    $headers = array_merge(eightai_visitor_headers(), ['Content-Type' => 'application/json', 'Origin' => $origin]);
    wp_remote_post($url, ['timeout' => 2, 'blocking' => false, 'redirection' => 0, 'headers' => $headers, 'body' => wp_json_encode($body)]);
}

// Elementor Pro: fires after the form passed validation and its actions ran.
add_action('elementor_pro/forms/new_record', function ($record) {
    if (!eightai_fr_on() || !is_object($record) || !method_exists($record, 'get')) return;
    $fields = [];
    foreach ((array) $record->get('fields') as $id => $f) {
        if (!is_array($f)) continue;
        $fields[] = [(string) ($f['title'] ?? $id), (string) ($f['type'] ?? ''), $f['value'] ?? ''];
    }
    $name = method_exists($record, 'get_form_settings') ? (string) $record->get_form_settings('form_name') : '';
    eightai_fr_send($fields, $name);
}, 20, 1);

// Contact Form 7: fires after the mail was sent (spam already filtered by CF7).
add_action('wpcf7_mail_sent', function ($form) {
    if (!eightai_fr_on() || !class_exists('WPCF7_Submission')) return;
    $sub = WPCF7_Submission::get_instance();
    if (!$sub) return;
    $fields = [];
    foreach ((array) $sub->get_posted_data() as $k => $v) {
        if (strpos((string) $k, '_wpcf7') === 0) continue;
        $fields[] = [str_replace(['-', '_'], ' ', (string) $k), '', $v];
    }
    eightai_fr_send($fields, is_object($form) && method_exists($form, 'title') ? (string) $form->title() : '');
}, 20, 1);

// WPForms: fires after the entry was saved.
add_action('wpforms_process_complete', function ($fields, $entry, $form_data) {
    if (!eightai_fr_on()) return;
    $out = [];
    foreach ((array) $fields as $f) {
        if (!is_array($f)) continue;
        $out[] = [(string) ($f['name'] ?? ''), (string) ($f['type'] ?? ''), $f['value'] ?? ''];
    }
    eightai_fr_send($out, (string) ($form_data['settings']['form_title'] ?? ''));
}, 20, 3);
