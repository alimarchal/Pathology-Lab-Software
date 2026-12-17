<?php

use App\Models\User;
use App\Services\Lab\OrderService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Console\Kernel;

/**
 * Child process for OrderConcurrencyTest: creates real orders (order + invoice + sample numbers, tubes) on its own
 * database connection and prints one JSON line {"orders":[...],"invoices":[...],"barcodes":[...],"errors":[...]}.
 *
 * argv: companyId branchId userId patientId testIdsCsv count startAtMicrotime
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $companyId, $branchId, $userId, $patientId, $tests, $count, $startAt] = $argv;

$tenant = app(CurrentTenant::class);
$user = $tenant->withoutTenancy(fn () => User::query()->findOrFail($userId));

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

$out = ['orders' => [], 'invoices' => [], 'barcodes' => [], 'errors' => []];

for ($i = 0; $i < (int) $count; $i++) {
    try {
        $r = $tenant->runAs($companyId, $branchId, fn () => app(OrderService::class)->create([
            'patient_id' => $patientId, 'collect_now' => true,
            'items' => array_map(fn ($id) => ['type' => 'test', 'id' => $id], explode(',', $tests)),
        ], $user));
        $out['orders'][] = $r['order']['order_no'];
        $out['invoices'][] = $r['invoice']['invoice_no'];
        foreach ($r['samples'] as $s) {
            $out['barcodes'][] = $s['barcode'];
        }
    } catch (Throwable $e) {
        $out['errors'][] = get_class($e).': '.mb_substr($e->getMessage(), 0, 200);
    }
}

echo json_encode($out), "\n";
