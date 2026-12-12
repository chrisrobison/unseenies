<?php
/**
 * Unseenies — SQLite connection, versioned migrations (PRAGMA user_version) and transactions.
 */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

const SCHEMA_VERSION = 3;

function db(): PDO
{
    global $UNSEENIES_PDO;
    if ($UNSEENIES_PDO instanceof PDO) return $UNSEENIES_PDO;

    $path = Env::$dbPath;
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Cannot create data directory: $dir");
    }
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT            => 5,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA synchronous = NORMAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $UNSEENIES_PDO = $pdo;
    migrate($pdo);
    return $pdo;
}

/** Forget the connection (tests and environment switches). */
function db_reset(): void
{
    global $UNSEENIES_PDO;
    $UNSEENIES_PDO = null;
}

function migrate(PDO $pdo, ?int $target = null): void
{
    $target ??= SCHEMA_VERSION;
    $migrations = [1 => 'migration_1_v1_schema', 2 => 'migration_2_catch_carry_release', 3 => 'migration_3_genome'];
    $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    while ($version < $target) {
        $next = $version + 1;
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            // Re-check under the write lock: another request may have migrated meanwhile.
            if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() >= $next) { $pdo->exec('COMMIT'); $version = $next; continue; }
            $migrations[$next]($pdo);
            $pdo->exec('PRAGMA user_version = ' . $next);
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
        $version = $next;
    }
}

/** Unseenies get a genome, a lineage and a breeding cooldown. Other entities leave these NULL. */
function migration_3_genome(PDO $pdo): void
{
    foreach (['genome_json TEXT', 'generation INTEGER NOT NULL DEFAULT 0', 'parent_a INTEGER', 'parent_b INTEGER', 'last_bred_at INTEGER'] as $col) {
        $pdo->exec("ALTER TABLE items ADD COLUMN $col");
    }
    // Unseenies that already exist become founders with a fresh genome of their own species.
    $st = $pdo->query("SELECT id, appearance FROM items WHERE category = 'unseenie' AND genome_json IS NULL");
    $up = $pdo->prepare('UPDATE items SET genome_json = ? WHERE id = ?');
    foreach ($st->fetchAll() as $r) {
        $species = isset(ENTITY_APPEARANCES[$r['appearance']]) ? $r['appearance'] : null;
        $up->execute([jenc(genome_random($species)), $r['id']]);
    }
}

function migration_now(): int { return Clock::$fixed !== null ? (int)Clock::$fixed : time(); }

/** The original v1 schema, unchanged, so fresh and upgraded databases share one path. */
function migration_1_v1_schema(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS players (
    id INTEGER PRIMARY KEY, token_hash TEXT NOT NULL UNIQUE, name TEXT NOT NULL,
    created_at INTEGER NOT NULL, last_seen INTEGER NOT NULL,
    last_lat REAL, last_lng REAL, last_acc REAL, last_fix_at INTEGER,
    last_action_at REAL NOT NULL DEFAULT 0, dropped INTEGER NOT NULL DEFAULT 0, collected INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS items (
    id INTEGER PRIMARY KEY, type TEXT NOT NULL,
    state TEXT NOT NULL CHECK (state IN ('world', 'held')),
    holder_id INTEGER REFERENCES players(id) ON DELETE SET NULL,
    lat REAL, lng REAL, acc REAL, heading REAL, note TEXT,
    dropped_by INTEGER REFERENCES players(id) ON DELETE SET NULL, dropped_at INTEGER,
    wild INTEGER NOT NULL DEFAULT 0,
    minted_by INTEGER REFERENCES players(id) ON DELETE SET NULL, minted_at INTEGER NOT NULL,
    hops INTEGER NOT NULL DEFAULT 0, traveled_m REAL NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS items_world  ON items(state, lat, lng);
CREATE INDEX IF NOT EXISTS items_holder ON items(holder_id, type) WHERE state = 'held';
CREATE TABLE IF NOT EXISTS item_log (
    id INTEGER PRIMARY KEY, item_id INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    action TEXT NOT NULL, player_id INTEGER, lat REAL, lng REAL, note TEXT, at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS item_log_item ON item_log(item_id, id);
CREATE TABLE IF NOT EXISTS spawn_cells (cell TEXT PRIMARY KEY, last_at INTEGER NOT NULL);
SQL);
}

/**
 * v2: generalized entities, custody contracts, objectives, challenges, ledger, social.
 * Preserves every player, token, item ID, note and journey row.
 */
function migration_2_catch_carry_release(PDO $pdo): void
{
    $now = migration_now();

    // --- players ------------------------------------------------------------
    $pdo->exec('ALTER TABLE players ADD COLUMN points INTEGER NOT NULL DEFAULT 0 CHECK (points >= 0)');
    $pdo->exec('ALTER TABLE players ADD COLUMN xp INTEGER NOT NULL DEFAULT 0 CHECK (xp >= 0)');
    $pdo->exec('ALTER TABLE players ADD COLUMN legacy_placed INTEGER NOT NULL DEFAULT 0');

    // --- items → entities --------------------------------------------------
    foreach ([
        "category TEXT NOT NULL DEFAULT 'treasure'",
        'appearance TEXT',
        'name TEXT',
        'description TEXT',
        "custody_policy TEXT NOT NULL DEFAULT 'neighborhood'",
        'revision INTEGER NOT NULL DEFAULT 1',
        'unique_guardians INTEGER NOT NULL DEFAULT 0',
        'legacy INTEGER NOT NULL DEFAULT 0',
        'mission_completed_at INTEGER',
        'hidden_at INTEGER',
        'removed_at INTEGER',
        'place_id INTEGER',
    ] as $col) {
        $pdo->exec("ALTER TABLE items ADD COLUMN $col");
    }
    $pdo->exec('UPDATE items SET appearance = type WHERE appearance IS NULL');
    $pdo->exec('CREATE INDEX IF NOT EXISTS items_minted ON items(minted_by, minted_at)');

    // --- item_log → structured event log (same table name and row IDs) -----
    $pdo->exec(<<<'SQL'
CREATE TABLE item_log_v2 (
    id         INTEGER PRIMARY KEY,
    event      TEXT    NOT NULL,           -- entity.created, entity.released, objective.completed, ...
    item_id    INTEGER REFERENCES items(id) ON DELETE CASCADE,
    player_id  INTEGER,
    custody_id INTEGER,
    lat        REAL,
    lng        REAL,
    note       TEXT,
    meta_json  TEXT,
    at         INTEGER NOT NULL,
    action     TEXT                        -- v1 action name, kept for old rows
);
INSERT INTO item_log_v2 (id, event, item_id, player_id, lat, lng, note, at, action)
SELECT id,
       CASE action WHEN 'mint' THEN 'entity.created' WHEN 'spawn' THEN 'entity.spawned'
                   WHEN 'drop' THEN 'entity.released' WHEN 'pickup' THEN 'entity.collected' ELSE 'legacy.' || action END,
       item_id, player_id, lat, lng, note, at, action
  FROM item_log;
DROP TABLE item_log;
ALTER TABLE item_log_v2 RENAME TO item_log;
CREATE INDEX item_log_item   ON item_log(item_id, id);
CREATE INDEX item_log_event  ON item_log(event, at);
CREATE INDEX item_log_player ON item_log(player_id, id);
SQL);

    // --- new tables --------------------------------------------------------
    $pdo->exec(<<<'SQL'
CREATE TABLE custody_contracts (
    id               INTEGER PRIMARY KEY,
    item_id          INTEGER NOT NULL REFERENCES items(id),
    guardian_id      INTEGER NOT NULL REFERENCES players(id),
    status           TEXT    NOT NULL CHECK (status IN ('active', 'completed', 'surrendered', 'expired', 'cancelled')),
    policy_key       TEXT    NOT NULL,
    policy_json      TEXT    NOT NULL,     -- snapshot: custody + reward policy at pickup time
    picked_up_at     INTEGER NOT NULL,
    pickup_lat REAL, pickup_lng REAL, pickup_acc REAL,
    origin_lat       REAL    NOT NULL,     -- where the entity lay when collected
    origin_lng       REAL    NOT NULL,
    origin_acc       REAL    NOT NULL,
    min_distance_m   REAL    NOT NULL,
    deadline_at      INTEGER NOT NULL,
    item_revision    INTEGER NOT NULL,
    prev_guardian_id INTEGER,              -- who released it last (pair-abuse checks, rediscovery bonus)
    prev_contract_id INTEGER,
    challenge_id     INTEGER,              -- challenge solved to collect it (reward pending)
    flags_json       TEXT,
    start_progress_json TEXT,
    legacy           INTEGER NOT NULL DEFAULT 0,
    settled_at       INTEGER,
    release_lat REAL, release_lng REAL, release_acc REAL,
    effective_m      REAL,
    eligible         INTEGER,
    points_awarded   INTEGER NOT NULL DEFAULT 0,
    settlement_json  TEXT
);
CREATE UNIQUE INDEX custody_one_active ON custody_contracts(item_id) WHERE status = 'active';
CREATE INDEX custody_guardian ON custody_contracts(guardian_id, status);
CREATE INDEX custody_deadline ON custody_contracts(deadline_at) WHERE status = 'active';

CREATE TABLE objectives (
    id            INTEGER PRIMARY KEY,
    item_id       INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    position      INTEGER NOT NULL DEFAULT 0,
    type          TEXT    NOT NULL,
    title         TEXT    NOT NULL,
    config_json   TEXT    NOT NULL,
    progress_json TEXT    NOT NULL,
    status        TEXT    NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'completed')),
    created_at    INTEGER NOT NULL,
    completed_at  INTEGER
);
CREATE INDEX objectives_item ON objectives(item_id, position);

CREATE TABLE challenges (
    id           INTEGER PRIMARY KEY,
    item_id      INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    type         TEXT    NOT NULL,
    public_json  TEXT    NOT NULL,     -- safe to show anyone
    private_json TEXT    NOT NULL,     -- answers / validation rules: NEVER serialized to clients
    version      INTEGER NOT NULL DEFAULT 1,
    status       TEXT    NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'completed', 'removed', 'disabled')),
    created_by   INTEGER,
    created_at   INTEGER NOT NULL,
    completed_by INTEGER,
    completed_at INTEGER,
    attempts     INTEGER NOT NULL DEFAULT 0,
    solves       INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX challenges_one_active ON challenges(item_id) WHERE status = 'active';

CREATE TABLE challenge_authorizations (
    id                INTEGER PRIMARY KEY,
    challenge_id      INTEGER NOT NULL REFERENCES challenges(id) ON DELETE CASCADE,
    challenge_version INTEGER NOT NULL,
    item_id           INTEGER NOT NULL,
    item_revision     INTEGER NOT NULL,
    player_id         INTEGER NOT NULL,
    created_at        INTEGER NOT NULL,
    expires_at        INTEGER NOT NULL,
    used_at           INTEGER
);
CREATE INDEX challenge_auth_lookup ON challenge_authorizations(item_id, player_id);

CREATE TABLE challenge_attempts (
    id           INTEGER PRIMARY KEY,
    challenge_id INTEGER NOT NULL,
    player_id    INTEGER NOT NULL,
    success      INTEGER NOT NULL,
    at           INTEGER NOT NULL
);
CREATE INDEX challenge_attempts_player ON challenge_attempts(player_id, at);

CREATE TABLE point_ledger (
    id              INTEGER PRIMARY KEY,
    player_id       INTEGER NOT NULL REFERENCES players(id),
    amount          INTEGER NOT NULL,          -- points actually applied (signed)
    xp              INTEGER NOT NULL DEFAULT 0,
    reason          TEXT    NOT NULL,
    entity_id       INTEGER,
    custody_id      INTEGER,
    event_id        INTEGER,
    idempotency_key TEXT    NOT NULL UNIQUE,
    balance_after   INTEGER NOT NULL,
    meta_json       TEXT,
    created_at      INTEGER NOT NULL
);
CREATE INDEX point_ledger_player ON point_ledger(player_id, id);
CREATE TRIGGER point_ledger_no_update BEFORE UPDATE ON point_ledger BEGIN SELECT RAISE(ABORT, 'point_ledger is append-only'); END;
CREATE TRIGGER point_ledger_no_delete BEFORE DELETE ON point_ledger BEGIN SELECT RAISE(ABORT, 'point_ledger is append-only'); END;

CREATE TABLE entity_guardians (
    item_id     INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    player_id   INTEGER NOT NULL,
    first_at    INTEGER NOT NULL,
    legs        INTEGER NOT NULL DEFAULT 0,   -- completed, reward-eligible legs
    distance_m  REAL    NOT NULL DEFAULT 0,
    last_leg_at INTEGER,
    PRIMARY KEY (item_id, player_id)
);

CREATE TABLE entity_encounters (
    item_id   INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    player_id INTEGER NOT NULL,
    first_at  INTEGER NOT NULL,
    near_at   INTEGER,                        -- been within pickup-ish range
    PRIMARY KEY (item_id, player_id)
);

CREATE TABLE entity_followers (
    item_id    INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    player_id  INTEGER NOT NULL,
    created_at INTEGER NOT NULL,
    auto       INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (item_id, player_id)
);
CREATE INDEX entity_followers_player ON entity_followers(player_id);

CREATE TABLE activity_feed (
    id         INTEGER PRIMARY KEY,
    player_id  INTEGER NOT NULL,
    event_id   INTEGER,
    item_id    INTEGER,
    kind       TEXT    NOT NULL,
    text       TEXT    NOT NULL,
    created_at INTEGER NOT NULL
);
CREATE INDEX activity_feed_player ON activity_feed(player_id, id);

CREATE TABLE reports (
    id           INTEGER PRIMARY KEY,
    player_id    INTEGER NOT NULL,
    item_id      INTEGER NOT NULL,
    challenge_id INTEGER,
    reason       TEXT    NOT NULL,
    note         TEXT,
    created_at   INTEGER NOT NULL,
    resolved_at  INTEGER,
    resolution   TEXT,
    UNIQUE (player_id, item_id, reason)
);

CREATE TABLE places (
    id         INTEGER PRIMARY KEY,
    name       TEXT    NOT NULL,
    lat        REAL    NOT NULL,
    lng        REAL    NOT NULL,
    radius_m   REAL    NOT NULL DEFAULT 20,
    spawn      INTEGER NOT NULL DEFAULT 1,   -- seed items here
    safe       INTEGER NOT NULL DEFAULT 1,   -- counts as a safe release zone
    active     INTEGER NOT NULL DEFAULT 1,
    last_spawn_at INTEGER,
    created_at INTEGER NOT NULL
);
CREATE INDEX places_geo ON places(active, lat, lng);

CREATE TABLE request_log (
    player_id     INTEGER NOT NULL,
    request_id    TEXT    NOT NULL,
    action        TEXT    NOT NULL,
    response_json TEXT,
    created_at    INTEGER NOT NULL,
    PRIMARY KEY (player_id, request_id)
);

CREATE TABLE signups (ip_hash TEXT NOT NULL, at INTEGER NOT NULL);
CREATE INDEX signups_ip ON signups(ip_hash, at);

CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT);
SQL);

    // --- classify held v1 items ---------------------------------------------
    // Never-placed starter items → legacy stash (no contract, bounded free placement).
    $pdo->exec("UPDATE items SET legacy = 1 WHERE state = 'held' AND dropped_at IS NULL AND hops = 0");

    // Previously collected items → active contracts with a grace period, origin = last world spot.
    $policy = CUSTODY_POLICIES['neighborhood'];
    $snapshot = jenc(['key' => 'neighborhood', 'custody' => $policy, 'reward' => REWARD_POLICY]);
    $deadline = $now + max($policy['maxDurationS'], LEGACY['migratedContractGraceS']);
    $held = $pdo->query("SELECT i.*, (SELECT MAX(at) FROM item_log l WHERE l.item_id = i.id AND l.event = 'entity.collected') AS picked
                           FROM items i WHERE i.state = 'held' AND i.legacy = 0")->fetchAll();
    $ins = $pdo->prepare("INSERT INTO custody_contracts (item_id, guardian_id, status, policy_key, policy_json, picked_up_at,
                              origin_lat, origin_lng, origin_acc, min_distance_m, deadline_at, item_revision, legacy, start_progress_json)
                          VALUES (?, ?, 'active', 'neighborhood', ?, ?, ?, ?, ?, ?, ?, 1, 1, '[]')");
    foreach ($held as $it) {
        if ($it['lat'] === null || $it['holder_id'] === null) {   // nothing to return to: treat as stash
            $pdo->prepare('UPDATE items SET legacy = 1 WHERE id = ?')->execute([$it['id']]);
            continue;
        }
        $ins->execute([$it['id'], $it['holder_id'], $snapshot, (int)($it['picked'] ?? $now),
            $it['lat'], $it['lng'], max((float)($it['acc'] ?? 10), 5.0), $policy['minDistanceM'], $deadline]);
    }

    // Backfill guardians and followers from history.
    $pdo->exec("INSERT OR IGNORE INTO entity_guardians (item_id, player_id, first_at)
                SELECT item_id, player_id, MIN(at) FROM item_log
                 WHERE event = 'entity.collected' AND player_id IS NOT NULL GROUP BY item_id, player_id");
    $pdo->exec('UPDATE items SET unique_guardians = (SELECT COUNT(*) FROM entity_guardians g WHERE g.item_id = items.id)');
    $pdo->exec("INSERT OR IGNORE INTO entity_followers (item_id, player_id, created_at, auto)
                SELECT id, minted_by, $now, 1 FROM items WHERE minted_by IS NOT NULL AND state = 'world'");
    $pdo->exec("INSERT OR IGNORE INTO entity_encounters (item_id, player_id, first_at, near_at)
                SELECT item_id, player_id, MIN(at), MIN(at) FROM item_log
                 WHERE event IN ('entity.collected', 'entity.released') AND player_id IS NOT NULL GROUP BY item_id, player_id");
}

/**
 * Single value from a query, with the cursor CLOSED. An unfinished SELECT keeps a WAL read snapshot
 * open on the connection; if another request commits meanwhile, this connection's next write or
 * BEGIN IMMEDIATE fails instantly with SQLITE_BUSY_SNAPSHOT. Use this for scalar reads outside tx().
 */
function db_value(string $sql, array $args = []): mixed
{
    $st = db()->prepare($sql);
    $st->execute($args);
    $v = $st->fetchColumn();
    $st->closeCursor();
    return $v;
}

/**
 * Run $fn inside a write transaction. BEGIN IMMEDIATE takes the write lock up front, which avoids
 * SQLite's "database is locked" upgrade deadlocks when two requests read-then-write concurrently.
 */
function tx(callable $fn): mixed
{
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $result = $fn($pdo);
        $pdo->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}
