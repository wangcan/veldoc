# Driver-Specific Notes for Module Connections

## mysql (project default)

- Full stock option set: `driver, url, host, port, database, username, password, unix_socket, charset (utf8mb4), collation (utf8mb4_unicode_ci), prefix, prefix_indexes, strict, engine, options`.
- `unix_socket` env: `MOD_<NAME>_DB_SOCKET`.

## pgsql

- Stock keys: `host, port, database, username, password, charset (utf8), prefix, prefix_indexes, search_path, sslmode`.
- Schema isolation per module: set `search_path` (e.g. env `MOD_<NAME>_DB_SEARCH_PATH=public`).

## sqlite

- `database` points to a file path or `:memory:`; tests use `:memory:` via phpunit env override:
  `MOD_<NAME>_DB_DATABASE=:memory:` + `MOD_<NAME>_DB_DRIVER=sqlite`.
- Keep `foreign_key_constraints => env('MOD_<NAME>_DB_FOREIGN_KEYS', true)`.
- A file-based sqlite module DB is fine for local dev, but production module DBs use mysql/pgsql.

## mariadb

- Same shape as mysql; driver `mariadb`. Port default 3306.

## sqlsrv

- Keys: `host, port, database, username, password, charset (utf8), prefix, prefix_indexes`.
- Requires the `pdo_sqlsrv` extension — verify availability before recommending.

## Env var naming matrix

| Purpose | Var |
|---|---|
| Driver | `MOD_<NAME>_DB_DRIVER` |
| Host | `MOD_<NAME>_DB_HOST` |
| Port | `MOD_<NAME>_DB_PORT` |
| Database | `MOD_<NAME>_DB_DATABASE` |
| Username | `MOD_<NAME>_DB_USERNAME` |
| Password | `MOD_<NAME>_DB_PASSWORD` |
| Socket (mysql) | `MOD_<NAME>_DB_SOCKET` |
| Search path (pgsql) | `MOD_<NAME>_DB_SEARCH_PATH` |
| FKs (sqlite) | `MOD_<NAME>_DB_FOREIGN_KEYS` |
