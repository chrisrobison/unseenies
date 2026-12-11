# Unseenies 2.0: implementation plan

Written before implementation. It covers the smallest set of changes to v1 that delivers the Catch, Carry & Release loop, then layers missions, challenges and social circulation onto the same entity/event model.

## Guiding decisions

- **Extend, don't replace.** The `items` table remains the entity table (IDs, serials, notes, journeys all survive). `item_log` is rebuilt in place into a structured event log with the same row IDs.
- **The server is the only authority on points.** The client shows estimates computed from server-provided policy snapshots. Every award, penalty and spend goes through one function (`ledger_apply`) inside the caller's transaction, keyed by a unique idempotency key.
- **One transaction per state change.** State, events, feed rows and ledger rows commit together (`BEGIN IMMEDIATE`). Mutating requests carry a client `requestId`. It is claimed inside that same transaction, so a duplicate HTTP request replays the stored response and can never apply twice.
- **No background processes.** Expiry runs as a bounded batch on every API call (plus the caller's own contracts), and as `php bin/unseenies.php maintenance` for cron.
- **Data-driven rules.** All costs, rewards, policies, limits, categories, appearances, objective and challenge types live in `api/config.php`. The public subset is served through `hello`.
- **Simulation is a different world.** `X-Unseenies-Env: sim` selects a separate SQLite file and is honoured only when the server enables it (`UNSEENIES_SIM`, on by default under `php -S` only). Time travel and grants exist only there.

## Code layout (PHP stays API-only)

```text
api/index.php            HTTP entry: headers + Api::handle()
api/bootstrap.php        loads config + lib + actions
api/config.php           every balance/limit/registry constant
api/db.php               connection, versioned migrations (user_version 1 → 2), tx()
api/lib/core.php         ApiError, Env, Clock (deterministic/sim offset), input + geo helpers
api/lib/router.php       routes, auth, request idempotency, maintenance tick, envelope
api/lib/events.php       record_event(), feed fan-out
api/lib/economy.php      ledger_apply(), transport formula, timing, settlement
api/lib/custody.php      contracts: open, expire, surrender, maintenance
api/lib/objectives.php   ObjectiveHandler registry (distance, destination, waypoints, regions, guardians, homecoming)
api/lib/challenges.php   ChallengeType registry (riddle, choice, location), authorizations
api/lib/entities.php     public/passport views, creation validation, spawns
api/lib/players.php      players, levels, signup limits
api/actions/*.php        one file per area (world, custody, create, challenge, social, admin/sim)
bin/unseenies.php          CLI: maintenance, stats, places, reports, remove/restore
tests/                   PHP test runner (temp DB, fixed clock) + HTTP concurrency test
```

## Schema migration v1 → v2

`PRAGMA user_version` drives an ordered list of migrations. Fresh databases run 1 (the v1 schema) and then 2, so both paths share code.

| Table | Change |
|---|---|
| `players` | + `points` (CHECK ≥ 0), `xp` (CHECK ≥ 0), `legacy_placed` |
| `items` | + `category`, `appearance` (= v1 `type`), `name`, `description`, `custody_policy`, `revision`, `unique_guardians`, `legacy`, `mission_completed_at`, `hidden_at`, `removed_at`, `place_id`. v1 columns are reused: `minted_by` = creator, `holder_id` = guardian, `dropped_at` = last release, `hops` = pickups, `traveled_m` = displacement |
| `item_log` | rebuilt with the same IDs: + `event` (`entity.created`, `entity.released`, …), `custody_id`, `meta_json`; `item_id` nullable |
| `custody_contracts` | new. Policy + reward snapshot JSON, origin/pickup fixes, deadline, status, settlement. Partial UNIQUE index: one active contract per entity |
| `objectives` | new. Type, config, progress JSON, status |
| `challenges` | new. `public_json` / `private_json`, version, status; one active per entity |
| `challenge_authorizations`, `challenge_attempts` | new. Bound to player, entity, challenge version and entity revision |
| `point_ledger` | new. Append-only (triggers block UPDATE/DELETE), UNIQUE `idempotency_key`, `balance_after` |
| `entity_guardians`, `entity_encounters`, `entity_followers`, `activity_feed`, `reports`, `places`, `request_log`, `signups`, `meta` | new |

Classifying held v1 items:

- Never dropped (`dropped_at IS NULL AND hops = 0`) → **legacy stash** (`legacy = 1`). These have no contract and don't count toward capacity. Placing one earns nothing; the first 5 placements are free, then each costs 10 points (bounded grandfathering).
- Previously collected → an **active contract** whose origin is the item's last world position, with a deadline of now + max(policy duration, 7-day grace). No retroactive penalties.
- Unique guardians are backfilled from pickup events. Creators auto-follow their placed items.

## API (same envelope: `POST api/index.php?action=…`, `X-Token`)

New or changed actions: `entity` (passport, works without an account), `pickup` (accepts custody), `drop` (explicit `id`, settles the leg), `release_quote`, `surrender`, `create`, `inventory`, `challenge_answer`, `challenge_remove`, `ledger`, `follow`, `unfollow`, `feed`, `report`, `stats` (admin token). Sim only: `sim_clock`, `sim_grant`, `sim_teleport`, `sim_maintenance`, `sim_stats`.

Every authenticated response includes `player` {points, xp, level, activeContracts} and `serverTime`. `pickup`, `drop`, `surrender` and `create` require `requestId`.

## Economy

`effective = max(0, displacement − max(originAcc, 5) − max(releaseAcc, 5))` from the contract's origin to the release fix. If `effective < minDistance`, `drop` is refused (`leg_incomplete`) and the UI offers an unrewarded **Surrender** instead. Otherwise, transport = `min(60, floor(10 + 10·log2(eff/min)))`, scaled by timing (first 25%: +50% bonus as its own line; 75–100%: linear fall to 25%). Objective progress pays up to 20/leg, each milestone 50 once, mission completion 100 once, and a solved challenge 10, paid only now. Expiry costs 25 (clamped at 0) and returns the entity to its contract origin.

Anti-abuse flags make a completed leg *ineligible* for rewards and objectives: under 60 s of custody, re-collecting your own release within 24 h, more than 3 rewarded hand-offs between the same two players in 7 days, or returning to a recent release spot. Other rules: a daily earn cap, a 3-contract limit, revision-checked pickups, speed and accuracy checks using raw accuracy and fix age, creation rate and density limits, per-IP signup limits, and attempt limits on challenges.

## Client

`app.js` is split into `ui.js`, `economy.js` (estimates), `art/` (gems, companions, objects behind a registry keyed by `art` name) and `views/` (discover, carry, passport, create, feed, profile, sim). Tabs become **Radar · Camera · ✦ Create · Carrying · Activity**, and the profile opens from the points pill. Nearby suppression switches from time-based to `revision`-based. The simulator gets a panel: test players, time travel, fly-to presets, grants, maintenance, economy stats. Sim tokens are stored under separate keys.

## Phasing

1. Migrations, entities, custody, ledger, settlement, surrender/expiry, creation, sim isolation, tests.
2. Companion art, passports, countdowns, messages, inventory cards.
3. Objective registry + rewards.
4. Challenge registry + authorizations + reports.
5. Follow/feed, public passport page, creator/rediscovery bonuses, stats.

Each phase leaves the game playable. Phase 6 (AI, photos, QR, factions, push) is out of scope.
