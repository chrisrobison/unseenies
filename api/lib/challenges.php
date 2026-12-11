<?php
/**
 * Challenge engine. Each type splits a creator's input into a PUBLIC definition (shown to anyone)
 * and a PRIVATE one (answers/rules) that never leaves the server. Solving creates a short-lived
 * collection authorization bound to the player, entity, challenge version and entity revision.
 */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

interface ChallengeType
{
    /** @return array{public: array, private: array} */
    public function validate(array $input, array $entityLoc): array;

    /** Does this submission (answer/choice, current fix) satisfy the challenge? */
    public function check(array $public, array $private, array $submission, ?array $fix): bool;
}

function challenge_types(): array
{
    static $t = null;
    return $t ??= ['riddle' => new RiddleChallenge(), 'choice' => new ChoiceChallenge(), 'location' => new LocationChallenge()];
}

function challenge_type(string $type): ChallengeType
{
    $t = challenge_types()[$type] ?? null;
    if (!$t || !isset(CHALLENGE_TYPES[$type])) throw new ApiError("Unknown challenge type: $type", 400, 'bad_challenge');
    return $t;
}

/** Lowercase, strip punctuation/diacritics-ish noise and leading articles, collapse spaces. */
function normalize_answer(string $s): string
{
    $s = ulower(trim($s));
    $s = strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ï' => 'i',
                    'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'ç' => 'c', '&' => ' and ']);
    $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? '';
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    return preg_replace('/^(the|a|an) /u', '', $s) ?? $s;
}

final class RiddleChallenge implements ChallengeType
{
    public function validate(array $in, array $loc): array
    {
        $L = CHALLENGE_LIMITS;
        $prompt = text_in($in['prompt'] ?? null, $L['promptMax'], true);
        if ($prompt === null || ulen($prompt) < 5) throw new ApiError('Write a riddle (at least 5 characters).', 400, 'bad_challenge');
        $raw = $in['answers'] ?? null;
        if (is_string($raw)) $raw = preg_split('/[|\n]/', $raw);
        if (!is_array($raw)) throw new ApiError('Give at least one accepted answer.', 400, 'bad_challenge');
        $answers = [];
        foreach ($raw as $a) {
            $n = is_string($a) ? normalize_answer(text_in($a, $L['answerMax']) ?? '') : '';
            if ($n !== '' && !in_array($n, $answers, true)) $answers[] = $n;
        }
        if (!$answers || count($answers) > CHALLENGE_TYPES['riddle']['maxAnswers']) throw new ApiError('Give 1–' . CHALLENGE_TYPES['riddle']['maxAnswers'] . ' accepted answers.', 400, 'bad_challenge');
        return ['public' => ['prompt' => $prompt, 'hint' => text_in($in['hint'] ?? null, $L['hintMax'])], 'private' => ['answers' => $answers]];
    }

    public function check(array $public, array $private, array $sub, ?array $fix): bool
    {
        $a = is_string($sub['answer'] ?? null) ? normalize_answer($sub['answer']) : '';
        return $a !== '' && in_array($a, $private['answers'], true);
    }
}

final class ChoiceChallenge implements ChallengeType
{
    public function validate(array $in, array $loc): array
    {
        $L = CHALLENGE_LIMITS; $T = CHALLENGE_TYPES['choice'];
        $prompt = text_in($in['prompt'] ?? null, $L['promptMax'], true);
        if ($prompt === null || ulen($prompt) < 5) throw new ApiError('Write a question (at least 5 characters).', 400, 'bad_challenge');
        $choices = [];
        foreach ((array)($in['choices'] ?? []) as $c) { $t = is_string($c) ? text_in($c, $L['choiceMax']) : null; if ($t !== null) $choices[] = $t; }
        if (count($choices) < $T['minChoices'] || count($choices) > $T['maxChoices']) throw new ApiError("Give {$T['minChoices']}–{$T['maxChoices']} choices.", 400, 'bad_challenge');
        if (count(array_unique(array_map('normalize_answer', $choices))) !== count($choices)) throw new ApiError('Choices must be different from each other.', 400, 'bad_challenge');
        $correct = int_in($in, 'correct');
        if ($correct === null || $correct < 0 || $correct >= count($choices)) throw new ApiError('Mark which choice is correct.', 400, 'bad_challenge');
        return ['public' => ['prompt' => $prompt, 'choices' => $choices, 'hint' => text_in($in['hint'] ?? null, $L['hintMax'])], 'private' => ['correct' => $correct]];
    }

    public function check(array $public, array $private, array $sub, ?array $fix): bool
    {
        return isset($sub['choice']) && is_numeric($sub['choice']) && (int)$sub['choice'] === (int)$private['correct'];
    }
}

final class LocationChallenge implements ChallengeType
{
    public function validate(array $in, array $loc): array
    {
        $T = CHALLENGE_TYPES['location'];
        $lat = num($in, 'lat'); $lng = num($in, 'lng');
        if (!valid_latlng($lat, $lng)) throw new ApiError('Pick the place the next player must visit.', 400, 'bad_challenge');
        $r = clamp(num($in, 'radiusM', 75), $T['minRadiusM'], $T['maxRadiusM']);
        if (haversine($loc['lat'], $loc['lng'], $lat, $lng) > $T['maxDistanceFromEntityM']) {
            throw new ApiError('The place must be within ' . fmt_dist($T['maxDistanceFromEntityM']) . ' of the entity.', 400, 'bad_challenge');
        }
        $clue = text_in($in['clue'] ?? null, CHALLENGE_LIMITS['promptMax'], true) ?? 'Visit the marked place first.';
        // The place isn't secret (it's a task, not an answer), so it's public; nothing is private.
        return ['public' => ['clue' => $clue, 'lat' => round($lat, 6), 'lng' => round($lng, 6), 'radiusM' => round($r)], 'private' => []];
    }

    public function check(array $public, array $private, array $sub, ?array $fix): bool
    {
        if (!$fix) return false;
        return haversine($fix['lat'], $fix['lng'], $public['lat'], $public['lng']) <= $public['radiusM'] + min($fix['acc'], 25);
    }
}

// ---------------------------------------------------------------------------

/** @return array{type: string, public: array, private: array}|null */
function validate_challenge(mixed $input, array $entityLoc): ?array
{
    if ($input === null || $input === [] || $input === false) return null;
    if (!is_array($input)) throw new ApiError('Bad challenge.', 400, 'bad_challenge');
    $type = (string)($input['type'] ?? '');
    $def = challenge_type($type)->validate($input, $entityLoc);
    return ['type' => $type] + $def;
}

function attach_challenge(PDO $pdo, int $itemId, array $def, ?int $creatorId): int
{
    $pdo->prepare("UPDATE challenges SET status = 'removed' WHERE item_id = ? AND status = 'active'")->execute([$itemId]);
    $pdo->prepare('INSERT INTO challenges (item_id, type, public_json, private_json, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$itemId, $def['type'], jenc($def['public']), jenc($def['private']), $creatorId, now()]);
    return (int)$pdo->lastInsertId();
}

function active_challenge(PDO $pdo, int $itemId): ?array
{
    $st = $pdo->prepare("SELECT * FROM challenges WHERE item_id = ? AND status = 'active'");
    $st->execute([$itemId]);
    return $st->fetch() ?: null;
}

/** The only serializer for challenges. Deliberately never touches private_json. */
function challenge_public(array $c): array
{
    return ['id' => (int)$c['id'], 'type' => $c['type'], 'label' => CHALLENGE_TYPES[$c['type']]['label'] ?? $c['type'],
            'version' => (int)$c['version'], 'createdBy' => $c['created_by'] !== null ? (int)$c['created_by'] : null,
            'attempts' => (int)$c['attempts'], 'solves' => (int)$c['solves']] + jdec($c['public_json']);
}

function valid_authorization(PDO $pdo, array $challenge, array $item, int $pid): ?array
{
    $st = $pdo->prepare('SELECT * FROM challenge_authorizations WHERE item_id = ? AND player_id = ? AND challenge_id = ? AND challenge_version = ?
                           AND item_revision = ? AND used_at IS NULL AND expires_at > ? ORDER BY id DESC LIMIT 1');
    $st->execute([$item['id'], $pid, $challenge['id'], $challenge['version'], $item['revision'], now()]);
    return $st->fetch() ?: null;
}

/** Put a challenge back in force (new version, so old authorizations die) after a surrender/expiry. */
function rearm_challenge(PDO $pdo, int $challengeId): void
{
    $st = $pdo->prepare('SELECT item_id FROM challenges WHERE id = ?');
    $st->execute([$challengeId]);
    $itemId = $st->fetchColumn();
    if ($itemId === false || active_challenge($pdo, (int)$itemId)) return;
    $pdo->prepare("UPDATE challenges SET status = 'active', version = version + 1, completed_by = NULL, completed_at = NULL WHERE id = ?")->execute([$challengeId]);
}
