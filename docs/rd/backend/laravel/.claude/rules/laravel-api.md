---
globs:
  - Modules/*/app/Http/**
  - Modules/*/routes/**
  - routes/**
---

# Backend API Conventions

This project is an **API-only backend**. No server-rendered views or session flows for business features; module assets/views generation is disabled in `config/modules.php`.

## Routing

- All module endpoints live in `Modules/<Name>/routes/api.php`, mounted by the module's `RouteServiceProvider` under `api/` — the routes file adds `auth:sanctum` + `prefix('v1/<kebab>')`.
- Business endpoints require `auth:sanctum`; open endpoints are an explicit whitelist inside the module routes file.
- RESTful resource naming: `/api/v1/order/orders`, `/api/v1/order/orders/{order}`; nested only one level.
- Named routes (`->name('order.orders.show')` — route names get the `api.` prefix from the RouteServiceProvider); inspect with `php artisan route:list --path=api`.
- API versioning: breaking changes introduce a new `v2/` prefix inside module routes, never mutate v1 responses in place.

## Layering

- **Controller** (thin): type-hint the FormRequest, call one Service method, return a Resource or `response()->json()`. No Eloquent queries in controllers.
- **FormRequest** for every write (and complex reads): `authorize()` first, then `rules()`. Rely on automatic 422 validation error rendering — don't re-implement it.
- **Service** for business logic: connection-aware queries, cross-module orchestration, transactions (`DB::connection('mod_x')->transaction(...)` when touching one module DB).
- **API Resource** for every entity payload; collections via `Resource::collection($paginator)` so responses keep `{"data": [...], "links": {...}, "meta": {...}}`.

## Response envelope (existing app convention)

- `App\Http\Middleware\NormalizeApiResponse` is prepended globally in `bootstrap/app.php` and applies to every `api/*` response, including exception-rendered ones.
- Outgoing HTTP status codes are limited to **200, 401, 403, 404, 500** (other 5xx → 500; everything else → 200). The original code is preserved in the body's `http_code` field; `status` is 0 for original 2xx, 1 otherwise.
- Feature tests must assert the envelope (adjusted HTTP status + `http_code`/`status`), not the raw business status code — see `.claude/rules/testing.md` and `tests/Feature/ApiResponseNormalizationTest.php`.
- Business layers may rely on this; don't add ad-hoc status-code mangling in controllers or resources.

## Errors & status codes

- Don't catch-and-swallow exceptions: let Laravel render 401 (auth), 403 (forbidden), 404 (missing), 422 (validation), 500.
- Business failures raise domain exceptions mapped in `bootstrap/app.php` `withExceptions()` (e.g. a domain conflict exception → 409 JSON, which the envelope then reports via `http_code`).
- JSON always: exceptions render JSON for `api/*` requests (`shouldRenderJsonWhen` in `bootstrap/app.php`); never redirect from an API route.

## Auth

- Laravel Sanctum tokens for API clients (stateless). No session auth on API routes.
- Never log or return tokens, secrets, or password hashes.

## Verification

After endpoint changes: `php artisan route:list --path=api` plus the module's feature tests (`php artisan test tests/Feature/<Name>/`).
