// API client. Live and simulator worlds use different headers AND different token storage, so a
// simulated account can never be confused with a real one.

const ENDPOINT = 'api/index.php';

export class ApiError extends Error {
  constructor(message, code = 'error', status = 0, extra = {}) {
    super(message);
    this.code = code;
    this.status = status;
    Object.assign(this, extra);
  }
}

export const store = {
  get(k) { try { return localStorage.getItem(k); } catch { return null; } },
  set(k, v) { try { v == null ? localStorage.removeItem(k) : localStorage.setItem(k, v); } catch { /* private mode */ } },
  json(k, fallback) { try { return JSON.parse(this.get(k)) ?? fallback; } catch { return fallback; } },
};

// One-time rename migration: carry the pre-rename "gemdrop.*" keys over so nobody is logged out.
try {
  for (const k of Object.keys(localStorage)) {
    if (!k.startsWith('gemdrop.')) continue;
    const nk = 'unseenies.' + k.slice('gemdrop.'.length);
    if (localStorage.getItem(nk) === null) localStorage.setItem(nk, localStorage.getItem(k));
    localStorage.removeItem(k);
  }
} catch { /* private mode */ }

const uuid = () => (crypto.randomUUID?.() || Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('')).replace(/-/g, '');

export class Api {
  constructor(env = 'live') {
    this.env = env;
    this.tokenKey = env === 'sim' ? 'unseenies.sim.token' : 'unseenies.token';
    this.token = store.get(this.tokenKey);
  }

  setToken(t) { this.token = t; store.set(this.tokenKey, t); }

  async call(action, body = {}, { token = this.token, retry = 0 } = {}) {
    const headers = { 'Content-Type': 'application/json' };
    if (token) headers['X-Token'] = token;
    if (this.env === 'sim') headers['X-Unseenies-Env'] = 'sim';
    let res;
    try {
      res = await fetch(`${ENDPOINT}?action=${encodeURIComponent(action)}`, { method: 'POST', headers, body: JSON.stringify(body), cache: 'no-store' });
    } catch {
      // Mutations carry a requestId, so retrying after a dropped connection can never double-apply.
      if (retry > 0) { await new Promise(r => setTimeout(r, 800)); return this.call(action, body, { token, retry: retry - 1 }); }
      throw new ApiError("Can't reach the server. Check your connection.", 'network');
    }
    let data = null;
    try { data = await res.json(); } catch { /* not JSON */ }
    if (!data) throw new ApiError(`Server error (${res.status})`, 'server', res.status);
    if (!data.ok) { const { error, code, ok, ...extra } = data; throw new ApiError(error || 'Request failed', code || 'error', res.status, extra); }
    return data;
  }

  /** State-changing call: adds a fresh requestId and retries once on network failure. */
  mutate(action, body = {}) {
    return this.call(action, { ...body, requestId: uuid() }, { retry: 1 });
  }

  async hello() {
    const r = await this.call('hello');
    if (r.token) this.setToken(r.token);
    return r;
  }

  async restore(code) {
    const clean = String(code).toLowerCase().replace(/[^a-f0-9]/g, '');
    if (clean.length !== 48) throw new ApiError('Recovery codes are 48 characters (0–9, a–f).', 'restore_failed');
    const r = await this.call('hello', { restore: true }, { token: clean });
    this.setToken(clean);
    return r;
  }
}
