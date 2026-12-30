/* صفحاتُ الورق: تبديلُ وثيقةِ العارض، ومرشّحُ القوائم. بلا سكربت تبقى الوثيقةُ الأولى وكلُّ الصفوف. */
(function () {
  'use strict';
  function ready(f) { if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', f); else f(); }
  function tabs(box) {
    if (box.dataset.on) return; box.dataset.on = 1;
    var t = [].slice.call(box.querySelectorAll('[role=tab]'));
    function go(b, focus) {
      t.forEach(function (x) { var on = x === b; x.setAttribute('aria-selected', on); x.tabIndex = on ? 0 : -1; var p = document.getElementById(x.getAttribute('aria-controls')); if (p) p.hidden = !on; });
      if (focus) b.focus();
    }
    t.forEach(function (b, i) {
      b.tabIndex = b.getAttribute('aria-selected') === 'true' ? 0 : -1;
      b.addEventListener('click', function () { go(b); });
      b.addEventListener('keydown', function (e) {
        var d = { ArrowLeft: 1, ArrowRight: -1, ArrowDown: 1, ArrowUp: -1 }[e.key]; if (!d) return;
        if (document.dir !== 'rtl' && /Left|Right/.test(e.key)) d = -d;
        e.preventDefault(); go(t[(i + d + t.length) % t.length], true);
      });
    });
  }
  function scan() { document.querySelectorAll('[data-wq-tabs]').forEach(tabs); }
  ready(scan); document.addEventListener('htmx:afterSettle', scan);
})();
