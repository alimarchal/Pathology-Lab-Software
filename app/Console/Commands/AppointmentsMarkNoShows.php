<?php

namespace App\Console\Commands;

use App\Models\Appointment\Appointment;
use App\Services\Appointments\AppointmentService;
use App\Support\Database\Engine;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Marks bookings nobody turned up for as no_show (frees nothing: the slot is in the past) so the day's numbers are honest. */
class AppointmentsMarkNoShows extends Command
{
    protected $signature = 'appointments:mark-no-shows';

    protected $description = 'Mark unattended past bookings as no-show';

    public function handle(CurrentTenant $tenant, AppointmentService $service): int
    {
        $limit = now()->subMinutes((int) config('appointments.no_show_after_minutes', 60));
        $n = 0;

        $rows = $tenant->withoutTenancy(fn () => DB::table('appointments')->whereIn('status', ['requested', 'confirmed', 'reminded', 'rescheduled', 'dispatched'])
            ->whereRaw(Engine::isMariaDb() ? 'ADDTIME(starts_at, TIMEDIFF(slot_end, slot_start)) < ?' : '(appointment_date + slot_end) AT TIME ZONE (SELECT timezone FROM companies c WHERE c.id = appointments.company_id) < ?', [$limit])
            ->orderBy('starts_at')->limit(1000)->get(['id', 'company_id', 'branch_id']));

        foreach ($rows as $row) {
            try {
                $tenant->runAs($row->company_id, $row->branch_id, function () use ($row, $service, &$n) {
                    if ($a = Appointment::query()->find($row->id)) {
                        $service->transition($a, 'no_show', null, 'Automatic: nobody arrived');
                        $n++;
                    }
                });
            } catch (Throwable $e) {
                report($e);
            }
        }

        $this->info("Marked no-show: {$n}");

        return self::SUCCESS;
    }
}
