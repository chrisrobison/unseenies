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

    $appearance = (string)($in['appearance'] ?? '');
    $look = ENTITY_APPEARANCES[$appearance] ?? throw new ApiError('Pick an appearance.', 400, 'bad_appearance');
    if (!in_array($category, $look['categories'], true)) throw new ApiError("A {$look['label']} can't be a {$cat['label']}.", 400, 'bad_appearance');

    $name = text_in($in['name'] ?? null, ANTI_ABUSE['nameMax']);
    if (in_array($category, ['companion', 'artifact', 'quest'], true) && ($name === null || ulen($name) < 2)) {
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
    $spec = compact('category', 'appearance', 'name', 'description', 'policy', 'objectives', 'challenge');
    return [$spec, CREATION_COSTS[$costKey], $costKey];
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
        $id = insert_entity($pdo, $spec, $fix + ['heading' => $heading], $pid, false);
        $ev = record_event($pdo, 'entity.created', $id, $pid, ['category' => $spec['category'], 'cost' => $cost], ['lat' => $fix['lat'], 'lng' => $fix['lng']]);
        // Charged last but in the same transaction: an insufficient balance rolls back the whole creation.
        ledger_apply($pdo, $pid, $cost, 'spend.create', "create:$id", 'spend', ['entity' => $id, 'event' => $ev, 'meta' => ['costKey' => $costKey]]);
        $pdo->prepare('INSERT OR IGNORE INTO entity_followers (item_id, player_id, created_at, auto) VALUES (?, ?, ?, 1)')->execute([$id, $pid, now()]);
        record_encounter($pdo, $id, $pid, true);
        return $id;
    });
    record_fix($pid, $fix);
    return ['entity' => entity_passport(db(), find_entity_row(db(), $id), find_player($pid), $fix), 'cost' => $cost];
}
