<?php
/**
 * Unseenies 2.0 — every tunable value lives here. Treat all numbers as
 * experimental defaults; nothing else in the codebase should hardcode them.
 * The public subset is sent to clients by `hello` (see public_config()).
 */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

// ---------------------------------------------------------------------------
// Environments
// ---------------------------------------------------------------------------
// Environment variables are UNSEENIES_*; the pre-rename GEMDROP_* names still work.
function env_var(string $name) {
    $v = getenv('UNSEENIES_' . $name);
    return $v !== false ? $v : getenv('GEMDROP_' . $name);
}
// Existing installs keep their pre-rename database files until you move them.
function default_db_file(string $new, string $old): string {
    $dir = __DIR__ . '/../data/';
    return !is_file($dir . $new) && is_file($dir . $old) ? $dir . $old : $dir . $new;
}

// Production database. Point it OUTSIDE the web root in production.
define('DB_PATH', env_var('DB') ?: default_db_file('unseenies.sqlite', 'gemdrop.sqlite'));
// The simulator writes to a completely separate database.
define('SIM_DB_PATH', env_var('SIM_DB') ?: default_db_file('unseenies-sim.sqlite', 'gemdrop-sim.sqlite'));
// Simulator availability is a SERVER decision. Default: on under `php -S` (local dev), off everywhere
// else unless UNSEENIES_SIM=1 (e.g. a staging box). A client header alone can never enable it.
define('SIM_ENABLED', filter_var(
    env_var('SIM') !== false ? env_var('SIM') : (PHP_SAPI === 'cli-server' ? '1' : '0'),
    FILTER_VALIDATE_BOOLEAN
));
// Token for the `stats` endpoint (header X-Admin-Token). Empty = endpoint disabled (use the CLI).
define('ADMIN_TOKEN', env_var('ADMIN_TOKEN') ?: '');
// Development only: include exception messages in 500 responses.
define('DEBUG', env_var('DEBUG') === '1');
// Salt for hashing IP addresses used in signup rate limits.
define('IP_SALT', env_var('SALT') ?: 'unseenies-change-this-salt');

// ---------------------------------------------------------------------------
// ECONOMY
// ---------------------------------------------------------------------------
const ECONOMY = [
    'startingPoints' => 0,      // new accounts earn their first creation in the seeded world
    'dailyEarnCap'   => 400,    // max points earned per rolling 24 h (penalties/spends unaffected)
    'levelXpScale'   => 25,     // level = floor(sqrt(xp / scale)) + 1
];

const CREATION_COSTS = [
    'basic'     => 50,    // treasure or message
    'challenge' => 75,    // anything that ships with a collection challenge
    'unseenie' => 100,   // traveling Unseenie or artifact
    'quest'     => 250,   // advanced quest item
];

// Snapshotted into every custody contract when it starts.
const REWARD_POLICY = [
    'transportBase'   => 10,
    'transportFactor' => 10,
    'transportMax'    => 60,
    'earlyWindow'     => 0.25,  // first 25% of the custody period…
    'earlyBonus'      => 0.5,   // …earns +50% of the transport reward
    'lateStart'       => 0.75,  // after 75% the transport reward declines linearly…
    'lateFloor'       => 0.25,  // …to 25% at the deadline
    'expiryPenalty'   => 25,
    'minCustodyS'     => 60,    // legs shorter than this earn nothing
    'objectiveFullCreditFraction' => 0.05, // 5% of an objective in one leg = full objective reward
    'objectiveMaxPerLeg' => 20,
    'milestone'       => 50,
    'missionComplete' => 100,
    // Objective rewards scale with how big the mission really is, so a 1 km "mission" a friend can
    // finish in one walk can't mint hundreds of points. Full value at 20 km / 10 people or more.
    'objectiveReferenceM'     => 20000,
    'objectiveReferenceCount' => 10,
    'objectiveMinScale'       => 0.2,
    'milestonesPerLeg'        => 1,   // crossing several milestones in one leg pays only the highest
    'challengeSolved' => 10,    // paid only when the leg after solving completes
];

// Experimental incentives for making the world interesting to others.
const SECONDARY_REWARDS = [
    'enabled'           => true,
    'creatorBonus'      => 5,   // creator, when someone else advances their entity's mission
    'rediscoveryBonus'  => 5,   // previous guardian, when the next guardian completes a leg
    'perEntityDailyCap' => 3,   // per beneficiary per entity per 24 h
    'perPlayerDailyCap' => 50,  // per beneficiary per 24 h
];

// Grandfathering for v1 starter items that were never placed.
const LEGACY = [
    'freePlacements'         => 5,
    'placementCost'          => 10,
    'migratedContractGraceS' => 7 * 86400,
];

// ---------------------------------------------------------------------------
// CUSTODY_POLICIES
// ---------------------------------------------------------------------------
const CUSTODY_POLICIES = [
    'relay'         => ['label' => 'Relay',                  'minDistanceM' => 500,    'maxDurationS' => 2 * 3600],
    'neighborhood'  => ['label' => 'Neighborhood',           'minDistanceM' => 250,    'maxDurationS' => 86400],
    'city'          => ['label' => 'City',                   'minDistanceM' => 1000,   'maxDurationS' => 3 * 86400],
    'standard'      => ['label' => 'Standard traveler',      'minDistanceM' => 1000,   'maxDurationS' => 7 * 86400],
    'long'          => ['label' => 'Long-distance traveler', 'minDistanceM' => 50000,  'maxDurationS' => 30 * 86400],
    'international' => ['label' => 'International traveler', 'minDistanceM' => 100000, 'maxDurationS' => 60 * 86400],
];

// Shown on Unseenies as the deadline approaches (fraction of custody elapsed).
const UNSEENIE_MESSAGES = [
    [0.00, 'Where are we going?'],
    [0.25, "I'm ready for another adventure!"],
    [0.50, "I've still got places to visit."],
    [0.75, 'My next guardian is waiting for me.'],
    [0.95, "Thanks for the adventure. It's time for me to move on."],
];

// ---------------------------------------------------------------------------
// GENETICS: every Unseenie has a genome of gene PAIRS. A child takes one allele from each parent
// per gene; each gene may mutate. Phenotype (what you see) is derived from the pair.
// ---------------------------------------------------------------------------
const GENETICS = [
    'mutationRate'        => 0.03,   // per gene, per birth
    'relatedMutationRate' => 0.10,   // parents that share a parent (or are parent and child): odd mutations are likelier
    'breedCooldownS'      => 86400,  // a parent needs a day before it can parent again
    // Temperaments: `rank` decides which is expressed first (higher wins); `weight` is how common in founders.
    'temperaments' => [
        'curious'  => ['label' => 'Curious',  'rank' => 3, 'weight' => 20],
        'cheerful' => ['label' => 'Cheerful', 'rank' => 4, 'weight' => 20],
        'restless' => ['label' => 'Restless', 'rank' => 2, 'weight' => 16],
        'dreamy'   => ['label' => 'Dreamy',   'rank' => 1, 'weight' => 14],
        'grumpy'   => ['label' => 'Grumpy',   'rank' => 5, 'weight' => 12],
        'shy'      => ['label' => 'Shy',      'rank' => 0, 'weight' => 18],
    ],
    // Which kind of Glint it leaves behind. Common gold is dominant; rare gems hide as recessive carriers.
    'glintKinds' => [
        'gold'     => ['label' => 'Gold',     'rank' => 9, 'weight' => 70],
        'emerald'  => ['label' => 'Emerald',  'rank' => 5, 'weight' => 10],
        'amethyst' => ['label' => 'Amethyst', 'rank' => 4, 'weight' => 8],
        'sapphire' => ['label' => 'Sapphire', 'rank' => 3, 'weight' => 6],
        'ruby'     => ['label' => 'Ruby',     'rank' => 2, 'weight' => 5],
        'diamond'  => ['label' => 'Diamond',  'rank' => 1, 'weight' => 1],
    ],
    'patterns'    => ['plain' => 60, 'spots' => 15, 'stripes' => 15, 'freckles' => 10],
    'accessories' => ['none' => 55, 'scarf' => 14, 'hat' => 12, 'bow' => 10, 'goggles' => 9],
    'sizeRange'   => [1, 5],      // glintSize and hardiness: integer alleles, phenotype = mean of the pair
    'founderHueDriftDeg' => 24,   // founders drift this far from their species' colours
    'mutationHueShiftDeg' => [20, 60],
];

// What Unseenies say as their vitality drops, by temperament (fraction of custody elapsed).
const UNSEENIE_VOICES = [
    'curious' => [
        [0.00, 'What is that building? Can we go see?'],
        [0.25, 'I want to look at everything on this street.'],
        [0.50, 'There is so much I have not seen yet!'],
        [0.75, 'I could keep looking forever. Someone else should see this too.'],
        [0.95, 'Thank you for the view. Pass me on, please?'],
    ],
    'cheerful' => [
        [0.00, 'Today is going to be great!'],
        [0.25, 'Look at us, out and about!'],
        [0.50, 'I love it here. Where next?'],
        [0.75, 'That was the best! Let us find someone to tell.'],
        [0.95, 'Thank you for everything. Go on, share me!'],
    ],
    'restless' => [
        [0.00, 'Further! There is so much more!'],
        [0.25, 'Faster? Faster.'],
        [0.50, 'Is it far enough yet?'],
        [0.75, 'More, but with someone new.'],
        [0.95, 'I am getting thin. Hand me on and I will go twice as far.'],
    ],
    'dreamy' => [
        [0.00, 'The light here is a different colour.'],
        [0.25, 'I am remembering a place I have never been.'],
        [0.50, 'Everything is humming.'],
        [0.75, 'I am getting thin. Take me to someone with warm hands.'],
        [0.95, 'I will drift soon. Thank you for carrying me.'],
    ],
    'grumpy' => [
        [0.00, 'Fine. Walk. I suppose I will look.'],
        [0.25, 'Not bad. Do not tell anyone I said that.'],
        [0.50, 'You walk too slowly. Keep going anyway.'],
        [0.75, 'Do not get used to this. Hand me over.'],
        [0.95, 'It was fine. It was more than fine. Now put me down.'],
    ],
    'shy' => [
        [0.00, 'Oh. Hello. Thank you for lifting me.'],
        [0.25, 'Is it all right if I look at the sky?'],
        [0.50, 'It is nice here. If you do not mind.'],
        [0.75, 'I think... you should pass me on. Sorry.'],
        [0.95, 'Thank you. Truly. Someone else is waiting.'],
    ],
];

// ---------------------------------------------------------------------------
// ENTITY_CATEGORIES & ENTITY_APPEARANCES
// ---------------------------------------------------------------------------
const ENTITY_CATEGORIES = [
    'treasure'  => ['label' => 'Glint',      'cost' => 'basic',     'defaultPolicy' => 'neighborhood', 'policies' => ['relay', 'neighborhood', 'city'],                                  'minXp' => 0,   'blurb' => 'Coins, gems and other sparks the Unseenies leave behind.'],
    'message'   => ['label' => 'Message',    'cost' => 'basic',     'defaultPolicy' => 'city',         'policies' => ['relay', 'neighborhood', 'city', 'standard', 'long'],              'minXp' => 0,   'blurb' => 'A note that travels from stranger to stranger.'],
    'challenge' => ['label' => 'Challenge',  'cost' => 'challenge', 'defaultPolicy' => 'neighborhood', 'policies' => ['relay', 'neighborhood', 'city', 'standard'],                      'minXp' => 0,   'blurb' => 'Locked until someone solves your puzzle.', 'requiresChallenge' => true],
    'unseenie' => ['label' => 'Unseenie',   'cost' => 'unseenie', 'defaultPolicy' => 'standard',     'policies' => ['relay', 'neighborhood', 'city', 'standard', 'long', 'international'], 'minXp' => 0, 'blurb' => 'Two Unseenies you are carrying meet, and a new one with a mix of their traits is born.', 'requiresParents' => true],
    'artifact'  => ['label' => 'Artifact',   'cost' => 'unseenie', 'defaultPolicy' => 'city',         'policies' => ['neighborhood', 'city', 'standard', 'long', 'international'],      'minXp' => 0,   'blurb' => 'An object with a story worth carrying.'],
    'quest'     => ['label' => 'Quest item', 'cost' => 'quest',     'defaultPolicy' => 'city',         'policies' => ['relay', 'neighborhood', 'city', 'standard', 'long'],              'minXp' => 100, 'blurb' => 'Part of a larger adventure with a route to follow.', 'requiresObjective' => true],
];

// `art` names a procedural renderer registered in js/art/*.js. Add a character by adding an entry
// here and a draw function there — no gameplay code changes.
const ENTITY_APPEARANCES = [
    'coin'     => ['label' => 'Gold Coin',  'art' => 'coin',      'color' => '#ffc93c', 'categories' => ['treasure', 'challenge'],             'spawnWeight' => 70],
    'emerald'  => ['label' => 'Emerald',    'art' => 'step',      'color' => '#19d97b', 'categories' => ['treasure', 'challenge', 'artifact'], 'spawnWeight' => 12],
    'amethyst' => ['label' => 'Amethyst',   'art' => 'crystal',   'color' => '#a35cff', 'categories' => ['treasure', 'challenge', 'artifact'], 'spawnWeight' => 8],
    'sapphire' => ['label' => 'Sapphire',   'art' => 'brilliant', 'color' => '#2f7bff', 'categories' => ['treasure', 'challenge', 'artifact'], 'spawnWeight' => 5],
    'ruby'     => ['label' => 'Ruby',       'art' => 'brilliant', 'color' => '#ff2e55', 'categories' => ['treasure', 'challenge', 'artifact'], 'spawnWeight' => 4],
    'diamond'  => ['label' => 'Diamond',    'art' => 'brilliant', 'color' => '#d8f6ff', 'categories' => ['treasure', 'challenge', 'artifact'], 'spawnWeight' => 1, 'fire' => true],

    'robot'    => ['label' => 'Robot',          'art' => 'robot',   'color' => '#a9bccf', 'accent' => '#39e1ff', 'categories' => ['unseenie']],
    'penguin'  => ['label' => 'Penguin',        'art' => 'penguin', 'color' => '#222b3d', 'accent' => '#ffb000', 'categories' => ['unseenie']],
    'cat'      => ['label' => 'Cat',            'art' => 'cat',     'color' => '#f29a4a', 'accent' => '#ffe0bf', 'categories' => ['unseenie']],
    'dog'      => ['label' => 'Dog',            'art' => 'dog',     'color' => '#c98b55', 'accent' => '#6b4226', 'categories' => ['unseenie']],
    'alien'    => ['label' => 'Alien',          'art' => 'alien',   'color' => '#7be36b', 'accent' => '#2b1d4f', 'categories' => ['unseenie']],
    'duck'     => ['label' => 'Rubber Duck',    'art' => 'duck',    'color' => '#ffd23c', 'accent' => '#ff8a1f', 'categories' => ['unseenie']],
    'paper'    => ['label' => 'Paper Traveler', 'art' => 'paper',   'color' => '#f4efe2', 'accent' => '#e0533d', 'categories' => ['unseenie']],

    'letter'   => ['label' => 'Letter',              'art' => 'letter', 'color' => '#f3e6c4', 'accent' => '#d2304a', 'categories' => ['message']],
    'bottle'   => ['label' => 'Message in a Bottle', 'art' => 'bottle', 'color' => '#7fd6c9', 'accent' => '#f3e6c4', 'categories' => ['message']],
    'scroll'   => ['label' => 'Ancient Scroll',      'art' => 'scroll', 'color' => '#e8d3a2', 'accent' => '#8a5a2b', 'categories' => ['artifact', 'quest']],
    'chest'    => ['label' => 'Locked Chest',        'art' => 'chest',  'color' => '#a0622d', 'accent' => '#ffc93c', 'categories' => ['challenge', 'treasure', 'quest']],
    'map'      => ['label' => 'Treasure Map',        'art' => 'map',    'color' => '#ead9a8', 'accent' => '#c0392b', 'categories' => ['quest', 'artifact']],
];

// ---------------------------------------------------------------------------
// OBJECTIVE_TYPES & CHALLENGE_TYPES (handlers in api/lib/objectives.php / challenges.php)
// ---------------------------------------------------------------------------
const OBJECTIVE_TYPES = [
    'distance'    => ['label' => 'Travel a distance',             'minTargetM' => 1000, 'maxTargetM' => 40075000, 'legCapM' => 2000000],
    'destination' => ['label' => 'Reach a destination',           'minRadiusM' => 100,  'maxRadiusM' => 50000,   'minStartM' => 500],
    'waypoints'   => ['label' => 'Visit waypoints in order',      'maxPoints' => 10,    'minRadiusM' => 50,      'maxRadiusM' => 20000],
    'regions'     => ['label' => 'Visit distinct regions',        'cellDeg' => 0.25,    'minTarget' => 2,        'maxTarget' => 100],
    'guardians'   => ['label' => 'Travel with different people',  'minTarget' => 2,     'maxTarget' => 1000],
    'homecoming'  => ['label' => 'Go far away, then come home',   'minAwayM' => 1000,   'maxAwayM' => 20000000,  'returnRadiusM' => 500],
];
const MAX_OBJECTIVES_PER_ENTITY = 3;
const MILESTONE_FRACTIONS = [0.25, 0.5, 0.75];

const CHALLENGE_TYPES = [
    'riddle'   => ['label' => 'Riddle',              'maxAnswers' => 10],
    'choice'   => ['label' => 'Multiple choice',     'minChoices' => 2, 'maxChoices' => 6],
    'location' => ['label' => 'Visit a place first', 'minRadiusM' => 25, 'maxRadiusM' => 2000, 'maxDistanceFromEntityM' => 20000],
];
const CHALLENGE_LIMITS = [
    'authorizationTtlS'      => 1800,  // a solved challenge lets you collect for 30 min; it reserves nothing
    'attemptsPerWindow'      => 5,
    'attemptWindowS'         => 600,
    'playerAttemptsPerHour'  => 40,
    'reportDisableThreshold' => 2,     // distinct "impossible challenge" reports that switch it off
    'maxAgeS'                => 30 * 86400, // unsolved challenges lapse so nothing stays locked forever
    'promptMax' => 200, 'answerMax' => 80, 'hintMax' => 120, 'choiceMax' => 60,
];

// ---------------------------------------------------------------------------
// SPAWN_POLICIES & geographic safety
// ---------------------------------------------------------------------------
const SPAWN_POLICIES = [
    // Per environment: 'off' | 'curated' (admin-defined safe places only) | 'random' (grid cells; dev only)
    'modes' => ['live' => 'curated', 'sim' => 'random'],
    'cellDeg' => 0.005, 'minItems' => 5, 'maxBatch' => 6, 'cooldownS' => 21600,
    'placeRadiusM' => 15, 'placeMaxItems' => 3, 'placeCooldownS' => 3600, 'placeSearchRadiusM' => 3000,
    // What the world seeds: mostly treasure, plus system Unseenies and messages to bootstrap play.
    'table' => ['treasure' => 85, 'unseenie' => 8, 'message' => 7],
    'systemPolicy' => ['treasure' => 'neighborhood', 'unseenie' => 'city', 'message' => 'neighborhood'],
];
// 'anywhere' or 'safe_zones' (releases/creations must be inside an admin-curated place marked safe).
const RELEASE_ZONES = ['live' => 'anywhere', 'sim' => 'anywhere'];

// ---------------------------------------------------------------------------
// ANTI_ABUSE_LIMITS
// ---------------------------------------------------------------------------
const ANTI_ABUSE = [
    'maxActiveContracts'    => 3,
    'actionCooldownS'       => 1.5,
    'maxSpeedMps'           => 60.0, 'speedWindowS' => 300,
    'maxFixAccuracyM'       => 60.0, 'minAssumedAccuracyM' => 5.0, 'maxFixAgeS' => 30,
    'pickupBaseM'           => 15.0, 'pickupMaxM' => 45.0,
    'selfRepickupCooldownS' => 86400,
    'pairLimit'             => 3,    'pairWindowS' => 7 * 86400,
    'revisitRadiusM'        => 150,  'revisitLookback' => 4, 'revisitWindowS' => 7 * 86400,
    'createPerDay'          => 5,
    'createDensityRadiusM'  => 25,   'createDensityMax' => 6,
    'ownCreationRadiusM'    => 200,  'ownCreationMax' => 3,
    'releaseDensityRadiusM' => 15,   'releaseDensityMax' => 12,
    'signupsPerIpPerHour'   => 20,
    'reportHideThreshold'   => 3,
    'nearbyMaxRadiusM'      => 3000, 'nearbyMaxItems' => 250,
    'encounterRadiusM'      => 60,
    'nameMax' => 40, 'descriptionMax' => 500, 'noteMax' => 280,
    'maintenanceBatch'      => 20,
];
