<?php
/** Loads the whole API (no autoloader needed for a codebase this size). */
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/core.php';
require_once __DIR__ . '/db.php';
foreach (['events', 'players', 'economy', 'objectives', 'challenges', 'custody', 'genetics', 'entities', 'router'] as $f) require_once __DIR__ . "/lib/$f.php";
foreach (['world', 'custody', 'create', 'challenge', 'social', 'admin'] as $f) require_once __DIR__ . "/actions/$f.php";
