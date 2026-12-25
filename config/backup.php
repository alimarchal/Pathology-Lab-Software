<?php

/*
| Backup, restore and upgrade settings (see docs/guides/backup-restore.md and docs/upgrade.md). Nothing here is a secret except the passphrase,
| which belongs in .env (BACKUP_PASSPHRASE) and nowhere else.
|
| THE APP_KEY RISK: patient data is encrypted with APP_KEY. A database restored without the APP_KEY that wrote it is unreadable. Every backup
| therefore carries the .env and APP_KEY, which is why the archive MUST stay passphrase-encrypted.
*/

return [
    // Run lab:backup every night through the Laravel scheduler (routes/console.php). Off until you have set a passphrase and checked the disk.
    'enabled' => (bool) env('BACKUP_ENABLED', false),
    'time' => env('BACKUP_TIME', '01:45'),
    'verify_weekly' => (bool) env('BACKUP_VERIFY_WEEKLY', true),

    // AES-256-GCM key is derived from this passphrase (PBKDF2-HMAC-SHA256, random salt per archive). Lose it and the archives are unreadable.
    'passphrase' => env('BACKUP_PASSPHRASE'),
    'pbkdf2_iterations' => (int) env('BACKUP_PBKDF2_ITERATIONS', 600000),

    // A disk name from config/filesystems.php: `backups` (local, or S3 with LAB_BACKUP_DISK_DRIVER=s3).
    'disk' => env('BACKUP_DISK', 'backups'),
    'prefix' => 'pathlab',

    // Disks whose files are packed into the archive (PHI files are already encrypted by the app with APP_KEY).
    'file_disks' => ['phi', 'private'],

    // Retention: newest archive per day / ISO week / month. The newest successful archive is never removed.
    'keep' => [
        'daily' => (int) env('BACKUP_KEEP_DAILY', 7),
        'weekly' => (int) env('BACKUP_KEEP_WEEKLY', 4),
        'monthly' => (int) env('BACKUP_KEEP_MONTHLY', 6),
    ],

    // lab:upgrade refuses to start unless a backup that passed lab:backup:verify is at most this old (hours).
    'verified_max_age_hours' => (int) env('BACKUP_VERIFIED_MAX_AGE_HOURS', 48),

    // pg_dump / pg_restore: leave empty to use the binaries that match the server's major version (/usr/lib/postgresql/<major>/bin) or PATH.
    'pg_bin_dir' => env('LAB_PG_BIN_DIR'),
    'pg_dump' => env('LAB_PG_DUMP'),
    'pg_restore' => env('LAB_PG_RESTORE'),
    // The same for MariaDB: the folder with mariadb-dump and mariadb (or mysqldump and mysql). Empty: PATH.
    'mariadb_bin_dir' => env('LAB_MARIADB_BIN_DIR'),
    'process_timeout' => (int) env('BACKUP_PROCESS_TIMEOUT', 7200),

    // Tables whose exact row counts are written to the manifest and compared after a restore (lab:backup:verify).
    'count_tables' => ['companies', 'users', 'patients', 'orders', 'order_items', 'invoices', 'payments', 'attachments', 'accounting_journal_entries', 'accounting_journal_entry_lines', 'audit_logs', 'settings'],

    // Signed download links of Settings > Backups live this long (minutes).
    'download_link_minutes' => (int) env('BACKUP_DOWNLOAD_LINK_MINUTES', 10),

    // Pre-flight of lab:upgrade.
    'min_free_disk_mb' => (int) env('UPGRADE_MIN_FREE_DISK_MB', 500),
];
