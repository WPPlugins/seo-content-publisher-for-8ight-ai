/*
 * Site chat for "SEO Content Publisher for 8ight.ai" (1.13.0, 2026-11-05, Nadav; quick replies and links 1.13.2, 2026-11-17; optional corner figure 1.13.1, 2026-11-12).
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
    if (cfg.figure && cfg.figure.poster) {
      // the figure draws itself below; no round avatar or letter
    } else if (cfg.avatar) {
      var av = el('img', 'e8sc-bubble-img'); av.alt = ''; av.decoding = 'async'; av.src = cfg.avatar;
      av.addEventListener('error', function () { av.remove(); bubble.appendChild(el('span', 'e8sc-bubble-letter', initial)); });
      bubble.appendChild(av);
    } else {
      bubble.appendChild(el('span', 'e8sc-bubble-letter', initial));
    }
    var fig = null;
    if (cfg.figure && cfg.figure.poster) {
      // 1.13.1: the optional animated corner figure replaces the round bubble.
      bubble.textContent = '';
      bubble.className = 'e8sc-bubble e8sc-fig';
      bubble.setAttribute('aria-label', 'Open chat with ' + name);
    } else {
      bubble.appendChild(el('span', 'e8sc-bubble-dot'));
    }

    var hint = el('div', 'e8sc-hint'); hint.id = 'e8sc-hint'; hint.hidden = true;
    var hintText = el('button', 'e8sc-hint-text', cfg.greeting || ''); hintText.type = 'button';
    var hintX = el('button', 'e8sc-hint-x', '×'); hintX.type = 'button'; hintX.setAttribute('aria-label', 'Dismiss this message');
    hint.appendChild(hintText); hint.appendChild(hintX);

    var panel = el('section', 'e8sc-panel'); panel.id = 'e8sc-panel'; panel.hidden = true;
    panel.setAttribute('role', 'dialog'); panel.setAttribute('aria-label', 'Chat with ' + name); panel.tabIndex = -1;
    var head = el('div', 'e8sc-head');
    var headAv = el('span', 'e8sc-head-av', initial);
    if (cfg.figure && cfg.figure.avatar) {
      // 1.13.1: the figure's face in the header; if it fails to load the letter comes back
      var hi = el('img', 'e8sc-head-img'); hi.alt = ''; hi.decoding = 'async'; hi.src = cfg.figure.avatar;
      hi.addEventListener('error', function () { hi.remove(); headAv.textContent = initial; });
      headAv.textContent = ''; headAv.appendChild(hi);
    }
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
    if (bubble.className.indexOf('e8sc-fig') > -1) { root.classList.add('e8sc-has-fig'); fig = makeFigure(); }

    // ---------- messages ----------
    function scrollDown() { list.scrollTop = list.scrollHeight; }
    function addMsg(role, text) {
      var row = el('div', 'e8sc-row e8sc-' + role);
      var b = el('div', 'e8sc-msg'); b.setAttribute('dir', 'auto');
      if (role === 'bot') linkify(b, text); else b.textContent = text;
      row.appendChild(b); list.appendChild(row); scrollDown();
      return row;
    }
    // 1.13.2: an https address in a reply becomes a link. Built from text nodes and <a> elements only,
    // never from HTML; anything that is not a plain https URL stays text.
    function linkify(node, text) {
      text = String(text == null ? '' : text);
      var re = /https:\/\/[^\s<>"'`]+/g, last = 0, m;
      while ((m = re.exec(text))) {
        var raw = m[0].replace(/[.,;:!?)\]]+$/, ''), ok = false;
        try { var u = new URL(raw); ok = u.protocol === 'https:' && !u.username && !u.password; } catch (e) { ok = false; }
        if (!ok) continue;
        if (m.index > last) node.appendChild(doc.createTextNode(text.slice(last, m.index)));
        var a = el('a', 'e8sc-link', raw.replace(/^https:\/\/(www\.)?/, '').replace(/\/$/, ''));
        a.href = raw; a.target = '_blank'; a.rel = 'noopener noreferrer nofollow';
        node.appendChild(a);
        last = m.index + raw.length; re.lastIndex = last;
      }
      if (last < text.length) node.appendChild(doc.createTextNode(text.slice(last)));
    }
    // 1.13.2: ready-made questions under the greeting. A press sends that question; they go away with the first message.
    var quickBar = null;
    function dropQuick() { if (quickBar) { quickBar.remove(); quickBar = null; } }
    function addQuick() {
      var q = cfg.quick;
      if (!q || !q.length || quickBar) return;
      quickBar = el('div', 'e8sc-quick'); quickBar.setAttribute('role', 'group'); quickBar.setAttribute('aria-label', 'Suggested questions');
      q.forEach(function (t) {
        var c = el('button', 'e8sc-chip', t); c.type = 'button';
        c.addEventListener('click', function () { sendMessage(t); });
        quickBar.appendChild(c);
      });
      list.appendChild(quickBar); scrollDown();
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
      if (!on) { if (t) t.remove(); if (fig) fig.done('think'); return; }
      if (t) return;
      if (fig) fig.play('think');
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
      dropQuick();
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
              if (fig) fig.play('celebrate');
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

    // ---------- the optional animated corner figure (1.13.1) ----------
    // Clips: a webm with alpha (Chrome, Firefox) or a stacked H.264 mp4 (Safari, iOS and every WebKit): colour in the
    // top half, transparency as grey in the bottom half. WebKit shows a white box for HEVC-alpha and VP9-alpha video,
    // so the stacked clip plays in a hidden 2px video and every frame is painted into a transparent canvas.
    // The poster is always underneath and stays when there is no frame in 4 s, a clip fails, or motion is reduced.
    function makeFigure() {
      var F = cfg.figure, clips = F.clips || {};
      var wd = Math.max(100, Math.min(220, +F.wd || 150)), wm = Math.max(70, Math.min(140, +F.wm || 100));
      root.style.setProperty('--e8sc-fwd', wd + 'px'); root.style.setProperty('--e8sc-fwm', wm + 'px');
      root.style.setProperty('--e8sc-ratio', '1.5');
      var pic = el('img', 'e8sc-fig-img'); pic.alt = ''; pic.decoding = 'async'; pic.draggable = false;
      pic.setAttribute('fetchpriority', 'low');
      pic.addEventListener('load', function () {
        if (pic.naturalWidth > 0 && pic.naturalHeight > 0) root.style.setProperty('--e8sc-ratio', String(Math.round(pic.naturalHeight / pic.naturalWidth * 1000) / 1000));
      });
      pic.src = F.poster;
      bubble.appendChild(pic);

      var ua = navigator.userAgent || '';
      var wk = /iPhone|iPad|iPod/.test(ua) || (/Safari/.test(ua) && !/Chrome|Chromium|Edg|OPR|Android|Firefox/.test(ua)) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
      var kind = wk ? 'stacked' : (hasKind('webm') ? 'webm' : (hasKind('stacked') ? 'stacked' : ''));
      function hasKind(k) { for (var n in clips) if (clips[n] && clips[n][k]) return true; return false; }
      var rmMQ = window.matchMedia ? window.matchMedia('(prefers-reduced-motion:reduce)') : { matches: false };
      var api = { play: function () {}, done: function () {}, sheet: function () {} };
      if (!kind) return api;                                  // no clip for this browser: the poster stands

      var vid = null, cv = null, cx = null, wc = null, wx = null, out = null, W = 0, H = 0;
      var ready = false, live = false, dead = false, current = '', want = '', hovered = 0, paused = false, painting = false, lastT = -1, lastS = '';
      var gotTimer = 0, started = false, queue = '';
      var loopy = { idle: 1, think: 1 };

      function fail() {       // no frame in time, a canvas error, or a failed clip: the poster stays, nothing more is fetched
        if (dead) return; dead = true; live = false;
        root.classList.remove('e8sc-fig-live');
        try { if (vid) { vid.pause(); vid.removeAttribute('src'); vid.load(); } } catch (e) {}
      }
      function goLive() {
        if (live || dead) return; live = true; clearTimeout(gotTimer);
        root.classList.add('e8sc-fig-live');
      }
      function paint() {
        if (!painting) return;
        if (dead || paused || doc.hidden) { painting = false; return; }
        if (vid.readyState >= 2 && vid.videoWidth > 0 && (vid.currentTime !== lastT || vid.currentSrc !== lastS)) {
          lastT = vid.currentTime; lastS = vid.currentSrc;
          try {
            var w = vid.videoWidth, h2 = vid.videoHeight, h = h2 >> 1;
            if (w !== W || h !== H) {
              W = w; H = h; cv.width = W; cv.height = H; wc.width = W; wc.height = h2;
              out = cx.createImageData(W, H);
            }
            wx.drawImage(vid, 0, 0, W, h2);
            var a = wx.getImageData(0, 0, W, h2).data, o = out.data, n = W * H * 4;
            for (var i = 0; i < n; i += 4) {
              o[i] = a[i]; o[i + 1] = a[i + 1]; o[i + 2] = a[i + 2];
              var al = a[n + i + 1]; o[i + 3] = al < 10 ? 0 : al > 245 ? 255 : al;
            }
            cx.putImageData(out, 0, 0);
            goLive();
          } catch (e) { fail(); return; }
        }
        if (vid.requestVideoFrameCallback) vid.requestVideoFrameCallback(paint); else requestAnimationFrame(paint);
      }
      function startPaint() { if (kind === 'stacked' && !painting && !dead) { painting = true; paint(); } }

      function build() {
        started = true;
        vid = doc.createElement('video');
        vid.className = 'e8sc-fig-v'; vid.muted = true; vid.defaultMuted = true; vid.setAttribute('muted', '');
        vid.playsInline = true; vid.setAttribute('playsinline', ''); vid.setAttribute('webkit-playsinline', '');
        vid.preload = 'none'; vid.setAttribute('aria-hidden', 'true'); vid.tabIndex = -1; vid.disablePictureInPicture = true;
        vid.setAttribute('disableremoteplayback', '');
        if (kind === 'stacked') {
          cv = doc.createElement('canvas'); cv.className = 'e8sc-fig-cv'; cv.width = 2; cv.height = 2; cv.setAttribute('aria-hidden', 'true');
          cx = cv.getContext('2d'); wc = doc.createElement('canvas'); wx = wc.getContext('2d', { willReadFrequently: true });
          if (!cx || !wx) { fail(); return; }
          bubble.appendChild(cv);
          vid.classList.add('e8sc-fig-hid');
          vid.crossOrigin = 'anonymous';   // frames are read back into a canvas; the media is the site's own copy (imported on save), so this is same-origin
        }
        bubble.appendChild(vid);
        vid.addEventListener('playing', function () { if (kind === 'webm') goLive(); else startPaint(); });
        vid.addEventListener('ended', function () { if (!loopy[current]) show('idle'); });
        vid.addEventListener('error', function () {
          if (current === 'idle' || !clips.idle || !clips.idle[kind]) fail(); else { clips[current] = null; show('idle'); }
        });
        ready = true;
      }
      function src(name) { return clips[name] && clips[name][kind]; }
      function show(name) {
        if (!ready || dead || rmMQ.matches) return;
        if (!src(name)) { if (name === 'idle' || !src('idle')) return; name = 'idle'; }
        if (current === name && loopy[name] && !vid.paused) return;
        current = name; vid.loop = !!loopy[name];
        if (vid.getAttribute('data-n') !== name) { vid.setAttribute('data-n', name); vid.src = src(name); }
        else { try { vid.currentTime = 0; } catch (e) {} }
        vid.playbackRate = 1;
        if (!gotTimer && !live) gotTimer = setTimeout(function () { if (!live) fail(); }, 4000);
        var p = vid.play(); if (p && p.catch) p.catch(function () {});
        startPaint();
      }
      function resume() { if (paused || dead || !ready) return; if (!live || vid.paused) show(want === 'think' ? 'think' : (current || 'idle')); }

      api.play = function (name) {
        if (name === 'think') want = 'think';
        if (!started) { queue = name; return; }
        show(name);
      };
      api.done = function (name) { if (want === name) want = ''; if (current === name) show('idle'); };
      api.sheet = function (hidden) {
        if (!ready) { paused = hidden; return; }
        if (hidden) { paused = true; try { vid.pause(); } catch (e) {} } else if (paused) { paused = false; resume(); }
      };

      bubble.addEventListener('mouseenter', function () {
        var now = Date.now(); if (now - hovered < 6000) return; hovered = now;
        if (ready && current === 'idle' && !want) show('wave');
      });
      doc.addEventListener('visibilitychange', function () {
        if (!ready || dead) return;
        if (doc.hidden) { try { vid.pause(); } catch (e) {} } else if (!paused) resume();
      });

      // Lazy: nothing is fetched until the page's load event has passed, so the figure never competes with the page.
      function go() {
        if (rmMQ.matches) return;                        // reduced motion: the poster only, no clip is ever fetched
        build();
        if (paused) return;
        var q = queue; queue = '';     // a clip asked for before the page finished loading plays first
        show(q || 'idle');
      }
      var kick = function () { setTimeout(go, 300); };
      if (doc.readyState === 'complete') kick(); else window.addEventListener('load', kick, { once: true });
      return api;
    }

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
      if (fig) fig.sheet(v && phoneMQ.matches);   // phones: the figure is hidden under the sheet, so it stops
      if (v) {
        hideHint(true);
        if (!list.childNodes.length) {
          var g = cfg.greeting || ('Hi! Ask me anything about ' + name + '.');
          addMsg('bot', g); shown.push(name + ': ' + g);
          addQuick();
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
        if (fig) fig.play('wave');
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
