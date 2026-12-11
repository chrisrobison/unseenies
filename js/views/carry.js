// "Carrying": individual entity cards with live contract status, the release workflow, surrender.
import { app, emit, fixBody, now } from '../state.js';
import { h, $, icon, openSheet, closeSheet, sheetOpen, openModal, closeModal, toast, fmtDist, fmtDuration, chip, categoryLabel, progressBar, busy, vibrate, confirmBox, pts } from '../ui.js';
import { transportEstimate, companionMessage } from '../economy.js';
import { liveArt, objectivesList } from './passport.js';
import { openPassport } from './discover.js';
import { challengeForm } from './forms.js';
import { distance } from '../geo.js';
import { sfx } from '../sound.js';

export function renderCarry() {
  const list = $('#carry-list');
  if (!list) return;
  const held = app.carrying.filter(e => !e.legacy);
  const stash = app.carrying.filter(e => e.legacy);
  $('#carry-count').textContent = `${held.length} of ${app.player?.maxContracts ?? 3} slots used`;
  list.replaceChildren(...[
    ...(held.length ? held.map(card) : [h('div.empty-card', null,
      h('b', null, "You're not looking after anyone right now."),
      h('p.sub', null, 'Open the Lens, find an Unseenie that needs a lift, carry it somewhere new and pass it on. That is how you earn points.'))]),
    stash.length ? stashSection(stash) : null,
  ].filter(Boolean));
}

function card(e) {
  const c = e.contract;
  const est = transportEstimate(c, app.pos);
  const urgent = est && est.fraction > 0.75;
  const remaining = est ? est.remaining : c.deadlineAt - now();
  return h(`div.carry-card${urgent ? '.urgent' : ''}`, null,
    h('div.cc-head', null, icon(e.appearance, 56),
      h('div', null, h('b', null, e.name), h('div.row.tight.wrap', null, chip(categoryLabel(e.category)), chip(c.policyLabel), e.challenge ? chip('🔒 protected', 'warn') : null)),
      h('span.status-dot', { class: est?.met ? 'ok' : '', title: est?.met ? 'Transport requirement met' : 'Not far enough yet' }, est?.met ? '✓' : '…')),
    e.category === 'companion' ? h('p.speech.small', null, `“${companionMessage(est?.fraction ?? 0)}”`) : null,
    e.objectives?.length ? h('p.sub', null, '🎯 ', e.objectives.find(o => o.status !== 'completed')?.title || 'Mission complete', ' · ', e.objectives.find(o => o.status !== 'completed')?.summary || '') : null,
    h('dl.kv', null,
      h('dt', null, 'Distance carried'), h('dd', null, est ? fmtDist(est.effective) : '—'),
      h('dt', null, 'Minimum required'), h('dd', null, fmtDist(c.minDistanceM)),
      h('dt', null, 'Time remaining'), h('dd', { class: urgent ? 'warn' : '' }, remaining > 0 ? fmtDuration(remaining) : 'expiring…'),
      h('dt', null, 'Estimated reward'), h('dd', null, est?.met ? `${est.total} points${est.phase === 'early' ? ' (early bonus!)' : est.phase === 'late' ? ' (declining)' : ''}` : `0 until ${fmtDist(c.minDistanceM)}`)),
    progressBar((est?.progress ?? 0) * 100, est?.met ? 'ok' : ''),
    h('div.row.end', null,
      h('button.btn.small', { onclick: () => openPassport(e) }, 'Passport'),
      h(`button.btn.small${est?.met ? '.primary' : ''}`, { onclick: () => openRelease(e) }, est?.met ? 'Release' : 'Release…')),
  );
}

function stashSection(stash) {
  const L = app.legacy || { freePlacementsLeft: 0, placementCost: 10 };
  return h('div.stash', null,
    h('h3', null, 'Legacy stash'),
    h('p.sub', null, `${stash.length} starter items from the original game. Placing one earns nothing; ${L.freePlacementsLeft ? `your next ${L.freePlacementsLeft} placement${L.freePlacementsLeft > 1 ? 's are' : ' is'} free` : `each placement costs ${L.placementCost} points`}.`),
    h('div.stash-grid', null, stash.slice(0, 24).map(e => h('button.stash-item', { title: e.name, onclick: () => openRelease(e) }, icon(e.appearance, 36)))));
}

// --- release workflow ----------------------------------------------------------
let releaseState = null;

export function openRelease(e) {
  const quoteBox = h('div.quote', null, h('p.sub', null, 'Checking your position…'));
  const diary = h('textarea', { rows: 3, maxlength: String(app.cfg.limits.noteMax), placeholder: e.category === 'companion' ? `Diary entry for ${e.name}: where did you go together?` : 'Leave a note for the next finder (optional)' });
  const challenge = challengeForm();
  const follow = h('input', { type: 'checkbox', checked: true });
  const releaseBtn = h('button.btn.primary.big-btn', { disabled: true }, 'Release');
  const surrenderBtn = h('button.btn.ghost', null, e.legacy ? '' : 'Surrender (no reward)');
  if (e.legacy) surrenderBtn.hidden = true;

  releaseBtn.addEventListener('click', busy(releaseBtn, async () => {
    const err = challenge.error();
    if (err) { toast(err, 'error'); return; }
    const r = await app.api.mutate('drop', { id: e.id, ...fixBody(), heading: app.compass.trueHeading, note: diary.value || null, challenge: challenge.value(), follow: follow.checked })
      .catch(ex => { sfx.error(); throw ex; });
    app.seenRevs.set(e.id, r.entity.rev - 1);
    closeSheet();
    emit('player', r.player);
    emit('world-changed');
    showSettlement(e, r.settlement, r.player);
  }));
  surrenderBtn.addEventListener('click', busy(surrenderBtn, async () => {
    const ok = await confirmBox(`Surrender ${e.name}?`, "It goes back to where you found it for someone else. You won't earn points, and there's no penalty.", 'Surrender');
    if (!ok) return;
    const r = await app.api.mutate('surrender', { id: e.id });
    closeSheet();
    emit('player', r.player);
    emit('world-changed');
    toast(`${e.name} is back where you found it.`);
  }));

  const body = h('div.release', null,
    h('div.pp-head', null, liveArt(e.appearance, 84), h('div', null, h('div.pp-kicker', null, e.legacy ? 'PLACE' : 'RELEASE'), h('h2', null, e.name), h('p.sub.gps', null, ''))),
    quoteBox,
    e.objectives?.length ? h('section', null, h('h3', null, 'Mission'), objectivesList(e.objectives)) : null,
    h('section', null, h('h3', null, e.category === 'companion' ? 'Diary entry' : 'Note'), diary),
    h('section', null, h('h3', null, 'Challenge for the next Trailmate'), challenge.el),
    h('label.toggle', null, follow, 'Follow its journey after you let go'),
    h('div.row.wrap.actions', null, releaseBtn, surrenderBtn),
  );
  releaseState = { e, quoteBox, releaseBtn, body, lastPos: null };
  openSheet(body, { onClose: () => { releaseState = null; } });
  requote(true);
}

/** Ask the server what this release would earn right now (called on open and as you move). */
export async function requote(force = false) {
  const st = releaseState;
  if (!st || !sheetOpen() || !app.pos) return;
  if (!force && st.lastPos && distance(st.lastPos, app.pos) < 8) return;
  st.lastPos = { ...app.pos };
  const gps = st.body.querySelector('.gps');
  const acc = Math.round(Math.max(app.pos.acc, app.pos.rawAcc ?? 0));
  gps.textContent = `GPS accuracy ±${acc} m${acc > app.cfg.limits.maxFixAccuracyM ? ' (too fuzzy to release; step into the open)' : ''}`;
  try {
    const r = await app.api.call('release_quote', { id: st.e.id, ...fixBody() });
    if (releaseState !== st) return;
    renderQuote(st, r.quote, r.warnings || []);
  } catch (ex) {
    st.quoteBox.replaceChildren(h('p.sub.warn', null, ex.message));
  }
}

function renderQuote(st, q, warnings) {
  const { e, quoteBox, releaseBtn } = st;
  if (q.legacy) {
    quoteBox.replaceChildren(h('p', null, q.cost ? `Placing this costs ${q.cost} points (your free placements are used up).` : `Free placement (${q.freePlacementsLeft} left). Legacy items earn nothing when placed, but anyone who carries them on from here can.`));
    releaseBtn.textContent = q.cost ? `Place here · ${q.cost} pts` : 'Place here';
    releaseBtn.disabled = warnings.length > 0;
    return;
  }
  const rows = [
    h('dt', null, 'Moved from where you found it'), h('dd', null, fmtDist(q.displacementM)),
    h('dt', null, 'Counted after GPS allowance'), h('dd', null, fmtDist(q.effectiveM)),
    h('dt', null, 'Minimum required'), h('dd', null, fmtDist(q.minDistanceM)),
  ];
  const parts = [h('dl.kv', null, rows), progressBar(Math.min(100, (q.effectiveM / q.minDistanceM) * 100), q.met ? 'ok' : '')];
  if (!q.met) {
    parts.push(h('p.leg-incomplete', null, `Not a completed leg yet: carry it another ${fmtDist(q.shortfallM)}. You can keep going, or surrender it (it goes back, unrewarded).`));
  } else if (!q.eligible) {
    parts.push(h('div.flags', null, h('b', null, 'This leg won\'t earn points:'), q.flags.map(f => h('p.sub', null, f.text))));
  } else {
    parts.push(h('ul.breakdown', null, q.components.map(c => h('li', null, h('span', null, c.label), h('b', null, pts(c.points)))),
      h('li.total', null, h('span', null, 'Estimated total'), h('b', null, pts(q.total)))));
    if (q.phase === 'late') parts.push(h('p.sub.warn', null, 'Late in the custody period: the transport reward is shrinking.'));
  }
  warnings.forEach(w => parts.push(h('p.sub.warn', null, w)));
  parts.push(h('small.sub', null, 'Estimate only. The server works out the final amount when you release.'));
  quoteBox.replaceChildren(...parts);
  releaseBtn.disabled = !q.met || warnings.length > 0;
  releaseBtn.textContent = !q.met ? `Need ${fmtDist(q.shortfallM)} more` : q.eligible ? `Release · ${pts(q.total)}` : 'Release (no reward)';
}

function showSettlement(e, s, player) {
  const awarded = s.total || 0;
  if (s.legacy) {
    toast(`${e.name} placed${s.cost ? ` for ${s.cost} points` : ''}. May it find a good guardian!`);
    return;
  }
  awarded > 0 ? sfx.release(awarded) : sfx.drop();
  vibrate(awarded > 0 ? [30, 50, 30, 50, 120] : 40);
  const leveled = player && app.player && player.level > app.player.level;
  openModal(h('div.reveal.settlement', null,
    liveArt(e.appearance, 130),
    h('div.pp-kicker', null, s.eligible ? 'LEG COMPLETE' : 'RELEASED'),
    h('h2', null, awarded > 0 ? `+${awarded} points` : `${e.name} is free`),
    e.category === 'companion' ? h('p.speech', null, `“${companionMessage(0.99)}”`) : null,
    s.missionCompleted ? h('p.big-news', null, `🏆 ${e.name} completed its mission!`) : null,
    s.eligible ? h('ul.breakdown', null, s.components.map(c => h('li', null, h('span', null, c.label), h('b', null, pts(c.awarded), c.capped ? ' (daily cap)' : ''))))
      : h('div.flags', null, (s.flags || []).map(f => h('p.sub', null, f.text))),
    h('p.sub', null, `Carried ${fmtDist(s.effectiveM)}. It's in the world again for the next guardian.`),
    leveled ? h('p.big-news', null, `⭐ Level ${player.level}!`) : null,
    h('button.btn.primary.wide', { onclick: closeModal }, 'Nice')));
}
