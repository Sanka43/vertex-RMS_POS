# M9: Backup, deployment, security review, load test (spec §10.2, §15, §16, §18, limited by §17.1)

Scope (first release): encrypted backups with a proven restore, a Docker Compose + Nginx install, a final security review, a real concurrency and load test, and the small M8 leftovers. Single server, Sri Lanka, LKR, English UI.

Status: **draft by Atlas, 2026-12-20. Not started.** Items marked **[H]** wait for a human decision (last section).

## Findings that shape this spec

Checked read-only on 2026-12-20 at `b69582a`.

**This machine**
- **Docker is not available.** No `docker` or `podman`. WSL is not installed, and the WSL, VirtualMachinePlatform, Hyper-V and Containers features are disabled. Nginx and Redis are not installed either.
- Available: PostgreSQL 17.12 with all client tools in `C:\Program Files\PostgreSQL\17\bin` (not on PATH), including `pg_dump`, `pg_restore`, `initdb`; k6 2.2.0; PHP sodium; 16 logical CPUs, 15.6 GB RAM (about 5.5 GB free), 28 GB free on E:.
- `origin` is on GitHub. There is no CI workflow.

**The code**
- **Nothing needs Redis.** Cache and queue use the control database, Reverb runs as one node, and there is no Redis call in `app/`.
- **Nothing is queued.** There is no `ShouldQueue` class; `KitchenEvent` is `ShouldBroadcastNow`. A queue worker would be idle today.
- The scheduler has one job: `rms:idempotency:purge`, hourly.
- **No trusted proxies are configured.** Behind Nginx every request would appear to come from the proxy. All users would share the per-IP login limit (20/min per tenant), and audit rows would hold the wrong IP. This must be fixed before deployment.
- `tenant_database_connections.host` is stored per tenant. Moving to another server (for example `127.0.0.1` to `postgres`) needs that value rewritten.
- `pg_dump` of one database does not include roles. Tenant roles and passwords are rebuilt from the control DB, which needs the original `APP_KEY`.
- `TenantProvisioner::provision()` skips completed steps, so it cannot rebuild a role or grants during a restore. `migrate()` re-grants but reads the live database name.
- The frontend uses `crypto.randomUUID()` (orders, payments, offline) and a service worker. Browsers allow both only on HTTPS or localhost. **Plain HTTP on a LAN address breaks the POS**, so HTTPS is required.
- `VITE_REVERB_*` values are fixed when the frontend is built.
- `php artisan serve` on Windows handles one request at a time. Real concurrency needs several PHP processes.
- A second payment with the same `Idempotency-Key` sent *while the first is still running* waits for the order lock, then should get 409 `order_version_conflict`, not a replay. Money stays safe; a later retry gets the replay. Area 4 proves this.

## Out of scope
Automatic PITR, replicas and failover, Kubernetes, multi-server, signed licence files and update channels, S3 upload code, metrics stack (Prometheus/Grafana), backup/restore buttons in the UI, restoring a single table or business, published OpenAPI.

## Decisions (Atlas)
1. **Logical backups, one file per database**, so one tenant can be restored alone.
2. **Encrypted with a public key.** The server holds only the public key. A stolen server or backup disk cannot open old backups.
3. **Restore goes into a new database, then the pointer is switched.** The old database is never overwritten and never dropped by a command.
4. **`APP_KEY` is never in a backup.** Each backup records a key fingerprint, so a wrong key is found before the restore starts.
5. **No Redis in the first release.** Add it for a second API node, Reverb scaling, or if the load test shows the cache table is the bottleneck. This replaces "Production uses Redis" in `docs/decisions.md`.
6. **A queue worker is included though idle**, so the first queued job added later does not silently wait. Cost is one small container.
7. **Restore is console only.** Platform admin shows backup status, read-only.

---

# 1. Backup and restore

## Targets [H]
| Item | Target |
|---|---|
| RPO (data that can be lost) | 4 hours; alert when the newest good backup is older than 5 hours |
| RTO, one tenant | 1 hour |
| RTO, whole server | 4 hours, once a replacement server is available |
| Restore drill | Before release, then monthly and after any backup code change |

Offline POS sales still queued on a device are not lost. Sales already synced after the last backup are.

## PITR / WAL
- **Done in M9:** nothing is archived continuously. The runbook records what PITR would need (`archive_mode`, off-server WAL storage, `pg_basebackup`) and that it restores the whole cluster; one tenant is then dumped from that side copy.
- **Left out:** WAL archiving and PITR. This departs from spec §15.1 for the control plane. Reason: a logical dump is simpler to prove and restores one tenant alone.
- **Add it when** a customer needs an RPO under 4 hours, or a full backup run takes over 30 minutes.

## Schedule and retention
- `rms:backup:run` every 4 hours: every tenant with completed provisioning (suspended and cancelled included), **control DB last**. One failure does not stop the others; the command then exits non-zero.
- Also run before every upgrade, and for the control DB after a tenant is created or restored.
- Keep all backups for 7 days, one per day for 30 days, one per week for 12 weeks. Never prune the newest 3 good backups of a database.
- Backups hold personal data of customers anonymised later, for up to 12 weeks. State this in the runbook and privacy notes.
- Each file is copied to a second location (`RMS_BACKUP_COPY_PATH`) **[H]** and its SHA-256 re-checked there. Production status is red while this is not set.

## File format
`{control|tenant-<uuid>}_{UTC time}_{id}.rmsb`
- `pg_dump --format=custom` is streamed straight into encryption. Plain data never touches disk.
- A random key per file, sealed with `RMS_BACKUP_PUBLIC_KEY` (`sodium_crypto_box_seal`). Content uses sodium `secretstream`, with its final tag, so a truncated or changed file is refused.
- The header (format version, backup id, tenant id, migration version, `APP_KEY` fingerprint) is authenticated with the content. A file of tenant A cannot be restored as tenant B.
- Written as `.partial`, then renamed after `pg_dump` exits 0 and the final tag is written.
- Row counts per table, and sums of payments, refunds and stock movements, are taken in the **same snapshot** as the dump (`pg_export_snapshot` + `pg_dump --snapshot`) and stored in the encrypted content.
- The DB password goes through the process environment, never the command line or a log.

## Records
Control migration `2026_12_22_000001_create_platform_backup_records.php`:
- `platform_backup_records`: `id`, `tenant_id` null (null = control), `kind` (`scheduled|pre_upgrade|manual`), `status` (`running|succeeded|failed`), `copy_status` (`pending|succeeded|failed|not_configured`), `file_name`, `size_bytes`, `sha256`, `schema_version`, `app_key_id`, `started_at`, `finished_at`, `failed_step`, `pruned_at`. Index `(tenant_id, status, finished_at)`.
- `platform_restore_records`: `id`, `backup_id` (no FK, the backup may come from an older control DB), `tenant_id` null, `kind` (`drill|restore`), `status`, `checks jsonb`, `started_at`, `finished_at`, `operator`.

Raw tool errors go to the log with credentials redacted. Records and API responses hold only the step name.

## Commands (`backend/app/Core/Backup/`, thin commands in `Core/Console/`)
| Command | Does |
|---|---|
| `rms:backup:keygen --private-out=<path>` | Creates the key pair, prints the public key, writes the private key to a path outside the repo, refuses to overwrite |
| `rms:backup:run [slug] [--control] [--kind=]` | Backs up everything, one tenant, or control |
| `rms:backup:status [--json]` | Age, size and copy state per database, last drill. Exit 1 if any is late, failed or not copied |
| `rms:backup:prune [--dry-run]` | Applies retention in both locations |
| `rms:backup:verify <file> --private-key=` | Decrypts to the end and checks the header, hash and dump list. Writes nothing |
| `rms:backup:drill [slug] [--control] --private-key=` | Restores into `rms_drill_*`, runs the checks, records the result, drops only that drill database |
| `rms:restore:tenant {slug} <file> --private-key=` | Restores one tenant (below) |
| `rms:restore:control <file> --database= --private-key=` | Restores control into an empty database. Refuses a database that has tables |
| `rms:restore:tenants --from=<dir> --private-key= [--db-host=] [--db-port=]` | New-server recovery: recreates roles, restores the newest good file per tenant, rewrites host and port |

A DB advisory lock stops backup, restore and tenant migration from running against the same database together.

## Restoring one tenant
1. Run `verify`. Match the SHA-256 to the backup record, or to a value typed with `--sha256` when the record is gone. Check tenant id and `APP_KEY` fingerprint.
2. Require the tenant to be suspended. Wait until no session uses its database. Take a `manual` backup of the current state; if the database is unreadable, require `--skip-safety-backup`.
3. Create `rms_t_<uuid>_r<UTC time>` (54 characters, limit 63), with PUBLIC revoked.
4. `pg_restore --no-owner --no-acl --exit-on-error --single-transaction`.
5. Compare counts and sums with the backup **before** anything changes the data.
6. Recreate the tenant role if missing; apply pending migrations and grants. Refactor `TenantProvisioner` so role, migration and grant code accepts a target database. Do not copy the grant list.
7. Delete all login tokens and stored idempotency responses. If the old database is readable, anonymise again every customer anonymised since the backup.
8. Connect **as the tenant role**: reads work, a schema change is refused, an append-only update is refused.
9. Update `tenant_database_connections.database_name` in one transaction, write `platform_audit_logs` `tenant.restored`, clear that tenant's cached stats, and back up control.
10. The operator checks and reactivates the tenant. Undo is the same pointer switch back.

Any failure before step 9 leaves the live tenant as it was. The old database stays until a person drops it (runbook: after 7 days).

**After a restore:** orders made after the backup are gone, order numbers can repeat, and changes a till already synced are not resent. The runbook tells the operator to compare printed receipts.

## Keys
- **Backup private key:** two offline copies held by two people **[H]**, never on the server. Copied in for a drill or restore, then removed.
- **`APP_KEY`:** two offline copies, stored apart from the backups. Never printed by a backup command.
- Losing the private key makes every backup useless. Losing `APP_KEY` leaves tenant data restorable, but every tenant DB password must be reset by hand. The drill uses the offline copies, so it proves they work.

## Real restore tests
- **Automated (Pest, `tests/Feature/M9/`):** two tenants with paid orders, refund, stock and customer. Back up, change both, restore A. A matches the backup; **B's data, role, pointer and login are unchanged**. Also refused: wrong private key, changed byte, truncated file, B's file for A, wrong `APP_KEY`, active tenant. A failure forced at each step before the switch leaves A live.
- **New-server drill (manual, on this machine):** `initdb` a second, empty PostgreSQL 17 cluster in a new temporary folder on port 5433, using the installed binaries. Restore control and all dev tenants from files only, start the API against it, sign in, open an order and take a payment. Record the time. Stop the cluster; delete only that temporary folder.

---

# 2. Docker Compose + Nginx

## Files
```
deploy/
  compose.yml            compose.ci.yml
  .env.example           README.md (install, upgrade, rollback, restore)
  api/Dockerfile         api/php.ini        api/entrypoint.sh
  web/Dockerfile         web/nginx.conf.template
  postgres/init.sh
  scripts/install.sh  upgrade.sh  rollback.sh  smoke.sh
.dockerignore
.github/workflows/ci.yml   (only if [H] option A is chosen)
```

## Services
| Service | Image / command | Notes |
|---|---|---|
| `web` | Nginx + built frontend | Only service with public ports (80 redirects, 443) |
| `api` | PHP 8.4 FPM, non-root, OPcache | `pdo_pgsql bcmath intl pcntl sodium`; no dev packages |
| `worker` | same image, `queue:work --max-time=3600` | Idle today (decision 6) |
| `scheduler` | same image, `schedule:work` | Runs backups; image has the PostgreSQL **17** client |
| `reverb` | same image, `reverb:start` | Reached only through `web` |
| `migrate` | same image, one-off | Run by the install and upgrade scripts, not at every start |
| `postgres` | `postgres:17` | Named volume, internal network only, `scram-sha-256` |

No Redis service. All images are pinned by version and digest. Every long-running service has a health check, restart policy, memory limit and log rotation.

## Configuration
- **Nginx:** `/` serves the app with fallback to `index.html`. Missing files under `/assets/` return 404, not HTML. `/api/` goes to FPM; `/app/` is the WebSocket proxy to Reverb. `/apps/` (Reverb's publishing API) is not exposed.
- `index.html` and `sw.js`: `no-cache`. Hashed assets: one year, immutable.
- Headers: HSTS, `nosniff`, `frame-ancestors 'none'`, Referrer-Policy, and a CSP tested with the POS, offline mode and KDS.
- `/platform` and `/api/v1/platform/` accept only `PLATFORM_ALLOWED_IPS`; empty means denied.
- **Laravel:** `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=info` to stderr, config and routes cached. Trust only the proxy network, from an env value read through config.
- **Reverb:** the API publishes to `reverb:8080` over HTTP inside the network. The browser uses the public host, port 443, HTTPS. `allowed_origins` is limited to the public origin.
- **Database init** reuses `scripts/setup-db.sql`, with the test database moved out so production never creates it. `rms_admin` is not a superuser.
- Certificates are mounted from the host **[H]**. Plain HTTP is for localhost smoke tests only.

## Install, upgrade, rollback
- **Install:** check Docker, ports and disk; require the operator to set secrets; generate `APP_KEY` only when none exists; start PostgreSQL; run control migrations and the catalog seeder; start services; smoke test; print next steps (operator, tenant, owner, backup key, key copies).
- **Upgrade:** check `rms:backup:status`, then run a `pre_upgrade` backup (stop if it fails) → maintenance mode → stop scheduler and worker → control migrations → `rms:tenant:migrate` → start new images → smoke test → end maintenance. If any tenant fails to migrate, stop and list it.
- **Rollback:** start the previous image tags. Migrations are expand-only within a release, so the old code runs on the new schema. If it cannot, restore from the `pre_upgrade` backup; the runbook says what is lost. Never use `migrate:rollback` in production.
- Maintenance mode uses a driver all containers share, not a file inside one container.

## How it is verified without Docker here [H]
| Option | Proves | Cost |
|---|---|---|
| **A. GitHub Actions (recommended)** | Full install, upgrade, rollback and restore on real Linux Docker at every push | Needs permission to push; uses the repo's Actions minutes |
| B. Docker Desktop on this PC | The same, locally | Admin rights, WSL2, a restart, several GB of disk and RAM; check its licence terms |
| C. Linux staging server | The same, plus real performance numbers | A server and access to it |

Until one is chosen, only file review is possible and **area 2 cannot be marked done**. Native Windows runs do not prove the Docker setup.

The CI job: build → install → smoke (login, order, payment, WebSocket through Nginx) → back up → upgrade to a second tag with an added test migration → roll back → restore one tenant → `restart` and confirm data remains. It uses throwaway secrets and uploads no backups or `.env` as artifacts.

---

# 3. Final security review

Aegis reviews the M9 diff fully. For earlier milestones, confirm each §18 item against its existing test; do not re-review old code line by line.

| §18 item | First release | Evidence needed |
|---|---|---|
| Tenant isolation | Applies | `TenantIsolationTest`; repeat after a restore |
| Provisioning idempotent, recoverable | Applies | `ProvisioningTest`, `ProvisioningFailureTest` |
| Migration tracking per tenant | Applies | Forced mid-migration failure, then retry; other tenants unaffected |
| Auth, RBAC, branch scope on the server | Applies | List every route with its guard, permission and module; explain each route without one |
| Module entitlements | Applies | Same route list |
| Order, payment, refund, stock concurrency | Applies | Area 4 |
| Financial journals | Not in this release | No accounting module |
| Stock history append-only | Applies | DB grant and trigger tests, repeated after a restore |
| Idempotency, offline sync | Applies | M4 and M6 tests, area 4 scenario C |
| Online payment confirmation | Not in this release | Payments are recorded only |
| Audit coverage | Applies | Failed platform logins added; backup and restore audited |
| Backups encrypted, restore documented | Applies | Area 1 |
| Monitoring and alerting | Partly | `/up`, logs, `rms:backup:status`, failed jobs. External alerts are manual in this release |
| API docs published | Deferred | No outside integrations yet; the `docs/m*-spec.md` contracts stay internal |
| Load, security, recovery tests | Applies | Areas 1, 3, 4 |
| Self-hosted install, upgrade, restore | Applies | Area 2 |
| Privacy, tax, payment obligations | **Human** | Accountant confirms VAT/SSCL/service charge; privacy text reviewed |

**Also check:** login limits and audit IPs behind the proxy, including a forged `X-Forwarded-For`; CORS limited to the public origin (no `config/cors.php` exists, so the framework default applies); Reverb origins; security headers; secrets in images, logs and git history; `composer audit` and `npm audit`; non-root containers; the `local` disk's `serve` option turned off if unused; tokens in `localStorage` (accepted, with CSP as the control).

**Exit:** no open critical or high finding. Each medium is fixed or accepted in writing by the human.

## Open M8 security items
| Item | Recommendation |
|---|---|
| Failed platform logins not audited | **Fix in M9.** Write `platform.login_failed` with IP, reason class and user id when known. For unknown emails store a keyed hash, not the typed text (people type passwords there). Log throttled attempts as one row per window so the table cannot be flooded |
| No platform 2FA | **[H]** Release with the Nginx IP allowlist, denied by default. Build TOTP with recovery codes before the console is opened to any wider network |
| Old audit rows with customer details | **No clean-up tool.** Only dev tenants are affected and audit rows stay append-only. Never move a dev tenant to production; recreate dev tenants **[H]** |

---

# 4. Load test

## Setup
- Own tenant `load` on the dev control DB, never the test DBs and never `demo`.
- `rms:load:seed --slug=load --orders=100000 --cashiers=20` (local and testing only, refuses any other slug). It creates 2 branches, menu, stock links, 12 months of paid orders with bills, taxes, payments, refunds, voids and movements, then runs `ANALYZE`. Totals must reconcile: payments − refunds = net collected.
- It issues one token per cashier to a file ignored by git, because login is limited to 20/min per IP. API limits (120/min per user) stay **on**. The seed command deletes the tokens with `--cleanup`.
- On Windows: 8 `php artisan serve` processes on ports 8001–8008, and k6 spreads requests over them. Run nothing else during a measurement.
- Files: `backend/app/Core/Console/LoadSeed.php`, `load/lib.js`, `load/race.js`, `load/pos.js`, `load/reports.js`, `load/check.sql`, `load/run.ps1`, results in `docs/m9-load-results.md`.

## Scenarios
| # | Scenario | Pass |
|---|---|---|
| A | **Two parallel payments, same stock item:** 200 rounds, two different orders, two PHP processes | Every payment 201. Final stock = start − sold, exactly. One `sale` movement per order and item. No `inventory.deduct_failed`, no deadlock |
| B | Same, 8 at once, orders holding items X and Y in opposite line order; repeat with stock going below zero | As A. Negative stock is allowed and flagged, never lost |
| C | Same bill paid twice at once: same idempotency key, then different keys; 100 rounds each | Exactly one payment and one deduction. The other gets a replay or 409, never 5xx. Retrying the same key later returns the replay |
| D | Refund sent twice at once; link a customer while anonymising them; 100 rounds each | Never refunded above the paid amount. No name or phone left on the order or in stored responses |
| E | **Concurrent sales:** 20 cashiers, 2 branches, 10 minutes: create → bill → pay, about 2 sales a minute each, KDS polling on | No 5xx, no lost or duplicate order or bill numbers, all totals reconcile, plus the latency targets |
| F | **Reports at 100k orders:** all 9 reports at 30 and 366 days, both dashboard calls, CSV; alone, then during E | Latency targets; results equal direct SQL totals. `range_too_large` is a valid result for CSV above 5,000 rows |

**A race round counts only if the two requests overlapped.** Log start and end times; at least 90% of rounds must overlap or the run is repeated. Any money or stock mismatch fails M9, whatever the latency.

## Latency targets (p95)
| Request | Linux, 4 vCPU / 8 GB (release gate) | This PC (guide only) |
|---|---|---|
| Create order, bill | 500 ms | 1,500 ms |
| Payment | 800 ms | 2,000 ms |
| Dashboard | 1 s | 1 s, alone |
| Report, 366 days | 2 s | 2 s, alone |
| Reports during scenario E | 3 s | record only |

Correctness (A–D, and the checks in E) must pass on this PC. CI runners are too noisy for latency. Without a Linux staging server, the release gate stays **unverified** and is reported that way. If a report misses its target, Dax checks `EXPLAIN (ANALYZE, BUFFERS)` before adding an index.

---

# 5. Open M8 issues

| Issue | M9 | Owner |
|---|---|---|
| Voids/refunds CSV shows UTC times | Fix: branch-local time with offset, e.g. `2026-12-20 14:05 +05:30`. Check other CSV timestamps, including voided payments | Forge |
| CSV filter row lists branch IDs | Fix: branch names, escaped like other cells | Forge |
| After sign-out the next user can land on "You do not have access" | Fix: a manual sign-out forgets the old page. After login go to the saved page only if allowed, otherwise the user's first allowed page. An expired session still returns the same user | Pixel |
| Dashboard shows "17362 min" | Fix: "12 d 1 h", "3 h 20 min", "45 min" | Pixel |
| Voided payments table, 60 s refresh not checked | Check in the browser | Vera |
| Link/anonymise race not tested | Scenario D | Vera |
| Reports at 100k orders | Scenario F | Vera |
| Names typed on orders are not linked; notes can hold personal data | Defer. Document as a known limit and tell staff not to put personal data in notes | Atlas |
| Dev leftovers from QA | Remove after approval **[H]** | Dax |

---

# 6. Backend and UI additions

- `GET /api/v1/platform/backups` with new permission `platform.backups.view` (Platform Admin and Support): per tenant and control, `last_success_at`, `age_minutes`, `size_bytes`, `copy_status`, `state` (`ok|late|failed|never`); plus `last_drill` {date, status}. No paths, file names, hosts, database names or errors.
- The age rule lives in one class used by both the API and `rms:backup:status`.
- **Screen** `/platform/backups`: summary line, table with late and failed first, last drill, plain words beside colour. The tenant page shows the last backup. No download, run or restore button.
- Scheduler (`routes/console.php`): backup every 4 hours, prune daily, expired platform tokens purged daily, all `withoutOverlapping` with an expiry longer than the longest expected run.

---

# 7. Steps

**Test rule:** one `php artisan test` at a time across the whole team, since all runs share `rms_control_test` and `rms_test_*`. The step marked "holds the test DB" is the only one that may run it. Load measurements never run beside a test run.

| # | Owner | Work | Main files | Accepted when | Needs |
|---|---|---|---|---|---|
| 1 | **Dax** (holds the test DB) | Area 1: records, commands, provisioner refactor, restore tests, `docs/backup-restore.md` | `backend/app/Core/Backup/*`, `Core/Console/*Backup*`, `*Restore*`, `Core/Tenant/TenantProvisioner.php`, control migration, `config/rms.php`, `tests/Feature/M9/Backup*`, `Restore*` | Automated restore tests pass. New-server drill done with the time recorded. B proven unchanged | – |
| 2 | **Forge** (holds the test DB) | Trusted proxies, CORS config, failed-login audit, CSV fixes, backups API, schedule | `bootstrap/app.php`, `config/cors.php`, `routes/console.php`, `routes/api.php`, `Core/Platform/*`, `Modules/Reports/{Csv,ReportController,ReportScope}.php`, `PlatformCatalogSeeder.php`, `tests/{Feature,Security}/M9/` | A forged `X-Forwarded-For` is ignored from an untrusted address; a throttled login writes one row; the API returns no DB details | 1 |
| 3 | **Pixel** | Backups screen, landing after login, open-order age | `features/platform/*`, `features/auth/LoginPage.tsx`, `shared/auth.tsx`, `features/dashboard/DashboardPage.tsx`, `shared/format.ts` | Lint and build pass; a cashier signing in after a manager lands on an allowed page | 2 |
| 4 | **Bolt** | Area 2 | `deploy/*`, `.dockerignore`, `scripts/setup-db.sql` (test DB split), `.github/workflows/ci.yml` | The chosen option runs install, smoke, upgrade, rollback and restore green. Without one: "written, not verified" | Files can start with step 1; verification needs 1–3 and **[H] 1** |
| 5 | **Dax** | Load seed and SQL checks | `Core/Console/LoadSeed.php`, `load/check.sql` | 100k orders seeded; totals reconcile; other tenants untouched | 1 |
| 6 | **Vera** | k6 scripts, scenarios A–F, results | `load/*.js`, `load/run.ps1`, `docs/m9-load-results.md` | A–D pass with overlap shown; E and F recorded against targets. Defects go to Forge (code) or Dax (SQL) | 2, 5 |
| 7 | **Aegis** (holds the test DB) | Area 3 | Findings in `docs/m9-security-review.md`, tests in `tests/Security/M9/` | Every §18 row has evidence or a written deferral. No open critical or high | 1–6 |
| 8 | **Vera** (holds the test DB, after 7) | Milestone check: full suite, browser pass on steps 2–3 and area 5, runbook followed as written | – | Full suite, Pint, lint and build pass; an operator can restore a tenant using only the document | 7 |
| 9 | **Atlas** | Docs and commit | `docs/decisions.md`, `docs/setup.md`, `HANDOFF.md`, `README.md`, `CLAUDE.md` | Unverified items are listed openly; then commit | 8 |

Each step ends with its own checks: the affected tests, `pint --test` for PHP, lint and build for the frontend. The full suite (about 9 minutes) runs at the end of steps 1, 2, 7 and 8.

# 8. M9 is done when
- One tenant and a whole server have been restored from encrypted files, with times inside the RTO and the other tenant unchanged.
- The Docker install, upgrade, rollback and restore ran on a real Docker host.
- Scenarios A–D pass with proven overlap. E and F results are recorded, and the Linux gate is passed or reported as unverified.
- No critical or high security finding is open, and the human has accepted any remaining medium.
- The full suite, Pint, lint and build pass.

# 9. Decisions for the human

**Answered 2026-12-20:**
- 1: GitHub Actions. No push until the human has settled the repo's visibility (it is public now).
- 2: yes, up to 4 hours of data loss is accepted; PITR later.
- 5: operators have no fixed IP or VPN, so **platform TOTP with recovery codes is built in M9**. This replaces the "release with the IP allowlist" recommendation.
- 6: yes, after a successful backup.
- 3, 4 and 7 are still open; they block launch, not M9.

| # | Decision | Recommendation | Blocks |
|---|---|---|---|
| 1 | Where to verify Docker | **GitHub Actions.** Needs your permission to push; nothing is installed on this PC | Finishing step 4 and M9 |
| 2 | Is losing up to 4 hours of data acceptable, with PITR left for later? | **Yes** for the first release | Step 1 schedule |
| 3 | Second backup location, and who holds the keys | A different machine or cloud storage mounted as a folder, not another disk in the same server. Two people hold the backup private key and `APP_KEY` | Production only; M9 tests use a local folder |
| 4 | Where the first release runs, and its domain | **One hosted Linux server** (4 vCPU, 8 GB) with a real domain and HTTPS certificate. The same server can serve for the latency gate before launch | Production and the latency gate |
| 5 | Platform 2FA | **Release with the IP allowlist, add TOTP next.** If operators have no fixed IP or VPN, build TOTP in M9 instead | Step 2 scope |
| 6 | Delete dev data: the `vera-qa-throwaway-m8` database and the `vera.qa@platform.test` operator; recreate the demo tenants | **Yes**, after a successful backup. Cannot be undone | Dev clean-up only |
| 7 | Tax and privacy review by an accountant or adviser | Arrange it now; it can run beside M9 | Launch, not M9 |
