#!/usr/bin/env php
<?php

/**
 * Claude Code hook: PostToolUse (Edit | Write), advisory.
 *
 * In this multi-module / multi-database project every module migration and
 * model must declare its connection explicitly (`protected $connection =
 * 'mod_<name>'`). This hook reminds Claude whenever a newly written module
 * migration or model file is missing that binding.
 *
 * Input (stdin JSON): {"tool_input":{"file_path":"..."}}
 * Exit 2 => stderr shown to Claude (non-blocking) so it can fix the file.
 */
$raw = stream_get_contents(STDIN) ?: '';
$input = json_decode($raw, true) ?: [];
$file = str_replace('\\', '/', (string) ($input['tool_input']['file_path'] ?? ''));

$root = str_replace('\\', '/', dirname(__DIR__, 2));
if ($file === '' || ! str_starts_with($file, $root.'/')) {
    exit(0);
}

$relative = substr($file, strlen($root) + 1);

if (preg_match('#^Modules/([^/]+)/database/migrations/.+\.php$#', $relative, $match)) {
    $kind = 'migration';
    $module = $match[1];
} elseif (preg_match('#^Modules/([^/]+)/app/Models/[^/]+\.php$#', $relative, $match)) {
    $kind = 'model';
    $module = $match[1];
} else {
    exit(0);
}

$snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $module));
$connection = 'mod_'.$snake;

$content = (string) @file_get_contents($file);
if ($content === '') {
    exit(0);
}

$hasBinding = strpos($content, '$connection') !== false
    || ($kind === 'model' && str_contains(strtolower($content), 'abstract class'))
    || strpos($content, 'Schema::connection(') !== false;

if ($hasBinding) {
    exit(0);
}

fwrite(STDERR, sprintf(
    "[check-db-binding] The module %s file %s does not declare an explicit database connection.\n".
    "Every module %s must set `protected \$connection = '%s';` so it targets the module database\n".
    "instead of the core connection (see .claude/rules/multi-database.md).\n",
    $kind,
    $relative,
    $kind,
    $connection
));
exit(2);
