// Procedural art registry. The server's appearance config names an `art` renderer; renderers
// register themselves here. Adding a character = one config entry + one registerArt() call.

const renderers = new Map();
const shadeCache = new Map();

/** fn(ctx, look, size, t, opts) — ctx is already translated to the item's centre. */
export function registerArt(name, fn, { sparkle = false } = {}) {
  renderers.set(name, { fn, sparkle });
}

export function parseColor(c) {
  let h = String(c || '#ffffff').replace('#', '');
  if (h.length === 3) h = h.split('').map(x => x + x).join('');
  const n = parseInt(h, 16) || 0;
  return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
}

/** Mix a hex colour toward white (amt > 0) or black (amt < 0). */
export function shade(hex, amt) {
  amt = Math.max(-1, Math.min(1, amt));
  const key = hex + Math.round(amt * 100);
  let v = shadeCache.get(key);
  if (v) return v;
  const [r, g, b] = parseColor(hex);
  const t = amt < 0 ? 0 : 255, p = Math.abs(amt);
  v = `rgb(${Math.round(r + (t - r) * p)},${Math.round(g + (t - g) * p)},${Math.round(b + (t - b) * p)})`;
  shadeCache.set(key, v);
  return v;
}

export function rgba(hex, a) {
  const [r, g, b] = parseColor(hex);
  return `rgba(${r},${g},${b},${a})`;
}

// --- shared drawing helpers for renderers ----------------------------------
export function poly(ctx, pts) {
  ctx.beginPath();
  ctx.moveTo(pts[0][0], pts[0][1]);
  for (let i = 1; i < pts.length; i++) ctx.lineTo(pts[i][0], pts[i][1]);
  ctx.closePath();
}
export function fillPoly(ctx, pts, fill) { poly(ctx, pts); ctx.fillStyle = fill; ctx.fill(); }
export function circle(ctx, x, y, r, fill, stroke, lw = 1) {
  ctx.beginPath(); ctx.arc(x, y, Math.max(0.1, r), 0, Math.PI * 2);
  if (fill) { ctx.fillStyle = fill; ctx.fill(); }
  if (stroke) { ctx.strokeStyle = stroke; ctx.lineWidth = lw; ctx.stroke(); }
}
export function ellipse(ctx, x, y, rx, ry, fill, stroke, lw = 1, rot = 0) {
  ctx.beginPath(); ctx.ellipse(x, y, Math.max(0.1, rx), Math.max(0.1, ry), rot, 0, Math.PI * 2);
  if (fill) { ctx.fillStyle = fill; ctx.fill(); }
  if (stroke) { ctx.strokeStyle = stroke; ctx.lineWidth = lw; ctx.stroke(); }
}
export function rrect(ctx, x, y, w, h, r, fill, stroke, lw = 1) {
  ctx.beginPath();
  if (ctx.roundRect) ctx.roundRect(x, y, w, h, r); else ctx.rect(x, y, w, h);
  if (fill) { ctx.fillStyle = fill; ctx.fill(); }
  if (stroke) { ctx.strokeStyle = stroke; ctx.lineWidth = lw; ctx.stroke(); }
}
export function starPath(ctx, x, y, outer, inner, points) {
  ctx.beginPath();
  for (let i = 0; i < points * 2; i++) {
    const r = i % 2 ? inner : outer, a = (i * Math.PI) / points - Math.PI / 2;
    ctx.lineTo(x + Math.cos(a) * r, y + Math.sin(a) * r);
  }
  ctx.closePath();
}
/** Cartoon eyes that blink every few seconds. */
export function eyes(ctx, x, y, gap, r, t, { pupil = '#111', white = '#fff', look = 0 } = {}) {
  const blink = (t % 4.2) < 0.13 ? 0.12 : 1;
  for (const dx of [-gap, gap]) {
    ellipse(ctx, x + dx, y, r, r * blink, white);
    if (blink > 0.5) {
      circle(ctx, x + dx + look * r * 0.3, y + r * 0.1, r * 0.55, pupil);
      circle(ctx, x + dx + look * r * 0.3 - r * 0.2, y - r * 0.15, r * 0.18, '#fff');
    }
  }
}

function sparkles(ctx, size, t) {
  const s = size / 2;
  for (let i = 0; i < 2; i++) {
    const cycle = t * 0.8 + i * 0.5, a = Math.sin((cycle % 1) * Math.PI);
    if (a < 0.05) continue;
    const ang = i * 2.4 + Math.floor(cycle) * 1.7, r = s * 0.3 * a;
    starPath(ctx, Math.cos(ang) * s * 0.55, Math.sin(ang) * s * 0.45 - s * 0.1, r, r * 0.18, 4);
    ctx.fillStyle = `rgba(255,255,255,${0.9 * a})`;
    ctx.fill();
  }
}

/**
 * Draw an entity centred on (x, y). `look` is an appearance config ({art, color, accent, fire}).
 * opts: glow, still (no animation), phase (animation offset).
 */
export function drawEntity(ctx, look, x, y, size, t = 0, { glow = false, still = false, phase = 0 } = {}) {
  const r = renderers.get(look?.art) || renderers.get('brilliant');
  const color = look?.color || '#ffffff';
  const tt = still ? 0 : t + phase;
  ctx.save();
  ctx.translate(x, y);
  if (glow) {
    const g = ctx.createRadialGradient(0, 0, size * 0.1, 0, 0, size * 1.15);
    g.addColorStop(0, rgba(look?.accent || color, 0.55));
    g.addColorStop(1, rgba(look?.accent || color, 0));
    ctx.fillStyle = g;
    ctx.beginPath(); ctx.arc(0, 0, size * 1.15, 0, Math.PI * 2); ctx.fill();
  }
  r?.fn(ctx, { ...look, color }, size, tt, { still });
  if (r?.sparkle && !still && size > 18) sparkles(ctx, size, tt);
  ctx.restore();
}

const BADGE = {
  challenge: { bg: '#ff9f1c', draw: (ctx, r) => { rrect(ctx, -r * 0.42, -r * 0.05, r * 0.84, r * 0.6, r * 0.1, '#fff'); ctx.strokeStyle = '#fff'; ctx.lineWidth = r * 0.16; ctx.beginPath(); ctx.arc(0, -r * 0.08, r * 0.28, Math.PI, 0); ctx.stroke(); } },
  mission:   { bg: '#7c5cff', draw: (ctx, r) => { ctx.strokeStyle = '#fff'; ctx.lineWidth = r * 0.14; ctx.beginPath(); ctx.moveTo(-r * 0.3, r * 0.5); ctx.lineTo(-r * 0.3, -r * 0.5); ctx.stroke(); fillPoly(ctx, [[-r * 0.3, -r * 0.5], [r * 0.45, -r * 0.28], [-r * 0.3, -r * 0.05]], '#fff'); } },
  done:      { bg: '#2ecc71', draw: (ctx, r) => { ctx.strokeStyle = '#fff'; ctx.lineWidth = r * 0.2; ctx.lineCap = 'round'; ctx.beginPath(); ctx.moveTo(-r * 0.4, 0); ctx.lineTo(-r * 0.1, r * 0.3); ctx.lineTo(r * 0.42, -r * 0.3); ctx.stroke(); } },
  met:       { bg: '#39a0ff', draw: (ctx, r) => { ellipse(ctx, 0, 0, r * 0.5, r * 0.3, '#fff'); circle(ctx, 0, 0, r * 0.17, '#39a0ff'); } },
  mine:      { bg: '#ffc93c', draw: (ctx, r) => { starPath(ctx, 0, r * 0.03, r * 0.5, r * 0.22, 5); ctx.fillStyle = '#3a2200'; ctx.fill(); } },
};

/** Little status badges around an entity: challenge, mission, mission done, met before, yours. */
export function drawBadges(ctx, x, y, size, keys) {
  const r = Math.max(6, size * 0.17);
  keys.forEach((k, i) => {
    const b = BADGE[k];
    if (!b) return;
    const a = -Math.PI / 4 + i * 0.75;
    const bx = x + Math.cos(a) * size * 0.55, by = y + Math.sin(a) * size * 0.55;
    ctx.save();
    ctx.translate(bx, by);
    circle(ctx, 0, 0, r, b.bg, 'rgba(0,0,0,0.5)', 1.2);
    b.draw(ctx, r);
    ctx.restore();
  });
}

/** Which badges an entity summary deserves. */
export function badgesFor(e) {
  const out = [];
  if (e.challenge) out.push('challenge');
  if (e.missionDone) out.push('done'); else if (e.mission) out.push('mission');
  if (e.createdByMe || e.releasedByMe) out.push('mine');
  else if (e.metBefore) out.push('met');
  return out;
}

const iconCache = new Map();

/** Static icon as a data: URL, for <img> tags. */
export function entityIcon(look, px = 40) {
  const key = `${look?.art}|${look?.color}|${look?.accent}|${px}`;
  let url = iconCache.get(key);
  if (url) return url;
  const dpr = 2, c = document.createElement('canvas');
  c.width = c.height = px * dpr;
  const ctx = c.getContext('2d');
  ctx.scale(dpr, dpr);
  drawEntity(ctx, look, px / 2, px / 2, px * 0.8, 0, { still: true });
  url = c.toDataURL();
  iconCache.set(key, url);
  return url;
}
