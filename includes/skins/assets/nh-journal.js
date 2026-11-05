(function () {
  var d = document, root = d.documentElement;
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  // the /blog/ excerpt repeats the title and the byline ahead of the story: set that fragment aside (presentation only)
  var strip = function (scope, cut) {
    Array.prototype.forEach.call(scope.querySelectorAll('.post-excerpt > p'), function (p) {
      var t = p.firstChild; if (!t || t.nodeType !== 3 || p.getAttribute('data-j')) return;
      p.setAttribute('data-j', '1');
      var m = t.nodeValue.match(/^[\s\S]*?\bBy National Homes\s*Published [A-Z][a-z]+ \d{1,2}, \d{4}(?:\s*·\s*Updated [A-Z][a-z]+ \d{1,2}, \d{4})?\s*/);
      if (m) { var s = d.createElement('span'); s.className = 'j-hide'; s.textContent = m[0]; t.nodeValue = t.nodeValue.slice(m[0].length); p.insertBefore(s, t); }
      // stories the theme's "Load More" adds arrive with a longer excerpt than the first page: shorten to the same length on screen
      if (cut && t.nodeValue.length > 240) { var r = d.createElement('span'); r.className = 'j-hide'; r.textContent = t.nodeValue.slice(t.nodeValue.lastIndexOf(' ', 230)); t.nodeValue = t.nodeValue.slice(0, t.nodeValue.lastIndexOf(' ', 230)) + '… '; p.insertBefore(r, t.nextSibling); }
    });
  };
  var list = d.querySelector('body.blog .blogs');
  if (list) {
    strip(list, false);
    if ('MutationObserver' in window) new MutationObserver(function () { strip(list, true); }).observe(list, { childList: true });
    // the posts page opens with six stories rather than the theme's three, so the index runs beside the whole sidebar:
    // the theme's own Load More is asked once on arrival (same request, same markup, the button keeps working after)
    var more = d.getElementById('load-more');
    if (more && window.jQuery && !more.getAttribute('data-search') && !more.getAttribute('data-slug')) jQuery(function () { setTimeout(function () { jQuery(more).trigger('click'); }, 0); });
  }
  var wrap = d.querySelector('.ed-skin [data-sb="article-wrap"],.ed-skin [data-8ight="article-wrap"]');
  if (wrap && !reduce) {
    var bar = d.createElement('div'); bar.className = 'j-progress'; bar.setAttribute('aria-hidden', 'true'); d.body.appendChild(bar);
    var tk = false; var up = function () { tk = false; var r = wrap.getBoundingClientRect(); bar.style.transform = 'scaleX(' + Math.min(1, Math.max(0, -r.top / Math.max(1, r.height - innerHeight))) + ')'; };
    addEventListener('scroll', function () { if (!tk) { tk = true; requestAnimationFrame(up); } }, { passive: true }); up();
  }
  if (reduce || !('IntersectionObserver' in window)) return;
  root.classList.add('j-motion');
  // the headline settles into place: painted at once (no opacity, no new markup), transform only
  var h = d.querySelector('.ed-skin h2.ed-title') || d.querySelector('body.blog .site-blog > .banner.hero-text h1');
  if (h) { h.classList.add('j-title'); requestAnimationFrame(function () { requestAnimationFrame(function () { h.classList.add('j-ready'); }); }); }
  var io = new IntersectionObserver(function (es) { es.forEach(function (x) { if (x.isIntersecting) { x.target.classList.add('j-in'); io.unobserve(x.target); } }); }, { rootMargin: '0px 0px -10% 0px' });
  var lines = d.querySelectorAll('.site-blog > .banner.hero-text, .ed-skin [data-sb="article-wrap"] > h2:not(.ed-title)');
  Array.prototype.forEach.call(lines, function (e) { e.classList.add('j-line'); io.observe(e); });
  var imgs = d.querySelectorAll('.ed-skin figure:not(.ed-lead-fig) img, body.blog .blogs > .post-item:not(:first-child) .row.post > img');
  Array.prototype.forEach.call(imgs, function (e) { if (e.getBoundingClientRect().top > innerHeight) { e.classList.add('j-img'); io.observe(e); } });
})();
