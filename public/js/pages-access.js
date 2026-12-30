/* صفحاتُ الوصول والأمن والإعدادات. لا مكتبة، والنموذجُ يعمل بدونه: المربّعاتُ أصليّة */
(function () {
  'use strict';
  function $$(s, r) { return [].slice.call((r || document).querySelectorAll(s)); }

  /* ═ محرّرُ الدور ═ */
  function role(form) {
    var q = form.querySelector('#mxq'), none = form.querySelector('#mxnone'), count = form.querySelector('#mxcount'),
      only = form.querySelector('#mxonly'), openAll = form.querySelector('#mxopen');
    var rows = $$('.mxrow:not(.finerow)', form), groups = $$('.mxgrp', form);
    function boxes(r) { return $$('.mxbox', r); }
    function fineOf(r) { return form.querySelector('.finerow[data-for="' + r.dataset.mod + '"]'); }
    function granted(r) { var f = fineOf(r); return boxes(r).some(function (b) { return b.checked; }) || !!(f && f.querySelector('input:checked')); }

    function recount() {
      var sum = { v: 0, a: 0, e: 0, d: 0 }, n = 0, total = rows.length || 1;
      rows.forEach(function (r) {
        var top = '', bs = boxes(r);
        bs.forEach(function (b) { if (b.checked) { sum[b.dataset.op]++; if (!top || b.dataset.op !== 'v') top = b.dataset.op; } });
        if (top) n++;
        $$('[data-at="' + r.dataset.mod + '"]', form).forEach(function (i) { i.dataset.top = top; });
        r.classList.toggle('on', !!top);
        var f = fineOf(r), c = r.querySelector('[data-fc]');
        if (f && c) { c.textContent = $$('input:checked', f).length; c.classList.toggle('on', c.textContent !== '0'); }
      });
      count.textContent = n + ' وحدة مُفعَّلة';
      Object.keys(sum).forEach(function (k) { var d = form.querySelector('[data-sum="' + k + '"]'); d.querySelector('b').textContent = sum[k]; d.style.setProperty('--p', sum[k] / total * 100 + '%'); });
      groups.forEach(function (g) { g.querySelector('[data-gcount]').textContent = $$('.mxrow.on', g).length; });
      form.querySelector('[data-hot]').textContent = $$('.hot input:checked', form).length;
      form.querySelector('[data-fr]').textContent = $$('#frlist select', form).filter(function (s) { return s.value; }).length;
    }

    // الكتابة تستلزم العرض — في الشاشة كما في الحفظ، فلا يرى المستخدم حالةً لا تعمل
    form.addEventListener('change', function (e) {
      var b = e.target;
      if (b.classList.contains('mxbox')) {
        var bs = boxes(b.closest('tr'));
        if (b.checked && b.dataset.op !== 'v') bs[0].checked = true;
        if (!b.checked && b.dataset.op === 'v') bs.forEach(function (x) { x.checked = false; });
      }
      if (b.closest('.frrow')) b.closest('.frrow').dataset.mode = b.value;
      recount();
    });

    form.addEventListener('click', function (e) {
      var t = e.target.closest('button'); if (!t || t.type !== 'button') return;
      if (t.hasAttribute('data-row-toggle')) {
        var bs = boxes(t.closest('tr')), all = bs.every(function (b) { return b.checked; });
        bs.forEach(function (b) { b.checked = !all; }); recount();
      } else if (t.dataset.col || t.dataset.gcol) {
        var op = t.dataset.col || t.dataset.gcol, rs = (t.dataset.gcol ? $$('.mxrow:not(.finerow)', t.closest('.mxgrp')) : rows).filter(function (r) { return r.style.display !== 'none'; });
        // رأسُ العمود يبدّل: مؤشَّرٌ كلُّه ⇒ يُسحب
        var off = op === 'none' || (t.dataset.gcol && rs.every(function (r) { return r.querySelector('[data-op="' + op + '"]').checked; }));
        rs.forEach(function (r) { boxes(r).forEach(function (b) {
          if (op === 'none' || (off && (op === 'v' || b.dataset.op === op))) b.checked = false;
          else if (!off && (b.dataset.op === op || b.dataset.op === 'v')) b.checked = true;
        }); }); recount();
      } else if (t.dataset.fine) {
        var fr = form.querySelector('.finerow[data-for="' + t.dataset.fine + '"]');
        fr.dataset.open = fr.dataset.open === '1' ? '0' : '1';
        t.setAttribute('aria-expanded', fr.dataset.open === '1'); filter();
      } else if (t.dataset.set !== undefined) {
        var set = t.dataset.set, gb = $$('.mxbox', t.closest('.mxgrp'));
        // **هذه الأزرار تُسند لا تُضيف**: يُعَدُّ ما سيُزال ويُقال قبل وقوعه
        var lose = gb.filter(function (b) { return b.checked && set.indexOf(b.dataset.op) < 0; }).length;
        if (lose && !confirm('سيُزال ' + lose + ' تأشيراً قائماً من هذه المجموعة. متابعة؟')) return;
        gb.forEach(function (b) { b.checked = set.indexOf(b.dataset.op) > -1; }); recount();
      }
    });

    // صفُّ الدقيقة يظهر إن كان مفتوحاً، أو طابق البحثُ اسمَ صلاحيّةٍ فيه بعينها
    function filter() {
      var t = (q.value || '').trim().toLowerCase(), mine = only.getAttribute('aria-pressed') === 'true', shown = 0;
      rows.forEach(function (r) {
        var ok = (!t || r.dataset.q.indexOf(t) > -1) && (!mine || granted(r)), f = fineOf(r);
        r.style.display = ok ? '' : 'none'; if (ok) shown++;
        if (f) f.style.display = ok && (f.dataset.open === '1' || (t && f.dataset.qf.indexOf(t) > -1)) ? '' : 'none';
      });
      groups.forEach(function (g) {
        var vis = $$('.mxrow', g).some(function (r) { return r.style.display !== 'none'; });
        g.style.display = vis ? '' : 'none'; if ((t || mine) && vis) g.open = true;
      });
      none.style.display = shown ? 'none' : '';
    }
    q.addEventListener('input', filter);
    q.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    only.addEventListener('click', function () { only.setAttribute('aria-pressed', only.getAttribute('aria-pressed') !== 'true'); filter(); });
    openAll.addEventListener('click', function () {
      var on = openAll.dataset.open !== '1'; groups.forEach(function (g) { g.open = on; });
      openAll.dataset.open = on ? '1' : '0'; openAll.textContent = on ? 'اطوِ الكل' : 'افتح الكل';
    });

    // مُنتقي قيود الحقول: صفٌّ لكل قيدٍ يُضبط — فلا يحمل الطلب إلا ما ضُبط فعلاً
    var cat = {}; try { cat = JSON.parse(form.querySelector('#fr-catalog').textContent); } catch (e) { /* يبقى المنتقي فارغاً */ }
    var m = form.querySelector('#fr-mod'), f = form.querySelector('#fr-field'), mode = form.querySelector('#fr-mode'),
      list = form.querySelector('#frlist'), empty = form.querySelector('#frempty');
    m.addEventListener('change', function () {
      f.length = 1; f.disabled = !cat[m.value];
      (cat[m.value] || { fields: [] }).fields.forEach(function (x) { f.add(new Option(x.l, x.k)); });
    });
    form.querySelector('#fr-add').addEventListener('click', function () {
      if (!m.value || !f.value || list.querySelector('[name="fr[' + m.value + '][' + f.value + ']"]')) return;
      var r = document.createElement('div'), a = document.createElement('span'), b = document.createElement('b'), s = document.createElement('select');
      r.className = 'frrow'; r.dataset.mode = mode.value; a.textContent = cat[m.value].label; b.textContent = f.options[f.selectedIndex].text;
      s.className = 'inp'; s.name = 'fr[' + m.value + '][' + f.value + ']'; s.setAttribute('aria-label', 'قيد ' + b.textContent);
      s.add(new Option('قراءة فقط', 'ro')); s.add(new Option('مخفي', 'hide')); s.add(new Option('أزِل القيد', '')); s.value = mode.value;
      r.append(a, b, s); list.appendChild(r); if (empty) empty.style.display = 'none'; f.value = ''; recount();
    });
    recount();
  }

  /* ═ الإعدادات: قسمٌ واحدٌ يُعرض، والبحثُ يفتحها كلَّها، والمرساةُ تفتح قسمَ مفتاحِها ═ */
  function settings(root) {
    var q = root.querySelector('#setq'), only = root.querySelector('#setrisk'), none = root.querySelector('#setnone'), dirty = root.querySelector('#setdirty');
    var panes = $$('.st-pane', root), links = $$('[data-pane]', root), foot = root.querySelector('.st-foot'), cur = '';
    function show(id) {
      cur = id; root.classList.remove('all');
      panes.forEach(function (p) { p.classList.toggle('on', p.id === id); p.style.display = ''; $$('.setrow', p).forEach(function (r) { r.style.display = ''; }); });
      links.forEach(function (a) { if (a.dataset.pane === id) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current'); });
      foot.hidden = !root.querySelector('.setgrp.on') && !dirty.textContent; none.style.display = 'none';
    }
    function run() {
      var t = (q.value || '').trim().toLowerCase(), r = only.checked, shown = 0;
      if (!t && !r) { show(cur || panes[0].id); return; }
      root.classList.add('all'); foot.hidden = false;
      panes.forEach(function (p) {
        if (!p.classList.contains('setgrp')) { p.style.display = 'none'; return; }
        var vis = 0;
        $$('.setrow', p).forEach(function (row) { var ok = (!t || row.dataset.q.indexOf(t) > -1) && (!r || row.dataset.risk === '1'); row.style.display = ok ? '' : 'none'; if (ok) { vis++; shown++; } });
        p.style.display = vis ? '' : 'none';
      });
      none.style.display = shown ? 'none' : '';
    }
    function go(hash, jump) {
      var el = hash && document.getElementById(hash), p = el && el.closest('.st-pane'); if (!p) return false;
      q.value = ''; only.checked = false; show(p.id);
      if (el !== p) { var d = el.querySelector('details'); if (d) d.open = true; el.classList.add('hit'); if (jump) el.scrollIntoView({ block: 'center' }); }
      return true;
    }
    root.classList.add('js');
    links.forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); history.replaceState(null, '', '#' + a.dataset.pane); go(a.dataset.pane); if (innerWidth < 901) root.querySelector('.st-main').scrollIntoView(); else scrollTo({ top: Math.min(scrollY, root.offsetTop) }); }); });
    addEventListener('hashchange', function () { go(decodeURIComponent(location.hash.slice(1)), true); });
    q.addEventListener('input', run); only.addEventListener('change', run);
    var form = root.querySelector('.lx-form'), first = {};
    function val(i) { return i.type === 'checkbox' ? i.checked : i.value; }
    $$('input,select,textarea', form).forEach(function (i) { if (i.name && i.type !== 'hidden') first[i.name] = val(i); });
    form.addEventListener('input', function (e) {
      var n = Object.keys(first).filter(function (k) { var i = form.elements[k]; return i && val(i) !== first[k]; });
      dirty.textContent = n.length ? n.length + (n.length > 10 || n.length < 3 ? ' تغيير' : ' تغييرات') + ' لم تُحفظ' : '';
      var row = e.target.closest('.setrow'); if (row) { row.classList.toggle('dirty', n.indexOf(e.target.name) > -1); if (row.dataset.risk === '1' && n.indexOf(e.target.name) > -1) row.querySelector('details').open = true; }
    });
    var err = root.querySelector('.st-pane .ferr'), plan = root.querySelector('#transfer .st-prev');
    if (!go(decodeURIComponent(location.hash.slice(1)), true)) show(err ? err.closest('.st-pane').id : plan ? 'transfer' : panes[0].id);
  }

  var st = document.querySelector('.st'); if (st) settings(st);
  var rf = document.getElementById('roleform'); if (rf) role(rf);
})();
