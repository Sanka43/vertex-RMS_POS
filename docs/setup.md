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
```

Create a restaurant account:

```powershell
cd backend; php artisan rms:tenant:create "Demo Cafe" --slug=demo
```

Run (two terminals): `php artisan serve` in `backend`, `npm run dev` in `frontend`. Open http://localhost:5173.

Tests: `php artisan test` in `backend`. They use `rms_control_test` and `rms_test_*` databases only.

If Composer reports SSL certificate errors behind antivirus HTTPS scanning, point `curl.cainfo` and
`openssl.cafile` in `php.ini` at a PEM export of the Windows root certificates. Do not disable verification.
