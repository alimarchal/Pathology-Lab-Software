<?php

use App\Services\NumberSequenceService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

/**
 * Child process for ConcurrentNumberSequenceTest: boots the app on its OWN database connection and issues
 * document numbers in a loop, then prints one JSON line {"issued":[...],"rolled_back":N}.
 *
 * argv: companyId branchId type count holdMs rollbackEvery startAtMicrotime
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $companyId, $branchId, $type, $count, $holdMs, $rollbackEvery, $startAt] = $argv;

$service = app(NumberSequenceService::class);

// barrier: all workers start hammering at the same instant
while (microtime(true) < (float) $startAt) {
    usleep(200);
}

$issued = [];
$rolledBack = 0;

for ($i = 1; $i <= (int) $count; $i++) {
    try {
        $number = DB::transaction(function () use ($service, $type, $companyId, $branchId, $holdMs, $rollbackEvery, $i) {
            $n = $service->next($type, (int) $branchId, null, (int) $companyId);

            if ((int) $holdMs > 0) {
                usleep((int) $holdMs * 1000); // keep the row lock while "saving the document"
            }

            if ((int) $rollbackEvery > 0 && $i % (int) $rollbackEvery === 0) {
                throw new RuntimeException('simulated failure after number was drawn');
            }

            return $n;
        });
        $issued[] = $number;
    } catch (RuntimeException) {
        $rolledBack++;
    }
}

echo json_encode(['issued' => $issued, 'rolled_back' => $rolledBack]), "\n";
