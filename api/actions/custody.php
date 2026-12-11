<?php
/** Custody actions: pickup (accept custody), release_quote, drop (release + settle), surrender. */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

function action_pickup(array $in, Ctx $ctx): array
{
    $p = $ctx->player;
    $pid = $ctx->pid();
    $fix = read_fix($in, true);
    $id = resolve_entity_id($in);
    $rev = int_in($in, 'rev');
    assert_movement($p, $fix);
    throttle($p);

    [$cid, $prevNote, $prevBy] = ctx_tx($ctx, function (PDO $pdo) use ($p, $pid, $fix, $id, $rev) {
        $item = find_entity_row($pdo, $id);
        if ($item['state'] !== 'world' || $item['removed_at'] !== null || $item['hidden_at'] !== null) {
            throw new ApiError('Too slow — someone already has that one!', 409, 'gone');
        }
        if ($rev !== null && $rev !== (int)$item['revision']) throw new ApiError('That changed since you last looked. Take another look.', 409, 'stale');
        if (active_contract_count($pid) >= ANTI_ABUSE['maxActiveContracts']) {
            throw new ApiError('You are already looking after ' . ANTI_ABUSE['maxActiveContracts'] . ' things. Release or surrender one first.', 409, 'capacity');
        }
        $d = haversine($fix['lat'], $fix['lng'], (float)$item['lat'], (float)$item['lng']);
        $limit = pickup_radius($fix['acc'], (float)($item['acc'] ?? 10));
        if ($d > $limit) throw new ApiError(sprintf("Not close enough — it's about %d m away. Get within %d m.", (int)round($d), (int)floor($limit)), 403, 'too_far');

        $challenge = active_challenge($pdo, $id);
        $challengeId = null;
        if ($challenge) {
            $auth = valid_authorization($pdo, $challenge, $item, $pid);
            if (!$auth) throw new ApiError('Solve its challenge first.', 403, 'challenge_required', ['challenge' => challenge_public($challenge)]);
            $pdo->prepare('UPDATE challenge_authorizations SET used_at = ? WHERE id = ?')->execute([now(), $auth['id']]);
            $pdo->prepare("UPDATE challenges SET status = 'completed', completed_by = ?, completed_at = ?, solves = solves + 1 WHERE id = ?")->execute([$pid, now(), $challenge['id']]);
            $challengeId = (int)$challenge['id'];
        }

        $newRev = (int)$item['revision'] + 1;
        $cid = open_contract($pdo, $item, $p, $fix, $challengeId, $newRev);
        $upd = $pdo->prepare("UPDATE items SET state = 'held', holder_id = ?, hops = hops + 1, note = NULL, revision = ? WHERE id = ? AND state = 'world' AND revision = ?");
        $upd->execute([$pid, $newRev, $id, $item['revision']]);
        if ($upd->rowCount() !== 1) throw new ApiError('Too slow — someone already has that one!', 409, 'gone');

        $g = $pdo->prepare('INSERT OR IGNORE INTO entity_guardians (item_id, player_id, first_at) VALUES (?, ?, ?)');
        $g->execute([$id, $pid, now()]);
        if ($g->rowCount() === 1) $pdo->prepare('UPDATE items SET unique_guardians = unique_guardians + 1 WHERE id = ?')->execute([$id]);
        record_encounter($pdo, $id, $pid, true);

        $ev = record_event($pdo, 'entity.collected', $id, $pid, ['contractId' => $cid, 'challengeId' => $challengeId], ['custody' => $cid, 'lat' => $fix['lat'], 'lng' => $fix['lng']]);
        if ($challengeId) record_event($pdo, 'challenge.completed', $id, $pid, ['challengeId' => $challengeId, 'type' => $challenge['type']], ['custody' => $cid]);
        fan_out($pdo, $ev, $id, 'collected', entity_display_name($item) . ' has a new guardian: ' . $p['name'] . '.', $pid);

        $by = null;
        if ($item['dropped_by'] !== null) { $s = $pdo->prepare('SELECT name FROM players WHERE id = ?'); $s->execute([$item['dropped_by']]); $by = $s->fetchColumn() ?: null; }
        return [$cid, $item['note'], $by];
    });
    record_fix($pid, $fix);

    $pdo = db();
    $item = find_entity_row($pdo, $id);
    $c = $pdo->prepare('SELECT * FROM custody_contracts WHERE id = ?');
    $c->execute([$cid]);
    $entity = entity_summary($item, $pid, null, entity_annotations($pdo, [$id], $pid)[$id]);
    $entity['description'] = $item['description'];
    $entity['objectives'] = describe_objectives(load_objectives($pdo, $id));
    return ['entity' => $entity, 'contract' => contract_public($c->fetch(), $item), 'note' => $prevNote, 'previousGuardian' => $prevBy];
}

/** The entity a player holds, or an error. */
function held_entity(PDO $pdo, int $id, int $pid): array
{
    $item = find_entity_row($pdo, $id);
    if ($item['state'] !== 'held' || (int)$item['holder_id'] !== $pid) throw new ApiError("You aren't carrying that.", 409, 'not_holding');
    return $item;
}

function action_release_quote(array $in, Ctx $ctx): array
{
    $pdo = db();
    $pid = $ctx->pid();
    $fix = read_fix($in);
    $item = held_entity($pdo, resolve_entity_id($in), $pid);
    $warnings = [];
    if ($fix['acc'] > ANTI_ABUSE['maxFixAccuracyM']) $warnings[] = 'GPS is too fuzzy to release here right now.';

    if ((int)$item['legacy']) {
        $free = LEGACY['freePlacements'] - (int)$ctx->player['legacy_placed'];
        return ['quote' => ['legacy' => true, 'met' => true, 'eligible' => false, 'components' => [], 'total' => 0,
                            'cost' => $free > 0 ? 0 : LEGACY['placementCost'], 'freePlacementsLeft' => max(0, $free)], 'warnings' => $warnings];
    }
    $c = find_contract($pdo, (int)$item['id'], $pid) ?? throw new ApiError('No active contract for that.', 409, 'no_contract');
    $s = compute_settlement($pdo, $c, $item, $fix);
    unset($s['objectives']);
    $s['estimate'] = true;   // informational — the release itself is settled by the server
    return ['quote' => $s, 'contract' => contract_public($c, $item), 'warnings' => $warnings];
}

function action_drop(array $in, Ctx $ctx): array
{
    $p = $ctx->player;
    $pid = $ctx->pid();
    $fix = read_fix($in, true);
    $id = resolve_entity_id($in);
    $diary = text_in($in['note'] ?? null, ANTI_ABUSE['noteMax'], true);
    $heading = num($in, 'heading');
    if ($heading !== null) $heading = fmod(fmod($heading, 360.0) + 360.0, 360.0);
    $challengeDef = validate_challenge($in['challenge'] ?? null, $fix);
    $follow = ($in['follow'] ?? true) !== false;

    assert_movement($p, $fix);
    throttle($p);
    assert_safe_location($fix);
    if (world_count_near(db(), $fix['lat'], $fix['lng'], ANTI_ABUSE['releaseDensityRadiusM']) >= ANTI_ABUSE['releaseDensityMax']) {
        throw new ApiError('This spot is crowded already. Find a spot a little further along.', 409, 'too_crowded');
    }

    $out = ctx_tx($ctx, function (PDO $pdo) use ($p, $pid, $fix, $id, $diary, $heading, $challengeDef, $follow) {
        $item = held_entity($pdo, $id, $pid);
        if ((int)$item['legacy']) return place_legacy($pdo, $item, $p, $fix, $diary, $heading, $challengeDef, $follow);

        $c = find_contract($pdo, $id, $pid) ?? throw new ApiError('No active contract for that.', 409, 'no_contract');
        if ((int)$c['deadline_at'] <= now()) throw new ApiError('Your custody of this has just expired.', 409, 'expired');
        $s = compute_settlement($pdo, $c, $item, $fix);
        if (!$s['met']) {
            throw new ApiError(sprintf('Not far enough yet: it has moved %s of the %s it needs. Keep going, or surrender it without a reward.',
                fmt_dist($s['effectiveM']), fmt_dist($s['minDistanceM'])), 409, 'leg_incomplete',
                ['effectiveM' => $s['effectiveM'], 'minDistanceM' => $s['minDistanceM'], 'shortfallM' => $s['shortfallM']]);
        }

        $now = now();
        $cid = (int)$c['id'];
        $eligible = $s['eligible'];
        $name = entity_display_name($item);
        $upd = $pdo->prepare("UPDATE items SET state = 'world', holder_id = NULL, lat = ?, lng = ?, acc = ?, heading = ?, note = ?,
                                     dropped_by = ?, dropped_at = ?, revision = revision + 1, traveled_m = traveled_m + ?
                               WHERE id = ? AND state = 'held' AND holder_id = ?");
        $upd->execute([$fix['lat'], $fix['lng'], $fix['acc'], $heading, $diary, $pid, $now, $eligible ? $s['effectiveM'] : 0, $id, $pid]);
        if ($upd->rowCount() !== 1) throw new ApiError("You aren't carrying that.", 409, 'not_holding');

        $ev = record_event($pdo, 'entity.released', $id, $pid, [
            'contractId' => $cid, 'effectiveM' => $s['effectiveM'], 'displacementM' => $s['displacementM'], 'minDistanceM' => $s['minDistanceM'],
            'eligible' => $eligible, 'flags' => array_column($s['flags'], 'code'), 'phase' => $s['phase'],
        ], ['custody' => $cid, 'lat' => $fix['lat'], 'lng' => $fix['lng'], 'note' => $diary]);

        $paid = award_settlement($pdo, $s, $c, $item, $ev);

        foreach ($s['objectives'] as $oid => $r) {
            $pdo->prepare("UPDATE objectives SET progress_json = ?, status = CASE WHEN ? THEN 'completed' ELSE status END,
                                  completed_at = CASE WHEN ? THEN ? ELSE completed_at END WHERE id = ?")
                ->execute([jenc($r['progress']), $r['completed'] ? 1 : 0, $r['completed'] ? 1 : 0, $now, $oid]);
            if ($r['delta'] > 0) record_event($pdo, 'objective.progressed', $id, $pid, ['objectiveId' => $oid, 'title' => $r['title'], 'delta' => round($r['delta'], 4)], ['custody' => $cid]);
            foreach ($r['milestones'] as $k => $idx) {
                $mev = record_event($pdo, 'objective.milestone_reached', $id, $pid, ['objectiveId' => $oid, 'title' => $r['title'], 'index' => $idx], ['custody' => $cid]);
                if ($k === array_key_last($r['milestones'])) {
                    $pctDone = (int)round((MILESTONE_FRACTIONS[$idx] ?? 0) * 100);
                    fan_out($pdo, $mev, $id, 'milestone', "$name reached a milestone" . ($r['type'] !== 'waypoints' && $pctDone ? " ($pctDone%)" : '') . ": {$r['title']}.", $pid);
                }
            }
            if ($r['completed']) {
                $cev = record_event($pdo, 'objective.completed', $id, $pid, ['objectiveId' => $oid, 'title' => $r['title']], ['custody' => $cid]);
                fan_out($pdo, $cev, $id, 'objective', "$name completed an objective: {$r['title']}!", $pid);
            }
        }
        if ($s['missionCompleted']) {
            $pdo->prepare('UPDATE items SET mission_completed_at = ? WHERE id = ?')->execute([$now, $id]);
            $mev = record_event($pdo, 'mission.completed', $id, $pid, [], ['custody' => $cid]);
            fan_out($pdo, $mev, $id, 'mission', "$name has completed its mission! It keeps traveling with a badge.", $pid);
        }

        $secondary = [];
        if ($eligible) {
            $pdo->prepare('UPDATE entity_guardians SET legs = legs + 1, distance_m = distance_m + ?, last_leg_at = ? WHERE item_id = ? AND player_id = ?')
                ->execute([$s['effectiveM'], $now, $id, $pid]);
            if ($s['newQualifiedGuardian']) {
                $st = $pdo->prepare('SELECT COUNT(*) FROM entity_guardians WHERE item_id = ? AND legs > 0');
                $st->execute([$id]);
                $n = (int)$st->fetchColumn();
                if (in_array($n, [5, 10, 25, 50, 100, 250, 500, 1000], true)) fan_out($pdo, $ev, $id, 'guardians', "$name has traveled with its {$n}th guardian.", $pid);
            }
            $secondary = secondary_rewards($pdo, $s, $c, $item, $ev);
            $dir = compass_label(bearing_deg((float)$c['origin_lat'], (float)$c['origin_lng'], $fix['lat'], $fix['lng']));
            fan_out($pdo, $ev, $id, 'traveled', "$name traveled " . fmt_dist($s['effectiveM']) . " $dir with {$p['name']}" . ($diary ? ": “{$diary}”" : '.'), $pid);
        }

        $awarded = array_sum(array_column($paid, 'awarded'));
        $pdo->prepare("UPDATE custody_contracts SET status = 'completed', settled_at = ?, release_lat = ?, release_lng = ?, release_acc = ?,
                              effective_m = ?, eligible = ?, points_awarded = ?, settlement_json = ? WHERE id = ?")
            ->execute([$now, $fix['lat'], $fix['lng'], $fix['acc'], $s['effectiveM'], $eligible ? 1 : 0, $awarded,
                jenc(['components' => $paid, 'flags' => $s['flags'], 'phase' => $s['phase'], 'secondary' => $secondary]), $cid]);

        if ($challengeDef) {
            attach_challenge($pdo, $id, $challengeDef, $pid);
            record_event($pdo, 'challenge.attached', $id, $pid, ['type' => $challengeDef['type']]);
        }
        if ($follow) $pdo->prepare('INSERT OR IGNORE INTO entity_followers (item_id, player_id, created_at) VALUES (?, ?, ?)')->execute([$id, $pid, $now]);

        return ['settlement' => [
            'eligible' => $eligible, 'met' => true, 'effectiveM' => $s['effectiveM'], 'displacementM' => $s['displacementM'],
            'minDistanceM' => $s['minDistanceM'], 'phase' => $s['phase'], 'flags' => $s['flags'],
            'components' => $paid, 'total' => $awarded, 'missionCompleted' => $s['missionCompleted'], 'secondary' => $secondary,
        ]];
    });
    record_fix($pid, $fix);
    $pdo = db();
    $item = find_entity_row($pdo, $id);
    return $out + ['entity' => entity_summary($item, $pid, $fix, entity_annotations($pdo, [$id], $pid)[$id])];
}

/** First placement of a v1 starter item: bounded free allowance, then a small cost. Never earns. */
function place_legacy(PDO $pdo, array $item, array $p, array $fix, ?string $diary, ?float $heading, ?array $challengeDef, bool $follow): array
{
    $pid = (int)$p['id'];
    $id = (int)$item['id'];
    $cost = (int)$p['legacy_placed'] >= LEGACY['freePlacements'] ? LEGACY['placementCost'] : 0;
    if ($cost > 0) ledger_apply($pdo, $pid, $cost, 'spend.legacy_place', "legacy_place:$id", 'spend', ['entity' => $id]);
    $pdo->prepare("UPDATE items SET legacy = 0, state = 'world', holder_id = NULL, lat = ?, lng = ?, acc = ?, heading = ?, note = ?,
                          dropped_by = ?, dropped_at = ?, revision = revision + 1 WHERE id = ?")
        ->execute([$fix['lat'], $fix['lng'], $fix['acc'], $heading, $diary, $pid, now(), $id]);
    $pdo->prepare('UPDATE players SET legacy_placed = legacy_placed + 1 WHERE id = ?')->execute([$pid]);
    record_event($pdo, 'entity.released', $id, $pid, ['legacyPlacement' => true, 'cost' => $cost], ['lat' => $fix['lat'], 'lng' => $fix['lng'], 'note' => $diary]);
    if ($challengeDef) attach_challenge($pdo, $id, $challengeDef, $pid);
    if ($follow) $pdo->prepare('INSERT OR IGNORE INTO entity_followers (item_id, player_id, created_at, auto) VALUES (?, ?, ?, 1)')->execute([$id, $pid, now()]);
    return ['settlement' => ['legacy' => true, 'eligible' => false, 'met' => true, 'cost' => $cost, 'components' => [], 'total' => 0, 'flags' => []]];
}

function action_surrender(array $in, Ctx $ctx): array
{
    $pid = $ctx->pid();
    $id = resolve_entity_id($in);
    ctx_tx($ctx, function (PDO $pdo) use ($pid, $id) {
        $item = held_entity($pdo, $id, $pid);
        if ((int)$item['legacy']) throw new ApiError('Legacy items have nowhere to go back to. Place it instead.', 409, 'legacy');
        $c = find_contract($pdo, $id, $pid) ?? throw new ApiError('No active contract for that.', 409, 'no_contract');
        surrender_contract($pdo, $c, $item);
    });
    $pdo = db();
    $item = find_entity_row($pdo, $id);
    return ['entity' => entity_summary($item, $pid, null, entity_annotations($pdo, [$id], $pid)[$id]), 'surrendered' => true];
}
