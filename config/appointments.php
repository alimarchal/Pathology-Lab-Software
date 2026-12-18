<?php

/* Appointments and booking (addendum 24). */
return [
    /* Reminder offsets before the appointment starts, in minutes. */
    'reminders' => ['reminder_24h' => 24 * 60, 'reminder_2h' => 2 * 60],

    /* The scheduler gives up on a failed message after this many attempts. */
    'max_attempts' => 3,

    /* Public (no login) pages. */
    'public' => [
        'per_minute' => (int) env('APPOINTMENTS_PUBLIC_PER_MINUTE', 20),
        'bookings_per_hour' => (int) env('APPOINTMENTS_PUBLIC_BOOKINGS_PER_HOUR', 6),
        /* per phone number (hashed), whoever submits it: stops booking-bombing one person's number from many IPs */
        'bookings_per_phone_per_hour' => (int) env('APPOINTMENTS_PUBLIC_BOOKINGS_PER_PHONE_PER_HOUR', 3),
        /* Optional OTP / captcha hook, OFF by default: a class implementing App\Services\Appointments\PublicBookingChallenge (passes(Request): bool). */
        'challenge' => env('APPOINTMENTS_PUBLIC_CHALLENGE'),
        /* signed manage link (cancel / reschedule) stays valid this long after the appointment starts */
        'link_grace_hours' => 6,
    ],

    /* Phone-number based "no show": a live booking that is still unattended this long after its slot ended. */
    'no_show_after_minutes' => (int) env('APPOINTMENTS_NO_SHOW_AFTER_MINUTES', 60),

    /* Default hours given to a branch the first time its schedule is read (editable in Settings > Appointments). */
    'defaults' => [
        'lab' => ['days' => [1, 2, 3, 4, 5, 6], 'opens' => '08:00', 'closes' => '20:00', 'slot' => 15, 'capacity' => 4],
        'home' => ['days' => [1, 2, 3, 4, 5, 6], 'opens' => '07:00', 'closes' => '12:00', 'slot' => 60, 'capacity' => 6],
        'imaging' => ['days' => [1, 2, 3, 4, 5, 6], 'opens' => '09:00', 'closes' => '17:00', 'slot' => 20, 'capacity' => 1],
    ],
];
