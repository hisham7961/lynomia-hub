// طبقة التصميم المشتركة: عناصر مخصصة بلا إطار عمل ولا خطوة بناء، تعمل في Blade وفي Vue.
// لا تعرف أي وحدة ولا مسار ولا صلاحية: تأخذ بيانات جاهزة في السمة data وتطلق حدث pick بمفتاح ما اختير.
import I from './icons.js';
import { pieceOf, wayOf, ribbonOf, ringOf } from './shapes.js';

export const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
export const icon = (k, s = 20) => `<svg class="i" width="${s}" height="${s}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${I[k] || ''}</svg>`;
export const data = (o) => `data="${esc(JSON.stringify(o))}"`;
export const still = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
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
