// Profile: points, XP/level, stats, active contracts, creations, ledger, recovery code, settings.
import { app, emit } from '../state.js';
import { h, $, icon, toast, timeAgo, fmtDist, progressBar, pts, confirmBox } from '../ui.js';
import { levelProgress } from '../economy.js';
import { openPassport } from './discover.js';
import { store } from '../api.js';
import { sfx } from '../sound.js';

let codeVisible = false;

export async function renderProfile() {
  const root = $('#profile-root');
  if (!root || !app.player) return;
  const p = app.player;
  let data = { stats: null, entries: [] }, feed = { following: [] };
  try { [data, feed] = await Promise.all([app.api.call('ledger'), app.api.call('feed')]); } catch (e) { toast(e.message, 'error'); }
  const s = data.stats || {};
  const creations = feed.following.filter(e => e.createdByMe);

  const name = h('input', { value: p.name, maxlength: '24', 'aria-label': 'Display name' });
  const nameForm = h('form.row', { onsubmit: async e => {
    e.preventDefault();
    try { const r = await app.api.call('rename', { name: name.value }); emit('player', r.player); toast('Name saved.'); }
    catch (err) { toast(err.message, 'error'); }
  } }, name, h('button.btn', null, 'Save'));

  const code = h('code.code', null, codeVisible && app.api.token ? app.api.token.match(/.{1,8}/g).join(' ') : 'Hidden. Tap Show.');
  const restoreInput = h('input', { placeholder: 'Paste a recovery code', autocomplete: 'off' });
  const sound = h('input', { type: 'checkbox', checked: !sfx.muted, onchange: e => { sfx.muted = !e.target.checked; store.set('unseenies.sound', e.target.checked ? '1' : '0'); } });

  root.replaceChildren(h('div', null,
    h('div.profile-head', null,
      h('div.level-badge', null, h('small', null, 'LEVEL'), h('b', null, p.level)),
      h('div', null,
        nameForm,
        h('div.xp-line', null, h('span', null, `${p.xp} XP`), h('span.sub', null, `${p.nextLevelXp - p.xp} XP to level ${p.level + 1}`)),
        progressBar(levelProgress(p) * 100, 'xp'))),
    h('div.points-card', null, h('div', null, h('small', null, 'SPENDABLE POINTS'), h('b', null, p.points)),
      h('p.sub', null, 'Earned by carrying things for other people and advancing their missions. Spent in the creation studio. XP never goes down.')),
    h('div.stats', null,
      stat(s.legsCompleted ?? 0, 'legs completed'), stat(fmtDist(s.distanceM ?? 0), 'carried'), stat(s.entitiesHelped ?? 0, 'entities helped'),
      stat(s.created ?? 0, 'created'), stat(s.surrendered ?? 0, 'surrendered'), stat(s.expired ?? 0, 'expired'),
      stat(`${p.activeContracts}/${p.maxContracts}`, 'carrying now'), stat(s.following ?? 0, 'following'), stat(s.pointsEarned ?? 0, 'points earned')),
    creations.length ? h('section', null, h('h3', null, 'Your creations'),
      h('ul.following', null, creations.map(e => h('li', null, h('button.linkish', { onclick: () => openPassport(e) }, icon(e.appearance, 40),
        h('div', null, h('b', null, e.name), h('small', null, `${e.guardians} guardians · ${fmtDist(e.traveledM)} · ${e.state === 'held' ? 'traveling' : 'resting'}`))))))) : null,
    h('section', null, h('h3', null, 'Point history'),
      data.entries.length ? h('ul.ledger', null, data.entries.map(l => h('li', null,
        h('b', { class: l.amount > 0 ? 'pos' : l.amount < 0 ? 'neg' : '' }, pts(l.amount)),
        h('div', null, h('span', null, l.label, l.entity ? ` · ${l.entity.name}` : ''), h('small', null, `${timeAgo(l.at)} · balance ${l.balanceAfter}${l.capped ? ' · daily cap reached' : ''}${l.nominal !== l.amount && l.amount <= 0 && l.nominal < 0 ? ` · ${l.nominal} nominal` : ''}`)))))
      : h('p.sub', null, 'No points yet. Collect something, carry it a few hundred metres, and release it.')),
    h('section', null, h('h3', null, 'Recovery code'),
      h('p.sub', null, 'Your account lives in this browser. Keep this code safe to restore it on another device.'),
      h('div.row', null, code,
        h('button.btn', { onclick: () => { codeVisible = !codeVisible; renderProfile(); } }, codeVisible ? 'Hide' : 'Show'),
        h('button.btn', { onclick: async () => { try { await navigator.clipboard.writeText(app.api.token); toast('Copied.'); } catch { codeVisible = true; renderProfile(); } } }, 'Copy')),
      h('form.row', { onsubmit: async e => {
        e.preventDefault();
        if (!restoreInput.value.trim() || !(await confirmBox('Switch accounts?', 'This device will use that account. Your current account stays on its own recovery code.', 'Switch'))) return;
        try { const r = await app.api.restore(restoreInput.value); emit('restored', r); toast(`Welcome back, ${r.player.name}!`); }
        catch (err) { toast(err.message, 'error'); }
      } }, restoreInput, h('button.btn', null, 'Restore'))),
    h('section', null, h('h3', null, 'Settings'),
      h('label.toggle', null, sound, 'Sound effects'),
      h('p.sub', null, app.sim ? 'Simulator: a separate test world. Nothing here affects the real game.' : sensorText())),
    h('section', null, h('h3', null, 'How it works'),
      h('p.sub', null, "You don't own what you find. You become its guardian for a while. Carry it at least the required distance before the deadline, then release it somewhere new. Points come from completed transport legs and mission progress, never from just picking things up. Spend them to create your own treasures, messages and traveling companions. The goal is to leave the world more interesting than you found it.")),
  ));
}

function stat(v, label) { return h('div', null, h('b', null, v), h('span', null, label)); }

function sensorText() {
  const c = app.compass;
  if (c.heading == null) return 'Compass: not available on this device.';
  if (c.manual) return 'Compass: none detected. Drag the camera view to look around.';
  return c.absolute ? 'Compass: working (true north).' : 'Compass: relative only. Camera directions may be off.';
}
