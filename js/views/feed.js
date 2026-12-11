// Activity feed: news about entities you follow and your creations, plus your following list.
import { app } from '../state.js';
import { h, $, icon, timeAgo, fmtDist, toast } from '../ui.js';
import { openPassport, toggleFollow } from './discover.js';

let tab = 'activity';
let cache = { feed: [], following: [] };

const KIND_ICON = { traveled: '🧭', collected: '🤝', milestone: '🏁', objective: '🎯', mission: '🏆', guardians: '👥', returned: '↩️', reward: '💰', penalty: '⏳', removed: '🚫' };

export async function renderFeed(refresh = true) {
  const root = $('#feed-root');
  if (!root) return;
  if (refresh) {
    try { cache = await app.api.call('feed'); }
    catch (e) { toast(e.message, 'error'); }
  }
  const seg = h('div.seg', null,
    h(`button${tab === 'activity' ? '.on' : ''}`, { onclick: () => { tab = 'activity'; renderFeed(false); } }, 'Activity'),
    h(`button${tab === 'following' ? '.on' : ''}`, { onclick: () => { tab = 'following'; renderFeed(false); } }, `Following (${cache.following.length})`));
  const list = tab === 'activity'
    ? (cache.feed.length ? h('ul.feed', null, cache.feed.map(f => h('li', { onclick: () => f.entity && openPassport({ id: f.entity.id }) },
        f.entity ? icon(f.entity.appearance, 40) : h('i.kind', null, KIND_ICON[f.kind] || '•'),
        h('div', null, h('span', null, KIND_ICON[f.kind] ? KIND_ICON[f.kind] + ' ' : '', f.text), h('small', null, timeAgo(f.at))))))
      : h('div.empty-card', null, h('b', null, 'Nothing yet.'), h('p.sub', null, "Follow the Unseenies you meet, or bring one into the world yourself. You'll hear here when they travel, meet new guardians or finish their missions.")))
    : (cache.following.length ? h('ul.following', null, cache.following.map(e => h('li', null,
        h('button.linkish', { onclick: () => openPassport(e) }, icon(e.appearance, 44),
          h('div', null, h('b', null, e.name, e.createdByMe ? ' ★' : ''), h('small', null, `${e.state === 'held' ? 'Traveling with a guardian' : 'Resting'} · ${e.guardians} guardians · ${fmtDist(e.traveledM)} carried`))),
        h('button.btn.small.ghost', { onclick: async ev => { await toggleFollow(e, false, null); renderFeed(); } }, 'Unfollow'))))
      : h('div.empty-card', null, h('b', null, "You're not following anything yet."), h('p.sub', null, 'Open something on the radar and tap Follow.')));
  root.replaceChildren(h('h2', null, 'Activity'), seg, list);
}
