<?php

namespace App\Services\Appointments;

use App\Models\Appointment\Appointment;
use Illuminate\Support\Facades\URL;

/** Signed public URLs. No PHI in them: only opaque ids; tampering or expiry = 403. */
class AppointmentLinks
{
    /** Cancel / reschedule page of one booking; valid until a few hours after the slot. */
    public function manage(Appointment $a): string
    {
        return URL::temporarySignedRoute('public.appointments.show', $a->starts_at->copy()->addHours((int) config('appointments.public.link_grace_hours', 6)), ['appointment' => $a->id]);
    }

    /** Public booking page of a branch: signed, no expiry, revoked by bumping appointment_settings.public_link_version. */
    public function booking(string $branchId, int $version): string
    {
        return URL::signedRoute('public.booking.show', ['branch' => $branchId, 'v' => $version]);
    }
}
