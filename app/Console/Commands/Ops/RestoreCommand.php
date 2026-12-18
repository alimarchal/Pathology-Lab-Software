<?php

namespace App\Console\Commands\Ops;

use App\Services\Ops\PgTools;
use App\Services\Ops\RestoreService;
use Illuminate\Console\Command;

class RestoreCommand extends Command
{
    protected $signature = 'lab:restore
        {archive : Path of an archive file, or a path on the backup disk (see Settings > Backups)}
        {--to-new-database= : Name of the NEW database to create (default: <live>_restore_<timestamp>)}
        {--files-to= : Folder for the restored files and env (default: storage/app/restored-<timestamp>)}
        {--passphrase-env=BACKUP_PASSPHRASE : Name of the environment variable that holds the passphrase}
        {--force-overwrite : Replace the LIVE database and files (asks you to type the database name)}
        {--confirm= : The live database name, for non-interactive --force-overwrite}';

    protected $description = 'Restore a backup archive into a NEW database (never the live one unless --force-overwrite and typed confirmation)';

    public function handle(RestoreService $restore): int
    {
        $overwrite = (bool) $this->option('force-overwrite');
        $live = PgTools::forDefault()->database();

        if ($overwrite) {
            if ($this->option('to-new-database')) {
                $this->error('--force-overwrite and --to-new-database exclude each other.');

                return self::FAILURE;
            }
            $this->error("DANGER: this REPLACES the live database [{$live}] and the PHI/private files with the contents of the archive.");
            $this->line('Put the app in maintenance mode first (php artisan down) and take a fresh backup.');
            $typed = $this->option('confirm') ?? ($this->input->isInteractive() ? $this->ask("Type the live database name ({$live}) to continue") : null);
            if ($typed !== $live) {
                $this->error('Confirmation did not match. Nothing was changed.');

                return self::FAILURE;
            }
        }

        $pass = getenv((string) $this->option('passphrase-env')) ?: (string) config('backup.passphrase');

        try {
            $r = $restore->restore((string) $this->argument('archive'), $this->option('to-new-database') ?: null, $overwrite, $pass !== '' ? $pass : null, $this->option('files-to') ?: null);
        } catch (\Throwable $e) {
            $this->error('Restore failed: '.PgTools::clean($e->getMessage()));

            return self::FAILURE;
        }

        foreach ($r['warnings'] as $w) {
            $this->warn($w);
        }
        $this->info("Restored into database [{$r['database']}]".($r['files_dir'] ? "; files in {$r['files_dir']}" : '').'.');
        $this->table(['Table', 'Backup', 'Restored'], collect($r['expected_counts'])->map(fn ($n, $t) => [$t, $n, $r['actual_counts'][$t] ?? 'missing'])->values()->all());

        if ($r['mismatches'] !== []) {
            $this->error('Row counts differ from the manifest: '.implode('; ', $r['mismatches']));

            return self::FAILURE;
        }
        if (! $r['key_matches']) {
            $this->newLine();
            $this->error('APP_KEY MISMATCH: this archive was written with a different APP_KEY than the one in this server\'s .env.');
            $this->error('Patient names, phones, CNIC numbers and e-mails are encrypted and will NOT be readable until you use the APP_KEY from the archive'.($r['env_dir'] ? " ({$r['env_dir']}/APP_KEY.txt)." : '.'));
        }

        $this->newLine();
        $this->line('<options=bold>Remaining manual steps</>');
        $n = 1;
        if (! $overwrite) {
            $this->line($n++.". Point the app at the restored database: set DB_DATABASE={$r['database']} in .env (or switch the new server to it).");
        }
        if ($r['env_dir']) {
            $this->line($n++.". Compare {$r['env_dir']}/.env with the live .env; the APP_KEY (and ACCOUNTING_LEDGER_HMAC_KEY, LAB_BLIND_INDEX_KEY) MUST be the ones from the archive.");
        }
        if ($r['files_dir'] && ! $overwrite) {
            $this->line($n++.". Copy the restored files from {$r['files_dir']} to the phi / private disks (storage/app/phi, storage/app/private-files or your S3 bucket).");
        }
        $this->line($n++.'. php artisan config:clear && php artisan storage:link && php artisan queue:restart');
        $this->line($n++.'. php artisan lab:db:health, then open the app and check a recent patient and report.');
        $this->line($n.'. php artisan up (if you used maintenance mode).');

        return self::SUCCESS;
    }
}
