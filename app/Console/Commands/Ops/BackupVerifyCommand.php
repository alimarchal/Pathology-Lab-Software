<?php

namespace App\Console\Commands\Ops;

use App\Services\Ops\BackupVerifier;
use Illuminate\Console\Command;

class BackupVerifyCommand extends Command
{
    protected $signature = 'lab:backup:verify {archive? : Archive path (default: the newest successful backup)}';

    protected $description = 'Restore the newest (or a given) backup into a scratch database, compare row counts, run lab:db:health, drop the scratch database';

    public function handle(BackupVerifier $verifier): int
    {
        try {
            $r = $verifier->verify(null, $this->argument('archive'));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($r['health'] as $h) {
            if (($h['status'] ?? '') === 'ACTION') {
                $this->warn("health: {$h['check']}: {$h['detail']}");
            }
        }

        if (! $r['ok']) {
            $this->error('Backup NOT verified: '.implode('; ', $r['mismatches']));

            return self::FAILURE;
        }

        $this->info("Backup verified in {$r['seconds']} s: restored into a scratch database, row counts match the manifest, lab:db:health ran (exit ".($r['health_exit'] ?? 'n/a').').');

        return self::SUCCESS;
    }
}
