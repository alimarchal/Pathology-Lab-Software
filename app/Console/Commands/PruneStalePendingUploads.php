<?php

namespace App\Console\Commands;

use App\Models\Platform\Attachment;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Direct uploads that were announced but never completed leave a pending row (and maybe an object): remove them after the grace period. */
class PruneStalePendingUploads extends Command
{
    protected $signature = 'lab:storage:prune-pending';

    protected $description = 'Delete never-completed direct-to-S3 upload reservations';

    public function handle(CurrentTenant $tenant): int
    {
        $count = 0;

        $tenant->withoutTenancy(function () use (&$count): void {
            Attachment::query()->withTrashed()->where('status', 'pending')->where('upload_expires_at', '<', now()->subHours((int) config('access.storage.pending_upload_grace_hours', 24)))
                ->chunkById(200, function ($rows) use (&$count): void {
                    foreach ($rows as $a) {
                        try {
                            Storage::disk($a->disk)->delete($a->path);
                        } catch (\Throwable) {
                            // object may never have been written
                        }

                        $a->forceDelete();
                        $count++;
                    }
                });
        });

        $this->info("Pruned {$count} stale upload reservation(s).");

        return self::SUCCESS;
    }
}
