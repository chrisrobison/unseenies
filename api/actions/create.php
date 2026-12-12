<?php
/** Creation studio backend: validate, charge and place a new entity atomically. */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

/** Validates a creation request. Returns [entity spec, cost, costKey]. */
function validate_creation(array $in, array $player, array $fix): array
{
    $category = (string)($in['category'] ?? '');
    $cat = ENTITY_CATEGORIES[$category] ?? throw new ApiError('Pick what kind of thing to create.', 400, 'bad_category');
    if ((int)$player['xp'] < $cat['minXp']) throw new ApiError("Creating a {$cat['label']} unlocks at {$cat['minXp']} XP.", 403, 'locked');

    // Unseenies are never picked from a menu: their look comes from their parents' genes (see load_parents).
    $parents = null;
    if (!empty($cat['requiresParents'])) {
        $raw = $in['parents'] ?? null;
        if (!is_array($raw) || count($raw) !== 2) throw new ApiError('Choose the two Unseenies you are carrying to be the parents.', 400, 'parents_required');
        $parents = array_map(fn($v) => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int)$v : 0, array_values($raw));
        if (in_array(0, $parents, true) || $parents[0] === $parents[1]) throw new ApiError('Choose two different Unseenies.', 400, 'parents_required');
        $appearance = '';
    } else {
        $appearance = (string)($in['appearance'] ?? '');
        $look = ENTITY_APPEARANCES[$appearance] ?? throw new ApiError('Pick an appearance.', 400, 'bad_appearance');
        if (!in_array($category, $look['categories'], true)) throw new ApiError("A {$look['label']} can't be a {$cat['label']}.", 400, 'bad_appearance');
    }

    $name = text_in($in['name'] ?? null, ANTI_ABUSE['nameMax']);
    if (in_array($category, ['unseenie', 'artifact', 'quest'], true) && ($name === null || ulen($name) < 2)) {
        throw new ApiError('Give it a name (at least 2 characters).', 400, 'bad_name');
    }
    $description = text_in($in['description'] ?? null, ANTI_ABUSE['descriptionMax'], true);
    if ($category === 'message' && $description === null) throw new ApiError('Write the message.', 400, 'bad_description');

    $policy = (string)($in['policy'] ?? $cat['defaultPolicy']);
    if (!in_array($policy, $cat['policies'], true)) throw new ApiError('That custody policy is not available for this kind of thing.', 400, 'bad_policy');

    $objectives = validate_objectives($in['objectives'] ?? null, $fix);
    if (!empty($cat['requiresObjective']) && !$objectives) throw new ApiError('Quest items need at least one objective.', 400, 'bad_objective');
    $challenge = validate_challenge($in['challenge'] ?? null, $fix);
    if (!empty($cat['requiresChallenge']) && !$challenge) throw new ApiError('Challenge drops need a challenge.', 400, 'bad_challenge');

    $costKey = $cat['cost'];
    if ($challenge && CREATION_COSTS['challenge'] > CREATION_COSTS[$costKey]) $costKey = 'challenge';
    $spec = compact('category', 'appearance', 'name', 'description', 'policy', 'objectives', 'challenge', 'parents');
    return [$spec, CREATION_COSTS[$costKey], $costKey];
}

/**
 * Loads and checks the two parents inside the creating transaction: both must be in the breeder's own
 * custody right now (so the state can't change under us), not removed, and rested.
 * Returns [rowA, rowB, genomeA, genomeB].
 */
function load_parents(PDO $pdo, int $pid, array $ids): array
{
    $rows = [];
    foreach ($ids as $id) {
        $st = $pdo->prepare("SELECT * FROM items WHERE id = ? AND category = 'unseenie' AND removed_at IS NULL");
        $st->execute([$id]);
        $r = $st->fetch();
        if (!$r || $r['state'] !== 'held' || (int)$r['holder_id'] !== $pid) {
            throw new ApiError('Both parents must be Unseenies you are carrying right now.', 409, 'not_carrying_parents');
        }
        if ($r['last_bred_at'] !== null && (int)$r['last_bred_at'] + GENETICS['breedCooldownS'] > now()) {
            throw new ApiError(entity_display_name($r) . ' needs to rest before parenting again.', 409, 'parent_resting');
        }
        $g = genome_decode($r['genome_json']) ?? throw new ApiError(entity_display_name($r) . ' has no genome and cannot parent.', 409, 'no_genome');
        $rows[] = [$r, $g];
    }
    return [$rows[0][0], $rows[1][0], $rows[0][1], $rows[1][1]];
}

function action_create(array $in, Ctx $ctx): array
{
    $p = $ctx->player;
    $pid = $ctx->pid();
    $fix = read_fix($in, true);
    [$spec, $cost, $costKey] = validate_creation($in, $p, $fix);
    $heading = num($in, 'heading');

    assert_movement($p, $fix);
    throttle($p);
    assert_safe_location($fix);
    $pdo = db();
    if ((int)db_value("SELECT COUNT(*) FROM point_ledger WHERE player_id = ? AND reason = 'spend.create' AND created_at > ?", [$pid, now() - 86400]) >= ANTI_ABUSE['createPerDay']) throw new ApiError('You have created plenty today. Give the world a day to discover them.', 429, 'create_limit');
    if (world_count_near($pdo, $fix['lat'], $fix['lng'], ANTI_ABUSE['createDensityRadiusM']) >= ANTI_ABUSE['createDensityMax']) {
        throw new ApiError('There is a lot here already. Try somewhere else so the world stays interesting.', 409, 'too_crowded');
    }
    if (world_count_near($pdo, $fix['lat'], $fix['lng'], ANTI_ABUSE['ownCreationRadiusM'], $pid) >= ANTI_ABUSE['ownCreationMax']) {
        throw new ApiError('You already have several creations right around here. Spread them out!', 409, 'too_many_here');
    }

    $id = ctx_tx($ctx, function (PDO $pdo) use ($spec, $fix, $heading, $pid, $cost, $costKey) {
        $meta = ['category' => $spec['category'], 'cost' => $cost];
        $pa = $pb = null;
        if ($spec['parents'] !== null) {
            [$pa, $pb, $ga, $gb] = load_parents($pdo, $pid, $spec['parents']);
            $genome = genome_breed($ga, $gb, genomes_related($pa, $pb));
            $spec['genome'] = $genome;
            $spec['appearance'] = $genome['genes']['species'][0];
            $spec['generation'] = max((int)$pa['generation'], (int)$pb['generation']) + 1;
            $spec['parents'] = [(int)$pa['id'], (int)$pb['id']];
            $meta += ['parents' => $spec['parents'], 'generation' => $spec['generation'], 'mutations' => $genome['mutations']];
        }
        $id = insert_entity($pdo, $spec, $fix + ['heading' => $heading], $pid, false);
        $ev = record_event($pdo, 'entity.created', $id, $pid, $meta, ['lat' => $fix['lat'], 'lng' => $fix['lng']]);
        if ($pa) {
            $name = $spec['name'] ?? 'a newborn Unseenie';
            foreach ([$pa, $pb] as $parent) {
                $pev = record_event($pdo, 'entity.parented', (int)$parent['id'], $pid, ['child' => $id], ['lat' => $fix['lat'], 'lng' => $fix['lng']]);
                $pdo->prepare('UPDATE items SET last_bred_at = ? WHERE id = ?')->execute([now(), $parent['id']]);
                fan_out($pdo, $pev, (int)$parent['id'], 'born', entity_display_name($parent) . " became a parent: meet $name!", $pid);
            }
        }
        // Charged last but in the same transaction: an insufficient balance rolls back the whole creation.
        ledger_apply($pdo, $pid, $cost, 'spend.create', "create:$id", 'spend', ['entity' => $id, 'event' => $ev, 'meta' => ['costKey' => $costKey]]);
        $pdo->prepare('INSERT OR IGNORE INTO entity_followers (item_id, player_id, created_at, auto) VALUES (?, ?, ?, 1)')->execute([$id, $pid, now()]);
        record_encounter($pdo, $id, $pid, true);
        return $id;
    });
    record_fix($pid, $fix);
    return ['entity' => entity_passport(db(), find_entity_row(db(), $id), find_player($pid), $fix), 'cost' => $cost];
}
