# Backup and restore

For the person who runs the server. Design: `docs/m9-spec.md` area 1. Run every command in `backend` with `php artisan ...`.

Each database (control, and one per tenant) is backed up to its own encrypted `.rmsb` file. A restore always goes into a **new** database. The live one is never overwritten or dropped.

## Defaults waiting for the owner's confirmation

These are working values in `config/rms.php`, not decisions.

| Setting | Default |
|---|---|
| Backup every | 4 hours, so up to 4 hours of sales can be lost |
| Reported as late after | 5 hours |
| Keep | everything for 7 days, then one a day to 30 days, then one a week to 12 weeks |
| Always kept | the newest 3 backups of every database, also for a cancelled tenant |

The scheduler (`php artisan schedule:work`) backs up everything every `RMS_BACKUP_EVERY_HOURS` hours (4 by default) and prunes old backups daily at 20:30 UTC (02:00 in Sri Lanka). Without the scheduler, backups run only when someone runs them, when a tenant is created or restored (control only), or during an upgrade.

## Set up once

1. Make two folders outside the project: one on the server, and one on **another machine or cloud storage** mounted as a folder. A second disk in the same server does not protect against theft or fire.
2. Create the key pair:
   ```
   php artisan rms:backup:keygen --private-out=D:\keys\rms-backup.key
   ```
3. Put these in `backend/.env`:
   ```
   RMS_BACKUP_PATH=D:\rms-backups
   RMS_BACKUP_COPY_PATH=\\other-machine\rms-backups
   RMS_BACKUP_PUBLIC_KEY=<printed by keygen>
   ```
   Set `RMS_PG_BIN` only if the PostgreSQL 17 tools are not in `C:/Program Files/PostgreSQL/17/bin` (Windows) or on `PATH` (Linux).
4. Move the private key off the server: **two offline copies, held by two people**.
5. Keep a copy of `APP_KEY` offline as well, **separately from the backups**.
6. Run `rms:backup:run`, then `rms:backup:status`.
7. Run `rms:backup:drill` once with the private key, to prove the key works.

### What a lost key means

| Lost | Result |
|---|---|
| Backup private key | Existing backups cannot be opened by anyone. Make a new pair and take new backups at once. |
| `APP_KEY` | The database passwords stored for the tenants and the platform operators' 2FA keys cannot be read. These commands refuse a backup made with another `APP_KEY`, and there is no command that replaces the stored passwords. |

After replacing the key pair, keep the old private key for as long as backups made with it are kept (12 weeks).

## Every day

| Command | Use |
|---|---|
| `rms:backup:run` | All tenants, then control. `rms:backup:run <slug>` or `--control` for one. |
| `rms:backup:status` | Age, size and copy state. `--json` for scripts. |
| `rms:backup:prune --dry-run` | Shows what retention would remove. Without `--dry-run` it removes the files in both places. |
| `rms:backup:verify <file> --private-key=<path>` | Checks a file. Writes nothing. |

`run` and `status` end with exit code 1 when something needs attention: a backup is late or failed, or there is no second copy. If one database fails, the others still run. Details are in `backend/storage/logs/laravel.log`.

## Restore one restaurant

Other tenants keep working throughout.

**What will be lost:** everything entered after the backup was taken, including orders, payments, refunds and stock changes. Say this to the owner before you start, and collect the printed receipts and closing totals from that period.

1. Find the file. The name holds the tenant id and the UTC time: `tenant-<id>_<time>_<backup id>.rmsb`.
2. Close the tills. Ask each cashier to bring offline orders online first: an order still waiting on a till can be refused or rejected after the restore.
3. Suspend the tenant:
   ```
   php artisan rms:tenant:status <slug> suspended --reason="Restore"
   ```
4. Check the file:
   ```
   php artisan rms:backup:verify <file> --private-key=<path>
   ```
5. Restore:
   ```
   php artisan rms:restore:tenant <slug> <file> --private-key=<path>
   ```
   It takes a safety backup of the current data, restores into a new database, compares every table's row count and the money and stock totals with the backup, applies migrations and rights, then switches the tenant over. **Write down the old and new database names it prints.**
6. Start it again and check it:
   ```
   php artisan rms:tenant:status <slug> active
   ```
   Everyone has to sign in again. Compare the last order, today's sales and one stock item with what you expect.
7. Enter the missing sales from the printed receipts. **Order numbers given after the backup will be used again**, so write the old number in the order note.
8. Remove the private key from the server.

If a step fails, the tenant is still on its current database and the half-made one is removed. Read the message, fix the cause and run the command again, or reactivate the tenant.

Messages you may see:

| Message | Do |
|---|---|
| Suspend the tenant first | Step 3. |
| The tenant database is still in use | Stop the queue worker and any open database tool, then try again. |
| This backup is not in the records | The file is not known to this control database. Check where it came from, then pass the hash from `rms:backup:verify` as `--sha256=`. |
| It stops at step `safety_backup`, or at `connect` or `dump` | The current database could not be backed up. Only if it is truly unreadable, add `--skip-safety-backup`. |

### Customers who asked to be forgotten

Customers anonymised after the backup are anonymised again during the restore. If the old database could not be read, the command says so and you must repeat them by hand. The older data stays inside the encrypted backup files until retention removes them, up to 12 weeks, or longer for the newest 3 backups of a tenant that is no longer backed up.

### Undo a restore

The old database is kept. Sales made after the restore are in the new one and are lost by going back.

1. Suspend the tenant.
2. In `psql`, connected to the control database as `rms_admin`, using the names printed in step 5:
   ```sql
   BEGIN;
   UPDATE tenant_database_connections SET database_name = '<old database>'
   WHERE database_name = '<new database>';  -- must say UPDATE 1, otherwise ROLLBACK
   COMMIT;
   ```
   If the names were not written down:
   ```sql
   SELECT started_at, checks->>'old_database' AS old, checks->>'new_database' AS new
   FROM platform_restore_records WHERE kind = 'restore' ORDER BY started_at DESC;
   ```
3. If RMS was upgraded in between, run `rms:tenant:migrate <slug>`.
4. Reactivate the tenant and check it. Sessions from before the restore work again in the old database.

### Remove the old database

Nothing removes it automatically. After 7 days without problems, check that no row in `tenant_database_connections` names it, then run `DROP DATABASE "<old database>";` by hand. This cannot be undone.

## The whole server is lost

You need: the backup folder, the private key, the original `APP_KEY`, and the same or a newer RMS version.

1. Install PostgreSQL 17 and RMS, and create the `rms_admin` role as in `docs/setup.md`. Put the **original** `APP_KEY` in `.env` first. **Do not start the application, the worker or the scheduler.**
2. Create an empty control database owned by `rms_admin`, and set `DB_HOST`, `DB_PORT` and `DB_DATABASE` to it. Do not run migrations.
3. Restore control from the newest `control_*.rmsb`:
   ```
   php artisan rms:restore:control <file> --database=rms_control --private-key=<path>
   ```
4. **The restored tenants still point at the old server.** This command first moves them all to the new one, then restores each from its newest good file:
   ```
   php artisan rms:restore:tenants --from=<folder> --private-key=<path> --db-host=<DB_HOST> --db-port=<DB_PORT>
   ```
   It refuses any address other than this application's own database server. It can be run again: finished tenants are left alone.
5. Run `php artisan migrate --path=database/migrations/control --force` and `rms:tenant:migrate` if this RMS version is newer.
6. Check that no tenant points elsewhere:
   ```sql
   SELECT host, port, count(*) FROM tenant_database_connections GROUP BY 1, 2;
   ```
7. Start the application, sign in to each tenant, take a test order, then run `rms:backup:run`.

Restoring control also signs out every platform operator and brings back their 2FA as it was at the backup (`docs/m9-2fa.md`):

- The same phone and recovery codes work, because the 2FA keys are opened with the original `APP_KEY`.
- **Recovery codes used after the backup work again.** Each operator should create new ones after signing in.
- An operator who enrolled after the backup must enrol again, and until then the password alone is enough. One whose 2FA was reset after the backup needs `rms:platform:2fa-reset` again.

If it warns about a newer file that is not in the control backup's records, control was backed up before that file. Check that the file comes from your own backup folder, then use `--accept-unrecorded`.

A tenant created after the last control backup is not in the restored control database. Control is backed up right after each tenant is created to keep this gap small.

## Drills

Monthly, and after every upgrade:

```
php artisan rms:backup:drill --private-key=<path>
```

It restores the newest backup of every database into temporary `rms_drill_*` databases beside the live ones, runs the same checks as a real restore, and removes them. `rms:backup:status` shows the last drill. It needs free disk space for the largest database.

Once a year, or after changing servers, practise the whole-server recovery on a separate PostgreSQL server.

### Measured

Windows development machine, 20 December 2026, live server on port 5432 and a new, empty PostgreSQL 17 cluster on port 5433. The databases are small (encrypted files of 0.07 to 0.26 MB), so **these times say little about a busy restaurant**. Measure again with the load-test data (M9 area 4).

| Step | Time |
|---|---|
| Back up 4 tenants and control, with second copies | 3.5 s |
| Restore control | 0.8 s |
| Restore 4 tenants | 4.5 s (0.9 to 1.1 s each) |
| Whole recovery: create the cluster, restore everything, point tenants at it | 9.5 s |
| `rms:backup:drill` for all 5 databases | 5.5 s |

PostgreSQL was already installed, and the files and keys were at hand. A real recovery also needs the time to find a machine and install the software.

Checked: every restored tenant table was identical to the live one, apart from the sessions and stored replies that a restore clears. On the restored system a cashier signed in, opened an order, billed it and took payment. Row-by-row hashes of all 318 tables in the 9 live databases were identical before and after the recovery.

## Not covered

- **Anything between two backups.** Recovery to any minute needs WAL archiving: `archive_mode = on`, an `archive_command` that copies to another machine, and regular `pg_basebackup`. It restores the whole server, not one tenant. Left out of the first release.
- **Files outside the databases:** `.env`, certificates and the application itself.
- **Forgotten passwords.** A restore brings back the passwords of the backup. There is no password reset command yet.
- **An alarm.** `rms:backup:status` reports problems only when something runs it.
