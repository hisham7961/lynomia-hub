// هندسةٌ خالصة بلا DOM. منقولة عن lib/pieces.js في Premier Dash (المالك نفسه) كي تتطابق الحواف في النظامين.
const n = (v) => Math.round(v * 100) / 100;
const far = (a, b) => Math.hypot(b[0] - a[0], b[1] - a[1]);
const on = (a, b, by) => { const l = far(a, b) || 1; return [a[0] + ((b[0] - a[0]) * by) / l, a[1] + ((b[1] - a[1]) * by) / l]; };

/** محيط قطعة تُقص زواياها. cuts = {ts,te,be,bs:[عرض، ارتفاع]}، والسالب يُحسب من الجهة الأخرى. */
export function pieceOf(w, h, radius, cuts = {}, mirrored = false) {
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
export function wayOf(p, r = 14) {
  return p.map((at, i) => {
    if (!i) return `M${n(at[0])} ${n(at[1])}`;
    if (i === p.length - 1) return `L${n(at[0])} ${n(at[1])}`;
    const k = Math.min(r, far(p[i - 1], at) / 2, far(at, p[i + 1]) / 2), a = on(at, p[i - 1], k), b = on(at, p[i + 1], k);
    return `L${n(a[0])} ${n(a[1])}Q${n(at[0])} ${n(at[1])} ${n(b[0])} ${n(b[1])}`;
  }).join('');
}
/** شريط بين حافتين رأسيتين. */
export function ribbonOf(x1, y1, h1, x2, y2, h2) {
  const m = (x1 + x2) / 2;
  return `M${n(x1)} ${n(y1)}C${n(m)} ${n(y1)} ${n(m)} ${n(y2)} ${n(x2)} ${n(y2)}V${n(y2 + h2)}C${n(m)} ${n(y2 + h2)} ${n(m)} ${n(y1 + h1)} ${n(x1)} ${n(y1 + h1)}Z`;
}
export function ringOf(cx, cy, R, r, a, b) {
  const g = 0.012, f = (rad, t) => { const x = (t - 0.25) * 2 * Math.PI; return `${n(cx + rad * Math.cos(x))} ${n(cy + rad * Math.sin(x))}`; };
  a += g / 2; b -= g / 2; const big = b - a > 0.5 ? 1 : 0;
  return `M${f(R, a)}A${R} ${R} 0 ${big} 1 ${f(R, b)}L${f(r, b)}A${r} ${r} 0 ${big} 0 ${f(r, a)}Z`;
}
