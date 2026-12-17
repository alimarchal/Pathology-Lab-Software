<?php

use App\Exceptions\LabRuleViolation;
use App\Models\Appointment\Appointment;
use App\Models\User;
use App\Services\Appointments\AppointmentConversion;
use App\Services\Appointments\AppointmentService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Console\Kernel;

/**
 * Child process for AppointmentConcurrencyTest. Prints one JSON line {"ok":n,"refused":n,"orders":[...],"errors":[...]}.
 *
 *   book    companyId branchId userId startAt resourceId|- date slot patientId
 *   convert companyId branchId userId startAt appointmentId
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $mode, $companyId, $branchId, $userId, $startAt] = $argv;
$rest = array_slice($argv, 6);

$tenant = app(CurrentTenant::class);
$user = $tenant->withoutTenancy(fn () => User::query()->findOrFail($userId));

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

$out = ['ok' => 0, 'refused' => 0, 'orders' => [], 'errors' => []];

try {
    $tenant->runAs($companyId, $branchId, function () use ($mode, $rest, $user, &$out) {
        if ($mode === 'book') {
            [$resource, $date, $slot, $patient] = $rest;
            try {
                app(AppointmentService::class)->book(['patient_id' => $patient, 'type' => 'imaging', 'date' => $date, 'slot_start' => $slot, 'resource_id' => $resource === '-' ? null : $resource], $user, false);
                $out['ok']++;
            } catch (LabRuleViolation $e) {
                $e->reason === 'slot_full' ? $out['refused']++ : $out['errors'][] = $e->reason;
            }
        } else {
            $a = Appointment::query()->findOrFail($rest[0]);
            $r = app(AppointmentConversion::class)->convert($a, $user);
            $out['orders'][] = $r['order']->id;
            $r['created'] ? $out['ok']++ : $out['refused']++;
        }
    });
} catch (Throwable $e) {
    $out['errors'][] = get_class($e).': '.mb_substr($e->getMessage(), 0, 200);
}

echo json_encode($out), "\n";
