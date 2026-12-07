---
description: Scaffold a new nwidart module (module:make --api, route normalization, DB connection wiring)
argument-hint: <ModuleName> [driver]
allowed-tools: Read, Grep, Glob, Bash, Edit, Write, Agent
---

# Make Module

Create module `$1` for this multi-module Laravel API backend (modules are managed by nwidart/laravel-modules under `Modules/`).

1. If a driver argument (`$2`) is absent, default to `mysql` but confirm with the user before touching config.
2. Delegate the scaffolding to the `module-architect` agent, passing:
   - module name: `$1`
   - database driver: `$2` (or `mysql`)
   - pointers to the project rules (`.claude/rules/multi-module.md`, `multi-database.md`, `laravel-api.md`) and the `create-module` skill templates.
3. When the agent finishes, verify yourself and report:
   - `php artisan module:list --no-interaction`
   - `php artisan route:list --path=api --no-interaction`
   - `php artisan config:show database.connections.mod_<snake> --no-interaction`
   - `vendor/bin/pint --dirty`
4. Summarize the created module: paths, connection name, route prefix, the module migrate command (`php artisan module:migrate $1 --database=mod_<snake>`), and suggest `/project:make-endpoint $1 <Resource>` as the next step.

If `$1` is empty, ask which module to create (and what bounded capability it owns) before doing anything.
