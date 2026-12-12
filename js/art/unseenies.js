// Companion characters. Each renderer draws roughly within ±size/2, centred, with small idle
// animations (blinks, waves, wags). Colours come from the appearance config (color/accent).
import { registerArt, shade, circle, ellipse, rrect, eyes, fillPoly, poly } from './index.js';

function robot(ctx, look, size, t) {
  const s = size / 2, c = look.color, a = look.accent || '#39e1ff', dark = shade(c, -0.45);
  const lw = Math.max(1, s * 0.05);
  // antenna
  ctx.strokeStyle = dark; ctx.lineWidth = lw * 1.2;
  ctx.beginPath(); ctx.moveTo(0, -0.66 * s); ctx.lineTo(0, -0.88 * s); ctx.stroke();
  circle(ctx, 0, -0.93 * s, 0.09 * s, a);
  circle(ctx, 0, -0.93 * s, 0.16 * s * (0.8 + 0.2 * Math.sin(t * 4)), `rgba(57,225,255,${0.25 + 0.15 * Math.sin(t * 4)})`);
  // arms (behind body)
  for (const side of [-1, 1]) {
    ctx.save();
    ctx.translate(side * 0.36 * s, -0.02 * s);
    ctx.rotate(side * (0.35 + Math.sin(t * 3 + (side > 0 ? 1.5 : 0)) * 0.3));
    rrect(ctx, -0.06 * s, 0, 0.12 * s, 0.42 * s, 0.05 * s, shade(c, -0.15), dark, lw);
    circle(ctx, 0, 0.46 * s, 0.08 * s, a, dark, lw);
    ctx.restore();
  }
  // legs
  for (const side of [-1, 1]) {
    rrect(ctx, side * 0.15 * s - 0.07 * s, 0.46 * s, 0.14 * s, 0.3 * s, 0.04 * s, shade(c, -0.2), dark, lw);
    rrect(ctx, side * 0.15 * s - 0.13 * s, 0.72 * s, 0.26 * s, 0.12 * s, 0.06 * s, dark);
  }
  // body
  const bg = ctx.createLinearGradient(-0.4 * s, 0, 0.4 * s, 0);
  bg.addColorStop(0, shade(c, 0.35)); bg.addColorStop(1, shade(c, -0.15));
  rrect(ctx, -0.38 * s, -0.12 * s, 0.76 * s, 0.62 * s, 0.1 * s, bg, dark, lw);
  circle(ctx, 0, 0.14 * s, 0.11 * s, a, dark, lw);
  circle(ctx, 0, 0.14 * s, 0.05 * s, '#fff');
  for (let i = 0; i < 3; i++) rrect(ctx, -0.26 * s + i * 0.11 * s, 0.34 * s, 0.07 * s, 0.07 * s, 0.02 * s, i === Math.floor(t * 2) % 3 ? a : shade(c, -0.3));
  // neck + head
  rrect(ctx, -0.08 * s, -0.2 * s, 0.16 * s, 0.1 * s, 0.02 * s, dark);
  const hg = ctx.createLinearGradient(0, -0.68 * s, 0, -0.18 * s);
  hg.addColorStop(0, shade(c, 0.4)); hg.addColorStop(1, shade(c, -0.05));
  rrect(ctx, -0.42 * s, -0.68 * s, 0.84 * s, 0.5 * s, 0.13 * s, hg, dark, lw);
  const blink = (t % 3.7) < 0.12 ? 0.15 : 1;
  for (const dx of [-0.17, 0.17]) {
    ellipse(ctx, dx * s, -0.45 * s, 0.1 * s, 0.1 * s * blink, a);
    if (blink > 0.5) circle(ctx, dx * s - 0.03 * s, -0.48 * s, 0.03 * s, '#fff');
  }
  rrect(ctx, -0.14 * s, -0.3 * s, 0.28 * s, 0.06 * s, 0.03 * s, dark);
}

function penguin(ctx, look, size, t) {
  const s = size / 2, c = look.color, a = look.accent || '#ffb000';
  const lw = Math.max(1, s * 0.04);
  for (const side of [-1, 1]) {  // flippers
    ctx.save();
    ctx.translate(side * 0.48 * s, -0.02 * s);
    ctx.rotate(side * (0.35 + Math.max(0, Math.sin(t * 5)) * (side > 0 ? 0.5 : 0.1)));
    ellipse(ctx, 0, 0.25 * s, 0.12 * s, 0.36 * s, shade(c, -0.2));
    ctx.restore();
  }
  for (const side of [-1, 1]) ellipse(ctx, side * 0.2 * s, 0.86 * s, 0.17 * s, 0.07 * s, a, shade(a, -0.4), lw);
  ellipse(ctx, 0, 0.05 * s, 0.52 * s, 0.84 * s, c, shade(c, -0.5), lw);
  ellipse(ctx, 0, 0.2 * s, 0.37 * s, 0.6 * s, '#f8fbff');
  ellipse(ctx, 0, -0.42 * s, 0.32 * s, 0.22 * s, '#f8fbff');
  eyes(ctx, 0, -0.45 * s, 0.14 * s, 0.085 * s, t, { pupil: '#111' });
  fillPoly(ctx, [[-0.11 * s, -0.33 * s], [0.11 * s, -0.33 * s], [0, -0.18 * s]], a);
  circle(ctx, -0.26 * s, -0.3 * s, 0.05 * s, 'rgba(255,120,140,0.45)');
  circle(ctx, 0.26 * s, -0.3 * s, 0.05 * s, 'rgba(255,120,140,0.45)');
  // tiny explorer bow tie
  fillPoly(ctx, [[0, -0.08 * s], [-0.13 * s, -0.15 * s], [-0.13 * s, -0.01 * s]], '#e0533d');
  fillPoly(ctx, [[0, -0.08 * s], [0.13 * s, -0.15 * s], [0.13 * s, -0.01 * s]], '#e0533d');
  circle(ctx, 0, -0.08 * s, 0.035 * s, shade('#e0533d', -0.3));
}

function cat(ctx, look, size, t) {
  const s = size / 2, c = look.color, a = look.accent || '#ffe0bf', dark = shade(c, -0.45);
  const lw = Math.max(1, s * 0.04);
  ctx.strokeStyle = c; ctx.lineWidth = 0.13 * s; ctx.lineCap = 'round';
  const sway = Math.sin(t * 1.8) * 0.15 * s;
  ctx.beginPath(); ctx.moveTo(0.3 * s, 0.6 * s); ctx.quadraticCurveTo(0.85 * s, 0.5 * s, 0.7 * s + sway, -0.05 * s); ctx.stroke();
  ellipse(ctx, 0, 0.45 * s, 0.42 * s, 0.4 * s, c, dark, lw);
  for (const side of [-1, 1]) ellipse(ctx, side * 0.2 * s, 0.82 * s, 0.13 * s, 0.07 * s, a, dark, lw);
  for (const side of [-1, 1]) {
    fillPoly(ctx, [[side * 0.14 * s, -0.62 * s], [side * 0.46 * s, -0.48 * s], [side * 0.42 * s, -0.92 * s]], c);
    poly(ctx, [[side * 0.14 * s, -0.62 * s], [side * 0.46 * s, -0.48 * s], [side * 0.42 * s, -0.92 * s]]);
    ctx.strokeStyle = dark; ctx.lineWidth = lw; ctx.stroke();
    fillPoly(ctx, [[side * 0.24 * s, -0.6 * s], [side * 0.4 * s, -0.53 * s], [side * 0.39 * s, -0.8 * s]], '#ffb3c1');
  }
  circle(ctx, 0, -0.27 * s, 0.47 * s, c, dark, lw);
  ctx.strokeStyle = shade(c, -0.25); ctx.lineWidth = lw * 1.4;
  for (const dx of [-0.12, 0, 0.12]) { ctx.beginPath(); ctx.moveTo(dx * s, -0.72 * s); ctx.lineTo(dx * s * 1.3, -0.58 * s); ctx.stroke(); }
  ellipse(ctx, 0, -0.08 * s, 0.22 * s, 0.15 * s, a);
  eyes(ctx, 0, -0.32 * s, 0.17 * s, 0.09 * s, t, { pupil: '#1b5e20', look: Math.sin(t * 0.7) });
  fillPoly(ctx, [[-0.05 * s, -0.15 * s], [0.05 * s, -0.15 * s], [0, -0.09 * s]], '#ff7a93');
  ctx.strokeStyle = dark; ctx.lineWidth = lw;
  ctx.beginPath(); ctx.moveTo(0, -0.09 * s); ctx.quadraticCurveTo(-0.06 * s, -0.01 * s, -0.11 * s, -0.05 * s);
  ctx.moveTo(0, -0.09 * s); ctx.quadraticCurveTo(0.06 * s, -0.01 * s, 0.11 * s, -0.05 * s); ctx.stroke();
  ctx.strokeStyle = 'rgba(255,255,255,0.85)';
  for (const side of [-1, 1]) for (const dy of [-0.11, -0.05]) {
    ctx.beginPath(); ctx.moveTo(side * 0.2 * s, dy * s); ctx.lineTo(side * 0.5 * s, (dy - 0.03) * s); ctx.stroke();
  }
}

function dog(ctx, look, size, t) {
  const s = size / 2, c = look.color, a = look.accent || '#6b4226', dark = shade(c, -0.5);
  const lw = Math.max(1, s * 0.04);
  ctx.save(); ctx.translate(0.36 * s, 0.4 * s); ctx.rotate(-0.6 + Math.sin(t * 9) * 0.45);
  ellipse(ctx, 0, -0.18 * s, 0.07 * s, 0.2 * s, c, dark, lw); ctx.restore();
  ellipse(ctx, 0, 0.45 * s, 0.42 * s, 0.4 * s, c, dark, lw);
  ellipse(ctx, 0, 0.5 * s, 0.24 * s, 0.26 * s, shade(c, 0.35));
  for (const side of [-1, 1]) ellipse(ctx, side * 0.2 * s, 0.82 * s, 0.13 * s, 0.07 * s, shade(c, 0.3), dark, lw);
  rrect(ctx, -0.3 * s, 0.03 * s, 0.6 * s, 0.1 * s, 0.05 * s, '#e0533d');
  circle(ctx, 0, 0.15 * s, 0.06 * s, '#ffc93c', shade('#ffc93c', -0.4), lw);
  circle(ctx, 0, -0.27 * s, 0.45 * s, c, dark, lw);
  for (const side of [-1, 1]) {
    ctx.save(); ctx.translate(side * 0.4 * s, -0.42 * s); ctx.rotate(side * (0.25 + Math.sin(t * 2 + side) * 0.08));
    ellipse(ctx, 0, 0.22 * s, 0.13 * s, 0.3 * s, a, shade(a, -0.4), lw); ctx.restore();
  }
  ellipse(ctx, 0, -0.06 * s, 0.24 * s, 0.17 * s, shade(c, 0.45));
  eyes(ctx, 0, -0.34 * s, 0.16 * s, 0.085 * s, t, { pupil: '#2b1a0e' });
  ellipse(ctx, 0, -0.14 * s, 0.085 * s, 0.06 * s, '#1a1a1a');
  const pant = 0.85 + Math.abs(Math.sin(t * 6)) * 0.3;
  ellipse(ctx, 0.02 * s, 0.06 * s, 0.065 * s, 0.09 * s * pant, '#ff7a93', shade('#ff7a93', -0.3), lw * 0.8);
}

function alien(ctx, look, size, t) {
  const s = size / 2, c = look.color, a = look.accent || '#2b1d4f', dark = shade(c, -0.5);
  const lw = Math.max(1, s * 0.04);
  for (const side of [-1, 1]) {
    const tip = [side * (0.34 + Math.sin(t * 2.5 + side) * 0.05) * s, -0.95 * s];
    ctx.strokeStyle = dark; ctx.lineWidth = lw * 1.2;
    ctx.beginPath(); ctx.moveTo(side * 0.14 * s, -0.62 * s); ctx.quadraticCurveTo(side * 0.2 * s, -0.85 * s, tip[0], tip[1]); ctx.stroke();
    circle(ctx, tip[0], tip[1], 0.08 * s, shade(c, 0.4), dark, lw);
    circle(ctx, tip[0], tip[1], 0.14 * s, `rgba(180,255,170,${0.2 + 0.15 * Math.sin(t * 5 + side)})`);
  }
  ctx.strokeStyle = c; ctx.lineWidth = 0.08 * s; ctx.lineCap = 'round';
  for (const side of [-1, 1]) {
    const wave = side > 0 ? Math.sin(t * 4) * 0.25 : 0;
    ctx.beginPath(); ctx.moveTo(side * 0.22 * s, 0.2 * s); ctx.lineTo(side * 0.5 * s, (0.05 - wave) * s); ctx.stroke();
    ctx.beginPath(); ctx.moveTo(side * 0.12 * s, 0.6 * s); ctx.lineTo(side * 0.16 * s, 0.86 * s); ctx.stroke();
  }
  ellipse(ctx, 0, 0.36 * s, 0.27 * s, 0.33 * s, c, dark, lw);
  rrect(ctx, -0.27 * s, 0.38 * s, 0.54 * s, 0.07 * s, 0.03 * s, a);
  const hg = ctx.createRadialGradient(-0.1 * s, -0.45 * s, 0.05 * s, 0, -0.3 * s, 0.55 * s);
  hg.addColorStop(0, shade(c, 0.45)); hg.addColorStop(1, c);
  ellipse(ctx, 0, -0.3 * s, 0.52 * s, 0.42 * s, hg, dark, lw);
  const blink = (t % 5) < 0.12 ? 0.15 : 1;
  for (const side of [-1, 1]) {
    ellipse(ctx, side * 0.2 * s, -0.3 * s, 0.15 * s, 0.21 * s * blink, a, null, 1, side * -0.45);
    if (blink > 0.5) circle(ctx, side * 0.2 * s - 0.05 * s, -0.37 * s, 0.045 * s, 'rgba(255,255,255,0.9)');
  }
  ctx.strokeStyle = dark; ctx.lineWidth = lw;
  ctx.beginPath(); ctx.arc(0, -0.12 * s, 0.08 * s, 0.15 * Math.PI, 0.85 * Math.PI); ctx.stroke();
}

function duck(ctx, look, size, t) {
  const s = size / 2, c = look.color, a = look.accent || '#ff8a1f', dark = shade(c, -0.45);
  const lw = Math.max(1, s * 0.04);
  ctx.rotate(Math.sin(t * 1.6) * 0.08);
  fillPoly(ctx, [[0.5 * s, 0.25 * s], [0.78 * s, -0.02 * s], [0.66 * s, 0.4 * s]], c);
  const bg = ctx.createLinearGradient(0, -0.1 * s, 0, 0.8 * s);
  bg.addColorStop(0, shade(c, 0.3)); bg.addColorStop(1, shade(c, -0.15));
  ellipse(ctx, 0.05 * s, 0.38 * s, 0.62 * s, 0.42 * s, bg, dark, lw);
  ellipse(ctx, 0.15 * s, 0.34 * s, 0.32 * s, 0.19 * s, shade(c, -0.12), dark, lw * 0.8, -0.2);
  circle(ctx, -0.15 * s, -0.3 * s, 0.36 * s, shade(c, 0.15), dark, lw);
  ellipse(ctx, -0.52 * s, -0.22 * s, 0.2 * s, 0.09 * s, a, shade(a, -0.4), lw);
  ctx.strokeStyle = shade(a, -0.4); ctx.lineWidth = lw;
  ctx.beginPath(); ctx.moveTo(-0.7 * s, -0.22 * s); ctx.lineTo(-0.36 * s, -0.21 * s); ctx.stroke();
  const blink = (t % 3.9) < 0.12 ? 0.15 : 1;
  ellipse(ctx, -0.24 * s, -0.4 * s, 0.07 * s, 0.07 * s * blink, '#111');
  if (blink > 0.5) circle(ctx, -0.26 * s, -0.42 * s, 0.022 * s, '#fff');
  ellipse(ctx, -0.02 * s, -0.48 * s, 0.12 * s, 0.05 * s, 'rgba(255,255,255,0.45)', null, 1, -0.4);
  ellipse(ctx, -0.18 * s, 0.24 * s, 0.18 * s, 0.07 * s, 'rgba(255,255,255,0.35)', null, 1, -0.2);
}

function paper(ctx, look, size, t) {
  const s = size / 2, c = look.color, a = look.accent || '#e0533d', ink = '#3b3b48';
  ctx.rotate(Math.sin(t * 2.2) * 0.07);
  const body = [[-0.25, -0.33], [-0.64, -0.13], [-0.6, 0.0], [-0.22, -0.11], [-0.22, 0.3], [-0.32, 0.88], [-0.08, 0.88], [0, 0.42],
    [0.08, 0.88], [0.32, 0.88], [0.22, 0.3], [0.22, -0.11], [0.6, 0.0], [0.64, -0.13], [0.25, -0.33]].map(([x, y]) => [x * s, y * s]);
  ctx.save();
  ctx.shadowColor = 'rgba(0,0,0,0.25)'; ctx.shadowBlur = s * 0.12; ctx.shadowOffsetY = s * 0.04;
  fillPoly(ctx, body, c);
  circle(ctx, 0, -0.58 * s, 0.26 * s, c);
  ctx.restore();
  ctx.strokeStyle = shade(c, -0.35); ctx.lineWidth = Math.max(1, s * 0.035);
  poly(ctx, body); ctx.stroke();
  circle(ctx, 0, -0.58 * s, 0.26 * s, null, shade(c, -0.35), Math.max(1, s * 0.035));
  ctx.setLineDash([s * 0.06, s * 0.06]); ctx.strokeStyle = 'rgba(0,0,0,0.12)';
  ctx.beginPath(); ctx.moveTo(0, -0.84 * s); ctx.lineTo(0, 0.42 * s); ctx.stroke(); ctx.setLineDash([]);
  const blink = (t % 4.4) < 0.12;
  ctx.strokeStyle = ink; ctx.lineWidth = Math.max(1, s * 0.035); ctx.lineCap = 'round';
  for (const dx of [-0.09, 0.09]) {
    if (blink) { ctx.beginPath(); ctx.moveTo(dx * s - 0.03 * s, -0.62 * s); ctx.lineTo(dx * s + 0.03 * s, -0.62 * s); ctx.stroke(); }
    else circle(ctx, dx * s, -0.62 * s, 0.03 * s, ink);
  }
  ctx.beginPath(); ctx.arc(0, -0.55 * s, 0.09 * s, 0.2 * Math.PI, 0.8 * Math.PI); ctx.stroke();
  rrect(ctx, -0.22 * s, -0.37 * s, 0.44 * s, 0.09 * s, 0.04 * s, a);
  ctx.save(); ctx.translate(0.15 * s, -0.31 * s); ctx.rotate(0.5 + Math.sin(t * 6) * 0.25);
  rrect(ctx, 0, -0.035 * s, 0.32 * s, 0.07 * s, 0.03 * s, shade(a, -0.1)); ctx.restore();
}

registerArt('robot', robot);
registerArt('penguin', penguin);
registerArt('cat', cat);
registerArt('dog', dog);
registerArt('alien', alien);
registerArt('duck', duck);
registerArt('paper', paper);
