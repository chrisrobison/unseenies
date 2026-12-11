<?php
/**
 * Custody contracts: the temporary responsibility a player takes on when they collect something.
 * Opening, expiring, surrendering, and the bounded maintenance pass that runs on every request.
 */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

function custody_policy_key(?string $key): string
{
    return isset(CUSTODY_POLICIES[$key ?? '']) ? $key : 'neighborhood';
}

/** Frozen copy of the rules a contract was accepted under. Later config changes don't affect it. */
function policy_snapshot(string $key): array
{
    $key = custody_policy_key($key);
    return ['key' => $key, 'custody' => CUSTODY_POLICIES[$key], 'reward' => REWARD_POLICY];
}

function open_contract(PDO $pdo, array $item, array $player, array $fix, ?int $challengeId, int $newRevision): int
{
    $now = now();
    $snap = policy_snapshot($item['custody_policy']);
    $pid = (int)$player['id'];
    $flags = [];
    if ($item['dropped_by'] !== null && (int)$item['dropped_by'] === $pid && $item['dropped_at'] !== null
        && $now - (int)$item['dropped_at'] < ANTI_ABUSE['selfRepickupCooldownS']) {
        $flags[] = 'self_repickup';
    }
    $prevContract = null;
    if ($item['dropped_by'] !== null) {
        $st = $pdo->prepare("SELECT id FROM custody_contracts WHERE item_id = ? AND guardian_id = ? AND status = 'completed' ORDER BY id DESC LIMIT 1");
        $st->execute([$item['id'], $item['dropped_by']]);
        $prevContract = $st->fetchColumn() ?: null;
    }
    $progress = [];
    foreach (load_objectives($pdo, (int)$item['id']) as $oid => $o) $progress[$oid] = $o['progress'];

    $pdo->prepare("INSERT INTO custody_contracts (item_id, guardian_id, status, policy_key, policy_json, picked_up_at, pickup_lat, pickup_lng, pickup_acc,
                       origin_lat, origin_lng, origin_acc, min_distance_m, deadline_at, item_revision, prev_guardian_id, prev_contract_id, challenge_id,
                       flags_json, start_progress_json)
                   VALUES (?, ?, 'active', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$item['id'], $pid, $snap['key'], jenc($snap), $now, $fix['lat'], $fix['lng'], $fix['acc'],
            $item['lat'], $item['lng'], effective_accuracy((float)($item['acc'] ?? 10)), $snap['custody']['minDistanceM'],
            $now + $snap['custody']['maxDurationS'], $newRevision, $item['dropped_by'], $prevContract, $challengeId,
            jenc($flags), jenc($progress)]);
    return (int)$pdo->lastInsertId();
}

function find_contract(PDO $pdo, int $itemId, int $guardianId): ?array
{
    $st = $pdo->prepare("SELECT * FROM custody_contracts WHERE item_id = ? AND guardian_id = ? AND status = 'active'");
    $st->execute([$itemId, $guardianId]);
    return $st->fetch() ?: null;
}

/** What a guardian sees about their contract (includes the snapshot numbers the client estimates with). */
function contract_public(array $c, ?array $item = null): array
{
    $snap = jdec($c['policy_json']);
    $now = now();
    $duration = max(1, (int)$c['deadline_at'] - (int)$c['picked_up_at']);
    $fraction = clamp(($now - (int)$c['picked_up_at']) / $duration, 0, 1);
    $out = [
        'id' => (int)$c['id'], 'entityId' => (int)$c['item_id'], 'status' => $c['status'],
        'policy' => $c['policy_key'], 'policyLabel' => $snap['custody']['label'] ?? $c['policy_key'],
        'minDistanceM' => (float)$c['min_distance_m'], 'pickedUpAt' => (int)$c['picked_up_at'], 'deadlineAt' => (int)$c['deadline_at'],
        'origin' => ['lat' => (float)$c['origin_lat'], 'lng' => (float)$c['origin_lng'], 'acc' => (float)$c['origin_acc']],
        'reward' => array_intersect_key(($snap['reward'] ?? []) + REWARD_POLICY, array_flip(['transportBase', 'transportFactor', 'transportMax', 'earlyWindow', 'earlyBonus', 'lateStart', 'lateFloor', 'minCustodyS', 'expiryPenalty'])),
        'elapsedFraction' => round($fraction, 4),
        'flags' => jdec($c['flags_json']),
        'challengeRewardPending' => $c['challenge_id'] !== null,
        'legacy' => (bool)$c['legacy'],
    ];
    if ($item && $item['category'] === 'companion') $out['companionMessage'] = companion_message($fraction);
    if ($c['status'] !== 'active') {
        $out += ['settledAt' => (int)$c['settled_at'], 'pointsAwarded' => (int)$c['points_awarded'], 'eligible' => (bool)$c['eligible'], 'effectiveM' => (float)$c['effective_m']];
    }
    return $out;
}

function companion_message(float $fraction): string
{
    $msg = COMPANION_MESSAGES[0][1];
    foreach (COMPANION_MESSAGES as [$from, $text]) if ($fraction >= $from) $msg = $text;
    return $msg;
}

/**
 * Put an entity back where its contract picked it up. Never the guardian's own location, which
 * could be private or inaccessible.
 */
function return_to_origin(PDO $pdo, array $contract): void
{
    $pdo->prepare("UPDATE items SET state = 'world', holder_id = NULL, lat = ?, lng = ?, acc = ?, revision = revision + 1 WHERE id = ?")
        ->execute([$contract['origin_lat'], $contract['origin_lng'], $contract['origin_acc'], $contract['item_id']]);
    if ($contract['challenge_id'] !== null) rearm_challenge($pdo, (int)$contract['challenge_id']);
}

/** Expire one overdue contract (caller holds the transaction). Idempotent. */
function expire_contract(PDO $pdo, int $contractId): ?array
{
    $st = $pdo->prepare("SELECT * FROM custody_contracts WHERE id = ? AND status = 'active' AND deadline_at <= ?");
    $st->execute([$contractId, now()]);
    $c = $st->fetch();
    if (!$c) return null;
    $item = find_entity_row($pdo, (int)$c['item_id']);
    $penalty = (int)((jdec($c['policy_json'])['reward'] ?? REWARD_POLICY)['expiryPenalty'] ?? REWARD_POLICY['expiryPenalty']);

    $r = ledger_apply($pdo, (int)$c['guardian_id'], $penalty, 'penalty.expired', "expire:{$c['id']}", 'penalty', ['entity' => (int)$c['item_id'], 'custody' => (int)$c['id']]);
    $pdo->prepare("UPDATE custody_contracts SET status = 'expired', settled_at = ?, points_awarded = ?, eligible = 0, settlement_json = ? WHERE id = ?")
        ->execute([now(), $r['amount'], jenc(['penalty' => $r['amount'], 'nominalPenalty' => -$penalty]), $c['id']]);
    return_to_origin($pdo, $c);
    $name = entity_display_name($item);
    $ev = record_event($pdo, 'entity.custody_expired', (int)$c['item_id'], (int)$c['guardian_id'], ['contractId' => (int)$c['id'], 'penalty' => $r['amount']],
        ['custody' => (int)$c['id'], 'lat' => (float)$c['origin_lat'], 'lng' => (float)$c['origin_lng']]);
    fan_out($pdo, $ev, (int)$c['item_id'], 'returned', "$name ran out of time with its guardian and is back where it was found, waiting for someone new.", (int)$c['guardian_id']);
    notify($pdo, (int)$c['guardian_id'], (int)$c['item_id'], 'penalty',
        "Your custody of $name expired" . ($r['amount'] < 0 ? " ({$r['amount']} points)" : '') . '. It went back to where you found it.', $ev);
    return $c;
}

function surrender_contract(PDO $pdo, array $c, array $item): void
{
    $pdo->prepare("UPDATE custody_contracts SET status = 'surrendered', settled_at = ?, eligible = 0, points_awarded = 0 WHERE id = ? AND status = 'active'")
        ->execute([now(), $c['id']]);
    return_to_origin($pdo, $c);
    $ev = record_event($pdo, 'entity.surrendered', (int)$c['item_id'], (int)$c['guardian_id'], ['contractId' => (int)$c['id']],
        ['custody' => (int)$c['id'], 'lat' => (float)$c['origin_lat'], 'lng' => (float)$c['origin_lng']]);
    fan_out($pdo, $ev, (int)$c['item_id'], 'returned', entity_display_name($item) . ' is back where it was found, waiting for a new guardian.', (int)$c['guardian_id']);
}

/**
 * Bounded housekeeping on every request: the caller's own overdue contracts, then a small batch of
 * everyone else's, so expiry happens even while guardians are offline. Cron can run the same thing.
 */
function maintenance_tick(?int $playerId = null, ?int $limit = null): int
{
    $limit ??= ANTI_ABUSE['maintenanceBatch'];
    $pdo = db();
    $now = now();
    $ids = [];
    if ($playerId !== null) {
        $st = $pdo->prepare("SELECT id FROM custody_contracts WHERE guardian_id = ? AND status = 'active' AND deadline_at <= ?");
        $st->execute([$playerId, $now]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }
    $st = $pdo->prepare("SELECT id FROM custody_contracts WHERE status = 'active' AND deadline_at <= ? ORDER BY deadline_at LIMIT ?");
    $st->execute([$now, $limit]);
    $ids = array_unique(array_merge($ids, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))));
    $n = 0;
    foreach ($ids as $id) if (tx(fn(PDO $p) => expire_contract($p, $id))) $n++;

    // Occasional sweeps (at most every 10 minutes): lapse ancient unsolved challenges, prune old request logs.
    if ((int)(meta_get('last_sweep') ?? 0) < $now - 600) {
        tx(function (PDO $p) use ($now) {
            $p->prepare("UPDATE challenges SET status = 'disabled' WHERE status = 'active' AND created_at < ?")->execute([$now - CHALLENGE_LIMITS['maxAgeS']]);
            $p->prepare('DELETE FROM request_log WHERE created_at < ?')->execute([$now - 7 * 86400]);
            $p->prepare('DELETE FROM challenge_attempts WHERE at < ?')->execute([$now - 7 * 86400]);
            $p->prepare('DELETE FROM signups WHERE at < ?')->execute([$now - 86400]);
            meta_set('last_sweep', (string)$now);
        });
    }
    return $n;
}
