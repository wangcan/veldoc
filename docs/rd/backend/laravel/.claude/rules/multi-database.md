# Multi-Database Conventions

Different modules use different databases. Drivers may differ per module (MySQL is the project default; `pgsql`, `mariadb`, `sqlite`, `sqlsrv` are supported). One connection per module, plus the shared core connection.

## Connection naming

- Core/system connection: the default connection, driver **mysql** (`DB_CONNECTION=mysql` is the project convention).
- Module connections are named `mod_<snake_name>` (e.g. `mod_order`, `mod_inventory`) and defined in `config/database.php` under `connections`.

## Connection configuration

Each module connection reads dedicated env vars, so modules can point at different hosts/engines:

```php
'mod_order' => [
    'driver' => env('MOD_ORDER_DB_DRIVER', 'mysql'),
    'host' => env('MOD_ORDER_DB_HOST', '127.0.0.1'),
    'port' => env('MOD_ORDER_DB_PORT', '3306'),
    'database' => env('MOD_ORDER_DB_DATABASE', 'new_laravel_order'),
    'username' => env('MOD_ORDER_DB_USERNAME', 'root'),
    'password' => env('MOD_ORDER_DB_PASSWORD', ''),
    // charset/prefix defaults copied from the mysql block
],
```

- Add matching entries to `.env.example` (never commit real credentials; never echo secret values from `.env`).
- Verify wiring with `php artisan config:show database.connections.mod_<name>`.

## Models

- Every module model MUST declare `protected $connection = 'mod_<name>';`.
- Core models (users, etc.) use the default connection (omit `$connection` or set it explicitly to the core name).

## Migrations

- Module migrations live in `Modules/<Name>/database/migrations/` and each MUST declare `protected $connection = 'mod_<name>';`.
- **Why the declaration is mandatory:** nwidart's `ModuleServiceProvider::boot()` auto-loads every enabled module's migrations (`loadMigrationsFrom`), so the framework migrator sees them globally. The per-migration `$connection` is what keeps each migration on its module database no matter which command picks it up.
- Run module migrations explicitly, scoped to the module and its connection — never rely on a bare global `php artisan migrate` for module tables:

```sh
# canonical per-module migration (tracks on the module connection)
php artisan module:migrate <Name> --database=mod_<snake> --no-interaction

# equivalent native form (also used in test bootstrap)
php artisan migrate --database=mod_<snake> --path=Modules/<Name>/database/migrations --no-interaction
```

- Status: `php artisan module:migrate-status <Name> --database=mod_<snake>`.
- Core (root `database/migrations/`) tables run on the default connection with plain `php artisan migrate`.

## Cross-database rules

- **No physical foreign keys across databases.** Reference other modules' rows by id/ULID column + index only; enforce integrity in Services.
- **No cross-database JOINs.** Query each connection separately and combine results in a Service.
- Never call `Schema::` / `DB::table()` without either a connection name or being inside a connection-bound migration/model.
- In tests, module connections may be pointed at in-memory sqlite via env overrides in `phpunit.xml` — do not hardcode sqlite in `config/database.php` defaults.

## Inspection

- `php artisan db:show --database=mod_<name>` — module database overview.
- `php artisan module:migrate-status <Name> --database=mod_<name>` — module migration state.
