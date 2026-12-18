<?php

namespace App\Services\Admin;

use App\Models\Catalog\ReferenceRange;
use App\Models\Catalog\TestParameter;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Lab\RangeSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reference-range rules the database also enforces, but explained in words: bounds in order, critical limits outside the normal range,
 * and no two live ranges of the same parameter and sex covering the same age band at the same time (the exclusion constraint would
 * otherwise answer with an opaque 500). Sign-off (`condition = needs_review` -> NULL) records who and when.
 */
class ReferenceRangeService
{
    public const REVIEW = 'needs_review';

    /** @param  array<string, mixed>  $d */
    public function save(TestParameter $param, array $d, User $by, ?ReferenceRange $range = null, bool $signOff = false): ReferenceRange
    {
        $sourced = trim((string) ($d['citation'] ?? '')) !== '';
        $typed = isset($d['source_type']) && $d['source_type'] !== '';
        $d = $this->normalise($d, $range);
        $this->assertSane($d);
        $this->assertNoOverlap($param, $d, $range);
        $d = $this->assertSourced($d, $range, $sourced, $typed);

        // a verified stamp must never cover changed numbers (the DB trigger reference_ranges_reset_verified enforces the same rule)
        $invalidated = $range !== null && $range->verified_from_primary_source && $this->clinicalChange($d, $range);
        if ($invalidated) {
            $d['verified_from_primary_source'] = false;
            $signOff = false;
        }

        return DB::transaction(function () use ($param, $d, $by, $range, $signOff, $invalidated) {
            $range ??= new ReferenceRange(['parameter_id' => $param->id]);
            $range->fill($d + ($signOff
                ? ['condition' => null, 'reviewed_by' => $by->id, 'reviewed_at' => now()]
                : ['condition' => self::REVIEW, 'reviewed_by' => null, 'reviewed_at' => null]));
            $range->save();

            if ($invalidated) {
                app(AuditLogger::class)->custom($range->company_id, null, 'custom', 'reference_range', $range->id, null, ['action' => 'range_verification_reset', 'reason' => 'bounds, band or critical limits changed', 'by' => $by->id]);
            }

            return $range;
        });
    }

    /**
     * A new or changed numeric range must name its source (the editor and the CSV import share this rule). A range typed here is the lab's own
     * choice, so it can never keep the seeded `unverified` / `manufacturer_insert_required` placeholder type: the type follows the declared source.
     *
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function assertSourced(array $d, ?ReferenceRange $existing, bool $sourced, bool $typed): array
    {
        $numeric = $d['low'] !== null || $d['high'] !== null;
        if (! $numeric || ($existing !== null && ! $this->clinicalChange($d, $existing))) {
            return $d;
        }
        if (! $sourced || $d['citation'] === null) {
            throw ValidationException::withMessages(['citation' => ['Name the source of this range (for example "In-house verified" or "Tietz 7th ed., table X").']]);
        }
        if (! $typed || in_array($d['source_type'], ['unverified', 'manufacturer_insert_required'], true)) {
            $d['source_type'] = RangeSource::infer($d['citation']);
        }
        $d['source_year'] = $typed ? $d['source_year'] : RangeSource::year($d['citation']);

        return $d;
    }

    /** @param  array<string, mixed>  $d */
    private function clinicalChange(array $d, ReferenceRange $r): bool
    {
        foreach (['sex', 'age_min_days', 'age_max_days', 'low', 'high', 'critical_low', 'critical_high', 'text_range', 'method_id'] as $k) {
            $a = $r->getRawOriginal($k);
            $b = $d[$k];
            if (is_numeric($a) && is_numeric($b) ? abs((float) $a - (float) $b) > 1e-9 : (string) $a !== (string) $b) {
                return true;
            }
        }

        return substr((string) $r->getRawOriginal('effective_from'), 0, 10) !== $d['effective_from'] || substr((string) $r->getRawOriginal('effective_to'), 0, 10) !== (string) $d['effective_to'];
    }

    /**
     * Sign off ranges as clinically reviewed. @param  list<string>  $ids
     *
     * @return int ranges signed
     */
    public function signOff(array $ids, User $by): int
    {
        return DB::transaction(fn () => ReferenceRange::query()->whereIn('id', $ids)->where('condition', self::REVIEW)->get()->each(
            fn (ReferenceRange $r) => $r->forceFill(['condition' => null, 'reviewed_by' => $by->id, 'reviewed_at' => now()])->save()
        )->count());
    }

    /** @param  array<string, mixed>  $d */
    private function normalise(array $d, ?ReferenceRange $existing): array
    {
        $keys = ['sex', 'age_min_days', 'age_max_days', 'low', 'high', 'critical_low', 'critical_high', 'text_range', 'method_id', 'effective_from', 'effective_to', 'source_type', 'citation', 'source_year', 'verified_from_primary_source'];
        $base = $existing ? $existing->only($keys) : ['sex' => 'any', 'age_min_days' => 0, 'age_max_days' => null, 'low' => null, 'high' => null, 'critical_low' => null, 'critical_high' => null, 'text_range' => null, 'method_id' => null, 'effective_from' => '2000-01-01', 'effective_to' => null, 'source_type' => 'unverified', 'citation' => null, 'source_year' => null, 'verified_from_primary_source' => false];
        $out = array_intersect_key($d, array_flip($keys)) + $base;

        foreach (['low', 'high', 'critical_low', 'critical_high'] as $k) {
            $out[$k] = $out[$k] === null || $out[$k] === '' ? null : (float) $out[$k];
        }

        foreach (['effective_from', 'effective_to'] as $k) {
            $out[$k] = $out[$k] === null || $out[$k] === '' ? null : substr((string) $out[$k], 0, 10);
        }

        $out['effective_from'] ??= '2000-01-01';
        $out['age_min_days'] = (int) $out['age_min_days'];
        $out['age_max_days'] = $out['age_max_days'] === null || $out['age_max_days'] === '' ? null : (int) $out['age_max_days'];
        $out['text_range'] = ($out['text_range'] ?? '') === '' ? null : $out['text_range'];
        $out['citation'] = trim((string) ($out['citation'] ?? '')) === '' ? null : trim((string) $out['citation']);
        $out['source_year'] = $out['source_year'] === null || $out['source_year'] === '' ? null : (int) $out['source_year'];
        $out['verified_from_primary_source'] = (bool) $out['verified_from_primary_source'];

        return $out;
    }

    /** @param  array<string, mixed>  $d */
    private function assertSane(array $d): void
    {
        $e = [];
        if ($d['age_max_days'] !== null && $d['age_max_days'] <= $d['age_min_days']) {
            $e['age_max_days'] = 'The upper age must be greater than the lower age.';
        }
        if ($d['low'] !== null && $d['high'] !== null && $d['low'] > $d['high']) {
            $e['high'] = 'The high limit must not be below the low limit.';
        }
        if ($d['critical_low'] !== null && $d['low'] !== null && $d['critical_low'] > $d['low']) {
            $e['critical_low'] = 'The critical low must not be above the normal low.';
        }
        if ($d['critical_high'] !== null && $d['high'] !== null && $d['critical_high'] < $d['high']) {
            $e['critical_high'] = 'The critical high must not be below the normal high.';
        }
        if ($d['effective_to'] !== null && $d['effective_to'] <= $d['effective_from']) {
            $e['effective_to'] = 'The end date must be after the start date.';
        }
        if ($d['verified_from_primary_source'] && ($d['source_type'] === 'unverified' || $d['citation'] === null)) {
            $e['verified_from_primary_source'] = 'A range can only be marked verified when it has a named source type and a citation.';
        }
        if ($d['low'] === null && $d['high'] === null && $d['text_range'] === null) {
            $e['low'] = 'Enter a low limit, a high limit or a text range.';
        }

        if ($e !== []) {
            throw ValidationException::withMessages(array_map(fn ($m) => [$m], $e));
        }
    }

    /** @param  array<string, mixed>  $d */
    private function assertNoOverlap(TestParameter $param, array $d, ?ReferenceRange $self): void
    {
        $max = $d['age_max_days'] ?? PHP_INT_MAX;
        $to = $d['effective_to'] ?? '9999-12-31';

        $clash = ReferenceRange::query()->where('parameter_id', $param->id)->where('sex', $d['sex'])
            ->when($self, fn ($q) => $q->whereKeyNot($self->id))
            ->where('age_min_days', '<', min($max, 2147483647))->where(fn ($q) => $q->whereNull('age_max_days')->orWhere('age_max_days', '>', $d['age_min_days']))
            ->where('effective_from', '<', $to)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $d['effective_from']))
            ->first();

        if ($clash !== null) {
            throw ValidationException::withMessages(['age_min_days' => [sprintf(
                'Overlaps an existing %s range for %s. Change the age band or the effective dates.',
                $d['sex'] === 'any' ? 'all-sex' : $d['sex'],
                self::describeAge((int) $clash->age_min_days, $clash->age_max_days === null ? null : (int) $clash->age_max_days),
            )]]);
        }
    }

    public static function describeAge(int $min, ?int $max): string
    {
        $fmt = function (int $days): string {
            if ($days === 0) {
                return '0';
            }
            if ($days % 365 === 0) {
                return ($days / 365).' y';
            }
            if ($days % 30 === 0 && $days < 365) {
                return ($days / 30).' mo';
            }

            return $days.' d';
        };

        return $max === null ? $fmt($min).' and above' : $fmt($min).' to '.$fmt($max);
    }
}
