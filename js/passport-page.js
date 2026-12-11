// Public, account-free passport page: passport.html?e=CODE (add &sim for simulator entities).
import { Api } from './api.js';
import { app } from './state.js';
import { h } from './ui.js';
import './art/gems.js';
import './art/companions.js';
import './art/objects.js';
import { renderPassport } from './views/passport.js';

const params = new URLSearchParams(location.search);
const code = params.get('e') || '';
const api = new Api(params.has('sim') ? 'sim' : 'live');
const root = document.getElementById('passport-root');

async function main() {
  if (!code) { root.replaceChildren(h('p.sub', null, 'No passport code given.')); return; }
  try {
    const [cfg, ent] = await Promise.all([api.call('config', {}, { token: null }), api.call('entity', { code }, { token: null })]);
    app.cfg = cfg.config;
    app.clockSkew = ent.serverTime - Date.now() / 1000;
    document.title = `${ent.entity.name} · Unseenies passport`;
    root.replaceChildren(renderPassport(ent.entity, { sim: params.has('sim') }));
  } catch (e) {
    root.replaceChildren(h('p.sub', null, e.message || 'Could not load this passport.'));
  }
}
main();
