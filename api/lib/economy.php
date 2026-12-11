<?php
/**
 * The economy: the ONLY place points and XP change.
 *
 * - ledger_apply() writes one append-only ledger row and updates the balance in the caller's
 *   transaction. Its idempotency key is UNIQUE, so replays are no-ops.
 * - compute_settlement() is a pure-ish calculation (reads only) used both for release quotes and
 *   for the authoritative settlement inside the release transaction.
 */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

const LEDGER_LABELS = [
    'transport'          => 'Transport leg',
    'early'              => 'Early release bonus',
    'objective'          => 'Mission progress',
    'milestone'          => 'Milestone reached',
    'objective_complete' => 'Objective completed',
    'mission'            => 'Mission completed',
    'challenge'          => 'Solved a challenge',
    'creator_bonus'      => 'Creator bonus',
    'rediscovery_bonus'  => 'Rediscovery bonus',
    'penalty.expired'    => 'Custody expired',
    'spend.create'       => 'Created an entity',
    'spend.legacy_place' => 'Placed a legacy item',
    'sim.grant'          => 'Simulator grant',
    'test.grant'         => 'Test grant',
];

/**
 * @param string $kind earn | spend | penalty | grant
 *   earn:    subject to the daily cap; XP rises by the amount actually earned
 *   spend:   fails (rolling back the caller's transaction) if the balance is too low
 *   penalty: clamps at zero; XP never decreases
 *   grant:   sim/test only; no XP
 */
function ledger_apply(PDO $pdo, int $pid, int $amount, string $reason, string $key, string $kind, array $ctx = []): array
{
    $st = $pdo->prepare('SELECT * FROM point_ledger WHERE idempotency_key = ?');
    $st->execute([$key]);
    if ($row = $st->fetch()) {
        return ['amount' => (int)$row['amount'], 'xp' => (int)$row['xp'], 'duplicate' => true, 'balance' => (int)$row['balance_after']];
    }

    $st = $pdo->prepare('SELECT points FROM players WHERE id = ?');
    $st->execute([$pid]);
    $points = (int)$st->fetchColumn();
    $nominal = $amount;
    $capped = false;
    $xp = 0;

    switch ($kind) {
        case 'earn':
            $amount = max(0, $amount);
            $room = max(0, ECONOMY['dailyEarnCap'] - points_earned_since($pdo, $pid, now() - 86400));
            if ($amount > $room) { $amount = $room; $capped = true; }
            $xp = $amount;
            break;
        case 'spend':
            $amount = -abs($amount);
            if ($points + $amount < 0) {
                throw new ApiError(sprintf('That costs %d points; you have %d.', -$amount, $points), 402, 'insufficient_points',
                    ['cost' => -$amount, 'balance' => $points]);
            }
            break;
        case 'penalty':
            $amount = -min($points, abs($amount));
            break;
        case 'grant':
            break;
        default:
            throw new LogicException("Unknown ledger kind $kind");
    }

    $upd = $pdo->prepare('UPDATE players SET points = points + ?, xp = xp + ? WHERE id = ? AND points + ? >= 0');
    $upd->execute([$amount, $xp, $pid, $amount]);
    if ($upd->rowCount() !== 1) throw new ApiError('Not enough points.', 402, 'insufficient_points');
    $balance = $points + $amount;

    $eventType = match ($kind) { 'spend' => 'player.points_spent', 'penalty' => 'player.points_penalized', default => 'player.points_earned' };
    $eventId = record_event($pdo, $eventType, $ctx['entity'] ?? null, $pid,
        ['amount' => $amount, 'nominal' => $nominal, 'reason' => $reason, 'capped' => $capped], ['custody' => $ctx['custody'] ?? null]);

    $pdo->prepare('INSERT INTO point_ledger (player_id, amount, xp, reason, entity_id, custody_id, event_id, idempotency_key, balance_after, meta_json, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$pid, $amount, $xp, $reason, $ctx['entity'] ?? null, $ctx['custody'] ?? null, $ctx['event'] ?? $eventId, $key, $balance,
            jenc(['nominal' => $nominal, 'capped' => $capped] + ($ctx['meta'] ?? [])), now()]);

    return ['amount' => $amount, 'xp' => $xp, 'nominal' => $nominal, 'capped' => $capped, 'duplicate' => false, 'balance' => $balance];
}

function points_earned_since(PDO $pdo, int $pid, int $since): int
{
    $st = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM point_ledger WHERE player_id = ? AND amount > 0 AND created_at > ? AND reason NOT LIKE 'sim.%' AND reason NOT LIKE 'test.%'");
    $st->execute([$pid, $since]);
    return (int)$st->fetchColumn();
}

// ---------------------------------------------------------------------------
// Formulas
// ---------------------------------------------------------------------------

/** Diminishing returns: doubling the distance adds `transportFactor` points, capped. */
function transport_points(array $rp, float $effective, float $minimum): int
{
    $ratio = max(1.0, $effective / max(1.0, $minimum));
    return (int)min($rp['transportMax'], floor($rp['transportBase'] + $rp['transportFactor'] * log($ratio, 2)));
}

/** Where in the custody period a release falls, and what that does to the transport reward. */
function custody_timing(array $rp, float $fraction): array
{
    if ($fraction < $rp['earlyWindow']) return ['phase' => 'early', 'multiplier' => 1.0];
    if ($fraction <= $rp['lateStart']) return ['phase' => 'normal', 'multiplier' => 1.0];
    $t = ($fraction - $rp['lateStart']) / max(0.0001, 1 - $rp['lateStart']);
    return ['phase' => 'late', 'multiplier' => max($rp['lateFloor'], 1 - $t * (1 - $rp['lateFloor']))];
}

function effective_accuracy(float $acc): float
{
    return max(ANTI_ABUSE['minAssumedAccuracyM'], $acc);
}

// ---------------------------------------------------------------------------
// Settlement
// ---------------------------------------------------------------------------

/**
 * Work out everything a release would earn. Reads only; safe for quotes. The release transaction
 * calls it again under the write lock and applies the result.
 */
function compute_settlement(PDO $pdo, array $contract, array $item, array $fix): array
{
    $now = now();
    $snap = jdec($contract['policy_json']);
    $rp = ($snap['reward'] ?? []) + REWARD_POLICY;   // snapshot wins; config fills gaps from older snapshots
    $originAcc = effective_accuracy((float)$contract['origin_acc']);
    $releaseAcc = effective_accuracy($fix['acc']);
    $displacement = haversine((float)$contract['origin_lat'], (float)$contract['origin_lng'], $fix['lat'], $fix['lng']);
    $effective = max(0.0, $displacement - $originAcc - $releaseAcc);
    $minimum = (float)$contract['min_distance_m'];
    $met = $effective >= $minimum;
    $duration = max(1, (int)$contract['deadline_at'] - (int)$contract['picked_up_at']);
    $elapsed = max(0, $now - (int)$contract['picked_up_at']);
    $fraction = clamp($elapsed / $duration, 0, 1);
    $timing = custody_timing($rp, $fraction);
    $guardianId = (int)$contract['guardian_id'];

    $result = [
        'met' => $met, 'eligible' => false, 'displacementM' => round($displacement, 1), 'effectiveM' => round($effective, 1),
        'minDistanceM' => $minimum, 'shortfallM' => $met ? 0 : round($minimum - $effective, 1),
        'originAccuracyM' => $originAcc, 'releaseAccuracyM' => $releaseAcc,
        'elapsedFraction' => round($fraction, 4), 'phase' => $timing['phase'],
        'flags' => [], 'components' => [], 'total' => 0, 'objectives' => [], 'missionCompleted' => false,
        'newQualifiedGuardian' => false, 'objectivePoints' => 0,
    ];
    if (!$met) return $result;

    // --- anti-abuse flags (a flagged leg still moves the entity but earns nothing) ---
    $flags = [];
    if ($elapsed < $rp['minCustodyS']) {
        $flags[] = ['code' => 'too_quick', 'text' => 'Released less than ' . (int)$rp['minCustodyS'] . ' seconds after pickup.'];
    }
    if (in_array('self_repickup', jdec($contract['flags_json']), true)) {
        $flags[] = ['code' => 'self_repickup', 'text' => 'You released this yourself less than a day before collecting it again.'];
    }
    if ($contract['prev_guardian_id'] !== null && (int)$contract['prev_guardian_id'] !== $guardianId
        && pair_handoffs($pdo, $guardianId, (int)$contract['prev_guardian_id']) >= ANTI_ABUSE['pairLimit']) {
        $flags[] = ['code' => 'pair_limit', 'text' => 'Too many recent hand-offs between the same two players.'];
    }
    $revisit = recently_released_near($pdo, (int)$item['id'], $fix);

    // --- objectives ---
    $st = $pdo->prepare('SELECT 1 FROM entity_guardians WHERE item_id = ? AND player_id = ? AND legs > 0');
    $st->execute([$item['id'], $guardianId]);
    $newQualified = !$st->fetchColumn();
    $st = $pdo->prepare('SELECT COUNT(*) FROM entity_guardians WHERE item_id = ? AND legs > 0');
    $st->execute([$item['id']]);
    $qualifiedCount = (int)$st->fetchColumn() + ($newQualified ? 1 : 0);
    $objectives = load_objectives($pdo, (int)$item['id']);
    $leg = [
        'from' => ['lat' => (float)$contract['origin_lat'], 'lng' => (float)$contract['origin_lng'], 'acc' => $originAcc],
        'to' => ['lat' => $fix['lat'], 'lng' => $fix['lng'], 'acc' => $releaseAcc],
        'effectiveM' => $effective, 'displacementM' => $displacement, 'guardianId' => $guardianId,
        'newQualifiedGuardian' => $newQualified, 'qualifiedGuardians' => $qualifiedCount,
    ];
    $evaluated = evaluate_objectives($objectives, $leg);

    // Returning to a recent spot is suspicious, unless it's exactly what a mission asked for.
    if ($revisit) {
        $purposeful = false;
        foreach ($evaluated as $r) {
            if (in_array($r['type'], ['homecoming', 'waypoints'], true) && ($r['completed'] || $r['milestones'])) $purposeful = true;
        }
        if (!$purposeful) $flags[] = ['code' => 'revisit', 'text' => 'This entity was released near here very recently.'];
    }

    $result['flags'] = $flags;
    if ($flags) return $result;

    // --- reward components ---
    $result['eligible'] = true;
    $result['newQualifiedGuardian'] = $newQualified;
    $components = [];
    $base = transport_points($rp, $effective, $minimum);
    $transport = (int)floor($base * $timing['multiplier']);
    $components[] = ['key' => 'transport', 'label' => 'Transport · ' . fmt_dist($effective), 'points' => $transport];
    if ($timing['phase'] === 'early') {
        $components[] = ['key' => 'early', 'label' => 'Early release bonus', 'points' => (int)floor($transport * $rp['earlyBonus'])];
    }

    $objectivePts = 0;
    $active = array_filter($objectives, fn($o) => $o['status'] === 'active');
    $remaining = count($active);
    $scales = [];
    foreach ($evaluated as $oid => $r) {
        $scales[$oid] = $scale = objective_reward_scale($objectives[$oid]);
        $objectivePts += (int)floor(min(1.0, $r['delta'] / $rp['objectiveFullCreditFraction']) * $rp['objectiveMaxPerLeg'] * $scale);
        // Every crossed milestone is recorded, but one leg pays for at most `milestonesPerLeg` (the highest).
        foreach (array_slice($r['milestones'], -max(1, (int)$rp['milestonesPerLeg'])) as $idx) {
            $components[] = ['key' => 'milestone', 'label' => 'Milestone · ' . $r['title'], 'points' => (int)round($rp['milestone'] * $scale), 'ref' => "$oid:$idx"];
        }
        if ($r['completed']) $remaining--;
    }
    $objectivePts = min((int)$rp['objectiveMaxPerLeg'], $objectivePts);
    if ($objectivePts > 0) array_splice($components, 1, 0, [['key' => 'objective', 'label' => 'Mission progress', 'points' => $objectivePts]]);
    // Each objective completion pays a milestone reward, except the one that finishes the whole
    // mission, which pays the (larger) mission reward instead.
    $missionDone = $active && $remaining === 0 && $item['mission_completed_at'] === null;
    $completedNow = array_keys(array_filter($evaluated, fn($r) => $r['completed']));
    $finalOid = $missionDone ? end($completedNow) : null;
    foreach ($completedNow as $oid) {
        if ($oid === $finalOid) continue;
        $components[] = ['key' => 'objective_complete', 'label' => 'Objective completed · ' . $evaluated[$oid]['title'], 'points' => (int)round($rp['milestone'] * $scales[$oid]), 'ref' => (string)$oid];
    }
    if ($missionDone) {
        // The mission reward scales with the whole mission: the biggest objective sets the size.
        $missionScale = max(array_map('objective_reward_scale', $objectives));
        $components[] = ['key' => 'mission', 'label' => 'Mission completed!', 'points' => (int)round($rp['missionComplete'] * $missionScale)];
    }
    if ($contract['challenge_id'] !== null) {
        $components[] = ['key' => 'challenge', 'label' => 'Solved the collection challenge', 'points' => (int)$rp['challengeSolved'], 'ref' => (string)$contract['challenge_id']];
    }

    $result['components'] = $components;
    $result['total'] = array_sum(array_column($components, 'points'));
    $result['objectives'] = $evaluated;
    $result['objectivePoints'] = $objectivePts;
    $result['missionCompleted'] = $missionDone;
    return $result;
}

/** Rewarded hand-offs between two players (either direction) inside the window. */
function pair_handoffs(PDO $pdo, int $a, int $b): int
{
    $st = $pdo->prepare("SELECT COUNT(*) FROM custody_contracts
                          WHERE status = 'completed' AND eligible = 1 AND settled_at > ?
                            AND ((guardian_id = ? AND prev_guardian_id = ?) OR (guardian_id = ? AND prev_guardian_id = ?))");
    $st->execute([now() - ANTI_ABUSE['pairWindowS'], $a, $b, $b, $a]);
    return (int)$st->fetchColumn();
}

/** Was this entity released (or created/spawned) close to $fix recently? Stops A↔B ping-pong. */
function recently_released_near(PDO $pdo, int $itemId, array $fix): bool
{
    $st = $pdo->prepare("SELECT lat, lng FROM item_log WHERE item_id = ? AND event IN ('entity.released', 'entity.created', 'entity.spawned')
                           AND lat IS NOT NULL AND at > ? ORDER BY id DESC LIMIT ?");
    $st->execute([$itemId, now() - ANTI_ABUSE['revisitWindowS'], ANTI_ABUSE['revisitLookback']]);
    foreach ($st as $r) {
        if (haversine((float)$r['lat'], (float)$r['lng'], $fix['lat'], $fix['lng']) < ANTI_ABUSE['revisitRadiusM']) return true;
    }
    return false;
}

/**
 * Pay every component of a settlement. Keys make each award happen at most once, ever:
 * transport/early per contract, milestones per objective+index, completions per objective,
 * the mission per entity, a challenge reward per challenge.
 */
function award_settlement(PDO $pdo, array $s, array $contract, array $item, int $eventId): array
{
    $cid = (int)$contract['id'];
    $iid = (int)$item['id'];
    $pid = (int)$contract['guardian_id'];
    $paid = [];
    foreach ($s['components'] as $c) {
        $key = match ($c['key']) {
            'transport', 'early', 'objective' => "{$c['key']}:$cid",
            'milestone'          => "milestone:{$c['ref']}",
            'objective_complete' => "objective_complete:{$c['ref']}",
            'mission'            => "mission:$iid",
            'challenge'          => "challenge:{$c['ref']}",
        };
        if ($c['points'] <= 0) { $paid[] = $c + ['awarded' => 0]; continue; }
        $r = ledger_apply($pdo, $pid, $c['points'], $c['key'], $key, 'earn', ['entity' => $iid, 'custody' => $cid, 'event' => $eventId, 'meta' => ['label' => $c['label']]]);
        $paid[] = $c + ['awarded' => $r['duplicate'] ? 0 : $r['amount'], 'capped' => $r['capped'] ?? false];
    }
    return $paid;
}

/** Experimental: small passive rewards for creators and previous guardians. */
function secondary_rewards(PDO $pdo, array $s, array $contract, array $item, int $eventId): array
{
    if (!SECONDARY_REWARDS['enabled'] || !$s['eligible']) return [];
    $out = [];
    $guardian = (int)$contract['guardian_id'];
    $iid = (int)$item['id'];
    $cid = (int)$contract['id'];
    $name = entity_display_name($item);

    $creator = $item['minted_by'] !== null ? (int)$item['minted_by'] : null;
    $missionMoved = $s['objectivePoints'] > 0 || $s['missionCompleted']
        || array_filter($s['components'], fn($c) => in_array($c['key'], ['milestone', 'objective_complete'], true));
    if ($creator !== null && !(int)$item['wild'] && $creator !== $guardian && $missionMoved && bonus_room($pdo, $creator, $iid)) {
        $r = ledger_apply($pdo, $creator, SECONDARY_REWARDS['creatorBonus'], 'creator_bonus', "creator_bonus:$cid", 'earn', ['entity' => $iid, 'custody' => $cid, 'event' => $eventId]);
        if (!$r['duplicate'] && $r['amount'] > 0) {
            notify($pdo, $creator, $iid, 'reward', "+{$r['amount']} points: someone advanced the mission of your creation $name.", $eventId);
            $out[] = ['to' => 'creator', 'points' => $r['amount']];
        }
    }

    $prev = $contract['prev_guardian_id'] !== null ? (int)$contract['prev_guardian_id'] : null;
    if ($prev !== null && $prev !== $guardian && $contract['prev_contract_id'] !== null && bonus_room($pdo, $prev, $iid)) {
        $st = $pdo->prepare("SELECT eligible FROM custody_contracts WHERE id = ? AND guardian_id = ? AND status = 'completed'");
        $st->execute([$contract['prev_contract_id'], $prev]);
        if ((int)$st->fetchColumn() === 1) {
            $r = ledger_apply($pdo, $prev, SECONDARY_REWARDS['rediscoveryBonus'], 'rediscovery_bonus', "rediscovery_bonus:$cid", 'earn', ['entity' => $iid, 'custody' => $cid, 'event' => $eventId]);
            if (!$r['duplicate'] && $r['amount'] > 0) {
                notify($pdo, $prev, $iid, 'reward', "+{$r['amount']} points: $name, which you released, was found and carried onward.", $eventId);
                $out[] = ['to' => 'previous_guardian', 'points' => $r['amount']];
            }
        }
    }
    return $out;
}

function bonus_room(PDO $pdo, int $beneficiary, int $itemId): bool
{
    $since = now() - 86400;
    $st = $pdo->prepare("SELECT COUNT(*) FROM point_ledger WHERE player_id = ? AND entity_id = ? AND reason IN ('creator_bonus', 'rediscovery_bonus') AND created_at > ?");
    $st->execute([$beneficiary, $itemId, $since]);
    if ((int)$st->fetchColumn() >= SECONDARY_REWARDS['perEntityDailyCap']) return false;
    $st = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM point_ledger WHERE player_id = ? AND reason IN ('creator_bonus', 'rediscovery_bonus') AND created_at > ?");
    $st->execute([$beneficiary, $since]);
    return (int)$st->fetchColumn() < SECONDARY_REWARDS['perPlayerDailyCap'];
}
