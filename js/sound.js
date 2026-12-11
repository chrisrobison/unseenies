// Tiny synthesized sound effects (Web Audio) — no audio files.

let ac = null;

function audio() {
  if (!ac) {
    const C = window.AudioContext || window.webkitAudioContext;
    if (!C) return null;
    try { ac = new C(); } catch { return null; }
  }
  if (ac.state === 'suspended') ac.resume().catch(() => {});
  return ac;
}

function tone(freq, at, dur, { type = 'sine', gain = 0.12, slideTo = null } = {}) {
  const a = audio();
  if (!a) return;
  const t0 = a.currentTime + at;
  const o = a.createOscillator();
  const g = a.createGain();
  o.type = type;
  o.frequency.setValueAtTime(freq, t0);
  if (slideTo) o.frequency.exponentialRampToValueAtTime(slideTo, t0 + dur);
  g.gain.setValueAtTime(0.0001, t0);
  g.gain.exponentialRampToValueAtTime(gain, t0 + 0.012);
  g.gain.exponentialRampToValueAtTime(0.0001, t0 + dur);
  o.connect(g).connect(a.destination);
  o.start(t0);
  o.stop(t0 + dur + 0.05);
}

export const sfx = {
  muted: false,
  unlock() { audio(); },       // call from a tap so iOS allows audio later
  pickup(value = 1) {
    if (this.muted) return;
    const notes = [880, 1108.7, 1318.5, 1760, 2217.5];
    const n = value >= 50 ? 5 : value >= 10 ? 4 : value >= 5 ? 3 : 2;
    for (let i = 0; i < n; i++) tone(notes[i], i * 0.07, 0.28, { type: 'triangle', gain: 0.1 });
  },
  drop() {
    if (this.muted) return;
    tone(320, 0, 0.2, { gain: 0.2, slideTo: 80 });
    tone(640, 0.01, 0.08, { type: 'triangle', gain: 0.05 });
  },
  ping() {
    if (this.muted) return;
    tone(1568, 0, 0.12, { gain: 0.06 });
    tone(2093, 0.09, 0.16, { gain: 0.05 });
  },
  release(points = 10) {
    if (this.muted) return;
    const notes = [523.3, 659.3, 784, 1046.5, 1318.5, 1568];
    const n = Math.min(notes.length, 3 + Math.floor(points / 25));
    for (let i = 0; i < n; i++) tone(notes[i], i * 0.08, 0.3, { type: 'triangle', gain: 0.09 });
    tone(2093, n * 0.08, 0.5, { gain: 0.05 });
  },
  error() {
    if (this.muted) return;
    tone(220, 0, 0.12, { type: 'square', gain: 0.04 });
    tone(165, 0.14, 0.16, { type: 'square', gain: 0.04 });
  },
};
