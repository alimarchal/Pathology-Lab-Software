<?php

namespace App\Console\Commands\Ops;

use App\Services\Ops\BackupService;
use Illuminate\Console\Command;

class BackupCommand extends Command
{
    protected $signature = 'lab:backup
        {--no-encrypt : Write an UNENCRYPTED archive (it contains .env, APP_KEY and all patient data: only for a disk you fully control)}
        {--db-only : Skip the PHI/private files}
        {--source=cli : cli | schedule | upgrade (recorded in the backups table)}';

    protected $description = 'Back up the database (pg_dump), the PHI/private files, .env and APP_KEY into one passphrase-encrypted archive on the backup disk';

    public function handle(BackupService $backups): int
    {
        $encrypt = ! $this->option('no-encrypt');
        $source = in_array($this->option('source'), ['cli', 'schedule', 'upgrade'], true) ? $this->option('source') : 'cli';

        if (! $encrypt) {
            $this->newLine();
            $this->error('WARNING: --no-encrypt. The archive will contain your .env, the APP_KEY and every patient record in clear text.');
            $this->error('Anyone who can read the backup disk can read all of it. Never send it to S3 or a shared drive unencrypted.');
            $this->newLine();
        }

        $backup = $backups->run($source, null, $encrypt, null, ! $this->option('db-only'));

        if ($backup->status !== 'succeeded') {
            $this->error('Backup FAILED: '.$backup->error);

            return self::FAILURE;
        }

        $this->info("Backup written to disk [{$backup->disk}]: {$backup->path}");
        $this->line('  size '.number_format($backup->size_bytes / 1048576, 2).' MB, sha256 '.$backup->sha256.($encrypt ? ', AES-256-GCM' : ', NOT ENCRYPTED'));
        $this->warn('Keep a copy OFF this server, and keep BACKUP_PASSPHRASE and the APP_KEY somewhere safe: without the APP_KEY a restored database cannot be decrypted.');

        return self::SUCCESS;
    }
}
