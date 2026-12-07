#!/usr/bin/env php
<?php

/**
 * Claude Code hook: SessionStart.
 *
 * Prints a compact project brief (module map + database connections) so every
 * session starts knowing this is a nwidart/laravel-modules multi-module,
 * multi-database API backend. stdout is added to Claude's context.
 *
 * Input (stdin JSON): {"source":"startup|resume|clear|compact", ...}
 */
$root = dirname(__DIR__, 2);
$modulesDir = $root.'/Modules';

$lines = [];
$lines[] = '[module-context] Project: Laravel 13 API-only backend — multi-module via nwidart/laravel-modules (root Modules/), one database per module (default driver MySQL).';
$lines[] = '[module-context] Rules: .claude/rules/ (multi-module, multi-database, laravel-api, testing). Skills: create-module, add-module-database, api-endpoint (+ Laravel Boost skills).';

// Default connection name only (never credentials).
$default = 'mysql';
if (is_readable($root.'/.env')
    && preg_match('/^DB_CONNECTION\s*=\s*["\']?([\w.-]+)["\']?\s*$/mi', (string) file_get_contents($root.'/.env'), $m)) {
    $default = trim($m[1]);
}
$lines[] = "[module-context] Core connection (default): {$default} — used for users and other shared tables.";

// Module connections declared in config/database.php.
$connections = [];
if (is_readable($root.'/config/database.php')
    && preg_match_all('/[\'"](mod_[a-z0-9_]+)[\'"]\s*=>\s*\[/', (string) file_get_contents($root.'/config/database.php'), $m)) {
    $connections = $m[1];
}

// Module enabled/disabled state (nwidart FileActivator).
$statuses = [];
if (is_readable($root.'/modules_statuses.json')) {
    $decoded = json_decode((string) file_get_contents($root.'/modules_statuses.json'), true);
    if (is_array($decoded)) {
        $statuses = $decoded;
    }
}

// Modules on disk.
$modules = [];
if (is_dir($modulesDir)) {
    foreach (glob($modulesDir.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $name = basename($dir);
        $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
        $modules[$name] = 'mod_'.$snake;
    }
}

if ($modules === []) {
    $lines[] = '[module-context] No modules under Modules/ yet — create the first with: /project:make-module <Name> (php artisan module:make <Name> --api)';
} else {
    foreach ($modules as $name => $conn) {
        $state = array_key_exists($name, $statuses) ? ($statuses[$name] ? 'enabled' : 'disabled') : 'enabled (default)';
        $wired = in_array($conn, $connections, true) ? 'connection configured' : 'connection MISSING in config/database.php';
        $lines[] = "[module-context] Module {$name} [{$state}] → connection {$conn} ({$wired}); routes: api/v1/".strtolower(str_replace('_', '-', $name)).'; migrate with: php artisan module:migrate '.$name.' --database='.$conn;
    }
    foreach (array_diff($connections, array_values($modules)) as $orphan) {
        $lines[] = "[module-context] Orphan connection {$orphan} (configured but no matching module in Modules/).";
    }
}

$lines[] = '[module-context] Module lifecycle: php artisan module:list | module:enable <Name> | module:disable <Name>; never register module providers in bootstrap/providers.php.';

echo implode("\n", $lines)."\n";
exit(0);
