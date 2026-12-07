---
description: Health-check modules (status, providers, DB connections, routes, migration status, lint)
argument-hint: [Module]
allowed-tools: Read, Grep, Glob, Bash
---

# Module Doctor

Run a read-only health check across modules (`$1` limits to one module; otherwise all of `Modules/*`).

For each module `<Name>` (snake connection `mod_<snake>`), collect:

1. **Status & registration** — `php artisan module:list --no-interaction` shows the module and its enabled/disabled state; `modules_statuses.json` entry matches; `module.json` lists exactly the providers that exist in `Modules/<Name>/app/Providers/`.
2. **Connection wiring** — `Grep config/database.php` for `'mod_<snake>'`; `php artisan config:show database.connections.mod_<snake> --no-interaction` resolves; list env vars expected vs present in `.env` (names only — never values).
3. **Connection binding** — every model in `Modules/<Name>/app/Models/*.php` and every migration in the module tree declares `$connection` (Grep).
4. **Routes** — `php artisan route:list --path=api/v1/<kebab> --no-interaction` lists expected routes.
5. **Migrations** — `php artisan module:migrate-status <Name> --database=mod_<snake> --no-interaction` (skip gracefully if the connection has no reachable server; report config-level status only).
6. **Skeleton hygiene** — no `routes/web.php`, no frontend assets (`package.json`, `vite.config.js`, `resources/`) inside the module; routes file uses `auth:sanctum` + `prefix('v1/<kebab>')`.
7. **Lint** — `vendor/bin/pint --test Modules/<Name> --no-interaction` (report only).

Then run the whole-suite smoke test once: `php artisan test --no-interaction`.

## Output

A table per module: check → ✅ pass / ⚠️ warn / ❌ fail, each failure with the file:line and a one-line fix. End with a prioritized repair list. If `Modules/` is empty, report that no modules exist yet and suggest `/project:make-module <Name>`.

Read-only: suggest fixes, don't apply them unless the user asks.
