<?php
/**
 * Core primitives: errors, environment selection, clock, input and geo helpers.
 */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

final class ApiError extends Exception
{
    public function __construct(string $message, public readonly int $status = 400, public readonly string $kind = 'bad_request', public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}

/** Which world we're in. 'live' = production DB, 'sim' = isolated simulator DB. */
final class Env
{
    public static string $name = 'live';
    public static string $dbPath = DB_PATH;
    public static bool $simEnabled = SIM_ENABLED;
    /** Database file per environment (tests point these at temp files). */
    public static array $paths = ['live' => DB_PATH, 'sim' => SIM_DB_PATH];

    public static function select(string $requested): void
    {
        if ($requested === 'sim') {
            if (!self::$simEnabled) throw new ApiError('The simulator is not enabled on this server.', 403, 'sim_disabled');
            self::use('sim', self::$paths['sim']);
        } else {
            self::use('live', self::$paths['live']);
        }
    }

    public static function use(string $name, string $path): void
    {
        if ($name !== self::$name || $path !== self::$dbPath) db_reset();
        self::$name = $name;
        self::$dbPath = $path;
        Clock::$simOffset = null;
    }

    public static function isSim(): bool { return self::$name === 'sim'; }
}

/**
 * All game time flows through here. Tests pin it (Clock::$fixed); the simulator can
 * shift it forward (meta.clock_offset in the sim DB only).
 */
final class Clock
{
    public static ?float $fixed = null;
    public static ?int $simOffset = null;

    public static function nowF(): float
    {
        if (self::$fixed !== null) return self::$fixed;
        return microtime(true) + self::offset();
    }

    public static function now(): int { return (int)floor(self::nowF()); }

    public static function offset(): int
    {
        if (!Env::isSim()) return 0;
        if (self::$simOffset === null) self::$simOffset = (int)(meta_get('clock_offset') ?? 0);
        return self::$simOffset;
    }
}

function now(): int { return Clock::now(); }

// ---------------------------------------------------------------------------
// Input helpers
// ---------------------------------------------------------------------------

function num(array $in, string $key, ?float $default = null): ?float
{
    if (!array_key_exists($key, $in) || $in[$key] === null || $in[$key] === '') return $default;
    $v = $in[$key];
    if (!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric($v))) throw new ApiError("Invalid $key", 400, 'bad_input');
    $f = (float)$v;
    if (!is_finite($f)) throw new ApiError("Invalid $key", 400, 'bad_input');
    return $f;
}

function int_in(array $in, string $key, ?int $default = null): ?int
{
    $f = num($in, $key);
    return $f === null ? $default : (int)$f;
}

/** Clean single-line or multi-line user text; null when empty. */
function text_in(mixed $v, int $max, bool $multiline = false): ?string
{
    if (!is_string($v)) return null;
    $v = $multiline ? preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $v) : preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v);
    if ($v === null) return null;  // invalid UTF-8
    $v = $multiline ? preg_replace("/[ \t]+/u", ' ', $v) : preg_replace('/\s+/u', ' ', $v);
    $v = trim((string)$v);
    if ($multiline) $v = preg_replace("/\n{3,}/", "\n\n", $v) ?? $v;
    if ($v === '') return null;
    if (preg_match('/^.{0,' . $max . '}/us', $v, $m)) $v = rtrim($m[0]);
    return $v;
}

function clamp(float $v, float $lo, float $hi): float { return max($lo, min($hi, $v)); }

/** Character length / lowercase that work without the mbstring extension. */
function ulen(string $s): int { return function_exists('mb_strlen') ? mb_strlen($s) : (int)preg_match_all('/./us', $s); }
function ulower(string $s): string { return function_exists('mb_strtolower') ? mb_strtolower($s) : strtolower($s); }

function rand01(): float { return random_int(0, PHP_INT_MAX) / PHP_INT_MAX; }

function jenc(mixed $v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION); }

function jdec(?string $s): array { $v = $s === null ? null : json_decode($s, true); return is_array($v) ? $v : []; }

// ---------------------------------------------------------------------------
// Geography
// ---------------------------------------------------------------------------

function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return 2 * 6371008.8 * asin(min(1.0, sqrt($a)));
}

function bearing_deg(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $p1 = deg2rad($lat1); $p2 = deg2rad($lat2); $dl = deg2rad($lng2 - $lng1);
    $y = sin($dl) * cos($p2);
    $x = cos($p1) * sin($p2) - sin($p1) * cos($p2) * cos($dl);
    return fmod(rad2deg(atan2($y, $x)) + 360, 360);
}

function compass_label(float $deg): string
{
    return ['north', 'northeast', 'east', 'southeast', 'south', 'southwest', 'west', 'northwest'][(int)round(fmod($deg + 360, 360) / 45) % 8];
}

function fmt_dist(float $m): string
{
    if ($m < 1000) return round($m) . ' m';
    return ($m < 10000 ? number_format($m / 1000, 1) : number_format($m / 1000)) . ' km';
}

function valid_latlng(?float $lat, ?float $lng): bool
{
    return $lat !== null && $lng !== null && $lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180;
}

/**
 * Read a GPS fix from a request. Uses the worse of smoothed and raw accuracy (raw is what the
 * hardware actually reported), floors it, and rejects stale fixes for actions that need one.
 */
function read_fix(array $in, bool $strict = false): array
{
    $lat = num($in, 'lat');
    $lng = num($in, 'lng');
    if (!valid_latlng($lat, $lng)) throw new ApiError('A valid location is required.', 400, 'bad_location');
    $acc = max(num($in, 'acc', 9999.0), num($in, 'rawAcc', 0.0), ANTI_ABUSE['minAssumedAccuracyM']);
    $acc = min($acc, 99999.0);
    $age = num($in, 'fixAgeMs');
    if ($strict) {
        if ($acc > ANTI_ABUSE['maxFixAccuracyM']) {
            throw new ApiError(sprintf('GPS is too fuzzy right now (±%d m). Step into the open and try again.', (int)round($acc)), 422, 'poor_accuracy');
        }
        if ($age !== null && $age > ANTI_ABUSE['maxFixAgeS'] * 1000) {
            throw new ApiError('Your GPS fix is stale. Wait for a fresh signal.', 422, 'stale_fix');
        }
    }
    return ['lat' => $lat, 'lng' => $lng, 'acc' => $acc];
}

// ---------------------------------------------------------------------------
// Serial codes — short scrambled base32 IDs ("K7Q2M9"), reversible.
// ---------------------------------------------------------------------------
const CODE_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
const CODE_MUL = 2654435761;      // odd → invertible mod 2^30
const CODE_MOD = 1073741824;

function item_code(int $id): string
{
    $n = ($id * CODE_MUL) % CODE_MOD;
    $s = '';
    for ($i = 0; $i < 6; $i++) { $s = CODE_ALPHABET[$n & 31] . $s; $n >>= 5; }
    return $s;
}

function item_id_from_code(string $code): ?int
{
    $code = strtoupper(trim($code));
    $code = strtr($code, ['O' => '0', 'I' => '1', 'L' => '1', 'U' => 'V']);
    if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{6}$/', $code)) return null;
    $n = 0;
    for ($i = 0; $i < 6; $i++) $n = ($n << 5) | strpos(CODE_ALPHABET, $code[$i]);
    static $inv = null;
    if ($inv === null) $inv = mod_inverse(CODE_MUL % CODE_MOD, CODE_MOD);
    $id = (int)(($n * $inv) % CODE_MOD);
    return $id > 0 ? $id : null;
}

function mod_inverse(int $a, int $m): int
{
    [$g, $x] = [$a, 1]; [$r, $y] = [$m, 0];
    while ($r !== 0) { $q = intdiv($g, $r); [$g, $r] = [$r, $g - $q * $r]; [$x, $y] = [$y, $x - $q * $y]; }
    return (($x % $m) + $m) % $m;
}

// ---------------------------------------------------------------------------
// Small key/value store (sim clock offset, maintenance bookkeeping)
// ---------------------------------------------------------------------------
function meta_get(string $key): ?string
{
    $st = db()->prepare('SELECT value FROM meta WHERE key = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
}

function meta_set(string $key, string $value): void
{
    db()->prepare('INSERT OR REPLACE INTO meta (key, value) VALUES (?, ?)')->execute([$key, $value]);
}
