<?php

namespace App\Console\Commands;

use App\Models\Appointment\Appointment;
use App\Services\Appointments\AppointmentNotifier;
use App\Services\Appointments\AppointmentService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Sends the 24 h and 2 h reminders that are due, and retries failed ones (bounded). Safe to run every few minutes, from several servers. */
class AppointmentsSendReminders extends Command
{
    protected $signature = 'appointments:send-reminders';

    protected $description = 'Send due appointment reminders (24 h and 2 h before the slot)';

    public function handle(CurrentTenant $tenant, AppointmentNotifier $notifier, AppointmentService $service): int
    {
        $sent = 0;
        $now = now();

        foreach (config('appointments.reminders') as $kind => $minutes) {
            $due = $tenant->withoutTenancy(fn () => DB::table('appointments as a')
                ->join('branches as b', 'b.id', '=', 'a.branch_id')->join('companies as c', 'c.id', '=', 'a.company_id')
                ->whereIn('a.status', ['requested', 'confirmed', 'reminded', 'rescheduled'])->where('c.is_active', true)->whereNull('b.deleted_at')
                ->where('a.starts_at', '>', $now)->where('a.starts_at', '<=', $now->copy()->addMinutes($minutes))
                // booked later than the reminder moment: the confirmation already served as the reminder
                ->whereRaw("a.created_at <= a.starts_at - make_interval(mins => {$minutes})")
                // a 24 h reminder is pointless once the 2 h one is due
                ->when($kind === 'reminder_24h', fn ($q) => $q->where('a.starts_at', '>', $now->copy()->addMinutes(config('appointments.reminders.reminder_2h'))))
                // still something to do for this kind: a channel without a row yet, a failed one with attempts left, or a claim nobody finished
                ->whereRaw("(
                    (SELECT count(*) FROM appointment_messages m WHERE m.appointment_id = a.id AND m.kind = ?) < COALESCE((SELECT jsonb_array_length(s.channels) FROM appointment_settings s WHERE s.branch_id = a.branch_id), 3)
                    OR EXISTS (SELECT 1 FROM appointment_messages m WHERE m.appointment_id = a.id AND m.kind = ? AND ((m.status = 'failed' AND m.attempts < ?) OR (m.status = 'pending' AND m.updated_at < now() - interval '10 minutes')))
                )", [$kind, $kind, (int) config('appointments.max_attempts', 3)])
                ->orderBy('a.starts_at')->limit(500)->get(['a.id', 'a.company_id', 'a.branch_id', 'a.status']));

            foreach ($due as $row) {
                try {
                    $tenant->runAs($row->company_id, $row->branch_id, function () use ($row, $kind, $notifier, $service, &$sent) {
                        $a = Appointment::query()->with('patient')->find($row->id);
                        if ($a === null) {
                            return;
                        }
                        $notifier->send($a, $kind);
                        $sent++;
                        if ($kind === 'reminder_24h' && $a->status === 'confirmed') {
                            $service->transition($a, 'reminded', null, 'Reminder sent');
                        }
                    });
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        $this->info("Reminders processed: {$sent}");

        return self::SUCCESS;
    }
}
