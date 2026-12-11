<?php
/** Challenge actions: answer (→ short-lived collection authorization) and creator removal. */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

function action_challenge_answer(array $in, Ctx $ctx): array
{
    $pid = $ctx->pid();
    $id = resolve_entity_id($in);
    $fix = isset($in['lat'], $in['lng']) ? read_fix($in) : null;

    return tx(function (PDO $pdo) use ($pid, $id, $in, $fix) {
        $item = find_entity_row($pdo, $id);
        if ($item['state'] !== 'world') throw new ApiError('That is not lying around to be won right now.', 409, 'gone');
        $c = active_challenge($pdo, $id) ?? throw new ApiError('There is no challenge on that.', 404, 'no_challenge');
        if ($c['created_by'] !== null && (int)$c['created_by'] === $pid) throw new ApiError("You set this challenge, so you can't solve it.", 403, 'own_challenge');

        if ($a = valid_authorization($pdo, $c, $item, $pid)) {
            return ['solved' => true, 'authorization' => ['expiresAt' => (int)$a['expires_at']], 'message' => 'Already solved. Go collect it!'];
        }

        $L = CHALLENGE_LIMITS;
        $st = $pdo->prepare('SELECT COUNT(*) FROM challenge_attempts WHERE player_id = ? AND challenge_id = ? AND at > ?');
        $st->execute([$pid, $c['id'], now() - $L['attemptWindowS']]);
        $recent = (int)$st->fetchColumn();
        $st = $pdo->prepare('SELECT COUNT(*) FROM challenge_attempts WHERE player_id = ? AND at > ?');
        $st->execute([$pid, now() - 3600]);
        if ($recent >= $L['attemptsPerWindow'] || (int)$st->fetchColumn() >= $L['playerAttemptsPerHour']) {
            throw new ApiError('Too many guesses. Take a break and try again in a few minutes.', 429, 'too_many_attempts', ['retryAfterS' => $L['attemptWindowS']]);
        }
        if ($c['type'] === 'location' && !$fix) throw new ApiError('Location challenges need your current position.', 400, 'bad_location');

        $ok = challenge_type($c['type'])->check(jdec($c['public_json']), jdec($c['private_json']), $in, $fix);
        $pdo->prepare('INSERT INTO challenge_attempts (challenge_id, player_id, success, at) VALUES (?, ?, ?, ?)')->execute([$c['id'], $pid, $ok ? 1 : 0, now()]);
        $pdo->prepare('UPDATE challenges SET attempts = attempts + 1 WHERE id = ?')->execute([$c['id']]);
        if (!$ok) {
            $left = $L['attemptsPerWindow'] - $recent - 1;
            $msg = $c['type'] === 'location' ? "You're not at the place yet." : 'Not quite.';
            return ['solved' => false, 'attemptsLeft' => max(0, $left), 'message' => $msg];
        }
        // Bound to this player, challenge version and entity revision; reserves nothing.
        $exp = now() + $L['authorizationTtlS'];
        $pdo->prepare('INSERT INTO challenge_authorizations (challenge_id, challenge_version, item_id, item_revision, player_id, created_at, expires_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$c['id'], $c['version'], $id, $item['revision'], $pid, now(), $exp]);
        record_event($pdo, 'challenge.solved', $id, $pid, ['challengeId' => (int)$c['id']]);
        return ['solved' => true, 'authorization' => ['expiresAt' => $exp], 'message' => 'Solved! Now collect it before someone else does.'];
    });
}

function action_challenge_remove(array $in, Ctx $ctx): array
{
    $pid = $ctx->pid();
    $id = resolve_entity_id($in);
    tx(function (PDO $pdo) use ($pid, $id) {
        $c = active_challenge($pdo, $id) ?? throw new ApiError('There is no challenge on that.', 404, 'no_challenge');
        if ($c['created_by'] === null || (int)$c['created_by'] !== $pid) throw new ApiError('Only the person who set a challenge can remove it.', 403, 'not_owner');
        $pdo->prepare("UPDATE challenges SET status = 'removed' WHERE id = ?")->execute([$c['id']]);
        $pdo->prepare('UPDATE items SET revision = revision + 1 WHERE id = ?')->execute([$id]);
        record_event($pdo, 'challenge.removed', $id, $pid, ['challengeId' => (int)$c['id']]);
    });
    return ['removed' => true];
}
