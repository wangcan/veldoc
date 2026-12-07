#!/usr/bin/env php
<?php

/**
 * Claude Code hook: PostToolUse (Edit | Write).
 *
 * Runs Laravel Pint on PHP files right after Claude edits or creates them,
 * so committed code always matches the project style. Skips vendor/ and
 * non-project paths. Non-blocking: exit 0 in all normal outcomes.
 *
 * Input (stdin JSON): {"tool_input":{"file_path":"..."}}
 */

$raw = stream_get_contents(STDIN) ?: '';
$input = json_decode($raw, true) ?: [];
$file = (string) ($input['tool_input']['file_path'] ?? '');

$root = dirname(__DIR__, 2);
$pint = $root.'/vendor/bin/pint';

if ($file === ''
    || ! str_ends_with($file, '.php')
    || ! str_starts_with($file, $root.DIRECTORY_SEPARATOR)
    || str_contains($file, $root.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)
    || ! is_executable($pint)
) {
    exit(0);
}

$cmd = sprintf('cd %s && vendor/bin/pint --quiet --no-interaction %s 2>&1', escapeshellarg($root), escapeshellarg($file));
exec($cmd, $output, $code);

$text = trim(implode("\n", $output));
if ($code !== 0 || $text !== '') {
    // Advisory only — never block on formatting.
    echo "[format-php] pint on ".basename($file).": ".($text !== '' ? $text : "exit {$code}")."\n";
}
exit(0);
