<?php

namespace App\Support\Install;

use App\Services\Reports\ReportStorage;

/** Removes a replaced logo file (a missing file is fine). */
final class ReportStorageCleaner
{
    public function forget(?string $disk, ?string $path): void
    {
        if ($path !== null && $path !== '') {
            app(ReportStorage::class)->deleteAsset($disk, $path);
        }
    }
}
