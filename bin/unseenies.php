<?php
/**
 * Unseenies admin CLI.
 *
 *   php bin/unseenies.php maintenance            expire overdue contracts, sweep (cron: every 5 minutes)
 *   php bin/unseenies.php stats                  economy & circulation report (JSON)
 *   php bin/unseenies.php place:add "Name" LAT LNG [RADIUS_M] [--no-spawn] [--no-safe]
 *   php bin/unseenies.php place:list
 *   php bin/unseenies.php place:remove ID
 *   php bin/unseenies.php reports                open reports
 *   php bin/unseenies.php entity:show ID|CODE
 *   php bin/unseenies.php entity:remove ID|CODE [reason]    take an entity out of the world (contracts cancelled, no penalty)
 *   php bin/unseenies.php entity:restore ID|CODE            unhide / un-remove
 *
 * Add --sim to any command to operate on the simulator database instead.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../api/bootstrap.php';

$args = array_slice($argv, 1);
$flags = array_values(array_filter($args, fn($a) => str_starts_with($a, '--')));
$args = array_values(array_filter($args, fn($a) => !str_starts_with($a, '--')));
Env::use(in_array('--sim', $flags, true) ? 'sim' : 'live', in_array('--sim', $flags, true) ? SIM_DB_PATH : DB_PATH);
$cmd = array_shift($args) ?? 'help';

function out(mixed $v): void { echo is_string($v) ? $v . "\n" : json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"; }
function entity_arg(?string $a): int
{
    if ($a === null) { fwrite(STDERR, "Which entity? (id or code)\n"); exit(1); }
    return ctype_digit($a) ? (int)$a : (item_id_from_code($a) ?? 0);
}

try {
    switch ($cmd) {
        case 'maintenance':
            $total = 0;
            do { $n = maintenance_tick(null, 200); $total += $n; } while ($n > 0);
            out("Expired $total contract(s).");
            break;

        case 'stats':
            out(economy_stats());
            break;

        case 'place:add':
            [$name, $lat, $lng] = [$args[0] ?? null, (float)($args[1] ?? 'x'), (float)($args[2] ?? 'x')];
            if (!$name || !valid_latlng($lat, $lng)) { fwrite(STDERR, "Usage: place:add \"Name\" LAT LNG [RADIUS_M]\n"); exit(1); }
            $r = (float)($args[3] ?? 20);
            tx(fn(PDO $p) => $p->prepare('INSERT INTO places (name, lat, lng, radius_m, spawn, safe, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$name, $lat, $lng, $r, in_array('--no-spawn', $flags, true) ? 0 : 1, in_array('--no-safe', $flags, true) ? 0 : 1, now()]));
            out('Added place #' . db()->lastInsertId() . " \"$name\".");
            break;

        case 'place:list':
            out(db()->query('SELECT id, name, lat, lng, radius_m, spawn, safe, active, last_spawn_at FROM places ORDER BY id')->fetchAll());
            break;

        case 'place:remove':
            db()->prepare('UPDATE places SET active = 0 WHERE id = ?')->execute([(int)($args[0] ?? 0)]);
            out('Deactivated.');
            break;

        case 'reports':
            out(db()->query("SELECT r.id, r.item_id, r.reason, r.note, r.created_at, p.name AS reporter, i.name AS entity, i.hidden_at
                               FROM reports r JOIN players p ON p.id = r.player_id JOIN items i ON i.id = r.item_id
                              WHERE r.resolved_at IS NULL ORDER BY r.id")->fetchAll());
            break;

        case 'entity:show':
            $pdo = db();
            out(entity_passport($pdo, find_entity_row($pdo, entity_arg($args[0] ?? null)), null, null));
            break;

        case 'entity:remove':
            $id = entity_arg($args[0] ?? null);
            $reason = $args[1] ?? 'moderation';
            tx(function (PDO $pdo) use ($id, $reason) {
                $item = find_entity_row($pdo, $id);
                $pdo->prepare("UPDATE custody_contracts SET status = 'cancelled', settled_at = ? WHERE item_id = ? AND status = 'active'")->execute([now(), $id]);
                $pdo->prepare("UPDATE items SET removed_at = ?, state = 'world', holder_id = NULL, revision = revision + 1 WHERE id = ?")->execute([now(), $id]);
                $pdo->prepare('UPDATE reports SET resolved_at = ?, resolution = ? WHERE item_id = ? AND resolved_at IS NULL')->execute([now(), 'removed', $id]);
                record_event($pdo, 'entity.removed', $id, null, ['reason' => $reason]);
                if ($item['holder_id']) notify($pdo, (int)$item['holder_id'], $id, 'removed', entity_display_name($item) . ' was removed by a moderator. No penalty applies.');
            });
            out("Removed entity #$id.");
            break;

        case 'entity:restore':
            $id = entity_arg($args[0] ?? null);
            tx(function (PDO $pdo) use ($id) {
                $pdo->prepare('UPDATE items SET removed_at = NULL, hidden_at = NULL, revision = revision + 1 WHERE id = ?')->execute([$id]);
                $pdo->prepare('UPDATE reports SET resolved_at = ?, resolution = ? WHERE item_id = ? AND resolved_at IS NULL')->execute([now(), 'restored', $id]);
            });
            out("Restored entity #$id.");
            break;

        default:
            $doc = file_get_contents(__FILE__);
            preg_match('#/\*\*(.*?)\*/#s', $doc, $m);
            out(trim(preg_replace('/^\s*\* ?/m', '', $m[1])));
    }
} catch (ApiError $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
