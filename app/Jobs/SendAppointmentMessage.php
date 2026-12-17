<?php

namespace App\Jobs;

use App\Models\Appointment\Appointment;
use App\Services\Appointments\AppointmentNotifier;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends one appointment message (confirmation / reschedule / cancel) after the booking transaction committed. */
class SendAppointmentMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $companyId, public string $branchId, public string $appointmentId, public string $kind)
    {
        $this->afterCommit();
    }

    public function handle(CurrentTenant $tenant, AppointmentNotifier $notifier): void
    {
        $tenant->runAs($this->companyId, $this->branchId, function () use ($notifier) {
            $a = Appointment::query()->with('patient')->find($this->appointmentId);
            if ($a !== null) {
                $notifier->send($a, $this->kind);
            }
        });
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }
}
