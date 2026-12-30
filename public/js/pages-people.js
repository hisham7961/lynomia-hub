/* صفحاتُ الناس والعمل: التقويمُ يبدّل يومَه في مكانه، والدليلُ يُرشَّح. بلا سكربت: كلُّ يومٍ رابطٌ يعمل. */
(function () {
  'use strict';
  if (window.__pePeople) return; window.__pePeople = 1;
  document.addEventListener('click', function (e) {
    var a = e.target.closest('[data-pe-day]'), cal = document.querySelector('[data-pe-cal]');
    if (!a || !cal || e.metaKey || e.ctrlKey || e.shiftKey || e.button) return;
    var d = a.dataset.peDay, to = cal.querySelector('[data-pe-agenda="' + d + '"]');
    if (!to) return;
    e.preventDefault(); e.stopPropagation();
    cal.querySelectorAll('[data-pe-agenda]').forEach(function (s) { s.hidden = s !== to; });
    document.querySelectorAll('[data-pe-day][aria-current]').forEach(function (x) { x.removeAttribute('aria-current'); });
    document.querySelectorAll('li>[data-pe-day="' + d + '"],.pe-month [data-pe-day="' + d + '"]').forEach(function (x) { x.setAttribute('aria-current', 'date'); });
    history.replaceState(history.state, '', a.href);
    if (innerWidth < 900) cal.querySelector('.pe-day').scrollIntoView({ block: 'nearest', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
  }, true);
  /* ترشيحٌ في المتصفح بلا استعلام: المجموعةُ الفارغة تختفي معه */
  document.addEventListener('input', function (e) {
    var q = e.target.closest('[data-pe-q]'); if (!q) return;
    var t = q.value.trim().toLowerCase();
    document.querySelectorAll('[data-q]').forEach(function (c) { c.hidden = !!t && c.dataset.q.indexOf(t) < 0; });
    document.querySelectorAll('[data-pe-group]').forEach(function (g) { g.hidden = !!t && !g.querySelector('[data-q]:not([hidden])'); });
  });
  /* لوحُ التكوين: تغييرُ العرض أو الطول يُرى مكانَه قبل الحفظ */
  document.addEventListener('change', function (e) {
    var m = /^([wh])\[/.exec(e.target.name || ''), li = m && e.target.closest('.pe-canvas .witem');
    if (li) li.style.setProperty(m[1] === 'w' ? '--w' : '--m', e.target.value);
  });
  /* على الجوال يُفتح شريطُ الشهر على يومه لا على أوّله */
  var at = document.querySelector('.pe-river ol [aria-current],.pe-river ol .now'), ol = at && at.closest('ol');
  if (ol && ol.scrollWidth > ol.clientWidth) ol.scrollLeft += at.getBoundingClientRect().left - ol.getBoundingClientRect().left - ol.clientWidth / 2;
})();
