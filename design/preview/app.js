import { icon, still } from '../kit/kit.js';
import * as D from './data.js';
import * as X from './parts.js';
import A from './a.js'; import B from './b.js'; import C from './c.js';
const DIR = { a: A, b: B, c: C }, NAME = { a: 'أ: المسارات', b: 'ب: الأوراق', c: 'ج: الأشرطة' }, COS = ['كل الشركات', 'شركة الأفق', 'النخيل للتجارة', 'البشائر للخدمات'];
const PAGES = D.MODS.map((m) => [m[1], m[0]]);
const S = { dir: 'a', page: 'home', theme: 'dark', phone: false, sel: 2, pid: 0, bucket: null, band: 'h1', dept: 'الكل', pst: 'الكل', q: '', pview: 'cards', tview: 'lines', tproj: 'الكل', ftab: 'day', nf: 'all', read: [], group: 0, sets: {}, saved: {}, node: 'if', ran: [], chat: [], over: '', sq: '', co: COS[0], trail: ['home'], appr: D.approvals(), tasks: D.T.map((t) => ({ ...t })), form: { type: 'إجازة سنوية', a: '2027-01-04', b: '2027-01-09' } };
const root = document.getElementById('scr'), bar = document.getElementById('bar'), $ = (q) => root.querySelector(q);
let timer, back;
const fix = (el) => { el.querySelectorAll('[data-l]').forEach((e) => (e.style.insetInlineStart = `${e.dataset.l}%`)); el.querySelectorAll('[data-w]').forEach((e) => (e.style.width = `${e.dataset.w}%`)); el.querySelectorAll('[data-v]').forEach((e) => e.style.setProperty('--v', e.dataset.v)); el.querySelectorAll('[data-d]').forEach((e) => (e.style.gridColumnStart = +e.dataset.d + 1)); el.querySelectorAll('[data-g]').forEach((e) => (e.style.flexGrow = e.dataset.g)); };
function render(fresh) {
  const sc = $('.pg,.sheet')?.closest('main')?.scrollTop, act = document.activeElement?.id;
  root.className = `ux d${S.dir.toUpperCase()} pg-${S.page}${fresh ? ' fresh' : ''}`; root.dataset.ux = S.theme;
  root.innerHTML = DIR[S.dir].page(S) + X.overlay(S) + '<div class="toast" role="status"></div>'; fix(root);
  const m = $('main'); if (m && !fresh && sc) m.scrollTop = sc;
  if (act && !fresh) document.getElementById(act)?.focus();
  document.getElementById('box').className = S.phone ? 'phone' : ''; document.body.dataset.t = S.theme;
  bar.querySelectorAll('[data-dir]').forEach((b) => b.setAttribute('aria-pressed', b.dataset.dir === S.dir));
  bar.querySelector('select').value = S.page;
  const ph = document.getElementById('ph'), th = document.getElementById('th'); ph.setAttribute('aria-pressed', S.phone); ph.innerHTML = icon(S.phone ? 'desktop' : 'phone', 19); th.innerHTML = icon(S.theme === 'dark' ? 'sun' : 'moon', 19);
  const h = `#${S.dir}-${S.page}`; if (location.hash !== h) history.replaceState(null, '', h);
}
const go = (p, keep) => { if (p === 'login') S.trail = ['home']; else if (!keep) { const i = S.trail.indexOf(p); S.trail = i >= 0 ? S.trail.slice(0, i + 1) : [...S.trail, p].slice(-4); } S.page = p; S.over = ''; S.sq = ''; S.band = { home: 'h1', person: 'p1', tasks: 't0' }[p] || S.band; if (p === 'approvals' && !S.sel) S.sel = 2; render(true); };
const toast = (t) => { const e = $('.toast'); e.textContent = t; e.classList.add('on'); clearTimeout(timer); timer = setTimeout(() => e.classList.remove('on'), 3200); };
const ask = (q) => { const f = D.QA.find((x) => x.q === q) || { a: 'هذه تجربة تصميم بلا مساعد متصل، فأجيب عن الأسئلة المقترحة فقط. في النظام الفعلي يجيب Hub من سجلاتك المسموحة.', src: [] }; const m = { ...f, q, wait: 1 }; S.chat.push(m); if (S.page !== 'ask') go('ask'); else render(); setTimeout(() => { m.wait = 0; if (S.page === 'ask') { render(); const c = [...root.querySelectorAll('.ai')].pop(); c?.scrollIntoView({ block: 'nearest', behavior: still() ? 'auto' : 'smooth' }); } }, 900); };
const open = (o) => { back = document.activeElement?.dataset?.a; S.over = o; render(); setTimeout(() => $('.dlg input,.dlg textarea,.dlg button,.index button')?.focus(), 30); };
const close = () => { S.over = ''; S.bad = 0; S.sq = ''; render(); if (back) $(`[data-a="${back}"]`)?.focus(); };
const DO = {
  go, search: () => open('search'), index: () => (S.over === 'index' ? close() : open('index')), close, form: () => open('form'), toast,
  person: (i) => { S.pid = +i; go('person'); }, appr: (i) => { S.sel = +i; go('approvals'); }, sel: (i) => { S.sel = +i; if (S.page !== 'approvals') go('approvals'); else render(); },
  bucket: (k) => { S.bucket = +k; render(); }, node: (k) => { S.node = k; render(); }, band: (k) => { S.band = S.band === k ? '' : k; render(); }, group: (k) => { S.group = +k; if (S.dir !== 'c' && S.group < 0) S.group = 0; render(); },
  set: (k, v) => { S[k] = v; render(); }, trail: (i) => { S.trail = S.trail.slice(0, +i + 1); go(S.trail.at(-1), 1); },
  ok: (i) => { const a = S.appr.find((x) => x.id === +i); a.done = 'معتمد'; a.at = 4; render(); toast(`اعتُمد «${a.name}» وانتقل إلى التنفيذ`); },
  reject: (i) => { S.oid = +i; open('reject'); }, undo: (i) => { const a = S.appr.find((x) => x.id === +i); a.done = ''; a.at = 3; render(); toast('عاد الطلب إلى قائمتك'); },
  move: (i) => { const t = S.tasks.find((x) => x.id === +i); t.state = t.state === 'جديدة' ? 'قيد التنفيذ' : 'منجزة'; render(); toast(`«${t.name}» الآن ${t.state}`); },
  clear: () => { S.q = ''; S.dept = S.pst = 'الكل'; render(); }, co: () => { S.co = COS[(COS.indexOf(S.co) + 1) % 4]; render(); toast(`${S.co}: في النظام الفعلي تُعاد قراءة كل الأرقام لهذه الشركة`); },
  note: (i) => { const n = D.NOTES.find((x) => x.id === +i); if (!S.read.includes(n.id)) S.read.push(n.id); if (n.go) { if (n.go === 'person') S.pid = 1; go(n.go); } else render(); }, readall: () => { S.read = D.NOTES.map((n) => n.id); render(); toast('كل الإشعارات مقروءة'); },
  sw: (k, v) => { S.sets[k] = v === '1'; render(); }, unset: () => { S.sets = {}; render(); }, saveset: () => { S.saved = { ...S.saved, ...S.sets }; S.sets = {}; render(); toast('في النظام الفعلي تُحفظ الإعدادات وتُسجل في التدقيق'); },
  qa: (i) => ask(D.QA[i].q), prop: (i, t) => { S.chat[i].did = t; render(); }, ftype: (t) => { S.form.type = t; render(); },
  run: () => { const o = ['in', 'if', 'nt', 'tk', 'st']; S.ran = []; let i = 0; const n = () => { S.ran = o.slice(0, ++i); S.node = o[i - 1]; if (S.page !== 'flow') return; render(); if (i < o.length) setTimeout(n, still() ? 60 : 650); else toast('اكتملت التجربة بلا أخطاء، ولم يُحفظ شيء'); }; n(); },
};
const fire = (v) => { const [k, ...r] = v.split(':'); DO[k]?.(...r); };
root.addEventListener('click', (e) => { const t = e.target.closest('[data-a]'); if (t) fire(t.dataset.a); });
root.addEventListener('pick', (e) => { const k = e.target.dataset.e; k ? DO[k](e.detail) : DO.sel(e.detail); });
root.addEventListener('keydown', (e) => { if ((e.key === 'Enter') && e.target.matches('tr[data-a]')) fire(e.target.dataset.a); });
addEventListener('keydown', (e) => { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); open('search'); } if (e.key === 'Escape' && S.over) close(); if (e.key === 'Tab' && S.over) { const f = [...root.querySelectorAll('.dlg :is(button,input,textarea,select):not(:disabled),.index button')]; if (f.length) { const a = f[0], z = f.at(-1); if (e.shiftKey && document.activeElement === a) { e.preventDefault(); z.focus(); } else if (!e.shiftKey && document.activeElement === z) { e.preventDefault(); a.focus(); } } } });
root.addEventListener('input', (e) => { const i = e.target.id; if (i === 'pq') { S.q = e.target.value; const p = e.target.selectionStart; render(); const x = document.getElementById('pq'); x.focus(); x.setSelectionRange(p, p); } if (i === 'sq') { S.sq = e.target.value; const p = e.target.selectionStart; render(); const x = document.getElementById('sq'); x.focus(); x.setSelectionRange(p, p); } });
root.addEventListener('change', (e) => { const c = e.target.dataset.c; if (c === 'dept') { S.dept = e.target.value; render(); } if (c === 'fa' || c === 'fb') { if (e.target.value) S.form[c[1]] = e.target.value; render(); } if (e.target.dataset.s) { S.sets[e.target.dataset.s] = e.target.value; render(); } });
root.addEventListener('submit', (e) => { e.preventDefault(); const f = e.target.dataset.f; if (f === 'login') { S.trail = ['home']; go('home', 1); } if (f === 'ask') { const v = $('#aq').value.trim(); if (v) ask(v); } if (f === 'cmd') { const v = $('#cq').value.trim(), m = v && D.MODS.find((x) => x[0].includes(v)); if (m) go(m[1]); else if (v) ask(v); } if (f === 'leave') { close(); toast('في النظام الفعلي يُرسل الطلب ويظهر في الموافقات'); } if (f === 'reject') { if (!$('#why').value.trim()) { S.bad = 1; render(); $('#why').focus(); return; } const a = S.appr.find((x) => x.id === S.oid); a.done = 'مرفوض'; close(); toast(`رُفض «${a.name}» ووصل السبب إلى مقدمه`); } });
bar.innerHTML = `<div class="dirs" role="group" aria-label="الاتجاه">${Object.entries(NAME).map(([k, n]) => `<button data-dir="${k}">${n}</button>`).join('')}</div><label><span class="vh">الصفحة</span><select id="pgs">${PAGES.map(([k, n]) => `<option value="${k}">${n}</option>`).join('')}</select></label><span class="sm">بيانات نموذجية</span><button id="ph" aria-label="عرض الجوال" title="عرض الجوال"></button><button id="th" aria-label="الفاتح والداكن" title="الفاتح والداكن"></button>`;
bar.addEventListener('click', (e) => { const b = e.target.closest('button'); if (!b) return; if (b.dataset.dir) { S.dir = b.dataset.dir; S.over = ''; if (S.group < 0) S.group = 0; } if (b.id === 'ph') S.phone = !S.phone; if (b.id === 'th') S.theme = S.theme === 'dark' ? 'light' : 'dark'; render(true); });
bar.querySelector('select').onchange = (e) => go(e.target.value);
const hash = () => { const [d, p] = location.hash.slice(1).split('-'); if (DIR[d]) S.dir = d; S.over = ''; if (PAGES.some((x) => x[0] === p) && p !== S.page) return go(p); render(true); };
addEventListener('hashchange', hash);
const hot = window.claude?.hot, boot = (d) => { S.theme = document.documentElement.dataset.theme || 'dark'; if (d?.appr) Object.assign(S, d, { over: '', ran: [] }); hash(); };
hot?.snapshot?.(() => ({ ...S }));
hot?.ready ? hot.ready(boot) : boot(hot?.data);
