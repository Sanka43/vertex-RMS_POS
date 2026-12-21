# Universal RMS

Multi-tenant restaurant management / POS (Sri Lanka, LKR, English UI; Windows native dev).

## Stack
- `backend/`: PHP 8.4, Laravel 13, Sanctum, Reverb, PostgreSQL 17, Pest 5, Pint.
- `frontend/`: React 19, TypeScript 7, Vite 8, Tailwind 4, React Router 7, Laravel Echo, oxlint.

## Folder map
- `backend/app/Core/`: Audit, Authentication, Authorization, Console (`rms:*`), Http, Licensing, Tenant
- `backend/app/Modules/`: Business, Users, Menu, Tables, Pos, Kitchen (controllers, models, services together)
- `backend/routes/api.php`: all API routes
- `backend/database/migrations/{control,tenant}/`: control-plane DB vs per-tenant DB
- `backend/tests/`: `Unit/`, `Security/`, `Feature/M*/` (per milestone)
- `frontend/src/app/App.tsx`: routes
- `frontend/src/features/`: admin, auth, menu, tables, pos, kds, platform (empty)
- `frontend/src/shared/`: `api.ts`, auth, `hooks.ts`, `rules.ts`, `types.ts`, `ui.tsx`, `format.ts`, `realtime.ts`
- `docs/`: spec, decisions, setup, per-milestone `m*-spec.md` / `m*-ui.md`
- `scripts/`: `setup-db.ps1`, `serve-api.ps1`

## Commands (PowerShell, from repo root)
Install / first setup (full steps in `docs/setup.md`):
```powershell
cd backend; composer install; Copy-Item .env.example .env; php artisan key:generate
.\scripts\setup-db.ps1                      # set DB_PASSWORD in backend\.env first
cd backend; php artisan migrate --path=database/migrations/control; php artisan db:seed
cd frontend; npm install
```
Copy `.env.example` only when `backend\.env` does not exist. Do not use `composer setup`: it runs a plain `migrate`.

Dev:
```powershell
cd backend; php artisan serve                              # :8000
cd frontend; npm run dev                                   # :5173, proxies /api to :8000
cd backend; php artisan reverb:start --host=127.0.0.1 --port=8080   # kitchen display
```
Checks:
```powershell
cd backend; php artisan test                # or --filter=Name
cd backend; vendor\bin\pint                 # format (--test = check only)
cd frontend; npm run lint                   # oxlint
cd frontend; npm run build                  # tsc -b (the typecheck) + vite build
```
No frontend test runner. No PHP static analyser. No deploy command yet (Docker/Nginx is M9).

Tenant commands (`php artisan ...` in `backend`): `rms:tenant:create "Name" --slug=x`, `rms:tenant:owner {slug} {email}`,
`rms:tenant:migrate [slug]`, `rms:tenant:provision {slug}`, `rms:tenant:status {slug} {status}`, `rms:demo`, `rms:demo-orders`.

## Conventions
- Responses go through `ApiResponse::ok()` / `::error()` (`success, message, data, meta.request_id`).
- Business-rule refusals: `throw new RuleViolation('snake_code', 'Message', 422|409)`.
- Routes sit inside the `tenant` + `auth:sanctum` + `module:*` groups, each with `permission:<code>` and `whereUuid`.
  Permission codes live in `Core/Authorization/PermissionCatalog`. Controllers also check branch scope (e.g. `PosService::authorize`).
- Inline `$request->validate()`; JSON shaping in presenters (`Pos/Presenter`); docblocks cite the spec section.
- Money is decimal (`Brick\Math\BigDecimal`, `Pos/Money`), never float.
- Frontend calls the API through `shared/api.ts` (`ApiError`); no direct `fetch` in features.

## Gotchas
- Tenant requests need `X-Tenant: <slug>` (or a verified domain). `ResolveTenant` must run before auth.
- Tenant DB roles cannot change schema; after adding a tenant migration run `rms:tenant:migrate`.
- Cache keys and queued jobs touching tenant data must carry the tenant id.
- `APP_KEY` encrypts tenant DB credentials: never regenerate it on an existing setup.
- Tests use `rms_control_test` and `rms_test_*`. Teardown can fail with "permission denied to terminate process".
- Several requests in one test: call `app('auth')->forgetGuards()` between them.
- `backend/CLAUDE.md` is Laravel's stock bootstrap text (install PHP / Laravel Boost). Skip it; do not add packages for it.
- After pulling new control migrations, run `php artisan migrate --path=database/migrations/control` on existing setups.
- `php` not found: open a new terminal (`scripts/serve-api.ps1` reloads PATH).
- Antivirus SSL errors in Composer: fix the CA bundle in `php.ini`; never disable verification.
- `HANDOFF.md` and `README.md` progress can lag; trust `git log` and `git status`. Uncommitted work may be in the tree: do not discard it.

## Read next
- `HANDOFF.md` (status, known issues, environment; Sinhala)
- `docs/spec.md` (full spec; first release = §17.1), `docs/decisions.md` (change decisions there first)
- Last milestone: `docs/m9-spec.md`, `docs/m9-security-review.md`; deploy files in `deploy/`, load test in `load/`
