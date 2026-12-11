<?php
/**
 * Mission engine: data-driven objectives evaluated by small server-side handlers.
 * Handlers only compute progress and report what happened; the economy decides what it pays.
 * No user-supplied code is ever executed.
 */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

interface ObjectiveHandler
{
    /** Normalize and validate a creator-supplied config, or throw ApiError. $origin = creation spot. */
    public function validate(array $config, array $origin): array;

    /** Initial progress for a new objective on an entity located at $origin. */
    public function initialize(array $origin, array $config): array;

    /**
     * Apply one completed transport leg. Returns:
     *   progress   new progress array
     *   delta      fraction (0..1) of the whole objective gained this leg
     *   milestones newly reached milestone indices (each paid once)
     *   completed  true if this leg completed the objective
     */
    public function evaluate(array $objective, array $leg): array;

    /** Human-readable status: ['summary' => string, 'percent' => 0..100]. */
    public function describe(array $objective): array;

    /** How big this objective really is, 0..1, relative to the reward policy's reference size. */
    public function scale(array $objective): float;

    public function defaultTitle(array $config): string;
}

function objective_handlers(): array
{
    static $h = null;
    return $h ??= [
        'distance'    => new DistanceObjective(),
        'destination' => new DestinationObjective(),
        'waypoints'   => new WaypointsObjective(),
        'regions'     => new RegionsObjective(),
        'guardians'   => new GuardiansObjective(),
        'homecoming'  => new HomecomingObjective(),
    ];
}

function objective_handler(string $type): ObjectiveHandler
{
    $h = objective_handlers()[$type] ?? null;
    if (!$h || !isset(OBJECTIVE_TYPES[$type])) throw new ApiError("Unknown objective type: $type", 400, 'bad_objective');
    return $h;
}

/** Milestone indices (from MILESTONE_FRACTIONS) reached at $fraction and not yet awarded. */
function newly_crossed(float $fraction, array $awarded): array
{
    $out = [];
    foreach (MILESTONE_FRACTIONS as $i => $f) if ($fraction >= $f && !in_array($i, $awarded, true)) $out[] = $i;
    return $out;
}

function pct(float $f): int { return $f >= 1 ? 100 : min(99, (int)floor(clamp($f, 0, 1) * 100)); }

function scale_m(float $m): float { return clamp($m / REWARD_POLICY['objectiveReferenceM'], 0, 1); }

/** Reward multiplier for an objective: its real size, floored so small missions still pay a little. */
function objective_reward_scale(array $objective): float
{
    if (!isset(objective_handlers()[$objective['type']])) return REWARD_POLICY['objectiveMinScale'];
    return max(REWARD_POLICY['objectiveMinScale'], objective_handler($objective['type'])->scale($objective));
}

// ---------------------------------------------------------------------------

final class DistanceObjective implements ObjectiveHandler
{
    public function scale(array $o): float { return scale_m((float)$o['config']['targetM']); }
    public function validate(array $config, array $origin): array
    {
        $t = num($config, 'targetM');
        $o = OBJECTIVE_TYPES['distance'];
        if ($t === null || $t < $o['minTargetM'] || $t > $o['maxTargetM']) {
            throw new ApiError(sprintf('Distance target must be between %s and %s.', fmt_dist($o['minTargetM']), fmt_dist($o['maxTargetM'])), 400, 'bad_objective');
        }
        return ['targetM' => round($t)];
    }

    public function initialize(array $origin, array $config): array { return ['distanceM' => 0.0, 'milestones' => [], 'completed' => false]; }

    public function evaluate(array $o, array $leg): array
    {
        $p = $o['progress'];
        $target = (float)$o['config']['targetM'];
        $before = (float)$p['distanceM'];
        $after = min($target, $before + min($leg['effectiveM'], OBJECTIVE_TYPES['distance']['legCapM']));
        $p['distanceM'] = round($after, 1);
        $ms = newly_crossed($after / $target, $p['milestones']);
        $p['milestones'] = array_merge($p['milestones'], $ms);
        $done = $after >= $target;
        $p['completed'] = $done;
        return ['progress' => $p, 'delta' => ($after - $before) / $target, 'milestones' => $done ? [] : $ms, 'completed' => $done];
    }

    public function describe(array $o): array
    {
        $p = $o['progress']; $t = (float)$o['config']['targetM'];
        return ['summary' => fmt_dist((float)$p['distanceM']) . ' of ' . fmt_dist($t), 'percent' => pct($p['distanceM'] / $t)];
    }

    public function defaultTitle(array $c): string { return 'Travel ' . fmt_dist((float)$c['targetM']); }
}

final class DestinationObjective implements ObjectiveHandler
{
    public function scale(array $o): float { return scale_m((float)$o['progress']['startM'] - (float)$o['config']['radiusM']); }
    public function validate(array $config, array $origin): array
    {
        $lat = num($config, 'lat'); $lng = num($config, 'lng');
        if (!valid_latlng($lat, $lng)) throw new ApiError('Destination needs a valid latitude and longitude.', 400, 'bad_objective');
        $o = OBJECTIVE_TYPES['destination'];
        $r = clamp(num($config, 'radiusM', 1000), $o['minRadiusM'], $o['maxRadiusM']);
        $start = haversine($origin['lat'], $origin['lng'], $lat, $lng);
        if ($start < $r + $o['minStartM']) throw new ApiError('That destination is too close to here to be a journey.', 400, 'bad_objective');
        return ['lat' => round($lat, 6), 'lng' => round($lng, 6), 'radiusM' => round($r), 'label' => text_in($config['label'] ?? null, 60) ?? 'the destination'];
    }

    public function initialize(array $origin, array $c): array
    {
        $start = haversine($origin['lat'], $origin['lng'], $c['lat'], $c['lng']);
        return ['startM' => round($start, 1), 'closestM' => round($start, 1), 'milestones' => [], 'completed' => false];
    }

    public function evaluate(array $o, array $leg): array
    {
        $p = $o['progress']; $c = $o['config'];
        $d = haversine($leg['to']['lat'], $leg['to']['lng'], $c['lat'], $c['lng']);
        $span = max(1.0, $p['startM'] - $c['radiusM']);
        $prev = (float)$p['closestM'];
        // Only improvements on the best-ever record count, minus GPS uncertainty, so jitter and
        // there-and-back trips can't re-earn the same progress.
        $credited = max(0.0, $prev - $d - $leg['to']['acc']);
        if ($d < $prev) $p['closestM'] = round($d, 1);
        $done = $d <= $c['radiusM'];
        $frac = $done ? 1.0 : clamp(($p['startM'] - $p['closestM']) / $span, 0, 1);
        $ms = newly_crossed($frac, $p['milestones']);
        $p['milestones'] = array_merge($p['milestones'], $ms);
        $p['completed'] = $done;
        return ['progress' => $p, 'delta' => min(1.0, $credited / $span), 'milestones' => $done ? [] : $ms, 'completed' => $done];
    }

    public function describe(array $o): array
    {
        $p = $o['progress']; $c = $o['config'];
        $span = max(1.0, $p['startM'] - $c['radiusM']);
        if (!empty($p['completed'])) return ['summary' => 'Arrived at ' . $c['label'] . '!', 'percent' => 100];
        return ['summary' => 'Closest so far: ' . fmt_dist((float)$p['closestM']) . ' from ' . $c['label'], 'percent' => pct(($p['startM'] - $p['closestM']) / $span)];
    }

    public function defaultTitle(array $c): string { return 'Reach ' . $c['label']; }
}

final class WaypointsObjective implements ObjectiveHandler
{
    public function scale(array $o): float { return scale_m((float)($o['progress']['routeM'] ?? 0)); }
    public function validate(array $config, array $origin): array
    {
        $o = OBJECTIVE_TYPES['waypoints'];
        $pts = $config['points'] ?? null;
        if (!is_array($pts) || !$pts || count($pts) > $o['maxPoints']) throw new ApiError("Add between 1 and {$o['maxPoints']} waypoints.", 400, 'bad_objective');
        $out = [];
        foreach (array_values($pts) as $i => $w) {
            if (!is_array($w)) throw new ApiError('Bad waypoint.', 400, 'bad_objective');
            $lat = num($w, 'lat'); $lng = num($w, 'lng');
            if (!valid_latlng($lat, $lng)) throw new ApiError('Each waypoint needs a valid location.', 400, 'bad_objective');
            $out[] = ['lat' => round($lat, 6), 'lng' => round($lng, 6), 'radiusM' => round(clamp(num($w, 'radiusM', 200), $o['minRadiusM'], $o['maxRadiusM'])),
                      'label' => text_in($w['label'] ?? null, 60) ?? 'Waypoint ' . ($i + 1)];
        }
        return ['points' => $out];
    }

    public function initialize(array $origin, array $c): array
    {
        $route = 0.0; $prev = $origin;
        foreach ($c['points'] as $w) { $route += haversine($prev['lat'], $prev['lng'], $w['lat'], $w['lng']); $prev = $w; }
        return ['next' => 0, 'reached' => [], 'routeM' => round($route), 'milestones' => [], 'completed' => false];
    }

    public function evaluate(array $o, array $leg): array
    {
        $p = $o['progress']; $pts = $o['config']['points']; $n = count($pts);
        $before = (int)$p['next'];
        while ($p['next'] < $n) {
            $w = $pts[$p['next']];
            if (haversine($leg['to']['lat'], $leg['to']['lng'], $w['lat'], $w['lng']) > $w['radiusM']) break;
            $p['reached'][] = $p['next'];
            $p['next']++;
        }
        $gained = $p['next'] - $before;
        $done = $p['next'] >= $n;
        $ms = [];
        for ($i = $before; $i < $p['next']; $i++) if ($i < $n - 1 && !in_array($i, $p['milestones'], true)) $ms[] = $i;  // each waypoint but the last
        $p['milestones'] = array_merge($p['milestones'], $ms);
        $p['completed'] = $done;
        return ['progress' => $p, 'delta' => $gained / $n, 'milestones' => $ms, 'completed' => $done && $gained > 0];
    }

    public function describe(array $o): array
    {
        $p = $o['progress']; $pts = $o['config']['points']; $n = count($pts);
        if ($p['next'] >= $n) return ['summary' => "All $n waypoints visited", 'percent' => 100];
        return ['summary' => sprintf('Next: %s (%d of %d)', $pts[$p['next']]['label'], $p['next'] + 1, $n), 'percent' => pct($p['next'] / $n)];
    }

    public function defaultTitle(array $c): string { return 'Visit ' . count($c['points']) . ' waypoints in order'; }
}

final class RegionsObjective implements ObjectiveHandler
{
    public function scale(array $o): float { return min(1.0, ((int)$o['config']['target'] - 1) / 4); }   // each region is ~28 km across
    public static function key(float $lat, float $lng): string
    {
        $d = OBJECTIVE_TYPES['regions']['cellDeg'];
        return (int)floor($lat / $d) . ':' . (int)floor($lng / $d);
    }

    public function validate(array $config, array $origin): array
    {
        $o = OBJECTIVE_TYPES['regions'];
        $t = int_in($config, 'target');
        if ($t === null || $t < $o['minTarget'] || $t > $o['maxTarget']) throw new ApiError("Region target must be {$o['minTarget']}–{$o['maxTarget']}.", 400, 'bad_objective');
        return ['target' => $t];
    }

    public function initialize(array $origin, array $c): array
    {
        return ['regions' => [self::key($origin['lat'], $origin['lng'])], 'milestones' => [], 'completed' => false];
    }

    public function evaluate(array $o, array $leg): array
    {
        $p = $o['progress']; $t = (int)$o['config']['target'];
        $k = self::key($leg['to']['lat'], $leg['to']['lng']);
        $gained = 0;
        if (!in_array($k, $p['regions'], true) && count($p['regions']) < $t) { $p['regions'][] = $k; $gained = 1; }
        $frac = count($p['regions']) / $t;
        $done = $frac >= 1;
        $ms = $gained ? newly_crossed($frac, $p['milestones']) : [];
        $p['milestones'] = array_merge($p['milestones'], $ms);
        $p['completed'] = $done;
        return ['progress' => $p, 'delta' => $gained / $t, 'milestones' => $done ? [] : $ms, 'completed' => $done && $gained > 0];
    }

    public function describe(array $o): array
    {
        $n = count($o['progress']['regions']); $t = (int)$o['config']['target'];
        return ['summary' => "$n of $t regions", 'percent' => pct($n / $t)];
    }

    public function defaultTitle(array $c): string { return "Visit {$c['target']} different regions"; }
}

final class GuardiansObjective implements ObjectiveHandler
{
    public function scale(array $o): float { return min(1.0, (int)$o['config']['target'] / REWARD_POLICY['objectiveReferenceCount']); }
    public function validate(array $config, array $origin): array
    {
        $o = OBJECTIVE_TYPES['guardians'];
        $t = int_in($config, 'target');
        if ($t === null || $t < $o['minTarget'] || $t > $o['maxTarget']) throw new ApiError("Guardian target must be {$o['minTarget']}–{$o['maxTarget']}.", 400, 'bad_objective');
        return ['target' => $t];
    }

    public function initialize(array $origin, array $c): array { return ['count' => 0, 'milestones' => [], 'completed' => false]; }

    public function evaluate(array $o, array $leg): array
    {
        $p = $o['progress']; $t = (int)$o['config']['target'];
        $gained = (!empty($leg['newQualifiedGuardian']) && $p['count'] < $t) ? 1 : 0;   // a person counts once, after a real leg
        $p['count'] += $gained;
        $frac = $p['count'] / $t;
        $done = $frac >= 1;
        $ms = $gained ? newly_crossed($frac, $p['milestones']) : [];
        $p['milestones'] = array_merge($p['milestones'], $ms);
        $p['completed'] = $done;
        return ['progress' => $p, 'delta' => $gained / $t, 'milestones' => $done ? [] : $ms, 'completed' => $done && $gained > 0];
    }

    public function describe(array $o): array
    {
        $n = (int)$o['progress']['count']; $t = (int)$o['config']['target'];
        return ['summary' => "$n of $t guardians", 'percent' => pct($n / $t)];
    }

    public function defaultTitle(array $c): string { return "Travel with {$c['target']} different guardians"; }
}

final class HomecomingObjective implements ObjectiveHandler
{
    public function scale(array $o): float { return scale_m(2 * (float)$o['config']['awayM']); }
    public function validate(array $config, array $origin): array
    {
        $o = OBJECTIVE_TYPES['homecoming'];
        $a = num($config, 'awayM');
        if ($a === null || $a < $o['minAwayM'] || $a > $o['maxAwayM']) throw new ApiError(sprintf('Away distance must be between %s and %s.', fmt_dist($o['minAwayM']), fmt_dist($o['maxAwayM'])), 400, 'bad_objective');
        return ['awayM' => round($a), 'returnRadiusM' => $o['returnRadiusM']];
    }

    public function initialize(array $origin, array $c): array
    {
        return ['homeLat' => round($origin['lat'], 6), 'homeLng' => round($origin['lng'], 6), 'farthestM' => 0.0, 'lastM' => 0.0, 'phase' => 'outbound', 'milestones' => [], 'completed' => false];
    }

    public function evaluate(array $o, array $leg): array
    {
        $p = $o['progress']; $c = $o['config'];
        $dHome = haversine($leg['to']['lat'], $leg['to']['lng'], $p['homeLat'], $p['homeLng']);
        $before = (float)$p['farthestM'];
        $p['farthestM'] = round(max($before, $dHome - $leg['to']['acc']), 1);
        $p['lastM'] = round($dHome, 1);
        $delta = (min($p['farthestM'], $c['awayM']) - min($before, $c['awayM'])) / $c['awayM'] * 0.5;
        $ms = [];
        $done = false;
        if ($p['phase'] === 'outbound' && $p['farthestM'] >= $c['awayM']) {
            $p['phase'] = 'returning';
            if (!in_array(0, $p['milestones'], true)) { $ms[] = 0; $p['milestones'][] = 0; }
        } elseif ($p['phase'] === 'returning' && $dHome <= $c['returnRadiusM']) {
            $p['phase'] = 'home';
            $done = true;
            $delta += 0.5;
        }
        $p['completed'] = $done || !empty($o['progress']['completed']);
        return ['progress' => $p, 'delta' => $delta, 'milestones' => $ms, 'completed' => $done];
    }

    public function describe(array $o): array
    {
        $p = $o['progress']; $c = $o['config'];
        if ($p['phase'] === 'home' || !empty($p['completed'])) return ['summary' => 'Home again!', 'percent' => 100];
        if ($p['phase'] === 'returning') return ['summary' => 'Heading home · last seen ' . fmt_dist((float)$p['lastM']) . ' away', 'percent' => 50 + pct(1 - min(1, $p['lastM'] / max(1, $c['awayM']))) / 2];
        return ['summary' => 'Outbound: ' . fmt_dist((float)$p['farthestM']) . ' of ' . fmt_dist((float)$c['awayM']), 'percent' => pct($p['farthestM'] / $c['awayM']) / 2];
    }

    public function defaultTitle(array $c): string { return 'Go ' . fmt_dist((float)$c['awayM']) . ' away, then come home'; }
}

// ---------------------------------------------------------------------------
// Storage helpers
// ---------------------------------------------------------------------------

/** Validate a creator's objective list. Returns normalized [{type, title, config}]. */
function validate_objectives(mixed $list, array $origin): array
{
    if ($list === null || $list === []) return [];
    if (!is_array($list) || count($list) > MAX_OBJECTIVES_PER_ENTITY) throw new ApiError('At most ' . MAX_OBJECTIVES_PER_ENTITY . ' objectives per entity.', 400, 'bad_objective');
    $out = [];
    foreach (array_values($list) as $o) {
        if (!is_array($o)) throw new ApiError('Bad objective.', 400, 'bad_objective');
        $type = (string)($o['type'] ?? '');
        $h = objective_handler($type);
        $config = $h->validate(is_array($o['config'] ?? null) ? $o['config'] : [], $origin);
        $out[] = ['type' => $type, 'title' => text_in($o['title'] ?? null, 60) ?? $h->defaultTitle($config), 'config' => $config];
    }
    return $out;
}

function insert_objectives(PDO $pdo, int $itemId, array $list, array $origin): void
{
    $ins = $pdo->prepare('INSERT INTO objectives (item_id, position, type, title, config_json, progress_json, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ($list as $i => $o) {
        $ins->execute([$itemId, $i, $o['type'], $o['title'], jenc($o['config']), jenc(objective_handler($o['type'])->initialize($origin, $o['config'])), now()]);
    }
}

function load_objectives(PDO $pdo, int $itemId): array
{
    $st = $pdo->prepare('SELECT * FROM objectives WHERE item_id = ? ORDER BY position, id');
    $st->execute([$itemId]);
    $out = [];
    foreach ($st as $r) { $r['config'] = jdec($r['config_json']); $r['progress'] = jdec($r['progress_json']); $out[(int)$r['id']] = $r; }
    return $out;
}

/** Evaluate every active objective against a leg; returns only the ones that changed. */
function evaluate_objectives(array $objectives, array $leg): array
{
    $out = [];
    foreach ($objectives as $oid => $o) {
        if ($o['status'] !== 'active' || !isset(objective_handlers()[$o['type']])) continue;
        $r = objective_handler($o['type'])->evaluate($o, $leg);
        if ($r['delta'] <= 0 && !$r['milestones'] && !$r['completed'] && $r['progress'] == $o['progress']) continue;
        $out[$oid] = $r + ['type' => $o['type'], 'title' => $o['title']];
    }
    return $out;
}

function describe_objectives(array $objectives): array
{
    $out = [];
    foreach ($objectives as $o) {
        if (!isset(objective_handlers()[$o['type']])) continue;
        $d = objective_handler($o['type'])->describe($o);
        $out[] = [
            'id' => (int)$o['id'], 'type' => $o['type'], 'typeLabel' => OBJECTIVE_TYPES[$o['type']]['label'],
            'title' => $o['title'], 'status' => $o['status'], 'summary' => $d['summary'], 'percent' => $d['percent'],
            'config' => $o['config'], 'milestones' => count($o['progress']['milestones'] ?? []), 'completedAt' => $o['completed_at'] ? (int)$o['completed_at'] : null,
        ];
    }
    return $out;
}
