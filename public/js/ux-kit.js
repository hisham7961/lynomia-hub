/* مولَّد: node design/build.mjs — لا يُحرَّر. المصدر: design/kit/ */
(function () {
'use strict';
// lucide-static، رخصة ISC. مولَّد بـ icons.py
const I = {"home": "<path d=\"M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8\" /><path d=\"M3 10a2 2 0 0 1 .709-1.528l7-6a2 2 0 0 1 2.582 0l7 6A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z\" />", "ok": "<path d=\"M20 6 9 17l-5-5\" />", "no": "<path d=\"M18 6 6 18\" /><path d=\"m6 6 12 12\" />", "bell": "<path d=\"M10.268 21a2 2 0 0 0 3.464 0\" /><path d=\"M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326\" />", "task": "<path d=\"M13 5h8\" /><path d=\"M13 12h8\" /><path d=\"M13 19h8\" /><path d=\"m3 17 2 2 4-4\" /><path d=\"m3 7 2 2 4-4\" />", "stamp": "<path d=\"M14 13V8.5C14 7 15 7 15 5a3 3 0 0 0-6 0c0 2 1 2 1 3.5V13\" /><path d=\"M20 15.5a2.5 2.5 0 0 0-2.5-2.5h-11A2.5 2.5 0 0 0 4 15.5V17a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1z\" /><path d=\"M5 22h14\" />", "users": "<path d=\"M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2\" /><path d=\"M16 3.128a4 4 0 0 1 0 7.744\" /><path d=\"M22 21v-2a4 4 0 0 0-3-3.87\" /><circle cx=\"9\" cy=\"7\" r=\"4\" />", "user": "<path d=\"M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2\" /><circle cx=\"12\" cy=\"7\" r=\"4\" />", "flow": "<rect width=\"8\" height=\"8\" x=\"3\" y=\"3\" rx=\"2\" /><path d=\"M7 11v4a2 2 0 0 0 2 2h4\" /><rect width=\"8\" height=\"8\" x=\"13\" y=\"13\" rx=\"2\" />", "ask": "<path d=\"M11.017 2.814a1 1 0 0 1 1.966 0l1.051 5.558a2 2 0 0 0 1.594 1.594l5.558 1.051a1 1 0 0 1 0 1.966l-5.558 1.051a2 2 0 0 0-1.594 1.594l-1.051 5.558a1 1 0 0 1-1.966 0l-1.051-5.558a2 2 0 0 0-1.594-1.594l-5.558-1.051a1 1 0 0 1 0-1.966l5.558-1.051a2 2 0 0 0 1.594-1.594z\" /><path d=\"M20 2v4\" /><path d=\"M22 4h-4\" /><circle cx=\"4\" cy=\"20\" r=\"2\" />", "gear": "<path d=\"M9.671 4.136a2.34 2.34 0 0 1 4.659 0 2.34 2.34 0 0 0 3.319 1.915 2.34 2.34 0 0 1 2.33 4.033 2.34 2.34 0 0 0 0 3.831 2.34 2.34 0 0 1-2.33 4.033 2.34 2.34 0 0 0-3.319 1.915 2.34 2.34 0 0 1-4.659 0 2.34 2.34 0 0 0-3.32-1.915 2.34 2.34 0 0 1-2.33-4.033 2.34 2.34 0 0 0 0-3.831A2.34 2.34 0 0 1 6.35 6.051a2.34 2.34 0 0 0 3.319-1.915\" /><circle cx=\"12\" cy=\"12\" r=\"3\" />", "search": "<path d=\"m21 21-4.34-4.34\" /><circle cx=\"11\" cy=\"11\" r=\"8\" />", "sun": "<circle cx=\"12\" cy=\"12\" r=\"4\" /><path d=\"M12 2v2\" /><path d=\"M12 20v2\" /><path d=\"m4.93 4.93 1.41 1.41\" /><path d=\"m17.66 17.66 1.41 1.41\" /><path d=\"M2 12h2\" /><path d=\"M20 12h2\" /><path d=\"m6.34 17.66-1.41 1.41\" /><path d=\"m19.07 4.93-1.41 1.41\" />", "moon": "<path d=\"M20.985 12.486a9 9 0 1 1-9.473-9.472c.405-.022.617.46.402.803a6 6 0 0 0 8.268 8.268c.344-.215.825-.004.803.401\" />", "go": "<path d=\"M7 17V7h10\" /><path d=\"M17 17 7 7\" />", "back": "<path d=\"m9 18 6-6-6-6\" />", "fwd": "<path d=\"m15 18-6-6 6-6\" />", "down": "<path d=\"m6 9 6 6 6-6\" />", "plus": "<path d=\"M5 12h14\" /><path d=\"M12 5v14\" />", "filter": "<path d=\"M10 5H3\" /><path d=\"M12 19H3\" /><path d=\"M14 3v4\" /><path d=\"M16 17v4\" /><path d=\"M21 12h-9\" /><path d=\"M21 19h-5\" /><path d=\"M21 5h-7\" /><path d=\"M8 10v4\" /><path d=\"M8 12H3\" />", "clock": "<circle cx=\"12\" cy=\"12\" r=\"10\" /><path d=\"M12 6v6l4 2\" />", "warn": "<path d=\"m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3\" /><path d=\"M12 9v4\" /><path d=\"M12 17h.01\" />", "wallet": "<path d=\"M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1\" /><path d=\"M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4\" />", "box": "<path d=\"M11 21.73a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73z\" /><path d=\"M12 22V12\" /><polyline points=\"3.29 7 12 12 20.71 7\" /><path d=\"m7.5 4.27 9 5.15\" />", "ticket": "<path d=\"M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z\" /><path d=\"M13 5v2\" /><path d=\"M13 17v2\" /><path d=\"M13 11v2\" />", "doc": "<path d=\"M6 22a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h8a2.4 2.4 0 0 1 1.704.706l3.588 3.588A2.4 2.4 0 0 1 20 8v12a2 2 0 0 1-2 2z\" /><path d=\"M14 2v5a1 1 0 0 0 1 1h5\" /><path d=\"M10 9H8\" /><path d=\"M16 13H8\" /><path d=\"M16 17H8\" />", "cal": "<path d=\"M8 2v3\" /><path d=\"M16 2v3\" /><rect x=\"3\" y=\"3\" width=\"18\" height=\"18\" rx=\"2\" /><path d=\"M3 9h18\" />", "menu": "<path d=\"M4 5h16\" /><path d=\"M4 12h16\" /><path d=\"M4 19h16\" />", "play": "<path d=\"M5 5a2 2 0 0 1 3.008-1.728l11.997 6.998a2 2 0 0 1 .003 3.458l-12 7A2 2 0 0 1 5 19z\" />", "bolt": "<path d=\"M15.914 4a1.5 1.5 0 0 0-2.474-1.561l-9 9A1.5 1.5 0 0 0 5.5 14h4.002a.5.5 0 0 1 .471.666L8.086 20a1.5 1.5 0 0 0 2.475 1.56l9-9A1.5 1.5 0 0 0 18.5 10h-3.997a.5.5 0 0 1-.472-.667z\" />", "branch": "<path d=\"M15 6a9 9 0 0 0-9 9V3\" /><circle cx=\"18\" cy=\"6\" r=\"3\" /><circle cx=\"6\" cy=\"18\" r=\"3\" />", "send": "<path d=\"M22 12H6\" /><path d=\"M3.1 5.43a1 1 0 0 1 1.28-1.35l17 7a1 1 0 0 1 0 1.84l-17 7a1 1 0 0 1-1.28-1.35l2.5-5.28a3 3 0 0 0 0-2.58z\" />", "lock": "<rect width=\"18\" height=\"11\" x=\"3\" y=\"11\" rx=\"2\" ry=\"2\" /><path d=\"M7 11V7a5 5 0 0 1 10 0v4\" />", "eye": "<path d=\"M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0\" /><circle cx=\"12\" cy=\"12\" r=\"3\" />", "map": "<path d=\"M14.106 5.553a2 2 0 0 0 1.788 0l3.659-1.83A1 1 0 0 1 21 4.619v12.764a1 1 0 0 1-.553.894l-4.553 2.277a2 2 0 0 1-1.788 0l-4.212-2.106a2 2 0 0 0-1.788 0l-3.659 1.83A1 1 0 0 1 3 19.381V6.618a1 1 0 0 1 .553-.894l4.553-2.277a2 2 0 0 1 1.788 0z\" /><path d=\"M15 5.764v15\" /><path d=\"M9 3.236v15\" />", "globe": "<circle cx=\"12\" cy=\"12\" r=\"10\" /><path d=\"M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20\" /><path d=\"M2 12h20\" />", "server": "<rect width=\"20\" height=\"8\" x=\"2\" y=\"2\" rx=\"2\" ry=\"2\" /><rect width=\"20\" height=\"8\" x=\"2\" y=\"14\" rx=\"2\" ry=\"2\" /><line x1=\"6\" x2=\"6.01\" y1=\"6\" y2=\"6\" /><line x1=\"6\" x2=\"6.01\" y1=\"18\" y2=\"18\" />", "scale": "<path d=\"M12 3v18\" /><path d=\"m19 8 3 8a5 5 0 0 1-6 0zV7\" /><path d=\"M3 7h1a17 17 0 0 0 8-2 17 17 0 0 0 8 2h1\" /><path d=\"m5 8 3 8a5 5 0 0 1-6 0zV7\" /><path d=\"M7 21h10\" />", "book": "<path d=\"M12 5v16\" /><path d=\"M20.001 19A2 2 0 0 0 22 17V5a2 2 0 0 0-1.999-2L16 3.002A5 5 0 0 0 12 5a5 5 0 0 0-4-2H4a2 2 0 0 0-2 2v12a2 2 0 0 0 1.999 2H8a5 5 0 0 1 4 2 5 5 0 0 1 4-2z\" />", "shield": "<path d=\"M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z\" /><path d=\"m9 12 2 2 4-4\" />", "laptop": "<path d=\"M18 5a2 2 0 0 1 2 2v8.526a2 2 0 0 0 .212.897l1.068 2.127a1 1 0 0 1-.9 1.45H3.62a1 1 0 0 1-.9-1.45l1.068-2.127A2 2 0 0 0 4 15.526V7a2 2 0 0 1 2-2z\" /><path d=\"M20.054 15.987H3.946\" />", "phone": "<rect x=\"6\" y=\"2\" width=\"12\" height=\"20\" rx=\"2\" ry=\"2\" /><path d=\"M12 18h.01\" />", "key": "<path d=\"M2.586 17.414A2 2 0 0 0 2 18.828V21a1 1 0 0 0 1 1h3a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h1a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h.172a2 2 0 0 0 1.414-.586l.814-.814a6.5 6.5 0 1 0-4-4z\" /><circle cx=\"16.5\" cy=\"7.5\" r=\".5\" fill=\"currentColor\" />", "grid": "<rect width=\"7\" height=\"7\" x=\"3\" y=\"3\" rx=\"1\" /><rect width=\"7\" height=\"7\" x=\"14\" y=\"3\" rx=\"1\" /><rect width=\"7\" height=\"7\" x=\"14\" y=\"14\" rx=\"1\" /><rect width=\"7\" height=\"7\" x=\"3\" y=\"14\" rx=\"1\" />", "rows": "<rect width=\"18\" height=\"18\" x=\"3\" y=\"3\" rx=\"2\" /><path d=\"M21 9H3\" /><path d=\"M21 15H3\" />", "chat": "<path d=\"M2.992 16.342a2 2 0 0 1 .094 1.167l-1.065 3.29a1 1 0 0 0 1.236 1.168l3.413-.998a2 2 0 0 1 1.099.092 10 10 0 1 0-4.777-4.719\" />", "undo": "<path d=\"M9 14 4 9l5-5\" /><path d=\"M4 9h10.5a5.5 5.5 0 0 1 5.5 5.5 5.5 5.5 0 0 1-5.5 5.5H11\" />", "pin": "<path d=\"M12 17v5\" /><path d=\"M9 10.76a2 2 0 0 1-1.11 1.79l-1.78.9A2 2 0 0 0 5 15.24V16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-.76a2 2 0 0 0-1.11-1.79l-1.78-.9A2 2 0 0 1 15 10.76V7a1 1 0 0 1 1-1 2 2 0 0 0 0-4H8a2 2 0 0 0 0 4 1 1 0 0 1 1 1z\" />", "building": "<path d=\"M10 12h4\" /><path d=\"M10 8h4\" /><path d=\"M14 21v-3a2 2 0 0 0-4 0v3\" /><path d=\"M6 10H4a2 2 0 0 0-2 2v7a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-2\" /><path d=\"M6 21V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v16\" />", "plane": "<path d=\"M17.8 19.2 16 11l3.5-3.5C21 6 21.5 4 21 3c-1-.5-3 0-4.5 1.5L13 8 4.8 6.2c-.5-.1-.9.1-1.1.5l-.3.5c-.2.5-.1 1 .3 1.3L9 12l-2 3H4l-1 1 3 2 2 3 1-1v-3l3-2 3.5 5.3c.3.4.8.5 1.3.3l.5-.2c.4-.3.6-.7.5-1.2\" />", "palette": "<path d=\"M12 22a1 1 0 0 1 0-20 10 9 0 0 1 10 9 5 5 0 0 1-5 5h-2.25a1.75 1.75 0 0 0-1.4 2.8l.3.4a1.75 1.75 0 0 1-1.4 2.8z\" /><circle cx=\"13.5\" cy=\"6.5\" r=\".5\" fill=\"currentColor\" /><circle cx=\"17.5\" cy=\"10.5\" r=\".5\" fill=\"currentColor\" /><circle cx=\"6.5\" cy=\"12.5\" r=\".5\" fill=\"currentColor\" /><circle cx=\"8.5\" cy=\"7.5\" r=\".5\" fill=\"currentColor\" />", "link": "<path d=\"m11 6 1.5-1.5a5 5 0 0 1 8.415 3.51A5 5 0 0 1 19.5 11.5L18 13\" /><path d=\"m13 18-1.5 1.5a5 5 0 0 1-8.415-3.51A5 5 0 0 1 4.5 12.5L6 11\" /><path d=\"m9 15 6-6\" />", "out": "<path d=\"m16 17 5-5-5-5\" /><path d=\"M21 12H9\" /><path d=\"M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4\" />", "more": "<circle cx=\"12\" cy=\"12\" r=\"1\" /><circle cx=\"19\" cy=\"12\" r=\"1\" /><circle cx=\"5\" cy=\"12\" r=\"1\" />", "desktop": "<rect width=\"20\" height=\"14\" x=\"2\" y=\"3\" rx=\"2\" /><line x1=\"8\" x2=\"16\" y1=\"21\" y2=\"21\" /><line x1=\"12\" x2=\"12\" y1=\"17\" y2=\"21\" />", "mail": "<path d=\"m22 7-8.991 5.727a2 2 0 0 1-2.009 0L2 7\" /><rect x=\"2\" y=\"4\" width=\"20\" height=\"16\" rx=\"2\" />", "car": "<path d=\"M19 17h2c.6 0 1-.4 1-1v-3c0-.9-.7-1.7-1.5-1.9C18.7 10.6 16 10 16 10s-1.3-1.4-2.2-2.3c-.5-.4-1.1-.7-1.8-.7H5c-.6 0-1.1.4-1.4.9l-1.4 2.9A3.7 3.7 0 0 0 2 12v4c0 .6.4 1 1 1h2\" /><circle cx=\"7\" cy=\"17\" r=\"2\" /><path d=\"M9 17h6\" /><circle cx=\"17\" cy=\"17\" r=\"2\" />", "id": "<path d=\"M13 19a4 4 0 0 0-8 0\" /><path d=\"M16 10h2\" /><path d=\"M16 14h2\" /><circle cx=\"9\" cy=\"12\" r=\"3\" /><rect x=\"2\" y=\"5\" width=\"20\" height=\"14\" rx=\"2\" />"};

// هندسةٌ خالصة بلا DOM. منقولة عن lib/pieces.js في Premier Dash (المالك نفسه) كي تتطابق الحواف في النظامين.
const n = (v) => Math.round(v * 100) / 100;
const far = (a, b) => Math.hypot(b[0] - a[0], b[1] - a[1]);
const on = (a, b, by) => { const l = far(a, b) || 1; return [a[0] + ((b[0] - a[0]) * by) / l, a[1] + ((b[1] - a[1]) * by) / l]; };

/** محيط قطعة تُقص زواياها. cuts = {ts,te,be,bs:[عرض، ارتفاع]}، والسالب يُحسب من الجهة الأخرى. */
function pieceOf(w, h, radius, cuts = {}, mirrored = false) {
  const c = Object.fromEntries(Object.entries(cuts).map(([k, [a, b]]) => [k, [a < 0 ? w + a : a, b < 0 ? h + b : b]]));
  let p = [
    ...(c.ts ? [[0, c.ts[1]], [c.ts[0], c.ts[1]], [c.ts[0], 0]] : [[0, 0]]),
    ...(c.te ? [[w - c.te[0], 0], [w - c.te[0], c.te[1]], [w, c.te[1]]] : [[w, 0]]),
    ...(c.be ? [[w, h - c.be[1]], [w - c.be[0], h - c.be[1]], [w - c.be[0], h]] : [[w, h]]),
    ...(c.bs ? [[c.bs[0], h], [c.bs[0], h - c.bs[1]], [0, h - c.bs[1]]] : [[0, h]]),
  ];
  if (mirrored) p = p.map(([x, y]) => [w - x, y]);
  return `${p.map((at, i) => {
    const b = p[(i + p.length - 1) % p.length], a = p[(i + 1) % p.length];
    const r = Math.min(radius, far(b, at) / 2, far(at, a) / 2);
    const [x1, y1] = on(at, b, r), [x2, y2] = on(at, a, r);
    const turn = (at[0] - b[0]) * (a[1] - at[1]) - (at[1] - b[1]) * (a[0] - at[0]);
    return `${i ? 'L' : 'M'}${n(x1)} ${n(y1)}A${n(r)} ${n(r)} 0 0 ${turn > 0 ? 1 : 0} ${n(x2)} ${n(y2)}`;
  }).join('')}Z`;
}
/** خط مكسور بانعطافات مستديرة: لغة «المسار». */
function wayOf(p, r = 14) {
  return p.map((at, i) => {
    if (!i) return `M${n(at[0])} ${n(at[1])}`;
    if (i === p.length - 1) return `L${n(at[0])} ${n(at[1])}`;
    const k = Math.min(r, far(p[i - 1], at) / 2, far(at, p[i + 1]) / 2), a = on(at, p[i - 1], k), b = on(at, p[i + 1], k);
    return `L${n(a[0])} ${n(a[1])}Q${n(at[0])} ${n(at[1])} ${n(b[0])} ${n(b[1])}`;
  }).join('');
}
/** شريط بين حافتين رأسيتين. */
function ribbonOf(x1, y1, h1, x2, y2, h2) {
  const m = (x1 + x2) / 2;
  return `M${n(x1)} ${n(y1)}C${n(m)} ${n(y1)} ${n(m)} ${n(y2)} ${n(x2)} ${n(y2)}V${n(y2 + h2)}C${n(m)} ${n(y2 + h2)} ${n(m)} ${n(y1 + h1)} ${n(x1)} ${n(y1 + h1)}Z`;
}
function ringOf(cx, cy, R, r, a, b) {
  const g = 0.012, f = (rad, t) => { const x = (t - 0.25) * 2 * Math.PI; return `${n(cx + rad * Math.cos(x))} ${n(cy + rad * Math.sin(x))}`; };
  a += g / 2; b -= g / 2; const big = b - a > 0.5 ? 1 : 0;
  return `M${f(R, a)}A${R} ${R} 0 ${big} 1 ${f(R, b)}L${f(r, b)}A${r} ${r} 0 ${big} 0 ${f(r, a)}Z`;
}

// طبقة التصميم المشتركة: عناصر مخصصة بلا إطار عمل ولا خطوة بناء، تعمل في Blade وفي Vue.
// لا تعرف أي وحدة ولا مسار ولا صلاحية: تأخذ بيانات جاهزة في السمة data وتطلق حدث pick بمفتاح ما اختير.



const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
const icon = (k, s = 20) => `<svg class="i" width="${s}" height="${s}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${I[k] || ''}</svg>`;
const data = (o) => `data="${esc(JSON.stringify(o))}"`;
const still = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
let uid = 0;

class Drawn extends HTMLElement {
  static get observedAttributes() { return ['data']; }
  connectedCallback() { this.seen = 0; this.watch = new ResizeObserver(() => this.size()); this.watch.observe(this); }
  disconnectedCallback() { this.watch?.disconnect(); }
  attributeChangedCallback() { if (this.w) this.paint(); }
  size() { const w = this.clientWidth, h = this.clientHeight; if (w && (w !== this.w || h !== this.h)) { this.w = w; this.h = h; this.paint(); } }
  get d() { try { return JSON.parse(this.getAttribute('data') || '{}'); } catch { return {}; } }
  get rtl() { return getComputedStyle(this).direction === 'rtl'; }
  paint() {
    this.innerHTML = this.draw(this.d, this.w, this.h, this.rtl);
    if (!this.seen) { this.seen = 1; this.classList.add('enter'); }
    this.querySelectorAll('[data-k]').forEach((e) => {
      const go = () => this.dispatchEvent(new CustomEvent('pick', { bubbles: true, detail: e.dataset.k }));
      e.tabIndex = 0; e.setAttribute('role', 'button');
      e.onclick = go; e.onkeydown = (v) => { if (v.key === 'Enter' || v.key === ' ') { v.preventDefault(); go(); } };
    });
  }
}

/** قطعة: محيط واحد تُقص منه زاوية لزر أو لقطعة مجاورة تتشابك معها. cuts="te:60,60;bs:200,90" */
class Piece extends HTMLElement {
  connectedCallback() {
    if (this.o) return;
    const id = `p${++uid}`;
    this.o = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    this.o.setAttribute('class', 'o'); this.o.setAttribute('aria-hidden', 'true');
    this.o.innerHTML = `<defs><linearGradient id="${id}a" x1="0" y1="0" x2=".3" y2="1"><stop class="fa"/><stop offset="1" class="fb"/></linearGradient><linearGradient id="${id}b" x1="0" y1="0" x2="0" y2="1"><stop class="la"/><stop offset="1" class="lb"/></linearGradient></defs><path fill="url(#${id}a)" stroke="url(#${id}b)"/>`;
    this.prepend(this.o);
    this.watch = new ResizeObserver(() => this.fit()); this.watch.observe(this); this.fit();
  }
  disconnectedCallback() { this.watch?.disconnect(); this.o?.remove(); this.o = null; }
  fit() {
    const w = this.offsetWidth, h = this.offsetHeight; if (!w || !h) return;
    const flat = getComputedStyle(this).getPropertyValue('--flat').trim() === '1';
    const cuts = Object.fromEntries((this.getAttribute('cuts') || '').split(';').filter(Boolean).map((c) => { const [k, v] = c.split(':'); return [k, v.split(',').map(Number)]; }).filter(([k, v]) => !flat || (v[0] > 0 && v[0] <= 60 && k)));
    this.o.setAttribute('viewBox', `0 0 ${w} ${h}`);
    this.o.lastChild.setAttribute('d', pieceOf(w, h, parseFloat(getComputedStyle(this).getPropertyValue('--pr')) || 28, cuts, getComputedStyle(this).direction === 'rtl'));
  }
}

/** خريطة المسارات: كل طلب خط، والخطوط تمر بمحطات مشتركة وتقف حيث يقف الطلب. ما لم يحدث منقّط. */
class Lines extends Drawn {
  draw({ stages, items, sel }, W, H, rtl) {
    const X = (x) => (rtl ? W - x : x), slim = W < 620, name = slim ? 0 : Math.min(250, W * 0.3), top = 46;
    const list = [...items].sort((a, b) => a.at - b.at || a.days - b.days), N = list.length;
    const gap = slim ? 11 : 13, rowH = (H - top - 14) / N, mid = top + (H - top) / 2;
    const x0 = name + (slim ? 26 : 96), x1 = W - (slim ? 26 : 52), sx = (i) => x0 + ((x1 - x0) * i) / (stages.length - 1);
    const by = (i) => mid + (i - (N - 1) / 2) * gap;
    const heads = stages.map((s, i) => `<text class="st" x="${X(sx(i))}" y="22" text-anchor="middle">${esc(s)}</text><rect class="hub" x="${X(sx(i)) - 13}" y="${by(0) - 14}" width="26" height="${gap * (N - 1) + 28}" rx="13"/>`).join('');
    const body = list.map((t, i) => {
      const y = slim ? by(i) : top + rowH * (i + 0.5), b = by(i), end = sx(t.at);
      const p = slim ? [[X(4), b], [X(end), b]] : [[X(name + 6), y], [X(name + 24), y], [X(x0 - 34), b], [X(end), b]];
      const passed = stages.slice(0, t.at).map((_, k) => `<circle class="bead" cx="${X(sx(k))}" cy="${b}" r="3.6"/>`).join('');
      const words = slim ? '' : `<text class="nm" x="${X(0)}" y="${y - 2}" text-anchor="start">${esc(t.name.length > 28 ? `${t.name.slice(0, 27)}…` : t.name)}</text><text class="sb" x="${X(0)}" y="${y + 15}" text-anchor="start">${esc(t.say)}</text>`;
      return `<g class="ln h-${t.hue}${sel === t.id ? ' on' : ''}${sel != null && sel !== t.id ? ' off' : ''}" data-k="${t.id}" aria-label="${esc(`${t.name}، ${stages[t.at]}، ${t.say}`)}"><path class="hit" d="${wayOf(p)}"/>${slim ? '' : `<rect class="hit" x="${rtl ? W - name : 0}" y="${y - rowH / 2}" width="${name}" height="${rowH}"/>`}<path class="ahead" d="M${X(end)} ${b}H${X(sx(stages.length - 1))}"/><path class="run" pathLength="1" d="${wayOf(p, 18)}"/>${passed}<circle class="stop" cx="${X(end)}" cy="${b}" r="8"/>${words}</g>`;
    }).join('');
    return `<svg width="${W}" height="${H}" role="group">${heads}${body}</svg>`;
  }
}

/** من أين جاء العمل وإلى متى: أشرطة بين طرفين معلومين. */
class Weave extends Drawn {
  draw({ from, to, pick }, W, H, rtl) {
    const X = (x) => (rtl ? W - x : x), slim = W < 520, L = slim ? 92 : 150, R = slim ? 78 : 130;
    const total = from.reduce((s, f) => s + f.v.reduce((a, b) => a + b, 0), 0), g = 12;
    const uf = (H - g * (from.length - 1)) / total, ut = (H - 26 * (to.length - 1)) / total, u = Math.min(uf, ut);
    const sum = to.map((_, k) => from.reduce((s, f) => s + f.v[k], 0));
    const gl = (H - total * u) / Math.max(1, from.length - 1), gr = (H - total * u) / Math.max(1, to.length - 1);
    let y = 0; const ty = []; sum.reduce((a, s, k) => { ty[k] = a; return a + s * u + gr; }, 0); const used = to.map(() => 0);
    let o = '';
    from.forEach((f) => {
      const all = f.v.reduce((a, b) => a + b, 0), y0 = y;
      f.v.forEach((v, k) => {
        if (!v) return; const h = v * u, yy = ty[k] + used[k]; used[k] += h;
        o += `<path class="rb h-${to[k].hue}${pick != null && pick !== k ? ' off' : ''}" d="${ribbonOf(X(L + 8), y, h, X(W - R - 8), yy, h)}"/>`;
        for (let j = 1; j < v; j++) o += `<path class="gr" d="M${X(L + 8)} ${y + j * u}C${X((W + L - R) / 2)} ${y + j * u} ${X((W + L - R) / 2)} ${yy + j * u} ${X(W - R - 8)} ${yy + j * u}"/>`;
        y += h;
      });
      o += `<rect class="cap" x="${X(L + 4) - 4}" y="${y0}" width="8" height="${Math.max(8, all * u)}" rx="4"/><text class="nm" x="${X(L - 10)}" y="${y0 + (all * u) / 2 + 5}" text-anchor="end">${esc(slim && f.name.length > 12 ? `${f.name.slice(0, 11)}…` : f.name)} <tspan class="n">${all}</tspan></text>`;
      y = y0 + all * u + gl;
    });
    to.forEach((t, k) => { const h = Math.max(8, sum[k] * u); o += `<g data-k="${k}" class="h-${t.hue}"><rect class="hc" x="${X(W - R - 4) - 4}" y="${ty[k]}" width="8" height="${h}" rx="4"/><rect class="hit" x="${rtl ? 0 : W - R}" y="${ty[k] - 12}" width="${R}" height="${Math.max(48, h)}"/><text class="big" x="${X(W - R + 10)}" y="${ty[k] + Math.min(h / 2 + 4, H - 24)}" text-anchor="start">${sum[k]}</text><text class="sb" x="${X(W - R + 10)}" y="${ty[k] + Math.min(h / 2 + 24, H - 4)}" text-anchor="start">${esc(t.name)}</text></g>`; });
    return `<svg width="${W}" height="${H}">${o}</svg>`;
  }
}

/** أعمدة زمنية بخرزة في القمة، والآن موجٌ. الزمن من اليسار إلى اليمين في اللغتين. */
class Posts extends Drawn {
  draw({ items, now, unit = '' }, W, H) {
    const m = Math.max(...items.map((i) => i.v)) || 1, n = items.length, g = Math.min(10, W / n / 4), w = (W - g * (n - 1)) / n, F = H - 26, id = `w${++uid}`;
    return `<svg width="${W}" height="${H}"><defs><pattern id="${id}" width="14" height="10" patternUnits="userSpaceOnUse"><rect width="14" height="10" class="wv"/><path d="M0 5q3.5-5 7 0t7 0" class="wl"/></pattern></defs>${items.map((i, k) => {
      const h = Math.max(w * 0.7, (i.v / m) * (F - 26)), x = k * (w + g), r = Math.min(w / 2, 16), isNow = k === now;
      return `<g class="po${isNow ? ' now' : ''}"><title>${esc(`${i.n}: ${i.v} ${unit}`)}</title><rect x="${x}" y="${F - h}" width="${w}" height="${h}" rx="${r}" ${isNow ? `fill="url(#${id})"` : ''}/>${w > 14 ? `<circle cx="${x + w / 2}" cy="${F - h + r * 0.9}" r="${Math.min(6, w / 5)}"/>` : ''}<text class="v" x="${x + w / 2}" y="${F - h - 8}" text-anchor="middle">${(n < 15 && w > 15) || isNow ? i.v : ''}</text><text class="sb" x="${x + w / 2}" y="${H - 5}" text-anchor="middle">${n < 9 || k % 2 === now % 2 ? esc(i.n) : ''}</text></g>`;
    }).join('')}</svg>`;
  }
}

class Ring extends Drawn {
  draw({ parts, mid, say }, W, H) {
    const R = Math.min(W, H) / 2 - 2, r = R * 0.68, all = parts.reduce((s, p) => s + p.v, 0) || 1; let a = 0;
    return `<svg width="${W}" height="${H}" role="img" aria-label="${esc(parts.map((p) => `${p.name} ${p.v}`).join('، '))}">${parts.map((p) => { const b = a + p.v / all, d = ringOf(W / 2, H / 2, R, r, a, b); a = b; return `<path class="arc h-${p.hue}${p.open ? ' open' : ''}" d="${d}"><title>${esc(`${p.name}: ${p.v}`)}</title></path>`; }).join('')}<text class="big" x="${W / 2}" y="${H / 2 + (say ? 4 : 10)}" text-anchor="middle">${esc(mid)}</text>${say ? `<text class="sb" x="${W / 2}" y="${H / 2 + 24}" text-anchor="middle">${esc(say)}</text>` : ''}</svg>`;
  }
}

/** لوحة مسار عمل: عُقد وأسلاك تتفرع. ran = ما مر به التشغيل. */
class Circuit extends Drawn {
  draw({ nodes, wires, ran = [], sel }, W, H, rtl) {
    const cols = Math.max(...nodes.map((n) => n.x)) + 1, rows = Math.max(...nodes.map((n) => n.y)) + 1;
    const up = W < 620, cw = up ? W / rows : W / cols, rh = up ? H / cols : H / rows, bw = up ? W / 2 - 14 : Math.min(cw - 18, 190), bh = 74;
    const at = (n) => { const a = up ? n.y : n.x, b = up ? n.x : n.y; const x = up ? W * (0.25 + (0.5 * a) / Math.max(1, rows - 1)) : cw * (a + 0.5); return [rtl ? W - x : x, rh * (b + 0.5)]; };
    const find = (k) => nodes.find((n) => n.k === k), s = rtl ? -1 : 1;
    return `<svg width="${W}" height="${H}">${wires.map(([a, b, say]) => {
      const [x1, y1] = at(find(a)), [x2, y2] = at(find(b)), on = ran.includes(a) && ran.includes(b);
      const p = up ? [[x1, y1 + bh / 2], [x1, (y1 + y2) / 2], [x2, (y1 + y2) / 2], [x2, y2 - bh / 2]] : [[x1 + (s * bw) / 2, y1], [(x1 + x2) / 2, y1], [(x1 + x2) / 2, y2], [x2 - (s * bw) / 2, y2]];
      return `<path class="wire" d="${wayOf(p, 16)}"/>${on ? `<path class="live" pathLength="1" d="${wayOf(p, 16)}"/>` : ''}${say ? `<text class="sb" x="${up ? x2 + 12 : (x1 + x2) / 2 + s * 10}" y="${up ? (y1 + y2) / 2 + 18 : y2 - 10}" text-anchor="start">${esc(say)}</text>` : ''}`;
    }).join('')}</svg>${nodes.map((n) => { const [x, y] = at(n); return `<button class="nd h-${n.hue}${ran.includes(n.k) ? ' ran' : ''}${sel === n.k ? ' on' : ''}" data-k="${n.k}" data-x="${x - bw / 2}" data-y="${y - bh / 2}" data-w="${bw}" title="${esc(n.say)}">${icon(n.icon, 18)}<b>${esc(n.name)}</b>${bw < 165 ? "" : `<small>${esc(n.say)}</small>`}</button>`; }).join('')}`;
  }
  paint() { super.paint(); this.querySelectorAll('.nd').forEach((e) => { e.style.left = `${e.dataset.x}px`; e.style.top = `${e.dataset.y}px`; e.style.width = `${e.dataset.w}px`; }); }
}

for (const [k, c] of Object.entries({ piece: Piece, lines: Lines, weave: Weave, posts: Posts, ring: Ring, circuit: Circuit })) if (!customElements.get(`ux-${k}`)) customElements.define(`ux-${k}`, c);

window.UX = { esc, icon, data, still };
})();
