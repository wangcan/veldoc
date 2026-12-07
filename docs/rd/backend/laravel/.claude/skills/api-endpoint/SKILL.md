---
name: api-endpoint
description: Create a complete RESTful API endpoint inside a module (route, FormRequest, thin controller, Service, API Resource, factory, feature test). Use when adding or extending an API resource in any Modules/<Name> module.
---

# API Endpoint

Implements one resource endpoint end-to-end, following `.claude/rules/laravel-api.md` and `.claude/rules/multi-database.md`. Templates: `references/endpoint-template.md`.

## Steps

1. **Scope**
   - Input: module name, resource name, actions (default: index, store, show, update, destroy).
   - Confirm the module exists (`Glob Modules/<Name>/`). If not, direct the user to the `create-module` skill first.

2. **Model + migration** (if the entity is new)
   - `php artisan module:make-model <Name> <Module> -mf --no-interaction` (check `--help` for the exact signature), or write from the template.
   - Namespace is `Modules\<Name>\Models`; add `protected $connection = 'mod_<snake>';` and the `newFactory()` override.
   - Migrations go to `Modules/<Name>/database/migrations/` and declare `$connection` (see multi-database rules).

3. **Route** — add resource routes in the module's `routes/api.php`:
   `Route::apiResource('<plural>', <Name>Controller::class)` inside the `auth:sanctum` + `prefix('v1/<kebab>')` group.

4. **FormRequest** per write action (`Store<Name>Request`, `Update<Name>Request`): `authorize()` + `rules()`; reuse via a shared `<Name>Rules` class or base request when the payloads overlap.

5. **Controller** (thin) — type-hint request, call Service, return Resource; policy checks via `Gate`/`authorize()` before the Service call.

6. **Service** — business logic, connection-bound queries (via the model's `$connection`), transactions on a single module DB via `DB::connection('mod_<snake>')->transaction(...)`.

7. **Resource** — `<Name>Resource` in `Modules/<Name>/app/Http/Resources/` transforming model fields; hide secrets/timestamps not part of the contract; collection responses via `::collection`.

8. **Factory** — `<Name>Factory` in `Modules/<Name>/database/factories/` (namespace `Modules\<Name>\Database\Factories`); pair with the model's `newFactory()` override.

9. **Test** — feature test in `tests/Feature/<Name>/` with the three mandatory cases (happy, validation, auth) per `.claude/rules/testing.md`, asserting the `http_code`/`status` envelope. Delegate to the `test-writer` agent for full coverage.

10. **Verify**
    ```sh
    php artisan route:list --path=api/v1/<kebab>
    php artisan module:migrate <Module> --database=mod_<snake> --no-interaction   # if schema changed (ask first)
    vendor/bin/pint --dirty
    php artisan test tests/Feature/<Name>/ --no-interaction
    ```
    Run the api-reviewer agent over the new files for a final audit.

## Output summary

List created/modified files, routes added, migration status on the module connection, and test results.
