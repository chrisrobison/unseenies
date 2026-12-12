<?php
/**
 * Entities: loading, public serializers (nearby summaries, passports), insertion and world seeding.
 */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

function find_entity_row(PDO $pdo, int $id): array
{
    $st = $pdo->prepare('SELECT * FROM items WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: throw new ApiError('That entity does not exist.', 404, 'not_found');
}

/** Accepts a numeric id or a public serial code. */
function resolve_entity_id(array $in): int
{
    $raw = $in['id'] ?? $in['code'] ?? null;
    if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) return (int)$raw;
    if (is_string($raw) && ($id = item_id_from_code($raw))) return $id;
    throw new ApiError('Which entity?', 400, 'bad_input');
}

function appearance_of(array $r): string { return $r['appearance'] ?? $r['type']; }

function policy_public(string $key): array
{
    $p = CUSTODY_POLICIES[custody_policy_key($key)];
    return ['key' => custody_policy_key($key), 'label' => $p['label'], 'minDistanceM' => $p['minDistanceM'], 'maxDurationS' => $p['maxDurationS']];
}

/**
 * Per-viewer annotations for a batch of entities, fetched with one query each rather than per row:
 * active challenge type, mission state, encounter and follow status.
 */
function entity_annotations(PDO $pdo, array $ids, ?int $viewerId): array
{
    $out = array_fill_keys($ids, ['challenge' => null, 'mission' => null, 'encountered' => false, 'metBefore' => false, 'following' => false]);
    if (!$ids) return $out;
    $in = implode(',', array_map('intval', $ids));
    foreach ($pdo->query("SELECT item_id, type FROM challenges WHERE status = 'active' AND item_id IN ($in)") as $r) {
        $out[(int)$r['item_id']]['challenge'] = ['type' => $r['type'], 'label' => CHALLENGE_TYPES[$r['type']]['label'] ?? $r['type']];
    }
    foreach ($pdo->query("SELECT item_id, COUNT(*) n, SUM(status = 'completed') done, MIN(CASE WHEN status = 'active' THEN title END) title FROM objectives WHERE item_id IN ($in) GROUP BY item_id") as $r) {
        $out[(int)$r['item_id']]['mission'] = ['objectives' => (int)$r['n'], 'completed' => (int)$r['done'], 'title' => $r['title']];
    }
    if ($viewerId !== null) {
        foreach ($pdo->query("SELECT item_id, near_at FROM entity_encounters WHERE player_id = $viewerId AND item_id IN ($in)") as $r) {
            $out[(int)$r['item_id']]['encountered'] = true;
            $out[(int)$r['item_id']]['metBefore'] = $r['near_at'] !== null && (int)$r['near_at'] < now() - 900;   // an earlier visit
        }
        foreach ($pdo->query("SELECT item_id FROM entity_followers WHERE player_id = $viewerId AND item_id IN ($in)") as $r) {
            $out[(int)$r['item_id']]['following'] = true;
        }
    }
    return $out;
}

/** Compact public view used by `nearby` and inventory lists. */
function entity_summary(array $r, ?int $viewerId, ?array $fix, array $ann = []): array
{
    $world = $r['state'] === 'world';
    $out = [
        'id' => (int)$r['id'], 'code' => item_code((int)$r['id']), 'rev' => (int)$r['revision'],
        'category' => $r['category'], 'appearance' => appearance_of($r),
        'name' => entity_display_name($r), 'named' => !empty($r['name']),
        'state' => $r['state'],
        'createdByMe' => $viewerId !== null && $r['minted_by'] !== null && (int)$r['minted_by'] === $viewerId && !(int)$r['wild'],
        'releasedByMe' => $viewerId !== null && $r['dropped_by'] !== null && (int)$r['dropped_by'] === $viewerId,
        'by' => $r['by_name'] ?? null,
        'system' => (bool)(int)$r['wild'],
        'at' => (int)($r['dropped_at'] ?? $r['minted_at']),
        'pickups' => (int)$r['hops'], 'guardians' => (int)$r['unique_guardians'], 'traveledM' => round((float)$r['traveled_m']),
        'policy' => policy_public($r['custody_policy']),
        'missionDone' => $r['mission_completed_at'] !== null,
        'genome' => genome_public(genome_decode($r['genome_json'] ?? null)),
        'generation' => (int)($r['generation'] ?? 0),
        'restingUntil' => ($r['last_bred_at'] ?? null) !== null && (int)$r['last_bred_at'] + GENETICS['breedCooldownS'] > now() ? (int)$r['last_bred_at'] + GENETICS['breedCooldownS'] : null,
    ] + ($ann ?: ['challenge' => null, 'mission' => null, 'encountered' => false, 'metBefore' => false, 'following' => false]);
    if ($world) {
        $out += ['lat' => round((float)$r['lat'], 7), 'lng' => round((float)$r['lng'], 7), 'acc' => round((float)($r['acc'] ?? 10), 1),
                 'heading' => $r['heading'] === null ? null : round((float)$r['heading'], 1)];
        if ($fix) $out['dist'] = round(haversine($fix['lat'], $fix['lng'], (float)$r['lat'], (float)$r['lng']), 1);
    }
    return $out;
}

const JOURNEY_TEXT = [
    'entity.created'              => 'Created by %s',
    'entity.spawned'              => 'Appeared in the world',
    'entity.collected'            => 'Collected by %s',
    'entity.released'             => 'Released by %s',
    'entity.surrendered'          => '%s returned it to where they found it',
    'entity.custody_expired'      => 'Wandered back after its time with %s ran out',
    'challenge.completed'         => '%s solved its challenge',
    'objective.progressed'        => 'Mission progress',
    'objective.milestone_reached' => 'Milestone reached',
    'objective.completed'         => 'Objective completed',
    'mission.completed'           => 'Mission accomplished!',
    'entity.parented'             => 'Became a parent',
    'entity.removed'              => 'Removed by a moderator',
];

/**
 * Public passport. Safe for anonymous viewers: shows where an entity has rested and who carried it,
 * but never a guardian's live location, pickup coordinates, tokens or challenge answers.
 */
function entity_passport(PDO $pdo, array $r, ?array $viewer, ?array $fix): array
{
    $iid = (int)$r['id'];
    $viewerId = $viewer ? (int)$viewer['id'] : null;
    $st = $pdo->prepare('SELECT i.*, p.name AS by_name, c.name AS creator_name FROM items i LEFT JOIN players p ON p.id = i.dropped_by
                           LEFT JOIN players c ON c.id = i.minted_by WHERE i.id = ?');
    $st->execute([$iid]);
    $r = $st->fetch();
    $ann = entity_annotations($pdo, [$iid], $viewerId)[$iid];
    $out = entity_summary($r, $viewerId, $r['state'] === 'world' ? $fix : null, $ann);
    if ($r['state'] === 'held') unset($out['by']);

    // array_merge (not +=): the summary already has a short 'challenge' entry that the full one replaces.
    $out = array_merge($out, [
        'description' => $r['description'],
        'creator' => (int)$r['wild'] ? null : ($r['creator_name'] ?? null),
        'createdAt' => (int)$r['minted_at'],
        'releasedAt' => $r['dropped_at'] !== null ? (int)$r['dropped_at'] : null,
        'missionCompletedAt' => $r['mission_completed_at'] !== null ? (int)$r['mission_completed_at'] : null,
        'hidden' => $r['hidden_at'] !== null, 'removed' => $r['removed_at'] !== null,
        'objectives' => describe_objectives(load_objectives($pdo, $iid)),
        'challenge' => ($c = active_challenge($pdo, $iid)) ? challenge_public($c) : null,
    ]);

    $out['lineage'] = entity_lineage($pdo, $r);

    if ($r['state'] === 'held') {
        $st = $pdo->prepare("SELECT picked_up_at, deadline_at FROM custody_contracts WHERE item_id = ? AND status = 'active'");
        $st->execute([$iid]);
        if ($c = $st->fetch()) $out['heldSince'] = (int)$c['picked_up_at'];
    }

    // Journey timeline + map-friendly list of resting places.
    $st = $pdo->prepare('SELECT l.id, l.event, l.at, l.note, l.lat, l.lng, l.meta_json, p.name FROM item_log l LEFT JOIN players p ON p.id = l.player_id
                          WHERE l.item_id = ? AND l.event IN (' . implode(',', array_fill(0, count(JOURNEY_EVENTS), '?')) . ') ORDER BY l.id DESC LIMIT 80');
    $st->execute(array_merge([$iid], JOURNEY_EVENTS));
    $journey = [];
    $releases = [];
    foreach ($st as $e) {
        $meta = jdec($e['meta_json']);
        $who = $e['name'] ?? 'someone';
        $text = sprintf(JOURNEY_TEXT[$e['event']] ?? $e['event'], $who);
        if ($e['event'] === 'entity.released' && !empty($meta['effectiveM'])) $text .= ' after carrying it ' . fmt_dist((float)$meta['effectiveM']);
        if (in_array($e['event'], ['objective.milestone_reached', 'objective.completed', 'objective.progressed'], true) && !empty($meta['title'])) $text .= ': ' . $meta['title'];
        $row = ['type' => $e['event'], 'at' => (int)$e['at'], 'text' => $text];
        if ($e['note'] !== null && in_array($e['event'], ['entity.released', 'entity.created'], true)) $row['note'] = $e['note'];
        // Resting places are public (the entity lay there for anyone to find). Pickup spots are not.
        if ($e['lat'] !== null && in_array($e['event'], ['entity.created', 'entity.spawned', 'entity.released', 'entity.surrendered', 'entity.custody_expired'], true)) {
            $row['lat'] = round((float)$e['lat'], 4);
            $row['lng'] = round((float)$e['lng'], 4);
            $releases[] = ['lat' => $row['lat'], 'lng' => $row['lng'], 'at' => $row['at'], 'label' => $text];
        }
        $journey[] = $row;
    }
    $out['journey'] = $journey;
    $out['releases'] = array_reverse($releases);

    $st = $pdo->prepare('SELECT p.name, g.first_at, g.legs, g.distance_m FROM entity_guardians g JOIN players p ON p.id = g.player_id
                          WHERE g.item_id = ? ORDER BY g.first_at LIMIT 100');
    $st->execute([$iid]);
    $out['guardianList'] = array_map(fn($g) => ['name' => $g['name'], 'firstAt' => (int)$g['first_at'], 'legs' => (int)$g['legs'], 'distanceM' => round((float)$g['distance_m'])], $st->fetchAll());

    if ($viewer) {
        $contract = $r['state'] === 'held' && (int)$r['holder_id'] === $viewerId ? find_contract($pdo, $iid, $viewerId) : null;
        $auth = null;
        if ($out['challenge'] && ($c = active_challenge($pdo, $iid))) {
            $a = valid_authorization($pdo, $c, $r, $viewerId);
            if ($a) $auth = ['expiresAt' => (int)$a['expires_at']];
        }
        $out['viewer'] = [
            'isGuardian' => (bool)$contract,
            'contract' => $contract ? contract_public($contract, $r) : null,
            'canFollow' => can_follow($pdo, $iid, $viewerId, $r),
            'authorization' => $auth,
            'canRemoveChallenge' => $out['challenge'] && $out['challenge']['createdBy'] === $viewerId,
        ];
    }
    return $out;
}

/** Parents and children of an Unseenie, public (names and codes only). */
function entity_lineage(PDO $pdo, array $r): ?array
{
    if ($r['category'] !== 'unseenie') return null;
    $ref = fn(array $x) => ['id' => (int)$x['id'], 'code' => item_code((int)$x['id']), 'name' => entity_display_name($x), 'appearance' => appearance_of($x),
                            'genome' => genome_public(genome_decode($x['genome_json'] ?? null))];
    $parents = [];
    foreach ([$r['parent_a'] ?? null, $r['parent_b'] ?? null] as $pid) {
        if ($pid === null) continue;
        $st = $pdo->prepare('SELECT * FROM items WHERE id = ? AND removed_at IS NULL');
        $st->execute([$pid]);
        if ($p = $st->fetch()) $parents[] = $ref($p);
    }
    $st = $pdo->prepare('SELECT * FROM items WHERE (parent_a = ? OR parent_b = ?) AND removed_at IS NULL AND hidden_at IS NULL ORDER BY id LIMIT 30');
    $st->execute([$r['id'], $r['id']]);
    return ['generation' => (int)$r['generation'], 'founder' => !$parents, 'parents' => $parents, 'children' => array_map($ref, $st->fetchAll()),
            'readyAt' => $r['last_bred_at'] !== null ? (int)$r['last_bred_at'] + GENETICS['breedCooldownS'] : null];
}

function can_follow(PDO $pdo, int $itemId, int $pid, array $item): bool
{
    if ($item['minted_by'] !== null && (int)$item['minted_by'] === $pid) return true;
    $st = $pdo->prepare('SELECT 1 FROM entity_encounters WHERE item_id = ? AND player_id = ? UNION SELECT 1 FROM entity_guardians WHERE item_id = ? AND player_id = ?');
    $st->execute([$itemId, $pid, $itemId, $pid]);
    return (bool)$st->fetchColumn();
}

function record_encounter(PDO $pdo, int $itemId, int $pid, bool $near): void
{
    $now = now();
    $pdo->prepare('INSERT OR IGNORE INTO entity_encounters (item_id, player_id, first_at, near_at) VALUES (?, ?, ?, ?)')
        ->execute([$itemId, $pid, $now, $near ? $now : null]);
    if ($near) $pdo->prepare('UPDATE entity_encounters SET near_at = COALESCE(near_at, ?) WHERE item_id = ? AND player_id = ?')->execute([$now, $itemId, $pid]);
}

// ---------------------------------------------------------------------------
// Insertion (player creations and system spawns share this)
// ---------------------------------------------------------------------------

/** @param array $e {category, appearance, name, description, policy, objectives, challenge} — already validated */
function insert_entity(PDO $pdo, array $e, array $loc, ?int $creatorId, bool $system, ?int $placeId = null): int
{
    $now = now();
    // Unseenies always have a genome. Without a supplied one (seeded founders), make one for their species.
    $genome = $e['genome'] ?? null;
    if ($e['category'] === 'unseenie') {
        $genome ??= genome_random(isset(ENTITY_APPEARANCES[$e['appearance']]) ? $e['appearance'] : null);
        $e['appearance'] = $genome['genes']['species'][0];
    }
    $parents = $e['parents'] ?? [null, null];
    $pdo->prepare("INSERT INTO items (type, appearance, category, name, description, custody_policy, state, lat, lng, acc, heading,
                       dropped_by, dropped_at, wild, minted_by, minted_at, revision, place_id, genome_json, generation, parent_a, parent_b)
                   VALUES (?, ?, ?, ?, ?, ?, 'world', ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)")
        ->execute([$e['appearance'], $e['appearance'], $e['category'], $e['name'] ?? null, $e['description'] ?? null, $e['policy'],
            $loc['lat'], $loc['lng'], $loc['acc'], $loc['heading'] ?? null, $creatorId, $now, $system ? 1 : 0, $creatorId, $now, $placeId,
            $genome ? jenc($genome) : null, (int)($e['generation'] ?? 0), $parents[0], $parents[1]]);
    $id = (int)$pdo->lastInsertId();
    if (!empty($e['objectives'])) insert_objectives($pdo, $id, $e['objectives'], $loc);
    if (!empty($e['challenge'])) attach_challenge($pdo, $id, $e['challenge'], $creatorId);
    return $id;
}

// ---------------------------------------------------------------------------
// World seeding
// ---------------------------------------------------------------------------

function spawn_mode(): string
{
    $override = env_var('SPAWN_MODE');
    if ($override) return $override;
    $mode = SPAWN_POLICIES['modes'][Env::$name] ?? 'off';
    // Local development (`php -S`, e.g. tunnelled to a phone) has no curated places yet: seed randomly.
    if ($mode === 'curated' && PHP_SAPI === 'cli-server') $mode = 'random';
    return $mode;
}

function spawn_around(float $lat, float $lng): void
{
    $mode = spawn_mode();
    if ($mode === 'random') spawn_random_cells($lat, $lng);
    elseif ($mode === 'curated') spawn_at_places($lat, $lng);
}

function weighted_pick(array $weights): string
{
    $total = array_sum($weights);
    $r = random_int(1, max(1, (int)$total));
    foreach ($weights as $k => $w) { $r -= $w; if ($r <= 0) return (string)$k; }
    return (string)array_key_first($weights);
}

const SYSTEM_UNSEENIE_NAMES = ['Pip', 'Professor Waddles', 'Widget', 'Biscuit', 'Captain Quack', 'Nova', 'Sprocket', 'Maple', 'Ziggy', 'Pocket', 'Juniper', 'Bolt', 'Pebble', 'Marlowe', 'Tuppence', 'Dot'];
const SYSTEM_FORTUNES = [
    'Whoever finds this: tell a stranger something nice today.',
    'Look up. There is a building near you with a detail nobody notices.',
    'This message has been waiting for exactly you.',
    'Take the long way home today.',
    'Somebody walked past here a hundred years ago and wondered about you, too.',
    'Carry this somewhere with a view, then let it go.',
];

/** A system-created entity: mostly treasure, sometimes an Unseenie with a mission or a message. */
function system_entity(): array
{
    $category = weighted_pick(SPAWN_POLICIES['table']);
    $policy = SPAWN_POLICIES['systemPolicy'][$category] ?? 'neighborhood';
    if ($category === 'unseenie') {
        $looks = array_keys(array_filter(ENTITY_APPEARANCES, fn($a) => in_array('unseenie', $a['categories'], true)));
        $look = $looks[array_rand($looks)];
        $name = SYSTEM_UNSEENIE_NAMES[array_rand(SYSTEM_UNSEENIE_NAMES)];
        $missions = [
            ['type' => 'distance', 'config' => ['targetM' => random_int(3, 15) * 1000]],
            ['type' => 'guardians', 'config' => ['target' => random_int(3, 6)]],
            ['type' => 'regions', 'config' => ['target' => 3]],
        ];
        $m = $missions[array_rand($missions)];
        $h = objective_handler($m['type']);
        $cfg = $h->validate($m['config'], ['lat' => 0, 'lng' => 0]);
        return ['category' => 'unseenie', 'appearance' => $look, 'name' => $name, 'policy' => $policy,
                'description' => "$name is a " . strtolower(ENTITY_APPEARANCES[$look]['label']) . " who has always been here, rooted to this spot, and has only just noticed there is anywhere else. Take $name somewhere new.",
                'objectives' => [['type' => $m['type'], 'title' => $h->defaultTitle($cfg), 'config' => $cfg]]];
    }
    if ($category === 'message') {
        $look = random_int(0, 1) ? 'letter' : 'bottle';
        return ['category' => 'message', 'appearance' => $look, 'name' => $look === 'letter' ? 'A folded letter' : 'A message in a bottle',
                'description' => SYSTEM_FORTUNES[array_rand(SYSTEM_FORTUNES)], 'policy' => $policy];
    }
    $weights = [];
    foreach (ENTITY_APPEARANCES as $k => $a) if (in_array('treasure', $a['categories'], true) && !empty($a['spawnWeight'])) $weights[$k] = $a['spawnWeight'];
    return ['category' => 'treasure', 'appearance' => weighted_pick($weights), 'policy' => $policy];
}

function spawn_system(PDO $pdo, float $lat, float $lng, ?int $placeId = null): void
{
    $e = system_entity();
    $loc = ['lat' => $lat, 'lng' => $lng, 'acc' => 8.0, 'heading' => (float)random_int(0, 359)];
    $id = insert_entity($pdo, $e, $loc, null, true, $placeId);
    record_event($pdo, 'entity.spawned', $id, null, ['category' => $e['category']], ['lat' => $lat, 'lng' => $lng]);
}

/** Dev/sim seeding: scatter items in ~550 m grid cells around the player. Can land anywhere. */
function spawn_random_cells(float $lat, float $lng): void
{
    $P = SPAWN_POLICIES;
    $cy = (int)floor($lat / $P['cellDeg']);
    $cx = (int)floor($lng / $P['cellDeg']);
    $now = now();
    $check = db()->prepare('SELECT last_at FROM spawn_cells WHERE cell = ?');
    for ($dy = -1; $dy <= 1; $dy++) for ($dx = -1; $dx <= 1; $dx++) {
        $cell = ($cy + $dy) . ':' . ($cx + $dx);
        $check->execute([$cell]);
        $last = $check->fetchColumn();
        $check->closeCursor();
        if ($last !== false && $now - (int)$last < $P['cooldownS']) continue;
        tx(function (PDO $pdo) use ($cy, $cx, $dy, $dx, $cell, $now, $P) {
            $st = $pdo->prepare('SELECT last_at FROM spawn_cells WHERE cell = ?');
            $st->execute([$cell]);
            $last = $st->fetchColumn();
            if ($last !== false && $now - (int)$last < $P['cooldownS']) return;
            $lat0 = ($cy + $dy) * $P['cellDeg'];
            $lng0 = ($cx + $dx) * $P['cellDeg'];
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM items WHERE state = 'world' AND removed_at IS NULL AND lat BETWEEN ? AND ? AND lng BETWEEN ? AND ?");
            $cnt->execute([$lat0, $lat0 + $P['cellDeg'], $lng0, $lng0 + $P['cellDeg']]);
            $need = min($P['maxBatch'], $P['minItems'] - (int)$cnt->fetchColumn());
            for ($i = 0; $i < $need; $i++) spawn_system($pdo, $lat0 + rand01() * $P['cellDeg'], $lng0 + rand01() * $P['cellDeg']);
            $pdo->prepare('INSERT OR REPLACE INTO spawn_cells (cell, last_at) VALUES (?, ?)')->execute([$cell, $now]);
        });
    }
}

/** Production seeding: only at admin-curated public places (parks, plazas), within a small radius. */
function spawn_at_places(float $lat, float $lng): void
{
    $P = SPAWN_POLICIES;
    $now = now();
    $d = $P['placeSearchRadiusM'] / 111320.0;
    $st = db()->prepare('SELECT * FROM places WHERE active = 1 AND spawn = 1 AND lat BETWEEN ? AND ? AND lng BETWEEN ? AND ? AND (last_spawn_at IS NULL OR last_spawn_at < ?)');
    $st->execute([$lat - $d, $lat + $d, $lng - $d * 2, $lng + $d * 2, $now - $P['placeCooldownS']]);
    foreach ($st->fetchAll() as $place) {
        tx(function (PDO $pdo) use ($place, $now, $P) {
            $c = $pdo->prepare("SELECT COUNT(*) FROM items WHERE state = 'world' AND removed_at IS NULL AND place_id = ?");
            $c->execute([$place['id']]);
            $need = $P['placeMaxItems'] - (int)$c->fetchColumn();
            $r = min((float)$place['radius_m'], $P['placeRadiusM']);
            for ($i = 0; $i < $need; $i++) {
                $ang = rand01() * 2 * M_PI; $dist = sqrt(rand01()) * $r;
                $la = (float)$place['lat'] + cos($ang) * $dist / 111320.0;
                $ln = (float)$place['lng'] + sin($ang) * $dist / (111320.0 * cos(deg2rad((float)$place['lat'])));
                spawn_system($pdo, $la, $ln, (int)$place['id']);
            }
            $pdo->prepare('UPDATE places SET last_spawn_at = ? WHERE id = ?')->execute([$now, $place['id']]);
        });
    }
}

/** Is a release/creation location allowed under the environment's geographic safety policy? */
function assert_safe_location(array $fix): void
{
    if ((RELEASE_ZONES[Env::$name] ?? 'anywhere') !== 'safe_zones') return;
    $d = 0.02;
    $st = db()->prepare('SELECT lat, lng, radius_m FROM places WHERE active = 1 AND safe = 1 AND lat BETWEEN ? AND ? AND lng BETWEEN ? AND ?');
    $st->execute([$fix['lat'] - $d, $fix['lat'] + $d, $fix['lng'] - $d, $fix['lng'] + $d]);
    foreach ($st as $p) {
        if (haversine($fix['lat'], $fix['lng'], (float)$p['lat'], (float)$p['lng']) <= (float)$p['radius_m'] + min($fix['acc'], 25)) return;
    }
    throw new ApiError("Things can only be left at the game's marked public places for now. Find one nearby.", 422, 'unsafe_location');
}

function world_count_near(PDO $pdo, float $lat, float $lng, float $radius, ?int $creator = null): int
{
    $dLat = $radius / 111320.0;
    $dLng = $radius / (111320.0 * max(0.01, cos(deg2rad($lat))));
    $sql = "SELECT lat, lng FROM items WHERE state = 'world' AND removed_at IS NULL AND lat BETWEEN ? AND ? AND lng BETWEEN ? AND ?";
    $args = [$lat - $dLat, $lat + $dLat, $lng - $dLng, $lng + $dLng];
    if ($creator !== null) { $sql .= ' AND minted_by = ? AND wild = 0'; $args[] = $creator; }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $n = 0;
    foreach ($st as $r) if (haversine($lat, $lng, (float)$r['lat'], (float)$r['lng']) <= $radius) $n++;
    return $n;
}
