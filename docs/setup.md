# Local setup (Windows)

Needs PHP 8.4, Composer, Node 24, PostgreSQL 17.

```powershell
cd backend; composer install; Copy-Item .env.example .env; php artisan key:generate
```

Put a random value in `DB_PASSWORD` in `backend\.env`, then (asks for the `postgres` password):

```powershell
.\scripts\setup-db.ps1
```

```powershell
cd backend; php artisan migrate --path=database/migrations/control; php artisan db:seed
cd backend; php artisan storage:link   # once: serves menu item photos at /storage (M10d d3)
```

Create a restaurant account:

```powershell
cd backend; php artisan rms:tenant:create "Demo Cafe" --slug=demo
```

Run (two terminals): `php artisan serve` in `backend`, `npm run dev` in `frontend`. Open http://127.0.0.1:5173 (Vite listens on 127.0.0.1; `localhost` also works where it resolves to IPv4).

Tests: `php artisan test` in `backend`. They use `rms_control_test` and `rms_test_*` databases only.

Full suite needs more memory than the PHP default: `php -d memory_limit=1G vendor/pestphp/pest/bin/pest` (or set `memory_limit = 1G` in `php.ini`). Run one suite at a time: teardown drops `rms_test_*`.

If Composer reports SSL certificate errors behind antivirus HTTPS scanning, point `curl.cainfo` and
`openssl.cafile` in `php.ini` at a PEM export of the Windows root certificates. Do not disable verification.

## Realtime (Reverb, M5 kitchen display)

In `backend/.env`, set `BROADCAST_CONNECTION=reverb` and fill `REVERB_APP_ID`, `REVERB_APP_KEY` and `REVERB_APP_SECRET` (any random strings). Leave `REVERB_HOST=127.0.0.1`, `REVERB_PORT=8080` and `REVERB_SCHEME=http`. Then start the server:

    php artisan reverb:start --host=127.0.0.1 --port=8080

Clients (Echo with the `reverb` broadcaster) connect to `ws://127.0.0.1:8080` with `REVERB_APP_KEY`. They authorize private channels at `http://localhost:8000/api/v1/broadcasting/auth` with `Authorization: Bearer <token>` and `X-Tenant: <slug>`. The channel is `private-tenant.{tenantId}.branch.{branchId}.kitchen`. Broadcasts go out directly, so no queue worker is needed. If Reverb is not running, the API still works and the display falls back to polling. Tests set `BROADCAST_CONNECTION=null` and use fakes.

## Updating an existing setup

After pulling new code, apply control-plane and tenant migrations (M9 added platform 2FA tables; without this, creating a platform operator fails with "relation platform_login_challenges does not exist"):

```powershell
cd backend; composer install; php artisan migrate --path=database/migrations/control --force; php artisan rms:tenant:migrate
```

Backup/restore runbook and Docker deployment: `deploy/README.md`.
