/* LDS — سلوكُ مكوّنات نظام التصميم: مخطّطاتٌ تفاعليّة، شبكةُ التكاملات، مرشّحُ القائمة، نمطُ التركيز.
   · بلا مكتبة: ما تحتاجه المنصّةُ من المخطّطات ثلاثةُ أنواع، وECharts ميغابايتٌ لكلِّ صفحة.
   · تحسينٌ تدريجيّ: الجدولُ داخل الشكل هو الأصل — بلا سكربت تبقى الأرقامُ مقروءة.
   · نصوصُ البيانات تُكتب textContent حصراً. */
(function () {
  'use strict';
  if (window.__lds) return; window.__lds = 1;
  var NS = 'http://www.w3.org/2000/svg';
  function el(n, a, p) { var e = document.createElementNS(NS, n); for (var k in a) e.setAttribute(k, a[k]); if (p) p.appendChild(e); return e; }
  function h(n, c, t) { var e = document.createElement(n); if (c) e.className = c; if (t != null) e.textContent = t; return e; }
  // ثلاثُ خاناتٍ حين يحملها الرقم (الدينارُ ألفُ فلس: 12.345 لا 12.35)، والنسبةُ خانتان
  var fmt = new Intl.NumberFormat('en-US', { maximumFractionDigits: 3 }), fmt2 = new Intl.NumberFormat('en-US', { maximumFractionDigits: 2 });
  function num(v, unit) { return (unit === '٪' || unit === '%' ? fmt2 : fmt).format(v); }
  function nice(m) { if (m <= 0) return 1; var p = Math.pow(10, Math.floor(Math.log10(m))), f = m / p; return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10) * p; }
  /* short:من */
  /* المبلغُ المختصر، بقاعدة `Money\ShortAmount` على الخادم حرفاً بحرف: خانتان على الأكثر، وما سقطت منه خانةٌ يسبقه «نحو».
     يُحسب بأعدادٍ صحيحة من نصّ الرقم لا بعائم، والحالاتُ في tests/Fixtures/money/short-amounts.json */
  function shortParts(v, places) {
    var s = typeof v === 'number' ? v.toFixed(6) : String(v), neg = s[0] === '-', p = s.replace(/^[-+]/, '').split('.');
    var B = BigInt, half = function (a, b) { return (a * B(2) + b) / (b * B(2)); }, ten = function (n) { return B('1' + '0'.repeat(n)); }, one = ten(places);
    var f = p[1] || '', m = half(B((p[0] || '0') + f), ten(f.length > places ? f.length - places : 0)) * ten(f.length < places ? places - f.length : 0);
    function put(n, d, trim) { var t = String(n).padStart(d + 1, '0'), w = t.slice(0, t.length - d), r = d ? t.slice(-d) : ''; if (trim) r = r.replace(/0+$/, ''); return (neg && m > B(0) ? '−' : '') + w.replace(/\B(?=(\d{3})+$)/g, ',') + (r ? '.' + r : ''); }
    if (m < B(10000) * one) return { about: false, number: put(m, places), unit: '' };
    var U = [[ten(9), 'مليار'], [ten(6), 'مليون'], [ten(3), 'ألف']], i = 0; while (m < U[i][0] * one) i++;
    var c = half(m * B(100), U[i][0] * one); if (i && c >= B(100000)) c = half(m * B(100), U[--i][0] * one);
    return { about: c * U[i][0] * one !== m * B(100), number: put(c, 2, true), unit: U[i][1] };
  }
  /* علامةُ المحور: الرقمُ معزولُ الاتجاه بمحارفه، فنصُّ الرسم لا يحمل bdi */
  function short(v) { var t = v.toFixed(6).replace(/\.?0+$/, ''), p = shortParts(t, (t.split('.')[1] || '').length); return (p.about ? 'نحو ' : '') + '\u2066' + p.number + '\u2069' + (p.unit ? ' ' + p.unit : ''); }
  /* short:إلى */

  /* ما اتّصل من القياسات، مواضعَ: ينتهي الخطُّ عند فترةٍ بلا رقم ويبدأ بعدها، ولا يُرسم فوقها خطٌّ لم يقسه أحد */
  function runs(v) { var out = [], r = null; v.forEach(function (x, i) { if (x == null) { r = null; return; } if (!r) out.push(r = []); r.push(i); }); return out; }
  function at(p) { return p[0].toFixed(1) + ' ' + p[1].toFixed(1); }
  var hid = 0;
  function hatch(svg) {
    if (!svg.dataset.hatch) {
      var id = svg.dataset.hatch = 'ldsh' + (++hid), p = el('pattern', { id: id, width: 7, height: 7, patternUnits: 'userSpaceOnUse', patternTransform: 'rotate(45)' }, el('defs', {}, svg));
      el('rect', { width: 2, height: 7, 'class': 'nh' }, p);
    }
    return 'url(#' + svg.dataset.hatch + ')';
  }

  function chart(fig) {
    var src = fig.querySelector('script[type="application/json"]'), d;
    try { d = JSON.parse(src.textContent); } catch (e) { return; }
    var W = Math.max(280, fig.clientWidth || 600), H = d.height || 220, rtl = getComputedStyle(fig).direction === 'rtl';
    var n = d.labels.length, all = [];
    d.series.forEach(function (s) { s.data.forEach(function (v) { if (v != null) all.push(+v); }); });
    if (d.target != null) all.push(+d.target);
    if (!n || !all.length) return;
    var lo = Math.min(0, Math.min.apply(null, all)), step = nice((Math.max.apply(null, all) - lo) / 4 || 1);
    var top = Math.max(step, Math.ceil(Math.max.apply(null, all) / step) * step); lo = Math.floor(lo / step) * step;
    var ax = 44; for (var a0 = lo; a0 <= top + step / 1e3; a0 += step) ax = Math.max(ax, 16 + short(a0).replace(/[\u2066\u2069]/g, '').length * 6.4);
    var pad = { t: 10, b: 26, l: rtl ? 8 : ax, r: rtl ? ax : 8 }, iw = W - pad.l - pad.r, ih = H - pad.t - pad.b;
    function y(v) { return pad.t + ih * (1 - (v - lo) / (top - lo)); }
    function x(i) { var c = iw / n, p = c * i + c / 2; return rtl ? W - pad.r - p : pad.l + p; }
    var old = fig.querySelector('svg'); if (old) old.remove();
    var svg = el('svg', { viewBox: '0 0 ' + W + ' ' + H, role: 'group', 'aria-label': d.title || 'مخطّط' });
    var g = el('g', { 'class': 'grid' }, svg);
    for (var t = lo; t <= top + step / 1e3; t += step) {
      el('line', { x1: pad.l, x2: W - pad.r, y1: y(t), y2: y(t) }, g);
      el('text', { x: rtl ? W - pad.r + 8 : pad.l - 8, y: y(t) + 4, 'text-anchor': rtl ? 'end' : 'start', direction: 'rtl' }, g).textContent = short(t);
    }
    var every = Math.ceil(n / Math.max(2, Math.floor(iw / 64)));
    d.labels.forEach(function (l, i) { if (i % every === 0) el('text', { x: x(i), y: H - 7, 'text-anchor': 'middle' }, svg).textContent = l; });
    var cur = el('line', { 'class': 'cur', y1: pad.t, y2: pad.t + ih }, svg);
    var bars = d.series.filter(function (s) { return (s.type || d.type) === 'bar'; }), bi = 0, cw = iw / n;
    // فترةٌ لا رقمَ لها أرضُها مخطّطة، فلا يقرؤها أحدٌ صفراً (F-008)
    d.labels.forEach(function (l, i) { if (d.series.every(function (s) { return s.data[i] == null; })) el('rect', { 'class': 'nul', x: x(i) - cw / 2, y: pad.t, width: cw, height: ih, fill: hatch(svg) }, svg); });
    d.series.forEach(function (s, si) {
      var c = s.color || 'var(--c' + (si % 6 + 1) + ')';
      if ((s.type || d.type) === 'bar') {
        var bw = Math.min(26, cw * .68 / bars.length), k = bi++;
        s.data.forEach(function (v, i) {
          var off = (k - (bars.length - 1) / 2) * (bw + 2) * (rtl ? -1 : 1);
          if (v == null) { if (d.series.some(function (o) { return o.data[i] != null; })) el('rect', { 'class': 'nul', x: x(i) + off - bw / 2, y: pad.t, width: bw, height: ih, fill: hatch(svg) }, svg); return; }
          var hh = Math.max(v ? 2 : 0, Math.abs(y(v) - y(0)));
          el('rect', { 'class': 'br', x: x(i) + off - bw / 2, y: Math.min(y(v), y(0)), width: bw, height: hh, rx: Math.min(4, bw / 3), style: 'fill:' + c + ';animation-delay:' + i * 25 + 'ms' }, svg);
        });
      } else {
        var rs = runs(s.data).map(function (r) { return r.map(function (i) { return [x(i), y(s.data[i])]; }); }), len = 1;
        if (!rs.length) return;
        // قياسٌ وحيدٌ بين فراغين: شرطةٌ بعرض فترته، فقد قيس ولا يُسقط
        var path = rs.map(function (r) { return r.length > 1 ? 'M' + r.map(at).join('L') : 'M' + at([r[0][0] - cw / 4, r[0][1]]) + 'L' + at([r[0][0] + cw / 4, r[0][1]]); }).join('');
        if (d.type === 'area') rs.forEach(function (r) { if (r.length > 1) el('path', { 'class': 'ar', d: 'M' + r.map(at).join('L') + 'L' + r[r.length - 1][0] + ' ' + y(0) + 'L' + r[0][0] + ' ' + y(0) + 'Z', style: 'fill:' + c }, svg); });
        var ln = el('path', { 'class': 'ln', d: path, style: 'stroke:' + c }, svg);
        var tail = rs[rs.length - 1], last = tail[tail.length - 1]; el('circle', { 'class': 'pt', cx: last[0], cy: last[1], r: 4.5, style: 'fill:' + c }, svg);
        rs.forEach(function (r) { r.forEach(function (p, j) { if (j) len += Math.hypot(p[0] - r[j - 1][0], p[1] - r[j - 1][1]); }); });
        ln.style.setProperty('--len', Math.ceil(Math.max(len, cw)));
      }
    });
    if (d.target != null) el('line', { 'class': 'tgt', x1: pad.l, x2: W - pad.r, y1: y(d.target), y2: y(d.target) }, svg);
    var tip = fig.querySelector('.lds-tip') || fig.appendChild(h('div', 'lds-tip')); tip.setAttribute('aria-hidden', 'true');
    function show(i) {
      tip.textContent = ''; tip.appendChild(h('div', '', d.labels[i]));
      d.series.forEach(function (s, si) {
        var r = h('div'), dot = h('i'); dot.style.background = s.color || 'var(--c' + (si % 6 + 1) + ')';
        r.appendChild(dot); r.appendChild(document.createTextNode(s.name)); r.appendChild(h('b', '', s.data[i] == null ? 'بلا قياس' : num(s.data[i], d.unit) + (d.unit ? ' ' + d.unit : ''))); tip.appendChild(r);
      });
      var k = svg.clientWidth / W, w = tip.offsetWidth, px = x(i) * k; cur.setAttribute('x1', x(i)); cur.setAttribute('x2', x(i)); cur.style.opacity = 1;
      tip.style.transform = 'translate(' + Math.max(0, Math.min(svg.clientWidth - w, px + (px > svg.clientWidth / 2 ? -w - 12 : 12))) + 'px,6px)'; tip.classList.add('on');
    }
    function hide() { tip.classList.remove('on'); cur.style.opacity = 0; }
    d.labels.forEach(function (l, i) {
      var c = el('rect', { 'class': 'hit', x: x(i) - cw / 2, y: pad.t, width: cw, height: ih, tabindex: i === n - 1 ? 0 : -1, role: 'img',
        'aria-label': l + ': ' + d.series.map(function (s) { return s.name + ' ' + (s.data[i] == null ? 'بلا قياس' : num(s.data[i], d.unit) + (d.unit ? ' ' + d.unit : '')); }).join('، ') }, svg);
      c.addEventListener('pointerenter', function () { show(i); }); c.addEventListener('focus', function () { show(i); }); c.addEventListener('blur', hide);
    });
    svg.addEventListener('pointerleave', hide);
    svg.addEventListener('keydown', function (e) {
      var hs = [].slice.call(svg.querySelectorAll('.hit')), i = hs.indexOf(e.target), m = { ArrowLeft: rtl ? 1 : -1, ArrowRight: rtl ? -1 : 1 }[e.key];
      if (e.key === 'Escape') { hide(); return; }
      if (i < 0 || !m || !hs[i + m]) return;
      e.preventDefault(); hs[i].setAttribute('tabindex', -1); hs[i + m].setAttribute('tabindex', 0); hs[i + m].focus();
    });
    fig.insertBefore(svg, fig.firstChild);
    fig.dataset.w = fig.clientWidth;
  }

  /* الدونات: القطعةُ ومفتاحُها يُضيئان معاً */
  function donut(w) {
    var cs = w.querySelectorAll('.donut circle'), ls = w.querySelectorAll('.dlegend>span');
    [cs, ls].forEach(function (set) {
      set.forEach(function (e, i) {
        e.addEventListener('pointerenter', function () { w.classList.add('dim'); [cs[i], ls[i]].forEach(function (z) { if (z) z.classList.add('hot'); }); });
        e.addEventListener('pointerleave', function () { w.classList.remove('dim'); w.querySelectorAll('.hot').forEach(function (z) { z.classList.remove('hot'); }); });
      });
    });
  }

  /* الشبكة: منحنًى من كلِّ تكاملٍ إلى المركز، ونبضةٌ تسير على الخطّ العامل وحدَه */
  function net(m) {
    var s = m.querySelector('svg'), hub = m.querySelector('.nethub'); if (!s || !hub || getComputedStyle(s).display === 'none') return;
    s.textContent = ''; var b = m.getBoundingClientRect(), hb = hub.getBoundingClientRect(), still = matchMedia('(prefers-reduced-motion: reduce)').matches;
    s.setAttribute('viewBox', '0 0 ' + b.width + ' ' + b.height);
    m.querySelectorAll('.netnode').forEach(function (nd, i) {
      var r = nd.getBoundingClientRect(), right = r.left > hb.left, x1 = (right ? r.left : r.right) - b.left, y1 = r.top + r.height / 2 - b.top;
      var x2 = (right ? hb.right + 9 : hb.left - 9) - b.left, y2 = hb.top + hb.height / 2 - b.top, mx = (x1 + x2) / 2;
      var out = nd.dataset.dir === 'out', t = nd.dataset.tone, id = 'np' + i;
      var A = 'M' + x1 + ' ' + y1 + 'C' + mx + ' ' + y1 + ' ' + mx + ' ' + y2 + ' ' + x2 + ' ' + y2, B = 'M' + x2 + ' ' + y2 + 'C' + mx + ' ' + y2 + ' ' + mx + ' ' + y1 + ' ' + x1 + ' ' + y1;
      el('path', { d: out ? B : A, 'class': t, id: id }, s);
      if (t === 'ok' && !still) { var c = el('circle', { r: 4 }, s); el('animateMotion', { dur: '2.8s', repeatCount: 'indefinite', path: out ? B : A, begin: i * .4 + 's' }, c); }
    });
  }

  /* كلُّ حقلٍ له اسم: عنوانٌ مجاورٌ بلا for يُربط به (فتعمل النقرةُ عليه أيضاً)، وإلا فتلميحُه أو خيارُه الأول */
  var uid = 0;
  function names(root) {
    root.querySelectorAll('input:not([type=hidden]):not([type=submit]):not([type=button]),select,textarea').forEach(function (c) {
      if ((c.labels && c.labels.length) || c.getAttribute('aria-label') || c.getAttribute('aria-labelledby') || c.title) return;
      var n = c, l = null, i = 0;
      while (!l && n && i++ < 2 && n.tagName !== 'FORM') { for (var s = n.previousElementSibling; s; s = s.previousElementSibling) { if (s.tagName === 'LABEL' && !s.htmlFor && !s.querySelector('input,select,textarea')) { l = s; break; } if (/^(INPUT|SELECT|TEXTAREA)$/.test(s.tagName)) break; } n = n.parentElement; }
      if (l) { if (!c.id) c.id = 'lf' + (++uid); l.htmlFor = c.id; return; }
      var row = c.closest('.setrow,tr,li'), t = c.placeholder || (c.tagName === 'SELECT' && c.options[0] && !c.options[0].value && c.options[0].text) || (row && row.querySelector('b,.lbl,th,td') || {}).textContent;
      if (t && t.trim()) c.setAttribute('aria-label', t.trim().replace(/\s+/g, ' ').slice(0, 90));
    });
  }

  function scan(root) {
    root = root && root.querySelectorAll ? root : document;
    names(root);
    root.querySelectorAll('.lds-chart:not([data-on])').forEach(function (f) { f.dataset.on = 1; chart(f); });
    root.querySelectorAll('.donutwrap:not([data-on])').forEach(function (f) { f.dataset.on = 1; donut(f); });
    root.querySelectorAll('.netmap:not([data-on])').forEach(function (f) { f.dataset.on = 1; net(f); });
    var seen = root.querySelectorAll('.lds-chart:not([data-seen]),.donut:not([data-seen])');
    seen.forEach(function (f) { f.dataset.seen = 1; if (!io) { f.classList.add('go'); return; } io.observe(f); });
  }
  /* الرسمُ يتحرّك أوّلَ ما يُرى لا خارجَ المرأى */
  var io = window.IntersectionObserver ? new IntersectionObserver(function (es) { es.forEach(function (e) { if (e.isIntersecting) { e.target.classList.add('go'); io.unobserve(e.target); } }); }, { threshold: .25 }) : null;
  var rz; addEventListener('resize', function () {
    clearTimeout(rz); rz = setTimeout(function () {
      document.querySelectorAll('.lds-chart').forEach(function (f) { if (Math.abs(f.clientWidth - (f.dataset.w || 0)) > 4) chart(f); });
      document.querySelectorAll('.netmap').forEach(net);
    }, 150);
  });

  /* مرشّحُ القائمة الجانبيّة: يفتح ما طابق ويُخفي ما سواه، والمحوُ يعيدها كما كانت */
  document.addEventListener('input', function (e) {
    if (!e.target.matches || !e.target.matches('[data-nav-filter]')) return;
    var q = e.target.value.trim().toLowerCase(), nav = e.target.closest('.navpanel').querySelector('nav'), hits = 0;
    nav.querySelectorAll('details').forEach(function (d) {
      if (d.dataset.was === undefined) d.dataset.was = d.open ? 1 : 0;
      var own = d.querySelector('summary').textContent.toLowerCase().indexOf(q) > -1, any = false;
      d.querySelectorAll('.ni').forEach(function (a) { var ok = !q || own || a.textContent.toLowerCase().indexOf(q) > -1; a.hidden = !ok; if (ok) { any = true; if (q) hits++; } });
      d.hidden = !any; d.open = q ? any : d.dataset.was === '1';
      if (!q) delete d.dataset.was;
    });
    nav.querySelectorAll('.navsection,.pinrow,nav>.ni').forEach(function (s) { s.hidden = !!q; });
    var none = nav.querySelector('.navnone'); if (none) none.hidden = !q || hits > 0;
  });
  document.addEventListener('keydown', function (e) {
    if (e.target.matches && e.target.matches('[data-nav-filter]')) {
      if (e.key === 'Escape') { e.target.value = ''; e.target.dispatchEvent(new Event('input', { bubbles: true })); }
      if (e.key === 'Enter') { var a = document.querySelector('.navpanel nav details:not([hidden]) .ni:not([hidden])'); if (a && e.target.value) { e.preventDefault(); a.click(); } }
    }
    if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && e.code === 'KeyB' && !/^(INPUT|TEXTAREA)$/.test(e.target.tagName) && !e.target.isContentEditable) { e.preventDefault(); focusMode(); }
  });
  /* السكةُ واللوحة: ضغطةٌ على مجالٍ تفتح ما تحته وحدَه، و«☰» القائمةَ كاملة، والدبوسُ (Ctrl+B) يُبقيها بجانب الصفحة */
  var R = document.documentElement;
  function panel(key) {
    var pn = document.getElementById('navpanel'); if (!pn) return;
    var solo = key && key !== '*', hit = null;
    pn.querySelectorAll('nav>details').forEach(function (d) { var me = d.dataset.nav === key; d.classList.toggle('sel', me && solo); if (me && solo) { hit = d; d.open = true; } });
    pn.classList.toggle('solo', !!hit && R.dataset.dock !== '1');
    document.querySelectorAll('.uxrail [data-rail]').forEach(function (b) { b.setAttribute('aria-expanded', b.dataset.rail === key); });
    document.body.classList.toggle('nav', !!key);
    pn.dataset.key = key || '';
    if (hit && R.dataset.dock === '1') hit.scrollIntoView({ block: 'nearest' });
  }
  function focusMode() {
    var on = R.dataset.dock !== '1';
    if (on) R.dataset.dock = '1'; else delete R.dataset.dock;
    try { localStorage.setItem('lyn_dock', on ? '1' : ''); } catch (x) { }
    panel(''); document.querySelectorAll('[data-focus-toggle]').forEach(function (b) { b.setAttribute('aria-pressed', on); });
    dispatchEvent(new Event('resize'));
  }
  document.addEventListener('click', function (e) {
    var q = e.target.closest ? e.target : null; if (!q) return;
    var t = q.closest('[data-focus-toggle],[data-focus-search]'), r = q.closest('[data-rail]');
    if (r && !e.ctrlKey && !e.metaKey && !e.shiftKey) {
      e.preventDefault(); var pn = document.getElementById('navpanel'), open = document.body.classList.contains('nav');
      return panel(open && pn.dataset.key === r.dataset.rail && r.closest('.uxrail') ? '' : r.dataset.rail);
    }
    if (t && t.hasAttribute('data-focus-search')) { var g = document.getElementById('gq'); R.dataset.msearch = 1; if (g) { scrollTo(0, 0); g.focus(); } return; }
    if (t) return focusMode();
    if (document.body.classList.contains('nav') && !q.closest('.navpanel,[data-body-toggle]')) panel('');
  });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' || !document.body.classList.contains('nav')) return;
    var b = document.querySelector('.uxrail [aria-expanded=true]'); panel(''); if (b) b.focus();
  });
  /* اسمُ الوجهة بجانب أيقونتها: عنصرٌ واحدٌ ثابتٌ خارج السكة كي لا تقصّه */
  var tip = document.body.appendChild(h('div', 'uxtip')); tip.setAttribute('aria-hidden', 'true');
  function say(e) {
    var b = e.target.closest ? e.target.closest('[data-tip]') : null;
    if (!b || e.type === 'pointerout' || e.type === 'focusout') { tip.classList.remove('on'); return; }
    tip.textContent = b.dataset.tip; var r = b.getBoundingClientRect(), w = tip.offsetWidth;
    tip.style.top = r.top + r.height / 2 - tip.offsetHeight / 2 + 'px';
    tip.style.left = (r.left > innerWidth / 2 ? r.left - w - 14 : r.right + 14) + 'px'; tip.classList.add('on');
  }
  document.addEventListener('click', function () { tip.classList.remove('on'); });
  ['pointerover', 'pointerout', 'focusin', 'focusout'].forEach(function (n) { document.addEventListener(n, say); });
  /* شريطُ الحالة في صفحة السجل: ضغطةٌ تُغيّرها بمسار كانبان نفسِه، ورسالةُ الخادم تُقال كما هي */
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-stage] button:not(.on):not(:disabled)') : null; if (!b) return;
    var bar = b.closest('[data-stage]'), all = bar.querySelectorAll('button'), was = [].map.call(all, function (x) { return x.disabled; });
    all.forEach(function (x) { x.disabled = true; }); b.classList.add('busy');
    fetch(bar.dataset.stage, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify({ status: b.dataset.v }) })
      .then(function (r) { if (r.ok) return location.reload(); return r.json().catch(function () { return {}; }).then(function (d) { if (r.status === 428 && d.url) return void (location.href = d.url); throw d.message || 'تعذّر تغيير الحالة'; }); })
      .catch(function (m) { b.classList.remove('busy'); all.forEach(function (x, i) { x.disabled = was[i]; }); window.Hub && Hub.toast(typeof m === 'string' ? m : 'تعذّر الاتصال — لم تتغيّر الحالة', 1); });
  });
  /* البلاطُ والنقاط: محطّةُ Tab واحدة، والأسهمُ بين الأجزاء، وما يُقرأ تحت الرسم هو ما كتبه الخادم */
  function roam() {
    document.querySelectorAll('[data-roam]:not([data-on])').forEach(function (g) {
      g.dataset.on = 1;
      var all = [].slice.call(g.querySelectorAll('[data-say]')), out = g.closest('section').querySelector('[data-read]'), idle = out.textContent;
      function at(b) { all.forEach(function (x) { x.tabIndex = x === b ? 0 : -1; }); }
      function read(e) { var b = e.target.closest('[data-say]'); if (b) out.textContent = b.dataset.say; }
      g.addEventListener('pointerover', read);
      g.addEventListener('focusin', function (e) { read(e); at(e.target.closest('[data-say]')); });
      g.addEventListener('pointerleave', function () { out.textContent = g.contains(document.activeElement) ? document.activeElement.dataset.say : idle; });
      g.addEventListener('keydown', function (e) {
        var rtl = getComputedStyle(g).direction === 'rtl', d = { ArrowLeft: rtl ? 1 : -1, ArrowRight: rtl ? -1 : 1, ArrowDown: 1, ArrowUp: -1 }[e.key], i = all.indexOf(document.activeElement);
        if (e.key === 'Home') i = 0; else if (e.key === 'End') i = all.length - 1; else if (d) i = (i + d + all.length) % all.length; else return;
        e.preventDefault(); all[i].focus();
      });
      at(all[0]);
    });
    /* رسومٌ صغيرةٌ على الأسابيع نفسِها: الأسبوعُ المختارُ واحدٌ فيها كلِّها */
    document.querySelectorAll('[data-side]:not([data-on])').forEach(function (s) {
      s.dataset.on = 1;
      var r = s.querySelector('input[type=range]'), week = s.querySelector('[data-week]'), last = +r.max; r.hidden = false;
      function show(i) {
        s.querySelectorAll('.bars').forEach(function (b) { [].forEach.call(b.children, function (x, k) { x.classList.toggle('at', k === i); }); b.parentNode.querySelector('[data-now]').textContent = b.children[i].dataset.v; });
        week.textContent = s.querySelector('.bars').children[i].dataset.w; r.setAttribute('aria-valuetext', week.textContent);
      }
      r.addEventListener('input', function () { show(+r.value); });
      s.addEventListener('pointerover', function (e) { var b = e.target.closest('.bars i'); if (b) { r.value = [].indexOf.call(b.parentNode.children, b); show(+r.value); } });
      show(last);
    });
  }
  document.addEventListener('htmx:afterSettle', function (e) { scan(e.target); cards(); forms(); roam(); });
  /* النموذج: القائمةُ القصيرة مقاطعُ تُضغط (والقائمةُ الأصلية تبقى هي ما يُرسَل)، وسكةُ الأقسام تمتلئ بما مُلئ */
  function forms() {
    document.querySelectorAll('.ff select.inp:not([multiple]):not([data-seg])').forEach(function (sel) {
      sel.dataset.seg = 1;
      var o = [].slice.call(sel.options).filter(function (x) { return x.value !== ''; });
      if (o.length < 2 || o.length > 5 || o.reduce(function (a, x) { return a + x.text.length; }, 0) > 46 || sel.closest('.ff-ref')) return;
      var g = h('div', 'segsel'), lab = document.querySelector('label[for="' + sel.id + '"]');
      g.setAttribute('role', 'radiogroup'); if (lab) g.setAttribute('aria-label', lab.textContent.replace('*', '').trim());
      o.forEach(function (x) { var b = h('button', '', x.text); b.type = 'button'; b.setAttribute('role', 'radio'); b.dataset.v = x.value; g.appendChild(b); });
      function paint() { var any = false; [].forEach.call(g.children, function (b) { var on = b.dataset.v === sel.value; any = any || on; b.setAttribute('aria-checked', on); b.tabIndex = on ? 0 : -1; }); if (!any) g.children[0].tabIndex = 0; }
      function pick(b) { sel.value = b.dataset.v === sel.value && !sel.required ? '' : b.dataset.v; sel.dispatchEvent(new Event('input', { bubbles: true })); sel.dispatchEvent(new Event('change', { bubbles: true })); }
      g.addEventListener('click', function (e) { var b = e.target.closest('button'); if (b) pick(b); });
      g.addEventListener('keydown', function (e) { var d = { ArrowLeft: 1, ArrowDown: 1, ArrowRight: -1, ArrowUp: -1 }[e.key]; if (!d) return; if (document.dir !== 'rtl' && /Left|Right/.test(e.key)) d = -d; e.preventDefault(); var i = ([].indexOf.call(g.children, document.activeElement) + d + g.children.length) % g.children.length; g.children[i].focus(); if (g.children[i].dataset.v !== sel.value) pick(g.children[i]); });
      sel.addEventListener('change', paint); sel.addEventListener('invalid', function (e) { e.preventDefault(); g.scrollIntoView({ block: 'center' }); g.children[0].focus(); g.closest('.fld').classList.add('haserr'); });
      sel.addEventListener('change', function () { g.closest('.fld').classList.remove('haserr'); });
      sel.parentNode.insertBefore(g, sel); paint();
    });
    document.querySelectorAll('.ff.multi:not([data-on])').forEach(function (ff) {
      ff.dataset.on = 1; var secs = [].slice.call(ff.querySelectorAll('.ff-s')), nav = {};
      ff.querySelectorAll('[data-ff]').forEach(function (a) { nav['ff-' + a.dataset.ff] = a.parentNode; });
      function fill() { secs.forEach(function (s) { var f = [].slice.call(s.querySelectorAll('.fld')), n = f.filter(function (x) { return [].some.call(x.querySelectorAll('input:not([type=search]),select,textarea'), function (i) { return i.type === 'checkbox' || i.type === 'radio' ? i.checked : i.value !== ''; }); }).length, li = nav[s.id];
        if (li) { li.style.setProperty('--f', (f.length ? n / f.length * 100 : 0) + '%'); li.classList.toggle('full', n > 0 && n === f.length); } }); }
      ff.addEventListener('input', fill); ff.addEventListener('change', fill); fill(); setTimeout(fill, 400);
      function here() { var c = secs[0]; secs.forEach(function (s) { if (s.getBoundingClientRect().top < innerHeight * .38) c = s; }); secs.forEach(function (s) { nav[s.id] && nav[s.id].classList.toggle('here', s === c); }); }
      addEventListener('scroll', here, { passive: true }); here();
    });
  }
  forms(); roam();
  /* الجدولُ على الجوال بطاقات: كلُّ خليةٍ تحمل اسمَ عمودها. المصفوفاتُ العريضة والمدموجة تبقى جدولاً يُمرَّر */
  function cards() {
    document.querySelectorAll('table.tbl:not([data-cards])').forEach(function (t) {
      var th = t.tHead && t.tHead.rows.length === 1 ? [].slice.call(t.tHead.rows[0].cells) : [];
      if (th.length < 3 || th.length > 12 || t.classList.contains('matrix')) return;
      var rows = [].slice.call(t.tBodies).reduce(function (a, b) { return a.concat([].slice.call(b.rows)); }, []);
      if (!rows.length || rows.some(function (r) { return r.cells.length !== th.length && r.cells.length !== 1; })) return;
      t.dataset.cards = 1; t.setAttribute('role', 'table');
      rows.forEach(function (r) { r.setAttribute('role', 'row'); if (r.cells.length === 1) return;
        [].forEach.call(r.cells, function (c, i) { c.setAttribute('role', 'cell'); var n = th[i].textContent.replace(/[▲▼]/g, '').trim(); if (n) c.dataset.l = n; if (/^[—–-]?$/.test(c.textContent.trim()) && !c.querySelector('input,button,a,img,svg,select')) c.classList.add('nil'); }); });
    });
  }
  cards();
  /* رسومُ الطبقة المشتركة تُطلق pick، والوجهةُ على العنصر نفسِه (~ مكانَ المفتاح) */
  document.addEventListener('pick', function (e) { var u = e.target.dataset && e.target.dataset.pickUrl; if (u) location.href = u.replace('~', encodeURIComponent(e.detail)); });
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { scan(document); }); else scan(document);
})();
