<?php

namespace App\Services\Ops;

use App\Models\Ops\Backup;
use Illuminate\Support\Facades\Storage;

/**
 * Keep the newest archive of each of the last N days, ISO weeks and months (config backup.keep); everything else is deleted from the disk and
 * marked `pruned`. The newest successful archive is never removed, and a failed run only leaves a row (it has no file).
 */
class BackupRetention
{
    /**
     * @param  bool  $dryRun  list what would go without deleting
     * @return list<string> ids of the pruned (or, in a dry run, prunable) backups
     */
    public function prune(bool $dryRun = false): array
    {
        $keep = (array) config('backup.keep');
        $rows = Backup::query()->usable()->orderByDesc('finished_at')->get();
        $keepIds = [];
        $seen = ['daily' => [], 'weekly' => [], 'monthly' => []];
        $keyOf = ['daily' => fn ($d) => $d->format('Y-m-d'), 'weekly' => fn ($d) => $d->format('o-W'), 'monthly' => fn ($d) => $d->format('Y-m')];

        foreach ($rows as $i => $row) {
            if ($i === 0) {
                $keepIds[$row->id] = true; // the newest good archive is sacred
            }
            $when = $row->finished_at->copy()->utc();
            foreach (['daily', 'weekly', 'monthly'] as $bucket) {
                $k = $keyOf[$bucket]($when);
                if (isset($seen[$bucket][$k])) {
                    continue;
                }
                if (count($seen[$bucket]) < max(0, (int) ($keep[$bucket] ?? 0))) {
                    $seen[$bucket][$k] = true;
                    $keepIds[$row->id] = true;
                }
            }
        }

        $pruned = [];
        foreach ($rows as $row) {
            if (isset($keepIds[$row->id])) {
                continue;
            }
            $pruned[] = $row->id;
            if ($dryRun) {
                continue;
            }
            $disk = Storage::disk($row->disk);
            foreach (array_filter([$row->path, $row->manifest_path]) as $p) {
                $disk->delete($p);
            }
            $row->forceFill(['status' => 'pruned', 'path' => null, 'manifest_path' => null])->save();
        }

        return $pruned;
    }
}
