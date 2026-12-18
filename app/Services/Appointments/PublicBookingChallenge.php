<?php

namespace App\Services\Appointments;

use Illuminate\Http\Request;

/**
 * Optional extra check in front of the public booking form (an SMS/WhatsApp OTP, a captcha, a shared answer ...). Off by default: set
 * config appointments.public.challenge (env APPOINTMENTS_PUBLIC_CHALLENGE) to the class name of an implementation.
 */
interface PublicBookingChallenge
{
    public function passes(Request $request): bool;
}
