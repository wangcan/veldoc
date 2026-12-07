# Multi-Module Architecture (nwidart/laravel-modules)

This system is a multi-module API backend. Every business capability lives in a self-contained module managed by **nwidart/laravel-modules** — never scatter business code into the root `app/` layer.

## Module location and naming

- Modules live in `Modules/<Name>/` at the project root, with a StudlyCase, singular-style name (`Order`, `Inventory`).
- Namespaces follow each module's own `composer.json` PSR-4 map (`Modules\<Name>\` → `app/`, plus `Modules\<Name>\Database\Factories\`, `Database\Seeders\`), which `wikimedia/composer-merge-plugin` merges into the root autoloader.
- Check existing modules with `php artisan module:list` before creating a new one.

## Creating a module

```sh
php artisan module:make <Name> --api --no-interaction
```

- `--api` generates an API module (API routes + API controller, no Blade views).
- The command enables the module and runs `composer dump-autoload` by itself. **Never** register module providers in `bootstrap/providers.php` — nwidart discovers them via `module.json`.
- Generated folders come from `config/modules.php` (`paths.generator`): frontend noise (assets, views, lang, module-internal tests) is disabled for this API-only backend — do not re-enable it.
- After generation, normalize (see the `create-module` skill):
  - `Modules/<Name>/routes/api.php` → `Route::middleware(['auth:sanctum'])->prefix('v1/<kebab>')`,
  - delete `Modules/<Name>/routes/web.php` if it was generated.

## Module layout (matches the generator config)

```
Modules/<Name>/
├── app/
│   ├── Http/Controllers/    # thin controllers, one action per route
│   ├── Http/Requests/       # FormRequest validation classes
│   ├── Http/Resources/      # API Resources (generator path: app/Http/Resources)
│   ├── Models/              # Eloquent models, each with $connection set
│   ├── Providers/           # <Name>ServiceProvider + RouteServiceProvider (+ EventServiceProvider)
│   └── Services/            # business logic; controllers stay thin
├── config/                  # module config, read via config('<lower_name>')
├── database/
│   ├── factories/           # Modules\<Name>\Database\Factories
│   ├── migrations/          # module tables, each migration declares $connection
│   └── seeders/
├── routes/api.php           # all module endpoints
├── composer.json            # module autoload map — owned by module:make, merged by merge-plugin
└── module.json              # module metadata + provider list — owned by nwidart
```

## Module service providers

- `<Name>ServiceProvider` extends `Nwidart\Modules\Support\ModuleServiceProvider` and declares `$name`, `$nameLower`, and `$providers` (defaults: `EventServiceProvider`, `RouteServiceProvider`).
- `RouteServiceProvider::mapApiRoutes()` mounts the module's `routes/api.php` under `Route::middleware('api')->prefix('api')` — the routes file itself only adds the version/module prefix:

```php
// Modules/<Name>/routes/api.php
Route::middleware(['auth:sanctum'])->prefix('v1/<kebab>')->group(function (): void {
    Route::apiResource('<plural>', <Name>Controller::class)->names('<kebab>.<plural>');
});
```

Final URLs: `/api/v1/<kebab-module>/<plural>`.

## Module lifecycle

- `php artisan module:list` — modules with enabled/disabled status.
- `php artisan module:enable <Name>` / `module:disable <Name>` — persists in `modules_statuses.json` at the project root, which is committed to git.
- `php artisan module:delete <Name> --force --no-interaction` — removes the module directory and status entry; run `composer dump-autoload` afterwards.
- Class generators: `module:make-model`, `module:make-controller`, `module:make-request`, `module:make-resource`, `module:make-migration`, `module:make-factory`, `module:make-service`, … — check the exact signature with `php artisan module:<cmd> --help` before use.

## Composer / autoload rules

- Never hand-edit the root `composer.json` autoload for module code — `Modules/*/composer.json` is merged via `extra.merge-plugin.include`.
- After creating a module or touching its `composer.json`, run `composer dump-autoload` (module:make already does this).

## Module boundaries

- Cross-module calls go through the other module's Services (or a well-defined DTO/contract) — never reach into another module's models or tables directly.
- Shared, cross-module concerns (auth, health check, response normalization) live in the root `app/`, not duplicated per module.
- Tests mirror modules in the root `tests/Feature/<Name>/` tree (module-internal test folders are disabled by config).
