<?php

use App\Services\Lab\SampleNumberer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

/**
 * Child process for SampleNumberingTest (concurrency): issues tube numbers in a loop on its own DB connection,
 * rolling every Nth one back, then prints one JSON line {"issued":[...],"rolled_back":N}.
 *
 * argv: companyId branchId count rollbackEvery startAtMicrotime
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $companyId, $branchId, $count, $rollbackEvery, $startAt] = $argv;
$numberer = app(SampleNumberer::class);

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

$issued = [];
$rolledBack = 0;

for ($i = 1; $i <= (int) $count; $i++) {
    try {
        $issued[] = DB::transaction(function () use ($numberer, $branchId, $companyId, $rollbackEvery, $i) {
            $n = $numberer->generate($branchId, null, null, $companyId);

            if ((int) $rollbackEvery > 0 && $i % (int) $rollbackEvery === 0) {
                throw new RuntimeException('simulated failure after the number was drawn');
            }

            return $n;
        });
    } catch (RuntimeException) {
        $rolledBack++;
    }
}

echo json_encode(['issued' => $issued, 'rolled_back' => $rolledBack]), "\n";
