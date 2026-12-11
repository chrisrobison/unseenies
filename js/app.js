// Unseenies 2.0 — main controller: boot, GPS/compass, world sync, HUD, views, render loop.
import { Api, store } from './api.js';
import { GeoTracker, Compass, distance, bearing, pickupRadius, angleDiff } from './geo.js';
import { Radar } from './radar.js';
import { ARView } from './ar.js';
import './art/gems.js';
import './art/companions.js';
import './art/objects.js';
import { drawEntity } from './art/index.js';
import { app, on, emit, look } from './state.js';
import { $, $$, h, toast, fmtDist, compassWord, closeSheet, closeModal, sheetOpen, vibrate, icon, timeAgo, chip } from './ui.js';
import { transportEstimate } from './economy.js';
import { showIntro, introSeen } from './views/intro.js';
import { STRINGS } from './lore.js';
import { openDiscovery, refreshDiscovery } from './views/discover.js';
import { renderCarry, openRelease, requote } from './views/carry.js';
import { renderStudio } from './views/create.js';
import { renderFeed } from './views/feed.js';
import { renderProfile } from './views/profile.js';
import { openSimPanel, rememberSimPlayer } from './views/sim.js';
import { sfx } from './sound.js';

const params = new URLSearchParams(location.search);
const DEFAULT_SIM = { lat: 37.8008, lng: -122.4103 };   // Washington Square, San Francisco

app.sim = params.has('sim');
app.api = new Api(app.sim ? 'sim' : 'live');
app.geo = new GeoTracker();
app.compass = new Compass();
app.range = Number(store.get('unseenies.range')) || 150;
app.headingUp = store.get('unseenies.headingUp') !== '0';
app.onItemTap = item => openDiscovery(item);
app.inRangeIds = new Set();
window.unseenies = app;   // handy for poking at state from the console

const radar = new Radar($('#radar'), app);
const ar = new ARView($('#cam'), $('#ar'), app);
app.views = { radar, ar };

// =============================================================================
// Boot
// =============================================================================

function init() {
  $('#start-btn').addEventListener('click', start);
  if (app.sim) {
    $('#sim-link').hidden = true;
    $('#env-note').hidden = false;
  } else if (!window.isSecureContext) {
    splashMsg('Heads up: camera and GPS only work over HTTPS (or on localhost). Try the simulator link below.', true);
  }
  sfx.muted = store.get('unseenies.sound') === '0';
  wire();
  splashArt();
}

async function start() {
  const btn = $('#start-btn');
  if (btn.disabled) return;
  btn.disabled = true;
  sfx.unlock();
  const motion = app.compass.requestPermission();   // iOS: must be requested inside the tap
  splashMsg('Connecting…');
  let hello;
  try {
    hello = await app.api.hello();
  } catch (e) {
    splashMsg(e.code === 'sim_disabled' ? 'The simulator is turned off on this server. Open the game without ?sim to play for real.' : e.message, true);
    btn.disabled = false;
    return;
  }
  applyHello(hello);
  if (app.sim) rememberSimPlayer(app.api.token, hello.player.name);

  await motion;
  app.compass.start();
  app.geo.addEventListener('fix', e => onFix(e.detail));
  app.geo.addEventListener('error', e => onGeoError(e.detail));
  if (app.sim) startSim(); else app.geo.start();

  $('#splash').hidden = true;
  $('#game').hidden = false;
  $('#sim-btn').hidden = !app.sim;
  $('#sim-badge').hidden = !app.sim;
  stopSplashArt();
  setView('radar');
  refreshInventory();
  requestWakeLock();
  setInterval(() => maybeFetch(), 4000);
  setInterval(() => refreshInventory(), 30000);
  setInterval(tick, 1000);
  requestAnimationFrame(loop);

  const afterStory = () => {
    if (hello.isNew) setTimeout(() => toast("Welcome, Trailmate! Find an Unseenie nearby, carry it somewhere new and pass it on. That's how you earn points to bring your own into the world.", 'info', 7000), 500);
  };
  if (!introSeen()) showIntro({ onDone: afterStory }); else afterStory();
}

function startSim() {
  const [lat, lng] = (params.get('sim') || '').split(',').map(Number);
  const at = Number.isFinite(lat) && Number.isFinite(lng) && (lat || lng) ? { lat, lng } : DEFAULT_SIM;
  app.geo.startSim(at.lat, at.lng);
  app.geo.setSimSpeed(Number(store.get('unseenies.sim.speed')) || 50);
  app.compass.setManual(0, 0);
}

function applyHello(r) {
  app.cfg = r.config;
  app.clockSkew = (r.serverTime || Date.now() / 1000) - Date.now() / 1000;
  setPlayer(r.player);
}

function setPlayer(p) {
  if (!p) return;
  const prev = app.player;
  app.player = p;
  if (prev && p.level > prev.level) { toast(`⭐ Level ${p.level}!`); sfx.release(60); }
  updateHud();
}

async function refreshInventory() {
  if (!app.player) return;
  try {
    const r = await app.api.call('inventory');
    app.carrying = r.entities;
    app.legacy = r.legacy;
    setPlayer(r.player);
    const n = r.entities.filter(e => !e.legacy).length;
    $('#carry-badge').textContent = n || '';
    $('#carry-badge').hidden = !n;
    if (app.view === 'carry') renderCarry();
    updateActionButton(true);
  } catch (e) { if (e.code === 'network') setOnline(false); }
}

// =============================================================================
// Position & world
// =============================================================================

let lastFetch = null, fetching = false;

function onFix(p) {
  const first = !app.pos;
  app.pos = p;
  $('#gps-wait').hidden = true;
  updateGeometry();
  updateHud();
  maybeFetch(first);
}

let geoErrorShown = false;
function onGeoError({ message, code }) {
  if (code === 1) {
    const box = $('#gps-wait');
    box.replaceChildren(h('p', null, message), h('a.btn', { href: '?sim' }, 'Try the simulator instead'));
    box.hidden = false;
  } else if (!geoErrorShown) {
    geoErrorShown = true;
    setTimeout(() => { if (!app.pos) toast(message, 'error', 5000); }, 4000);
  }
}

async function maybeFetch(force = false) {
  if (!app.pos || fetching || document.hidden || !app.player) return;
  const t = Date.now();
  if (!force && lastFetch && distance(app.pos, lastFetch) < 15 && t - lastFetch.t < 10000) return;
  fetching = true;
  try {
    const radius = Math.min(app.cfg.limits.nearbyMaxRadiusM, Math.max(400, app.range * 1.6));
    const r = await app.api.call('nearby', { lat: app.pos.lat, lng: app.pos.lng, acc: Math.round(app.pos.acc), radius });
    app.clockSkew = r.serverTime - Date.now() / 1000;
    mergeItems(r.items);
    if (r.player) setPlayer(r.player);
    lastFetch = { lat: app.pos.lat, lng: app.pos.lng, t };
    setOnline(true);
  } catch (e) {
    if (e.code === 'network') setOnline(false); else console.warn('nearby failed', e);
  } finally { fetching = false; }
}

/** Revisions replace v1's time-based suppression: a stale response can't resurrect what we took. */
function mergeItems(list) {
  const old = new Map(app.items.map(i => [i.id, i]));
  app.items = list
    .filter(n => !(app.seenRevs.has(n.id) && n.rev <= app.seenRevs.get(n.id)))
    .map(n => {
      const o = old.get(n.id);
      if (o) Object.assign(n, { _arB: o._arB, _arD: o._arD, inRange: o.inRange });
      return n;
    });
  updateGeometry();
}

function updateGeometry() {
  if (!app.pos || !app.cfg) return;
  const acc = app.pos.acc;
  const accOK = Math.max(acc, app.pos.rawAcc ?? 0) <= app.cfg.limits.maxFixAccuracyM;
  let newly = false;
  for (const it of app.items) {
    it.dist = distance(app.pos, it);
    it.brg = bearing(app.pos, it);
    it.pr = pickupRadius(app.cfg, acc, it.acc);
    it.inRange = accOK && it.dist <= it.pr;
    if (it.inRange && !app.inRangeIds.has(it.id)) newly = true;
  }
  app.items.sort((a, b) => a.dist - b.dist);
  app.inRangeIds = new Set(app.items.filter(i => i.inRange).map(i => i.id));
  if (newly) { sfx.ping(); vibrate(25); }
  updateActionButton();
  scheduleList();
  refreshDiscovery();
}

// =============================================================================
// HUD, list, floating action button
// =============================================================================

function updateHud() {
  const gps = $('#hud-gps');
  if (app.pos) {
    const acc = Math.max(app.pos.acc, app.pos.rawAcc ?? 0);
    gps.dataset.q = acc <= 15 ? 'good' : acc <= (app.cfg?.limits.maxFixAccuracyM ?? 60) ? 'ok' : 'bad';
    gps.querySelector('span').textContent = app.sim ? 'SIM' : `±${Math.round(acc)} m`;
  }
  if (app.player) {
    $('#hud-points b').textContent = app.player.points;
    $('#hud-points small').textContent = `Lv ${app.player.level}`;
  }
}

let lastHeadingText = '', listArrows = [];
function updateHeadingUi() {
  const hd = app.compass.heading;
  const text = hd == null ? 'No compass' : `${compassWord(hd)} ${Math.round(hd)}°`;
  if (text !== lastHeadingText) { $('#hud-heading').textContent = text; lastHeadingText = text; }
  for (const el of listArrows) el.style.transform = `rotate(${angleDiff(Number(el.dataset.brg), hd ?? 0)}deg)`;
}

let actionKey = '';
function updateActionButton(force = false) {
  const btn = $('#action-btn');
  const near = app.items.find(i => i.inRange);
  let key = '', label = '', appearance = null, fn = null, cls = '';
  if (near) {
    key = `c${near.id}`; label = near.challenge ? `Solve & collect ${near.name}` : `Collect ${near.name}`; appearance = near.appearance; fn = () => openDiscovery(near);
  } else {
    const ready = app.carrying.find(e => !e.legacy && transportEstimate(e.contract, app.pos)?.met);
    if (ready) { key = `r${ready.id}`; label = `Release ${ready.name} ✓`; appearance = ready.appearance; fn = () => openRelease(ready); cls = 'release'; }
  }
  btn.hidden = !key || app.view === 'create' || app.view === 'me';
  if (key === actionKey && !force) return;
  actionKey = key;
  btn.onclick = fn;
  btn.className = cls;
  if (key) btn.replaceChildren(icon(appearance, 32), h('span', null, label));
}

let listTimer = 0;
function scheduleList() {
  if (listTimer) return;
  listTimer = setTimeout(() => { listTimer = 0; renderList(); }, 600);
}

function renderList() {
  const ul = $('#nearby-list');
  const items = app.items.slice(0, 20);
  listArrows = [];
  if (!items.length) {
    ul.replaceChildren(h('li.empty', null, app.pos ? STRINGS.emptyRadar : 'Waiting for your location…'));
    return;
  }
  ul.replaceChildren(...items.map(it => {
    const arrow = h('i.arrow', { 'data-brg': it.brg });
    listArrows.push(arrow);
    const tags = [it.challenge && '🔒', it.missionDone ? '🏆' : it.mission && '🎯', (it.createdByMe || it.releasedByMe) && '★', it.metBefore && !it.createdByMe && '👁'].filter(Boolean).join(' ');
    return h(`li${it.inRange ? '.in-range' : ''}`, { onclick: () => openDiscovery(it) },
      icon(it.appearance, 38),
      h('div.main', null,
        h('b', null, it.name, tags ? h('em', null, ' ', tags) : null),
        h('span', null, it.inRange ? 'Within reach!' : `${fmtDist(it.dist)} ${compassWord(it.brg)} · ${it.category === 'companion' ? 'Unseenie' : it.system ? 'found in the wild' : it.by ? `left by ${it.by}` : timeAgo(it.at)}`)),
      arrow);
  }));
  updateHeadingUi();
}

// =============================================================================
// Views
// =============================================================================

async function setView(v) {
  app.view = v;
  for (const s of $$('.view')) s.hidden = s.id !== `view-${v}`;
  for (const b of $$('.tabs [data-view]')) b.classList.toggle('active', b.dataset.view === v);
  document.body.dataset.view = v;
  if (v === 'ar') {
    const ok = await ar.start();
    if (!ok && app.view === 'ar' && ar.camError) toast(`${ar.camError}. Showing a virtual view instead.`, 'info', 4000);
  } else ar.stop();
  if (v === 'radar') radar.resize();
  if (v === 'carry') renderCarry();
  if (v === 'create') renderStudio();
  if (v === 'feed') renderFeed();
  if (v === 'me') renderProfile();
  updateActionButton(true);
}

function wire() {
  for (const b of $$('.tabs [data-view]')) b.addEventListener('click', () => setView(b.dataset.view));
  $('#hud-points').addEventListener('click', () => setView('me'));
  $('#sim-btn').addEventListener('click', openSimPanel);
  $('#sheet').addEventListener('click', e => { if (e.target.id === 'sheet') closeSheet(); });
  $('#sheet-close').addEventListener('click', closeSheet);
  $('#modal').addEventListener('click', e => { if (e.target.id === 'modal') closeModal(); });

  const markRange = () => $$('#range-seg button').forEach(b => b.classList.toggle('on', Number(b.dataset.range) === app.range));
  markRange();
  $('#range-seg').addEventListener('click', e => {
    const b = e.target.closest('button[data-range]');
    if (!b) return;
    app.range = Number(b.dataset.range);
    store.set('unseenies.range', app.range);
    markRange();
    maybeFetch(true);
  });
  const ht = $('#heading-toggle');
  const markHeading = () => { ht.classList.toggle('on', app.headingUp); ht.textContent = app.headingUp ? 'Heading up' : 'North up'; };
  markHeading();
  ht.addEventListener('click', () => { app.headingUp = !app.headingUp; store.set('unseenies.headingUp', app.headingUp ? '1' : '0'); markHeading(); });

  on('player', p => setPlayer(p));
  on('world-changed', () => { refreshInventory(); maybeFetch(true); if (app.view === 'feed') renderFeed(); });
  on('following-changed', () => { if (app.view === 'feed') renderFeed(); });
  on('goto', v => setView(v));
  on('restored', r => {
    applyHello(r);
    if (app.sim) rememberSimPlayer(app.api.token, r.player.name);
    app.items = []; app.carrying = []; app.seenRevs.clear(); lastFetch = null;
    refreshInventory(); maybeFetch(true); setView(app.view);
  });

  document.addEventListener('keydown', e => {
    if (!app.sim || e.target.matches('input, textarea, select')) return;
    const dirs = { ArrowUp: 0, KeyW: 0, ArrowRight: 90, KeyD: 90, ArrowDown: 180, KeyS: 180, ArrowLeft: 270, KeyA: 270 };
    if (e.code in dirs) { e.preventDefault(); app.geo.simStep(e.shiftKey ? 25 : 4, (app.compass.heading ?? 0) + dirs[e.code]); }
    else if (e.code === 'KeyQ') app.compass.nudge(-10);
    else if (e.code === 'KeyE') app.compass.nudge(10);
  });

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      requestWakeLock();
      if (app.view === 'ar' && !$('#game').hidden) ar.start();
      maybeFetch(true);
      refreshInventory();
    } else if (app.view === 'ar') ar.stop();
  });
}

// =============================================================================
// Loops
// =============================================================================

let lastUi = 0;
function loop(ts) {
  const t = ts / 1000;
  if (app.view === 'radar') radar.draw(t);
  else if (app.view === 'ar') ar.draw(t);
  if (ts - lastUi > 120) { lastUi = ts; updateHeadingUi(); }
  requestAnimationFrame(loop);
}

let ticks = 0;
function tick() {
  ticks++;
  if (app.view === 'carry' && !sheetOpen()) renderCarry();
  if (ticks % 3 === 0) requote();
  updateActionButton();
}

// =============================================================================
// Helpers
// =============================================================================

function splashMsg(text, isError = false) {
  const el = $('#splash-msg');
  el.textContent = text;
  el.classList.toggle('error', isError);
}

function setOnline(ok) { document.body.classList.toggle('offline', !ok); }

let wakeLock = null;
async function requestWakeLock() {
  try { if (!wakeLock || wakeLock.released) wakeLock = await navigator.wakeLock?.request('screen'); } catch { /* not allowed */ }
}

const SPLASH = [
  { art: 'paper', color: '#f4efe2', accent: '#e0533d' }, { art: 'brilliant', color: '#ff2e55' },
  { art: 'penguin', color: '#222b3d', accent: '#ffb000' }, { art: 'coin', color: '#ffc93c' }, { art: 'robot', color: '#a9bccf', accent: '#39e1ff' },
];
let splashRaf = 0;
function splashArt() {
  const c = $('#splash-art');
  const ctx = c.getContext('2d');
  const frame = ts => {
    const t = ts / 1000, w = c.clientWidth, hh = c.clientHeight, dpr = Math.min(devicePixelRatio || 1, 2);
    if (c.width !== Math.round(w * dpr)) { c.width = Math.round(w * dpr); c.height = Math.round(hh * dpr); }
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, w, hh);
    SPLASH.forEach((d, i) => {
      const size = i === 2 ? hh * 0.66 : hh * 0.46;
      drawEntity(ctx, d, w * (0.12 + i * 0.19), hh * 0.55 + Math.sin(t * 1.6 + i * 1.3) * hh * 0.1, size, t, { glow: i === 2, phase: i });
    });
    splashRaf = requestAnimationFrame(frame);
  };
  splashRaf = requestAnimationFrame(frame);
}
function stopSplashArt() { cancelAnimationFrame(splashRaf); }

init();
