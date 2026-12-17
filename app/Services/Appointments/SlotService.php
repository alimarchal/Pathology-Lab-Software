<?php

namespace App\Services\Appointments;

use App\Models\Appointment\Appointment;
use App\Models\Appointment\AppointmentResource;
use App\Models\Appointment\AppointmentSchedule;
use App\Models\Appointment\AppointmentSetting;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Working hours -> bookable slots. Scope of the hours: the resource's own rows, else the collection centre's, else the branch's.
 * A slot's capacity is the resource's capacity_per_slot when a resource is booked, else the schedule row's capacity.
 * Pure reads except ensureDefaults() (first read of a branch seeds Mon-Sat hours so a new branch is bookable at once).
 */
class SlotService
{
    /** appointment type -> schedule channel */
    public const CHANNEL = ['lab_visit' => 'lab', 'centre_visit' => 'lab', 'corporate' => 'lab', 'home_collection' => 'home', 'imaging' => 'imaging'];

    public function __construct(private CurrentTenant $tenant) {}

    /** @return list<string> appointment types that share one capacity pool */
    public static function typesOf(string $channel): array
    {
        return array_keys(array_filter(self::CHANNEL, fn ($c) => $c === $channel));
    }

    public function timezone(): string
    {
        static $cache = [];
        $company = (string) $this->tenant->companyId();

        return $cache[$company] ??= (string) (DB::table('companies')->where('id', $company)->value('timezone') ?: 'UTC');
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone());
    }

    public function startsAt(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($date.' '.$time, $this->timezone())->utc();
    }

    public function settings(string $branchId): AppointmentSetting
    {
        return AppointmentSetting::query()->where('branch_id', $branchId)->first()
            ?? AppointmentSetting::query()->create(['branch_id' => $branchId])->refresh();
    }

    /** Seed default hours the first time a branch is read (no schedule row of any channel yet). Idempotent. */
    public function ensureDefaults(string $branchId): void
    {
        if (AppointmentSchedule::query()->where('branch_id', $branchId)->exists()) {
            return;
        }

        $rows = [];
        foreach (config('appointments.defaults') as $channel => $d) {
            foreach ($d['days'] as $day) {
                $rows[] = ['id' => (string) Str::uuid7(), 'company_id' => $this->tenant->companyId(), 'branch_id' => $branchId, 'channel' => $channel, 'weekday' => $day,
                    'opens_at' => $d['opens'], 'closes_at' => $d['closes'], 'slot_minutes' => $d['slot'], 'capacity' => $d['capacity']];
            }
        }
        DB::table('appointment_schedules')->insert($rows);
    }

    /**
     * Closed-day reason for a date, or null when open.
     */
    public function blackout(string $branchId, string $date, ?string $resourceId, ?string $centreId): ?string
    {
        $row = DB::table('appointment_blackouts')->where('company_id', $this->tenant->companyId())->where('branch_id', $branchId)
            ->where('date_from', '<=', $date)->where('date_to', '>=', $date)
            ->where(fn ($q) => $q->whereNull('resource_id')->when($resourceId, fn ($w) => $w->orWhere('resource_id', $resourceId)))
            ->where(fn ($q) => $q->whereNull('collection_centre_id')->when($centreId, fn ($w) => $w->orWhere('collection_centre_id', $centreId)))
            ->first(['reason']);

        return $row?->reason;
    }

    /**
     * Schedule rows that apply (most specific scope that has any row for the day wins).
     *
     * @return list<AppointmentSchedule>
     */
    public function windows(string $branchId, string $channel, CarbonImmutable $day, ?string $resourceId, ?string $centreId): array
    {
        $this->ensureDefaults($branchId);
        $base = fn () => AppointmentSchedule::query()->where('branch_id', $branchId)->where('channel', $channel)->where('weekday', $day->dayOfWeek)->where('is_active', true)->orderBy('opens_at');

        if ($resourceId !== null && ($rows = $base()->where('resource_id', $resourceId)->get())->isNotEmpty()) {
            return $rows->all();
        }
        if ($centreId !== null && ($rows = $base()->whereNull('resource_id')->where('collection_centre_id', $centreId)->get())->isNotEmpty()) {
            return $rows->all();
        }

        return $base()->whereNull('resource_id')->whereNull('collection_centre_id')->get()->all();
    }

    /**
     * Capacity bucket key: resource, else collection centre, else the branch.
     *
     * @return array{0: string, 1: string}
     */
    public function scope(string $branchId, ?string $resourceId, ?string $centreId): array
    {
        return match (true) {
            $resourceId !== null => ['resource', $resourceId],
            $centreId !== null => ['centre', $centreId],
            default => ['branch', $branchId],
        };
    }

    /** Live bookings per slot start (H:i) of one scope/day/channel. @return array<string, int> */
    public function booked(string $branchId, string $channel, string $date, ?string $resourceId, ?string $centreId, ?string $exceptId = null): array
    {
        $rows = DB::table('appointments')->where('company_id', $this->tenant->companyId())->where('branch_id', $branchId)->where('appointment_date', $date)
            ->whereIn('status', Appointment::LIVE)->whereIn('type', self::typesOf($channel))
            ->when($resourceId, fn ($q) => $q->where('resource_id', $resourceId), fn ($q) => $q->whereNull('resource_id'))
            ->when(! $resourceId, fn ($q) => $centreId ? $q->where('collection_centre_id', $centreId) : $q->whereNull('collection_centre_id'))
            ->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))
            ->selectRaw("to_char(slot_start, 'HH24:MI') AS s, count(*) AS n")->groupBy('s')->get();

        return $rows->pluck('n', 's')->map(fn ($n) => (int) $n)->all();
    }

    /**
     * Every slot of the day with its remaining places.
     *
     * @return array{date: string, closed: ?string, slots: list<array{start: string, end: string, capacity: int, booked: int, open: int, past: bool}>, daily: ?array{capacity: int, booked: int}}
     */
    public function slots(string $branchId, string $type, string $date, ?string $resourceId = null, ?string $centreId = null): array
    {
        $channel = self::CHANNEL[$type] ?? 'lab';
        $day = CarbonImmutable::parse($date, $this->timezone())->startOfDay();
        $resource = $resourceId === null ? null : AppointmentResource::query()->where('is_active', true)->where('branch_id', $branchId)->findOrFail($resourceId);
        $out = ['date' => $day->toDateString(), 'closed' => null, 'slots' => [], 'daily' => null];

        if ($closed = $this->blackout($branchId, $day->toDateString(), $resourceId, $centreId)) {
            $out['closed'] = $closed;

            return $out;
        }

        $booked = $this->booked($branchId, $channel, $day->toDateString(), $resourceId, $centreId);
        $now = $this->now();
        $total = array_sum($booked);

        foreach ($this->windows($branchId, $channel, $day, $resourceId, $centreId) as $w) {
            $cursor = CarbonImmutable::parse($day->toDateString().' '.$w->opens_at, $this->timezone());
            $close = CarbonImmutable::parse($day->toDateString().' '.$w->closes_at, $this->timezone());
            $step = (int) $w->slot_minutes;
            $cap = $resource !== null ? (int) $resource->capacity_per_slot : (int) $w->capacity;

            while ($cursor->addMinutes($step) <= $close) {
                $start = $cursor->format('H:i');
                $b = $booked[$start] ?? 0;
                $out['slots'][] = ['start' => $start, 'end' => $cursor->addMinutes($step)->format('H:i'), 'capacity' => $cap, 'booked' => $b, 'open' => max(0, $cap - $b), 'past' => $cursor->addMinutes($step) <= $now];
                $cursor = $cursor->addMinutes($step);
            }
        }

        if ($resource?->daily_capacity !== null) {
            $out['daily'] = ['capacity' => (int) $resource->daily_capacity, 'booked' => $total];
            if ($total >= $resource->daily_capacity) {
                $out['slots'] = array_map(fn ($s) => ['open' => 0] + $s, $out['slots']);
            }
        }

        return $out;
    }

    /**
     * The grid slot that starts at $start, or null when that time is not bookable (outside hours, off the grid).
     *
     * @return array{start: string, end: string, capacity: int}|null
     */
    public function slotAt(string $branchId, string $type, string $date, string $start, ?string $resourceId, ?string $centreId): ?array
    {
        $channel = self::CHANNEL[$type] ?? 'lab';
        $day = CarbonImmutable::parse($date, $this->timezone())->startOfDay();
        $resource = $resourceId === null ? null : AppointmentResource::query()->where('is_active', true)->where('branch_id', $branchId)->findOrFail($resourceId);

        foreach ($this->windows($branchId, $channel, $day, $resourceId, $centreId) as $w) {
            $cursor = CarbonImmutable::parse($day->toDateString().' '.$w->opens_at, $this->timezone());
            $close = CarbonImmutable::parse($day->toDateString().' '.$w->closes_at, $this->timezone());

            while ($cursor->addMinutes((int) $w->slot_minutes) <= $close) {
                if ($cursor->format('H:i') === substr($start, 0, 5)) {
                    return ['start' => $cursor->format('H:i'), 'end' => $cursor->addMinutes((int) $w->slot_minutes)->format('H:i'), 'capacity' => $resource !== null ? (int) $resource->capacity_per_slot : (int) $w->capacity];
                }
                $cursor = $cursor->addMinutes((int) $w->slot_minutes);
            }
        }

        return null;
    }
}
