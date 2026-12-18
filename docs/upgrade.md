# Upgrading an installation

`config('lab.version')` comes from the `VERSION` file in the application folder. After deploying new code, run **one command**:

```
php artisan lab:upgrade --check     # dry run: pre-flight and plan, changes nothing
php artisan lab:upgrade             # the real thing
```

## What `lab:upgrade` does

1. **Pre-flight** (printed as a table): free disk space (`UPGRADE_MIN_FREE_DISK_MB`, default 500), PostgreSQL version, number of pending migrations,
   whether config is cached, and whether a recent **restore-verified backup** exists.
   A blocking item stops the upgrade before anything is changed.
2. Refuses to start unless a backup that passed `lab:backup:verify` is at most `BACKUP_VERIFIED_MAX_AGE_HOURS` (default 48) old.
   Override with `--skip-backup-check` (you accept the risk). See [guides/backup-restore.md](guides/backup-restore.md).
3. Maintenance mode on (only if the app was not already down).
4. `migrate --force`.
5. The idempotent data upgraders: `lab:upgrade-roles` (adds new stock permissions to untouched default roles only), accounting provisioning backfill
   (companies that keep books), and with `--catalog` also `lab:seed-catalog all --refresh`.
6. Clears and, if they were cached, rebuilds config, route, view and event caches; `queue:restart`.
7. `lab:db:health`. Findings are shown but do not undo the upgrade.
8. Maintenance mode off, then the new version is recorded in the `system_state` table (key `version`) and in `storage/app/installed.json`.

**If a step fails, the application stays in maintenance mode on purpose**: the schema may be half upgraded. Fix the cause and run `lab:upgrade` again
(every step can be repeated), or restore the verified backup with `lab:restore`.

Also restart the queue worker and analyzer listener under your process supervisor after each deploy.

## Migration naming rule (for developers)

Laravel runs only the migrations an installation has not run yet, in **file-name order**. A new migration that sorts *before* one that already shipped
would run on a fresh install in a different order than on an upgraded one, and could refer to columns that do not exist yet.

* Migration files are dated by creation time: `YYYY_MM_DD_HHMMSS_name.php`.
* A **new migration must sort after the newest one in `docs/migration-baseline.txt`**, which lists every migration of the last release.
* Never rename, reorder or edit a migration that has shipped; add a new one.
* When you cut a release run `bin/update-migration-baseline.sh` (`bin/make-release.sh` does it) and commit the result.
* `tests/Feature/Ops/MigrationOrderTest.php` fails when file names are duplicated or malformed, when the baseline is unsorted, when a baselined file is missing,
  or when a new migration sorts at or before the newest baseline entry.

## Release flow

1. Update `VERSION` and `CHANGELOG.md`.
2. `bin/update-migration-baseline.sh`, run the suite, `bin/make-release.sh` (see [deploy.md](deploy.md) for the archive contents).
3. On the client: take a backup, `lab:backup:verify`, unpack the new release over the old folder (keep `.env` and `storage/`), `php artisan lab:upgrade`.
