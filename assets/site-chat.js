/*
 * Site chat for "SEO Content Publisher for 8ight.ai" (1.13.0, 2026-11-05, Nadav).
 * Reads window.e8scConfig (set by the plugin). Talks ONLY to this site: the chat goes to cfg.chat and
 * the callback form to cfg.lead; the site passes both on. Every class and id starts with e8sc-.
 * Replies are drawn with textContent, never as HTML.
 */
(function () {
  'use strict';
  var cfg = window.e8scConfig;
  if (!cfg || window.__e8scLoaded) return;
  window.__e8scLoaded = true;
  var doc = document;

  function start() {
    if (doc.getElementById('e8sc-root')) return;

    // ---------- helpers ----------
    function el(tag, cls, text) {
      var n = doc.createElement(tag);
      if (cls) n.className = cls;
      if (text != null) n.textContent = text;
      return n;
    }
    function store(op, k, v) {
      try { return op === 'get' ? sessionStorage.getItem(k) : sessionStorage.setItem(k, v); } catch (e) { return null; }
    }
    function sid() {
      var s = store('get', 'e8sc_sid');
      if (s && /^[A-Za-z0-9_-]{8,64}$/.test(s)) return s;
      var a = '';
      try {
        var b = new Uint8Array(16); (window.crypto || window.msCrypto).getRandomValues(b);
        for (var i = 0; i < b.length; i++) a += ('0' + b[i].toString(16)).slice(-2);
      } catch (e) { a = String(Date.now()) + Math.random().toString(16).slice(2, 14); }
      s = 'sc_' + a.slice(0, 40);
      store('set', 'e8sc_sid', s);
      return s;
    }
    var SID = sid();
    // Text of a reply with every {{...}} tag removed; the two action tags are reported.
    function parse(raw) {
      raw = String(raw || '');
      var tags = { cta: /\{\{\s*action\s*:\s*cta\s*\}\}/i.test(raw), call: /\{\{\s*action\s*:\s*call\s*\}\}/i.test(raw) };
      var text = raw.replace(/\{\{[^}]*\}\}/g, '').replace(/[ \t]+\n/g, '\n').replace(/\n{3,}/g, '\n\n').trim();
      return { text: text, cta: tags.cta, call: tags.call };
    }
    function telHref(p) { return 'tel:' + String(p || '').replace(/[^0-9+]/g, ''); }
    function digits(s) { return String(s || '').replace(/\D/g, '').length; }
    var name = String(cfg.name || 'Chat');
    var initial = (name.replace(/^\s*(the)\s+/i, '').charAt(0) || name.charAt(0) || '?').toUpperCase();

    // ---------- state ----------
    var history = [];       // {role, content} sent to the chat service
    var shown = [];         // "Visitor: ..." / "<name>: ..." lines for the transcript
    var busy = false, isOpen = false, formEl = null, leadSent = false;
    var phoneMQ = window.matchMedia ? window.matchMedia('(max-width:640px)') : { matches: false };

    // ---------- DOM ----------
    var root = el('div', 'e8sc-root'); root.id = 'e8sc-root';
    root.setAttribute('dir', cfg.rtl ? 'rtl' : 'ltr');
    root.style.setProperty('--e8sc-brand', cfg.color || '#1f2328');
    root.style.setProperty('--e8sc-ink', cfg.ink || '#ffffff');

    var bubble = el('button', 'e8sc-bubble'); bubble.type = 'button'; bubble.id = 'e8sc-bubble';
    bubble.setAttribute('aria-label', 'Chat with ' + name);
    bubble.setAttribute('aria-expanded', 'false'); bubble.setAttribute('aria-controls', 'e8sc-panel');
    if (cfg.avatar) {
      var av = el('img', 'e8sc-bubble-img'); av.alt = ''; av.decoding = 'async'; av.src = cfg.avatar;
      av.addEventListener('error', function () { av.remove(); bubble.appendChild(el('span', 'e8sc-bubble-letter', initial)); });
      bubble.appendChild(av);
    } else {
      bubble.appendChild(el('span', 'e8sc-bubble-letter', initial));
    }
    bubble.appendChild(el('span', 'e8sc-bubble-dot'));

    var hint = el('div', 'e8sc-hint'); hint.id = 'e8sc-hint'; hint.hidden = true;
    var hintText = el('button', 'e8sc-hint-text', cfg.greeting || ''); hintText.type = 'button';
    var hintX = el('button', 'e8sc-hint-x', '×'); hintX.type = 'button'; hintX.setAttribute('aria-label', 'Dismiss this message');
    hint.appendChild(hintText); hint.appendChild(hintX);

    var panel = el('section', 'e8sc-panel'); panel.id = 'e8sc-panel'; panel.hidden = true;
    panel.setAttribute('role', 'dialog'); panel.setAttribute('aria-label', 'Chat with ' + name); panel.tabIndex = -1;
    var head = el('div', 'e8sc-head');
    var headAv = el('span', 'e8sc-head-av', initial);
    var headName = el('div', 'e8sc-head-name', name);
    var closeBtn = el('button', 'e8sc-close', '×'); closeBtn.type = 'button'; closeBtn.setAttribute('aria-label', 'Close chat');
    head.appendChild(headAv); head.appendChild(headName); head.appendChild(closeBtn);
    var list = el('div', 'e8sc-list'); list.setAttribute('role', 'log'); list.setAttribute('aria-live', 'polite'); list.setAttribute('aria-relevant', 'additions');
    var foot = el('form', 'e8sc-foot'); foot.setAttribute('novalidate', '');
    var input = el('textarea', 'e8sc-input'); input.rows = 1; input.maxLength = 500; input.id = 'e8sc-input';
    input.setAttribute('aria-label', 'Your message'); input.placeholder = 'Type your question'; input.setAttribute('enterkeyhint', 'send'); input.setAttribute('dir', 'auto');
    var send = el('button', 'e8sc-send', 'Send'); send.type = 'submit';
    foot.appendChild(input); foot.appendChild(send);
    panel.appendChild(head); panel.appendChild(list); panel.appendChild(foot);

    root.appendChild(hint); root.appendChild(bubble); root.appendChild(panel);
    doc.body.appendChild(root);

    // ---------- messages ----------
    function scrollDown() { list.scrollTop = list.scrollHeight; }
    function addMsg(role, text) {
      var row = el('div', 'e8sc-row e8sc-' + role);
      var b = el('div', 'e8sc-msg', text); b.setAttribute('dir', 'auto');
      row.appendChild(b); list.appendChild(row); scrollDown();
      return row;
    }
    function addActions(row, p, ctaLabel, callLabel) {
      var bar = el('div', 'e8sc-actions');
      if (p.cta && !leadSent) {
        var c = el('button', 'e8sc-act', ctaLabel || 'Request a callback'); c.type = 'button';
        c.addEventListener('click', function () { openForm(); });
        bar.appendChild(c);
      }
      if (p.call && cfg.phone) {
        var a = el('a', 'e8sc-act e8sc-act-2', callLabel || ('Call ' + cfg.phone)); a.href = telHref(cfg.phone);
        bar.appendChild(a);
      }
      if (bar.childNodes.length) { row.appendChild(bar); scrollDown(); }
    }
    function typing(on) {
      var t = doc.getElementById('e8sc-typing');
      if (!on) { if (t) t.remove(); return; }
      if (t) return;
      t = el('div', 'e8sc-row e8sc-bot'); t.id = 'e8sc-typing';
      var d = el('div', 'e8sc-msg e8sc-dots'); d.setAttribute('role', 'status'); d.setAttribute('aria-label', name + ' is typing');
      for (var i = 0; i < 3; i++) d.appendChild(el('i', 'e8sc-dot'));
      t.appendChild(d); list.appendChild(t); scrollDown();
    }
    function failNote() {
      var row = addMsg('bot', cfg.phone ? 'Sorry, I could not answer just now. You can call us on ' + cfg.phone + '.' : 'Sorry, I could not answer just now. Please try again in a moment.');
      if (cfg.phone) addActions(row, { call: true }, null, 'Call ' + cfg.phone);
    }

    function sendMessage(text) {
      text = String(text || '').trim();
      if (!text || busy) return;
      busy = true; send.disabled = true;
      addMsg('user', text);
      history.push({ role: 'user', content: text }); shown.push('Visitor: ' + text);
      typing(true);
      var headers = { 'Content-Type': 'application/json' };
      if (cfg.nonce) headers['X-WP-Nonce'] = cfg.nonce;
      var ctl = window.AbortController ? new AbortController() : null;
      var to = setTimeout(function () { if (ctl) ctl.abort(); }, 40000);
      fetch(cfg.chat, {
        method: 'POST', headers: headers, credentials: cfg.nonce ? 'same-origin' : 'omit', cache: 'no-store',
        body: JSON.stringify({ session_id: SID, messages: history.slice(-24), source_page: location.origin + location.pathname }),
        signal: ctl ? ctl.signal : undefined
      }).then(function (r) { return r.json().catch(function () { return null; }).then(function (j) { return { ok: r.ok, status: r.status, j: j }; }); })
        .then(function (x) {
          clearTimeout(to); typing(false);
          if (!x.ok || !x.j || typeof x.j.message !== 'string') {
            // "Too many messages" (429) is shown as the relay words it; anything else gets the phone fallback.
            if (x.status === 429 && x.j && typeof x.j.message === 'string' && x.j.message) addMsg('bot', x.j.message); else failNote();
            history.pop(); shown.pop();
            return;
          }
          var p = parse(x.j.message);
          var row = addMsg('bot', p.text || '...');
          history.push({ role: 'assistant', content: p.text || '...' }); shown.push(name + ': ' + (p.text || '...'));
          addActions(row, p, x.j.cta && x.j.cta.text, x.j.call && x.j.call.text);
        })
        .catch(function () { clearTimeout(to); typing(false); history.pop(); shown.pop(); failNote(); })
        .then(function () { busy = false; send.disabled = false; if (isOpen && !formEl && !phoneMQ.matches) input.focus(); });
    }

    foot.addEventListener('submit', function (e) { e.preventDefault(); var v = input.value; input.value = ''; autosize(); sendMessage(v); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); foot.requestSubmit ? foot.requestSubmit() : foot.dispatchEvent(new Event('submit', { cancelable: true })); }
    });
    function autosize() { input.style.height = 'auto'; input.style.height = Math.min(input.scrollHeight, 110) + 'px'; }
    input.addEventListener('input', autosize);

    // ---------- the callback form inside the chat ----------
    function openForm() {
      if (formEl || leadSent) { if (formEl) focusFirst(formEl); return; }
      var f = el('form', 'e8sc-form'); f.setAttribute('novalidate', ''); formEl = f;
      f.appendChild(el('div', 'e8sc-form-h', 'Request a callback'));
      function field(label, node, id) {
        var w = el('div', 'e8sc-field'); var l = el('label', 'e8sc-label', label); l.htmlFor = id; node.id = id;
        w.appendChild(l); w.appendChild(node); f.appendChild(w); return node;
      }
      var n = el('input', 'e8sc-fi'); n.type = 'text'; n.name = 'name'; n.autocomplete = 'name'; n.required = true; n.maxLength = 120;
      field('Your name', n, 'e8sc-f-name');
      var ph = el('input', 'e8sc-fi'); ph.type = 'tel'; ph.name = 'phone'; ph.autocomplete = 'tel'; ph.inputMode = 'tel'; ph.required = true; ph.maxLength = 40; ph.setAttribute('dir', 'ltr');
      field('Phone number (required)', ph, 'e8sc-f-phone');
      var sel = null;
      if (cfg.services && cfg.services.length) {
        sel = el('select', 'e8sc-fi'); sel.name = 'service';
        cfg.services.forEach(function (s) { var o = el('option', '', s); o.value = s; sel.appendChild(o); });
        field('Treatment', sel, 'e8sc-f-service');
      }
      var hp = el('input', 'e8sc-hp'); hp.type = 'text'; hp.name = 'company'; hp.tabIndex = -1; hp.autocomplete = 'off'; hp.setAttribute('aria-hidden', 'true'); f.appendChild(hp);
      var cw = el('label', 'e8sc-consent'); cw.htmlFor = 'e8sc-f-consent';
      var cb = el('input', 'e8sc-cb'); cb.type = 'checkbox'; cb.id = 'e8sc-f-consent'; cb.name = 'consent'; cb.checked = false;
      cw.appendChild(cb); cw.appendChild(el('span', 'e8sc-consent-t', cfg.consent || ''));
      f.appendChild(cw);
      var said = el('p', 'e8sc-said'); said.setAttribute('role', 'status'); said.setAttribute('aria-live', 'polite');
      var go = el('button', 'e8sc-go', 'Send my request'); go.type = 'submit';
      var no = el('button', 'e8sc-cancel', 'Not now'); no.type = 'button';
      var bar = el('div', 'e8sc-form-bar'); bar.appendChild(go); bar.appendChild(no);
      f.appendChild(bar); f.appendChild(said);
      var row = el('div', 'e8sc-row e8sc-bot e8sc-wide'); row.appendChild(f); list.appendChild(row);
      foot.hidden = true; scrollDown(); focusFirst(f);

      no.addEventListener('click', function () { row.remove(); formEl = null; foot.hidden = false; if (!phoneMQ.matches) input.focus(); });
      f.addEventListener('submit', function (e) {
        e.preventDefault();
        if (hp.value) return;
        var nm = n.value.trim(), pn = ph.value.trim();
        if (!nm || digits(pn) < 10) { said.textContent = 'Please add your name and a phone number we can reach you on.'; (!nm ? n : ph).focus(); return; }
        go.disabled = true; said.textContent = 'Sending...';
        var consent = !!cb.checked;
        var svc = sel ? sel.value : '';
        var transcript = shown.join('\n'); if (transcript.length > 2800) transcript = transcript.slice(-2800);
        var lines = ['Phone: ' + pn];
        if (svc) lines.push('Treatment: ' + svc);
        lines.push('Consent to be contacted: ' + (consent ? 'yes - "' + (cfg.consent || '') + '"' : 'not ticked'));
        if (transcript) lines.push('Chat:\n' + transcript);
        var q = {}; try { new URLSearchParams(location.search).forEach(function (v, k) { q[k] = v; }); } catch (e2) {}
        fetch(cfg.lead, {
          method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'omit',
          body: JSON.stringify({
            client_key: cfg.leadKey || '',
            name: nm,
            phone: pn,
            email: 'no-email@' + location.hostname.replace(/^www\./, ''),
            service: svc,
            message: lines.join('\n'),
            source_page: location.origin + location.pathname,
            source: 'site chat',
            consent: consent,
            consent_text: cfg.consent || '',
            chat_transcript: transcript
          })
        }).then(function (r) { return r.json().catch(function () { return null; }); })
          .then(function (j) {
            if (j && j.ok) {
              leadSent = true; row.remove(); formEl = null; foot.hidden = false;
              var first = nm.split(/\s+/)[0];
              var t = addMsg('bot', 'Thank you, ' + first + '. We have your number and will call you back.');
              if (cfg.phone) addActions(t, { call: true }, null, 'Or call ' + cfg.phone);
              shown.push(name + ': (callback request sent)');
            } else { fail(); }
          }).catch(fail);
        function fail() {
          go.disabled = false;
          said.textContent = cfg.phone ? 'That did not send. Please call ' + cfg.phone + '.' : 'That did not send. Please try again.';
        }
      });
    }
    function focusFirst(f) { var i = f.querySelector('input,select'); if (i) i.focus(); }

    // ---------- open, close, greeting ----------
    function hideHint(remember) {
      hint.hidden = true; hint.classList.remove('e8sc-in');
      if (remember) store('set', 'e8sc_hint', '1');
    }
    function setOpen(v) {
      isOpen = v;
      panel.hidden = !v;
      root.classList.toggle('e8sc-open', v);
      bubble.setAttribute('aria-expanded', v ? 'true' : 'false');
      if (v) {
        hideHint(true);
        if (!list.childNodes.length) {
          var g = cfg.greeting || ('Hi! Ask me anything about ' + name + '.');
          addMsg('bot', g); shown.push(name + ': ' + g);
        }
        syncViewport();
        // Phones: the keyboard would cover the answer, so the panel gets focus, not the input.
        (formEl ? formEl.querySelector('input') : (phoneMQ.matches ? panel : input)).focus();
        scrollDown();
      } else {
        resetViewport();
        bubble.focus();
      }
    }
    bubble.addEventListener('click', function () { setOpen(!isOpen); });
    closeBtn.addEventListener('click', function () { setOpen(false); });
    hintText.addEventListener('click', function () { setOpen(true); });
    hintX.addEventListener('click', function () { hideHint(true); });
    doc.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && isOpen) { e.preventDefault(); setOpen(false); }
    });

    if (cfg.greeting && store('get', 'e8sc_hint') !== '1') {
      setTimeout(function () {
        if (isOpen || store('get', 'e8sc_hint') === '1') return;
        hint.hidden = false;
        // one frame later so the entrance can animate (the stylesheet turns it off for reduced motion)
        requestAnimationFrame(function () { hint.classList.add('e8sc-in'); });
        store('set', 'e8sc_hint', '1');
        setTimeout(function () { if (!isOpen) hideHint(false); }, 15000);
      }, 6000);
    }

    // ---------- iOS keyboard: the panel follows the visual viewport ----------
    var vv = window.visualViewport;
    function resetViewport() { panel.style.removeProperty('--e8sc-vh'); panel.style.removeProperty('--e8sc-vt'); root.classList.remove('e8sc-kb'); }
    function syncViewport() {
      if (!isOpen || !vv || !phoneMQ.matches) { resetViewport(); return; }
      var kb = vv.height < window.innerHeight - 100;
      if (kb) {
        root.classList.add('e8sc-kb');
        panel.style.setProperty('--e8sc-vh', Math.round(vv.height) + 'px');
        panel.style.setProperty('--e8sc-vt', Math.round(vv.offsetTop) + 'px');
        scrollDown();
      } else { resetViewport(); }
    }
    if (vv) { vv.addEventListener('resize', syncViewport); vv.addEventListener('scroll', syncViewport); }
    window.addEventListener('orientationchange', function () { setTimeout(syncViewport, 300); });

    // ---------- keep clear of a cookie banner ----------
    // A fixed banner along the bottom edge: the bubble sits above it (it never covers the banner's
    // buttons) and drops back when the banner goes. Looked for a few times, then on resize only.
    var BANNERS = '#cookie-law-info-bar,.cky-consent-container,#cmplz-cookiebanner-container,.cmplz-cookiebanner,#onetrust-banner-sdk,#CybotCookiebotDialog,.cc-window,.cc-banner,#moove_gdpr_cookie_info_bar,#cookiescript_injected,.iubenda-cs-container,#iubenda-cs-banner,#cookie-notice,#cn-notice-text,.cookie-notice-container,#termly-code-snippet-support,.osano-cm-window,.termly-styled-component,[id*="cookie-banner" i],[class*="cookie-banner" i],[class*="cookie-consent" i],[id*="cookie-consent" i],[aria-label*="cookie" i][role="dialog"],[aria-label*="consent" i][role="dialog"]';
    var lift = 0;
    function setLift(px) { if (px !== lift) { lift = px; root.style.setProperty('--e8sc-lift', px + 'px'); } }
    function scanBanners() {
      var best = 0, nodes;
      try { nodes = doc.querySelectorAll(BANNERS); } catch (e) { nodes = []; }
      var vh = window.innerHeight;
      for (var i = 0; i < nodes.length; i++) {
        var n = nodes[i];
        if (root.contains(n)) continue;
        var cs = window.getComputedStyle(n);
        if (cs.display === 'none' || cs.visibility === 'hidden' || (cs.position !== 'fixed' && cs.position !== 'sticky')) continue;
        var r = n.getBoundingClientRect();
        if (r.height < 20 || r.width < 120) continue;
        // along the bottom edge, and reaching the bubble's corner
        if (r.bottom >= vh - 4 && r.top > vh * 0.35 && r.top < vh) best = Math.max(best, Math.ceil(vh - r.top));
      }
      setLift(best);
    }
    var scans = 0, scanT = setInterval(function () { scanBanners(); if (++scans >= 20) clearInterval(scanT); }, 750);
    scanBanners();
    window.addEventListener('resize', scanBanners);
    window.addEventListener('scroll', function () { if (lift) scanBanners(); }, { passive: true });
    doc.addEventListener('click', function () { setTimeout(scanBanners, 400); }, true);   // a banner's own Accept button
  }

  if (doc.body) start(); else doc.addEventListener('DOMContentLoaded', start);
})();
