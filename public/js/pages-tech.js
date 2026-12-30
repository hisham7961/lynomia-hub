/* صفحاتُ التقنية: اختيارُ محطةٍ أو عقدةٍ يفتح لوحتَها، وأسلاكُ شبكة التكاملات تُرسم بحالتها.
   بلا سكربت: اللوحاتُ كلُّها ظاهرة والمحطاتُ روابطُ إليها. */
(function () {
  'use strict';
  if (window.__tc) return; window.__tc = 1;
  var NS = 'http://www.w3.org/2000/svg';
  function own(set, sel) { return [].filter.call(set.querySelectorAll(sel), function (n) { return n.closest('[data-tc-set]') === set; }); }
  function open(set, id, quiet) {
    var ps = own(set, '[data-tc-panel]'), hit = ps.some(function (p) { return p.dataset.tcPanel === id; }); if (!hit) return false;
    ps.forEach(function (p) { p.hidden = p.dataset.tcPanel !== id; });
    own(set, '[data-tc-pick]').forEach(function (b) { b.setAttribute('aria-current', b.dataset.tcPick === id ? 'true' : 'false'); });
    if (!quiet) set.dispatchEvent(new CustomEvent('tc:open', { detail: id }));
    wires(); return true;
  }
  function reveal(id) {
    var t = id && document.getElementById(id); if (!t) return;
    for (var p = t.closest('[data-tc-panel]'); p; p = p.parentElement.closest('[data-tc-panel]')) { var s = p.closest('[data-tc-set]'); if (s) open(s, p.dataset.tcPanel, true); }
    for (var d = t.closest('details'); d; d = d.parentElement.closest('details')) d.open = true;
    if (!t.matches('[data-tc-panel]')) t.scrollIntoView({ block: 'start' });
  }
  function wires() {
    document.querySelectorAll('.tc-net').forEach(function (m) {
      var s = m.querySelector('svg'), hub = m.querySelector('.tc-hub'); if (!s || !hub) return; s.textContent = '';
      var b = m.getBoundingClientRect(), h = hub.getBoundingClientRect(); if (!b.width || getComputedStyle(s).display === 'none') return;
      s.setAttribute('viewBox', '0 0 ' + b.width + ' ' + b.height); var still = matchMedia('(prefers-reduced-motion: reduce)').matches;
      m.querySelectorAll('.tc-node').forEach(function (n, i) {
        var r = n.getBoundingClientRect(), right = r.left > h.left, x1 = (right ? r.left : r.right) - b.left, y1 = r.top + r.height / 2 - b.top;
        var x2 = (right ? h.right - 6 : h.left + 6) - b.left, y2 = h.top + h.height / 2 - b.top, mx = (x1 + x2) / 2, back = n.dataset.dir === 'out';
        var d = back ? 'M' + x2 + ' ' + y2 + 'C' + mx + ' ' + y2 + ' ' + mx + ' ' + y1 + ' ' + x1 + ' ' + y1 : 'M' + x1 + ' ' + y1 + 'C' + mx + ' ' + y1 + ' ' + mx + ' ' + y2 + ' ' + x2 + ' ' + y2;
        var p = document.createElementNS(NS, 'path'); p.setAttribute('d', d); p.setAttribute('class', 'w-' + n.dataset.tone + (n.getAttribute('aria-current') === 'true' ? ' sel' : '')); s.appendChild(p);
        if (n.dataset.tone === 'ok' && !still) { var c = document.createElementNS(NS, 'circle'); c.setAttribute('r', 5); var a = document.createElementNS(NS, 'animateMotion'); a.setAttribute('dur', '3s'); a.setAttribute('begin', i * .5 + 's'); a.setAttribute('repeatCount', 'indefinite'); a.setAttribute('path', d); c.appendChild(a); s.appendChild(c); }
        if (n.dataset.tone === 'bad') { var L = p.getTotalLength(), q = p.getPointAtLength(L / 2), x = document.createElementNS(NS, 'path'); x.setAttribute('d', 'M' + (q.x - 7) + ' ' + (q.y - 7) + 'l14 14m0-14l-14 14'); x.setAttribute('class', 'cut'); s.appendChild(x); }
      });
    });
  }
  function scan() {
    document.querySelectorAll('[data-tc-set]:not([data-on])').forEach(function (set) {
      set.dataset.on = 1; var first = set.dataset.tcSet || (own(set, '[data-tc-panel]')[0] || { dataset: {} }).dataset.tcPanel; if (first) open(set, first, true);
    });
    wires(); if (location.hash.length > 1) { try { reveal(decodeURIComponent(location.hash.slice(1))); } catch (e) {} }
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-tc-pick]');
    if (b && !e.ctrlKey && !e.metaKey && !e.shiftKey) {
      var set = b.closest('[data-tc-set]'); if (set && open(set, b.dataset.tcPick)) { e.preventDefault(); if (matchMedia('(max-width:900px)').matches && set.dataset.tcFar !== undefined) own(set, '[data-tc-panel]:not([hidden])')[0].scrollIntoView({ block: 'nearest' }); }
      return;
    }
    var a = e.target.closest && e.target.closest('a[href^="#"]'); if (a && a.getAttribute('href').length > 1) setTimeout(function () { reveal(a.getAttribute('href').slice(1)); }, 0);
  });
  document.addEventListener('keydown', function (e) {
    var b = e.target.closest && e.target.closest('[data-tc-pick]'); if (!b || !/^Arrow/.test(e.key)) return;
    var set = b.closest('[data-tc-set]'), all = own(set, '[data-tc-pick]').filter(function (x) { return x.offsetParent; }), rtl = getComputedStyle(set).direction === 'rtl';
    var d = { ArrowDown: 1, ArrowUp: -1, ArrowLeft: rtl ? 1 : -1, ArrowRight: rtl ? -1 : 1 }[e.key], n = all[(all.indexOf(b) + d + all.length) % all.length]; e.preventDefault(); n.focus(); open(set, n.dataset.tcPick);
  });
  /* البحثُ داخل قائمةٍ معروضةٍ كلِّها في الصفحة */
  document.addEventListener('input', function (e) {
    var k = e.target.dataset && e.target.dataset.tcFind; if (!k) return; var q = e.target.value.trim().toLowerCase();
    document.querySelectorAll(k).forEach(function (n) { n.hidden = !!q && n.textContent.toLowerCase().indexOf(q) < 0; });
  });
  addEventListener('hashchange', function () { reveal(location.hash.slice(1)); });
  var rz; addEventListener('resize', function () { clearTimeout(rz); rz = setTimeout(wires, 120); });
  document.addEventListener('toggle', function () { wires(); }, true);
  document.addEventListener('htmx:afterSettle', scan);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan); else scan();
  addEventListener('load', wires);
})();
