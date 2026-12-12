// First-launch story: five short scenes drawn on one canvas, using the game's own procedural art.
import { INTRO, TAGLINE } from '../lore.js';
import { app, look } from '../state.js';
import { drawEntity } from '../art/index.js';
import { store } from '../api.js';
import { h, $ } from '../ui.js';

const SEEN_KEY = 'unseenies.introSeen';
const CAST = ['penguin', 'robot', 'paper', 'cat'];
export const introSeen = () => store.get(SEEN_KEY) === '1';

let raf = 0;

export function showIntro({ onDone } = {}) {
  let i = 0, t0 = performance.now(), slideT0 = t0;
  const canvas = h('canvas.intro-art', { 'aria-hidden': 'true' });
  const title = h('h2'), text = h('p.intro-text');
  const dots = INTRO.map(() => h('i'));
  const next = h('button.btn.primary.big');
  const skip = h('button.link', { onclick: () => finish() }, 'Skip');
  const root = h('div', { id: 'intro', role: 'dialog', 'aria-label': 'The story of the Unseenies' },
    canvas, h('div.intro-copy', null, title, text), h('div.intro-dots', null, ...dots),
    h('div.intro-actions', null, next, skip));
  document.body.append(root);

  function finish() {
    cancelAnimationFrame(raf);
    store.set(SEEN_KEY, '1');
    root.classList.add('out');
    setTimeout(() => root.remove(), 400);
    onDone?.();
  }
  function render() {
    const s = INTRO[i];
    title.textContent = s.title; text.textContent = s.text;
    dots.forEach((d, k) => d.classList.toggle('on', k === i));
    next.textContent = i === INTRO.length - 1 ? 'Open the Lens' : 'Next';
    root.classList.remove('swap'); void root.offsetWidth; root.classList.add('swap');
    slideT0 = performance.now();
  }
  next.addEventListener('click', () => { if (i === INTRO.length - 1) finish(); else { i++; render(); } });
  root.addEventListener('keydown', e => { if (e.key === 'Escape') finish(); });

  const ctx = canvas.getContext('2d');
  const frame = now => {
    const t = (now - t0) / 1000, st = (now - slideT0) / 1000;
    const w = canvas.clientWidth, hh = canvas.clientHeight, dpr = Math.min(devicePixelRatio || 1, 2);
    if (canvas.width !== Math.round(w * dpr)) { canvas.width = Math.round(w * dpr); canvas.height = Math.round(hh * dpr); }
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, w, hh);
    SCENES[INTRO[i].scene](ctx, w, hh, t, st);
    raf = requestAnimationFrame(frame);
  };
  render();
  raf = requestAnimationFrame(frame);
  next.focus();
}

// ---------------------------------------------------------------------------
// Scenes. Everyone is drawn with the real art; "unseen" just means low alpha.
// ---------------------------------------------------------------------------
const who = k => look(CAST[k % CAST.length]);
const aura = (ctx, x, y, r, a) => {   // soft light that stays inside the canvas
  const g = ctx.createRadialGradient(x, y, 0, x, y, r);
  g.addColorStop(0, `rgba(120,200,255,${0.28 * a})`); g.addColorStop(1, 'rgba(120,200,255,0)');
  ctx.fillStyle = g; ctx.beginPath(); ctx.arc(x, y, r, 0, 7); ctx.fill();
};
const bob = (t, k, amp) => Math.sin(t * 1.5 + k * 1.7) * amp;
const spot = (w, hh, k, n) => [w * (0.5 + (k - (n - 1) / 2) * 0.27), hh * 0.58];

function ghosts(ctx, w, hh, t) {
  [0, 1, 2].forEach(k => {
    const [x, y] = spot(w, hh, k, 3);
    ctx.globalAlpha = 0.05 + 0.04 * Math.sin(t * 0.9 + k * 2);   // barely there
    drawEntity(ctx, who(k), x, y + bob(t, k, hh * 0.04), hh * 0.5, t, { phase: k });
  });
  ctx.globalAlpha = 1;
}

function lens(ctx, w, hh, t, st) {
  const cx = w / 2, cy = hh * 0.55, r = Math.min(w * 0.19, hh * 0.38);
  // The lens sweeps across the scene; whatever it covers resolves.
  const lx = cx + Math.sin(t * 0.9) * (w / 2 - r - 6);
  ctx.save();
  [0, 1, 2].forEach(k => {
    const [x, y] = spot(w, hh, k, 3);
    const inside = Math.max(0, 1 - Math.abs(x - lx) / (r * 1.05));
    ctx.globalAlpha = 0.05 + 0.95 * inside * Math.min(1, st / 0.6);
    aura(ctx, x, y, hh * 0.3, ctx.globalAlpha);
    drawEntity(ctx, who(k), x, y + bob(t, k, hh * 0.04), hh * 0.5, t, { phase: k });
  });
  ctx.globalAlpha = 1;
  ctx.strokeStyle = 'rgba(57,225,255,.9)'; ctx.lineWidth = 3;
  ctx.beginPath(); ctx.arc(lx, cy, r, 0, 7); ctx.stroke();
  ctx.strokeStyle = 'rgba(57,225,255,.35)'; ctx.lineWidth = 1;
  ctx.beginPath(); ctx.arc(lx, cy, r * (0.55 + 0.1 * Math.sin(t * 3)), 0, 7); ctx.stroke();
  ctx.beginPath(); ctx.moveTo(lx - r, cy); ctx.lineTo(lx + r, cy); ctx.moveTo(lx, cy - r); ctx.lineTo(lx, cy + r); ctx.stroke();
  ctx.restore();
}

function reveal(ctx, w, hh, t, st) {
  [0, 1, 2].forEach(k => {
    const [x, y] = spot(w, hh, k, 3);
    const a = Math.min(1, Math.max(0, (st - k * 0.35) / 0.7));
    ctx.globalAlpha = 0.05 + 0.95 * a;
    aura(ctx, x, y, hh * 0.3, ctx.globalAlpha);
    drawEntity(ctx, who(k), x, y + bob(t, k, hh * 0.05), hh * (0.42 + 0.12 * a), t, { phase: k });
  });
  ctx.globalAlpha = 1;
}

function stuck(ctx, w, hh, t) {
  const x = w * 0.24, y = hh * 0.62, fx = w * 0.82, fy = hh * 0.34;
  ctx.setLineDash([6, 8]); ctx.lineDashOffset = -t * 12;
  ctx.strokeStyle = 'rgba(255,201,60,.55)'; ctx.lineWidth = 2;
  ctx.beginPath(); ctx.moveTo(x, y); ctx.quadraticCurveTo(w * 0.5, hh * 0.1, fx, fy); ctx.stroke();
  ctx.setLineDash([]);
  ctx.fillStyle = '#ffc93c'; ctx.font = `${hh * 0.2}px system-ui`; ctx.textAlign = 'center'; ctx.fillText('✦', fx, fy + hh * 0.06);
  ctx.globalAlpha = 0.45 + 0.2 * Math.sin(t * 2);   // not going anywhere without help
  drawEntity(ctx, who(0), x, y + bob(t, 0, hh * 0.02), hh * 0.5, t, { phase: 0 });
  ctx.globalAlpha = 1;
}

function relay(ctx, w, hh, t) {
  const pts = [[0.14, 0.7], [0.4, 0.4], [0.64, 0.66], [0.88, 0.36]].map(([a, b]) => [w * a, hh * b]);
  ctx.setLineDash([6, 8]); ctx.lineDashOffset = -t * 12; ctx.strokeStyle = 'rgba(57,225,255,.5)'; ctx.lineWidth = 2;
  ctx.beginPath(); pts.forEach(([x, y], k) => (k ? ctx.lineTo(x, y) : ctx.moveTo(x, y))); ctx.stroke(); ctx.setLineDash([]);
  pts.forEach(([x, y], k) => { ctx.fillStyle = k < 3 ? 'rgba(255,201,60,.8)' : 'rgba(57,225,255,.9)'; ctx.beginPath(); ctx.arc(x, y, 5, 0, 7); ctx.fill(); });
  const u = (t * 0.22) % 1, seg = Math.min(2, Math.floor(u * 3)), f = u * 3 - seg;
  const [ax, ay] = pts[seg], [bx, by] = pts[seg + 1];
  const x = ax + (bx - ax) * f, y = ay + (by - ay) * f - hh * 0.1;
  aura(ctx, x, y, hh * 0.3, 1);
  drawEntity(ctx, who(seg), x, y + bob(t, 0, hh * 0.015), hh * 0.5, t, { phase: seg });
}

// An Unseenie adores its human, and the longer it stays with one the dimmer it gets, until it's passed on.
function love(ctx, w, hh, t) {
  const x = w / 2, y = hh * 0.58, u = (t * 0.16) % 1;
  const vitality = 1 - u;
  const beat = 1 + 0.12 * Math.max(0, Math.sin(t * 5));
  ctx.fillStyle = `rgba(255,105,140,${0.5 + 0.4 * vitality})`; ctx.font = `${hh * 0.17 * beat}px system-ui`; ctx.textAlign = 'center';
  ctx.fillText('♥', x, y - hh * 0.38);
  ctx.globalAlpha = 0.3 + 0.7 * vitality;
  aura(ctx, x, y, hh * 0.32, vitality);
  drawEntity(ctx, who(1), x, y + bob(t, 1, hh * 0.02), hh * 0.5, t, { phase: 1 });
  ctx.globalAlpha = 1;
  // life-force ring draining, then topping up when it's passed on
  const r = hh * 0.36;
  ctx.lineWidth = 4; ctx.lineCap = 'round';
  ctx.strokeStyle = 'rgba(255,255,255,.12)'; ctx.beginPath(); ctx.arc(x, y, r, 0, 7); ctx.stroke();
  ctx.strokeStyle = `hsl(${40 + 90 * vitality},90%,60%)`;
  ctx.beginPath(); ctx.arc(x, y, r, -Math.PI / 2, -Math.PI / 2 + Math.PI * 2 * vitality); ctx.stroke();
}

// A happy Unseenie leaves a Glint behind it as it's carried along.
function glints(ctx, w, hh, t) {
  const u = (t * 0.2) % 1, y = hh * 0.5;
  const x = w * (0.14 + 0.72 * u);
  ctx.setLineDash([6, 8]); ctx.lineDashOffset = -t * 12; ctx.strokeStyle = 'rgba(57,225,255,.4)'; ctx.lineWidth = 2;
  ctx.beginPath(); ctx.moveTo(w * 0.14, y + hh * 0.15); ctx.lineTo(w * 0.86, y + hh * 0.15); ctx.stroke(); ctx.setLineDash([]);
  [[0.34, 'coin'], [0.52, 'emerald'], [0.7, 'coin']].forEach(([at, kind], k) => {
    const born = (u * 1) - (at - 0.14) / 0.72;      // time since the Unseenie passed this spot
    if (born < 0) return;
    const pop = Math.min(1, born * 7), size = hh * 0.2 * (0.6 + 0.4 * Math.sin(Math.min(1, pop) * Math.PI / 2));
    ctx.globalAlpha = Math.min(1, pop * 1.5);
    drawEntity(ctx, look(kind), w * at, y + hh * 0.17 - Math.sin(Math.min(1, pop) * Math.PI) * hh * 0.08, size, t, { glow: true, phase: k });
  });
  ctx.globalAlpha = 1;
  aura(ctx, x, y, hh * 0.3, 1);
  drawEntity(ctx, who(2), x, y - hh * 0.1 + bob(t, 2, hh * 0.02), hh * 0.46, t, { phase: 2 });
}

const SCENES = { ghosts, lens, reveal, stuck, love, glints, relay };
export { TAGLINE };
