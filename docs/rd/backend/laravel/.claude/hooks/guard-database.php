#!/usr/bin/env php
<?php

/**
 * Claude Code hook: PreToolUse (Bash).
 *
 * Blocks destructive database Artisan commands (db:wipe, migrate:fresh,
 * migrate:reset, migrate:rollback, schema:dump) unless APP_ENV is a
 * development environment (local / testing / dev). This project is
 * multi-database — one command can touch every module's data.
 *
 * Input (stdin JSON): {"tool_name":"Bash","tool_input":{"command":"..."}}
 * Exit 2 => block the tool call, stderr is shown to Claude.
 */

$raw = stream_get_contents(STDIN) ?: '';
$input = json_decode($raw, true) ?: [];
$command = (string) ($input['tool_input']['command'] ?? '');

if ($command === '') {
    exit(0);
}

$destructivePattern = '/\b(?:db:wipe|migrate:fresh|migrate:reset|migrate:rollback|schema:dump)\b/';
if (! preg_match($destructivePattern, $command)) {
    exit(0);
}

// Resolve APP_ENV from .env (never touches the database itself).
$env = 'unknown';
$envPath = dirname(__DIR__, 2).'/.env';
if (is_readable($envPath)) {
    if (preg_match('/^APP_ENV\s*=\s*["\']?([\w.-]+)["\']?\s*$/mi', (string) file_get_contents($envPath), $m)) {
        $env = strtolower(trim($m[1]));
    }
}

$devEnvironments = ['local', 'testing', 'dev', 'development'];
if (in_array($env, $devEnvironments, true)) {
    exit(0); // Development: allowed (the command still prints a warning in the transcript).
}

$matched = 'a destructive database command';
if (preg_match($destructivePattern, $command, $cmdMatch)) {
    $matched = 'php artisan '.$cmdMatch[0];
}

fwrite(STDERR, sprintf(
    "[guard-database] BLOCKED: `%s` would DROP/ALTER data and current APP_ENV is `%s`.\n".
    "This is a multi-database system (core + one DB per module). If this is intentional, run it\n".
    "yourself in a terminal, or set APP_ENV=local in .env for a development machine.\n",
    trim($matched),
    $env
));
exit(2);
