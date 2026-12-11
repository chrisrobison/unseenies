// Shared form widgets: location picker (no map tiles needed), challenge builder, objective builder.
import { h, fmtDist } from '../ui.js';
import { app } from '../state.js';
import { destination, distance } from '../geo.js';

// A handful of well-known places so missions like "get me to Tokyo" don't need a map.
export const PRESET_PLACES = [
  { label: 'Coit Tower, San Francisco', lat: 37.8024, lng: -122.4058 },
  { label: 'Ferry Building, San Francisco', lat: 37.7955, lng: -122.3937 },
  { label: 'Golden Gate Bridge', lat: 37.8199, lng: -122.4783 },
  { label: 'Lake Merritt, Oakland', lat: 37.8044, lng: -122.2585 },
  { label: 'Space Needle, Seattle', lat: 47.6205, lng: -122.3493 },
  { label: 'Cloud Gate, Chicago', lat: 41.8827, lng: -87.6233 },
  { label: 'Times Square, New York', lat: 40.7580, lng: -73.9855 },
  { label: 'Zócalo, Mexico City', lat: 19.4326, lng: -99.1332 },
  { label: 'Waikiki, Honolulu', lat: 21.2793, lng: -157.8292 },
  { label: 'Big Ben, London', lat: 51.5007, lng: -0.1246 },
  { label: 'Eiffel Tower, Paris', lat: 48.8584, lng: 2.2945 },
  { label: 'Hallgrímskirkja, Reykjavík', lat: 64.1417, lng: -21.9266 },
  { label: 'Tokyo Station, Tokyo', lat: 35.6812, lng: 139.7671 },
  { label: 'Sydney Opera House', lat: -33.8568, lng: 151.2153 },
  { label: 'Table Mountain, Cape Town', lat: -33.9628, lng: 18.4098 },
];

const DIRS = ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'];

/**
 * Pick a place three ways: relative to where you stand, from presets, or by coordinates.
 * Returns { el, value() → {lat, lng, label} | null }.
 */
export function locationPicker({ defaultKm = 1, defaultDir = 'N', allowPresets = true } = {}) {
  let mode = 'relative';
  const dist = h('input', { type: 'number', min: '0.05', step: '0.05', value: String(defaultKm), inputmode: 'decimal' });
  const dir = h('select', null, DIRS.map(d => h('option', { value: d, selected: d === defaultDir }, d)));
  const preset = h('select', null, PRESET_PLACES.map((p, i) => h('option', { value: String(i) }, p.label)));
  const coords = h('input', { placeholder: '37.8024, -122.4058', autocomplete: 'off' });
  const label = h('input', { placeholder: 'Name this place (optional)', maxlength: '60' });
  const out = h('small.sub.resolved');
  const panes = {
    relative: h('div.row', null, dist, h('span', null, 'km'), dir, h('span', null, 'of here')),
    preset: h('div.row', null, preset),
    coords: h('div.row', null, coords),
  };
  const tabs = h('div.seg.small', null, Object.entries({ relative: 'From here', preset: 'Famous place', coords: 'Coordinates' })
    .filter(([k]) => allowPresets || k !== 'preset')
    .map(([k, t]) => h(`button${k === mode ? '.on' : ''}`, { type: 'button', onclick: e => {
      mode = k;
      [...tabs.children].forEach(b => b.classList.toggle('on', b === e.currentTarget));
      Object.entries(panes).forEach(([pk, el]) => { el.hidden = pk !== k; });
      update();
    } }, t)));
  Object.entries(panes).forEach(([k, el]) => { el.hidden = k !== mode; });

  function value() {
    let p = null;
    if (mode === 'relative' && app.pos) {
      const km = parseFloat(dist.value);
      if (km > 0) p = { ...destination(app.pos, km * 1000, DIRS.indexOf(dir.value) * 45), label: `${km} km ${dir.value} of the start` };
    } else if (mode === 'preset') {
      const pp = PRESET_PLACES[Number(preset.value)];
      p = { lat: pp.lat, lng: pp.lng, label: pp.label };
    } else if (mode === 'coords') {
      const m = coords.value.match(/(-?\d+(?:\.\d+)?)\s*[, ]\s*(-?\d+(?:\.\d+)?)/);
      if (m) p = { lat: parseFloat(m[1]), lng: parseFloat(m[2]), label: 'a secret spot' };
    }
    if (p && label.value.trim()) p.label = label.value.trim();
    return p && Math.abs(p.lat) <= 90 && Math.abs(p.lng) <= 180 ? p : null;
  }
  function update() {
    const v = value();
    out.textContent = v ? `${v.lat.toFixed(5)}, ${v.lng.toFixed(5)}${app.pos ? ` · ${fmtDist(distance(app.pos, v))} away` : ''}` : 'Pick a place';
  }
  [dist, dir, preset, coords, label].forEach(el => el.addEventListener('input', update));
  update();
  return { el: h('div.loc-picker', null, tabs, ...Object.values(panes), label, out), value };
}

/**
 * Collection challenge builder. Returns { el, value() → definition | null, error() → string | null }.
 * `required` hides the "none" option.
 */
export function challengeForm({ required = false } = {}) {
  const L = app.cfg.challengeLimits;
  let type = required ? 'riddle' : 'none';
  const prompt = h('textarea', { rows: 2, maxlength: String(L.promptMax), placeholder: 'What has cities but no houses, forests but no trees, and water but no fish?' });
  const answers = h('input', { maxlength: '300', placeholder: 'Accepted answers, separated by commas: map, a map' });
  const hint = h('input', { maxlength: String(L.hintMax), placeholder: 'Hint (optional)' });
  const choices = [0, 1, 2, 3].map(i => h('input', { maxlength: String(L.choiceMax), placeholder: `Choice ${i + 1}${i > 1 ? ' (optional)' : ''}` }));
  const correct = h('select', null, choices.map((_, i) => h('option', { value: String(i) }, `Choice ${i + 1} is correct`)));
  const place = locationPicker({ defaultKm: 0.2 });
  const radius = h('input', { type: 'number', min: '25', max: '2000', value: '75', step: '25' });
  const clue = h('input', { maxlength: String(L.promptMax), placeholder: 'Clue: e.g. "Visit the bench under the big cypress first"' });
  const panes = {
    none: h('p.sub', null, 'Anyone who finds it can collect it.'),
    riddle: h('div.stack', null, prompt, answers, hint, h('small.sub', null, 'Answers are checked ignoring case, punctuation and a leading "the/a/an". Never shown to Trailmates.')),
    choice: h('div.stack', null, h('textarea', { rows: 2, maxlength: String(L.promptMax), placeholder: 'Which bridge is painted International Orange?', oninput: e => { prompt.value = e.target.value; } }), ...choices, correct),
    location: h('div.stack', null, h('small.sub', null, 'The next Trailmate must visit this place before they can collect it.'), place.el, h('div.row', null, h('span', null, 'Within'), radius, h('span', null, 'm')), clue),
  };
  const types = Object.fromEntries(Object.entries(app.cfg.challengeTypes).map(([k, v]) => [k, v.label]));
  const sel = h('div.seg.small', null, Object.entries(required ? types : { none: 'None', ...types }).map(([k, t]) => h(`button${k === type ? '.on' : ''}`, { type: 'button', onclick: e => {
    type = k;
    [...sel.children].forEach(b => b.classList.toggle('on', b === e.currentTarget));
    Object.entries(panes).forEach(([pk, el]) => { el.hidden = pk !== k; });
  } }, t)));
  Object.entries(panes).forEach(([k, el]) => { el.hidden = k !== type; });

  function value() {
    if (type === 'riddle') return { type, prompt: prompt.value, answers: answers.value.split(/[,\n|]/).map(s => s.trim()).filter(Boolean), hint: hint.value };
    if (type === 'choice') {
      const list = choices.map(c => c.value.trim());
      const filled = list.filter(Boolean);
      const idx = Number(correct.value);
      return { type, prompt: prompt.value, choices: filled, correct: filled.indexOf(list[idx]) };
    }
    if (type === 'location') { const p = place.value(); return p ? { type, lat: p.lat, lng: p.lng, radiusM: Number(radius.value), clue: clue.value } : { type }; }
    return null;
  }
  function error() {
    const v = value();
    if (!v) return required ? 'Add a challenge.' : null;
    if (v.type === 'riddle' && (v.prompt.trim().length < 5 || !v.answers.length)) return 'Write the riddle and at least one answer.';
    if (v.type === 'choice' && (v.prompt.trim().length < 5 || v.choices.length < 2 || v.correct < 0)) return 'Write the question, at least two choices, and pick the correct one.';
    if (v.type === 'location' && v.lat == null) return 'Pick the place.';
    return null;
  }
  return { el: h('div.challenge-form', null, sel, ...Object.values(panes)), value, error, get type() { return type; } };
}

/** Mission builder: up to N objectives. Returns { el, value() → [{type, title, config}], error() }. */
export function objectiveBuilder() {
  const max = app.cfg.maxObjectives;
  const T = app.cfg.objectiveTypes;
  const rows = [];
  const list = h('div.obj-list');
  const add = h('button.btn.small', { type: 'button', onclick: () => addRow() }, '+ Add an objective');

  function addRow(type = 'destination') {
    if (rows.length >= max) return;
    const typeSel = h('select', null, Object.entries(T).map(([k, v]) => h('option', { value: k, selected: k === type }, v.label)));
    const body = h('div.obj-body');
    const title = h('input', { maxlength: '60', placeholder: 'Title (optional), e.g. "Get me to Tokyo"' });
    let read = () => null;
    const render = () => {
      const t = typeSel.value;
      body.replaceChildren();
      if (t === 'distance') {
        const km = h('input', { type: 'number', min: String(T.distance.minTargetM / 1000), step: '1', value: '10' });
        body.append(h('div.row', null, h('span', null, 'Travel'), km, h('span', null, 'km in total')));
        read = () => ({ targetM: parseFloat(km.value) * 1000 });
      } else if (t === 'destination') {
        const p = locationPicker({ defaultKm: 2 });
        const r = h('input', { type: 'number', min: '100', step: '100', value: '300' });
        body.append(p.el, h('div.row', null, h('span', null, 'Arrived when within'), r, h('span', null, 'm')));
        read = () => { const v = p.value(); return v ? { lat: v.lat, lng: v.lng, label: v.label, radiusM: Number(r.value) } : null; };
      } else if (t === 'waypoints') {
        const pickers = [];
        const wrap = h('div.stack');
        const more = h('button.btn.small.ghost', { type: 'button', onclick: () => addWp() }, '+ waypoint');
        const addWp = () => {
          if (pickers.length >= T.waypoints.maxPoints) return;
          const p = locationPicker({ defaultKm: 0.5 * (pickers.length + 1), defaultDir: DIRS[pickers.length % 8] });
          pickers.push(p);
          wrap.append(h('div.wp', null, h('small.sub', null, `Waypoint ${pickers.length}`), p.el));
        };
        addWp(); addWp();
        body.append(wrap, more);
        read = () => { const pts = pickers.map(p => p.value()).filter(Boolean); return pts.length ? { points: pts.map(p => ({ ...p, radiusM: 200 })) } : null; };
      } else if (t === 'regions' || t === 'guardians') {
        const n = h('input', { type: 'number', min: String(T[t].minTarget), max: String(T[t].maxTarget), value: t === 'regions' ? '5' : '10' });
        body.append(h('div.row', null, h('span', null, t === 'regions' ? 'Visit' : 'Travel with'), n, h('span', null, t === 'regions' ? `different regions (~${Math.round(T.regions.cellDeg * 111)} km squares)` : 'different guardians')));
        read = () => ({ target: parseInt(n.value, 10) });
      } else if (t === 'homecoming') {
        const km = h('input', { type: 'number', min: String(T.homecoming.minAwayM / 1000), step: '1', value: '5' });
        body.append(h('div.row', null, h('span', null, 'Go at least'), km, h('span', null, 'km away, then come back here')));
        read = () => ({ awayM: parseFloat(km.value) * 1000 });
      }
    };
    typeSel.addEventListener('change', render);
    render();
    const row = { read: () => ({ type: typeSel.value, title: title.value.trim() || null, config: read() }) };
    const el = h('div.obj-row', null, h('div.row', null, typeSel, h('button.btn.small.ghost', { type: 'button', onclick: () => { rows.splice(rows.indexOf(row), 1); el.remove(); add.hidden = false; } }, '✕')), title, body);
    rows.push(row);
    list.append(el);
    add.hidden = rows.length >= max;
  }

  return {
    el: h('div', null, list, add, h('small.sub', null, `Up to ${max} objectives. Progress is measured from real transport legs, and rewards are set by the game, not by you.`)),
    value: () => rows.map(r => r.read()),
    error: () => rows.some(r => !r.read().config) ? 'Finish setting up each objective (pick its place or number).' : null,
    count: () => rows.length,
  };
}
