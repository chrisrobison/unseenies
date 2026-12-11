// Geo math, GPS tracking with smoothing, and compass/tilt from device sensors.

const R = 6371008.8;               // mean Earth radius (m)
export const D2R = Math.PI / 180;
export const R2D = 180 / Math.PI;
export const clamp = (v, lo, hi) => Math.max(lo, Math.min(hi, v));

/** Great-circle distance in metres between {lat,lng} points. */
export function distance(a, b) {
  const dLat = (b.lat - a.lat) * D2R;
  const dLng = (b.lng - a.lng) * D2R;
  const s = Math.sin(dLat / 2) ** 2 + Math.cos(a.lat * D2R) * Math.cos(b.lat * D2R) * Math.sin(dLng / 2) ** 2;
  return 2 * R * Math.asin(Math.min(1, Math.sqrt(s)));
}

/** Initial bearing from a to b, degrees clockwise from true north. */
export function bearing(a, b) {
  const p1 = a.lat * D2R, p2 = b.lat * D2R, dl = (b.lng - a.lng) * D2R;
  const y = Math.sin(dl) * Math.cos(p2);
  const x = Math.cos(p1) * Math.sin(p2) - Math.sin(p1) * Math.cos(p2) * Math.cos(dl);
  return (Math.atan2(y, x) * R2D + 360) % 360;
}

/** Point reached by travelling `dist` metres from p on bearing `brg`. */
export function destination(p, dist, brg) {
  const d = dist / R, t = brg * D2R, p1 = p.lat * D2R, l1 = p.lng * D2R;
  const p2 = Math.asin(Math.sin(p1) * Math.cos(d) + Math.cos(p1) * Math.sin(d) * Math.cos(t));
  const l2 = l1 + Math.atan2(Math.sin(t) * Math.sin(d) * Math.cos(p1), Math.cos(d) - Math.sin(p1) * Math.sin(p2));
  return { lat: p2 * R2D, lng: ((l2 * R2D + 540) % 360) - 180 };
}

/** Signed smallest difference a − b in degrees, in (−180, 180]. */
export const angleDiff = (a, b) => ((a - b + 540) % 360) - 180;

/** Must match pickup_radius() in api/lib/router.php. */
export function pickupRadius(cfg, playerAcc, itemAcc) {
  const L = cfg.limits;
  const r = L.pickupBaseM + 0.5 * (Math.min(playerAcc, 40) + Math.min(itemAcc ?? 10, 40));
  return clamp(r, L.pickupBaseM, L.pickupMaxM);
}

export const compassLabel = deg => ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'][Math.round(((deg % 360) + 360) % 360 / 45) % 8];

export function fmtDist(m) {
  if (m < 1000) return `${Math.round(m)} m`;
  return `${(m / 1000).toFixed(m < 10000 ? 1 : 0)} km`;
}

// ---------------------------------------------------------------------------
// GPS: watchPosition + a small Kalman filter (per Stochastically's
// KalmanLatLong) so the dot doesn't jitter while you stand still.
// Emits 'fix' {lat,lng,acc,rawAcc,t} and 'error' {message,code}.
// Also has a simulator for desktop testing (?sim in the URL).
// ---------------------------------------------------------------------------
export class GeoTracker extends EventTarget {
  constructor() {
    super();
    this.pos = null;
    this.variance = -1;
    this.watchId = null;
    this.sim = null;
    this.Q = 4; // process noise, m/s — roughly brisk walking pace
  }

  start() {
    if (!('geolocation' in navigator)) return this._fail('This browser has no location access.', 2);
    this.watchId = navigator.geolocation.watchPosition(
      p => this._measure(p.coords.latitude, p.coords.longitude, p.coords.accuracy || 50, p.timestamp || Date.now()),
      e => this._fail(e.code === 1 ? 'Location permission denied. Enable it in your browser settings.' : 'Still looking for a GPS signal… Try stepping outside.', e.code),
      { enableHighAccuracy: true, maximumAge: 1000, timeout: 30000 },
    );
  }

  stop() {
    if (this.watchId != null) navigator.geolocation.clearWatch(this.watchId);
    this.watchId = null;
    if (this.sim) clearInterval(this.sim.timer);
    this.sim = null;
  }

  _fail(message, code = 0) {
    this.dispatchEvent(new CustomEvent('error', { detail: { message, code } }));
  }

  _measure(lat, lng, acc, t) {
    acc = Math.max(acc, 1);
    if (this.variance < 0 || !this.pos) {
      this.pos = { lat, lng };
      this.variance = acc * acc;
    } else {
      const dt = Math.max(0, (t - this.pos.t) / 1000);
      this.variance += dt * this.Q * this.Q;
      const k = this.variance / (this.variance + acc * acc);
      this.pos = { lat: this.pos.lat + k * (lat - this.pos.lat), lng: this.pos.lng + k * (lng - this.pos.lng) };
      this.variance *= 1 - k;
    }
    this.pos.acc = Math.max(3, Math.sqrt(this.variance));
    this.pos.rawAcc = acc;
    this.pos.t = t;
    this.dispatchEvent(new CustomEvent('fix', { detail: this.pos }));
  }

  // --- simulator ----------------------------------------------------------
  startSim(lat, lng) {
    this.stop();
    this.sim = { lat, lng, target: null, speed: 25, timer: 0, lastEmit: 0 };
    this.sim.timer = setInterval(() => this._simTick(), 100);
    this._simEmit();
  }

  _simTick() {
    const s = this.sim;
    if (!s) return;
    if (s.target) {
      const d = distance(s, s.target);
      const step = s.speed * 0.1;
      if (d <= step) { s.lat = s.target.lat; s.lng = s.target.lng; s.target = null; }
      else { const p = destination(s, step, bearing(s, s.target)); s.lat = p.lat; s.lng = p.lng; }
      this._simEmit();
    } else if (Date.now() - s.lastEmit > 1000) {
      this._simEmit();
    }
  }

  _simEmit() {
    const s = this.sim;
    s.lastEmit = Date.now();
    this.pos = { lat: s.lat, lng: s.lng, acc: 5, rawAcc: 5, t: s.lastEmit };
    this.dispatchEvent(new CustomEvent('fix', { detail: this.pos }));
  }

  simWalkTo(p) { if (this.sim) this.sim.target = { lat: p.lat, lng: p.lng }; }

  /** Jump straight to a place (the simulator's "fly to"). The server is told separately. */
  simJump(p) {
    if (!this.sim) return;
    Object.assign(this.sim, { lat: p.lat, lng: p.lng, target: null });
    this._simEmit();
  }

  setSimSpeed(mps) { if (this.sim) this.sim.speed = mps; }

  simStep(dist, brg) {
    if (!this.sim) return;
    const p = destination(this.sim, dist, brg);
    Object.assign(this.sim, p, { target: null });
    this._simEmit();
  }
}

// ---------------------------------------------------------------------------
// Compass + tilt. `heading` = degrees from north the camera is pointing,
// `pitch` = degrees above the horizon (0 = phone upright, −90 = flat).
// ---------------------------------------------------------------------------

// Heading of the rear camera (W3C DeviceOrientation spec example) blended with
// the heading of the top edge of the phone, which is more stable when flat.
function sensorHeading(alpha, beta, gamma) {
  const a = alpha * D2R, b = beta * D2R, g = gamma * D2R;
  const sA = Math.sin(a), cA = Math.cos(a), sB = Math.sin(b), cB = Math.cos(b), sG = Math.sin(g), cG = Math.cos(g);
  const camX = -cA * sG - sA * sB * cG, camY = -sA * sG + cA * sB * cG;   // rear camera vector (east, north)
  const topX = -sA * cB, topY = cA * cB;                                    // top edge vector
  const w = clamp((Math.abs(beta) - 20) / 30, 0, 1);                       // flat → top edge, upright → camera
  const x = topX * (1 - w) + camX * w, y = topY * (1 - w) + camY * w;
  return (Math.atan2(x, y) * R2D + 360) % 360;
}

export class Compass extends EventTarget {
  constructor() {
    super();
    this.heading = null;
    this.pitch = 0;
    this.absolute = false;   // true when heading is referenced to north
    this.manual = false;     // true when driven by drag/keyboard (desktop / sim)
    this._sx = 0;
    this._cx = 1;
    this._gotAbs = false;
    this._started = false;
  }

  static get needsPermission() {
    return typeof DeviceOrientationEvent !== 'undefined' && typeof DeviceOrientationEvent.requestPermission === 'function';
  }

  /** iOS 13+: must be called from inside a tap handler. */
  requestPermission() {
    if (!Compass.needsPermission) return Promise.resolve(true);
    return DeviceOrientationEvent.requestPermission().then(r => r === 'granted').catch(() => false);
  }

  start() {
    if (this._started) return;
    this._started = true;
    window.addEventListener('deviceorientationabsolute', e => { this._gotAbs = true; this._handle(e, true); });
    window.addEventListener('deviceorientation', e => { if (!this._gotAbs) this._handle(e, false); });
  }

  _handle(e, isAbsEvent) {
    if (e.beta != null && !this.manual) {
      const p = clamp(e.beta - 90, -90, 90);
      this.pitch += (p - this.pitch) * 0.2;
    }
    if (this.manual) return;

    let h = null, abs = false;
    if (typeof e.webkitCompassHeading === 'number' && !Number.isNaN(e.webkitCompassHeading)) {
      h = e.webkitCompassHeading; abs = true;               // iOS
    } else if (e.alpha != null) {
      h = sensorHeading(e.alpha, e.beta || 0, e.gamma || 0);
      abs = isAbsEvent || e.absolute === true;               // Android: deviceorientationabsolute
    }
    if (h == null) return;
    this.absolute = abs;

    const r = h * D2R;
    if (this.heading == null) { this._sx = Math.sin(r); this._cx = Math.cos(r); }
    const k = 0.18;  // low-pass on the unit circle, so 359°→1° doesn't spin the long way round
    this._sx += (Math.sin(r) - this._sx) * k;
    this._cx += (Math.cos(r) - this._cx) * k;
    this.heading = (Math.atan2(this._sx, this._cx) * R2D + 360) % 360;
  }

  setManual(deg, pitch = this.pitch) {
    this.manual = true;
    this.heading = ((deg % 360) + 360) % 360;
    this.pitch = clamp(pitch, -80, 80);
    this._sx = Math.sin(this.heading * D2R);
    this._cx = Math.cos(this.heading * D2R);
  }

  nudge(dHeading, dPitch = 0) {
    this.setManual((this.heading ?? 0) + dHeading, this.pitch + dPitch);
  }

  /** A heading worth saving with a drop (north-referenced), or null. */
  get trueHeading() {
    return this.heading != null && (this.absolute || this.manual) ? Math.round(this.heading) : null;
  }
}
