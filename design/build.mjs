// يكتب kit/tokens.css من tokens.json.  node design/build.mjs   |   --check يفشل عند الانحراف أو ضعف التباين
import { readFileSync, readdirSync, writeFileSync, existsSync, mkdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
const at = (p) => fileURLToPath(new URL(p, import.meta.url));
const t = JSON.parse(readFileSync(at('tokens.json'), 'utf8'));
const wrong = [];
const lum = (h) => { const [r, g, b] = [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16) / 255).map((c) => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4)); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
const contrast = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
const holds = (says, a, b, least) => { const c = contrast(a, b); if (c < least) wrong.push(`${says}: ${c.toFixed(2)} < ${least}`); };
for (const th of ['dark', 'light']) {
  for (const [ink, ground, least] of t.contrast) holds(`${ink}/${ground}/${th}`, t.colour[ink][th], t.colour[ground][th], least);
  for (const [n, h] of Object.entries(t.hue)) for (const g of ['page', 'tile', 'up']) holds(`${n}-ink/${g}/${th}`, h.ink[th], t.colour[g][th], 4.5);
}
for (const [n, h] of Object.entries(t.hue)) for (const b of h.block) holds(`block ${n}`, h.on, b, 4.5);
const set = (p, o, u) => Object.entries(o).map(([k, v]) => `--${p}-${k}:${v}${u};`).join('');
const theme = (th) => [
  ...Object.entries(t.colour).map(([n, c]) => `--${n}:${c[th]};`),
  ...Object.entries(t.hue).map(([n, h]) => `--${n}-lit:${h[th][0]};--${n}:${h[th][1]};--${n}-deep:${h[th][2]};--${n}-ink:${h.ink[th]};`),
  ...Object.entries(t.light).filter(([, l]) => l[th] && !l[th].startsWith('url')).map(([n, l]) => `--${n}:${l[th]};`),
].join('');
const css = `/* مولَّد من design/tokens.json. لا يُحرَّر. */
:root{${set('t', t.type, 'px')}${set('s', t.space, 'px')}${set('r', t.corner, 'px')}${set('time', t.time, 'ms')}--spring:${t.spring};${Object.entries(t.hue).map(([n, h]) => `--${n}-c1:${h.block[0]};--${n}-c2:${h.block[1]};--${n}-on:${h.on};`).join('')}}
:root,[data-ux=light]{color-scheme:light;${theme('light')}}
[data-ux=dark]{color-scheme:dark;${theme('dark')}}
${Object.keys(t.hue).map((n) => `.h-${n}{--h:var(--${n});--h-lit:var(--${n}-lit);--h-deep:var(--${n}-deep);--h-ink:var(--${n}-ink);--h-c1:var(--${n}-c1);--h-c2:var(--${n}-c2);--h-on:var(--${n}-on)}`).join('\n')}
`;
const read = (p) => readFileSync(at(p), 'utf8');
// نسخة الويب: ملف أنماط واحد وملف سكربت كلاسيكي واحد، بلا وحدات ES (رقم النسخة على المدخل يكفي لكسر التخزين).
// تُؤخذ العناصر والرسوم وحدها؛ الأزرار والحقول في التطبيق القائم لها أسماؤها فلا تُزاحَم.
const kit = read('kit/kit.css'), part = (a, b) => kit.slice(kit.indexOf(a), kit.indexOf(b));
const web = `/* مولَّد: node design/build.mjs — لا يُحرَّر. المصدر: design/tokens.json و design/kit/ */
@font-face{font-family:Geist;src:url(../fonts/geist.woff2) format('woff2');font-weight:100 900;font-display:swap;unicode-range:U+20-7E,U+A0-FF,U+2010-2026,U+2212}
${css.split('\n').slice(1).join('\n').replaceAll('[data-ux=', '[data-theme=')}${part('/* القطعة */', '/* الأزرار').replaceAll('.ux ', '')}${part('/* الرسوم */', '@media(prefers').replaceAll('.ux ', '')}`;
const mod = (p) => read(p).replace(/^import .*$/gm, '').replace(/^export default /m, 'const I = ').replace(/^export /gm, '');
const js = `/* مولَّد: node design/build.mjs — لا يُحرَّر. المصدر: design/kit/ */\n(function () {\n'use strict';\n${mod('kit/icons.js')}\n${mod('kit/shapes.js')}\n${mod('kit/kit.js')}\nwindow.UX = { esc, icon, data, still };\n})();\n`;
// كلُّ عائلة صفحات ملفٌّ وحده في public/css/pages، ومعها جامعٌ احتياطيّ. والخريطةُ (بادئاتُ أصناف كل عائلة)
// يقرأها App\\Http\\Middleware\\PageStyles فيطلب للصفحة ما ظهر فيها فقط.
const fams = readdirSync(at('pages')).filter((f) => f.endsWith('.css')).sort(), note = '/* مولَّد: node design/build.mjs — لا يُحرَّر. المصدر: design/pages/ */\n';
const slim = (c) => c.replace(/\/\*[^]*?\*\//g, '').replace(/\n\s*/g, '\n').trim();
const roots = (c) => new Set([...slim(c).matchAll(/\.([a-z]{2,3})(?=-[a-z0-9])/g)].map((m) => m[1]));
const base = roots(['app', 'lds', 'ux', 'ux-faces'].map((f) => read(`../public/css/${f}.css`)).join('\n') + web);
const pages = note + fams.map((f) => slim(read(`pages/${f}`))).join('\n');
// وما يُنسَّق بلا بادئةٍ خاصّة يُطابَق باسمه كاملاً: أولُ صنفٍ في محدِّده لا تعرفه الأنماطُ العامّة
const names = (c) => [...c.matchAll(/\.([a-zA-Z][\w-]*)/g)].map((m) => m[1]);
const known = new Set(names(['app', 'lds', 'ux', 'ux-faces'].map((f) => read(`../public/css/${f}.css`)).join('\n') + web));
const picks = (c) => [...slim(c).matchAll(/([^{}]+)\{/g)].flatMap((m) => m[1].trim().startsWith('@') ? [] : m[1].split(/,(?![^(]*\))/));
const map = JSON.stringify(Object.fromEntries(fams.map((f) => {
  const src = read(`pages/${f}`), pre = [...roots(src)].filter((r) => !base.has(r)).sort();
  const loose = new Set(picks(src).map(names).filter((n) => !n.some((x) => pre.some((r) => x.startsWith(`${r}-`)))).map((n) => n.find((x) => !known.has(x))).filter(Boolean));
  return [f.slice(0, -4), { pre, names: [...loose].sort() }];
})), null, 1) + '\n';
mkdirSync(at('../public/css/pages'), { recursive: true });
for (const [p, body] of [...fams.map((f) => [`../public/css/pages/${f}`, note + slim(read(`pages/${f}`)) + '\n']), ['../resources/page-styles.json', map], ['../public/css/ux-pages.css', pages], ['kit/tokens.css', css], ['../public/css/ux-kit.css', web], ['../public/js/ux-kit.js', js]]) {
  const f = at(p);
  if (process.argv.includes('--check')) { if (!existsSync(f) || readFileSync(f, 'utf8') !== body) wrong.push(`${p} منحرف عن المصدر`); } else writeFileSync(f, body);
}
if (wrong.length) { console.error(wrong.join('\n')); process.exit(1); }
console.log('tokens ok');
