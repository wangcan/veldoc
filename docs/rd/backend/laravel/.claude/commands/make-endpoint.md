---
description: Create a full REST API endpoint in a module (route, request, controller, service, resource, factory, test)
argument-hint: <Module> <Resource> [actions=index,store,show,update,destroy]
allowed-tools: Read, Grep, Glob, Bash, Edit, Write, Agent
---

# Make Endpoint

Implement API resource `$2` in module `$1` with actions `$3` (default `index,store,show,update,destroy`).

1. Pre-flight: module `$1` must exist (`Glob Modules/$1/**`); if missing, stop and suggest `/project:make-module $1` first. Check whether the resource already exists to extend rather than duplicate.
2. Follow the `api-endpoint` skill end-to-end (`.claude/rules/laravel-api.md`, `.claude/rules/multi-database.md`):
   - model + migration (declare `$connection`), FormRequests, thin controller, Service, Resource, factory with `newFactory()` on the model,
   - routes via `Route::apiResource` in `Modules/$1/routes/api.php` inside the `auth:sanctum` + `prefix('v1/<kebab>')` group,
   - migrate the module DB: `php artisan module:migrate $1 --database=mod_<snake> --no-interaction` (ask before migrating).
3. Delegate the feature test to the `test-writer` agent (happy path, 422 validation, 401 auth — with `http_code`/`status` envelope assertions).
4. Audit with the `api-reviewer` agent and fix any database-binding or architecture findings before finishing.
5. Final verification and report:
   - `php artisan route:list --path=api/v1/<kebab> --no-interaction`
   - `php artisan test tests/Feature/$1/ --no-interaction`
   - `vendor/bin/pint --dirty`

If `$2` is empty, ask which resource and which actions before starting.
