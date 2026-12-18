<?php

namespace App\Http\Controllers\Appointments;

use App\Exceptions\LabRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Appointments\PublicBookRequest;
use App\Jobs\SendAppointmentMessage;
use App\Models\Appointment\Appointment;
use App\Services\Appointments\AppointmentLinks;
use App\Services\Appointments\AppointmentService;
use App\Services\Appointments\PublicBookingService;
use App\Services\Appointments\SlotService;
use App\Services\Insurance\InsuranceSettings;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

/**
 * No-login endpoints behind signed URLs (see PublicBookingService). The signature middleware runs first: a changed id, a changed query or an
 * expired link is a 403 before any database work. Unknown ids look the same as tampering (403/404 pages carry no information).
 */
class PublicAppointmentController extends Controller
{
    public function __construct(private PublicBookingService $public, private AppointmentService $service, private AppointmentLinks $links, private SlotService $slots, private CurrentTenant $tenant) {}

    // ---- manage one booking -------------------------------------------------------------------------------------------------

    public function show(Request $request, string $appointment): Response
    {
        return $this->within($appointment, fn (Appointment $a) => Inertia::render('Public/Appointment', ['appointment' => $this->public->view($a)]));
    }

    public function slots(Request $request, string $appointment): JsonResponse
    {
        $d = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);

        return $this->within($appointment, function (Appointment $a) use ($d) {
            $this->public->assertChangeable($a);
            $s = $this->slots->settings($a->branch_id);
            $day = $this->slots->slots($a->branch_id, $a->type, $d['date'], $a->resource_id, $a->collection_centre_id);
            $earliest = $this->slots->now()->addMinutes((int) $s->min_notice_minutes);

            return response()->json(['data' => ['closed' => $day['closed'], 'slots' => collect($day['slots'])->filter(fn ($x) => ($x['open'] > 0 || ($x['start'] === substr((string) $a->slot_start, 0, 5) && $d['date'] === $a->appointment_date->toDateString()))
                && $this->slots->startsAt($d['date'], $x['start']) >= $earliest->utc())->map(fn ($x) => ['start' => $x['start'], 'end' => $x['end'], 'open' => $x['open']])->values()->all()]]);
        });
    }

    public function reschedule(Request $request, string $appointment): JsonResponse
    {
        $d = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'slot_start' => ['required', 'date_format:H:i']]);

        return $this->within($appointment, function (Appointment $a) use ($d) {
            $this->public->assertChangeable($a);
            $this->public->assertRescheduleAllowed($a, $d['date'], $d['slot_start']);
            $a = $this->service->reschedule($a, $d + ['reason' => 'Patient changed the time online'], null, false, 'public_link');
            SendAppointmentMessage::dispatch($a->company_id, $a->branch_id, $a->id, 'rescheduled');

            return response()->json(['message' => 'Appointment moved.', 'data' => $this->public->view($a->load('patient'))]);
        });
    }

    public function cancel(Request $request, string $appointment): JsonResponse
    {
        return $this->within($appointment, function (Appointment $a) {
            $this->public->assertChangeable($a);
            $a = $this->service->cancel($a, 'Cancelled by the patient online', null, 'public_link');
            SendAppointmentMessage::dispatch($a->company_id, $a->branch_id, $a->id, 'cancelled');

            return response()->json(['message' => 'Appointment cancelled.', 'data' => $this->public->view($a->load('patient'))]);
        });
    }

    // ---- public booking page of a branch --------------------------------------------------------------------------------------

    public function bookingPage(Request $request, string $branch): Response
    {
        $found = $this->public->enabledBranch($branch, (int) $request->query('v')) ?? abort(404);

        return $this->tenant->runAs($found['branch']->company_id, $found['branch']->id, fn () => Inertia::render('Public/Booking', ['page' => $this->public->bookingPage($found['branch'], $found['settings'])]));
    }

    public function bookingSlots(Request $request, string $branch): JsonResponse
    {
        $d = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'type' => ['required', 'in:lab_visit,home_collection']]);
        $found = $this->public->enabledBranch($branch, (int) $request->query('v')) ?? abort(404);

        return $this->tenant->runAs($found['branch']->company_id, $found['branch']->id, fn () => response()->json(['data' => $this->public->publicSlots($found['branch']->id, $found['settings'], $d['type'], $d['date'])]));
    }

    public function bookingStore(PublicBookRequest $request, string $branch): JsonResponse
    {
        // honeypot: a bot fills the hidden field; answer as if it worked so it learns nothing
        if (filled($request->input('website'))) {
            Log::info('appointments.public.honeypot', ['ip_hash' => substr(sha1((string) $request->ip()), 0, 10)]);

            return response()->json(['message' => 'Appointment requested.', 'data' => ['appointment_no' => 'APT-'.now()->format('y').'-000000']], 201);
        }
        $found = $this->public->enabledBranch($branch, (int) $request->query('v')) ?? abort(404);

        // optional challenge hook (OTP / captcha), off unless config appointments.public.challenge names a PublicBookingChallenge class
        $challenge = config('appointments.public.challenge');
        if (is_string($challenge) && $challenge !== '' && ! app($challenge)->passes($request)) {
            return response()->json(['message' => 'Please complete the verification step.', 'reason' => 'challenge_failed'], 422);
        }

        // a phone number can only ask for a few bookings an hour, whoever's it is (stops booking-bombing a victim's number)
        $phoneKey = 'apt-book-phone|'.hash('sha256', preg_replace('/\D+/', '', (string) $request->input('phone')) ?? '');
        $perPhone = (int) config('appointments.public.bookings_per_phone_per_hour', 3);
        if (RateLimiter::tooManyAttempts($phoneKey, $perPhone)) {
            return response()->json(['message' => 'Too many requests. Please try again later or call the lab.', 'reason' => 'too_many_requests'], 429);
        }
        RateLimiter::hit($phoneKey, 3600);

        return $this->tenant->runAs($found['branch']->company_id, $found['branch']->id, function () use ($request, $found) {
            try {
                $a = $this->public->book($found['branch']->id, $found['settings'], $request->validated());
            } catch (LabRuleViolation $e) {
                // never say who already holds a slot: no appointment number, no patient hint
                if (in_array($e->reason, ['patient_double_booked', 'household_exists', 'duplicate_patient'], true)) {
                    return response()->json(['message' => 'That time is not available. Please pick another or call the lab.', 'reason' => 'slot_unavailable'], 409);
                }
                throw $e;
            }
            SendAppointmentMessage::dispatch($a->company_id, $a->branch_id, $a->id, 'confirmation');
            $a->load('patient');

            return response()->json(['message' => 'Appointment requested.', 'data' => ['appointment_no' => $a->appointment_no, 'when' => $this->public->view($a)['when'], 'manage_url' => $this->links->manage($a)]], 201);
        });
    }

    /** Resolve the booking from the signed id (no tenant yet), then run the callback as its company and branch. */
    private function within(string $id, \Closure $callback): mixed
    {
        $row = $this->tenant->withoutTenancy(fn () => DB::table('appointments')->where('id', $id)->first(['id', 'company_id', 'branch_id'])) ?? abort(403);
        abort_unless(InsuranceSettings::moduleOn($row->company_id, 'appointments'), 404);   // appointments module off: the signed link is dead

        return $this->tenant->runAs($row->company_id, $row->branch_id, function () use ($id, $callback) {
            $a = Appointment::query()->with('patient:id,name')->findOrFail($id);

            return $callback($a);
        });
    }
}
