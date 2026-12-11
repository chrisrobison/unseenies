// Client-side ESTIMATES only. Numbers come from the contract's server-provided policy snapshot;
// the server recomputes everything authoritatively when you actually release.
import { distance } from './geo.js';
import { app, now } from './state.js';

export function transportEstimate(contract, pos) {
  if (!contract || !pos) return null;
  const rp = contract.reward;
  const minAcc = app.cfg?.limits?.minAssumedAccuracyM ?? 5;
  const displacement = distance(contract.origin, pos);
  const effective = Math.max(0, displacement - Math.max(contract.origin.acc, minAcc) - Math.max(pos.rawAcc ?? pos.acc, pos.acc, minAcc));
  const met = effective >= contract.minDistanceM;
  const duration = Math.max(1, contract.deadlineAt - contract.pickedUpAt);
  const fraction = Math.min(1, Math.max(0, (now() - contract.pickedUpAt) / duration));
  let transport = 0, early = 0, phase = 'normal';
  if (met) {
    const base = Math.min(rp.transportMax, Math.floor(rp.transportBase + rp.transportFactor * Math.log2(Math.max(1, effective / contract.minDistanceM))));
    let mult = 1;
    if (fraction < rp.earlyWindow) phase = 'early';
    else if (fraction > rp.lateStart) { phase = 'late'; mult = Math.max(rp.lateFloor, 1 - ((fraction - rp.lateStart) / (1 - rp.lateStart)) * (1 - rp.lateFloor)); }
    transport = Math.floor(base * mult);
    if (phase === 'early') early = Math.floor(transport * rp.earlyBonus);
  }
  return { displacement, effective, met, transport, early, total: transport + early, phase, fraction,
           remaining: contract.deadlineAt - now(), progress: Math.min(1, effective / contract.minDistanceM) };
}

export function companionMessage(fraction) {
  const msgs = app.cfg?.companionMessages || [];
  let m = msgs[0]?.[1] || '';
  for (const [from, text] of msgs) if (fraction >= from) m = text;
  return m;
}

export function levelProgress(p) {
  const span = Math.max(1, p.nextLevelXp - p.levelXp);
  return Math.min(1, (p.xp - p.levelXp) / span);
}
