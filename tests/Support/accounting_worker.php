<?php

use App\Models\Accounting\JournalEntry;
use App\Services\Accounting\AccountRoles;
use App\Services\Accounting\JournalService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Console\Kernel;

/**
 * Child process for AccountingConcurrencyTest: posts balanced journal entries on its OWN connection and prints one JSON line
 * {"vouchers":[...],"failed":N}. argv: companyId branchId count startAtMicrotime
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $companyId, $branchId, $count, $startAt] = $argv;

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

$vouchers = [];
$failed = 0;
$errors = [];

app(CurrentTenant::class)->runAs($companyId, $branchId, function () use ($companyId, $branchId, $count, &$vouchers, &$failed, &$errors) {
    $roles = app(AccountRoles::class);
    $cash = $roles->accountId($companyId, 'cash', $branchId);
    $capital = $roles->accountId($companyId, 'capital');
    $svc = app(JournalService::class);

    for ($i = 0; $i < (int) $count; $i++) {
        try {
            /** @var JournalEntry $e */
            $e = $svc->record(['branch_id' => $branchId, 'entry_date' => now()->toDateString(), 'description' => 'race', 'voucher_type' => 'JV'], [
                ['account_id' => $cash, 'debit' => 10, 'credit' => 0], ['account_id' => $capital, 'debit' => 0, 'credit' => 10],
            ]);
            $vouchers[] = $e->voucher_number;
        } catch (Throwable $t) {
            $failed++;
            $errors[] = $t->getMessage();
        }
    }
});

echo json_encode(['vouchers' => $vouchers, 'failed' => $failed, 'errors' => array_slice($errors, 0, 3)]), "\n";
