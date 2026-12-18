<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Ops\BackupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** "Run backup now" from Settings > Backups: the same service as lab:backup, off the request (a backup can take minutes). */
class RunBackup implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 7200;

    public int $tries = 1;

    public function __construct(public ?string $userId = null) {}

    public function handle(BackupService $backups): void
    {
        $by = $this->userId === null ? null : User::withoutGlobalScopes()->find($this->userId);
        $backups->run('ui', $by);
    }
}
