---
name: create-module
description: Scaffold a new business module (Modules/<Name>) with nwidart/laravel-modules — module:make --api, route normalization, and database connection wiring for this multi-module, multi-database Laravel API backend. Use when adding a new bounded feature area.
---

# Create Module

Scaffolds one self-contained module managed by nwidart/laravel-modules. Rules live in `.claude/rules/multi-module.md` and `.claude/rules/multi-database.md` — follow them. File templates: `references/module-template.md`.

## Steps

1. **Validate the request**
   - Input supplies a module name. Normalize to StudlyCase singular (`Order`).
   - `php artisan module:list` — abort with a suggestion to extend the existing module if the capability already exists.

2. **Generate the module** (deterministic scaffolding — prefer it over hand-writing):
   ```sh
   php artisan module:make <Name> --api --no-interaction
   ```
   The command enables the module, writes `module.json` / module `composer.json` / providers / routes, and runs `composer dump-autoload` itself. **Never** register the provider in `bootstrap/providers.php`.

3. **Normalize the generated skeleton** (templates in `references/module-template.md`)
   - `Modules/<Name>/routes/api.php` → `Route::middleware(['auth:sanctum'])->prefix('v1/<kebab>')` with a health/ping stub route (no business fields yet).
   - Delete `Modules/<Name>/routes/web.php` if it was generated.
   - Leave `<Name>ServiceProvider`, `RouteServiceProvider`, `EventServiceProvider`, `module.json`, and the module `composer.json` as generated (only edit when adding providers/commands later).

4. **Wire the database connection** — hand off to the `add-module-database` skill conventions (config entry `mod_<snake>` + `.env.example` keys). If the user hasn't decided the database yet, still add the connection entry with env placeholders so models resolve.

5. **Generate classes via module generators** when extending (never hand-write skeleton classes):
   `php artisan module:make-model|make-controller|make-request|make-resource|make-migration <args> --no-interaction` — check each command's signature with `--help` first. All classes carry the `Modules\<Name>\` namespace automatically.

6. **Verify**
   - `php artisan module:list` — module present and enabled.
   - `php artisan route:list --path=api/v1/<kebab>` — module prefix present.
   - `php artisan config:show database.connections.mod_<snake>` — connection resolves.
   - `vendor/bin/pint --dirty` — clean.
   - `php artisan test --no-interaction` — suite still green.

7. **Summarize**: file list, connection name, route prefix, the module migrate command, suggested next steps (first entity + endpoints via the `api-endpoint` skill).
