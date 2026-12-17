<?php

namespace App\Console\Commands;

use App\Models\Platform\Attachment;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Move stored files between disks after switching FILESYSTEM_DISK (e.g. local -> s3). Bytes are copied AS STORED (encrypted files stay
 * encrypted with the same app key), verified by size, the row is pointed at the new disk and the source is deleted only with --delete-source.
 * Scope: the `attachments` table (imaging, result files, signatures, patient documents, QC files). Re-runnable: rows already on {to} are skipped.
 */
class StorageMigrateCommand extends Command
{
    protected $signature = 'lab:storage:migrate {from : source disk name (e.g. phi)} {to : target disk name (e.g. s3-phi)} {--company= : only this company id} {--dry-run : list what would move} {--delete-source : remove each source file after a verified copy} {--chunk=100}';

    protected $description = 'Copy attachment files from one filesystem disk to another and repoint their rows';

    public function handle(CurrentTenant $tenant): int
    {
        [$from, $to] = [(string) $this->argument('from'), (string) $this->argument('to')];

        foreach ([$from, $to] as $disk) {
            if (config("filesystems.disks.{$disk}") === null) {
                $this->error("Disk [{$disk}] is not defined in config/filesystems.php.");

                return self::FAILURE;
            }
        }

        if ($from === $to) {
            $this->error('Source and target disk are the same.');

            return self::FAILURE;
        }

        $moved = $skipped = $failed = 0;
        $dry = (bool) $this->option('dry-run');

        $tenant->withoutTenancy(function () use ($from, $to, $dry, &$moved, &$skipped, &$failed): void {
            Attachment::query()->withTrashed()->where('disk', $from)->where('status', 'ready')
                ->when($this->option('company'), fn ($q, $c) => $q->where('company_id', $c))
                ->chunkById((int) $this->option('chunk'), function ($rows) use ($from, $to, $dry, &$moved, &$skipped, &$failed): void {
                    foreach ($rows as $a) {
                        $paths = array_values(array_filter([$a->path, $a->thumbnail_path]));

                        if ($dry) {
                            $this->line("would move {$a->id}: ".implode(', ', $paths));
                            $moved++;

                            continue;
                        }

                        try {
                            foreach ($paths as $path) {
                                if (! Storage::disk($from)->exists($path)) {
                                    if ($path === $a->path) {
                                        throw new \RuntimeException("source file missing: {$path}");
                                    }

                                    continue;
                                }

                                $in = Storage::disk($from)->readStream($path);
                                Storage::disk($to)->writeStream($path, $in, ['visibility' => 'private']);
                                is_resource($in) && fclose($in);

                                if (Storage::disk($to)->size($path) !== Storage::disk($from)->size($path)) {
                                    throw new \RuntimeException("size mismatch after copy: {$path}");
                                }
                            }

                            $a->forceFill(['disk' => $to])->saveQuietly();

                            if ($this->option('delete-source')) {
                                Storage::disk($from)->delete($paths);
                            }

                            $moved++;
                        } catch (\Throwable $e) {
                            $failed++;
                            $this->error("{$a->id}: ".$e->getMessage());
                        }
                    }
                });
        });

        $this->info(($dry ? '[dry run] ' : '')."moved {$moved}, failed {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
