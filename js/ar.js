// Camera view: live rear-camera video with items drawn on top, positioned by
// GPS bearing + compass heading + phone tilt (location-based AR — no SLAM).
//
// GPS is only good to a few metres, so the bearing to an item 5 m away is
// noise. Once an item is within pickup range we stop using its GPS bearing and
// anchor it to the compass direction the dropper's camera was facing when they
// dropped it — so it always appears in the same direction, a few steps ahead.

import { drawEntity, drawBadges, badgesFor } from './art/index.js';
import { look } from './state.js';
import { angleDiff, compassLabel, fmtDist, clamp, D2R, R2D } from './geo.js';

const CAM_HEIGHT = 1.5;          // m — phone held at chest/eye height
const ITEM_HEIGHT = 1.15;        // m — items float about waist/chest height, easy to spot
const ITEM_SIZE = 0.55;          // m — apparent size of an item (characters read better a bit larger)
const NEAR_DIST = 3.2;           // m — virtual distance for items in pickup range
const LONG_SIDE_FOV = 64;        // deg — typical phone main camera, long side
const MAX_AR_DIST = 800;         // m — don't clutter the view with far items

const hashBearing = id => (id * 137.508) % 360;   // golden angle: stable, well spread

export class ARView {
  constructor(video, canvas, app) {
    this.video = video;
    this.c = canvas;
    this.ctx = canvas.getContext('2d');
    this.app = app;
    this.stream = null;
    this.active = false;
    this.camError = null;
    this.hits = [];
    this.w = 0; this.h = 0; this.dpr = 1;
    this.topInset = 60;
    this._bindPointer();
    new ResizeObserver(() => this.resize()).observe(canvas);
  }

  resize() {
    const r = this.c.getBoundingClientRect();
    if (!r.width) return;
    this.dpr = Math.min(window.devicePixelRatio || 1, 2);
    this.w = r.width; this.h = r.height;
    this.c.width = Math.round(r.width * this.dpr);
    this.c.height = Math.round(r.height * this.dpr);
    const hud = document.querySelector('.hud');
    if (hud) this.topInset = hud.getBoundingClientRect().bottom + 4;
  }

  async start() {
    this.active = true;
    if (this.stream) return true;
    if (!navigator.mediaDevices?.getUserMedia) {
      this.camError = window.isSecureContext ? 'No camera access in this browser' : 'Camera needs HTTPS';
      return false;
    }
    try {
      const stream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
        audio: false,
      });
      if (!this.active) { stream.getTracks().forEach(t => t.stop()); return false; }   // left the view meanwhile
      this.stream = stream;
      this.video.srcObject = stream;
      await this.video.play().catch(() => {});
      this.camError = null;
      return true;
    } catch (e) {
      this.camError = e?.name === 'NotAllowedError' ? 'Camera permission denied' : 'Camera unavailable';
      return false;
    }
  }

  stop() {
    this.active = false;
    this.stream?.getTracks().forEach(t => t.stop());
    this.stream = null;
    this.video.srcObject = null;
  }

  /** Focal length in CSS px, accounting for object-fit: cover cropping. */
  focal() {
    const v = this.video;
    const halfFov = Math.tan((LONG_SIDE_FOV / 2) * D2R);
    if (this.stream && v.videoWidth) {
      const fVideo = Math.max(v.videoWidth, v.videoHeight) / 2 / halfFov;
      return fVideo * Math.max(this.w / v.videoWidth, this.h / v.videoHeight);
    }
    return Math.max(this.w, this.h) / 2 / halfFov;
  }

  /** Pinhole projection of a direction (bearing, elevation) for the current heading/pitch. */
  project(brg, elev, heading, pitch, f) {
    const rel = angleDiff(brg, heading) * D2R, e = elev * D2R, p = pitch * D2R;
    const right = Math.cos(e) * Math.sin(rel);
    const fwd0 = Math.cos(e) * Math.cos(rel);
    const up0 = Math.sin(e);
    const fwd = fwd0 * Math.cos(p) + up0 * Math.sin(p);
    const up = -fwd0 * Math.sin(p) + up0 * Math.cos(p);
    if (fwd < 0.08) return null;  // behind the camera
    return [this.w / 2 + (f * right) / fwd, this.h / 2 - (f * up) / fwd, fwd];
  }

  draw(t) {
    const { ctx, app } = this;
    if (!this.w) { this.resize(); if (!this.w) return; }
    ctx.setTransform(this.dpr, 0, 0, this.dpr, 0, 0);
    ctx.clearRect(0, 0, this.w, this.h);

    const heading = app.compass.heading ?? 0;
    const pitch = app.compass.pitch;
    const f = this.focal();
    if (!this.stream) this._virtualBackdrop(heading, pitch, f);

    this.hits = [];
    const now = performance.now();
    const drawList = [];

    for (const it of app.items) {
      if (it.dist == null || it.dist > MAX_AR_DIST) continue;
      const targetB = it.inRange ? (it.heading ?? hashBearing(it.id)) : it.brg;
      const targetD = it.inRange ? NEAR_DIST : Math.max(it.dist, NEAR_DIST);
      // glide rather than jump when an item switches between far/near anchoring
      it._arB = it._arB == null ? targetB : (it._arB + angleDiff(targetB, it._arB) * 0.08 + 360) % 360;
      it._arD = it._arD == null ? targetD : it._arD + (targetD - it._arD) * 0.08;
      drawList.push(it);
    }
    drawList.sort((a, b) => b._arD - a._arD);

    for (const it of drawList) {
      const elev = Math.atan2(ITEM_HEIGHT - CAM_HEIGHT, it._arD) * R2D;
      const pt = this.project(it._arB, elev, heading, pitch, f);
      if (!pt) continue;
      let [x, y] = pt;
      const size = clamp((f * ITEM_SIZE) / it._arD, 26, Math.min(this.w, this.h) * 0.42);
      if (x < -size || x > this.w + size || y < -size || y > this.h + size) continue;

      // ground shadow for close items
      if (it._arD < 25) {
        const gpt = this.project(it._arB, Math.atan2(-CAM_HEIGHT, it._arD) * R2D, heading, pitch, f);
        if (gpt) {
          ctx.fillStyle = 'rgba(0,0,0,0.28)';
          ctx.beginPath(); ctx.ellipse(gpt[0], gpt[1], size * 0.42, size * 0.1, 0, 0, Math.PI * 2); ctx.fill();
        }
      }

      y += Math.sin(t * 2 + it.id) * size * 0.06;   // bob
      if (it._dropT) {                                // just dropped: fall in from above
        const p = Math.min(1, (now - it._dropT) / 800);
        y = -size + (y + size) * easeOutBounce(p);
        if (p >= 1) it._dropT = 0;
      }

      drawEntity(ctx, look(it.appearance), x, y, size, t, { glow: it.inRange, phase: it.id * 0.37 });
      if (size >= 28) drawBadges(ctx, x, y, size, badgesFor(it));
      this._label(it, x, y + size * 0.62 + 6, size);
      this.hits.push({ x, y, r: Math.max(size * (it.inRange ? 0.8 : 0.6), 26), item: it });
    }

    this._compassTape(heading, f, drawList);
    this._guide(heading, pitch, f);
    this._reticle();
  }

  _label(it, x, y, size) {
    const { ctx } = this;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';
    ctx.shadowColor = 'rgba(0,0,0,0.8)';
    ctx.shadowBlur = 4;
    if (it.inRange) {
      ctx.font = '800 13px system-ui, sans-serif';
      ctx.fillStyle = '#ffe27a';
      ctx.fillText(it.challenge ? 'TAP · SOLVE TO COLLECT' : 'TAP TO COLLECT', x, y);
      ctx.font = '700 12px system-ui, sans-serif';
      ctx.fillStyle = '#fff';
      ctx.fillText(it.name, x, y + 16);
    } else if (size > 20 || it.dist < 150) {
      ctx.font = '700 12px system-ui, sans-serif';
      ctx.fillStyle = '#fff';
      ctx.fillText(`${it.name} · ${fmtDist(it.dist)}`, x, y);
    }
    ctx.shadowBlur = 0;
    ctx.textBaseline = 'alphabetic';
  }

  _virtualBackdrop(heading, pitch, f) {
    const { ctx, w, h } = this;
    const horizon = clamp(h / 2 + Math.tan(pitch * D2R) * f, -h, h * 2);
    const sky = ctx.createLinearGradient(0, horizon - h, 0, horizon);
    sky.addColorStop(0, '#060b1d');
    sky.addColorStop(1, '#1b3a63');
    ctx.fillStyle = sky;
    ctx.fillRect(0, 0, w, clamp(horizon, 0, h));
    const ground = ctx.createLinearGradient(0, horizon, 0, horizon + h);
    ground.addColorStop(0, '#0f3a33');
    ground.addColorStop(1, '#03100d');
    ctx.fillStyle = ground;
    ctx.fillRect(0, clamp(horizon, 0, h), w, h);

    // perspective grid on the ground
    ctx.strokeStyle = 'rgba(80,255,200,0.14)';
    ctx.lineWidth = 1;
    for (const d of [2, 3, 5, 8, 13, 21, 34]) {
      const pt = this.project(heading, Math.atan2(-CAM_HEIGHT, d) * R2D, heading, pitch, f);
      if (!pt) continue;
      ctx.beginPath(); ctx.moveTo(0, pt[1]); ctx.lineTo(w, pt[1]); ctx.stroke();
    }
    for (let b = -180; b < 180; b += 15) {
      const a = this.project(heading + b, Math.atan2(-CAM_HEIGHT, 2) * R2D, heading, pitch, f);
      const z = this.project(heading + b, -0.2, heading, pitch, f);
      if (!a || !z) continue;
      ctx.beginPath(); ctx.moveTo(a[0], a[1]); ctx.lineTo(z[0], z[1]); ctx.stroke();
    }
    ctx.strokeStyle = 'rgba(120,255,220,0.35)';
    ctx.beginPath(); ctx.moveTo(0, horizon); ctx.lineTo(w, horizon); ctx.stroke();
  }

  _compassTape(heading, f, items) {
    const { ctx, w } = this;
    const y = this.topInset, hgt = 30, span = 120, ppd = w / span;
    ctx.fillStyle = 'rgba(5,10,20,0.45)';
    ctx.fillRect(0, y, w, hgt);
    ctx.strokeStyle = 'rgba(255,255,255,0.55)';
    ctx.fillStyle = 'rgba(255,255,255,0.85)';
    ctx.textAlign = 'center';
    ctx.lineWidth = 1;
    const start = Math.floor((heading - span / 2) / 5) * 5;
    for (let d = start; d <= heading + span / 2; d += 5) {
      const x = w / 2 + angleDiff(d, heading) * ppd;
      const deg = ((d % 360) + 360) % 360;
      const major = deg % 45 === 0;
      ctx.beginPath(); ctx.moveTo(x, y + hgt); ctx.lineTo(x, y + hgt - (major ? 10 : deg % 15 === 0 ? 6 : 3)); ctx.stroke();
      if (major) {
        ctx.font = '800 11px system-ui, sans-serif';
        ctx.fillStyle = deg === 0 ? '#ff5d73' : 'rgba(255,255,255,0.9)';
        ctx.fillText(compassLabel(deg), x, y + 13);
      }
    }
    for (const it of items) {
      const rel = angleDiff(it._arB, heading);
      if (Math.abs(rel) > span / 2) continue;
      const x = w / 2 + rel * ppd;
      ctx.fillStyle = look(it.appearance).accent || look(it.appearance).color || '#fff';
      ctx.beginPath(); ctx.moveTo(x, y + hgt - 2); ctx.lineTo(x - 4, y + hgt - 9); ctx.lineTo(x + 4, y + hgt - 9); ctx.closePath(); ctx.fill();
    }
    ctx.fillStyle = '#39e1ff';
    ctx.beginPath(); ctx.moveTo(w / 2, y + hgt + 6); ctx.lineTo(w / 2 - 6, y + hgt + 13); ctx.lineTo(w / 2 + 6, y + hgt + 13); ctx.closePath(); ctx.fill();
  }

  /** Edge arrow toward the best target (an in-range item, else the nearest) when it's off-screen. */
  _guide(heading, pitch, f) {
    const app = this.app;
    const target = app.items.find(i => i.inRange) || app.items[0];
    if (!target || target._arB == null) return;
    const elev = Math.atan2(ITEM_HEIGHT - CAM_HEIGHT, target._arD) * R2D;
    const pt = this.project(target._arB, elev, heading, pitch, f);
    if (pt && pt[0] > 30 && pt[0] < this.w - 30 && pt[1] > this.topInset && pt[1] < this.h - 80) return;

    const rel = angleDiff(target._arB, heading);
    const right = rel > 0;
    const { ctx } = this;
    const x = right ? this.w - 34 : 34, y = this.h * 0.5;
    const pulse = 1 + Math.sin(performance.now() / 180) * 0.08;
    ctx.save();
    ctx.translate(x, y);
    ctx.scale(pulse, pulse);
    ctx.fillStyle = target.inRange ? 'rgba(255,201,60,0.95)' : 'rgba(57,225,255,0.9)';
    ctx.beginPath();
    const d = right ? 1 : -1;
    ctx.moveTo(14 * d, 0); ctx.lineTo(-8 * d, -16); ctx.lineTo(-3 * d, 0); ctx.lineTo(-8 * d, 16); ctx.closePath();
    ctx.fill();
    ctx.restore();
    ctx.textAlign = right ? 'right' : 'left';
    ctx.font = '700 12px system-ui, sans-serif';
    ctx.fillStyle = '#fff';
    ctx.shadowColor = 'rgba(0,0,0,0.8)'; ctx.shadowBlur = 4;
    const name = target.name;
    ctx.fillText(target.inRange ? `${name} — right here!` : `${name} ${fmtDist(target.dist)}`, right ? this.w - 54 : 54, y + 4);
    ctx.shadowBlur = 0;
  }

  _reticle() {
    const { ctx } = this;
    const cx = this.w / 2, cy = this.h / 2;
    ctx.strokeStyle = 'rgba(255,255,255,0.35)';
    ctx.lineWidth = 1.5;
    ctx.beginPath(); ctx.arc(cx, cy, 16, 0, Math.PI * 2); ctx.stroke();
    ctx.beginPath(); ctx.moveTo(cx - 24, cy); ctx.lineTo(cx - 10, cy); ctx.moveTo(cx + 10, cy); ctx.lineTo(cx + 24, cy); ctx.stroke();
  }

  _bindPointer() {
    let drag = null;
    this.c.addEventListener('pointerdown', e => {
      drag = { x: e.clientX, y: e.clientY, moved: 0 };
      this.c.setPointerCapture(e.pointerId);
    });
    this.c.addEventListener('pointermove', e => {
      if (!drag) return;
      const dx = e.clientX - drag.x, dy = e.clientY - drag.y;
      drag.moved += Math.abs(dx) + Math.abs(dy);
      drag.x = e.clientX; drag.y = e.clientY;
      // Drag to look around when there's no real compass (desktop / simulator).
      if (!this.app.compass.absolute && drag.moved > 6) {
        const degPerPx = (2 * Math.atan(this.w / 2 / this.focal()) * R2D) / this.w;
        this.app.compass.nudge(-dx * degPerPx, dy * degPerPx);
      }
    });
    this.c.addEventListener('pointerup', e => {
      if (drag && drag.moved < 10) this._tap(e);
      drag = null;
    });
    this.c.addEventListener('pointercancel', () => { drag = null; });
  }

  _tap(e) {
    const r = this.c.getBoundingClientRect();
    const x = e.clientX - r.left, y = e.clientY - r.top;
    let best = null, bestD = Infinity;
    for (const h of this.hits) {
      const d = Math.hypot(h.x - x, h.y - y);
      if (d < h.r && d < bestD) { best = h; bestD = d; }
    }
    // Always open the discovery sheet first: custody terms are shown before anyone accepts them.
    if (best) this.app.onItemTap(best.item);
  }
}

function easeOutBounce(x) {
  const n = 7.5625, d = 2.75;
  if (x < 1 / d) return n * x * x;
  if (x < 2 / d) return n * (x -= 1.5 / d) * x + 0.75;
  if (x < 2.5 / d) return n * (x -= 2.25 / d) * x + 0.9375;
  return n * (x -= 2.625 / d) * x + 0.984375;
}
