# Universal RMS on one Linux server (Docker Compose + Nginx)

> **Status: written, not yet run on Docker.** Do not use in production until the M9 install, upgrade, rollback and restore run has passed. The GitHub Actions job `CI` does that run on every push (`deploy/ci/run.sh`).

Needs: Linux, 4 vCPU, 8 GB RAM, Docker Engine with Compose 2.24 or newer, `curl`, `flock`, ports 80 and 443, a domain name and an HTTPS certificate. The POS does not work over plain HTTP.

Run every command from the repository root.

```bash
alias rms='docker compose --project-directory deploy -f deploy/compose.yml'
```

## Install

1. Check out the release, then create the settings file:
   ```bash
   cp deploy/.env.example deploy/.env && chmod 600 deploy/.env
   openssl rand -hex 32     # one new value for each secret
   ```
   Set `PUBLIC_HOST`, the secrets, `BACKUP_DIR` and `PLATFORM_ALLOWED_IPS`. Leave `APP_KEY` empty on a new server.
2. Certificate: put real files (not links) in `TLS_CERT_DIR`. Nginx runs as user 101:
   ```bash
   sudo chgrp 101 deploy/certs/privkey.pem && sudo chmod 640 deploy/certs/privkey.pem
   ```
   After each renewal, copy the files again and run `rms exec web nginx -s reload`.
3. Backup folder:
   ```bash
   sudo mkdir -p /srv/rms/backups && sudo chown 33:33 /srv/rms/backups && sudo chmod 700 /srv/rms/backups
   ```
4. `bash deploy/scripts/install.sh`

   If it stops before the services start, fix the cause and run it again. If only the last part (the smoke test) fails, fix the cause, run `rms up -d --no-build --wait`, then `bash deploy/scripts/smoke.sh`.

### After the install

- **Keys.** Copy `APP_KEY` to two offline places, apart from the backups. Without it every tenant database password must be reset by hand.
- **Backup key pair.** Run `rms:backup:keygen --private-out=<path>` on another computer. Put only the public key in `RMS_BACKUP_PUBLIC_KEY`. Keep two offline copies of the private key.
- **Second location.** Mount storage from another machine, make it writable by uid 33, and set `BACKUP_COPY_DIR`. If that mount is missing after a reboot, Docker writes to the empty folder underneath, so mount it before Docker starts.
- **Apply changes in `.env`:** `rms up -d --no-build --wait`. A new `REVERB_APP_KEY` also needs a new build and version.
- **Accounts** (each asks for a password):
  ```bash
  rms exec api php artisan rms:platform:user you@example.com
  rms exec api php artisan rms:tenant:create "Cafe Name" --slug=cafe
  rms exec api php artisan rms:tenant:owner cafe owner@example.com
  ```
- **First backup:**
  ```bash
  rms exec scheduler php artisan rms:backup:run
  rms exec scheduler php artisan rms:backup:status
  ```

## Upgrade

Check out the new release, then:

```bash
bash deploy/scripts/upgrade.sh 1.1.0
```

It builds the images, checks backup status, backs up every database, turns on maintenance mode, stops the scheduler and worker, migrates control and then every tenant, starts the new version, tests it and ends maintenance. It stops at the first failure and prints the way back.

- Sales made between the backup and maintenance mode are not in that backup. Upgrade outside opening hours.
- `--ignore-backup-status` skips only the status check. The backup itself must always succeed.
- A change to the PostgreSQL image needs a short database restart. A new **major** version (18) cannot use the old data volume and needs its own plan.

## Rollback

```bash
bash deploy/scripts/rollback.sh            # the previous version
bash deploy/scripts/rollback.sh 1.0.0      # a chosen version
```

Only the images change. The database keeps the new schema, which the old code can use because migrations only add things within a release. **Never run `migrate:rollback` in production.**

- Image missing: check out that version, run `RMS_VERSION=1.0.0 docker compose --project-directory deploy -f deploy/compose.yml build`, then roll back.
- The old code does not work on the new schema: restore from the `pre_upgrade` backup. Everything entered after that backup is lost.
- Still in maintenance after fixing a problem by hand: `rms run --rm --no-deps migrate php artisan up`. Do not run `cache:clear` during maintenance: it ends it.

## Restore

The full procedure is in `docs/backup-restore.md`. In Docker, run the commands in the scheduler image and mount the private key only for that command:

```bash
rms run --rm --no-deps -v /media/key:/keys:ro scheduler \
  php artisan rms:backup:verify /backups/<file>.rmsb --private-key=/keys/<private key file>
rms run --rm --no-deps -v /media/key:/keys:ro scheduler \
  php artisan rms:restore:tenant <slug> /backups/<file>.rmsb --private-key=/keys/<private key file>
```

- The key file must be readable by uid 33. Remove the key from the server afterwards.
- **New server:** use the **original** `APP_KEY` in `.env` before `install.sh`. Restore control into a new, empty database, set `DB_DATABASE` to its name, apply it, then run `rms:restore:tenants --from=/backups --db-host=postgres --db-port=5432 --private-key=...`.

## Daily checks

```bash
rms ps                                                   # all services "healthy"
rms exec scheduler php artisan rms:backup:status         # exit code 1 = late, failed or not copied
rms logs --since 1h api scheduler
bash deploy/scripts/smoke.sh                             # changes no business data
```

## Good to know

- **Client addresses.** Nginx hands the real client address to PHP and overwrites any `X-Forwarded-*` the client sends, so `TRUSTED_PROXIES` stays empty. With another proxy or CDN in front, Nginx must first be taught its addresses (`set_real_ip_from`); otherwise all users share one login limit and the platform allowlist sees only the proxy.
- **Platform allowlist.** Docker can show its own gateway address for requests made from the server itself, or over IPv6. Never put a Docker address on the list.
- **Other domains.** Only `PUBLIC_HOST` is served. A tenant's own domain needs its own certificate and Nginx server block.
- **Data.** `docker compose down -v` does not delete the database volume `rms_pgdata`. `docker volume rm rms_pgdata` does.
- **Secrets** are visible to anyone who may use Docker on this server. Give that access only to operators.
- **Plain HTTP** only redirects. For a local test use a self-signed certificate and `SMOKE_CACERT`.
- Images are pinned by version and digest. Debian packages inside the API image are not; each build takes the current security updates.
