<?php
/**
 * Request handling: environment selection, auth, request idempotency, the maintenance tick and the
 * JSON envelope. Pure function of its inputs so tests can drive it in-process.
 */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

// auth: none | optional | required | admin.  requestId: mutation must carry a client request id.
const ROUTES = [
    'hello'            => ['auth' => 'optional'],
    'config'           => ['auth' => 'none'],
    'nearby'           => ['auth' => 'required'],
    'entity'           => ['auth' => 'optional'],
    'inventory'        => ['auth' => 'required'],
    'pickup'           => ['auth' => 'required', 'requestId' => true],
    'release_quote'    => ['auth' => 'required'],
    'drop'             => ['auth' => 'required', 'requestId' => true],
    'surrender'        => ['auth' => 'required', 'requestId' => true],
    'create'           => ['auth' => 'required', 'requestId' => true],
    'challenge_answer' => ['auth' => 'required'],
    'challenge_remove' => ['auth' => 'required'],
    'ledger'           => ['auth' => 'required'],
    'follow'           => ['auth' => 'required'],
    'unfollow'         => ['auth' => 'required'],
    'feed'             => ['auth' => 'required'],
    'report'           => ['auth' => 'required'],
    'rename'           => ['auth' => 'required'],
    'stats'            => ['auth' => 'admin'],
    // Simulator-only: refused unless the request is in the (server-enabled) sim environment.
    'sim_clock'        => ['auth' => 'required', 'sim' => true],
    'sim_grant'        => ['auth' => 'required', 'sim' => true],
    'sim_teleport'     => ['auth' => 'required', 'sim' => true],
    'sim_maintenance'  => ['auth' => 'required', 'sim' => true],
    'sim_stats'        => ['auth' => 'required', 'sim' => true],
];

final class Ctx
{
    public ?array $player = null;
    public ?string $requestId = null;
    public function __construct(public string $action, public string $ip) {}
    public function pid(): int { return (int)$this->player['id']; }
}

/**
 * @param array $h  token, env ('live'|'sim'), admin, ip
 * @return array{0: int, 1: array} HTTP status and response body
 */
function api_handle(string $method, string $action, string $raw, array $h): array
{
    try {
        if ($method !== 'POST') throw new ApiError('Use POST', 405, 'method');
        Env::select(($h['env'] ?? '') === 'sim' ? 'sim' : 'live');
        $route = ROUTES[$action] ?? throw new ApiError('Unknown action', 404, 'unknown_action');
        if (!empty($route['sim']) && !Env::isSim()) throw new ApiError('That action only exists in the simulator.', 403, 'sim_only');
        if (strlen($raw) > 32768) throw new ApiError('Request too large', 413, 'too_large');
        $in = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($in)) throw new ApiError('Body must be a JSON object', 400, 'bad_json');

        $ctx = new Ctx($action, (string)($h['ip'] ?? ''));
        if ($route['auth'] === 'admin') {
            if (ADMIN_TOKEN === '' || !hash_equals(ADMIN_TOKEN, (string)($h['admin'] ?? ''))) throw new ApiError('Admin token required', 403, 'admin');
        } elseif ($route['auth'] !== 'none' && !empty($h['token'])) {
            $ctx->player = player_by_token((string)$h['token']);
        }
        if ($route['auth'] === 'required' && !$ctx->player) throw new ApiError('Not signed in. Reload the app.', 401, 'auth');

        maintenance_tick($ctx->player ? $ctx->pid() : null);
        if ($ctx->player) $ctx->player = find_player($ctx->pid());   // balances may have changed

        if (!empty($route['requestId'])) {
            $rid = $in['requestId'] ?? null;
            if (!is_string($rid) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $rid)) throw new ApiError('Missing requestId', 400, 'request_id_required');
            $ctx->requestId = $rid;
            $st = db()->prepare('SELECT response_json FROM request_log WHERE player_id = ? AND request_id = ?');
            $st->execute([$ctx->pid(), $rid]);
            $prev = $st->fetch();
            $st->closeCursor();   // never carry a read snapshot into the action's write transaction
            if ($prev) {
                if ($prev['response_json'] !== null) return [200, jdec($prev['response_json']) + ['replayed' => true]];
                throw new ApiError('This request is already being processed.', 409, 'duplicate_request');
            }
        }

        $body = ['ok' => true] + ('action_' . $action)($in, $ctx);
        if ($ctx->player) $body['player'] ??= player_summary(find_player($ctx->pid()));
        $body['serverTime'] = now();
        $body['env'] = Env::$name;
        if ($ctx->requestId !== null) {
            db()->prepare('UPDATE request_log SET response_json = ? WHERE player_id = ? AND request_id = ?')->execute([jenc($body), $ctx->pid(), $ctx->requestId]);
        }
        return [200, $body];
    } catch (ApiError $e) {
        return [$e->status, ['ok' => false, 'error' => $e->getMessage(), 'code' => $e->kind] + $e->extra];
    } catch (Throwable $e) {
        error_log('[unseenies] ' . $e);
        return [500, ['ok' => false, 'error' => DEBUG ? get_class($e) . ': ' . $e->getMessage() : 'Server error', 'code' => 'server']];
    }
}

/**
 * The single write transaction for a mutation. Claiming the request id inside it means a duplicate
 * request either waits and then sees the claim (and is rejected/replayed), or — if the first attempt
 * failed and rolled back — is allowed to retry. Either way the effect happens at most once.
 */
function ctx_tx(Ctx $ctx, callable $fn): mixed
{
    return tx(function (PDO $pdo) use ($ctx, $fn) {
        if ($ctx->requestId !== null && $ctx->player) {
            try {
                $pdo->prepare('INSERT INTO request_log (player_id, request_id, action, created_at) VALUES (?, ?, ?, ?)')
                    ->execute([$ctx->pid(), $ctx->requestId, $ctx->action, now()]);
            } catch (PDOException $e) {
                if (str_contains($e->getMessage(), 'UNIQUE')) throw new ApiError('This request was already processed.', 409, 'duplicate_request');
                throw $e;
            }
        }
        return $fn($pdo);
    });
}

function public_config(): array
{
    $cats = [];
    foreach (ENTITY_CATEGORIES as $k => $c) {
        $cats[$k] = ['label' => $c['label'], 'blurb' => $c['blurb'], 'costKey' => $c['cost'], 'cost' => CREATION_COSTS[$c['cost']],
                     'defaultPolicy' => $c['defaultPolicy'], 'policies' => $c['policies'], 'minXp' => $c['minXp'],
                     'requiresChallenge' => !empty($c['requiresChallenge']), 'requiresObjective' => !empty($c['requiresObjective']),
                     'requiresParents' => !empty($c['requiresParents'])];
    }
    $looks = [];
    foreach (ENTITY_APPEARANCES as $k => $a) {
        $looks[$k] = ['label' => $a['label'], 'art' => $a['art'], 'color' => $a['color'], 'accent' => $a['accent'] ?? null,
                      'fire' => !empty($a['fire']), 'categories' => $a['categories']];
    }
    $L = ANTI_ABUSE;
    return [
        'env' => Env::$name, 'simEnabled' => SIM_ENABLED,
        'categories' => $cats, 'appearances' => $looks,
        'custodyPolicies' => CUSTODY_POLICIES, 'creationCosts' => CREATION_COSTS,
        'reward' => REWARD_POLICY, 'objectiveTypes' => OBJECTIVE_TYPES, 'maxObjectives' => MAX_OBJECTIVES_PER_ENTITY,
        'challengeTypes' => CHALLENGE_TYPES,
        'challengeLimits' => array_intersect_key(CHALLENGE_LIMITS, array_flip(['promptMax', 'answerMax', 'hintMax', 'choiceMax', 'authorizationTtlS'])),
        'unseenieMessages' => UNSEENIE_MESSAGES,
        'genetics' => [
            'temperaments' => array_map(fn($t) => $t['label'], GENETICS['temperaments']),
            'glintKinds' => array_map(fn($k) => $k['label'], GENETICS['glintKinds']),
            'voices' => UNSEENIE_VOICES,
            'breedCooldownS' => GENETICS['breedCooldownS'],
            'mutationRate' => GENETICS['mutationRate'],
        ],
        'legacy' => ['freePlacements' => LEGACY['freePlacements'], 'placementCost' => LEGACY['placementCost']],
        'levelXpScale' => ECONOMY['levelXpScale'],
        'limits' => [
            'maxActiveContracts' => $L['maxActiveContracts'], 'pickupBaseM' => $L['pickupBaseM'], 'pickupMaxM' => $L['pickupMaxM'],
            'maxFixAccuracyM' => $L['maxFixAccuracyM'], 'minAssumedAccuracyM' => $L['minAssumedAccuracyM'],
            'nameMax' => $L['nameMax'], 'descriptionMax' => $L['descriptionMax'], 'noteMax' => $L['noteMax'],
            'nearbyMaxRadiusM' => $L['nearbyMaxRadiusM'],
        ],
    ];
}

/** Must match pickupRadius() in js/geo.js. */
function pickup_radius(float $playerAcc, float $itemAcc): float
{
    return clamp(ANTI_ABUSE['pickupBaseM'] + 0.5 * (min($playerAcc, 40) + min($itemAcc, 40)), ANTI_ABUSE['pickupBaseM'], ANTI_ABUSE['pickupMaxM']);
}
