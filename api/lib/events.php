<?php
/**
 * Domain events (persisted in item_log) and activity-feed fan-out. Synchronous: events are written
 * inside the caller's transaction, so state, history, feed and ledger always commit together.
 */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

/** Event names that appear in an entity's public journey. */
const JOURNEY_EVENTS = [
    'entity.created', 'entity.spawned', 'entity.collected', 'entity.released', 'entity.surrendered',
    'entity.custody_expired', 'challenge.completed', 'objective.progressed', 'objective.milestone_reached',
    'objective.completed', 'mission.completed', 'entity.parented', 'entity.removed',
];

function record_event(PDO $pdo, string $type, ?int $itemId, ?int $playerId, array $meta = [], array $opts = []): int
{
    $pdo->prepare('INSERT INTO item_log (event, item_id, player_id, custody_id, lat, lng, note, meta_json, at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$type, $itemId, $playerId, $opts['custody'] ?? null, $opts['lat'] ?? null, $opts['lng'] ?? null,
            $opts['note'] ?? null, $meta ? jenc($meta) : null, now()]);
    return (int)$pdo->lastInsertId();
}

/**
 * Write a feed entry for everyone following the entity (and any extra recipients), except the actor.
 * Bounded so one popular entity can't make a single request unboundedly expensive.
 */
function fan_out(PDO $pdo, int $eventId, int $itemId, string $kind, string $text, ?int $actorId, array $extra = []): void
{
    $st = $pdo->prepare('SELECT player_id FROM entity_followers WHERE item_id = ? LIMIT 1000');
    $st->execute([$itemId]);
    $recipients = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    foreach ($extra as $pid) if ($pid !== null) $recipients[] = (int)$pid;
    $recipients = array_unique($recipients);
    $ins = $pdo->prepare('INSERT INTO activity_feed (player_id, event_id, item_id, kind, text, created_at) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($recipients as $pid) {
        if ($pid === $actorId) continue;
        $ins->execute([$pid, $eventId, $itemId, $kind, $text, now()]);
    }
}

/** A personal feed line (e.g. "you earned a rediscovery bonus"). */
function notify(PDO $pdo, int $playerId, ?int $itemId, string $kind, string $text, ?int $eventId = null): void
{
    $pdo->prepare('INSERT INTO activity_feed (player_id, event_id, item_id, kind, text, created_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$playerId, $eventId, $itemId, $kind, $text, now()]);
}

function entity_display_name(array $item): string
{
    if (!empty($item['name'])) return $item['name'];
    $label = ENTITY_APPEARANCES[$item['appearance'] ?? $item['type']]['label'] ?? 'Mystery object';
    return (preg_match('/^[AEIOU]/i', $label) ? 'An ' : 'A ') . $label;
}
