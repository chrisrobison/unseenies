// Message, artifact and quest objects: letter, bottle, scroll, chest, map.
import { registerArt, shade, rgba, circle, rrect, fillPoly, poly, starPath } from './index.js';

function letter(ctx, look, size, t) {
  const s = size / 2, c = look.color, a = look.accent || '#d2304a', edge = shade(c, -0.4);
  ctx.rotate(Math.sin(t * 1.2) * 0.1);
  const w = 0.78 * s, h = 0.52 * s, lw = Math.max(1, s * 0.04);
  rrect(ctx, -w, -h, w * 2, h * 2, s * 0.05, c, edge, lw);
  fillPoly(ctx, [[-w, h], [0, 0.02 * s], [w, h]], shade(c, -0.08));
  fillPoly(ctx, [[-w, -h], [0, 0.1 * s], [w, -h]], shade(c, 0.12));
  ctx.strokeStyle = edge; ctx.lineWidth = lw;
  poly(ctx, [[-w, -h], [0, 0.1 * s], [w, -h]]); ctx.stroke();
  ctx.beginPath(); ctx.moveTo(-w, h); ctx.lineTo(-0.1 * s, 0.05 * s); ctx.moveTo(w, h); ctx.lineTo(0.1 * s, 0.05 * s); ctx.stroke();
  circle(ctx, 0, 0.08 * s, 0.17 * s, a, shade(a, -0.4), lw);
  starPath(ctx, 0, 0.09 * s, 0.09 * s, 0.04 * s, 5); ctx.fillStyle = shade(a, -0.3); ctx.fill();
}

function bottle(ctx, look, size, t) {
  const s = size / 2, c = look.color, a = look.accent || '#f3e6c4', lw = Math.max(1, s * 0.04);
  ctx.rotate(-0.55 + Math.sin(t * 1.3) * 0.12);
  rrect(ctx, -0.13 * s, -0.82 * s, 0.26 * s, 0.2 * s, s * 0.04, '#a0622d', shade('#a0622d', -0.4), lw);
  rrect(ctx, -0.12 * s, -0.64 * s, 0.24 * s, 0.4 * s, s * 0.05, rgba(c, 0.5), shade(c, -0.35), lw);
  rrect(ctx, -0.34 * s, -0.28 * s, 0.68 * s, 1.1 * s, s * 0.26, rgba(c, 0.45), shade(c, -0.35), lw);
  rrect(ctx, -0.17 * s, -0.12 * s, 0.34 * s, 0.76 * s, s * 0.08, a, shade(a, -0.35), lw);
  ctx.strokeStyle = '#d2304a'; ctx.lineWidth = lw * 1.5;
  ctx.beginPath(); ctx.moveTo(-0.17 * s, 0.26 * s); ctx.lineTo(0.17 * s, 0.26 * s); ctx.stroke();
  rrect(ctx, -0.27 * s, -0.18 * s, 0.07 * s, 0.8 * s, s * 0.035, 'rgba(255,255,255,0.45)');
}

function scroll(ctx, look, size, t) {
  const s = size / 2, c = look.color, a = look.accent || '#8a5a2b', lw = Math.max(1, s * 0.04);
  ctx.rotate(Math.sin(t * 1.1) * 0.07);
  rrect(ctx, -0.5 * s, -0.55 * s, 1.0 * s, 1.1 * s, 0, c, shade(c, -0.3), lw);
  ctx.strokeStyle = rgba('#5a3a1a', 0.35); ctx.lineWidth = lw;
  for (let i = 0; i < 5; i++) {
    const y = (-0.32 + i * 0.16) * s;
    ctx.beginPath(); ctx.moveTo(-0.36 * s, y); ctx.lineTo((0.36 - (i % 2) * 0.15) * s, y); ctx.stroke();
  }
  for (const y of [-0.7, 0.48]) {
    const g = ctx.createLinearGradient(0, y * s, 0, (y + 0.22) * s);
    g.addColorStop(0, shade(c, 0.2)); g.addColorStop(0.5, shade(c, -0.15)); g.addColorStop(1, shade(c, -0.35));
    rrect(ctx, -0.6 * s, y * s, 1.2 * s, 0.22 * s, 0.11 * s, g, shade(c, -0.4), lw);
    circle(ctx, -0.64 * s, (y + 0.11) * s, 0.08 * s, a);
    circle(ctx, 0.64 * s, (y + 0.11) * s, 0.08 * s, a);
  }
  circle(ctx, 0.22 * s, 0.32 * s, 0.1 * s, '#c0392b', shade('#c0392b', -0.4), lw);
}

function chest(ctx, look, size, t) {
  const s = size / 2, c = look.color, a = look.accent || '#ffc93c', lw = Math.max(1, s * 0.045), dark = shade(c, -0.5);
  const wob = Math.sin(t * 3) > 0.92 ? Math.sin(t * 40) * 0.03 : 0;
  ctx.rotate(wob);
  const body = ctx.createLinearGradient(0, -0.05 * s, 0, 0.65 * s);
  body.addColorStop(0, shade(c, 0.1)); body.addColorStop(1, shade(c, -0.25));
  rrect(ctx, -0.72 * s, -0.05 * s, 1.44 * s, 0.7 * s, s * 0.06, body, dark, lw);
  ctx.strokeStyle = rgba('#000000', 0.25); ctx.lineWidth = lw * 0.8;
  for (const y of [0.18, 0.42]) { ctx.beginPath(); ctx.moveTo(-0.7 * s, y * s); ctx.lineTo(0.7 * s, y * s); ctx.stroke(); }
  ctx.beginPath();
  ctx.moveTo(-0.72 * s, -0.05 * s);
  ctx.bezierCurveTo(-0.72 * s, -0.62 * s, 0.72 * s, -0.62 * s, 0.72 * s, -0.05 * s);
  ctx.closePath();
  const lid = ctx.createLinearGradient(0, -0.6 * s, 0, 0);
  lid.addColorStop(0, shade(c, 0.3)); lid.addColorStop(1, shade(c, -0.05));
  ctx.fillStyle = lid; ctx.fill(); ctx.strokeStyle = dark; ctx.lineWidth = lw; ctx.stroke();
  for (const x of [-0.46, 0.46]) {
    rrect(ctx, (x - 0.07) * s, -0.47 * s, 0.14 * s, 1.12 * s, s * 0.03, a, shade(a, -0.45), lw * 0.8);
  }
  rrect(ctx, -0.74 * s, -0.11 * s, 1.48 * s, 0.11 * s, s * 0.03, a, shade(a, -0.45), lw * 0.8);
  rrect(ctx, -0.15 * s, -0.16 * s, 0.3 * s, 0.36 * s, s * 0.05, a, shade(a, -0.45), lw);
  circle(ctx, 0, -0.03 * s, 0.05 * s, '#1a1a1a');
  fillPoly(ctx, [[-0.03 * s, -0.01 * s], [0.03 * s, -0.01 * s], [0.045 * s, 0.11 * s], [-0.045 * s, 0.11 * s]], '#1a1a1a');
  circle(ctx, -0.3 * s, -0.36 * s, 0.05 * s, 'rgba(255,255,255,0.35)');
}

function map(ctx, look, size, t) {
  const s = size / 2, c = look.color, a = look.accent || '#c0392b', lw = Math.max(1, s * 0.04), edge = shade(c, -0.4);
  ctx.rotate(-0.08 + Math.sin(t * 1.2) * 0.06);
  const panels = [
    [[-0.78, -0.45], [-0.26, -0.56], [-0.26, 0.44], [-0.78, 0.55]],
    [[-0.26, -0.56], [0.26, -0.45], [0.26, 0.55], [-0.26, 0.44]],
    [[0.26, -0.45], [0.78, -0.56], [0.78, 0.44], [0.26, 0.55]],
  ].map(p => p.map(([x, y]) => [x * s, y * s]));
  panels.forEach((p, i) => { fillPoly(ctx, p, shade(c, i === 1 ? -0.1 : 0.06)); poly(ctx, p); ctx.strokeStyle = edge; ctx.lineWidth = lw; ctx.stroke(); });
  ctx.strokeStyle = rgba('#2f6b3a', 0.55); ctx.lineWidth = lw;
  ctx.beginPath(); ctx.arc(-0.45 * s, -0.15 * s, 0.14 * s, 0, Math.PI * 2); ctx.stroke();
  ctx.strokeStyle = rgba('#2b6cb0', 0.5);
  ctx.beginPath(); ctx.moveTo(-0.1 * s, 0.5 * s); ctx.quadraticCurveTo(0.05 * s, 0.1 * s, -0.05 * s, -0.5 * s); ctx.stroke();
  ctx.setLineDash([s * 0.07, s * 0.06]); ctx.lineDashOffset = -t * s * 0.2;
  ctx.strokeStyle = a; ctx.lineWidth = lw * 1.2;
  ctx.beginPath(); ctx.moveTo(-0.62 * s, 0.32 * s); ctx.bezierCurveTo(-0.2 * s, 0.4 * s, 0.1 * s, -0.25 * s, 0.48 * s, -0.22 * s); ctx.stroke();
  ctx.setLineDash([]);
  ctx.lineWidth = lw * 2; ctx.lineCap = 'round';
  const x = 0.52 * s, y = -0.24 * s, k = 0.09 * s;
  ctx.beginPath(); ctx.moveTo(x - k, y - k); ctx.lineTo(x + k, y + k); ctx.moveTo(x + k, y - k); ctx.lineTo(x - k, y + k); ctx.stroke();
}

registerArt('letter', letter);
registerArt('bottle', bottle);
registerArt('scroll', scroll);
registerArt('chest', chest, { sparkle: true });
registerArt('map', map);
