<?php
/**
 * Real-concurrency tests over HTTP. Starts `php -S` with several workers on a temporary database
 * and fires simultaneous requests with curl_multi.
 *
 *   php tests/http_test.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!function_exists('curl_multi_init')) { echo "Skipping: the curl extension is not installed.\n"; exit(0); }
putenv('UNSEENIES_SPAWN_MODE=off');
require __DIR__ . '/../api/bootstrap.php';

$tmp = sys_get_temp_dir() . '/unseenies-http-' . getmypid();
@mkdir($tmp, 0777, true);
$db = "$tmp/live.sqlite";
$port = random_int(20000, 40000);
$root = realpath(__DIR__ . '/..');
$env = ['UNSEENIES_DB' => $db, 'UNSEENIES_SIM_DB' => "$tmp/sim.sqlite", 'UNSEENIES_SPAWN_MODE' => 'off', 'UNSEENIES_SIM' => '0', 'PHP_CLI_SERVER_WORKERS' => '6', 'UNSEENIES_DEBUG' => '1', 'PATH' => getenv('PATH')];
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$root/dev-router.php"], [1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes, $root, $env);
register_shutdown_function(function () use ($server, $tmp) {
    proc_terminate($server, 9);
    array_map('unlink', glob("$tmp/*") ?: []);
    @rmdir($tmp);
});
usleep(600000);

Env::$paths['live'] = $db;
Env::use('live', $db);
$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; $c ? $pass++ : $fail++; echo ($c ? "  \033[32m✓\033[0m " : "  \033[31m✗ ") . $m . "\033[0m\n"; }

function req(string $action, array $body, ?string $token): array
{
    global $port;
    $h = curl_init("http://127.0.0.1:$port/api/index.php?action=$action");
    curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => array_filter(['Content-Type: application/json', $token ? "X-Token: $token" : null])]);
    return [$h, $action];
}

/** Fire all requests at once; returns [[status, body], ...]. */
function parallel(array $reqs): array
{
    $m = curl_multi_init();
    foreach ($reqs as [$h]) curl_multi_add_handle($m, $h);
    do { curl_multi_exec($m, $running); curl_multi_select($m, 0.05); } while ($running);
    $out = [];
    foreach ($reqs as [$h]) { $out[] = [curl_getinfo($h, CURLINFO_HTTP_CODE), json_decode((string)curl_multi_getcontent($h), true)]; curl_multi_remove_handle($m, $h); }
    return $out;
}

function one(string $action, array $body, ?string $token = null): array { return parallel([req($action, $body, $token)])[0]; }
function rid(): string { return bin2hex(random_bytes(8)); }
$home = ['lat' => 37.8008, 'lng' => -122.4103];
$near = ['lat' => $home['lat'] + 0.00003, 'lng' => $home['lng'], 'acc' => 5];

$players = [];
for ($i = 0; $i < 4; $i++) { [, $b] = one('hello', []); $players[] = $b['token']; one('nearby', $near, $b['token']); }
$pid = fn(string $t) => (int)player_by_token($t)['id'];

echo "\n\033[1m▶ simultaneous pickups of the same entity\033[0m\n";
$rounds = 5; $clean = 0;
for ($r = 0; $r < $rounds; $r++) {
    db_reset(); Env::use('live', $db);
    $id = tx(fn(PDO $p) => insert_entity($p, ['category' => 'treasure', 'appearance' => 'coin', 'policy' => 'neighborhood'], $home + ['acc' => 5.0], null, true));
    sleep(2);   // action cooldown between rounds
    $res = parallel(array_map(fn($t) => req('pickup', ['id' => $id, 'requestId' => rid()] + $near, $t), $players));
    $codes = array_column($res, 0);
    sort($codes);
    if ($codes[0] === 200 && count(array_filter($codes, fn($c) => $c === 200)) === 1) $clean++;
    // free capacity for the next round
    foreach ($players as $t) foreach ((one('inventory', [], $t)[1]['entities'] ?? []) as $e) one('surrender', ['id' => $e['id'], 'requestId' => rid()], $t);
}
ok($clean === $rounds, "$rounds rounds × 4 players at once: exactly one winner every time");
db_reset(); Env::use('live', $db);
$active = (int)db()->query("SELECT COUNT(*) FROM custody_contracts WHERE status = 'active'")->fetchColumn();
ok($active === 0, 'no stray active contracts left behind');

echo "\n\033[1m▶ duplicate release requests arriving together\033[0m\n";
$t = $players[0];
$id = tx(fn(PDO $p) => insert_entity($p, ['category' => 'treasure', 'appearance' => 'ruby', 'policy' => 'neighborhood'], $home + ['acc' => 5.0], null, true));
sleep(2);
[$st] = one('pickup', ['id' => $id, 'requestId' => rid()] + $near, $t);
ok($st === 200, 'picked up');
// Pretend the player walked for a while: move their contract start back so the leg is "slow enough".
db_reset(); Env::use('live', $db);
db()->exec("UPDATE custody_contracts SET picked_up_at = picked_up_at - 600 WHERE item_id = $id AND status = 'active'");
db()->exec("UPDATE players SET last_fix_at = NULL WHERE id = " . $pid($t));
$dest = ['lat' => $home['lat'] + 0.004, 'lng' => $home['lng'], 'acc' => 5];
sleep(2);
$same = rid();
$res = parallel(array_map(fn() => req('drop', ['id' => $id, 'requestId' => $same] + $dest, $t), range(1, 5)));
$codes = array_column($res, 0);
$wins = array_filter($res, fn($r) => $r[0] === 200 && empty($r[1]['replayed']));
ok(count($wins) === 1, 'exactly one request settled the leg (' . implode(',', $codes) . ')');
ok(!array_filter($codes, fn($c) => !in_array($c, [200, 409, 429], true)), 'the rest were replays (200), in-flight duplicates (409) or cooled down (429)');
db_reset(); Env::use('live', $db);
$rows = (int)db()->query("SELECT COUNT(*) FROM point_ledger WHERE reason = 'transport' AND player_id = " . $pid($t))->fetchColumn();
ok($rows === 1, 'one transport ledger row');
$pts = (int)player_by_token($t)['points'];
$want = (int)reset($wins)[1]['settlement']['total'];
ok($pts === $want, "balance equals one settlement ($pts)");

echo "\n\033[1m▶ simultaneous spending from one balance\033[0m\n";
$t = $players[1];
db_reset(); Env::use('live', $db);
tx(fn(PDO $p) => ledger_apply($p, $pid($t), 100, 'test.grant', 'grant:' . rid(), 'grant'));
sleep(2);
$spots = [];
$res = parallel(array_map(fn($i) => req('create', ['requestId' => rid(), 'category' => 'treasure', 'appearance' => 'coin'] + $near, $t), range(1, 4)));
$made = count(array_filter($res, fn($r) => $r[0] === 200));
db_reset(); Env::use('live', $db);
$p = player_by_token($t);
ok((int)$p['points'] === 100 - 50 * $made && (int)$p['points'] >= 0, "balance never negative: $made created, " . $p['points'] . ' points left');
$items = (int)db()->query('SELECT COUNT(*) FROM items WHERE minted_by = ' . $pid($t))->fetchColumn();
ok($items === $made && $made <= 2, "entities created ($items) match what was paid for");
$codes = array_count_values(array_map(fn($r) => $r[1]['code'] ?? 'ok', $res));
foreach ($res as $r) if ($r[0] >= 500) echo '    500: ' . ($r[1]['error'] ?? '?') . "\n";
echo '    outcomes: ' . json_encode($codes) . "\n";

echo "\n" . ($fail ? "\033[31m" : "\033[32m") . "$pass passed, $fail failed\033[0m\n";
exit($fail ? 1 : 0);
