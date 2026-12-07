---
name: add-module-database
description: Wire a module database connection (mod_<name>) in config/database.php with dedicated env vars, driver-specific options, and verification via artisan. Use when creating or changing a module's database, including switching drivers (mysql/pgsql/mariadb/sqlite/sqlsrv).
---

# Add Module Database

One connection per module, named `mod_<snake>`. Core/default connection stays MySQL. Full conventions: `.claude/rules/multi-database.md`.

## Steps

1. **Determine scope**
   - Module name → connection name `mod_<snake>`, env prefix `MOD_<NAME>_`.
   - Driver (default `mysql`; `pgsql`, `mariadb`, `sqlite`, `sqlsrv` allowed). `Grep config/database.php` for an existing `mod_<snake>` entry — modify in place if present.

2. **Add the connection entry**
   - Append after the stock driver blocks, under a `/* Module connections */` comment.
   - Start from the stock block of the chosen driver in `config/database.php` (mysql, pgsql, sqlite, mariadb, sqlsrv) so all driver-specific keys are present, then env-ify host/port/database/username/password with `MOD_<NAME>_` prefixed names.
   - Driver-specific gotchas — see `references/driver-notes.md` (pgsql `search_path`, sqlite `foreign_key_constraints` + `:memory:` for tests, charset keys).

3. **Env files**
   - `.env.example`: append the full var list with safe defaults (`MOD_<NAME>_DB_DRIVER=mysql`, empty passwords).
   - `.env`: add real values only if the user supplied them. Never print password values; refer to them by name.

4. **Bind code to the connection** (when module exists)
   - Models: `protected $connection = 'mod_<snake>';` (+ `newFactory()` for module factories).
   - Migrations in `Modules/<Name>/database/migrations/`: `protected $connection = 'mod_<snake>';` — mandatory, because nwidart auto-loads module migrations into the global migrator.
   - Migrate command: `php artisan module:migrate <Name> --database=mod_<snake> --no-interaction`.

5. **Verify**
   ```sh
   php artisan config:clear --no-interaction
   php artisan config:show database.connections.mod_<snake>
   php artisan module:migrate-status <Name> --database=mod_<snake>   # when migrations exist
   php artisan db:show --database=mod_<snake>   # only if real credentials exist
   ```
   Also `php artisan test --no-interaction` to confirm nothing broke.

## Hard rules

- Never touch the default/core connection block without explicit approval.
- No cross-database FKs or JOINs; no real credentials committed or echoed.
- Tests override these connections to sqlite `:memory:` via phpunit env, not via config defaults.
