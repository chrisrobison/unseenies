<?php
/**
 * Unseenie genetics: a genome is a set of genes, each a PAIR of alleles. Children take one allele from
 * each parent per gene, with a small chance that a gene mutates. `genome_express()` turns the pairs into
 * the visible/behavioural traits (the phenotype) that the rest of the game uses.
 *
 * Genome shape (stored as JSON in items.genome_json):
 *   {"v":1, "genes": {"species":["penguin","robot"], "color":["#222b3d","#a9bccf"], ...}, "mutations":["glintKind"]}
 */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

/** Randomness seam: tests replace `Genetics::$rng` (returns a float in [0,1)) to make births deterministic. */
final class Genetics
{
    public static ?\Closure $rng = null;
}

function g_rand(): float
{
    return Genetics::$rng ? (float)(Genetics::$rng)() : random_int(0, PHP_INT_MAX - 1) / PHP_INT_MAX;
}
function g_chance(float $p): bool { return g_rand() < $p; }
function g_int(int $min, int $max): int { return $min + (int)floor(g_rand() * ($max - $min + 1)); }
function g_pick(array $items): mixed { $items = array_values($items); return $items[min(count($items) - 1, (int)floor(g_rand() * count($items)))]; }

/** Picks a key from [key => weight]. */
function g_weighted(array $weights): string
{
    $total = array_sum($weights);
    $r = g_rand() * $total;
    foreach ($weights as $k => $w) { $r -= $w; if ($r < 0) return (string)$k; }
    return (string)array_key_last($weights);
}

function g_species(): array
{
    return array_keys(array_filter(ENTITY_APPEARANCES, fn($a) => in_array('unseenie', $a['categories'], true)));
}

// --- colour helpers ---------------------------------------------------------------------------------

function g_hex_to_rgb(string $hex): array
{
    $h = ltrim($hex, '#');
    if (strlen($h) === 3) $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
    $n = hexdec($h);
    return [($n >> 16) & 255, ($n >> 8) & 255, $n & 255];
}
function g_rgb_to_hex(array $c): string { return sprintf('#%02x%02x%02x', ...array_map(fn($v) => max(0, min(255, (int)round($v))), $c)); }

/** Rotates a colour's hue by $deg degrees (HSL), keeping saturation and lightness. */
function g_hue_shift(string $hex, float $deg): string
{
    [$r, $g, $b] = array_map(fn($v) => $v / 255, g_hex_to_rgb($hex));
    $max = max($r, $g, $b); $min = min($r, $g, $b); $l = ($max + $min) / 2; $d = $max - $min;
    if ($d < 1e-9) return $hex;                    // greys have no hue to shift
    $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
    $h = match (true) { $max === $r => fmod(($g - $b) / $d + 6, 6), $max === $g => ($b - $r) / $d + 2, default => ($r - $g) / $d + 4 } * 60;
    $h = fmod($h + $deg + 360 * 4, 360);
    $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s; $p = 2 * $l - $q;
    $f = function (float $t) use ($p, $q): float {
        $t = fmod($t + 1, 1);
        return match (true) { $t < 1 / 6 => $p + ($q - $p) * 6 * $t, $t < 1 / 2 => $q, $t < 2 / 3 => $p + ($q - $p) * (2 / 3 - $t) * 6, default => $p };
    };
    return g_rgb_to_hex([$f($h / 360 + 1 / 3) * 255, $f($h / 360) * 255, $f($h / 360 - 1 / 3) * 255]);
}

function g_blend(string $a, string $b): string
{
    [$x, $y] = [g_hex_to_rgb($a), g_hex_to_rgb($b)];
    return g_rgb_to_hex([($x[0] + $y[0]) / 2, ($x[1] + $y[1]) / 2, ($x[2] + $y[2]) / 2]);
}

// --- founders ---------------------------------------------------------------------------------------

/** A fresh, unrelated genome: what a seeded (founder) Unseenie has. */
function genome_random(?string $species = null): array
{
    $G = GENETICS;
    $species ??= g_pick(g_species());
    $look = ENTITY_APPEARANCES[$species];
    $drift = fn(string $hex) => g_chance(0.6) ? g_hue_shift($hex, (g_rand() * 2 - 1) * $G['founderHueDriftDeg']) : $hex;
    $pair = fn(callable $make) => [$make(), $make()];
    $genes = [
        // Founders of a species carry that species in both alleles; mixed species only arise by breeding.
        'species'     => [$species, $species],
        'color'       => $pair(fn() => $drift($look['color'])),
        'accent'      => $pair(fn() => $drift($look['accent'] ?? $look['color'])),
        'pattern'     => $pair(fn() => g_weighted($G['patterns'])),
        'accessory'   => $pair(fn() => g_weighted($G['accessories'])),
        'temperament' => $pair(fn() => g_weighted(array_map(fn($t) => $t['weight'], $G['temperaments']))),
        'glintKind'   => $pair(fn() => g_weighted(array_map(fn($k) => $k['weight'], $G['glintKinds']))),
        'glintSize'   => $pair(fn() => g_int(2, 4)),
        'hardiness'   => $pair(fn() => g_int(2, 4)),
    ];
    return ['v' => 1, 'genes' => $genes, 'mutations' => []];
}

// --- phenotype --------------------------------------------------------------------------------------

/**
 * The visible/behavioural traits derived from a genome. Safe to send to any viewer: it contains no
 * secrets, and `carries` is the fun part (a recessive trait that can reappear in children).
 */
function genome_express(array $genome): array
{
    $G = GENETICS;
    $g = $genome['genes'];
    $byRank = function (array $pair, array $table): array {
        $pair = array_values($pair);
        usort($pair, fn($a, $b) => ($table[$b]['rank'] ?? 0) <=> ($table[$a]['rank'] ?? 0));   // stable: ties keep stored order
        return $pair;
    };
    [$t1, $t2] = $byRank($g['temperament'], $G['temperaments']);
    [$k1, $k2] = $byRank($g['glintKind'], $G['glintKinds']);
    $mean = fn(array $p) => round((array_sum($p)) / 2, 1);
    return [
        'species'     => $g['species'][0],
        'color'       => g_blend($g['color'][0], $g['color'][1]),
        'accent'      => g_blend($g['accent'][0], $g['accent'][1]),
        'pattern'     => $g['pattern'][0],
        'accessory'   => $g['accessory'][0],
        'temperament' => $t1,
        'temperament2' => $t2 !== $t1 ? $t2 : null,
        'glintKind'   => $k1,
        'glintSize'   => $mean($g['glintSize']),
        'hardiness'   => $mean($g['hardiness']),
        'carries'     => array_values(array_filter([$k2 !== $k1 ? "glint:$k2" : null, $t2 !== $t1 ? "temperament:$t2" : null])),
        'mutations'   => $genome['mutations'] ?? [],
    ];
}

/** Display form for clients: phenotype plus human labels. */
function genome_public(?array $genome): ?array
{
    if (!$genome) return null;
    $p = genome_express($genome);
    $G = GENETICS;
    $p['labels'] = [
        'temperament'  => $G['temperaments'][$p['temperament']]['label'] ?? $p['temperament'],
        'temperament2' => $p['temperament2'] ? ($G['temperaments'][$p['temperament2']]['label'] ?? $p['temperament2']) : null,
        'glintKind'    => $G['glintKinds'][$p['glintKind']]['label'] ?? $p['glintKind'],
    ];
    return $p;
}

function genome_decode(?string $json): ?array
{
    if ($json === null || $json === '') return null;
    $g = json_decode($json, true);
    return is_array($g) && isset($g['genes']['species'], $g['genes']['temperament']) ? $g : null;
}

// --- inheritance ------------------------------------------------------------------------------------

/** One allele replaced by a brand-new variant. */
function g_mutate_allele(string $gene, mixed $current): mixed
{
    $G = GENETICS;
    switch ($gene) {
        case 'species':     return g_pick(array_values(array_diff(g_species(), [$current])));
        case 'color': case 'accent':
            return g_hue_shift((string)$current, (g_chance(0.5) ? 1 : -1) * ($G['mutationHueShiftDeg'][0] + g_rand() * ($G['mutationHueShiftDeg'][1] - $G['mutationHueShiftDeg'][0])));
        case 'pattern':     return g_pick(array_values(array_diff(array_keys($G['patterns']), [$current])));
        case 'accessory':   return g_pick(array_values(array_diff(array_keys($G['accessories']), [$current])));
        case 'temperament': return g_pick(array_values(array_diff(array_keys($G['temperaments']), [$current])));
        case 'glintKind':   // rare kinds are the point: never "mutate" into the allele it already has
            return g_pick(array_values(array_diff(array_keys($G['glintKinds']), [$current])));
        default:            // glintSize, hardiness
            [$lo, $hi] = $G['sizeRange'];
            return max($lo, min($hi, (int)$current + (g_chance(0.5) ? 1 : -1)));
    }
}

/** Do these two share a parent, or is one the parent of the other? */
function genomes_related(array $a, array $b): bool
{
    $ap = array_filter([(int)($a['parent_a'] ?? 0), (int)($a['parent_b'] ?? 0)]);
    $bp = array_filter([(int)($b['parent_a'] ?? 0), (int)($b['parent_b'] ?? 0)]);
    return (bool)array_intersect($ap, $bp) || in_array((int)$a['id'], $bp, true) || in_array((int)$b['id'], $ap, true);
}

/**
 * The child's genome from two parents' genomes. Each gene: one allele from each parent (chosen at
 * random), stored in random order; then each gene may mutate.
 */
function genome_breed(array $a, array $b, bool $related = false): array
{
    $rate = $related ? GENETICS['relatedMutationRate'] : GENETICS['mutationRate'];
    $genes = [];
    $mutations = [];
    foreach (array_keys($a['genes']) as $gene) {
        $pair = [g_pick($a['genes'][$gene]), g_pick($b['genes'][$gene] ?? $a['genes'][$gene])];
        if (g_chance(0.5)) $pair = array_reverse($pair);
        if (g_chance($rate)) {
            $i = g_chance(0.5) ? 0 : 1;
            $pair[$i] = g_mutate_allele($gene, $pair[$i]);
            $mutations[] = $gene;
        }
        $genes[$gene] = $pair;
    }
    return ['v' => 1, 'genes' => $genes, 'mutations' => $mutations];
}

// --- voice ------------------------------------------------------------------------------------------

/** What an Unseenie says at this point in a custody period, in the voice of its temperament(s). */
function unseenie_voice(float $fraction, ?array $genome): string
{
    if (!$genome) return unseenie_message_neutral($fraction);
    $p = genome_express($genome);
    $stage = 0;
    foreach (UNSEENIE_VOICES['shy'] as $i => [$from]) if ($fraction >= $from) $stage = $i;
    $temperament = ($stage % 2 === 1 && $p['temperament2']) ? $p['temperament2'] : $p['temperament'];
    return UNSEENIE_VOICES[$temperament][$stage][1] ?? unseenie_message_neutral($fraction);
}

function unseenie_message_neutral(float $fraction): string
{
    $msg = UNSEENIE_MESSAGES[0][1];
    foreach (UNSEENIE_MESSAGES as [$from, $text]) if ($fraction >= $from) $msg = $text;
    return $msg;
}
