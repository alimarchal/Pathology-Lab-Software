# Backup and restore

> ## READ THIS FIRST: the APP_KEY risk
> Patient names, phones, CNICs, e-mails, addresses and portal passwords are **encrypted with `APP_KEY`** (and searched through blind indexes derived from it).
> **A database restored without the `APP_KEY` that wrote it is unreadable.** There is no recovery. That is why every backup archive contains your `.env` and the `APP_KEY`,
> and why the archive is **always encrypted with a passphrase**.
>
> * Keep `BACKUP_PASSPHRASE` and a copy of `APP_KEY` in a password manager **off the server**. If you lose the passphrase, every archive is unreadable. If you lose the APP_KEY and the archives, the data is gone.
> * Never change `APP_KEY` on a live system. If you set `LAB_BLIND_INDEX_KEY` or `ACCOUNTING_LEDGER_HMAC_KEY`, keep those too (they are inside the archived `.env`).
> * An archive made with `--no-encrypt` contains the APP_KEY **in clear text** next to all patient data. Use it only on a disk you fully control.

## What a backup contains

One archive per run, written to the backup disk (`BACKUP_DISK`, default `backups`: local folder `storage/app/backups`, or an S3 bucket):

* the application database, `pg_dump` custom format, taken from one consistent snapshot (`PGPASSWORD` is passed in the child process environment, never on the command line);
* the files on the `phi` and `private` disks (reports, attachments, legacy reports; PHI files are already encrypted by the app);
* `.env` and `APP_KEY.txt`;
* a `manifest.json` with SHA-256 checksums of every part and exact row counts of the main tables;
* the whole zip is encrypted with AES-256-GCM in 1 MiB chunks; the key comes from your passphrase (PBKDF2-HMAC-SHA256, 600,000 iterations, random salt per archive).
  A sidecar `.manifest.json` next to the archive holds its SHA-256 for the download and restore checks.

## Set it up

In `.env`:

```
BACKUP_PASSPHRASE=<long random passphrase, written down off the server>
BACKUP_ENABLED=true            # turns on the nightly run through the Laravel scheduler (needs the cron line from deploy.md)
BACKUP_TIME=01:45
# S3 or any S3-compatible store instead of a local folder:
LAB_BACKUP_DISK_DRIVER=s3
LAB_BACKUP_BUCKET=my-lab-backups     # credentials are the AWS_* keys of storage-s3.md
```

Also copy backups **off the box** (a local folder on the same disk is not a backup against disk failure).
Retention keeps the newest archive per day, ISO week and month: `BACKUP_KEEP_DAILY=7`, `BACKUP_KEEP_WEEKLY=4`, `BACKUP_KEEP_MONTHLY=6`. The newest successful archive is never deleted.

## Commands

| Command | What it does |
|---|---|
| `php artisan lab:backup` | Make a backup now. Refuses to run without `BACKUP_PASSPHRASE` unless you pass `--no-encrypt` (prints a loud warning). `--db-only` skips the files. |
| `php artisan lab:backup:verify [archive]` | Restores the newest (or given) archive into a **scratch database**, compares the row counts with the manifest, runs `lab:db:health`, drops the scratch database. Scheduled weekly when backups are enabled. |
| `php artisan lab:restore <archive> --to-new-database=name` | Restores into a **new** database (it must not exist). Verifies the checksum, decrypts, restores the files into a folder, and prints the remaining manual steps. |
| `php artisan lab:restore <archive> --force-overwrite` | Replaces the **live** database and files. You must type the live database name to confirm (or pass `--confirm=<name>` in a script). Put the app in maintenance mode and take a fresh backup first. |

The passphrase for `lab:restore` comes from the environment variable named by `--passphrase-env` (default `BACKUP_PASSPHRASE`), so restoring on a new server works by exporting it for that one command.
`pg_dump` and `pg_restore` are chosen to match the **server's** major version (`/usr/lib/postgresql/<major>/bin`, then `PATH`); set `LAB_PG_BIN_DIR` if yours live elsewhere.
A failed backup is recorded, and every Owner gets a notification (bell and the usual channels).

## Settings > Backups

Visible to the **Owner** (permission `backups.manage`) of a **single-company** installation, and to the platform operator. On a host that serves several companies the screen is
hidden from company Owners, because a backup is a whole-database copy and would contain other companies' patients; run `lab:backup` as the operator there.
It shows the last runs (time, size, status, version, who or what started it), a "Run backup now" button (queued job) and a download link per archive.
Download links are signed, expire after `BACKUP_DOWNLOAD_LINK_MINUTES` (default 10), are tied to the user who asked, and every request is written to the audit log.
Run-now and download are audited too.

## Restore, step by step (new server or after a disaster)

1. Install the same application version on the new server (`docs/guides/installation.md`); do not run the web installer.
2. Copy the archive to the server and `export BACKUP_PASSPHRASE='...'`.
3. `php artisan lab:restore /path/pathlab-....zip.enc --to-new-database=pathlab_restored`
4. Follow the printed steps: put the restored `.env` (with the **original APP_KEY**) in place, point `DB_DATABASE` at the restored database, copy the restored files to the phi/private disks, `config:clear`, `storage:link`, `queue:restart`.
5. `php artisan lab:db:health`, open the app, open a recent patient and report.

## Drill it

An untested backup is a hope. `lab:backup:verify` is the monthly drill in one command; `lab:upgrade` refuses to start unless a verified backup exists (see [../upgrade.md](../upgrade.md)).

## What was and was not verified

Verified by the automated tests on PostgreSQL 19: the AES-GCM roundtrip and tamper detection; a real `pg_dump` then `pg_restore` into a scratch database with matching row counts;
retention; the failure notification; signed, audited download. **Not verified:** a real S3 bucket (tested with the local disk and `Storage::fake`), backup time and size on a large database, restoring on a different machine.
