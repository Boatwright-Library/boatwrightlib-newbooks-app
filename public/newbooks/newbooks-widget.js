/*!
 * New Books carousel widget
 * Reads the JSON made by build_newbooks.php. Contains no API keys.
 *
 * Embed:
 *   <div class="newbooks"
 *        data-src="https://YOURSITE.com/newbooks/africana.json"
 *        data-heading="New in Africana Studies"></div>
 *   <script src="https://YOURSITE.com/newbooks/newbooks-widget.js" defer><\/script>  (written <\/script> so the file can also be pasted inline)
 *
 * Options (all optional, as data- attributes):
 *   data-src           JSON URL, or "#id" of a <script type="application/json"> on the page
 *   data-heading       Heading text (default: "New: <subject>")
 *   data-format        all | print | electronic   (default all)
 *   data-limit         max number of books shown
 *   data-hide-missing  "true" = drop books whose cover can't be found
 *   data-autoplay      seconds between automatic advances (off unless set; adds a pause button)
 *   data-more-url      link for a "See all new books" button
 * Colors and sizes: override --nbw-accent, --nbw-card-width, etc. in your own CSS.
 */
(function () {
  'use strict';

  var CSS = '\
.nbw{--nbw-accent:#7a1f2b;--nbw-text:#1d1d1f;--nbw-muted:#5f6368;--nbw-card-width:150px;--nbw-gap:18px;\
font-family:inherit;color:var(--nbw-text);position:relative;margin:1.5rem 0}\
.nbw *{box-sizing:border-box}\
.nbw-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px}\
.nbw-title{font-size:1.25rem;font-weight:600;margin:0}\
.nbw-ctrls{display:flex;gap:6px;flex-shrink:0}\
.nbw-btn{width:38px;height:38px;border-radius:50%;border:1px solid #c9c9cf;background:#fff;color:var(--nbw-text);\
cursor:pointer;display:inline-flex;align-items:center;justify-content:center;font-size:18px;line-height:1;padding:0}\
.nbw-btn:hover:not([disabled]){border-color:var(--nbw-accent);color:var(--nbw-accent)}\
.nbw-btn:focus-visible{outline:3px solid var(--nbw-accent);outline-offset:2px}\
.nbw-btn[disabled]{opacity:.35;cursor:default}\
.nbw-track{list-style:none;margin:0;padding:4px 2px 10px;display:flex;gap:var(--nbw-gap);overflow-x:auto;\
scroll-snap-type:x mandatory;scroll-behavior:smooth;scrollbar-width:thin;overscroll-behavior-x:contain}\
.nbw-item{flex:0 0 var(--nbw-card-width);min-width:0;max-width:var(--nbw-card-width);scroll-snap-align:start;margin:0}\
.nbw-link{display:block;position:relative;color:inherit;text-decoration:none;border-radius:6px}\
.nbw-link:focus-visible{outline:3px solid var(--nbw-accent);outline-offset:3px}\
.nbw-cover{position:relative;width:100%;aspect-ratio:2/3;border-radius:4px;overflow:hidden;background:#eceae6;\
box-shadow:0 1px 2px rgba(0,0,0,.12),0 4px 12px rgba(0,0,0,.08);transition:transform .15s ease,box-shadow .15s ease}\
.nbw-link:hover .nbw-cover{transform:translateY(-3px);box-shadow:0 2px 4px rgba(0,0,0,.14),0 10px 20px rgba(0,0,0,.12)}\
.nbw-cover img{width:100%;height:100%;object-fit:cover;display:block}\
.nbw-ph{position:absolute;inset:0;display:flex;flex-direction:column;justify-content:space-between;padding:14px 12px;\
color:#fff;font-size:.85rem;line-height:1.25;font-weight:600;background:var(--nbw-accent)}\
.nbw-ph small{font-weight:400;opacity:.85;font-size:.75rem}\
.nbw-ph:before{content:"";position:absolute;left:0;top:0;bottom:0;width:6px;background:rgba(0,0,0,.18)}\
.nbw-meta{padding-top:8px}\
.nbw-name{font-size:.9rem;font-weight:600;line-height:1.3;margin:0;display:-webkit-box;-webkit-line-clamp:3;\
-webkit-box-orient:vertical;overflow:hidden}\
.nbw-link:hover .nbw-name{color:var(--nbw-accent);text-decoration:underline}\
.nbw-by{font-size:.8rem;color:var(--nbw-muted);margin:3px 0 0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}\
.nbw-tags{display:flex;gap:4px;margin-top:6px;flex-wrap:wrap}\
.nbw-tag{font-size:.68rem;letter-spacing:.03em;text-transform:uppercase;padding:2px 6px;border-radius:3px;\
background:#f1efeb;color:#444;font-weight:600}\
.nbw-tag.e{background:#e6f0f7;color:#1c4f74}\
.nbw-more{display:inline-block;margin-top:6px;color:var(--nbw-accent);font-weight:600;font-size:.9rem}\
.nbw-msg{color:var(--nbw-muted);font-size:.9rem;padding:8px 0}\
.nbw-sr{position:absolute!important;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}\
@media (prefers-reduced-motion:reduce){.nbw-track{scroll-behavior:auto}.nbw-cover{transition:none}}';

  var PLACEHOLDER_COLORS = ['#7a1f2b', '#2f5d50', '#3b4a6b', '#7a5a1f', '#5a3b6b', '#1f5f7a'];
  var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text != null) e.textContent = text;
    return e;
  }

  function injectCss() {
    if (document.getElementById('nbw-css')) return;
    var s = el('style');
    s.id = 'nbw-css';
    s.textContent = CSS;
    document.head.appendChild(s);
  }

  function loadData(src) {
    if (src.charAt(0) === '#') {
      var node = document.querySelector(src);
      return Promise.resolve(JSON.parse(node.textContent));
    }
    return fetch(src, { credentials: 'omit' }).then(function (r) {
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.json();
    });
  }

  function placeholder(item, idx) {
    var ph = el('div', 'nbw-ph');
    ph.style.background = PLACEHOLDER_COLORS[idx % PLACEHOLDER_COLORS.length];
    ph.appendChild(el('span', null, item.title));
    if (item.author) ph.appendChild(el('small', null, item.author));
    ph.setAttribute('aria-hidden', 'true');
    return ph;
  }

  // Try each cover URL in turn. Syndetics answers "no cover" with a 1x1 image, so treat tiny images as missing.
  // The <img> is put inside the card (hidden under the placeholder) so the browser actually loads it;
  // with loading="lazy" it waits until the card scrolls near view.
  function setCover(box, item, idx, onMissing) {
    var urls = (item.covers || []).slice();
    var ph = placeholder(item, idx);
    box.appendChild(ph);
    function next() {
      var old = box.querySelector('img');
      if (old) box.removeChild(old);
      if (!urls.length) { setTimeout(onMissing, 0); return; }
      var img = document.createElement('img');
      img.alt = '';                       // the title is already in the link text
      img.loading = 'lazy';
      img.decoding = 'async';
      img.style.position = 'absolute';
      img.style.inset = '0';
      img.style.opacity = '0';
      img.onload = function () {
        if (img.naturalWidth < 20 || img.naturalHeight < 20) return next();
        img.style.opacity = '1';
        if (ph.parentNode) ph.parentNode.removeChild(ph);
      };
      img.onerror = next;
      img.src = urls.shift();
      box.appendChild(img);
    }
    next();
  }

  function build(root) {
    var o = root.dataset;
    var src = o.src;
    if (!src) return;
    root.classList.add('nbw');
    root.innerHTML = '<p class="nbw-msg">Loading new books…</p>';

    loadData(src).then(function (data) {
      var fmt = (o.format || 'all').toLowerCase();
      var items = (data.items || []).filter(function (it) {
        return fmt === 'all' || (it.formats || []).indexOf(fmt) !== -1;
      });
      if (o.limit) items = items.slice(0, parseInt(o.limit, 10));
      root.innerHTML = '';

      var headingText = o.heading || ('New: ' + (data.subject || 'books'));
      var head = el('div', 'nbw-head');
      var h = el('h2', 'nbw-title', headingText);
      h.id = 'nbw-' + Math.random().toString(36).slice(2, 9);
      var ctrls = el('div', 'nbw-ctrls');
      var prev = el('button', 'nbw-btn', '‹');
      var next = el('button', 'nbw-btn', '›');
      prev.type = next.type = 'button';
      prev.setAttribute('aria-label', 'Previous books');
      next.setAttribute('aria-label', 'Next books');
      head.appendChild(h);
      root.appendChild(head);

      if (!items.length) {
        root.appendChild(el('p', 'nbw-msg', 'No new books right now — check back soon.'));
        return;
      }

      var track = el('ul', 'nbw-track');
      track.setAttribute('aria-labelledby', h.id);
      track.tabIndex = 0;   // lets keyboard users scroll it with arrow keys

      items.forEach(function (it, idx) {
        var li = el('li', 'nbw-item');
        var link = el(it.url ? 'a' : 'div', 'nbw-link');
        if (it.url) { link.href = it.url; link.target = '_blank'; link.rel = 'noopener'; }

        var cover = el('div', 'nbw-cover');
        setCover(cover, it, idx, function () {
          if (o.hideMissing === 'true') { li.remove(); update(); }
        });

        var meta = el('div', 'nbw-meta');
        meta.appendChild(el('p', 'nbw-name', it.title + (it.subtitle ? ': ' + it.subtitle : '')));
        if (it.author) meta.appendChild(el('p', 'nbw-by', it.author));
        var tags = el('div', 'nbw-tags');
        (it.formats || []).forEach(function (f) {
          tags.appendChild(el('span', 'nbw-tag' + (f === 'electronic' ? ' e' : ''), f === 'electronic' ? 'eBook' : 'Print'));
        });
        meta.appendChild(tags);
        if (it.url) link.appendChild(el('span', 'nbw-sr', ' (opens in new tab)'));

        link.insertBefore(cover, link.firstChild);
        link.appendChild(meta);
        li.appendChild(link);
        track.appendChild(li);
      });

      function step() {
        var first = track.querySelector('.nbw-item');
        if (!first) return track.clientWidth;
        var gap = parseFloat(getComputedStyle(track).columnGap) || 0;
        var per = first.getBoundingClientRect().width + gap;
        return Math.max(per, Math.floor(track.clientWidth / per) * per);
      }
      function atEnd() { return track.scrollLeft + track.clientWidth >= track.scrollWidth - 4; }
      function update() {
        prev.disabled = track.scrollLeft <= 4;
        next.disabled = atEnd();
      }
      prev.addEventListener('click', function () { track.scrollBy({ left: -step() }); });
      next.addEventListener('click', function () { track.scrollBy({ left: step() }); });
      track.addEventListener('scroll', function () { window.requestAnimationFrame(update); }, { passive: true });
      window.addEventListener('resize', update);

      // Optional autoplay, with a pause button. Off for people who prefer reduced motion.
      var secs = parseFloat(o.autoplay);
      if (secs > 0 && !reduceMotion) {
        var paused = false, hovering = false;
        var pause = el('button', 'nbw-btn', '❚❚');
        pause.type = 'button';
        pause.style.fontSize = '12px';
        pause.setAttribute('aria-label', 'Pause automatic scrolling');
        pause.addEventListener('click', function () {
          paused = !paused;
          pause.textContent = paused ? '▶' : '❚❚';
          pause.setAttribute('aria-label', paused ? 'Start automatic scrolling' : 'Pause automatic scrolling');
        });
        ctrls.appendChild(pause);
        root.addEventListener('mouseenter', function () { hovering = true; });
        root.addEventListener('mouseleave', function () { hovering = false; });
        root.addEventListener('focusin', function () { hovering = true; });
        root.addEventListener('focusout', function () { hovering = false; });
        setInterval(function () {
          if (paused || hovering || document.hidden) return;
          if (atEnd()) track.scrollTo({ left: 0 }); else track.scrollBy({ left: step() });
        }, secs * 1000);
      }

      ctrls.appendChild(prev);
      ctrls.appendChild(next);
      head.appendChild(ctrls);
      root.appendChild(track);

      if (o.moreUrl) {
        var more = el('a', 'nbw-more', 'See all new books →');
        more.href = o.moreUrl;
        root.appendChild(more);
      }
      update();
    }).catch(function () {
      root.innerHTML = '';
      root.appendChild(el('p', 'nbw-msg', 'New books are unavailable right now.'));
    });
  }

  function init() {
    injectCss();
    var roots = document.querySelectorAll('.newbooks[data-src]:not(.nbw)');
    for (var i = 0; i < roots.length; i++) build(roots[i]);
  }

  window.NewBooksWidget = { init: init };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
