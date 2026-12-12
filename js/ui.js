// DOM helpers, toasts, the shared bottom sheet and modal, and formatting.
import { app, look, now } from './state.js';
import { entityIcon } from './art/index.js';

export const $ = sel => document.querySelector(sel);
export const $$ = sel => [...document.querySelectorAll(sel)];

/** h('div.card', {onclick}, child, 'text', [more]) — tiny hyperscript; class shorthand via dots. */
export function h(tag, props = null, ...kids) {
  const [name, ...classes] = tag.split('.');
  const el = document.createElement(name || 'div');
  if (classes.length) el.className = classes.join(' ');
  if (props) {
    for (const [k, v] of Object.entries(props)) {
      if (v == null || v === false) continue;
      if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
      else if (k === 'class') el.className += (el.className ? ' ' : '') + v;
      else if (k === 'style' && typeof v === 'object') Object.assign(el.style, v);
      else if (k === 'html') el.innerHTML = v;
      else if (k in el && typeof v !== 'string') el[k] = v;
      else el.setAttribute(k, v === true ? '' : v);
    }
  }
  for (const kid of kids.flat(Infinity)) if (kid != null && kid !== false) el.append(kid instanceof Node ? kid : document.createTextNode(String(kid)));
  return el;
}

/** `what` is an appearance key or an entity (so genome colours show). */
export function icon(what, px = 40) {
  return h('img.icon', { src: entityIcon(look(what), px), alt: '', width: px, height: px });
}

export function toast(msg, kind = 'info', ms = 3400) {
  const box = $('#toasts');
  while (box.children.length >= 3) box.firstElementChild.remove();
  const el = h(`div.toast.${kind}`, null, msg);
  box.append(el);
  requestAnimationFrame(() => el.classList.add('show'));
  setTimeout(() => { el.classList.remove('show'); setTimeout(() => el.remove(), 300); }, ms);
}

// --- one shared bottom sheet --------------------------------------------------
let sheetClose = null;
export function openSheet(content, { onClose, wide = false } = {}) {
  const wrap = $('#sheet');
  const body = $('#sheet-body');
  // Re-rendering the same sheet (same onClose) is not a close; opening a different one is.
  if (sheetClose && sheetClose !== onClose) sheetClose();
  body.replaceChildren(content);
  wrap.classList.toggle('wide', wide);
  wrap.hidden = false;
  body.scrollTop = 0;
  sheetClose = onClose || null;
}
export function closeSheet() {
  $('#sheet').hidden = true;
  const fn = sheetClose; sheetClose = null; fn?.();
}
export const sheetOpen = () => !$('#sheet').hidden;

export function openModal(content) { $('#modal-body').replaceChildren(content); $('#modal').hidden = false; }
export function closeModal() { $('#modal').hidden = true; }

export function confirmBox(title, text, okLabel = 'OK') {
  return new Promise(resolve => {
    const done = v => { closeModal(); resolve(v); };
    openModal(h('div.confirm', null, h('h3', null, title), h('p.sub', null, text),
      h('div.row.end', null, h('button.btn.ghost', { onclick: () => done(false) }, 'Cancel'), h('button.btn.primary', { onclick: () => done(true) }, okLabel))));
  });
}

// --- formatting ---------------------------------------------------------------
export function fmtDist(m) {
  if (m == null || !isFinite(m)) return '—';
  if (m < 1000) return `${Math.round(m)} m`;
  return `${(m / 1000).toFixed(m < 10000 ? 1 : 0)} km`;
}

export function fmtDuration(sec) {
  sec = Math.max(0, Math.round(sec));
  const d = Math.floor(sec / 86400), hrs = Math.floor((sec % 86400) / 3600), m = Math.floor((sec % 3600) / 60);
  if (d) return `${d} day${d > 1 ? 's' : ''}${hrs ? `, ${hrs} hour${hrs > 1 ? 's' : ''}` : ''}`;
  if (hrs) return `${hrs} hour${hrs > 1 ? 's' : ''}${m ? `, ${m} min` : ''}`;
  if (m) return `${m} min`;
  return `${sec} s`;
}

export function timeAgo(ts) {
  const s = Math.max(0, now() - ts);
  if (s < 60) return 'just now';
  for (const [secs, name] of [[31557600, 'year'], [2629800, 'month'], [604800, 'week'], [86400, 'day'], [3600, 'hour'], [60, 'minute']]) {
    if (s >= secs) { const n = Math.floor(s / secs); return `${n} ${name}${n > 1 ? 's' : ''} ago`; }
  }
  return 'just now';
}

export const compassWord = deg => ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'][Math.round(((deg % 360) + 360) % 360 / 45) % 8];

export function pts(n) { return `${n > 0 ? '+' : ''}${n} pt${Math.abs(n) === 1 ? '' : 's'}`; }

export function progressBar(percent, cls = '') {
  return h(`div.bar${cls ? '.' + cls : ''}`, null, h('i', { style: { width: `${Math.max(0, Math.min(100, percent))}%` } }));
}

export function chip(text, cls = '') { return h(`span.chip${cls ? '.' + cls : ''}`, null, text); }

export function categoryLabel(cat) { return app.cfg?.categories?.[cat]?.label || cat; }

export function vibrate(p) { try { navigator.vibrate?.(p); } catch { /* unsupported */ } }

/** Wraps an async button action: disables while running, reports errors as toasts. */
export function busy(btn, fn) {
  return async (...args) => {
    if (btn.disabled) return;
    btn.disabled = true;
    btn.classList.add('busy');
    try { return await fn(...args); }
    catch (e) { toast(e.message, 'error'); throw e; }
    finally { btn.disabled = false; btn.classList.remove('busy'); }
  };
}
