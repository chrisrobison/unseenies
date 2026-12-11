<?php
/**
 * Players: identity (secret token, stored hashed), levels, signup limits, public views.
 */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

function player_by_token(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
    $st = db()->prepare('SELECT * FROM players WHERE token_hash = ?');
    $st->execute([hash('sha256', $token)]);
    return $st->fetch() ?: null;
}

function find_player(int $id): array
{
    $st = db()->prepare('SELECT * FROM players WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: throw new ApiError('Player not found', 404, 'auth');
}

function create_player(string $ip): array
{
    $ipHash = hash('sha256', IP_SALT . '|' . $ip);
    $now = now();
    $token = bin2hex(random_bytes(24));
    $player = tx(function (PDO $pdo) use ($ipHash, $now, $token) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM signups WHERE ip_hash = ? AND at > ?');
        $st->execute([$ipHash, $now - 3600]);
        if ((int)$st->fetchColumn() >= ANTI_ABUSE['signupsPerIpPerHour']) {
            throw new ApiError('Too many new accounts from this network. Try again later.', 429, 'signup_limit');
        }
        $pdo->prepare('INSERT INTO signups (ip_hash, at) VALUES (?, ?)')->execute([$ipHash, $now]);
        $pdo->prepare('INSERT INTO players (token_hash, name, created_at, last_seen, points) VALUES (?, ?, ?, ?, ?)')
            ->execute([hash('sha256', $token), random_name(), $now, $now, ECONOMY['startingPoints']]);
        return find_player((int)$pdo->lastInsertId());
    });
    return [$player, $token];
}

function random_name(): string
{
    $adj  = ['Swift', 'Quiet', 'Lucky', 'Clever', 'Brave', 'Sly', 'Golden', 'Misty', 'Rusty', 'Neon', 'Cosmic', 'Sneaky', 'Jolly', 'Wild', 'Silver', 'Velvet'];
    $noun = ['Otter', 'Magpie', 'Fox', 'Raccoon', 'Heron', 'Badger', 'Crow', 'Gecko', 'Lynx', 'Moth', 'Pelican', 'Squirrel', 'Coyote', 'Owl', 'Seal', 'Wren'];
    return $adj[random_int(0, count($adj) - 1)] . ' ' . $noun[random_int(0, count($noun) - 1)] . ' ' . random_int(10, 99);
}

function level_for_xp(int $xp): int
{
    return (int)floor(sqrt($xp / ECONOMY['levelXpScale'])) + 1;
}

function xp_for_level(int $level): int
{
    return (int)(($level - 1) ** 2 * ECONOMY['levelXpScale']);
}

/** Active custody contracts. Unplaced legacy stash items have no contract, so they never count. */
function active_contract_count(int $pid): int
{
    $st = db()->prepare("SELECT COUNT(*) FROM custody_contracts WHERE guardian_id = ? AND status = 'active'");
    $st->execute([$pid]);
    return (int)$st->fetchColumn();
}

/** Compact player state returned after every authenticated call. */
function player_summary(array $p): array
{
    $xp = (int)$p['xp'];
    $level = level_for_xp($xp);
    return [
        'id'              => (int)$p['id'],
        'name'            => $p['name'],
        'points'          => (int)$p['points'],
        'xp'              => $xp,
        'level'           => $level,
        'levelXp'         => xp_for_level($level),
        'nextLevelXp'     => xp_for_level($level + 1),
        'activeContracts' => active_contract_count((int)$p['id']),
        'maxContracts'    => ANTI_ABUSE['maxActiveContracts'],
        'createdAt'       => (int)$p['created_at'],
    ];
}

function player_stats(int $pid): array
{
    $pdo = db();
    $q = fn(string $sql) => (function () use ($pdo, $sql, $pid) { $st = $pdo->prepare($sql); $st->execute([$pid]); return $st->fetchColumn(); })();
    return [
        'legsCompleted' => (int)$q("SELECT COUNT(*) FROM custody_contracts WHERE guardian_id = ? AND status = 'completed' AND eligible = 1"),
        'distanceM'     => (float)$q("SELECT COALESCE(SUM(effective_m), 0) FROM custody_contracts WHERE guardian_id = ? AND status = 'completed' AND eligible = 1"),
        'surrendered'   => (int)$q("SELECT COUNT(*) FROM custody_contracts WHERE guardian_id = ? AND status = 'surrendered'"),
        'expired'       => (int)$q("SELECT COUNT(*) FROM custody_contracts WHERE guardian_id = ? AND status = 'expired'"),
        'created'       => (int)$q("SELECT COUNT(*) FROM point_ledger WHERE player_id = ? AND reason = 'spend.create'"),
        'entitiesHelped'=> (int)$q('SELECT COUNT(*) FROM entity_guardians WHERE player_id = ? AND legs > 0'),
        'following'     => (int)$q('SELECT COUNT(*) FROM entity_followers WHERE player_id = ?'),
        'pointsEarned'  => (int)$q('SELECT COALESCE(SUM(amount), 0) FROM point_ledger WHERE player_id = ? AND amount > 0'),
        'pointsSpent'   => (int)-$q("SELECT COALESCE(SUM(amount), 0) FROM point_ledger WHERE player_id = ? AND amount < 0 AND reason LIKE 'spend.%'"),
    ];
}

/** Speed bump against GPS teleporting: movement since the last recorded fix must be plausible. */
function movement_ok(array $p, array $fix): bool
{
    if (ANTI_ABUSE['maxSpeedMps'] <= 0 || $p['last_fix_at'] === null) return true;
    $dt = now() - (int)$p['last_fix_at'];
    if ($dt > ANTI_ABUSE['speedWindowS']) return true;
    $moved = haversine((float)$p['last_lat'], (float)$p['last_lng'], $fix['lat'], $fix['lng']) - (float)$p['last_acc'] - $fix['acc'];
    return $moved <= ANTI_ABUSE['maxSpeedMps'] * max($dt, 1);
}

function assert_movement(array $p, array $fix): void
{
    if (!movement_ok($p, $fix)) throw new ApiError('Your location jumped too far, too fast. Give the GPS a minute to settle.', 409, 'teleport');
}

function record_fix(int $pid, array $fix): void
{
    $now = now();
    db()->prepare('UPDATE players SET last_lat = ?, last_lng = ?, last_acc = ?, last_fix_at = ?, last_seen = ? WHERE id = ?')
        ->execute([$fix['lat'], $fix['lng'], $fix['acc'], $now, $now, $pid]);
}

function throttle(array $p): void
{
    $now = Clock::nowF();
    if ($now - (float)$p['last_action_at'] < ANTI_ABUSE['actionCooldownS']) throw new ApiError('Easy there — one thing at a time.', 429, 'slow_down');
    db()->prepare('UPDATE players SET last_action_at = ? WHERE id = ?')->execute([$now, $p['id']]);
}
