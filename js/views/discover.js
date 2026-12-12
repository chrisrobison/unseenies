// Discovery sheet: everything a player should know BEFORE accepting custody, plus challenge solving.
import { app, emit, fixBody, now } from '../state.js';
import { h, openSheet, closeSheet, sheetOpen, openModal, closeModal, toast, fmtDist, fmtDuration, chip, categoryLabel, busy, vibrate, timeAgo } from '../ui.js';
import { liveArt, objectivesList, renderPassport } from './passport.js';
import { unseenieMessage } from '../economy.js';
import { distance } from '../geo.js';
import { sfx } from '../sound.js';

let current = null;   // {summary, passport} while the sheet is open

export async function openDiscovery(summary) {
  current = { summary, passport: null };
  renderSheet();
  try {
    const r = await app.api.call('entity', { id: summary.id, ...(fixBody() || {}) });
    if (current?.summary.id !== summary.id) return;
    current.passport = r.entity;
    renderSheet();
  } catch (e) {
    if (current?.summary.id === summary.id) toast(e.message, 'error');
  }
}

/** Re-render distance/eligibility as the player walks (called from the app's position updates). */
export function refreshDiscovery() {
  if (!current || !sheetOpen()) return;
  const live = app.items.find(i => i.id === current.summary.id);
  if (live) { current.summary = live; updateEligibility(); }
}

function eligibility() {
  const s = current.summary, p = current.passport;
  const reach = s.inRange;
  const capacity = (app.player?.activeContracts ?? 0) < (app.player?.maxContracts ?? 3);
  const challenge = !p?.challenge || !!p?.viewer?.authorization;
  return { reach, capacity, challenge, all: reach && capacity && challenge && s.state === 'world' };
}

let eligEl = null, acceptBtn = null;
const onDiscoveryClose = () => { current = null; eligEl = null; acceptBtn = null; };
function updateEligibility() {
  if (!eligEl) return;
  const s = current.summary, e = eligibility();
  const row = (ok, yes, no) => h(`li${ok ? '.ok' : ''}`, null, ok ? '✓ ' : '✗ ', ok ? yes : no);
  eligEl.replaceChildren(...[
    row(e.reach, 'Within reach', s.dist != null ? `Get within ${Math.round(s.pr ?? 15)} m. You're ${fmtDist(s.dist)} away.` : 'Get closer'),
    row(e.capacity, `You can carry it (${app.player?.activeContracts ?? 0}/${app.player?.maxContracts ?? 3})`, `You're already carrying ${app.player?.maxContracts ?? 3} things. Release one first.`),
    current.passport?.challenge ? row(e.challenge, 'Challenge solved', 'Solve the challenge first') : null,
  ].filter(Boolean));
  if (acceptBtn) acceptBtn.disabled = !e.all;
}

function renderSheet() {
  const s = current.summary, p = current.passport;
  const pol = (p || s).policy;
  const rp = app.cfg.reward;
  eligEl = h('ul.checklist');
  acceptBtn = h('button.btn.primary.big-btn', { disabled: true }, 'Accept custody');
  acceptBtn.addEventListener('click', busy(acceptBtn, accept));

  const terms = h('div.terms', null,
    h('h3', null, 'If you collect it'),
    h('ul', null,
      h('li', null, 'Carry it at least ', h('b', null, fmtDist(pol.minDistanceM)), ' from here.'),
      h('li', null, 'Release it within ', h('b', null, fmtDuration(pol.maxDurationS)), ` (${pol.label} policy).`),
      h('li', null, `Release in the first ${Math.round(rp.earlyWindow * 100)}% of that time for a ${Math.round(rp.earlyBonus * 100)}% bonus.`),
      h('li', null, `Keep it past the deadline and it returns here on its own, and you lose ${rp.expiryPenalty} points.`),
      h('li', null, "Can't make it? You can always surrender it, unrewarded and with no penalty.")));

  const body = h('div.discover', null,
    h('div.pp-head', null, liveArt(s, 96),
      h('div', null,
        h('h2', null, s.name),
        h('div.row.wrap.tight', null, chip(categoryLabel(s.category)), s.missionDone ? chip('🏆 Mission complete', 'ok') : null, s.metBefore ? chip('Met before') : null, s.createdByMe ? chip('Your creation', 'gold') : null),
        h('p.sub', null, s.dist != null ? `${fmtDist(s.dist)} away · ` : '', s.system ? 'Found in the wild' : s.by ? `Left by ${s.by} ${timeAgo(s.at)}` : `Here since ${timeAgo(s.at)}`))),
    p?.description ? h('blockquote', null, p.description) : null,
    p?.objectives?.length ? h('section', null, h('h3', null, 'Mission'), objectivesList(p.objectives)) : (s.mission && !p ? h('p.sub', null, 'Has a mission…') : null),
    p?.challenge ? challengePanel(p) : null,
    terms,
    h('section', null, h('h3', null, 'Can you take it?'), eligEl),
    h('div.row.wrap.actions', null,
      acceptBtn,
      p ? h('button.btn', { onclick: () => openPassport(p) }, 'Passport') : null,
      p?.viewer?.canFollow ? h('button.btn', { onclick: ev => toggleFollow(p, !p.following, ev.currentTarget) }, p.following ? '★ Following' : '☆ Follow') : null,
      p ? h('button.btn.ghost', { onclick: () => report(p) }, '⚑') : null),
    !p ? h('p.sub.center', null, 'Loading details…') : null,
  );
  openSheet(body, { onClose: onDiscoveryClose });
  updateEligibility();
}

function challengePanel(p) {
  const c = p.challenge;
  const auth = p.viewer?.authorization;
  const box = h('section.challenge-box', null, h('div.cb-head', null, chip(`🔒 ${c.label}`, 'warn'), h('small.sub', null, `${c.solves} solved · ${c.attempts} attempts`)));
  if (auth) {
    box.append(h('p.solved', null, `✓ Solved! Collect it within ${fmtDuration(auth.expiresAt - now())}. Solving doesn't reserve it, so hurry.`));
    return box;
  }
  const result = h('p.sub.result');
  const submit = async extra => {
    const r = await app.api.call('challenge_answer', { id: p.id, ...extra, ...(c.type === 'location' ? fixBody() : {}) });
    if (r.solved) {
      sfx.ping(); vibrate(30);
      p.viewer.authorization = r.authorization;
      toast(r.message);
      current.passport = p;
      renderSheet();
    } else {
      sfx.error();
      result.textContent = `${r.message}${r.attemptsLeft != null ? ` ${r.attemptsLeft} tries left for now.` : ''}`;
    }
  };
  if (c.type === 'riddle') {
    const input = h('input', { placeholder: 'Your answer', autocomplete: 'off', maxlength: '80' });
    const btn = h('button.btn.primary', null, 'Answer');
    btn.addEventListener('click', busy(btn, () => submit({ answer: input.value })));
    input.addEventListener('keydown', e => { if (e.key === 'Enter') btn.click(); });
    box.append(...[h('p.prompt', null, c.prompt), c.hint ? h('details', null, h('summary', null, 'Hint'), h('p.sub', null, c.hint)) : null, h('div.row', null, input, btn), result].filter(Boolean));
  } else if (c.type === 'choice') {
    box.append(...[h('p.prompt', null, c.prompt), h('div.choice-list', null, c.choices.map((t, i) => {
      const b = h('button.btn', null, t);
      b.addEventListener('click', busy(b, () => submit({ choice: i })));
      return b;
    })), c.hint ? h('details', null, h('summary', null, 'Hint'), h('p.sub', null, c.hint)) : null, result].filter(Boolean));
  } else if (c.type === 'location') {
    const d = app.pos ? distance(app.pos, c) : null;
    const btn = h('button.btn.primary', null, "I'm here");
    btn.addEventListener('click', busy(btn, () => submit({})));
    box.append(h('p.prompt', null, '📍 ', c.clue), h('p.sub', null, d != null ? `The place is ${fmtDist(d)} from you (within ${c.radiusM} m counts).` : ''), btn, result);
  }
  return box;
}

async function accept() {
  const s = current.summary;
  const r = await app.api.mutate('pickup', { id: s.id, rev: s.rev, ...fixBody() }).catch(e => {
    sfx.error();
    if (e.code === 'gone' || e.code === 'stale') emit('world-changed');
    throw e;
  });
  app.seenRevs.set(s.id, r.entity.rev);
  closeSheet();
  sfx.pickup(30); vibrate([20, 40, 80]);
  emit('player', r.player);
  emit('world-changed');
  showGuardianReveal(r);
}

function showGuardianReveal(r) {
  const e = r.entity, c = r.contract;
  openModal(h('div.reveal', null,
    liveArt(e, 150),
    h('div.pp-kicker', null, "YOU'RE NOW THE GUARDIAN OF"),
    h('h2', null, e.name),
    e.category === 'unseenie' ? h('p.speech', null, `“${c.unseenieMessage || unseenieMessage(0, e.genome)}”`) : null,
    r.note ? h('blockquote', null, `“${r.note}”`, h('small', null, ` — ${r.previousGuardian || 'the last guardian'}`)) : null,
    e.objectives?.length ? objectivesList(e.objectives) : null,
    h('div.terms.compact', null,
      h('div', null, h('b', null, fmtDist(c.minDistanceM)), h('span', null, 'carry at least')),
      h('div', null, h('b', null, fmtDuration(c.deadlineAt - now())), h('span', null, 'to release it')),
      c.challengeRewardPending ? h('div', null, h('b', null, `+${app.cfg.reward.challengeSolved}`), h('span', null, 'challenge bonus on release')) : null),
    h('button.btn.primary.wide', { onclick: closeModal }, "Let's go")));
}

export async function openPassport(p) {
  let data = p;
  if (!data.journey) { try { data = (await app.api.call('entity', { id: p.id })).entity; } catch (e) { toast(e.message, 'error'); return; } }
  openSheet(renderPassport(data, { sim: app.sim, onFollow: toggleFollow, onReport: report, onOpen: r => openPassport(r) }), { wide: true });
}

export async function toggleFollow(p, follow, btn) {
  try {
    await app.api.call(follow ? 'follow' : 'unfollow', { id: p.id });
    p.following = follow;
    if (btn) btn.textContent = follow ? '★ Following' : '☆ Follow';
    toast(follow ? `Following ${p.name}. Its news will show up in Activity.` : `Unfollowed ${p.name}.`);
    emit('following-changed');
  } catch (e) { toast(e.message, 'error'); }
}

export function report(p) {
  const reasons = { unsafe_location: 'Unsafe or inaccessible location', inappropriate: 'Inappropriate name or text', impossible_challenge: 'Challenge is broken or impossible', other: 'Something else' };
  let reason = 'unsafe_location';
  const note = h('textarea', { rows: 2, maxlength: '280', placeholder: 'Anything we should know? (optional)' });
  openModal(h('div.confirm', null,
    h('h3', null, `Report ${p.name}`),
    h('div.stack', null, Object.entries(reasons).map(([k, t]) => h('label.radio', null, h('input', { type: 'radio', name: 'rr', checked: k === reason, onchange: () => { reason = k; } }), t))),
    note,
    h('div.row.end', null,
      h('button.btn.ghost', { onclick: closeModal }, 'Cancel'),
      h('button.btn.primary', { onclick: async () => {
        try { const r = await app.api.call('report', { id: p.id, reason, note: note.value }); closeModal(); toast(r.message); if (r.action) emit('world-changed'); }
        catch (e) { toast(e.message, 'error'); }
      } }, 'Send report'))));
}
