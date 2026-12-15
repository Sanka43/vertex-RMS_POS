# Universal RMS: Handoff (2026-12-07)

අලුත් session එකකට හෝ developer කෙනෙක්ට continue කරන්න ඕන හැම දේම මෙතන තියෙනවා.

## කියවන්න ඕන files
- [docs/spec.md](docs/spec.md): සම්පූර්ණ technical specification
- [docs/decisions.md](docs/decisions.md): design තීරණ
- [docs/setup.md](docs/setup.md): local setup
- [README.md](README.md): milestone progress

## Scope (user approve කරපු plan එක)
- **First release** විතරයි (spec §17.1). Sri Lanka, LKR, English UI, Windows native dev.
- එක milestone එකක් ඉවර කරලා, tests pass කරලා, commit කරලා ඊළඟට.

| # | Milestone | තත්ත්වය |
|---|---|---|
| M0 | Skeleton (Laravel 13 + React/Vite/Tailwind) | ✅ Commit `00d158c` |
| M1 | Control plane, tenant provisioning, licensing | ✅ Commit `00d158c` |
| M2 | Login, users, roles, business, branches, tax, audit | ✅ Commit `0abf5ab`, `6b09f6c` |
| M3 | Menu, floors/tables | ✅ Commit `a1aa8fd` |
| M4 | POS, orders, bills, payments, refunds, receipts | ✅ Commit `c1fd9e6` |
| M5 | Kitchen Display (Reverb) | ✅ Tests 108/108 pass (2026-12-16) |
| M6 | Offline POS (PWA, sync, cash only) | ⬜ |
| M7 | Basic inventory + sale එකෙන් stock අඩුවීම | ⬜ |
| M8 | Customers, reports, dashboard, platform admin UI | ⬜ |
| M9 | Backup/restore, Docker/Nginx, security review | ⬜ |

Scope එකෙන් පිට: reservations, rooms, purchasing, recipe costing, accounting, HR/payroll, loyalty, QR/online/kiosk/delivery, Flutter, hotel PMS, AI, self-hosted licensing.

## දැනට වැඩ කරන දේවල් (M0, M1)
- `rms_control` database එක + tenant එකකට වෙනම database සහ restricted role.
- Resumable provisioning, tenant status transitions සහ history.
- Tenant resolver (`X-Tenant` header හෝ verified domain), plans/modules/entitlements.
- API envelope, request id, `GET /api/v1/health`, `GET /api/v1/tenant`.
- Commands: `rms:tenant:create | provision | migrate | status`.
- Frontend: `/admin`, `/pos`, `/kds`, `/platform` placeholder pages විතරයි.

M1 commit කරද්දී tests 13/13 pass වුණා.

## M2: ලියලා තියෙන දේවල්
| File / folder (`backend/`) | දේ |
|---|---|
| `database/migrations/tenant/..000002_*`, `..000003_*` | businesses, branches, tax profiles, users, roles, permissions, tokens, login history, audit logs |
| `app/Core/Authorization/` | `PermissionCatalog`, `Access` (tenant/business/branch scope), `RequirePermission` |
| `app/Core/Audit/Audit.php` | audit trail |
| `app/Core/Authentication/` | `AuthController` (login/me/logout), tenant `PersonalAccessToken` |
| `app/Modules/Business/` | models, Business/Branch/TaxProfile controllers |
| `app/Modules/Users/` | models, User/Role/AuditLog controllers, `UserGuard` (privilege escalation වළක්වනවා) |
| `app/Providers/AppServiceProvider.php` | Sanctum token model, disabled user block, login rate limit |
| `app/Core/Tenant/TenantProvisioner.php` | permission sync, audit/login tables append-only |

⚠️ Migrations සහ permission sync එක tests වලදී run වුණා. **Controllers, auth සහ access checks එක පාරක්වත් run කරලා නැහැ.** Routes තවම නැහැ.

## M2: ඉතිරි වැඩ (මේ පිළිවෙලට)
1. `routes/api.php`: `tenant` group එක ඇතුළේ
   - `POST /auth/login` (`throttle:login`)
   - `auth:sanctum` + `module:foundation` group: `/auth/me`, `/auth/logout`
   - `/businesses` (GET, POST, PATCH), `/branches` (GET, POST, show, PATCH)
   - `/branches/{branch}/tax-profiles` (GET, POST, PATCH `{taxProfile}`)
   - `/users` (GET, POST, PATCH), `/roles` (GET, POST, PUT), `/permissions`, `/audit-logs`
   - හැම route එකකටම `permission:<code>`, ids වලට `whereUuid`
2. `bootstrap/app.php`:
   - `permission` => `RequirePermission::class` alias
   - `$middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: ResolveTenant::class);`
     (මේක නැත්නම් tenant DB connect වෙන්න කලින් user/route model lookup වෙනවා)
3. `config/auth.php`: `App\Models\User` → `App\Modules\Users\User` (පරණ class එක delete කරලා)
4. අලුත් files:
   - `app/Core/Tenant/OwnerSetup.php`: පළමු business, branch, `Owner` role එක තියෙන user
   - `app/Core/Console/CreateOwner.php`: `rms:tenant:owner {slug} {email}`, password `secret()` prompt එකෙන්
   - `app/Core/Console/DemoData.php`: `rms:demo` (local විතරයි, `DEMO_PASSWORD` env, `config/rms.php` එකේ `demo_password`)
5. Tests: login, tenant A token එක tenant B එකේ වැඩ නොකිරීම, branch manager ට වෙන branch එකක data නොපෙනීම, privilege escalation, disabled user, audit log update/delete කරන්න බැරිවීම. (එකම test එකේ requests කීපයක් නම් `app('auth')->forgetGuards()`.)
6. Frontend: login page (restaurant code, email, password), admin pages (branches, tax, users, audit log). `src/shared/api.ts` පාවිච්චි කරන්න.
7. `php artisan rms:tenant:migrate` (demo tenants වලට අලුත් tables), browser එකේ verify, `vendor/bin/pint`, README tick, commit.

## දන්නා ප්‍රශ්න
- **Test teardown එක සමහර වෙලාවට fail වෙනවා.** අන්තිම run එක 12/13. `DROP DATABASE ... WITH (FORCE)` → `permission denied to terminate process`. හේතුව බොහෝදුරට කලින් connection එකක් තවම close වෙලා නැති එක (තහවුරු කරලා නැහැ). විසඳුමක්: `tests/TestCase.php::dropTestTenants()` එකේ retry එකක්, හෝ postgres superuser ලෙස `GRANT pg_signal_backend TO rms_admin` (local dev විතරක්). Fail වුණාම `rms_test_*` database එකක් ඉතිරි වෙන්න පුළුවන්.
- Sanctum token model එක tenant DB එකට bind වෙලා. M8 platform admin login එකට වෙනම guard/token handling ඕනේ.
- Password reset, 2FA, user sessions/devices තවම නැහැ.
- Tax rates සහ ගණනය කරන පිළිවෙල accountant කෙනෙක්ගෙන් තහවුරු කරගන්න ඕනේ (M4 කලින්).

## Environment
| දේ | විස්තර |
|---|---|
| PHP 8.4.28 | winget install; `php.ini` එකේ extensions on කළා |
| Composer 2.11 | PHP folder එකේම |
| PostgreSQL 17 | service `postgresql-x64-17`, port 5432 |
| Roles / DBs | `rms_admin`, `rms_control`, `rms_control_test` (`scripts/setup-db.ps1`) |
| Secrets | `backend/.env` (git එකට යන්නේ නැහැ). `APP_KEY` නැති වුණොත් tenant DB credentials කියවන්න බැහැ |
| Demo tenants | `demo` (standard), `grill` (starter). Users තවම නැහැ |
| Avast | HTTPS scan නිසා PHP එකට Windows root certificates export කරලා දුන්නා (`windows-root-ca.pem`). SSL verification off කරලා නැහැ |
| Dev servers | `.claude/launch.json`: `api` (8000), `web` (5173) |

පරණ terminal එකක `php` හම්බ වෙන්නේ නැත්නම් අලුත් terminal එකක් open කරන්න.

## Run කරන්න
```powershell
cd E:\RMS\backend; php artisan serve
```
```powershell
cd E:\RMS\frontend; npm run dev
```
```powershell
cd E:\RMS\backend; php artisan test
```

## අලුත් session එකකට දෙන්න prompt එක
> `E:\RMS\HANDOFF.md` කියවලා M2 ඉතිරි වැඩ ඉවර කරන්න.
