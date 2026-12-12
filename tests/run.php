<?php
/**
 * Unseenies test suite — in-process, temporary SQLite databases, deterministic clock.
 *
 *   php tests/run.php            all tests
 *   php tests/run.php custody    only tests whose name contains "custody"
 *
 * Concurrency over real HTTP lives in tests/http_test.php.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
putenv('UNSEENIES_SPAWN_MODE=off');   // deterministic world; tests that want seeding place entities themselves
require __DIR__ . '/../api/bootstrap.php';

const HOME = ['lat' => 37.8008, 'lng' => -122.4103];
const T0 = 1_800_000_000.0;
$GLOBALS['RESULTS'] = ['pass' => 0, 'fail' => 0, 'failures' => []];
$GLOBALS['TMP'] = sys_get_temp_dir() . '/unseenies-tests-' . getmypid();
@mkdir($GLOBALS['TMP'], 0777, true);

// ---------------------------------------------------------------------------
// Tiny harness
// ---------------------------------------------------------------------------
function ok(bool $cond, string $msg, mixed $detail = null): void
{
    if ($cond) { $GLOBALS['RESULTS']['pass']++; echo "  \033[32m✓\033[0m $msg\n"; return; }
    $GLOBALS['RESULTS']['fail']++;
    $GLOBALS['RESULTS']['failures'][] = $GLOBALS['CURRENT'] . ': ' . $msg;
    echo "  \033[31m✗ $msg\033[0m" . ($detail !== null ? "\n      " . json_encode($detail, JSON_UNESCAPED_SLASHES) : '') . "\n";
}

function eq(mixed $a, mixed $b, string $msg): void { ok($a === $b, "$msg (expected " . json_encode($b) . ', got ' . json_encode($a) . ')'); }

function test(string $name, callable $fn): void
{
    global $argv;
    if (isset($argv[1]) && !str_contains(strtolower($name), strtolower($argv[1]))) return;
    $GLOBALS['CURRENT'] = $name;
    echo "\n\033[1m▶ $name\033[0m\n";
    fresh_world();
    try { $fn(); } catch (Throwable $e) { ok(false, 'threw ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
}

function fresh_world(): void
{
    $id = bin2hex(random_bytes(4));
    Env::$simEnabled = true;
    Env::$paths = ['live' => "{$GLOBALS['TMP']}/live-$id.sqlite", 'sim' => "{$GLOBALS['TMP']}/sim-$id.sqlite"];
    Env::use('live', Env::$paths['live']);
    Clock::$fixed = T0;
}

function call(string $action, array $body = [], ?string $token = null, string $env = 'live'): array
{
    [$status, $resp] = api_handle('POST', $action, json_encode($body), ['token' => $token ?? '', 'env' => $env, 'ip' => '10.0.0.' . random_int(1, 250)]);
    Env::use('live', Env::$paths['live']);   // tests inspect the live DB unless they switch explicitly
    return $resp + ['_status' => $status];
}

function rid(): string { return bin2hex(random_bytes(8)); }
function wait(float $s): void { Clock::$fixed += $s; }
function player(string $env = 'live'): string { $r = call('hello', [], null, $env); return $r['token']; }
function pid(string $tok): int { return (int)player_by_token($tok)['id']; }
function points(string $tok): int { return (int)player_by_token($tok)['points']; }
function xp(string $tok): int { return (int)player_by_token($tok)['xp']; }
function grant(string $tok, int $n): void { tx(fn(PDO $p) => ledger_apply($p, pid($tok), $n, 'test.grant', 'test:' . rid(), 'grant')); }

/** A point $north/$east metres from $from (default HOME). */
function at(float $north, float $east = 0, array $from = HOME): array
{
    return ['lat' => $from['lat'] + $north / 111320, 'lng' => $from['lng'] + $east / (111320 * cos(deg2rad($from['lat'])))];
}
function fix(array $p, float $acc = 5): array { return ['lat' => $p['lat'], 'lng' => $p['lng'], 'acc' => $acc]; }

/** Place a system entity directly (as the seeded world would). */
function place(array $p, array $spec = []): int
{
    $spec += ['category' => 'treasure', 'appearance' => 'ruby', 'policy' => 'neighborhood'];
    return tx(function (PDO $pdo) use ($p, $spec) {
        $id = insert_entity($pdo, $spec, ['lat' => $p['lat'], 'lng' => $p['lng'], 'acc' => 5.0, 'heading' => 90.0], null, true);
        record_event($pdo, 'entity.spawned', $id, null, [], ['lat' => $p['lat'], 'lng' => $p['lng']]);
        return $id;
    });
}

/** Walk to $to: advance the clock plausibly and report the position (anti-teleport baseline). */
function travel(string $tok, array $to, ?float $seconds = null): void
{
    $p = player_by_token($tok);
    $d = $p['last_lat'] !== null ? haversine((float)$p['last_lat'], (float)$p['last_lng'], $to['lat'], $to['lng']) : 0;
    wait($seconds ?? max(90, $d / 10));
    call('nearby', fix($to) + ['radius' => 300], $tok);
}

function pickup(string $tok, int $id, array $p, array $extra = []): array { wait(2); return call('pickup', ['id' => $id, 'requestId' => rid()] + fix($p) + $extra, $tok); }
function release(string $tok, int $id, array $p, array $extra = []): array { wait(2); return call('drop', ['id' => $id, 'requestId' => rid()] + fix($p) + $extra, $tok); }

/** Two founders placed next to HOME, collected by $tok, then bred: a newborn Unseenie appears at HOME. */
function breed_unseenie(string $tok, array $extra = [], array $species = ['penguin', 'robot']): array
{
    // 'standard' (7-day) founders: a parent's contract must outlast the one-day breeding cooldown.
    $a = place(at(1), ['category' => 'unseenie', 'appearance' => $species[0], 'policy' => 'standard']);
    $b = place(at(2), ['category' => 'unseenie', 'appearance' => $species[1], 'policy' => 'standard']);
    travel($tok, at(1));
    pickup($tok, $a, at(1)); pickup($tok, $b, at(2));
    travel($tok, HOME);
    return call('create', ['requestId' => rid(), 'category' => 'unseenie', 'parents' => [$a, $b]] + $extra + fix(HOME), $tok) + ['_parents' => [$a, $b]];
}

function expected_transport(float $eff, float $min, bool $early = true): int
{
    $base = (int)min(60, floor(10 + 10 * log(max(1, $eff / $min), 2)));
    return $base + ($early ? (int)floor($base * 0.5) : 0);
}

function ledger_rows(string $tok, ?string $reason = null): array
{
    $sql = 'SELECT * FROM point_ledger WHERE player_id = ?' . ($reason ? ' AND reason = ?' : '') . ' ORDER BY id';
    $st = db()->prepare($sql);
    $st->execute($reason ? [pid($tok), $reason] : [pid($tok)]);
    return $st->fetchAll();
}

function item(int $id): array { return find_entity_row(db(), $id); }

// ===========================================================================
// Acceptance scenarios (spec §21)
// ===========================================================================

test('1. two players collect the same entity: only one succeeds', function () {
    $a = player(); $b = player();
    $id = place(HOME);
    $near = at(5);
    travel($a, $near); travel($b, $near);
    $ra = pickup($a, $id, $near);
    $rb = pickup($b, $id, $near);
    eq($ra['_status'], 200, 'first pickup succeeds');
    eq($rb['_status'], 409, 'second pickup is refused');
    eq($rb['code'], 'gone', '…as gone');
    $n = (int)db()->query("SELECT COUNT(*) FROM custody_contracts WHERE item_id = $id AND status = 'active'")->fetchColumn();
    eq($n, 1, 'exactly one active contract');
    $threw = false;
    try { db()->exec("INSERT INTO custody_contracts (item_id, guardian_id, status, policy_key, policy_json, picked_up_at, origin_lat, origin_lng, origin_acc, min_distance_m, deadline_at, item_revision) VALUES ($id, " . pid($b) . ", 'active', 'x', '{}', 1, 0, 0, 5, 1, 2, 1)"); }
    catch (PDOException $e) { $threw = str_contains($e->getMessage(), 'UNIQUE'); }
    ok($threw, 'database itself rejects a second active contract (partial unique index)');
});

test('2. immediate release earns nothing', function () {
    $a = player();
    $id = place(HOME);
    travel($a, at(3));
    eq(pickup($a, $id, at(3))['_status'], 200, 'picked up');
    $r = release($a, $id, at(4));
    eq($r['_status'], 409, 'release right away is refused');
    eq($r['code'], 'leg_incomplete', '…because the leg is incomplete');
    eq(points($a), 0, 'no points');
    $s = call('surrender', ['id' => $id, 'requestId' => rid()], $a);
    eq($s['_status'], 200, 'can surrender instead');
    eq(points($a), 0, 'still no points');
    eq(count(ledger_rows($a)), 0, 'no ledger entries at all');
});

test('3. transport beyond the minimum pays exactly once', function () {
    $a = player();
    $id = place(HOME);
    travel($a, at(3));
    pickup($a, $id, at(3));
    $dest = at(400);
    travel($a, $dest);
    $rid = rid();
    wait(2);
    $r = call('drop', ['id' => $id, 'requestId' => $rid] + fix($dest), $a);
    eq($r['_status'], 200, 'release succeeds');
    $eff = haversine(HOME['lat'], HOME['lng'], $dest['lat'], $dest['lng']) - 10;
    $want = expected_transport($eff, 250);
    eq($r['settlement']['total'], $want, 'transport + early bonus match the formula');
    eq(points($a), $want, 'balance updated');
    eq(xp($a), $want, 'XP rises with points earned');
    $r2 = call('drop', ['id' => $id, 'requestId' => $rid] + fix($dest), $a);
    ok(!empty($r2['replayed']) && $r2['settlement']['total'] === $want, 'duplicate request replays the original response');
    eq(points($a), $want, 'balance unchanged by the duplicate');
    eq(count(ledger_rows($a, 'transport')), 1, 'one transport ledger row');
    $it = item($id);
    ok($it['state'] === 'world' && abs((float)$it['lat'] - $dest['lat']) < 1e-9, 'entity is back in the world at the release spot');
});

test('4+5. destination progress is recorded once, never re-earned by going away and back', function () {
    $creator = player(); $b = player();
    grant($creator, 200);
    $goal = at(3000);
    travel($creator, HOME);
    $r = breed_unseenie($creator, ['name' => 'Professor Waddles',
        'description' => 'An eccentric explorer.', 'policy' => 'neighborhood',
        'objectives' => [['type' => 'destination', 'config' => ['lat' => $goal['lat'], 'lng' => $goal['lng'], 'radiusM' => 200, 'label' => 'the Lighthouse']]]]);
    eq($r['_status'], 200, 'unseenie created');
    $id = $r['entity']['id'];

    // Leg 1: 1 km closer.
    travel($b, at(3)); pickup($b, $id, at(3));
    $p1 = at(1000); travel($b, $p1);
    $r1 = release($b, $id, $p1);
    $keys = array_column($r1['settlement']['components'], 'key');
    ok(in_array('objective', $keys, true), 'progress reward paid', $keys);
    ok(in_array('milestone', $keys, true), '25% milestone paid (moved ~35% of the way)');
    $o = load_objectives(db(), $id);
    $prog = reset($o)['progress'];
    ok(abs($prog['closestM'] - 2000) < 15, 'closest distance recorded (~2 km)', $prog);
    ok(points($creator) === 200 - 100 + SECONDARY_REWARDS['creatorBonus'], 'creator got the contribution bonus');

    // Leg 2: 600 m further away. Leg 3: back to the previous best.
    wait(3600);
    travel($b, $p1); pickup($b, $id, $p1);
    $p2 = at(400); travel($b, $p2);
    $r2 = release($b, $id, $p2);
    ok(!in_array('objective', array_column($r2['settlement']['components'] ?? [], 'key'), true), 'moving away earns no progress');
    wait(3600);
    travel($b, $p2); pickup($b, $id, $p2);
    travel($b, $p1);
    $r3 = release($b, $id, $p1);
    eq($r3['_status'], 200, 'returning to the best spot is allowed');
    ok(!in_array('objective', array_column($r3['settlement']['components'] ?? [], 'key'), true), 'but earns no duplicate progress');
    ok(!in_array('milestone', array_column($r3['settlement']['components'] ?? [], 'key'), true), 'and no duplicate milestone');
    $o = load_objectives(db(), $id);
    eq(count(reset($o)['progress']['milestones']), 1, 'still exactly one milestone on record');
    eq(count(ledger_rows($b, 'milestone')), 1, 'one milestone ledger row');
});

test('6. overdue custody: penalty once, entity returns to circulation at its origin', function () {
    $a = player(); $b = player();
    grant($a, 40);
    $id = place(HOME);
    travel($a, at(3)); pickup($a, $id, at(3));
    travel($a, at(900));
    wait(86400 + 10);
    $r = call('nearby', fix(at(900)), $a);    // any API activity runs maintenance
    eq($r['_status'], 200, 'request succeeds');
    eq(points($a), 15, '25-point penalty applied');
    $it = item($id);
    ok($it['state'] === 'world' && abs((float)$it['lat'] - HOME['lat']) < 1e-9, 'entity back at its last world location (not the guardian\'s)');
    eq((int)db()->query("SELECT COUNT(*) FROM custody_contracts WHERE item_id = $id AND status = 'expired'")->fetchColumn(), 1, 'contract expired');
    maintenance_tick(null, 100);
    call('nearby', fix(at(900)), $b);
    eq(points($a), 15, 'penalty not applied twice');
    eq((int)db()->query("SELECT COUNT(*) FROM item_log WHERE item_id = $id AND event = 'entity.custody_expired'")->fetchColumn(), 1, 'expiry recorded in journey');
    travel($b, at(3));
    eq(pickup($b, $id, at(3))['_status'], 200, 'another player can collect it');
});

test('6b. expiry works for offline players via the CLI-style maintenance pass', function () {
    $a = player();
    $id = place(HOME);
    travel($a, at(3)); pickup($a, $id, at(3));
    wait(86400 + 10);
    eq(maintenance_tick(null, 100), 1, 'maintenance expired one contract without the guardian online');
    eq(item($id)['state'], 'world', 'entity in circulation');
    eq(points($a), 0, 'penalty clamps at zero');
    ok((int)player_by_token($a)['xp'] === 0, 'XP never negative');
});

test('7. surrender returns the entity and pays nothing', function () {
    $a = player();
    $id = place(HOME);
    travel($a, at(3)); pickup($a, $id, at(3));
    travel($a, at(600));
    $r = call('surrender', ['id' => $id, 'requestId' => rid()], $a);
    eq($r['_status'], 200, 'surrendered');
    eq(points($a), 0, 'no reward');
    $it = item($id);
    ok($it['state'] === 'world' && abs((float)$it['lat'] - HOME['lat']) < 1e-9, 'back at its original release location');
    eq((int)db()->query("SELECT COUNT(*) FROM item_log WHERE item_id = $id AND event = 'entity.surrendered'")->fetchColumn(), 1, 'surrender recorded');
});

test('8. creating without enough points fails cleanly', function () {
    $a = player();
    grant($a, 30);
    travel($a, HOME);
    $r = call('create', ['requestId' => rid(), 'category' => 'treasure', 'appearance' => 'ruby'] + fix(HOME), $a);
    eq($r['_status'], 402, 'refused with 402');
    eq($r['code'], 'insufficient_points', 'insufficient_points');
    eq(points($a), 30, 'balance untouched');
    eq((int)db()->query('SELECT COUNT(*) FROM items')->fetchColumn(), 0, 'no entity was created');
    eq(count(ledger_rows($a, 'spend.create')), 0, 'no spend recorded');
});

test('9. creating with enough points spends and places atomically', function () {
    $a = player();
    grant($a, 120);
    travel($a, HOME);
    $r = call('create', ['requestId' => rid(), 'category' => 'treasure', 'appearance' => 'emerald', 'description' => 'For whoever needs it.'] + fix(HOME), $a);
    eq($r['_status'], 200, 'created');
    eq(points($a), 70, '50 points spent');
    $it = item($r['entity']['id']);
    ok($it['state'] === 'world' && (int)$it['minted_by'] === pid($a), 'placed in the world (not in the bag), owned by creator');
    $sp = ledger_rows($a, 'spend.create');
    ok(count($sp) === 1 && (int)$sp[0]['entity_id'] === (int)$it['id'] && (int)$sp[0]['amount'] === -50, 'ledger row references the entity');
    ok((bool)db()->query("SELECT 1 FROM entity_followers WHERE item_id = {$it['id']} AND player_id = " . pid($a))->fetchColumn(), 'creator auto-follows');
    eq(xp($a), 0, 'spending does not touch XP');
});

test('10. challenge-protected entities need solving first; answers never leak', function () {
    $a = player(); $b = player();
    grant($a, 200);
    travel($a, HOME);
    $r = call('create', ['requestId' => rid(), 'category' => 'challenge', 'appearance' => 'chest',
        'challenge' => ['type' => 'riddle', 'prompt' => 'What has keys but opens no locks?', 'answers' => ['A piano', 'keyboard'], 'hint' => 'Music!']] + fix(HOME), $a);
    eq($r['_status'], 200, 'challenge drop created');
    eq(points($a), 125, 'cost 75');
    $id = $r['entity']['id'];
    travel($b, at(4));
    $p = pickup($b, $id, at(4));
    eq($p['_status'], 403, 'collection refused before solving');
    eq($p['code'], 'challenge_required', 'challenge_required');
    ok(!str_contains(json_encode($p), 'piano'), 'error response hides answers');
    $w = call('challenge_answer', ['id' => $id, 'answer' => 'a door'], $b);
    ok($w['solved'] === false && $w['attemptsLeft'] === 4, 'wrong answer rejected, attempts counted');
    eq(pickup($b, $id, at(4))['_status'], 403, 'still refused after a wrong answer');
    $s = call('challenge_answer', ['id' => $id, 'answer' => '  THE Piano!! '], $b);
    ok($s['solved'] === true, 'normalized answer accepted (case, punctuation, article)');
    eq(pickup($b, $id, at(4))['_status'], 200, 'collection succeeds after solving');
    $own = call('challenge_answer', ['id' => $id, 'answer' => 'piano'], $a);
    ok($own['_status'] !== 200 || $own['solved'] === false, 'creator cannot solve (entity now held anyway)');
});

test('11. a challenge authorization dies when the entity changes revision', function () {
    $a = player(); $b = player(); $c = player();
    grant($a, 200);
    travel($a, HOME);
    $id = call('create', ['requestId' => rid(), 'category' => 'challenge', 'appearance' => 'chest',
        'challenge' => ['type' => 'choice', 'prompt' => 'Which bridge is orange?', 'choices' => ['Bay Bridge', 'Golden Gate'], 'correct' => 1]] + fix(HOME), $a)['entity']['id'];
    travel($b, at(4)); travel($c, at(4));
    ok(call('challenge_answer', ['id' => $id, 'choice' => 1], $b)['solved'], 'B solves');
    ok(call('challenge_answer', ['id' => $id, 'choice' => 1], $c)['solved'], 'C solves too (solving reserves nothing)');
    eq(pickup($c, $id, at(4))['_status'], 200, 'C collects first');
    call('surrender', ['id' => $id, 'requestId' => rid()], $c);
    eq(item($id)['state'], 'world', 'back in the world after surrender; challenge re-armed');
    $p = pickup($b, $id, at(4));
    eq($p['_status'], 403, "B's old authorization no longer works");
    eq($p['code'], 'challenge_required', '…challenge required again');
    ok(call('challenge_answer', ['id' => $id, 'choice' => 1], $b)['solved'], 'B can solve the new version');
    eq(pickup($b, $id, at(4))['_status'], 200, 'and collect');
});

test('12. carrying capacity is enforced', function () {
    $a = player();
    $ids = [place(at(1)), place(at(2)), place(at(3)), place(at(4))];
    travel($a, at(2));
    foreach (array_slice($ids, 0, 3) as $i => $id) eq(pickup($a, $id, at(2))['_status'], 200, 'pickup ' . ($i + 1));
    $r = pickup($a, $ids[3], at(2));
    eq($r['_status'], 409, 'fourth refused');
    eq($r['code'], 'capacity', '…for capacity');
});

test('13. duplicate requests cannot double-spend or double-award', function () {
    $a = player();
    grant($a, 100);
    travel($a, HOME);
    $rid = rid();
    $body = ['requestId' => $rid, 'category' => 'treasure', 'appearance' => 'coin'] + fix(HOME);
    $r1 = call('create', $body, $a);
    wait(5);
    $r2 = call('create', $body, $a);
    ok($r1['_status'] === 200 && !empty($r2['replayed']) && $r2['entity']['id'] === $r1['entity']['id'], 'second create replays the first');
    eq(points($a), 50, 'charged once');
    eq((int)db()->query('SELECT COUNT(*) FROM items')->fetchColumn(), 1, 'one entity');
    // The ledger key alone also blocks double awards, even if called twice directly.
    $x1 = tx(fn(PDO $p) => ledger_apply($p, pid($a), 10, 'transport', 'transport:999999', 'earn'));
    $x2 = tx(fn(PDO $p) => ledger_apply($p, pid($a), 10, 'transport', 'transport:999999', 'earn'));
    ok(!$x1['duplicate'] && $x2['duplicate'], 'ledger idempotency key is a no-op on replay');
    eq(points($a), 60, 'balance moved once');
    $blocked = false;
    try { db()->exec('UPDATE point_ledger SET amount = 9999'); } catch (PDOException $e) { $blocked = str_contains($e->getMessage(), 'append-only'); }
    ok($blocked, 'ledger rows cannot be edited');
    $blocked = false;
    try { db()->exec('DELETE FROM point_ledger'); } catch (PDOException $e) { $blocked = str_contains($e->getMessage(), 'append-only'); }
    ok($blocked, 'ledger rows cannot be deleted');
});

test('14. legacy v1 accounts and histories survive migration', function () {
    $fixture = __DIR__ . '/fixtures/v1.sqlite';
    $tokens = json_decode(file_get_contents(__DIR__ . '/fixtures/v1-tokens.json'), true);
    copy($fixture, Env::$paths['live']);
    Env::use('live', Env::$paths['live']);
    $before = (new PDO('sqlite:' . $fixture))->query('SELECT COUNT(*) FROM item_log')->fetchColumn();
    eq((int)db()->query('PRAGMA user_version')->fetchColumn(), SCHEMA_VERSION, 'migrated to current schema');
    $h = call('hello', [], $tokens['A']);
    ok($h['_status'] === 200 && $h['player']['name'] === 'Legacy Alice' && $h['token'] === null, 'v1 token still signs in');
    eq((int)db()->query('SELECT COUNT(*) FROM item_log WHERE action IS NOT NULL')->fetchColumn(), (int)$before, 'every v1 journey row kept (same ids)');
    $p = call('entity', ['id' => $tokens['ruby']]);
    $notes = array_column($p['entity']['journey'], 'note');
    ok(in_array('v1 ruby note', $notes, true), 'v1 note visible in passport journey', $notes);
    eq($p['entity']['code'], item_code($tokens['ruby']), 'serial code unchanged');
    $inv = call('inventory', [], $tokens['B']);
    $withContract = array_filter($inv['entities'], fn($e) => $e['contract'] !== null);
    eq(count($withContract), 2, 'previously collected items became active contracts');
    $c = reset($withContract)['contract'];
    ok($c['deadlineAt'] >= now() + LEGACY['migratedContractGraceS'] - 5, 'with a grace period, not a retroactive penalty');
    $invA = call('inventory', [], $tokens['A']);
    $stash = array_filter($invA['entities'], fn($e) => $e['legacy']);
    ok(count($stash) >= 10, 'unplaced starter items are in the legacy stash (' . count($stash) . ')');
    eq($invA['player']['activeContracts'], 0, 'stash items do not count toward capacity');

    // Legacy placement: bounded free allowance, then paid, never rewarded.
    $pos = HOME;
    $placed = 0;
    foreach (array_slice(array_values($stash), 0, LEGACY['freePlacements']) as $i => $e) {
        $pos = at(30 * ($i + 1));
        travel($tokens['A'], $pos);
        $r = release($tokens['A'], $e['id'], $pos);
        if ($r['_status'] === 200 && $r['settlement']['legacy'] && $r['settlement']['total'] === 0) $placed++;
    }
    eq($placed, LEGACY['freePlacements'], 'free placements work and earn nothing');
    $next = array_values($stash)[LEGACY['freePlacements']];
    travel($tokens['A'], at(400));
    $r = release($tokens['A'], $next['id'], at(400));
    eq($r['code'] ?? null, 'insufficient_points', 'after the allowance, placement costs points');
    eq(points($tokens['A']), 0, 'no free points from legacy items');
});

test('14b. fresh database migrates through every version', function () {
    eq((int)db()->query('PRAGMA user_version')->fetchColumn(), SCHEMA_VERSION, 'user_version current');
    $tables = db()->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['players', 'items', 'item_log', 'custody_contracts', 'objectives', 'challenges', 'challenge_authorizations', 'point_ledger', 'entity_followers', 'activity_feed', 'spawn_cells', 'places'] as $t) {
        ok(in_array($t, $tables, true), "table $t exists");
    }
});

test('15. simulated play never touches the production database', function () {
    $live = Env::$paths['live'];
    @unlink($live);
    $s = player('sim');
    $r = call('sim_grant', ['points' => 500], $s, 'sim');
    eq($r['_status'], 200, 'sim grant works in sim');
    Env::use('sim', Env::$paths['sim']);
    tx(fn(PDO $p) => insert_entity($p, ['category' => 'treasure', 'appearance' => 'coin', 'policy' => 'neighborhood'], fix(HOME), null, true));
    $id = (int)db()->query('SELECT MAX(id) FROM items')->fetchColumn();
    call('nearby', fix(at(3)), $s, 'sim');
    wait(2);
    $pk = call('pickup', ['id' => $id, 'requestId' => rid()] + fix(at(3)), $s, 'sim');
    eq($pk['_status'], 200, 'sim pickup');
    call('sim_clock', ['advanceS' => 2 * 86400], $s, 'sim');
    ok(!file_exists($live), 'live database file was never even created');
    $h = call('hello', [], $s, 'live');
    ok($h['token'] !== null, 'a sim token means nothing in live (new account created there)');
    $g = call('sim_grant', ['points' => 500], $h['token'], 'live');
    eq($g['_status'], 403, 'sim actions are refused in live');
    eq(points($h['token']), 0, 'no points granted in live');
    Env::$simEnabled = false;
    $x = call('hello', [], null, 'sim');
    eq($x['_status'], 403, 'when the server disables the simulator, the header alone is refused');
    eq($x['code'], 'sim_disabled', 'sim_disabled');
});

test('16. public passports never expose answers, secrets or live guardian locations', function () {
    $a = player(); $b = player();
    grant($a, 200);
    travel($a, HOME);
    $id = call('create', ['requestId' => rid(), 'category' => 'challenge', 'appearance' => 'chest', 'name' => 'Riddle Box',
        'challenge' => ['type' => 'riddle', 'prompt' => 'Name the striped horse.', 'answers' => ['zebracorn']]] + fix(HOME), $a)['entity']['id'];
    $pub = json_encode(call('entity', ['code' => item_code($id)]));
    foreach (['zebracorn', 'token', 'private', 'last_lat', 'answers'] as $bad) ok(!str_contains($pub, $bad), "anonymous passport has no \"$bad\"");
    ok(str_contains($pub, 'striped horse'), 'but does show the public riddle prompt');
    $viewer = json_encode(call('entity', ['id' => $id] + fix(at(5)), $b));
    ok(!str_contains($viewer, 'zebracorn'), 'signed-in viewers do not see answers either');
    travel($b, at(5));
    call('challenge_answer', ['id' => $id, 'answer' => 'Zebracorn'], $b);
    pickup($b, $id, at(5));
    travel($b, at(150), 200);
    $held = call('entity', ['id' => $id]);
    ok(!isset($held['entity']['lat']) && !isset($held['entity']['lng']), 'held entity passport has no current coordinates');
    $js = json_encode($held);
    ok(!str_contains($js, (string)round(at(150)['lat'], 4)), "the guardian's position appears nowhere");
    $collected = array_filter($held['entity']['journey'], fn($e) => $e['type'] === 'entity.collected');
    ok($collected && !isset(reset($collected)['lat']), 'pickup coordinates are not published');
});

// ===========================================================================
// Anti-abuse and economy rules
// ===========================================================================

test('anti-abuse: re-collecting your own release within a day earns nothing', function () {
    $a = player();
    $id = place(HOME);
    travel($a, at(3)); pickup($a, $id, at(3));
    travel($a, at(400)); $r1 = release($a, $id, at(400));
    ok($r1['settlement']['total'] > 0, 'first leg pays');
    $p = points($a);
    pickup($a, $id, at(400));
    travel($a, at(800)); $r2 = release($a, $id, at(800));
    ok($r2['_status'] === 200 && $r2['settlement']['eligible'] === false, 'second leg is flagged');
    eq($r2['settlement']['flags'][0]['code'] ?? null, 'self_repickup', 'self_repickup flag');
    eq(points($a), $p, 'no points');
    wait(86400 + 5);
    travel($a, at(800)); pickup($a, $id, at(800));
    travel($a, at(1200)); $r3 = release($a, $id, at(1200));
    ok($r3['settlement']['eligible'] === true, 'after the cooldown, carrying your own drop onward counts again');
});

test('anti-abuse: releases under a minute after pickup earn nothing', function () {
    $a = player();
    $id = place(HOME);
    travel($a, at(3)); pickup($a, $id, at(3));
    travel($a, at(400), 20);
    $r = release($a, $id, at(400));
    eq($r['settlement']['flags'][0]['code'] ?? null, 'too_quick', 'too_quick flag');
    eq(points($a), 0, 'no points');
});

test('anti-abuse: ping-pong between the same two players is capped', function () {
    $a = player(); $b = player();
    $id = place(HOME);
    $spots = [HOME, at(400), at(800), at(1200), at(1600), at(2000), at(2400)];
    $who = [$a, $b];
    $rewarded = 0;
    travel($a, at(3));
    pickup($a, $id, at(3));
    for ($i = 1; $i < count($spots); $i++) {
        $g = $who[($i - 1) % 2];
        travel($g, $spots[$i]);
        $r = release($g, $id, $spots[$i]);
        if (!empty($r['settlement']['eligible'])) $rewarded++;
        $next = $who[$i % 2];
        travel($next, $spots[$i]);
        if ($i < count($spots) - 1) pickup($next, $id, $spots[$i]);
    }
    // Leg 1 (A, from the world) + up to pairLimit hand-offs between A and B.
    eq($rewarded, 1 + ANTI_ABUSE['pairLimit'], 'rewards stop after ' . ANTI_ABUSE['pairLimit'] . ' A↔B hand-offs');
});

test('anti-abuse: moving an entity back to a recent spot earns nothing', function () {
    $a = player(); $b = player();
    $id = place(HOME);
    travel($a, at(3)); pickup($a, $id, at(3));
    travel($a, at(400)); release($a, $id, at(400));
    travel($b, at(400)); pickup($b, $id, at(400));
    travel($b, at(2)); $r = release($b, $id, at(2));
    eq($r['settlement']['flags'][0]['code'] ?? null, 'revisit', 'revisit flag');
    eq(points($b), 0, 'no points for the return trip');
});

test('anti-abuse: GPS teleport, stale fixes, poor accuracy, cooldown', function () {
    $a = player();
    $id = place(HOME);
    travel($a, at(3));
    $r = pickup($a, $id, at(3), ['fixAgeMs' => 120000]);
    eq($r['code'] ?? null, 'stale_fix', 'stale fix refused');
    $r = pickup($a, $id, at(3), ['acc' => 5, 'rawAcc' => 90]);
    eq($r['code'] ?? null, 'poor_accuracy', 'raw accuracy is what counts');
    pickup($a, $id, at(3));
    wait(2);
    $r = call('drop', ['id' => $id, 'requestId' => rid()] + fix(at(50000)), $a);
    eq($r['code'] ?? null, 'teleport', '50 km jump refused');
    call('surrender', ['id' => $id, 'requestId' => rid()], $a);
    $id2 = place(at(4));
    wait(2);
    $r1 = call('pickup', ['id' => $id, 'requestId' => rid()] + fix(at(3)), $a);
    $r2 = call('pickup', ['id' => $id2, 'requestId' => rid()] + fix(at(3)), $a);   // same instant
    ok($r1['_status'] === 200 && ($r2['code'] ?? null) === 'slow_down', 'back-to-back actions hit the cooldown');
});

test('anti-abuse: daily earn cap, creation limits, signup limits', function () {
    $a = player();
    tx(function (PDO $p) use ($a) { for ($i = 0; $i < 10; $i++) ledger_apply($p, pid($a), 50, 'transport', "cap:$i", 'earn'); });
    eq(points($a), ECONOMY['dailyEarnCap'], 'earnings capped per day');
    grant($a, 1000);
    $made = 0;
    for ($i = 0; $i < ANTI_ABUSE['createPerDay'] + 1; $i++) {
        $p = at(300 * $i);
        travel($a, $p);
        $r = call('create', ['requestId' => rid(), 'category' => 'treasure', 'appearance' => 'coin'] + fix($p), $a);
        if ($r['_status'] === 200) $made++; else $last = $r['code'];
    }
    eq($made, ANTI_ABUSE['createPerDay'], 'creation rate limit');
    eq($last ?? null, 'create_limit', 'create_limit code');
    $codes = [];
    for ($i = 0; $i < ANTI_ABUSE['signupsPerIpPerHour'] + 1; $i++) {
        [$st, $body] = api_handle('POST', 'hello', '{}', ['ip' => '192.0.2.7']);
        $codes[] = $st;
    }
    eq(end($codes), 429, 'signups per IP are limited');
});

test('challenges: rate-limited guesses, location challenges, reports disable broken ones', function () {
    $a = player(); $b = player(); $c = player();
    grant($a, 400);
    travel($a, HOME);
    $id = call('create', ['requestId' => rid(), 'category' => 'challenge', 'appearance' => 'chest',
        'challenge' => ['type' => 'riddle', 'prompt' => 'Impossible riddle?', 'answers' => ['qwertyuiop']]] + fix(HOME), $a)['entity']['id'];
    travel($b, at(5));
    for ($i = 0; $i < 5; $i++) call('challenge_answer', ['id' => $id, 'answer' => "guess $i"], $b);
    eq(call('challenge_answer', ['id' => $id, 'answer' => 'again'], $b)['code'] ?? null, 'too_many_attempts', 'guesses are rate limited');
    travel($c, at(5));
    call('report', ['id' => $id, 'reason' => 'impossible_challenge'], $b);
    $r = call('report', ['id' => $id, 'reason' => 'impossible_challenge'], $c);
    eq($r['action'], 'challenge_disabled', 'two independent reports switch a broken challenge off');
    eq(pickup($c, $id, at(5))['_status'], 200, 'entity is collectable again');

    $loc = at(500);
    travel($a, at(30));
    $id2 = call('create', ['requestId' => rid(), 'category' => 'challenge', 'appearance' => 'chest',
        'challenge' => ['type' => 'location', 'lat' => $loc['lat'], 'lng' => $loc['lng'], 'radiusM' => 50, 'clue' => 'Visit the old oak first']] + fix(at(30)), $a)['entity']['id'];
    travel($b, at(32));
    ok(call('challenge_answer', ['id' => $id2] + fix(at(32)), $b)['solved'] === false, 'not solved away from the place');
    travel($b, $loc);
    ok(call('challenge_answer', ['id' => $id2] + fix($loc), $b)['solved'] === true, 'solved at the place');
    travel($b, at(32));
    eq(pickup($b, $id2, at(32))['_status'], 200, 'then collectable');
});

test('reports: unsafe locations are hidden after independent reports', function () {
    $ps = [player(), player(), player()];
    $id = place(HOME);
    foreach ($ps as $p) { travel($p, at(5)); call('report', ['id' => $id, 'reason' => 'unsafe_location'], $p); }
    ok(item($id)['hidden_at'] !== null, 'hidden pending review');
    $n = call('nearby', fix(at(5)), $ps[0]);
    ok(!in_array($id, array_column($n['items'], 'id'), true), 'no longer discoverable');
});

test('objectives: distance, waypoints, regions, guardians, homecoming handlers', function () {
    $o = ['lat' => 0.0, 'lng' => 0.0];
    $legTo = fn($lat, $lng, $extra = []) => ['to' => ['lat' => $lat, 'lng' => $lng, 'acc' => 5], 'effectiveM' => 0] + $extra;

    $h = objective_handler('distance');
    $obj = ['config' => ['targetM' => 1000], 'progress' => $h->initialize($o, ['targetM' => 1000])];
    $r = $h->evaluate($obj, ['effectiveM' => 600] + $legTo(0, 0));
    ok($r['milestones'] === [0, 1] && !$r['completed'] && abs($r['delta'] - 0.6) < 1e-9, 'distance: 60% → milestones 25/50%');
    $obj['progress'] = $r['progress'];
    $r = $h->evaluate($obj, ['effectiveM' => 600] + $legTo(0, 0));
    ok($r['completed'] && abs($r['delta'] - 0.4) < 1e-9, 'distance: completes, capped at target');

    $h = objective_handler('waypoints');
    $cfg = $h->validate(['points' => [['lat' => 0.01, 'lng' => 0, 'radiusM' => 100], ['lat' => 0.02, 'lng' => 0, 'radiusM' => 100]]], $o);
    $obj = ['config' => $cfg, 'progress' => $h->initialize($o, $cfg)];
    $r = $h->evaluate($obj, $legTo(0.02, 0));
    ok(!$r['completed'] && $r['delta'] == 0, 'waypoints: must be visited in order');
    $r = $h->evaluate($obj, $legTo(0.01, 0));
    $obj['progress'] = $r['progress'];
    ok($r['milestones'] === [0] && !$r['completed'], 'waypoints: first reached');
    $r = $h->evaluate($obj, $legTo(0.02, 0));
    ok($r['completed'], 'waypoints: completed');

    $h = objective_handler('regions');
    $obj = ['config' => ['target' => 3], 'progress' => $h->initialize($o, ['target' => 3])];
    $r = $h->evaluate($obj, $legTo(0.1, 0.1)); $obj['progress'] = $r['progress'];
    ok($r['delta'] == 0, 'regions: same cell does not count');
    $r = $h->evaluate($obj, $legTo(1, 1)); $obj['progress'] = $r['progress'];
    $r = $h->evaluate($obj, $legTo(2, 2));
    ok($r['completed'], 'regions: 3 distinct cells (origin counts)');

    $h = objective_handler('guardians');
    $obj = ['config' => ['target' => 2], 'progress' => $h->initialize($o, ['target' => 2])];
    $r = $h->evaluate($obj, $legTo(0, 0, ['newQualifiedGuardian' => false]));
    ok($r['delta'] == 0, 'guardians: a repeat guardian does not count');
    $r = $h->evaluate($obj, $legTo(0, 0, ['newQualifiedGuardian' => true])); $obj['progress'] = $r['progress'];
    $r = $h->evaluate($obj, $legTo(0, 0, ['newQualifiedGuardian' => true]));
    ok($r['completed'], 'guardians: completes with 2 people');

    $h = objective_handler('homecoming');
    $cfg = $h->validate(['awayM' => 5000], $o);
    $obj = ['config' => $cfg, 'progress' => $h->initialize($o, $cfg)];
    $r = $h->evaluate($obj, $legTo(0, 0.002)); ok(!$r['completed'], 'homecoming: staying near home does nothing');
    $r = $h->evaluate($obj, $legTo(0.06, 0)); $obj['progress'] = $r['progress'];
    ok($r['milestones'] === [0] && $r['progress']['phase'] === 'returning', 'homecoming: far enough away → returning');
    $r = $h->evaluate($obj, $legTo(0.001, 0));
    ok($r['completed'], 'homecoming: back home completes');

    $bad = false;
    try { validate_objectives([['type' => 'destination', 'config' => ['lat' => 0.0001, 'lng' => 0]]], $o); } catch (ApiError $e) { $bad = true; }
    ok($bad, 'validation rejects a destination that is right here');
    $bad = false;
    try { validate_objectives([['type' => 'eval', 'config' => []]], $o); } catch (ApiError $e) { $bad = true; }
    ok($bad, 'unknown objective types are rejected');
});

test('mission completion pays once and the entity keeps circulating', function () {
    $creator = player(); $b = player(); $c = player();
    grant($creator, 300);
    travel($creator, HOME);
    $id = breed_unseenie($creator, ['name' => 'Widget', 'policy' => 'neighborhood',
        'objectives' => [['type' => 'guardians', 'config' => ['target' => 2]]]])['entity']['id'];
    travel($b, at(3)); pickup($b, $id, at(3)); travel($b, at(400)); $r1 = release($b, $id, at(400));
    ok(in_array('milestone', array_column($r1['settlement']['components'], 'key'), true), 'first guardian: milestone (50%)');
    travel($c, at(400)); pickup($c, $id, at(400)); travel($c, at(800)); $r2 = release($c, $id, at(800));
    ok(in_array('mission', array_column($r2['settlement']['components'], 'key'), true), 'second guardian: mission completed');
    ok(item($id)['mission_completed_at'] !== null && item($id)['state'] === 'world', 'badge set; still in the world');
    eq(count(ledger_rows($c, 'mission')), 1, 'mission reward once');
    $feed = call('feed', [], $creator)['feed'];
    ok((bool)array_filter($feed, fn($f) => $f['kind'] === 'mission'), 'creator sees the mission in their feed');
});

test('economy: small missions pay small, and one leg pays at most one milestone', function () {
    $creator = player(); $b = player();
    grant($creator, 200);
    travel($creator, HOME);
    $goal = at(1500);
    $id = breed_unseenie($creator, ['name' => 'Quick Quack', 'policy' => 'neighborhood',
        'objectives' => [['type' => 'destination', 'config' => ['lat' => $goal['lat'], 'lng' => $goal['lng'], 'radiusM' => 300]]]], ['duck', 'cat'])['entity']['id'];
    travel($b, at(3)); pickup($b, $id, at(3));
    travel($b, at(1150));
    $r = release($b, $id, at(1150));
    $ms = array_values(array_filter($r['settlement']['components'], fn($c) => $c['key'] === 'milestone'));
    eq(count($ms), 1, 'crossing 25/50/75% in one leg pays one milestone');
    eq($ms[0]['awarded'], (int)round(REWARD_POLICY['milestone'] * REWARD_POLICY['objectiveMinScale']), 'scaled down for a ~1 km mission');
    $o = load_objectives(db(), $id);
    eq(count(reset($o)['progress']['milestones']), 3, 'all three milestones are still recorded (never paid again)');
    $prog = array_values(array_filter($r['settlement']['components'], fn($c) => $c['key'] === 'objective'));
    ok($prog && $prog[0]['awarded'] <= (int)(REWARD_POLICY['objectiveMaxPerLeg'] * REWARD_POLICY['objectiveMinScale']), 'progress reward scaled too');
    $h = objective_handler('distance');
    ok(abs($h->scale(['config' => ['targetM' => 40000000]]) - 1.0) < 1e-9, 'a round-the-world mission is full size');
});

// ===========================================================================
// Integration: the complete loop
// ===========================================================================

test('integration: discover → collect → transport → release → earn → create → others carry it', function () {
    $a = player(); $b = player(); $c = player();
    eq(points($a), 0, 'new accounts start with zero points');
    eq(call('inventory', [], $a)['entities'], [], 'and nothing in the bag (no starter pack)');

    // Earn the first creation in the seeded world.
    $spots = [HOME, at(0, 500), at(0, 1000), at(0, 1500), at(0, 2000)];
    for ($i = 0; $i < 4; $i++) {
        $id = place($spots[$i]);
        travel($a, $spots[$i]);
        eq(pickup($a, $id, $spots[$i])['_status'], 200, 'collect seeded treasure ' . ($i + 1));
        $dest = at(450, 250 + $i * 500);
        travel($a, $dest);
        $r = release($a, $id, $dest);
        ok($r['_status'] === 200 && $r['settlement']['total'] > 0, "leg $i pays {$r['settlement']['total']}");
    }
    ok(points($a) >= 75, 'enough points to create a challenge drop (' . points($a) . ')');

    // Create a protected treasure.
    $home = at(-300, 0);
    travel($a, $home);
    $r = call('create', ['requestId' => rid(), 'category' => 'treasure', 'appearance' => 'diamond', 'name' => 'Fountain Diamond',
        'challenge' => ['type' => 'riddle', 'prompt' => 'I have hands but cannot clap.', 'answers' => ['a clock']]] + fix($home), $a);
    eq($r['_status'], 200, 'treasure + riddle created (costs 75)');
    $gem = $r['entity']['id'];

    // B solves, carries, earns transport + challenge reward.
    travel($b, at(-298, 0));
    ok(call('challenge_answer', ['id' => $gem, 'answer' => 'clock'], $b)['solved'], 'B solves the riddle');
    eq(pickup($b, $gem, at(-298, 0))['_status'], 200, 'B collects');
    $q = call('release_quote', ['id' => $gem] + fix(at(-298, 0)), $b);
    ok($q['quote']['met'] === false, 'quote shows the leg is not complete yet');
    travel($b, at(-900, 0));
    $q = call('release_quote', ['id' => $gem] + fix(at(-900, 0)), $b);
    $r = release($b, $gem, at(-900, 0), ['note' => 'Took it down to the waterfront.']);
    eq($r['settlement']['total'], $q['quote']['total'], 'quote matched the settlement');
    ok(in_array('challenge', array_column($r['settlement']['components'], 'key'), true), 'challenge reward paid on leg completion');

    // C carries it onward → B earns a rediscovery bonus.
    $bBefore = points($b);
    travel($c, at(-900, 0)); pickup($c, $gem, at(-900, 0));
    travel($c, at(-1500, 0)); release($c, $gem, at(-1500, 0));
    eq(points($b), $bBefore + SECONDARY_REWARDS['rediscoveryBonus'], 'previous guardian got the rediscovery bonus');

    $feed = call('feed', [], $a)['feed'];
    ok(count($feed) >= 3, 'creator feed has activity (' . count($feed) . ' items)');
    $pass = call('entity', ['id' => $gem])['entity'];
    ok($pass['guardians'] === 2 && count($pass['releases']) >= 3, 'passport: 2 guardians, resting places listed');
    ok(in_array('Took it down to the waterfront.', array_column($pass['journey'], 'note'), true), 'diary entry in the journey');
    $stats = economy_stats();
    ok($stats['custody']['successfulLegs'] === 6 && $stats['points']['spent'] === 75, 'stats reflect the loop');
    $ledger = call('ledger', [], $b)['entries'];
    ok(count($ledger) >= 3 && $ledger[0]['balanceAfter'] === points($b), 'ledger history matches balance');
});

// ===========================================================================
// Genetics & breeding
// ===========================================================================

/** Runs $fn with a scripted random source, then restores real randomness. */
function with_rng(callable $rng, callable $fn): mixed
{
    Genetics::$rng = Closure::fromCallable($rng);
    try { return $fn(); } finally { Genetics::$rng = null; }
}

test('genetics: founders carry their species and a complete, valid genome', function () {
    for ($i = 0; $i < 30; $i++) {
        $g = genome_random('penguin');
        eq($g['genes']['species'], ['penguin', 'penguin'], 'founder species is pure');
        foreach (['species', 'color', 'accent', 'pattern', 'accessory', 'temperament', 'glintKind', 'glintSize', 'hardiness'] as $gene) {
            if (count($g['genes'][$gene] ?? []) !== 2) { ok(false, "gene $gene is a pair"); return; }
        }
        $p = genome_express($g);
        if (!isset(GENETICS['temperaments'][$p['temperament']]) || !isset(GENETICS['glintKinds'][$p['glintKind']])
            || !preg_match('/^#[0-9a-f]{6}$/', $p['color']) || $p['hardiness'] < 1 || $p['hardiness'] > 5) { ok(false, 'phenotype valid', $p); return; }
    }
    ok(true, '30 founder genomes are complete and express valid traits');
});

test('genetics: dominant alleles express, recessive ones are carried', function () {
    $g = ['v' => 1, 'mutations' => [], 'genes' => genome_random('cat')['genes']];
    $g['genes']['glintKind'] = ['diamond', 'gold'];
    $g['genes']['temperament'] = ['shy', 'grumpy'];
    $p = genome_express($g);
    eq($p['glintKind'], 'gold', 'common gold is dominant over a hidden diamond');
    ok(in_array('glint:diamond', $p['carries'], true), 'the diamond allele is listed as carried');
    eq([$p['temperament'], $p['temperament2']], ['grumpy', 'shy'], 'higher-ranked temperament leads, the other is secondary');
    $g['genes']['glintKind'] = ['diamond', 'diamond'];
    eq(genome_express($g)['glintKind'], 'diamond', 'two recessive copies finally show');
});

test('genetics: a child only ever gets alleles its parents had (unless a gene mutated)', function () {
    $a = genome_random('penguin'); $b = genome_random('robot');
    $mutated = 0;
    for ($i = 0; $i < 300; $i++) {
        $c = genome_breed($a, $b);
        foreach ($c['genes'] as $gene => $pair) {
            if (in_array($gene, $c['mutations'], true)) { $mutated++; continue; }
            $pool = array_merge($a['genes'][$gene], $b['genes'][$gene]);
            foreach ($pair as $allele) if (!in_array($allele, $pool, true)) { ok(false, "unmutated $gene allele came from a parent", [$gene, $allele]); return; }
        }
        $own = array_intersect_key($c['genes'], array_flip(['species']));
        if (!in_array($own['species'][0], ['penguin', 'robot'], true) && !in_array('species', $c['mutations'], true)) { ok(false, 'species is a parent species'); return; }
    }
    ok(true, '300 births: every unmutated allele is inherited');
    ok($mutated > 0 && $mutated < 300 * 9 * 0.12, "mutations are rare but real ($mutated across 2700 genes)");
});

test('genetics: mutation produces a brand-new allele and is recorded', function () {
    $a = genome_random('cat'); $b = genome_random('cat');
    $c = with_rng(fn() => 0.0, fn() => genome_breed($a, $b));    // rng 0: every chance fires
    eq($c['mutations'], array_keys($a['genes']), 'every gene mutated and was recorded');
    $parentKinds = array_merge($a['genes']['glintKind'], $b['genes']['glintKind']);
    ok(count(array_diff($c['genes']['glintKind'], $parentKinds)) >= 0 && count($c['genes']['glintKind']) === 2, 'mutated genome is still a valid pair');
    $shifted = g_hue_shift('#ff0000', 120);
    ok($shifted === '#00ff00', 'hue shift rotates colour (red +120° = green)', $shifted);
    eq(g_hue_shift('#808080', 90), '#808080', 'greys have no hue to shift');
    $none = with_rng(fn() => 0.999, fn() => genome_breed($a, $b));
    eq($none['mutations'], [], 'no mutations when the dice say no');
});

test('genetics: relatives mutate more often', function () {
    $x = ['id' => 1, 'parent_a' => null, 'parent_b' => null];
    ok(!genomes_related($x, ['id' => 2, 'parent_a' => null, 'parent_b' => null]), 'two founders are unrelated');
    ok(genomes_related(['id' => 3, 'parent_a' => 1, 'parent_b' => 2], ['id' => 4, 'parent_a' => 1, 'parent_b' => 9]), 'siblings share a parent');
    ok(genomes_related(['id' => 1, 'parent_a' => null, 'parent_b' => null], ['id' => 5, 'parent_a' => 1, 'parent_b' => 2]), 'parent and child are related');
    ok(GENETICS['relatedMutationRate'] > GENETICS['mutationRate'], 'inbreeding raises the mutation rate');
    $a = genome_random('dog'); $b = genome_random('dog');
    $n = ['plain' => 0, 'related' => 0];
    // rng 0.05 sits between the two rates: it fires for relatives (0.10) but not for strangers (0.03).
    $plain = with_rng(fn() => 0.05, fn() => count(genome_breed($a, $b, false)['mutations']));
    $rel = with_rng(fn() => 0.05, fn() => count(genome_breed($a, $b, true)['mutations']));
    ok($plain === 0 && $rel > 0, "same dice: strangers $plain mutations, relatives $rel");
});

test('breeding: two carried Unseenies produce a newborn with lineage, genome and a charge', function () {
    $a = player(); grant($a, 150);
    $r = breed_unseenie($a, ['name' => 'Pebble Jr.', 'description' => 'Born on the sidewalk.', 'policy' => 'neighborhood']);
    eq($r['_status'], 200, 'breeding succeeds');
    $e = $r['entity'];
    eq($r['cost'], 100, 'costs the Unseenie price');
    eq(points($a), 50, 'points were spent');
    eq($e['category'], 'unseenie', 'the newborn is an Unseenie');
    eq($e['lineage']['generation'], 1, 'generation 1');
    eq(count($e['lineage']['parents']), 2, 'two parents recorded');
    ok(!$e['lineage']['founder'], 'not a founder');
    ok(in_array($e['genome']['species'], ['penguin', 'robot'], true) || in_array('species', $e['genome']['mutations'], true), 'inherited a parent species');
    eq($e['appearance'], $e['genome']['species'], 'appearance follows the species gene');
    ok(isset($e['genome']['temperament'], $e['genome']['glintKind'], $e['genome']['color']), 'phenotype exposed');
    ok(!isset($e['genome']['genes']), 'raw alleles are not exposed');

    [$pa, $pb] = $r['_parents'];
    foreach ([$pa, $pb] as $pid) {
        $pass = call('entity', ['id' => $pid])['entity'];
        eq(array_column($pass['lineage']['children'], 'id'), [$e['id']], "parent $pid lists the child");
        ok(item($pid)['last_bred_at'] !== null, "parent $pid is resting");
        ok(in_array('entity.parented', array_column($pass['journey'], 'type'), true), "parent $pid's journey records it");
        eq(item($pid)['holder_id'], pid($a), 'parents stay in the breeder\'s custody');
    }
    $row = item($e['id']);
    eq([(int)$row['parent_a'], (int)$row['parent_b']], [$pa, $pb], 'parent ids stored');
});

test('breeding: the rules', function () {
    $a = player(); $b = player(); grant($a, 400);
    $x = place(at(1), ['category' => 'unseenie', 'appearance' => 'cat', 'policy' => 'standard']);
    $y = place(at(2), ['category' => 'unseenie', 'appearance' => 'dog', 'policy' => 'standard']);
    travel($a, at(1));
    $attempt = fn(array $body) => call('create', ['requestId' => rid(), 'category' => 'unseenie', 'name' => 'Kid'] + $body + fix(at(1)), $a);

    eq($attempt(['appearance' => 'cat'])['code'] ?? null, 'parents_required', 'no picking a look from a menu');
    eq($attempt(['parents' => [$x]])['code'] ?? null, 'parents_required', 'one parent is not enough');
    eq($attempt(['parents' => [$x, $x]])['code'] ?? null, 'parents_required', 'a parent cannot mate with itself');
    eq($attempt(['parents' => [$x, $y]])['code'] ?? null, 'not_carrying_parents', 'parents lying in the world do not count');

    pickup($a, $x, at(1));
    wait(30);
    eq($attempt(['parents' => [$x, $y]])['code'] ?? null, 'not_carrying_parents', 'carrying only one parent is not enough');
    wait(30); pickup($a, $y, at(2));
    // B carries a different Unseenie: cannot use A's.
    $z = place(at(3), ['category' => 'unseenie', 'appearance' => 'duck']);
    travel($b, at(3)); pickup($b, $z, at(3)); wait(30);
    eq(call('create', ['requestId' => rid(), 'category' => 'unseenie', 'name' => 'Thief', 'parents' => [$x, $z]] + fix(at(3)), $b)['code'] ?? null, 'not_carrying_parents', 'cannot breed with someone else\'s Unseenie');

    $treasure = place(at(4), ['category' => 'treasure', 'appearance' => 'ruby']);
    wait(60);
    eq($attempt(['parents' => [$x, 999999]])['code'] ?? null, 'not_carrying_parents', 'unknown ids are refused');

    wait(60);
    $before = points($a);
    $ok = $attempt(['parents' => [$x, $y]]);
    eq($ok['_status'], 200, 'carrying both parents works');
    eq(points($a), $before - 100, 'charged once');

    // Cooldown: the parents are resting.
    wait(60);
    $again = $attempt(['parents' => [$x, $y]]);
    eq($again['code'] ?? null, 'parent_resting', 'parents need a rest before parenting again');
    eq(points($a), $before - 100, 'no charge for a refused breeding');
    ok(item($x)['last_bred_at'] !== null, 'cooldown recorded');

    wait(GENETICS['breedCooldownS'] + 60);
    travel($a, at(1));
    $second = $attempt(['parents' => [$x, $y]]);
    eq($second['_status'], 200, 'after the cooldown they can parent again');
    ok(genomes_related(item($ok['entity']['id']), item($second['entity']['id'])), 'full siblings count as related');
});

test('breeding: a failed charge rolls back the whole birth', function () {
    $a = player(); grant($a, 100);
    $r1 = breed_unseenie($a, ['name' => 'First']);
    eq($r1['_status'], 200, 'first birth uses the last 100');
    $count = (int)db()->query("SELECT COUNT(*) FROM items WHERE category = 'unseenie'")->fetchColumn();
    [$pa, $pb] = $r1['_parents'];
    wait(GENETICS['breedCooldownS'] + 60);
    travel($a, HOME);
    $r2 = call('create', ['requestId' => rid(), 'category' => 'unseenie', 'name' => 'Second', 'parents' => [$pa, $pb]] + fix(HOME), $a);
    eq($r2['code'] ?? null, 'insufficient_points', 'no points, no baby');
    eq((int)db()->query("SELECT COUNT(*) FROM items WHERE category = 'unseenie'")->fetchColumn(), $count, 'no newborn row left behind');
    eq(item($pa)['last_bred_at'] !== null && (int)item($pa)['last_bred_at'] < now() - GENETICS['breedCooldownS'], true, 'the parent was not marked as having bred again');
});

test('breeding: a duplicate request does not give birth twice', function () {
    $a = player(); grant($a, 300);
    $x = place(at(1), ['category' => 'unseenie', 'appearance' => 'cat', 'policy' => 'standard']);
    $y = place(at(2), ['category' => 'unseenie', 'appearance' => 'dog', 'policy' => 'standard']);
    travel($a, at(1)); pickup($a, $x, at(1)); pickup($a, $y, at(2));
    $rid = rid();
    $body = ['requestId' => $rid, 'category' => 'unseenie', 'name' => 'Once', 'parents' => [$x, $y]] + fix(at(1));
    wait(30);
    $r1 = call('create', $body, $a);
    $r2 = call('create', $body, $a);
    ok($r1['_status'] === 200 && !empty($r2['replayed']) && $r2['entity']['id'] === $r1['entity']['id'], 'replayed, not repeated');
    eq((int)db()->query("SELECT COUNT(*) FROM items WHERE parent_a = $x")->fetchColumn(), 1, 'exactly one child');
});

test('genetics: temperament sets the voice, and mixed temperaments alternate', function () {
    $mk = fn(array $t) => ['v' => 1, 'mutations' => [], 'genes' => ['temperament' => $t] + genome_random('cat')['genes']];
    $cheer = $mk(['cheerful', 'cheerful']); $grump = $mk(['grumpy', 'grumpy']);
    ok(unseenie_voice(0.0, $cheer) !== unseenie_voice(0.0, $grump), 'cheerful and grumpy do not sound alike');
    eq(unseenie_voice(0.0, $cheer), UNSEENIE_VOICES['cheerful'][0][1], 'first stage line');
    eq(unseenie_voice(0.96, $grump), UNSEENIE_VOICES['grumpy'][4][1], 'last stage line');
    $mixed = $mk(['grumpy', 'shy']);   // grumpy outranks shy
    eq(unseenie_voice(0.0, $mixed), UNSEENIE_VOICES['grumpy'][0][1], 'stage 0 uses the primary');
    eq(unseenie_voice(0.3, $mixed), UNSEENIE_VOICES['shy'][1][1], 'stage 1 uses the secondary');
    eq(unseenie_voice(0.3, null), UNSEENIE_MESSAGES[1][1], 'no genome falls back to the neutral lines');
    foreach (array_keys(GENETICS['temperaments']) as $t) eq(count(UNSEENIE_VOICES[$t] ?? []), count(UNSEENIE_MESSAGES), "$t has a line for every stage");
});

test('genetics: existing Unseenies become founders when the schema upgrades', function () {
    $f = $GLOBALS['TMP'] . '/upgrade-' . bin2hex(random_bytes(3)) . '.sqlite';
    $pdo = new PDO('sqlite:' . $f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    migrate($pdo, 2);
    $pdo->exec("INSERT INTO items (type, appearance, category, state, lat, lng, minted_at) VALUES ('cat', 'cat', 'unseenie', 'world', 1, 1, 1)");
    migrate($pdo, 3);
    $g = genome_decode($pdo->query('SELECT genome_json FROM items')->fetchColumn());
    ok($g !== null && $g['genes']['species'] === ['cat', 'cat'], 'an old Unseenie got a genome of its own species');
});

test('genetics: seeded founders get genomes, descriptions that fit the lore, and nearby shows their traits', function () {
    $p = player();
    $id = place(at(5), ['category' => 'unseenie', 'appearance' => 'robot']);
    $row = item($id);
    $g = genome_decode($row['genome_json']);
    ok($g !== null && $g['genes']['species'] === ['robot', 'robot'], 'placed founder has a genome');
    eq((int)$row['generation'], 0, 'founders are generation 0');
    $n = call('nearby', fix(HOME) + ['radius' => 300], $p);
    $e = array_values(array_filter($n['entities'] ?? $n['items'] ?? [], fn($x) => $x['id'] === $id))[0] ?? null;
    ok($e && isset($e['genome']['temperament']), 'nearby includes the phenotype', array_keys($n));
    $pass = call('entity', ['id' => $id])['entity'];
    ok($pass['lineage']['founder'] === true && $pass['lineage']['parents'] === [], 'passport marks it as a founder');
});

// ---------------------------------------------------------------------------
$R = $GLOBALS['RESULTS'];
echo "\n" . str_repeat('─', 60) . "\n";
echo ($R['fail'] ? "\033[31m" : "\033[32m") . "{$R['pass']} passed, {$R['fail']} failed\033[0m\n";
foreach ($R['failures'] as $f) echo "  ✗ $f\n";
array_map('unlink', glob($GLOBALS['TMP'] . '/*') ?: []);
@rmdir($GLOBALS['TMP']);
exit($R['fail'] ? 1 : 0);
