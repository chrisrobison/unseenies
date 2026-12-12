# Unseenies — Catch, Carry & Release

A persistent, asynchronous, multiplayer, location-based AR game for phones. The real world is full of treasures, messages, artifacts and little **traveling Unseenies**. You don't keep what you find. You become its **guardian** for a while, carry it somewhere new, and release it for the next person.

> **Renamed from GemDrop.** Old `GEMDROP_*` environment variables, `data/gemdrop*.sqlite` database files and `gemdrop.*` browser storage keys are still picked up, so existing installs and logged-in players keep working. New installs should use `UNSEENIES_*`.


> **Leave the world more interesting than you found it.**
>
> Discover → Solve → Collect → Transport → Contribute → Release → Earn → Create

- **Frontend:** vanilla JavaScript ES modules, HTML and CSS. No framework, no bundler, no dependencies, no image assets (every coin, gem, robot and penguin is drawn procedurally).
- **Backend:** PHP 8.1+ JSON API (API-only, no PHP-rendered HTML) on SQLite with PDO and WAL.
- **No mandatory external services.** No message brokers, no background daemons, no map provider.

---

## The story

**They were always here. We just couldn't see them.**

Small, curious creatures called **Unseenies** have always lived alongside us, invisible to the eye. Researchers calibrating phone positioning kept finding "noise" that moved, remembered places and sometimes looked back. It wasn't noise. They built **the Lens** (this app) to tune in.

Nobody knows why, but an Unseenie only moves when someone carries it. The ones passed between many people stay bright; the ones kept on a shelf fade. That's where **Trailmates** come in: find one, carry it somewhere new, pass it on with a note for whoever is next. Every place an Unseenie visits glows a little brighter.

| Word | Means | In the code |
|---|---|---|
| Unseenies | the creatures | `unseenie` category |
| Glints | sparks they leave behind: coins, gems, treasure | `treasure` category |
| Trailmates | the players | players |
| the Lens | the app: radar, camera and AR | |
| guardian | the Trailmate currently carrying an Unseenie | custody contract |

The full lore, rules and voice are in [docs/STORY_BIBLE.md](docs/STORY_BIBLE.md). The story is told once on first launch (seven short animated scenes, `js/views/intro.js`) and can be replayed from **Profile → How it works → Replay the story**. All copy and vocabulary lives in `js/lore.js`; category labels come from `ENTITY_CATEGORIES` in `api/config.php`. The data model keeps the generic names (`entity`, `unseenie`, `treasure`) so the story can be re-skinned without touching gameplay.

## Quick start

```bash
cd unseenies
php -S 0.0.0.0:8000 dev-router.php
```

- **Desktop / development:** open <http://localhost:8000/?sim>. This is the **simulator**: a completely separate world with its own database, virtual GPS, time travel and test tools. See [Using the simulator](#using-the-simulator).
- **Phone:** camera, GPS and compass **require HTTPS**. Tunnel your dev server (`cloudflared tunnel --url http://localhost:8000` or `ngrok http 8000`), or deploy (below). Under `php -S`, the live world uses random spawning so there's something to find; production uses curated places.

The databases (`data/unseenies.sqlite`, `data/unseenies-sim.sqlite`) are created and migrated automatically on first request.

---

## How to play

1. **Explore.** The radar and camera views show what's around you. Badges mark entities with a 🔒 challenge, a 🎯 mission, a 🏆 completed mission, ★ yours, or 👁 met on an earlier visit.
2. **Discover.** Tap something to open its discovery sheet: name, story, mission progress, challenge, and the **custody terms** (minimum distance, deadline, early bonus, penalty). You see these before you accept anything.
3. **Solve.** Some entities are protected by a riddle, a multiple-choice question, or "visit this place first". Solving grants a 30-minute collection authorization. It reserves nothing, so someone else can still get there first.
4. **Collect.** Within pickup range (15–45 m, depending on GPS accuracy), accept custody. You can look after up to 3 things at once.
5. **Transport.** Carry it at least the policy's minimum distance before the deadline. The **Carrying** tab shows live distance, time left and the estimated reward. A green **Release ✓** button appears once the leg is complete.
6. **Release.** The release sheet shows the server's reward quote. You can leave a diary entry, set a challenge for the next player, and choose to follow the entity's journey. Points are awarded **only** for completed transport legs and mission progress, never for just picking something up.
7. **Can't finish?** **Surrender** returns it to where you found it, with no reward and no penalty. If you ignore the deadline, it wanders back on its own and you lose 25 points.
8. **Create.** Spend points in the **Creation studio** (✦ tab) on messages, challenge drops, artifacts and quest items, with missions and challenges. **Unseenies are bred, not designed:** carry two of them, choose them as parents, and a newborn appears with a mix of their genes (see [Genetics](#genetics-and-breeding)). New accounts start at 0 points and earn their first creation by helping the world's existing entities.
9. **Follow.** The **Activity** tab tells you when the things you follow travel, meet new guardians, hit milestones or finish their missions. Every entity has a shareable public **passport** (`passport.html?e=CODE`) with its journey map, resting places, timeline and guardians.

---

## Using the simulator

The simulator is how you develop and test without traveling. Open `/?sim`.

**Isolation.** The simulator only runs when the **server** allows it (`UNSEENIES_SIM`; on by default only under `php -S`). It uses a **separate database** (`UNSEENIES_SIM_DB`) and **separate token storage** in the browser. Time travel, grants and teleporting exist only there; the API refuses them in the live world. A client header alone grants nothing.

| To exercise… | Do this |
|---|---|
| Movement | Tap the radar to walk there. **WASD / arrow keys** step (Shift = 25 m), **Q/E** turn. Drag in Camera view to look around. **Sim tools → Movement** sets walking speed or flies you to presets (Washington Square, Ferry Building, Seattle, London, Tokyo…). |
| Multiple players | **Sim tools → + New test player**, then switch between players from the same panel. |
| A full transport leg | Walk to a seeded item → **Collect** → accept custody → walk 300 m+ → **Sim tools → +1 hour** (legs under 60 s don't pay) → **Release ✓**. |
| Economy | **Sim tools → +100 / +500 points**, then **Show stats** for circulation, legs, points issued/spent/penalized, and completion rates. The profile (tap the points pill) shows the full ledger. |
| Creation | ✦ **Create** → pick category, look, name, custody policy, mission, challenge → **Create & place here**. For an Unseenie, collect two first, then pick them as parents. |
| Breeding | Collect two Unseenies (Sim tools → +100 points first), open ✦ **Create → Unseenie**, choose both parents, name the newborn. Check its passport for traits, generation and family. Parents rest for a day before parenting again. |
| Missions | Create an Unseenie with "Reach a destination → From here 2 km N". Switch players, collect it, walk north, release, and watch the progress, milestone and creator-bonus lines. Use "Famous place → Tokyo Station" plus ✈ Tokyo for long trips. |
| Challenges | Add a riddle when creating, switch players, answer it in the discovery sheet. Wrong answers are rate-limited. Location challenges: fly or walk to the place and tap "I'm here". |
| Deadlines & expiry | Collect something, then **Sim tools → +1 day / +3 days**. The contract expires, the penalty shows in the ledger, and the entity is back at its origin. **Run maintenance** processes everyone's overdue contracts, as cron would. |
| Following & passports | Follow an entity, have another test player carry it, check **Activity**. Open a passport → **Share** gives a public link (with `&sim`) that works without an account. |
| Anti-abuse | Re-collect your own release, hand an item back and forth between two test players, or fly 50 km and try to release. The release sheet explains why a leg won't pay. |

---

## Architecture

```
index.html, passport.html      static pages (the API never renders HTML)
css/style.css
js/app.js                      boot, GPS/compass wiring, world sync, HUD, view switching, render loop
js/state.js                    shared client state + tiny event bus
js/api.js                      fetch wrapper: env header, per-env token storage, requestId + safe retry
js/geo.js                      haversine/bearing, Kalman-smoothed GPS (+ raw accuracy, fix age), simulator movement, compass
js/economy.js                  client-side ESTIMATES from server-provided policy snapshots
js/radar.js, js/ar.js          radar and camera views
js/art/index.js                procedural art registry, badges, icons
js/art/gems.js | unseenies.js | objects.js   renderers (registerArt('penguin', fn) …)
js/views/discover.js           discovery sheet, challenge solving, accepting custody
js/views/carry.js              Carrying cards, release sheet + quotes, surrender, settlement
js/views/create.js, forms.js   creation studio; location picker, challenge & mission builders
js/views/passport.js           passport renderer (in-app and public page)
js/views/feed.js, profile.js, sim.js
js/sound.js                    synthesized sound effects

api/index.php                  HTTP entry → api_handle()
api/bootstrap.php, config.php  loader; every balance/limit/registry constant
api/db.php                     connection, versioned migrations (PRAGMA user_version), tx()
api/lib/core.php               ApiError, Env (live/sim), Clock (deterministic/sim offset), input & geo helpers
api/lib/router.php             routes, auth, request idempotency, maintenance tick, envelope, public config
api/lib/economy.php            ledger_apply() (the only place points move), formulas, settlement
api/lib/custody.php            contracts, expiry, surrender, bounded maintenance
api/lib/objectives.php         ObjectiveHandler registry: distance, destination, waypoints, regions, guardians, homecoming
api/lib/challenges.php         ChallengeType registry: riddle, choice, location; authorizations
api/lib/entities.php           summaries, passports, insertion, curated/random spawning, geo-safety
api/lib/genetics.php         genomes: gene pairs, inheritance, mutation, phenotype, temperament voices
api/lib/events.php, players.php
api/actions/*.php              world, custody, create, challenge, social, admin/sim
bin/unseenies.php                admin CLI (maintenance, stats, places, reports, moderation)
tests/run.php, http_test.php   test suites (+ fixtures/ with a real v1 database)
docs/IMPLEMENTATION_PLAN.md    the plan written before implementation
```

**Correctness model.**

- Every state change runs in **one `BEGIN IMMEDIATE` transaction**: entity state, contract, objectives, events, feed rows and ledger rows commit together or not at all.
- Mutations (`pickup`, `drop`, `surrender`, `create`) require a client **`requestId`**, claimed inside that same transaction. A duplicate request replays the stored response (`"replayed": true`) and can never apply twice.
- **`point_ledger`** is append-only (database triggers block UPDATE/DELETE). Each award has a **unique idempotency key**: `transport:{contract}`, `milestone:{objective}:{index}`, `mission:{entity}`, `challenge:{challenge}`, `expire:{contract}`… The balance moves in the same statement batch, with `CHECK (points >= 0)`.
- **One active contract per entity** is enforced by a partial UNIQUE index, on top of revision-checked pickups.
- **Events** go in `item_log` (rebuilt in place from v1 with the same row IDs). Dispatch is synchronous: journey, feed, stats and future storytelling all read from the same rows.
- **Expiry** runs as a bounded batch on every API call (the caller's own overdue contracts first), and via `php bin/unseenies.php maintenance` from cron. It works while guardians are offline.

---

## Economy (defaults; all configurable)

| Rule | Default |
|---|---|
| Starting points | 0 (no starter pack) |
| Creation | treasure/message 50 · challenge drop 75 · Unseenie/artifact 100 · quest item 250 (needs 100 XP) |
| Pickup | earns nothing; opens a contract with a **snapshot** of the policy |
| Effective distance | `max(0, displacement(origin → release) − max(originAcc,5) − max(releaseAcc,5))`, net, not path length |
| Transport | `min(60, floor(10 + 10·log2(effective / minimum)))` if effective ≥ minimum, else no leg |
| Timing | first 25% of custody: +50% bonus line · 75–100%: transport falls linearly to 25% |
| Objective progress | up to 20/leg × mission size · milestone 50 × size · mission 100 × size, each once ever; at most one milestone paid per leg |
| Mission size | `objective scale` = real size vs. 20 km / 10 people (floor 0.2), so a 1 km "mission" can't mint hundreds of points |
| Solved challenge | +10, paid only when the following leg completes |
| Expiry | −25 (clamped at 0), entity returns to its last world location |
| Surrender | 0 points, entity returns to origin, challenge re-armed |
| Creator / rediscovery bonus | +5 each, experimental, capped per entity and per day, never for your own actions |
| Daily earn cap | 400 points per rolling 24 h |
| XP | = points earned; never spent, never decreases; level = ⌊√(xp/25)⌋ + 1 |

**Custody policies:** Relay 500 m / 2 h · Neighborhood 250 m / 24 h · City 1 km / 3 d · Standard 1 km / 7 d · Long-distance 50 km / 30 d · International 100 km / 60 d.

**Legs that complete but earn nothing:** under 60 s of custody; re-collecting your own release within 24 h; more than 3 rewarded hand-offs between the same two players in 7 days; returning the entity near one of its last 4 resting spots within 7 days, unless that completes a homecoming/waypoint goal. Flagged legs still move the entity, but don't advance missions or pay.

---

## Configuration (`api/config.php`)

| Group | What it controls |
|---|---|
| `ECONOMY`, `CREATION_COSTS`, `REWARD_POLICY`, `SECONDARY_REWARDS`, `LEGACY` | points, costs, every reward/penalty number, bonus caps, v1 grandfathering |
| `CUSTODY_POLICIES`, `UNSEENIE_MESSAGES` | distance/duration per policy; what Unseenies say as deadlines approach |
| `GENETICS`, `UNSEENIE_VOICES` | mutation rates, breeding cooldown, temperaments and Glint kinds (rank = dominance, weight = founder frequency), per-temperament voice lines |
| `ENTITY_CATEGORIES`, `ENTITY_APPEARANCES` | kinds of things, their costs/policies/XP gates; looks (`art` names a JS renderer) |
| `OBJECTIVE_TYPES`, `MAX_OBJECTIVES_PER_ENTITY`, `MILESTONE_FRACTIONS` | mission engine limits |
| `CHALLENGE_TYPES`, `CHALLENGE_LIMITS` | puzzle limits, authorization TTL, attempt rate limits, report threshold, max age |
| `SPAWN_POLICIES`, `RELEASE_ZONES` | `off` / `curated` / `random` seeding per environment; optional safe-zone-only releases |
| `ANTI_ABUSE` | capacity, cooldowns, speed/accuracy/fix-age checks, pair/revisit rules, creation & density limits, signup limits |

**Environment variables:** `UNSEENIES_DB`, `UNSEENIES_SIM_DB`, `UNSEENIES_SIM` (enable the simulator; never in production), `UNSEENIES_ADMIN_TOKEN` (enables the `stats` endpoint), `UNSEENIES_SALT` (IP hashing for signup limits), `UNSEENIES_SPAWN_MODE` (override the spawn mode), `UNSEENIES_DEBUG=1` (exception messages in 500 responses; development only).

**Adding a character:** add an entry to `ENTITY_APPEARANCES` (e.g. `'owl' => ['label' => 'Owl', 'art' => 'owl', 'color' => …, 'categories' => ['unseenie']]`) and `registerArt('owl', (ctx, look, size, t) => { … })` in `js/art/unseenies.js`. No gameplay code changes.

**Adding an objective or challenge type:** implement `ObjectiveHandler` (`validate`, `initialize`, `evaluate`, `describe`, `scale`, `defaultTitle`) or `ChallengeType` (`validate` → public/private split, `check`), register it, and add a config entry.

---

## API

`POST api/index.php?action=ACTION` with a JSON body; `X-Token: <token>` for players; `X-Unseenies-Env: sim` for the simulator. Responses are `{ok: true, …, player, serverTime, env}` or `{ok: false, error, code, …}`.

| Action | Body | Notes |
|---|---|---|
| `hello` | `{restore?}` | sign in, or create a player (token returned once); public `config` |
| `config` | — | public config without an account |
| `nearby` | `{lat, lng, acc, radius}` | entities with `rev`, badges data, policy |
| `entity` | `{id \| code, lat?, lng?}` | passport; works without a token; never includes answers or live guardian positions |
| `pickup` | `{id, rev?, lat, lng, acc, rawAcc, fixAgeMs, requestId}` | accepts custody → contract terms, previous guardian's note |
| `release_quote` | `{id, lat, lng, acc, …}` | authoritative estimate of what a release would pay now |
| `drop` | `{id, lat, lng, acc, …, note?, challenge?, follow?, requestId}` | releases a **specific** entity and settles the leg; `leg_incomplete` if too short |
| `surrender` | `{id, requestId}` | back to origin, no reward |
| `create` | `{category, appearance, name, description, policy, objectives[], challenge?, lat, lng, acc, requestId}` | spends points and places atomically. **Unseenies:** send `parents: [idA, idB]` instead of `appearance`; both must be in your custody |
| `inventory` | — | held entities with contracts; legacy stash allowance |
| `challenge_answer` | `{id, answer \| choice \| lat/lng}` | → `{solved, authorization}` |
| `challenge_remove` | `{id}` | challenge creator only |
| `ledger` | `{before?}` | point history + player stats |
| `follow` / `unfollow` | `{id}` | follow requires having discovered it |
| `feed` | `{before?}` | activity + following list |
| `report` | `{id, reason, note?}` | `unsafe_location`, `inappropriate`, `impossible_challenge`, `other` |
| `rename` | `{name}` | |
| `stats` | — | `X-Admin-Token` required |
| `sim_clock`, `sim_grant`, `sim_teleport`, `sim_maintenance`, `sim_stats` | | simulator only |

Common error codes: `too_far`, `gone`, `stale`, `capacity`, `challenge_required`, `leg_incomplete`, `insufficient_points`, `poor_accuracy`, `stale_fix`, `teleport`, `slow_down`, `too_crowded`, `create_limit`, `duplicate_request`, `sim_disabled`.

---

## Data model & migrations

Schema version 3 (`PRAGMA user_version`). Fresh databases run migrations 1 (the v1 schema), 2 and 3, so fresh and upgraded databases follow one code path. Migration 3 adds `genome_json`, `generation`, `parent_a`, `parent_b` and `last_bred_at` to `items`, and gives any existing Unseenie a founder genome.

- `items` stays the entity table. It gains `category`, `appearance`, `name`, `description`, `custody_policy`, `revision`, `unique_guardians`, `legacy`, `mission_completed_at`, `hidden_at`, `removed_at` and `place_id`. v1 columns keep their IDs and meaning: `minted_by` = creator, `holder_id` = guardian, `dropped_at` = last release, `hops` = pickups, `traveled_m` = displacement over eligible legs.
- New tables: `custody_contracts`, `objectives`, `challenges` (public/private JSON), `challenge_authorizations`, `challenge_attempts`, `point_ledger`, `entity_guardians`, `entity_encounters`, `entity_followers`, `activity_feed`, `reports`, `places`, `request_log`, `signups`, `meta`.
- **v1 upgrade:** every player, recovery code, item ID, note and journey row is preserved. Never-placed starter items become a **legacy stash**: no contract, no capacity use, 5 free placements, then 10 points each, never rewarded. Previously collected held items become **active contracts** with origin at their last world spot and a 7-day grace deadline.

---

## Genetics and breeding

Every Unseenie has a **genome**: a pair of alleles for each gene (species, two colours, pattern, accessory, temperament, Glint kind, Glint size, hardiness). What you see and hear (the *phenotype*) comes from `genome_express()`: dominant alleles show, recessive ones are carried and can reappear in children, colours blend, and temperaments are ranked (a second one speaks on alternating stages of its custody).

- **Founders** are seeded at curated places with random genomes. They are generation 0.
- **Breeding** (`create` with `category: 'unseenie'` and two `parents`): both parents must be in your custody, not removed, and rested (one-day cooldown after parenting). It costs the Unseenie price, runs in the usual single transaction, and places the newborn where you stand. Parents stay with you.
- **Inheritance:** per gene the child takes one random allele from each parent. Each gene has a 3% chance to mutate into a new variant (10% if the parents are related, i.e. share a parent). Mutations are recorded on the child.
- **Lineage:** `parent_a`, `parent_b` and `generation` give every passport a family tree; passports show traits, carried recessives and mutations. Raw alleles are never exposed.
- **Voice:** temperament picks what an Unseenie says as its custody runs down (`UNSEENIE_VOICES`).
- Tests swap `Genetics::$rng` for a scripted random source, so births are reproducible.
- **Not yet built:** pattern/accessory art overlays (they are stored and shown as traits), vitality and fading, and Glints that depend on the genome. See the story bible for the plan.

## Deploying

1. Copy the folder to the web root. PHP 8.1+ with `pdo_sqlite` (Apache or nginx + php-fpm).
2. Put the database **outside the web root** and make its directory writable (WAL needs the directory):
   `UNSEENIES_DB=/var/lib/unseenies/unseenies.sqlite` (`SetEnv` / php-fpm `env[]`), `chown www-data /var/lib/unseenies`.
3. Keep private paths private. `.htaccess` files deny `data/`, `api/lib`, `api/actions`, `bin`, `tests` and `docs` on Apache. On nginx:
   ```nginx
   location ~ ^/unseenies/(data|api/lib|api/actions|bin|tests|docs)/ { deny all; }
   location ~ ^/unseenies/api/(config|db|bootstrap)\.php$ { deny all; }
   ```
4. **HTTPS** (e.g. Let's Encrypt). Without it the browser won't give the page the camera or GPS.
5. Leave `UNSEENIES_SIM` unset in production (the simulator is then refused), set `UNSEENIES_SALT`, and optionally `UNSEENIES_ADMIN_TOKEN`.
6. Cron: `*/5 * * * * php /var/www/unseenies/bin/unseenies.php maintenance`
7. **Seed safe places.** Production spawning is `curated`: things only appear at admin-defined public places. Add parks, plazas and library steps:
   `php bin/unseenies.php place:add "Washington Square" 37.8008 -122.4103 25`
   To also restrict **releases and creations** to those places, set `RELEASE_ZONES['live'] = 'safe_zones'`.

**Admin CLI** (`--sim` targets the simulator DB): `maintenance`, `stats`, `place:add|list|remove`, `reports`, `entity:show|remove|restore ID-or-CODE`. Three independent unsafe/inappropriate reports hide an entity until reviewed. Two "impossible challenge" reports switch its challenge off.

---

## Testing

```bash
php tests/run.php          # in-process: temp SQLite + deterministic clock (≈300 assertions)
php tests/http_test.php    # real concurrency over HTTP (php -S with 6 workers, curl_multi)
```

`tests/run.php` covers all 16 acceptance scenarios from the spec, one test each:

1. Simultaneous collection has one winner.
2. Immediate release earns nothing.
3. A transport leg pays exactly once.
4. Destination progress is recorded.
5. No re-earning by going away and coming back.
6. The deadline penalty applies once and the entity returns.
7. Surrender pays nothing.
8. Creation with insufficient points fails.
9. Creation with enough points is atomic.
10. A challenge must be solved first.
11. An authorization dies when the entity's revision changes.
12. Carrying capacity is enforced.
13. Duplicate requests don't double-apply.
14. The real v1 database migrates intact.
15. The simulator can't touch production.
16. Public passports never leak answers or secrets.

It also covers the anti-abuse rules, every objective handler, mission completion, reward scaling, reports, rate limits and a full-loop integration test. `tests/http_test.php` covers 4 players grabbing one entity at once (×5 rounds), 5 identical release requests settling once, and simultaneous spending never going negative.

---

## Known limitations

- **GPS is 3–15 m accurate** outdoors (worse downtown), so pickup radii flex with accuracy. In camera view, nearby items are anchored to the compass direction their dropper faced, not to a surface.
- **Spoofing can't be prevented in a browser.** The server treats all positions as untrusted and relies on accuracy/freshness checks, speed checks, net-displacement rewards, caps, cooldowns and pair/revisit rules.
- **Geographic safety without a map provider** relies on curated places, optional safe-zone-only releases, reports and moderation. Random spawning stays in development and the simulator.
- **Accounts are anonymous browser tokens.** The recovery code is the only way to move an account between devices.

**Phase 6 (deliberately not built yet):** AI game master and Unseenie personalities, generated local missions, photo and QR challenges, multi-stage and cooperative quests, factions, push notifications. The entity/objective/challenge/event model is designed so these plug in as new handlers and event consumers.
