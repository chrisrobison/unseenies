// Creation studio: category → look → details → custody → mission → challenge → review & place.
import { app, emit, fixBody, look } from '../state.js';
import { h, $, toast, fmtDist, fmtDuration, chip, busy, openModal, closeModal } from '../ui.js';
import { entityIcon } from '../art/index.js';
import { liveArt } from './passport.js';
import { objectiveBuilder, challengeForm } from './forms.js';
import { sfx } from '../sound.js';

const STEPS = ['What', 'Look', 'Details', 'Custody', 'Mission', 'Challenge', 'Place'];
let st = null;

function reset() {
  st = { step: 0, category: null, appearance: null, name: '', description: '', policy: null, objectives: null, challenge: null };
}

export function renderStudio() {
  if (!st) reset();
  const root = $('#studio');
  if (!root) return;
  root.replaceChildren(h('div.studio', null,
    h('div.studio-head', null,
      h('h2', null, 'Creation studio'),
      h('p.sub', null, `You have `, h('b.gold', null, `${app.player?.points ?? 0} points`), '. Creating spends points; carrying things for other people earns them.')),
    h('ol.steps', null, STEPS.map((s, i) => h(`li${i === st.step ? '.on' : i < st.step ? '.done' : ''}`, null, s))),
    stepBody(),
    nav()));
}

function costNow() {
  if (!st.category) return 0;
  const cat = app.cfg.categories[st.category];
  let cost = cat.cost;
  const hasChallenge = st.challenge?.value?.() || cat.requiresChallenge;
  if (hasChallenge) cost = Math.max(cost, app.cfg.creationCosts.challenge);
  return cost;
}

function nav() {
  const back = h('button.btn.ghost', { disabled: st.step === 0, onclick: () => { st.step--; renderStudio(); } }, 'Back');
  if (st.step === STEPS.length - 1) {
    const create = h('button.btn.primary', { disabled: (app.player?.points ?? 0) < costNow() }, `Create · ${costNow()} pts`);
    create.addEventListener('click', busy(create, submit));
    return h('div.studio-nav', null, back, h('span.cost'), create);
  }
  return h('div.studio-nav', null, back, h('span.cost', null, st.category ? `Cost: ${costNow()} pts` : ''), h('button.btn.primary', { onclick: advance }, 'Next'));
}

function advance() {
  const err = validateStep();
  if (err) { toast(err, 'error'); return; }
  st.step = Math.min(STEPS.length - 1, st.step + 1);
  renderStudio();
  $('#view-create').scrollTop = 0;
}

function validateStep() {
  const cat = st.category && app.cfg.categories[st.category];
  switch (st.step) {
    case 0: return st.category ? null : 'Pick what to create.';
    case 1: return st.appearance ? null : 'Pick how it looks.';
    case 2:
      if (['companion', 'artifact', 'quest'].includes(st.category) && st.name.trim().length < 2) return 'Give it a name.';
      if (st.category === 'message' && !st.description.trim()) return 'Write the message.';
      return null;
    case 3: return st.policy ? null : 'Pick a custody policy.';
    case 4: return st.objectives?.error() || (cat.requiresObjective && !st.objectives?.count() ? 'Quest items need at least one objective.' : null);
    case 5: return st.challenge?.error() || null;
    default: return null;
  }
}

function stepBody() {
  const C = app.cfg.categories, A = app.cfg.appearances;
  switch (st.step) {
    case 0:
      return h('div.pick-grid', null, Object.entries(C).map(([k, c]) => {
        const locked = (app.player?.xp ?? 0) < c.minXp;
        const preferred = { treasure: 'ruby', message: 'letter', challenge: 'chest', companion: 'penguin', artifact: 'scroll', quest: 'map' }[k];
        const sample = A[preferred]?.categories.includes(k) ? preferred : Object.keys(A).find(a => A[a].categories.includes(k));
        return h(`button.pick${st.category === k ? '.on' : ''}${locked ? '.locked' : ''}`, { disabled: locked, onclick: () => {
          st.category = k;
          st.policy = c.defaultPolicy;
          if (st.appearance && !A[st.appearance].categories.includes(k)) st.appearance = null;
          st.step = 1; renderStudio();
        } },
        h('img', { src: entityIcon(A[sample], 56), alt: '' }), h('b', null, c.label), h('small', null, c.blurb),
        h('span.price', null, locked ? `🔒 ${c.minXp} XP` : `${c.cost} pts`));
      }));
    case 1:
      return h('div.pick-grid.looks', null, Object.entries(A).filter(([, a]) => a.categories.includes(st.category)).map(([k, a]) =>
        h(`button.pick${st.appearance === k ? '.on' : ''}`, { onclick: () => { st.appearance = k; st.step = 2; renderStudio(); } },
          h('img', { src: entityIcon(a, 64), alt: '' }), h('b', null, a.label))));
    case 2: {
      const name = h('input', { maxlength: String(app.cfg.limits.nameMax), value: st.name, placeholder: st.category === 'companion' ? 'Professor Waddles' : 'Name (optional)', oninput: e => { st.name = e.target.value; } });
      const desc = h('textarea', { rows: 4, maxlength: String(app.cfg.limits.descriptionMax), placeholder: st.category === 'message' ? 'Your message to whoever finds it…' : 'Who is it? What is its story?', oninput: e => { st.description = e.target.value; } });
      desc.value = st.description;
      return h('div.stack', null, h('div.center', null, liveArt(st.appearance, 120)), h('label', null, 'Name'), name, h('label', null, st.category === 'message' ? 'Message' : 'Description'), desc);
    }
    case 3:
      return h('div.stack', null, h('p.sub', null, 'How far must each guardian carry it, and how long can they keep it?'),
        app.cfg.categories[st.category].policies.map(k => {
          const p = app.cfg.custodyPolicies[k];
          return h(`button.policy${st.policy === k ? '.on' : ''}`, { onclick: () => { st.policy = k; renderStudio(); } },
            h('b', null, p.label), h('span', null, `at least ${fmtDist(p.minDistanceM)} · within ${fmtDuration(p.maxDurationS)}`));
        }));
    case 4:
      if (!st.objectives) st.objectives = objectiveBuilder();
      return h('div.stack', null, h('p.sub', null, 'Give it something to accomplish (optional', app.cfg.categories[st.category].requiresObjective ? ', but required for quest items' : '', '). Players who help it make progress earn bonus points, and so do you.'), st.objectives.el);
    case 5:
      if (!st.challenge) st.challenge = challengeForm({ required: app.cfg.categories[st.category].requiresChallenge });
      return h('div.stack', null, h('p.sub', null, `Protect it with a puzzle the next finder must solve first. Adding one makes it cost at least ${app.cfg.creationCosts.challenge} points.`), st.challenge.el);
    case 6: {
      const objs = st.objectives?.value() || [];
      const ch = st.challenge?.value();
      const p = app.cfg.custodyPolicies[st.policy];
      const acc = app.pos ? Math.round(Math.max(app.pos.acc, app.pos.rawAcc ?? 0)) : null;
      return h('div.review', null,
        h('div.center', null, liveArt(st.appearance, 130)),
        h('h2.center', null, st.name || look(st.appearance).label),
        h('div.row.wrap.tight.center', null, chip(app.cfg.categories[st.category].label), chip(p.label), ch ? chip(`🔒 ${app.cfg.challengeTypes[ch.type].label}`, 'warn') : null),
        st.description ? h('blockquote', null, st.description) : null,
        objs.length ? h('ul.plain', null, objs.map(o => h('li', null, '🎯 ', o.title || app.cfg.objectiveTypes[o.type].label))) : null,
        h('dl.kv', null,
          h('dt', null, 'Cost'), h('dd', null, `${costNow()} points (you have ${app.player?.points ?? 0})`),
          h('dt', null, 'Placed at'), h('dd', null, acc != null ? `your current spot (±${acc} m)` : 'waiting for GPS…'),
          h('dt', null, 'Guardians must'), h('dd', null, `carry it ${fmtDist(p.minDistanceM)}+ within ${fmtDuration(p.maxDurationS)}`)),
        (app.player?.points ?? 0) < costNow() ? h('p.warn', null, `You need ${costNow() - (app.player?.points ?? 0)} more points. Carry a few things for other people first!`) : null,
        h('p.sub', null, "It goes into the world right here, not into your bag. You'll automatically follow its adventures."));
    }
  }
}

async function submit() {
  const body = {
    category: st.category, appearance: st.appearance, name: st.name || null, description: st.description || null, policy: st.policy,
    objectives: st.objectives?.value() || [], challenge: st.challenge?.value() || null, heading: app.compass.trueHeading, ...fixBody(),
  };
  const r = await app.api.mutate('create', body).catch(e => { sfx.error(); throw e; });
  sfx.release(20);
  emit('player', r.player);
  emit('world-changed');
  const e = r.entity;
  reset();
  renderStudio();
  openModal(h('div.reveal', null, liveArt(e.appearance, 150), h('div.pp-kicker', null, 'CREATED · #', e.code), h('h2', null, e.name),
    h('p.sub', null, `It's out in the world now, right where you're standing. You spent ${r.cost} points. Share its passport so friends can follow along.`),
    h('button.btn.primary.wide', { onclick: () => { closeModal(); emit('goto', 'radar'); } }, 'See it on the radar')));
}
