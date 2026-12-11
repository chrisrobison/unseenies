<?php
/** Social actions: follow, unfollow, feed, ledger, report. */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

function action_follow(array $in, Ctx $ctx): array
{
    $pid = $ctx->pid();
    $id = resolve_entity_id($in);
    tx(function (PDO $pdo) use ($pid, $id) {
        $item = find_entity_row($pdo, $id);
        if (!can_follow($pdo, $id, $pid, $item)) throw new ApiError('Discover it first. Get close to it or open it from your radar.', 403, 'not_discovered');
        $st = $pdo->prepare('INSERT OR IGNORE INTO entity_followers (item_id, player_id, created_at) VALUES (?, ?, ?)');
        $st->execute([$id, $pid, now()]);
        if ($st->rowCount()) record_event($pdo, 'entity.followed', $id, $pid);
    });
    return ['following' => true];
}

function action_unfollow(array $in, Ctx $ctx): array
{
    db()->prepare('DELETE FROM entity_followers WHERE item_id = ? AND player_id = ?')->execute([resolve_entity_id($in), $ctx->pid()]);
    return ['following' => false];
}

function action_feed(array $in, Ctx $ctx): array
{
    $pdo = db();
    $pid = $ctx->pid();
    $before = int_in($in, 'before', PHP_INT_MAX);
    $st = $pdo->prepare('SELECT f.*, i.name, i.appearance, i.type, i.category FROM activity_feed f LEFT JOIN items i ON i.id = f.item_id
                          WHERE f.player_id = ? AND f.id < ? ORDER BY f.id DESC LIMIT 50');
    $st->execute([$pid, $before]);
    $feed = array_map(fn($r) => [
        'id' => (int)$r['id'], 'kind' => $r['kind'], 'text' => $r['text'], 'at' => (int)$r['created_at'],
        'entity' => $r['item_id'] ? ['id' => (int)$r['item_id'], 'code' => item_code((int)$r['item_id']), 'appearance' => $r['appearance'] ?? $r['type'], 'category' => $r['category'], 'name' => $r['name']] : null,
    ], $st->fetchAll());

    $st = $pdo->prepare('SELECT i.*, p.name AS by_name FROM entity_followers f JOIN items i ON i.id = f.item_id LEFT JOIN players p ON p.id = i.dropped_by
                          WHERE f.player_id = ? AND i.removed_at IS NULL ORDER BY f.created_at DESC LIMIT 100');
    $st->execute([$pid]);
    $rows = $st->fetchAll();
    $ann = entity_annotations($pdo, array_map(fn($r) => (int)$r['id'], $rows), $pid);
    $following = array_map(function ($r) use ($pid, $ann) {
        $s = entity_summary($r, $pid, null, $ann[(int)$r['id']]);
        unset($s['lat'], $s['lng'], $s['acc'], $s['heading']);
        return $s;
    }, $rows);
    return ['feed' => $feed, 'following' => $following];
}

function action_ledger(array $in, Ctx $ctx): array
{
    $before = int_in($in, 'before', PHP_INT_MAX);
    $st = db()->prepare('SELECT l.*, i.name, i.appearance, i.type FROM point_ledger l LEFT JOIN items i ON i.id = l.entity_id
                          WHERE l.player_id = ? AND l.id < ? ORDER BY l.id DESC LIMIT 50');
    $st->execute([$ctx->pid(), $before]);
    return ['stats' => player_stats($ctx->pid()), 'entries' => array_map(function ($r) {
        $meta = jdec($r['meta_json']);
        return [
            'id' => (int)$r['id'], 'amount' => (int)$r['amount'], 'xp' => (int)$r['xp'], 'reason' => $r['reason'],
            'label' => $meta['label'] ?? (LEDGER_LABELS[$r['reason']] ?? $r['reason']), 'balanceAfter' => (int)$r['balance_after'],
            'nominal' => $meta['nominal'] ?? (int)$r['amount'], 'capped' => !empty($meta['capped']), 'at' => (int)$r['created_at'],
            'entity' => $r['entity_id'] ? ['id' => (int)$r['entity_id'], 'code' => item_code((int)$r['entity_id']), 'name' => entity_display_name($r), 'appearance' => $r['appearance'] ?? $r['type']] : null,
        ];
    }, $st->fetchAll())];
}

const REPORT_REASONS = ['unsafe_location' => 'Unsafe or inaccessible location', 'inappropriate' => 'Inappropriate content', 'impossible_challenge' => 'Impossible or broken challenge', 'other' => 'Something else'];

function action_report(array $in, Ctx $ctx): array
{
    $pid = $ctx->pid();
    $id = resolve_entity_id($in);
    $reason = (string)($in['reason'] ?? '');
    if (!isset(REPORT_REASONS[$reason])) throw new ApiError('Pick a reason.', 400, 'bad_reason');
    $note = text_in($in['note'] ?? null, 280, true);

    return tx(function (PDO $pdo) use ($pid, $id, $reason, $note) {
        $item = find_entity_row($pdo, $id);
        if (!can_follow($pdo, $id, $pid, $item)) throw new ApiError('You can only report things you have come across.', 403, 'not_discovered');
        $c = active_challenge($pdo, $id);
        $st = $pdo->prepare('INSERT OR IGNORE INTO reports (player_id, item_id, challenge_id, reason, note, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        $st->execute([$pid, $id, $c ? (int)$c['id'] : null, $reason, $note, now()]);
        if (!$st->rowCount()) return ['reported' => true, 'message' => 'You already reported this. Thanks!'];
        record_event($pdo, 'entity.reported', $id, $pid, ['reason' => $reason]);

        $count = function (string $r, ?int $challengeId = null) use ($pdo, $id) {
            $sql = 'SELECT COUNT(DISTINCT player_id) FROM reports WHERE item_id = ? AND reason = ? AND resolved_at IS NULL' . ($challengeId ? ' AND challenge_id = ' . $challengeId : '');
            $s = $pdo->prepare($sql); $s->execute([$id, $r]); return (int)$s->fetchColumn();
        };
        $action = null;
        // Recovery for broken puzzles: enough independent reports switch the challenge off.
        if ($c && $reason === 'impossible_challenge' && $count('impossible_challenge', (int)$c['id']) >= CHALLENGE_LIMITS['reportDisableThreshold']) {
            $pdo->prepare("UPDATE challenges SET status = 'disabled' WHERE id = ?")->execute([$c['id']]);
            $pdo->prepare('UPDATE items SET revision = revision + 1 WHERE id = ?')->execute([$id]);
            $action = 'challenge_disabled';
        }
        // Unsafe or inappropriate: hide from discovery until an admin reviews it.
        if (in_array($reason, ['unsafe_location', 'inappropriate'], true) && $item['hidden_at'] === null
            && $count('unsafe_location') + $count('inappropriate') >= ANTI_ABUSE['reportHideThreshold']) {
            $pdo->prepare('UPDATE items SET hidden_at = ?, revision = revision + 1 WHERE id = ?')->execute([now(), $id]);
            $action = 'hidden';
        }
        return ['reported' => true, 'action' => $action, 'message' => 'Thanks. Reports help keep the game safe.'];
    });
}
