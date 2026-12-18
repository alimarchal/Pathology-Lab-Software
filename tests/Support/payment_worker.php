<?php

use App\Exceptions\LabRuleViolation;
use App\Models\Billing\ApprovalRequest;
use App\Models\Billing\Invoice;
use App\Models\User;
use App\Services\Lab\ApprovalRequestService;
use App\Services\Lab\PaymentService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Child process for PaymentConcurrencyTest: takes a payment on an invoice, or approves an approval request, on its own database connection
 * and prints one JSON line {"ok":[...],"refused":[...],"errors":[...]} (ok = receipt / request ids, refused = LabRuleViolation reason codes).
 *
 * argv: pay <companyId> <branchId> <userId> <invoiceId> <method> <amount> <startAtMicrotime>
 *       approve <companyId> <branchId> <userId> <approvalId> <startAtMicrotime>
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1];
$tenant = app(CurrentTenant::class);
[$companyId, $branchId, $userId] = [$argv[2], $argv[3], $argv[4]];
$user = $tenant->withoutTenancy(fn () => User::query()->findOrFail($userId));
$startAt = (float) end($argv);
app(PermissionRegistrar::class)->setPermissionsTeamId($companyId); // roles are per company (what the HTTP middleware does)

while (microtime(true) < $startAt) {
    usleep(200);
}

$out = ['ok' => [], 'refused' => [], 'errors' => []];

try {
    $tenant->runAs($companyId, $branchId, function () use ($mode, $argv, $user, &$out) {
        if ($mode === 'pay') {
            $invoice = Invoice::query()->findOrFail($argv[5]);
            $p = app(PaymentService::class)->record($invoice, $argv[6], Money::cents($argv[7]), $user);
            $out['ok'][] = $p->receipt_no;
        } else {
            $r = app(ApprovalRequestService::class)->approve(ApprovalRequest::query()->findOrFail($argv[5]), $user);
            $out['ok'][] = $r->id;
        }
    });
} catch (LabRuleViolation $e) {
    $out['refused'][] = $e->reason;
} catch (Throwable $e) {
    $out['errors'][] = get_class($e).': '.mb_substr($e->getMessage(), 0, 300);
}

DB::disconnect();
echo json_encode($out), "\n";
