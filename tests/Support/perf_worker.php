<?php

use App\Exceptions\LabRuleViolation;
use App\Models\Accounting\AccountingPeriod;
use App\Models\Billing\Invoice;
use App\Models\Inventory\StockBatch;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\Accounting\PeriodService;
use App\Services\Admin\StockService;
use App\Services\DailyStatsRefresher;
use App\Services\Lab\OrderService;
use App\Services\Lab\PaymentService;
use App\Services\Results\ResultEntryService;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Child process for ConcurrencyScenariosTest: boots the app on its OWN database connection, waits for the start barrier, runs one scenario and
 * prints exactly one JSON line {"ok":..., "errors":[...], "ms":[...]}.
 *
 * argv: scenario companyId branchId userId startAtMicrotime arg1 [arg2 ...]
 *   pay      arg1 = invoice id, arg2 = amount in cents          -> PaymentService::record (bank transfer)
 *   approve  arg1 = order id                                    -> ResultEntryService::approve
 *   stock    arg1 = batchA, arg2 = batchB, arg3 = rounds        -> StockService::move on two batches, in the order given (callers pass opposite orders)
 *   stats    arg1 = days                                        -> DailyStatsRefresher::refresh for the company
 *   bill     arg1 = patient id, arg2 = test id, arg3 = rounds   -> OrderService::create with a card payment (invoice and receipt in one transaction)
 *   collect  arg1.. = invoice ids                               -> PaymentService::record of 100 on each invoice (card)
 *   issue    arg1 = batch id, arg2 = rounds                     -> StockService::move, one batch per transaction
 *   close    arg1 = accounting period id                        -> PeriodService::close
 *   hold     arg1 = seconds                                     -> BEGIN; touch nothing; sleep (a long transaction other workers must not be blocked by)
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $scenario, $companyId, $branchId, $userId, $startAt] = $argv;
$args = array_slice($argv, 6);

$tenant = app(CurrentTenant::class);
// roles/permissions are per company (spatie teams); the HTTP middleware sets the team per request, a worker must do the same
app(PermissionRegistrar::class)->setPermissionsTeamId($companyId);
$user = $tenant->withoutTenancy(fn () => User::query()->findOrFail($userId));

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

$out = ['ok' => 0, 'errors' => [], 'ms' => []];
$run = function (callable $fn) use (&$out): void {
    $t = hrtime(true);
    try {
        $fn();
        $out['ok']++;
    } catch (LabRuleViolation $e) {
        $out['errors'][] = 'rule:'.$e->reason;
    } catch (Throwable $e) {
        $out['errors'][] = get_class($e).': '.mb_substr($e->getMessage(), 0, 160);
    }
    $out['ms'][] = round((hrtime(true) - $t) / 1e6, 1);
};

switch ($scenario) {
    case 'pay':
        $run(fn () => $tenant->runAs($companyId, $branchId, function () use ($args, $user) {
            $invoice = Invoice::query()->findOrFail($args[0]);
            app(PaymentService::class)->record($invoice, 'bank_transfer', (int) $args[1], $user, 'double-submit');
        }));
        break;

    case 'approve':
        $run(fn () => $tenant->runAs($companyId, $branchId, fn () => app(ResultEntryService::class)->approve(Order::query()->findOrFail($args[0]), $user)));
        break;

    case 'stock':
        [$first, $second, $rounds] = [$args[0], $args[1], (int) $args[2]];
        for ($i = 0; $i < $rounds; $i++) {
            $run(fn () => $tenant->runAs($companyId, $branchId, function () use ($first, $second, $user) {
                // one business operation touching two batches: the caller lists the batches in opposite orders in the two workers; moveMany() locks them by id
                DB::transaction(function () use ($first, $second, $user) {
                    app(StockService::class)->moveMany([
                        ['batch' => StockBatch::allBranches()->findOrFail($first), 'type' => 'issue', 'quantity' => 1],
                        ['batch' => StockBatch::allBranches()->findOrFail($second), 'type' => 'issue', 'quantity' => 1],
                    ], $user);
                });
            }));
        }
        break;

    case 'stats':
        $run(function () use ($companyId, $args) {
            $today = CarbonImmutable::now('Asia/Karachi')->startOfDay();
            app(DailyStatsRefresher::class)->refresh($companyId, $today->subDays((int) $args[0]), $today);
        });
        break;

    case 'bill':
        for ($i = 0; $i < (int) $args[2]; $i++) {
            $run(fn () => $tenant->runAs($companyId, $branchId, fn () => app(OrderService::class)->create([
                'patient_id' => $args[0], 'items' => [['type' => 'test', 'id' => $args[1]]], 'payments' => [['method' => 'card', 'amount' => 100]],
            ], $user)));
        }
        break;

    case 'collect':
        foreach ($args as $invoiceId) {
            $run(fn () => $tenant->runAs($companyId, $branchId, fn () => app(PaymentService::class)->record(Invoice::query()->findOrFail($invoiceId), 'card', 10000, $user)));
        }
        break;

    case 'issue':
        for ($i = 0; $i < (int) $args[1]; $i++) {
            $run(fn () => $tenant->runAs($companyId, $branchId, fn () => app(StockService::class)->move(StockBatch::allBranches()->findOrFail($args[0]), 'issue', 1, $user)));
        }
        break;

    case 'close':
        $run(fn () => $tenant->runAs($companyId, null, fn () => app(PeriodService::class)->close(AccountingPeriod::query()->findOrFail($args[0]), $user)));
        break;

    case 'hold':
        $run(function () use ($args) {
            DB::beginTransaction();
            DB::select('select id from permissions limit 1'); // MariaDB opens the transaction with its first read
            sleep((int) $args[0]);
            DB::rollBack();
        });
        break;
}

echo json_encode($out), "\n";
