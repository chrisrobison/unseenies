<?php
/** World actions: hello, nearby, entity (passport), inventory, rename. */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

function action_hello(array $in, Ctx $ctx): array
{
    $token = null;
    $isNew = false;
    if (!$ctx->player) {
        // A recovery attempt with an unknown code must never silently mint a new account.
        if (!empty($in['restore'])) throw new ApiError('That recovery code was not recognised.', 404, 'restore_failed');
        [$ctx->player, $token] = create_player($ctx->ip);
        $isNew = true;
    }
    db()->prepare('UPDATE players SET last_seen = ? WHERE id = ?')->execute([now(), $ctx->pid()]);
    return [
        'token'  => $token,   // only ever sent once, at creation
        'isNew'  => $isNew,
        'player' => player_summary($ctx->player),
        'config' => public_config(),
    ];
}

/** Public configuration without an account (used by the shareable passport page). */
function action_config(array $in, Ctx $ctx): array
{
    return ['config' => public_config()];
}

function action_nearby(array $in, Ctx $ctx): array
{
    $p = $ctx->player;
    $pid = $ctx->pid();
    $fix = read_fix($in);
    $radius = clamp(num($in, 'radius', 500.0), 10, ANTI_ABUSE['nearbyMaxRadiusM']);

    // Remember where the player is (anti-teleport baseline) only if the fix is plausible.
    if ($fix['acc'] <= 150 && movement_ok($p, $fix)) record_fix($pid, $fix);
    spawn_around($fix['lat'], $fix['lng']);

    $pdo = db();
    $dLat = $radius / 111320.0;
    $cosLat = max(0.01, cos(deg2rad($fix['lat'])));
    $dLng = $radius / (111320.0 * $cosLat);
    $st = $pdo->prepare("SELECT i.*, p.name AS by_name FROM items i LEFT JOIN players p ON p.id = i.dropped_by
                          WHERE i.state = 'world' AND i.removed_at IS NULL AND i.hidden_at IS NULL
                            AND i.lat BETWEEN :minLat AND :maxLat AND i.lng BETWEEN :minLng AND :maxLng
                          ORDER BY (i.lat - :lat) * (i.lat - :lat) + (i.lng - :lng) * (i.lng - :lng) * :k LIMIT 1500");
    $st->execute([':minLat' => $fix['lat'] - $dLat, ':maxLat' => $fix['lat'] + $dLat, ':minLng' => $fix['lng'] - $dLng, ':maxLng' => $fix['lng'] + $dLng,
                  ':lat' => $fix['lat'], ':lng' => $fix['lng'], ':k' => $cosLat * $cosLat]);
    $rows = [];
    foreach ($st as $r) {
        $d = haversine($fix['lat'], $fix['lng'], (float)$r['lat'], (float)$r['lng']);
        if ($d <= $radius) { $r['_d'] = $d; $rows[] = $r; }
    }
    usort($rows, fn($a, $b) => $a['_d'] <=> $b['_d']);
    $rows = array_slice($rows, 0, ANTI_ABUSE['nearbyMaxItems']);

    $near = array_filter($rows, fn($r) => $r['_d'] <= ANTI_ABUSE['encounterRadiusM']);
    if ($near) tx(function (PDO $pdo) use ($near, $pid) { foreach ($near as $r) record_encounter($pdo, (int)$r['id'], $pid, true); });

    $ann = entity_annotations($pdo, array_map(fn($r) => (int)$r['id'], $rows), $pid);
    return ['items' => array_map(fn($r) => entity_summary($r, $pid, $fix, $ann[(int)$r['id']]), $rows), 'radius' => $radius];
}

function action_entity(array $in, Ctx $ctx): array
{
    $pdo = db();
    $id = resolve_entity_id($in);
    $item = find_entity_row($pdo, $id);
    $viewer = $ctx->player;
    if ($item['removed_at'] !== null && (!$viewer || (int)$item['minted_by'] !== $ctx->pid())) throw new ApiError('That entity has been removed.', 404, 'not_found');
    $fix = null;
    if (isset($in['lat'], $in['lng'])) {
        $fix = read_fix($in);
        if ($viewer && $item['state'] === 'world') {
            $d = haversine($fix['lat'], $fix['lng'], (float)$item['lat'], (float)$item['lng']);
            if ($d <= ANTI_ABUSE['nearbyMaxRadiusM']) tx(fn(PDO $p) => record_encounter($p, $id, $ctx->pid(), $d <= ANTI_ABUSE['encounterRadiusM']));
        }
    }
    return ['entity' => entity_passport($pdo, $item, $viewer, $fix)];
}

function action_inventory(array $in, Ctx $ctx): array
{
    $pdo = db();
    $pid = $ctx->pid();
    $st = $pdo->prepare("SELECT i.*, p.name AS by_name FROM items i LEFT JOIN players p ON p.id = i.dropped_by
                          WHERE i.holder_id = ? AND i.state = 'held' ORDER BY i.legacy, i.id");
    $st->execute([$pid]);
    $rows = $st->fetchAll();
    $ann = entity_annotations($pdo, array_map(fn($r) => (int)$r['id'], $rows), $pid);
    $out = [];
    foreach ($rows as $r) {
        $e = entity_summary($r, $pid, null, $ann[(int)$r['id']]);
        $e['legacy'] = (bool)$r['legacy'];
        $e['description'] = $r['description'];
        $e['objectives'] = describe_objectives(load_objectives($pdo, (int)$r['id']));
        $c = find_contract($pdo, (int)$r['id'], $pid);
        $e['contract'] = $c ? contract_public($c, $r) : null;
        $out[] = $e;
    }
    $p = $ctx->player;
    return [
        'entities' => $out,
        'legacy' => ['freePlacementsLeft' => max(0, LEGACY['freePlacements'] - (int)$p['legacy_placed']), 'placementCost' => LEGACY['placementCost']],
    ];
}

function action_rename(array $in, Ctx $ctx): array
{
    $name = trim(preg_replace('/\s+/u', ' ', (string)($in['name'] ?? '')) ?? '');
    if (!preg_match('/^[\p{L}\p{N} ._\'-]{2,24}$/u', $name)) {
        throw new ApiError('Names are 2–24 characters: letters, numbers, spaces and . _ \' -', 400, 'bad_name');
    }
    db()->prepare('UPDATE players SET name = ? WHERE id = ?')->execute([$name, $ctx->pid()]);
    return ['player' => player_summary(find_player($ctx->pid()))];
}
