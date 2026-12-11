// Treasure art: coin, round brilliant, step (emerald) cut, crystal cluster.
import { registerArt, shade, poly, fillPoly, starPath } from './index.js';

function coin(ctx, look, size, t, { still }) {
  const color = look.color, s = size / 2;
  const turn = still ? 0 : t * 2.2;
  const sx = Math.cos(turn);
  const w = Math.max(Math.abs(sx), 0.07) * s;
  const thick = s * 0.17 * Math.abs(Math.sin(turn));
  const dir = Math.sin(turn) >= 0 ? 1 : -1;
  if (thick > 0.4) {
    ctx.fillStyle = shade(color, -0.45);
    ctx.beginPath(); ctx.ellipse(dir * thick, 0, w, s, 0, 0, Math.PI * 2); ctx.fill();
    ctx.fillRect(Math.min(0, dir * thick), -s, Math.abs(thick), s * 2);
  }
  const face = ctx.createLinearGradient(-w, -s, w, s);
  face.addColorStop(0, shade(color, 0.55)); face.addColorStop(0.45, color); face.addColorStop(1, shade(color, -0.35));
  ctx.fillStyle = face;
  ctx.beginPath(); ctx.ellipse(0, 0, w, s, 0, 0, Math.PI * 2); ctx.fill();
  ctx.strokeStyle = shade(color, -0.5); ctx.lineWidth = Math.max(1, s * 0.06); ctx.stroke();
  ctx.strokeStyle = shade(color, -0.25); ctx.lineWidth = Math.max(0.8, s * 0.08);
  ctx.beginPath(); ctx.ellipse(0, 0, w * 0.76, s * 0.76, 0, 0, Math.PI * 2); ctx.stroke();
  if (Math.abs(sx) > 0.22) {
    ctx.save(); ctx.scale(sx, 1);
    starPath(ctx, 0, s * 0.03, s * 0.42, s * 0.18, 5);
    ctx.fillStyle = shade(color, -0.22); ctx.fill();
    ctx.restore();
  }
  ctx.fillStyle = 'rgba(255,255,255,0.38)';
  ctx.beginPath(); ctx.ellipse(-w * 0.32, -s * 0.42, w * 0.34, s * 0.15, -0.5, 0, Math.PI * 2); ctx.fill();
}

const BR_T = [[-0.5, -0.52], [0, -0.52], [0.5, -0.52]];
const BR_G = [[-1, -0.12], [-0.25, -0.12], [0.25, -0.12], [1, -0.12]];
const BR_C = [0, 0.86];
const CROWN_L = [0.5, 0.12, 0.32, -0.05, 0.22];
const PAV_L = [-0.18, 0.28, -0.42];

function brilliant(ctx, look, size, t) {
  const color = look.color, s = size / 2;
  const P = ([x, y]) => [x * s, y * s];
  const [T0, T1, T2] = BR_T.map(P);
  const [G0, G1, G2, G3] = BR_G.map(P);
  const C = P(BR_C);
  const crown = [[G0, T0, G1], [T0, G1, T1], [G1, T1, G2], [T1, G2, T2], [G2, T2, G3]];
  const pav = [[G0, G1, C], [G1, G2, C], [G2, G3, C]];
  crown.forEach((tri, i) => fillPoly(ctx, tri, shade(color, CROWN_L[i] + Math.sin(t * 1.7 + i) * 0.16)));
  pav.forEach((tri, i) => fillPoly(ctx, tri, shade(color, PAV_L[i] + Math.sin(t * 1.3 + i * 2) * 0.16)));
  if (look.fire) {
    ctx.globalCompositeOperation = 'overlay';
    [...crown, ...pav].forEach((tri, i) => fillPoly(ctx, tri, `hsla(${(t * 70 + i * 47) % 360},95%,60%,0.45)`));
    ctx.globalCompositeOperation = 'source-over';
  }
  ctx.lineJoin = 'round';
  ctx.strokeStyle = 'rgba(255,255,255,0.4)'; ctx.lineWidth = Math.max(0.6, s * 0.03);
  for (const tri of [...crown, ...pav]) { poly(ctx, tri); ctx.stroke(); }
  ctx.strokeStyle = shade(color, -0.6); ctx.lineWidth = Math.max(1, s * 0.055);
  poly(ctx, [T0, T2, G3, C, G0]); ctx.stroke();
}

function octagon(ctx, w, h, c) {
  poly(ctx, [[-w + c, -h], [w - c, -h], [w, -h + c], [w, h - c], [w - c, h], [-w + c, h], [-w, h - c], [-w, -h + c]]);
}

function stepCut(ctx, look, size, t) {
  const color = look.color, s = size / 2;
  ctx.rotate(Math.sin(t * 1.1) * 0.12);
  const w = s * 0.72, h = s * 0.95, c = s * 0.28;
  let g = ctx.createLinearGradient(-w, -h, w, h);
  g.addColorStop(0, shade(color, 0.55)); g.addColorStop(0.5, color); g.addColorStop(1, shade(color, -0.55));
  octagon(ctx, w, h, c); ctx.fillStyle = g; ctx.fill();
  ctx.strokeStyle = shade(color, -0.6); ctx.lineWidth = Math.max(1, s * 0.055); ctx.stroke();
  const k1 = 0.72, k2 = 0.46;
  g = ctx.createLinearGradient(w, h, -w, -h);
  g.addColorStop(0, shade(color, 0.4)); g.addColorStop(1, shade(color, -0.4));
  octagon(ctx, w * k1, h * k1, c * k1); ctx.fillStyle = g; ctx.fill();
  octagon(ctx, w * k2, h * k2, c * k2); ctx.fillStyle = shade(color, 0.15 + Math.sin(t * 2) * 0.14); ctx.fill();
  const corners = k => [[-w * k + c * k, -h * k], [w * k - c * k, -h * k], [w * k, -h * k + c * k], [w * k, h * k - c * k],
    [w * k - c * k, h * k], [-w * k + c * k, h * k], [-w * k, h * k - c * k], [-w * k, -h * k + c * k]];
  const outer = corners(1), inner = corners(k2);
  ctx.strokeStyle = 'rgba(255,255,255,0.38)'; ctx.lineWidth = Math.max(0.6, s * 0.028);
  ctx.beginPath(); outer.forEach((p, i) => { ctx.moveTo(p[0], p[1]); ctx.lineTo(inner[i][0], inner[i][1]); }); ctx.stroke();
  octagon(ctx, w * k1, h * k1, c * k1); ctx.stroke();
  octagon(ctx, w * k2, h * k2, c * k2); ctx.stroke();
}

function shard(ctx, color, s, t, tone) {
  const p = [[0, -1], [0.34, -0.6], [0.34, 0.8], [0, 1], [-0.34, 0.8], [-0.34, -0.6]].map(([x, y]) => [x * s, y * s]);
  const mid = [0, -0.6 * s];
  fillPoly(ctx, [p[0], p[5], p[4], p[3]], shade(color, -0.3 + tone));
  fillPoly(ctx, [p[0], p[1], p[2], p[3]], shade(color, 0.2 + tone + Math.sin(t * 1.8) * 0.12));
  fillPoly(ctx, [p[0], mid, p[5]], shade(color, 0.05 + tone));
  fillPoly(ctx, [p[0], p[1], mid], shade(color, 0.55 + tone));
  ctx.strokeStyle = 'rgba(255,255,255,0.4)'; ctx.lineWidth = Math.max(0.6, s * 0.035);
  ctx.beginPath(); ctx.moveTo(p[5][0], p[5][1]); ctx.lineTo(mid[0], mid[1]); ctx.lineTo(p[1][0], p[1][1]);
  ctx.moveTo(mid[0], mid[1]); ctx.lineTo(p[3][0], p[3][1]); ctx.stroke();
  poly(ctx, p); ctx.strokeStyle = shade(color, -0.6); ctx.lineWidth = Math.max(1, s * 0.06); ctx.stroke();
}

function crystal(ctx, look, size, t) {
  const s = size / 2;
  ctx.rotate(Math.sin(t * 0.9) * 0.06);
  ctx.save(); ctx.translate(-s * 0.42, s * 0.28); ctx.rotate(-0.55); shard(ctx, look.color, s * 0.55, t + 1, -0.15); ctx.restore();
  ctx.save(); ctx.translate(s * 0.4, s * 0.32); ctx.rotate(0.5); shard(ctx, look.color, s * 0.5, t + 2, 0.05); ctx.restore();
  shard(ctx, look.color, s * 0.92, t, 0);
}

registerArt('coin', coin, { sparkle: true });
registerArt('brilliant', brilliant, { sparkle: true });
registerArt('step', stepCut, { sparkle: true });
registerArt('crystal', crystal, { sparkle: true });
