// Entity passport: identity, mission, journey map, resting places, timeline, guardians.
// Used both in-app (sheet) and on the public passport.html page.
import { h, icon, fmtDist, fmtDuration, timeAgo, progressBar, chip, categoryLabel, toast } from '../ui.js';
import { look, app } from '../state.js';
import { drawEntity } from '../art/index.js';

export function passportUrl(code, sim = false) {
  const u = new URL('passport.html', location.href);
  u.search = `?e=${code}${sim ? '&sim' : ''}`;
  return u.toString();
}

/** An animated canvas of an entity (stops itself when removed from the DOM). */
export function liveArt(what, px = 110, opts = {}) {
  const c = h('canvas.live-art', { width: px * 2, height: px * 2, style: { width: `${px}px`, height: `${px}px` } });
  const ctx = c.getContext('2d');
  ctx.scale(2, 2);
  const frame = ts => {
    if (!c.isConnected && ts > 2000) return;
    ctx.clearRect(0, 0, px, px);
    drawEntity(ctx, look(what), px / 2, px / 2, px * 0.62, ts / 1000, { glow: true, ...opts });
    requestAnimationFrame(frame);
  };
  requestAnimationFrame(frame);
  return c;
}

const PATTERN_TEXT = { plain: null, spots: 'spotted', stripes: 'striped', freckles: 'freckled' };
const ACCESSORY_TEXT = { none: null, scarf: 'wears a scarf', hat: 'wears a hat', bow: 'wears a bow', goggles: 'wears goggles' };
const GENE_NAME = { species: 'its shape', color: 'its colour', accent: 'its accent colour', pattern: 'its pattern', accessory: 'its style',
                    temperament: 'its temperament', glintKind: 'the Glints it leaves', glintSize: 'how much it leaves', hardiness: 'how hardy it is' };

/** What an Unseenie is like: temperament, the Glints it leaves, and anything unusual about its genes. */
export function traitsSection(g) {
  const lab = g.labels || {};
  const t = [lab.temperament, lab.temperament2].filter(Boolean).join(' & ');
  const dots = n => '●'.repeat(Math.round(n)) + '○'.repeat(Math.max(0, 5 - Math.round(n)));
  const looks = [PATTERN_TEXT[g.pattern], ACCESSORY_TEXT[g.accessory]].filter(Boolean).join(', ');
  const carries = (g.carries || []).map(c => { const [k, v] = c.split(':'); return k === 'glint' ? `${app.cfg?.genetics?.glintKinds?.[v] || v} Glints` : `a ${app.cfg?.genetics?.temperaments?.[v] || v} streak`; });
  return h('section.traits', null, h('h3', null, 'Personality & genes'),
    h('div.row.wrap.tight', null, chip(t || 'Unknown temperament'), chip(`Leaves ${lab.glintKind || g.glintKind} Glints`, 'gold'), looks ? chip(looks) : null,
      ...(g.mutations || []).map(m => chip(`✨ mutation: ${GENE_NAME[m] || m}`, 'ok'))),
    h('dl.kv', null,
      h('dt', null, 'Glint yield'), h('dd', null, dots(g.glintSize)),
      h('dt', null, 'Hardiness'), h('dd', null, dots(g.hardiness)),
      carries.length ? h('dt', null, 'Might pass on') : null, carries.length ? h('dd', null, carries.join(', ')) : null));
}

/** Parents, children and generation. */
export function familySection(l, opts = {}) {
  const open = r => opts.onOpen ? opts.onOpen(r) : (location.href = passportUrl(r.code, opts.sim));
  const person = r => h('li', null, h('button.linkish', { onclick: () => open(r) }, icon(r, 36), h('div', null, h('b', null, r.name), h('small', null, r.genome?.labels?.temperament || ''))));
  if (l.founder && !l.children.length) return h('section', null, h('h3', null, 'Family'), h('p.sub', null, 'A founder: one of the originals, rooted in one place until someone carried it. No parents, no children yet.'));
  return h('section', null, h('h3', null, `Family · generation ${l.generation}`),
    l.parents.length ? h('div', null, h('small.sub', null, 'Parents'), h('ul.following', null, l.parents.map(person))) : h('p.sub', null, 'A founder, one of the originals.'),
    l.children.length ? h('div', null, h('small.sub', null, 'Children'), h('ul.following', null, l.children.map(person))) : null);
}

export function objectivesList(objectives) {
  if (!objectives?.length) return null;
  return h('ul.objectives', null, objectives.map(o => h(`li${o.status === 'completed' ? '.done' : ''}`, null,
    h('div.obj-head', null, h('b', null, o.title), o.status === 'completed' ? chip('✓ done', 'ok') : chip(`${o.percent}%`)),
    h('span.sub', null, o.summary),
    progressBar(o.percent, o.status === 'completed' ? 'ok' : ''))));
}

export function challengeSummary(c) {
  if (!c) return null;
  const body = c.type === 'location' ? `📍 ${c.clue}` : c.prompt;
  return h('div.challenge-box', null, h('div.cb-head', null, chip(`🔒 ${c.label}`, 'warn'), c.solves ? h('small.sub', null, `${c.solves} solved · ${c.attempts} attempts`) : null), h('p', null, body));
}

/** Simple procedural journey sketch: resting places joined in order (no map tiles). */
function journeyMap(points) {
  if (!points || points.length < 2) return null;
  const W = 340, H = 150, pad = 18;
  const c = h('canvas.journey-map', { width: W * 2, height: H * 2 });
  const ctx = c.getContext('2d');
  ctx.scale(2, 2);
  const meanLat = points.reduce((s, p) => s + p.lat, 0) / points.length;
  const k = Math.cos(meanLat * Math.PI / 180);
  const xs = points.map(p => p.lng * k), ys = points.map(p => p.lat);
  const minX = Math.min(...xs), maxX = Math.max(...xs), minY = Math.min(...ys), maxY = Math.max(...ys);
  const span = Math.max(maxX - minX, maxY - minY, 1e-5);
  const sc = Math.min((W - pad * 2) / Math.max(maxX - minX, span * 0.3), (H - pad * 2) / Math.max(maxY - minY, span * 0.3));
  const cx = (minX + maxX) / 2, cy = (minY + maxY) / 2;
  const P = i => [W / 2 + (xs[i] - cx) * sc, H / 2 - (ys[i] - cy) * sc];
  ctx.strokeStyle = 'rgba(80,230,255,0.08)';
  for (let x = 0; x < W; x += 24) { ctx.beginPath(); ctx.moveTo(x, 0); ctx.lineTo(x, H); ctx.stroke(); }
  for (let y = 0; y < H; y += 24) { ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(W, y); ctx.stroke(); }
  ctx.setLineDash([5, 5]);
  ctx.strokeStyle = 'rgba(255,201,60,0.85)';
  ctx.lineWidth = 2;
  ctx.beginPath();
  points.forEach((_, i) => { const [x, y] = P(i); i ? ctx.lineTo(x, y) : ctx.moveTo(x, y); });
  ctx.stroke();
  ctx.setLineDash([]);
  points.forEach((_, i) => {
    const [x, y] = P(i);
    const last = i === points.length - 1;
    ctx.fillStyle = i === 0 ? '#3ee08f' : last ? '#ffc93c' : '#39e1ff';
    ctx.beginPath(); ctx.arc(x, y, last ? 6 : 4, 0, Math.PI * 2); ctx.fill();
    ctx.strokeStyle = '#06101c'; ctx.lineWidth = 1.5; ctx.stroke();
  });
  const total = points.reduce((s, p, i) => i ? s + haversine(points[i - 1], p) : 0, 0);
  ctx.fillStyle = 'rgba(200,230,255,0.75)';
  ctx.font = '600 11px system-ui, sans-serif';
  ctx.fillText(`${points.length} stops · ${fmtDist(total)} between resting places`, 8, H - 8);
  return c;
}

function haversine(a, b) {
  const R = 6371008.8, r = Math.PI / 180;
  const s = Math.sin((b.lat - a.lat) * r / 2) ** 2 + Math.cos(a.lat * r) * Math.cos(b.lat * r) * Math.sin((b.lng - a.lng) * r / 2) ** 2;
  return 2 * R * Math.asin(Math.min(1, Math.sqrt(s)));
}

const TIMELINE_ICON = {
  'entity.created': '✨', 'entity.spawned': '🌱', 'entity.collected': '🤝', 'entity.released': '📍', 'entity.surrendered': '↩️',
  'entity.custody_expired': '⏳', 'challenge.completed': '🔓', 'objective.progressed': '➡️', 'objective.milestone_reached': '🏁',
  'objective.completed': '🎯', 'mission.completed': '🏆', 'entity.removed': '🚫',
};

/**
 * @param e     passport from the `entity` action
 * @param opts  { sim, onFollow(entity, follow), onReport(entity) }
 */
export function renderPassport(e, opts = {}) {
  const l = look(e.appearance);
  const status = e.state === 'held'
    ? `Traveling with a guardian${e.heldSince ? ` since ${timeAgo(e.heldSince)}` : ''}`
    : `Resting since ${timeAgo(e.releasedAt || e.createdAt)}`;
  const timeline = (e.journey || []).slice().reverse();
  const actions = h('div.row.wrap', null,
    h('button.btn.small', { onclick: async () => {
      const url = passportUrl(e.code, opts.sim);
      try {
        if (navigator.share) await navigator.share({ title: e.name, text: `Follow ${e.name}'s journey`, url });
        else { await navigator.clipboard.writeText(url); toast('Passport link copied.'); }
      } catch { /* cancelled */ }
    } }, '🔗 Share passport'),
    e.viewer?.canFollow ? h('button.btn.small', { onclick: ev => opts.onFollow?.(e, !e.following, ev.currentTarget) }, e.following ? '★ Following' : '☆ Follow') : null,
    e.viewer && opts.onReport ? h('button.btn.small.ghost', { onclick: () => opts.onReport(e) }, '⚑ Report') : null,
  );

  return h('div.passport', null,
    h('div.pp-head', null,
      liveArt(e, 104),
      h('div', null,
        h('div.pp-kicker', null, 'PASSPORT · #', e.code),
        h('h2', null, e.name),
        h('div.row.wrap.tight', null, chip(categoryLabel(e.category)), chip(l.label), e.missionDone ? chip('🏆 Mission complete', 'ok') : null, e.hidden ? chip('Under review', 'warn') : null),
        h('p.sub', null, e.creator ? `Created by ${e.creator}` : e.system ? 'Found wandering the world' : 'From the early days', ' · ', timeAgo(e.createdAt)),
      )),
    h('div.pp-stats', null,
      h('div', null, h('b', null, e.guardians), h('span', null, 'guardians')),
      h('div', null, h('b', null, e.pickups), h('span', null, 'pickups')),
      h('div', null, h('b', null, fmtDist(e.traveledM)), h('span', null, 'carried')),
      h('div', null, h('b', null, (e.releases || []).length), h('span', null, 'stops'))),
    h('p.status', null, status),
    e.description ? h('blockquote', null, e.description) : null,
    e.category === 'unseenie' && e.genome ? traitsSection(e.genome) : null,
    e.lineage ? familySection(e.lineage, opts) : null,
    e.objectives?.length ? h('section', null, h('h3', null, 'Mission'), objectivesList(e.objectives)) : null,
    e.challenge ? h('section', null, h('h3', null, 'Collection challenge'), challengeSummary(e.challenge)) : null,
    h('section', null, h('h3', null, 'Custody terms'),
      h('p.sub', null, `${e.policy.label}: whoever collects it carries it at least ${fmtDist(e.policy.minDistanceM)} and releases it within ${fmtDuration(e.policy.maxDurationS)}.`)),
    (e.releases || []).length >= 2 ? h('section', null, h('h3', null, 'Journey'), journeyMap(e.releases)) : null,
    (e.releases || []).length ? h('section', null, h('h3', null, 'Resting places'),
      h('ol.places', null, e.releases.slice().reverse().slice(0, 25).map(r => h('li', null,
        h('span', null, new Date(r.at * 1000).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })),
        h('a', { href: `https://www.openstreetmap.org/?mlat=${r.lat}&mlon=${r.lng}#map=16/${r.lat}/${r.lng}`, target: '_blank', rel: 'noopener' }, `${r.lat.toFixed(4)}, ${r.lng.toFixed(4)}`))))) : null,
    timeline.length ? h('section', null, h('h3', null, 'Timeline'),
      h('ul.timeline', null, timeline.map(ev => h('li', null,
        h('i', null, TIMELINE_ICON[ev.type] || '•'),
        h('div', null, h('span', null, ev.text), h('small', null, timeAgo(ev.at)), ev.note ? h('q', null, ev.note) : null))))) : null,
    (e.guardianList || []).length ? h('section', null, h('h3', null, 'Guardians'),
      h('ul.guardians', null, e.guardianList.map(g => h('li', null, h('b', null, g.name), h('span.sub', null, g.legs ? `${g.legs} leg${g.legs > 1 ? 's' : ''} · ${fmtDist(g.distanceM)}` : 'carried it briefly'))))) : null,
    actions,
  );
}
