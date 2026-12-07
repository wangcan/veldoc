---
description: Add or change a module database connection (driver, env vars, verification)
argument-hint: <Module> <driver=mysql|pgsql|mariadb|sqlite|sqlsrv>
allowed-tools: Read, Grep, Glob, Bash, Edit, Write, Agent
---

# Add Module Database

Wire (or rewire) the database connection for module `$1`, driver `$2` (default `mysql`).

1. Validate input: module must exist under `Modules/` (`Glob Modules/$1/`); driver must be one of `mysql`, `pgsql`, `mariadb`, `sqlite`, `sqlsrv` — otherwise stop and ask.
2. Delegate to the `database-connector` agent with:
   - module name `$1`, target connection `mod_<snake>`, driver `$2`,
   - the convention pointer `.claude/rules/multi-database.md` and the `add-module-database` skill.
3. Verify afterwards and show the user:
   - `php artisan config:clear --no-interaction && php artisan config:show database.connections.mod_<snake>`
   - pending module migrations (do not run them unless asked):
     `php artisan module:migrate-status $1 --database=mod_<snake> --no-interaction`
4. Report the added config array, env var names (values redacted), and the exact migrate command to run:
   `php artisan module:migrate $1 --database=mod_<snake> --no-interaction`

Never modify the core/default connection, never print password values, never run destructive commands.
