// Radar view: you in the middle, nearby items as blips. Heading-up by default
// (rotates with the compass) so "up" is the way you're facing.

import { drawEntity, drawBadges, badgesFor } from './art/index.js';
import { look } from './state.js';
import { destination, fmtDist, pickupRadius, bearing, distance, D2R, R2D } from './geo.js';

export class Radar {
  constructor(canvas, app) {
    this.c = canvas;
    this.ctx = canvas.getContext('2d');
    this.app = app;
    this.w = 0; this.h = 0; this.dpr = 1;
    this.hits = [];
    canvas.addEventListener('click', e => this._tap(e));
    new ResizeObserver(() => this.resize()).observe(canvas);
  }

  resize() {
    const r = this.c.getBoundingClientRect();
    if (!r.width) return;
    this.dpr = Math.min(window.devicePixelRatio || 1, 2.5);
    this.w = r.width; this.h = r.height;
    this.c.width = Math.round(r.width * this.dpr);
    this.c.height = Math.round(r.height * this.dpr);
  }

  get rotation() {
    const { headingUp, compass } = this.app;
    return headingUp && compass.heading != null ? compass.heading : 0;
  }

  geometry() {
    return { cx: this.w / 2, cy: this.h / 2, R: Math.max(10, Math.min(this.w, this.h) / 2 - 16) };
  }

  /** Screen position for something at distance d (m) on bearing brg (deg). */
  project(d, brg, g = this.geometry()) {
    const a = (brg - this.rotation) * D2R;
    const r = Math.min(d, this.app.range) / this.app.range * g.R;
    return [g.cx + Math.sin(a) * r, g.cy - Math.cos(a) * r];
  }

  draw(t) {
    const { ctx, app } = this;
    if (!this.w) { this.resize(); if (!this.w) return; }
    ctx.setTransform(this.dpr, 0, 0, this.dpr, 0, 0);
    ctx.clearRect(0, 0, this.w, this.h);
    const g = this.geometry();
    const { cx, cy, R } = g;
    const rot = this.rotation;
    const range = app.range;

    // Disc
    const bg = ctx.createRadialGradient(cx, cy, 0, cx, cy, R);
    bg.addColorStop(0, 'rgba(18,70,84,0.65)');
    bg.addColorStop(1, 'rgba(6,22,34,0.92)');
    ctx.fillStyle = bg;
    ctx.beginPath(); ctx.arc(cx, cy, R, 0, Math.PI * 2); ctx.fill();
    ctx.strokeStyle = 'rgba(80,230,255,0.45)';
    ctx.lineWidth = 1.5;
    ctx.stroke();

    // Range rings + labels
    ctx.font = '600 10px system-ui, sans-serif';
    ctx.textAlign = 'left';
    for (let i = 1; i <= 4; i++) {
      const r = (R * i) / 4;
      ctx.strokeStyle = 'rgba(80,230,255,0.16)';
      ctx.lineWidth = 1;
      ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2); ctx.stroke();
      ctx.fillStyle = 'rgba(150,240,255,0.55)';
      ctx.fillText(fmtDist((range * i) / 4), cx + 4, cy - r + 12);
    }

    // Cross-hairs and cardinal points (rotate with heading)
    ctx.save();
    ctx.translate(cx, cy);
    ctx.rotate(-rot * D2R);
    ctx.strokeStyle = 'rgba(80,230,255,0.12)';
    ctx.beginPath(); ctx.moveTo(0, -R); ctx.lineTo(0, R); ctx.moveTo(-R, 0); ctx.lineTo(R, 0); ctx.stroke();
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    for (const [label, a] of [['N', 0], ['E', 90], ['S', 180], ['W', 270]]) {
      ctx.save();
      ctx.rotate(a * D2R);
      ctx.translate(0, -R + 11);
      ctx.rotate((rot - a) * D2R);      // keep letters upright
      ctx.fillStyle = label === 'N' ? '#ff5d73' : 'rgba(170,240,255,0.75)';
      ctx.font = `800 ${label === 'N' ? 13 : 11}px system-ui, sans-serif`;
      ctx.fillText(label, 0, 0);
      ctx.restore();
    }
    ctx.restore();
    ctx.textBaseline = 'alphabetic';

    // Sweep
    const sweep = (t * 1.3) % (Math.PI * 2);
    const wedge = 0.9;
    if (ctx.createConicGradient) {
      const cg = ctx.createConicGradient(sweep - wedge, cx, cy);
      const k = wedge / (Math.PI * 2);
      cg.addColorStop(0, 'rgba(60,240,255,0)');
      cg.addColorStop(k, 'rgba(60,240,255,0.26)');
      cg.addColorStop(Math.min(1, k + 0.001), 'rgba(60,240,255,0)');
      cg.addColorStop(1, 'rgba(60,240,255,0)');
      ctx.fillStyle = cg;
      ctx.beginPath(); ctx.arc(cx, cy, R, 0, Math.PI * 2); ctx.fill();
    }
    ctx.strokeStyle = 'rgba(120,250,255,0.55)';
    ctx.beginPath(); ctx.moveTo(cx, cy); ctx.lineTo(cx + Math.cos(sweep) * R, cy + Math.sin(sweep) * R); ctx.stroke();

    if (!app.pos) return;
    const scale = R / range;

    // Accuracy blob + pickup radius
    const acc = app.pos.acc;
    ctx.fillStyle = 'rgba(80,170,255,0.10)';
    ctx.beginPath(); ctx.arc(cx, cy, Math.min(R, acc * scale), 0, Math.PI * 2); ctx.fill();
    const pr = pickupRadius(app.cfg, acc, 10) * scale;
    if (pr > 6) {
      ctx.save();
      ctx.setLineDash([4, 5]);
      ctx.lineDashOffset = -t * 12;
      ctx.strokeStyle = 'rgba(255,201,60,0.7)';
      ctx.lineWidth = 1.5;
      ctx.beginPath(); ctx.arc(cx, cy, Math.min(R, pr), 0, Math.PI * 2); ctx.stroke();
      ctx.restore();
    }

    // Sim walk target
    const target = app.geo.sim?.target;
    if (target) {
      const [tx, ty] = this.project(distance(app.pos, target), bearing(app.pos, target), g);
      ctx.strokeStyle = 'rgba(255,255,255,0.6)';
      ctx.lineWidth = 2;
      ctx.beginPath(); ctx.moveTo(tx - 5, ty - 5); ctx.lineTo(tx + 5, ty + 5); ctx.moveTo(tx + 5, ty - 5); ctx.lineTo(tx - 5, ty + 5); ctx.stroke();
    }

    // Items, far first so near ones draw on top
    this.hits = [];
    for (let i = app.items.length - 1; i >= 0; i--) {
      const it = app.items[i];
      if (it.dist == null) continue;
      const out = it.dist > range;
      const [x, y] = this.project(it.dist, it.brg, g);
      // brighten blips just after the sweep passes them
      const blipAngle = Math.atan2(y - cy, x - cx);
      const since = ((sweep - blipAngle) % (Math.PI * 2) + Math.PI * 2) % (Math.PI * 2);
      const fresh = 1 - since / (Math.PI * 2);
      const size = out ? 11 : it.inRange ? 34 : 20 + fresh * 4;
      ctx.globalAlpha = out ? 0.4 : 0.7 + fresh * 0.3;
      drawEntity(ctx, look(it.appearance), x, y, size, t, { glow: it.inRange || fresh > 0.85, phase: it.id * 0.37 });
      ctx.globalAlpha = 1;
      if (!out && size >= 20) drawBadges(ctx, x, y, size, badgesFor(it));
      if (!out) this.hits.push({ x, y, r: Math.max(size * 0.8, 22), item: it });
    }

    // You
    if (app.compass.heading != null) {
      const a = (app.compass.heading - rot - 90) * D2R;
      const cone = ctx.createRadialGradient(cx, cy, 4, cx, cy, 70);
      cone.addColorStop(0, 'rgba(57,225,255,0.45)');
      cone.addColorStop(1, 'rgba(57,225,255,0)');
      ctx.fillStyle = cone;
      ctx.beginPath(); ctx.moveTo(cx, cy); ctx.arc(cx, cy, 70, a - 0.45, a + 0.45); ctx.closePath(); ctx.fill();
    }
    const pulse = 1 + Math.sin(t * 4) * 0.12;
    ctx.fillStyle = 'rgba(57,225,255,0.25)';
    ctx.beginPath(); ctx.arc(cx, cy, 11 * pulse, 0, Math.PI * 2); ctx.fill();
    ctx.fillStyle = '#39e1ff';
    ctx.strokeStyle = '#fff';
    ctx.lineWidth = 2.5;
    ctx.beginPath(); ctx.arc(cx, cy, 6.5, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
  }

  _tap(e) {
    const r = this.c.getBoundingClientRect();
    const x = e.clientX - r.left, y = e.clientY - r.top;
    let best = null, bestD = Infinity;
    for (const h of this.hits) {
      const d = Math.hypot(h.x - x, h.y - y);
      if (d < h.r && d < bestD) { best = h; bestD = d; }
    }
    if (best) return this.app.onItemTap(best.item);

    // In simulator mode, tapping empty radar walks you there.
    if (this.app.geo.sim && this.app.pos) {
      const { cx, cy, R } = this.geometry();
      const dx = x - cx, dy = y - cy, dPx = Math.hypot(dx, dy);
      if (dPx > R) return;
      const brg = (Math.atan2(dx, -dy) * R2D + this.rotation + 360) % 360;
      this.app.geo.simWalkTo(destination(this.app.pos, (dPx / R) * this.app.range, brg));
    }
  }
}
