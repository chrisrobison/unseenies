// Simulator panel (only with ?sim, and only if the server enables it): test players, movement,
// time travel, grants, maintenance and economy inspection — all against the separate sim database.
import { app, emit } from '../state.js';
import { h, openSheet, toast, busy, fmtDuration } from '../ui.js';
import { store } from '../api.js';
import { PRESET_PLACES } from './forms.js';

const PLAYERS_KEY = 'unseenies.sim.players';
export const simPlayers = () => store.json(PLAYERS_KEY, []);

export function rememberSimPlayer(token, name) {
  const list = simPlayers().filter(p => p.token !== token);
  list.unshift({ token, name });
  store.set(PLAYERS_KEY, JSON.stringify(list.slice(0, 8)));
}

const SPEEDS = [['Walk', 1.4], ['Run', 4], ['Bike', 8], ['Fast-forward', 50]];
const LOCAL = [
  { label: 'Washington Square', lat: 37.8008, lng: -122.4103 },
  { label: 'Coit Tower', lat: 37.8024, lng: -122.4058 },
  { label: 'Ferry Building', lat: 37.7955, lng: -122.3937 },
];

export function openSimPanel() {
  const out = h('div.sim-out');
  const action = (label, fn) => { const b = h('button.btn.small', null, label); b.addEventListener('click', busy(b, fn)); return b; };
  const call = async (a, body = {}) => app.api.call(a, body);

  const players = simPlayers();
  openSheet(h('div.sim-panel', null,
    h('h2', null, '🧪 Simulator'),
    h('p.sub', null, 'A separate test world with its own database. Nothing you do here touches the real game, and these tools don\'t exist outside the simulator.'),

    h('h3', null, 'Test players'),
    h('div.stack', null, players.map(p => h('div.row', null,
      h('span.grow', null, p.token === app.api.token ? '▶ ' : '', p.name),
      p.token === app.api.token ? h('small.sub', null, 'current') : action('Switch', async () => { app.api.setToken(p.token); emit('restored', await app.api.hello()); toast(`Now playing as ${p.name}`); openSimPanel(); })))),
    action('+ New test player', async () => { app.api.setToken(null); const r = await app.api.hello(); rememberSimPlayer(app.api.token, r.player.name); emit('restored', r); toast(`Created ${r.player.name}`); openSimPanel(); }),

    h('h3', null, 'Movement'),
    h('p.sub', null, 'Tap the radar to walk there, or use WASD / arrow keys (Shift = bigger steps), Q/E to turn.'),
    h('div.row.wrap', null, SPEEDS.map(([l, v]) => h(`button.btn.small${(app.geo.sim?.speed ?? 25) === v ? '.primary' : ''}`, { onclick: () => { app.geo.setSimSpeed(v); toast(`Walking speed: ${l}`); openSimPanel(); } }, l))),
    h('div.row.wrap', null, [...LOCAL, ...PRESET_PLACES.filter(p => !LOCAL.some(l => p.label.startsWith(l.label)))].map(p =>
      action(`✈ ${p.label.split(',')[0]}`, async () => { await call('sim_teleport'); app.geo.simJump(p); emit('world-changed'); toast(`Flew to ${p.label}`); }))),

    h('h3', null, 'Time'),
    h('div.row.wrap', null, [['+1 hour', 3600], ['+6 hours', 21600], ['+1 day', 86400], ['+3 days', 259200], ['+7 days', 604800]].map(([l, s]) =>
      action(l, async () => { const r = await call('sim_clock', { advanceS: s }); afterClock(r, out); }))),
    action('Reset clock', async () => afterClock(await call('sim_clock', { reset: true }), out)),

    h('h3', null, 'Economy'),
    h('div.row.wrap', null,
      action('+100 points', async () => { await call('sim_grant', { points: 100 }); emit('world-changed'); toast('+100 points'); }),
      action('+500 points', async () => { await call('sim_grant', { points: 500 }); emit('world-changed'); toast('+500 points'); }),
      action('Run maintenance', async () => { const r = await call('sim_maintenance'); toast(`${r.expired} contract(s) expired`); emit('world-changed'); }),
      action('Show stats', async () => { const r = await call('sim_stats'); showStats(r.stats, r.clockOffsetS, out); })),
    out,
  ), { wide: true });
}

function afterClock(r, out) {
  emit('clock', r.clockOffsetS);
  emit('world-changed');
  toast(`Sim clock is ${fmtDuration(r.clockOffsetS)} ahead${r.expired ? ` · ${r.expired} contract(s) expired` : ''}`);
  out.replaceChildren(h('p.sub', null, `Sim time: ${new Date(r.now * 1000).toLocaleString()} (+${fmtDuration(r.clockOffsetS)})`));
}

function showStats(stats, offset, out) {
  const table = (title, obj) => h('div.stat-block', null, h('b', null, title),
    h('dl.kv', null, Object.entries(obj).flatMap(([k, v]) => [h('dt', null, k.replace(/([A-Z])/g, ' $1').toLowerCase()), h('dd', null, typeof v === 'object' ? JSON.stringify(v) : String(v))])));
  out.replaceChildren(h('p.sub', null, `Clock offset: +${fmtDuration(offset)}`),
    ...['entities', 'custody', 'objectives', 'challenges', 'points', 'rediscovery', 'players'].map(k => table(k, stats[k] || {})));
}
