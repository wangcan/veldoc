---
globs:
  - tests/**
  - database/factories/**
  - Modules/*/database/**
---

# Testing Conventions

## Layout

- Feature tests per module: `tests/Feature/<Name>/`; unit tests for pure Services/enums in `tests/Unit/<Name>/` (module-internal test folders are disabled — tests live in the root `tests/` tree only).
- Create via `php artisan make:test <Name>/... --feature` (or `--unit`), keeping folder casing consistent.

## Databases under test

- Tests use `RefreshDatabase`.
- Multi-database setup happens once in `tests/TestCase.php` / `phpunit.xml` env overrides: point the core connection and each `mod_<name>` connection at in-memory sqlite (`:memory:`) with `MOD_<NAME>_DB_DRIVER=sqlite` style overrides — the config in `config/database.php` stays MySQL-default.
- Module migrations for the connection under test must be migrated in `setUp()` when `RefreshDatabase` doesn't cover module paths:

```php
$this->artisan('migrate', [
    '--database' => 'mod_<snake>',
    '--path' => 'Modules/<Name>/database/migrations',
    '--realpath' => true,
]);
```

## Response envelope assertions

`NormalizeApiResponse` (see `.claude/rules/laravel-api.md`) collapses HTTP codes to 200/401/403/404/500 and adds `http_code`/`status` body fields. Assert the envelope, e.g. for a validation failure:

```php
$response->assertOk()->assertJson([
    'http_code' => 422,
    'status' => 1,
])->assertJsonValidationErrorFor('field');
```

Follow the existing patterns in `tests/Feature/ApiResponseNormalizationTest.php`.

## Factories & fixtures

- Module factories live in `Modules/<Name>/database/factories/` with namespace `Modules\<Name>\Database\Factories`; the model must override `newFactory()` so `HasFactory` resolves it (the default guesses `Database\Factories\...`, which does not exist for modules).
- Use factory states for repetitive scenarios; never hand-assemble rows in tests.
- Core models keep factories in the root `database/factories/`.

## Required coverage per API endpoint

1. Happy path (200/201) with a realistic payload.
2. Validation failure (422) with a deliberately invalid payload.
3. Auth failure (401) without a token.

## Running

- Whole suite: `php artisan test` (or `composer test`).
- One module: `php artisan test tests/Feature/<Name>/`.
- One test: `php artisan test --filter <TestName>`.
- After any failure, fix the code or the test — never delete a failing test to go green.
