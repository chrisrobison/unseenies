<?php
/** Admin statistics and simulator-only tools (never reachable in the live environment). */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

function economy_stats(): array
{
    $pdo = db();
    $one = fn(string $sql, array $a = []) => (function () use ($pdo, $sql, $a) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); })();
    $legs = (int)$one("SELECT COUNT(*) FROM custody_contracts WHERE status = 'completed' AND eligible = 1");
    $chAttempted = (int)$one('SELECT COUNT(*) FROM challenges WHERE attempts > 0');
    $rediscoverable = (int)$one("SELECT COUNT(*) FROM custody_contracts WHERE status = 'completed' AND eligible = 1 AND settled_at < ?", [now() - 86400]);
    $rediscovered = (int)$one("SELECT COUNT(DISTINCT prev_contract_id) FROM custody_contracts WHERE prev_contract_id IS NOT NULL");
    $objectives = (int)$one('SELECT COUNT(*) FROM objectives');
    return [
        'entities' => [
            'circulating'  => (int)$one("SELECT COUNT(*) FROM items WHERE state = 'world' AND removed_at IS NULL AND hidden_at IS NULL"),
            'held'         => (int)$one("SELECT COUNT(*) FROM items WHERE state = 'held' AND legacy = 0"),
            'legacyStash'  => (int)$one("SELECT COUNT(*) FROM items WHERE legacy = 1"),
            'playerCreated'=> (int)$one("SELECT COUNT(*) FROM items WHERE wild = 0 AND id IN (SELECT entity_id FROM point_ledger WHERE reason = 'spend.create')"),
            'systemCreated'=> (int)$one('SELECT COUNT(*) FROM items WHERE wild = 1'),
            'hidden'       => (int)$one('SELECT COUNT(*) FROM items WHERE hidden_at IS NOT NULL AND removed_at IS NULL'),
            'avgUniqueGuardians' => round((float)$one('SELECT AVG(unique_guardians) FROM items WHERE hops > 0'), 2),
        ],
        'custody' => [
            'active'            => (int)$one("SELECT COUNT(*) FROM custody_contracts WHERE status = 'active'"),
            'successfulLegs'    => $legs,
            'unrewardedLegs'    => (int)$one("SELECT COUNT(*) FROM custody_contracts WHERE status = 'completed' AND eligible = 0"),
            'surrenders'        => (int)$one("SELECT COUNT(*) FROM custody_contracts WHERE status = 'surrendered'"),
            'expired'           => (int)$one("SELECT COUNT(*) FROM custody_contracts WHERE status = 'expired'"),
            'avgCustodyHours'   => round((float)$one("SELECT AVG(settled_at - picked_up_at) FROM custody_contracts WHERE settled_at IS NOT NULL") / 3600, 2),
            'avgLegDistanceM'   => round((float)$one("SELECT AVG(effective_m) FROM custody_contracts WHERE status = 'completed' AND eligible = 1")),
        ],
        'objectives' => [
            'total' => $objectives,
            'completed' => (int)$one("SELECT COUNT(*) FROM objectives WHERE status = 'completed'"),
            'completionRate' => $objectives ? round((int)$one("SELECT COUNT(*) FROM objectives WHERE status = 'completed'") / $objectives, 3) : 0,
            'missionsCompleted' => (int)$one('SELECT COUNT(*) FROM items WHERE mission_completed_at IS NOT NULL'),
        ],
        'challenges' => [
            'active' => (int)$one("SELECT COUNT(*) FROM challenges WHERE status = 'active'"),
            'completed' => (int)$one("SELECT COUNT(*) FROM challenges WHERE solves > 0"),
            'completionRate' => $chAttempted ? round((int)$one('SELECT COUNT(*) FROM challenges WHERE solves > 0 AND attempts > 0') / $chAttempted, 3) : 0,
            'disabled' => (int)$one("SELECT COUNT(*) FROM challenges WHERE status = 'disabled'"),
        ],
        'points' => [
            'issued'    => (int)$one("SELECT COALESCE(SUM(amount), 0) FROM point_ledger WHERE amount > 0 AND reason NOT LIKE 'sim.%' AND reason NOT LIKE 'test.%'"),
            'spent'     => -(int)$one("SELECT COALESCE(SUM(amount), 0) FROM point_ledger WHERE reason LIKE 'spend.%'"),
            'penalties' => -(int)$one("SELECT COALESCE(SUM(amount), 0) FROM point_ledger WHERE reason LIKE 'penalty.%'"),
            'granted'   => (int)$one("SELECT COALESCE(SUM(amount), 0) FROM point_ledger WHERE reason LIKE 'sim.%' OR reason LIKE 'test.%'"),
            'inCirculation' => (int)$one('SELECT COALESCE(SUM(points), 0) FROM players'),
            'byReason'  => array_column($pdo->query('SELECT reason, SUM(amount) total FROM point_ledger GROUP BY reason ORDER BY total DESC')->fetchAll(), 'total', 'reason'),
        ],
        'rediscovery' => ['eligibleReleases' => $rediscoverable, 'rediscovered' => $rediscovered, 'rate' => $legs ? round($rediscovered / $legs, 3) : 0],
        'players' => [
            'total' => (int)$one('SELECT COUNT(*) FROM players'),
            'activeLast24h' => (int)$one('SELECT COUNT(*) FROM players WHERE last_seen > ?', [now() - 86400]),
        ],
        'reports' => ['open' => (int)$one('SELECT COUNT(*) FROM reports WHERE resolved_at IS NULL')],
        'env' => Env::$name,
        'generatedAt' => now(),
    ];
}

function action_stats(array $in, Ctx $ctx): array { return ['stats' => economy_stats()]; }

// --- simulator only (router refuses these outside the sim environment) --------

function sim_guard(): void
{
    if (!Env::isSim()) throw new ApiError('Simulator only.', 403, 'sim_only');   // belt and braces
}

function action_sim_clock(array $in, Ctx $ctx): array
{
    sim_guard();
    $offset = (int)(meta_get('clock_offset') ?? 0);
    if (!empty($in['reset'])) $offset = 0;
    else $offset += (int)clamp(num($in, 'advanceS', 0) ?? 0, 0, 90 * 86400);
    tx(fn() => meta_set('clock_offset', (string)$offset));
    Clock::$simOffset = $offset;
    $expired = maintenance_tick($ctx->pid(), 500);
    return ['clockOffsetS' => $offset, 'now' => now(), 'expired' => $expired];
}

function action_sim_grant(array $in, Ctx $ctx): array
{
    sim_guard();
    $n = (int)clamp(num($in, 'points', 100) ?? 100, 1, 10000);
    tx(fn(PDO $pdo) => ledger_apply($pdo, $ctx->pid(), $n, 'sim.grant', 'sim_grant:' . bin2hex(random_bytes(8)), 'grant'));
    return ['granted' => $n];
}

function action_sim_teleport(array $in, Ctx $ctx): array
{
    sim_guard();
    db()->prepare('UPDATE players SET last_fix_at = NULL WHERE id = ?')->execute([$ctx->pid()]);
    return ['teleportReady' => true];
}

function action_sim_maintenance(array $in, Ctx $ctx): array
{
    sim_guard();
    return ['expired' => maintenance_tick(null, 1000)];
}

function action_sim_stats(array $in, Ctx $ctx): array
{
    sim_guard();
    return ['stats' => economy_stats(), 'clockOffsetS' => Clock::offset()];
}
