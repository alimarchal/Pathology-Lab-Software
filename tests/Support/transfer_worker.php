<?php

use App\Models\User;
use App\Services\Lab\SampleTransferService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Console\Kernel;
use Spatie\Permission\PermissionRegistrar;

/**
 * Child process for SampleTransferRaceTest: receives the given tubes at the destination branch on its own database connection and prints one
 * JSON line {"received":[...],"failed":[{barcode,reason}],"crash":null}.
 *
 * argv: companyId branchId userId barcodesCsv startAtMicrotime
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $companyId, $branchId, $userId, $barcodes, $startAt] = $argv;

$tenant = app(CurrentTenant::class);
$user = $tenant->withoutTenancy(fn () => User::query()->findOrFail($userId));
app(PermissionRegistrar::class)->setPermissionsTeamId($companyId);

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

try {
    $out = $tenant->runAs($companyId, $branchId, fn () => app(SampleTransferService::class)->receive($user, explode(',', $barcodes)));
    $out['crash'] = null;
} catch (Throwable $e) {
    $out = ['received' => [], 'failed' => [], 'crash' => get_class($e).': '.mb_substr($e->getMessage(), 0, 300)];
}

echo json_encode($out), "\n";
