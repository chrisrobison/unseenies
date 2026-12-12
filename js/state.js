// Shared client state + a tiny event bus, imported by every view module.

export const app = {
  api: null, geo: null, compass: null,
  cfg: null,               // public config from `hello`
  player: null,            // {points, xp, level, activeContracts, ...}
  items: [],               // nearby world entities (with dist/brg/inRange computed client-side)
  carrying: [],            // held entities with contracts (from `inventory`)
  legacy: null,            // {freePlacementsLeft, placementCost}
  pos: null,               // smoothed GPS {lat, lng, acc, rawAcc, t}
  view: 'radar',
  range: 150,
  headingUp: true,
  sim: false,
  seenRevs: new Map(),     // id → revision we already acted on (stale-response suppression)
  clockSkew: 0,
};

const bus = new EventTarget();
export const on = (name, fn) => bus.addEventListener(name, e => fn(e.detail));
export const emit = (name, detail) => bus.dispatchEvent(new CustomEvent(name, { detail }));

/** An appearance config by key, or (given an entity) that appearance recoloured by the entity's genes. */
export function look(x) {
  if (x && typeof x === 'object') {
    const base = look(x.appearance), g = x.genome;
    return g ? { ...base, color: g.color || base.color, accent: g.accent || base.accent, pattern: g.pattern, accessory: g.accessory } : base;
  }
  return app.cfg?.appearances?.[x] || { art: 'brilliant', color: '#ffffff', label: x };
}
export const now = () => Date.now() / 1000 + app.clockSkew;   // server-aligned seconds

/** Current position as API fields (smoothed + raw accuracy + fix age, so the server can judge). */
export function fixBody() {
  const p = app.pos;
  if (!p) return null;
  return { lat: p.lat, lng: p.lng, acc: Math.round(p.acc), rawAcc: Math.round(p.rawAcc ?? p.acc), fixAgeMs: Math.max(0, Math.round(Date.now() - (p.t || Date.now()))) };
}
