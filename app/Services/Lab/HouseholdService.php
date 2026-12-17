<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Party\Household;
use App\Models\Party\Patient;
use App\Support\Lab\Money;
use App\Support\Security\BlindIndex;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Households (addendum 26): one phone number, many patients. Membership is kept in step with the patient's phone, a phone search returns the
 * whole family as cards, and retiring (merging) a patient hands over or closes the household. The phone is never a unique key.
 */
class HouseholdService
{
    public const MAX_MEMBERS = 40;

    public function __construct(private CurrentTenant $tenant, private LabAudit $audit) {}

    // ------------------------------------------------------------------ membership

    /**
     * Put a just-created patient into the household of its phone (join the oldest one, or open a new one with the patient as primary contact).
     * Runs for EVERY new patient (Patient::created), so patients made outside the registration screen (public booking, imports) join their family too.
     * The relation / guardian flag requested at registration travel on the model (household_relation, is_guardian).
     */
    public function placeByPhone(Patient $patient): void
    {
        if ($patient->household_id !== null || $patient->phone_bidx === null || trim((string) $patient->phone_bidx) === '') {
            return;
        }
        $relation = $patient->getAttribute('household_relation');
        $guardian = (bool) $patient->getAttribute('is_guardian');

        // explicit company: also correct when it runs without a tenant (system jobs)
        $household = Household::query()->where('company_id', $patient->company_id)->where('phone_bidx', trim((string) $patient->phone_bidx))->orderBy('created_at')->orderBy('id')->first();

        if ($household === null) {
            $household = $this->open($patient);
            $patient->forceFill(['household_id' => $household->id, 'household_relation' => 'self', 'is_guardian' => $guardian])->saveQuietly();

            return;
        }

        $patient->forceFill(['household_id' => $household->id, 'household_relation' => $relation ?? 'other', 'is_guardian' => $guardian])->saveQuietly();
    }

    /** A new household with $primary as its primary contact (phone_bidx is derived data, so it is set explicitly, not mass-assigned). */
    private function open(Patient $primary): Household
    {
        $household = new Household;
        $household->forceFill(['company_id' => $primary->company_id, 'phone_bidx' => $primary->phone_bidx === null ? null : trim((string) $primary->phone_bidx), 'primary_patient_id' => $primary->id, 'created_by' => $this->tenant->user()?->company_id === $primary->company_id ? $this->tenant->user()?->getKey() : null])->save();

        return $household;
    }

    /** The household of $anchor, created on the spot (anchor = primary contact) when it has none yet. */
    public function ensureFor(Patient $anchor): Household
    {
        if ($anchor->household_id !== null && ($household = Household::query()->find($anchor->household_id)) !== null) {
            return $household;
        }

        $household = $this->open($anchor);
        $anchor->forceFill(['household_id' => $household->id, 'household_relation' => 'self'])->saveQuietly();

        return $household;
    }

    /** The phone of a patient changed: keep the household in step (a person who changes number leaves the old family record). */
    public function onPhoneChanged(Patient $patient, ?string $oldBidx): void
    {
        $new = $patient->phone_bidx === null ? null : trim((string) $patient->phone_bidx);
        $household = $patient->household_id === null ? null : Household::query()->find($patient->household_id);

        if ($household !== null && $household->phone_bidx !== null && trim((string) $household->phone_bidx) === $new) {
            return;
        }

        if ($household !== null) {
            $others = Patient::query()->where('household_id', $household->id)->whereKeyNot($patient->id)->count();
            if ($others === 0) {
                $household->forceFill(['phone_bidx' => $new])->save(); // alone in the household: the household simply follows

                return;
            }
            $this->detach($patient, $household);
        }

        if ($new !== null) {
            $this->placeByPhone($patient->refresh()->forceFill(['household_relation' => null, 'is_guardian' => false]));
        }
    }

    /** Leave the household (it keeps the others); the next primary contact is the oldest remaining member. */
    private function detach(Patient $patient, Household $household): void
    {
        $patient->forceFill(['household_id' => null, 'household_relation' => 'self', 'is_guardian' => false])->saveQuietly();
        $this->reassignPrimary($household, $patient->id);
    }

    /** A patient was merged away or removed: hand the household over to a remaining member, or close it when it is empty. */
    public function onPatientRetired(Patient $patient): void
    {
        if ($patient->household_id === null) {
            return;
        }
        $household = Household::query()->find($patient->household_id);
        if ($household !== null) {
            $this->reassignPrimary($household, $patient->id);
        }
    }

    private function reassignPrimary(Household $household, string $leavingId): void
    {
        $next = Patient::query()->where('household_id', $household->id)->whereKeyNot($leavingId)->orderBy('created_at')->orderBy('id')->first();

        if ($next === null) {
            $household->forceFill(['primary_patient_id' => null])->save();
            $household->delete();

            return;
        }

        if ((string) $household->primary_patient_id === $leavingId) {
            $household->forceFill(['primary_patient_id' => $next->id])->save();
            $next->forceFill(['household_relation' => 'self'])->saveQuietly();
        }
    }

    /** Change how a member relates to the household's primary contact, or flag the guardian of the minors. Audited. */
    public function updateMembership(Patient $patient, ?string $relation, ?bool $guardian): Patient
    {
        if ($patient->household_id === null) {
            throw new LabRuleViolation('This patient has no household yet. Add a family member first.', 'no_household', 409);
        }
        if ($relation !== null && ! in_array($relation, Household::RELATIONS, true)) {
            throw new LabRuleViolation('Unknown relation.', 'invalid_relation');
        }

        return DB::transaction(function () use ($patient, $relation, $guardian) {
            $patient = Patient::query()->whereKey($patient->getKey())->lockForUpdate()->firstOrFail();
            $old = ['household_relation' => $patient->household_relation, 'is_guardian' => $patient->is_guardian];
            $patient->forceFill(array_filter(['household_relation' => $relation, 'is_guardian' => $guardian], fn ($v) => $v !== null))->save();
            $this->audit->custom((string) $patient->company_id, $this->tenant->branchId(), 'household_membership_changed', $patient->getMorphClass(), $patient->id, $old, ['household_relation' => $patient->household_relation, 'is_guardian' => $patient->is_guardian]);

            return $patient->refresh();
        });
    }

    // ------------------------------------------------------------------ read side

    /** The people of the patient's household as cards (the patient itself first). Alone: just the patient. */
    public function family(Patient $patient): array
    {
        $household = $patient->household_id === null ? null : Household::query()->find($patient->household_id);
        $members = $household === null
            ? collect([$patient])
            : Patient::query()->where('household_id', $household->id)->whereNull('merged_into_id')->orderByRaw('id = ? DESC', [$patient->id])->orderByRaw("(household_relation = 'self') DESC")->orderBy('dob')->limit(self::MAX_MEMBERS)->get();

        return [
            'household' => $household === null ? null : ['id' => $household->id, 'name' => $household->name, 'primary_patient_id' => $household->primary_patient_id, 'phone_hint' => $this->phoneHint($members->first(fn ($m) => $m->phone !== null)?->phone)],
            'members' => $this->cards($members, [$patient->id])->all(),
        ];
    }

    /**
     * Counter search by phone / MRN / name: every direct hit plus the rest of its household, grouped, direct hits first. Query budget is constant:
     * matches, households, members, last visits, balances (the search itself adds one more).
     *
     * @param  Collection<int, Patient>  $direct  patients found by PatientService::search()
     * @return array{data: list<array<string, mixed>>, households: list<array<string, mixed>>}
     */
    public function expand(Collection $direct, ?string $phone = null): array
    {
        $company = (string) $this->tenant->companyId();
        $householdIds = $direct->pluck('household_id')->filter()->unique()->values()->all();

        if ($phone !== null && ($hash = BlindIndex::hash($company, 'phone', $phone)) !== null) {
            $householdIds = array_values(array_unique(array_merge($householdIds, Household::query()->where('phone_bidx', $hash)->limit(10)->pluck('id')->all())));
        }

        $members = $householdIds === []
            ? collect()
            : Patient::query()->whereIn('household_id', $householdIds)->whereNull('merged_into_id')->orderBy('dob')->limit(self::MAX_MEMBERS)->get();

        $all = $direct->concat($members->reject(fn ($m) => $direct->contains('id', $m->id)))->values();
        $matched = $direct->pluck('id')->all();
        $cards = $this->cards($all, $matched);

        // direct hits first, then by household so the family stays together
        $sorted = $cards->sortBy([fn ($a, $b) => ($b['matched'] <=> $a['matched']), fn ($a, $b) => strcmp((string) $a['household_id'], (string) $b['household_id'])])->values();

        $groups = $sorted->groupBy(fn ($c) => $c['household_id'] ?? '')->filter(fn ($_, $k) => $k !== '')->map(fn ($g, $id) => ['id' => $id, 'size' => $g->count()])->values()->all();

        return ['data' => $sorted->all(), 'households' => $groups];
    }

    /**
     * Patient cards for the counter: identity, relation, last visit and what they owe. Two aggregate queries for the whole list.
     *
     * @param  Collection<int, Patient>  $patients
     * @param  list<string>  $matched
     * @return Collection<int, array<string, mixed>>
     */
    public function cards(Collection $patients, array $matched = []): Collection
    {
        if ($patients->isEmpty()) {
            return collect();
        }

        $ids = $patients->pluck('id')->all();
        $company = (string) $this->tenant->companyId();
        $visits = DB::table('orders')->where('company_id', $company)->whereIn('patient_id', $ids)->where('status', '<>', 'cancelled')->groupBy('patient_id')
            ->selectRaw('patient_id, MAX(ordered_at) AS last_at, COUNT(*) AS n')->get()->keyBy('patient_id');
        $owed = DB::table('invoices')->where('company_id', $company)->whereIn('patient_id', $ids)->where('status', '<>', 'void')->where('balance', '>', 0)->groupBy('patient_id')
            ->selectRaw('patient_id, SUM(balance) AS due')->get()->keyBy('patient_id');

        return $patients->map(function (Patient $p) use ($visits, $owed, $matched) {
            $v = $visits[$p->id] ?? null;

            return [
                'id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->name, 'sex' => $p->sex, 'dob' => $p->dob?->toDateString(), 'dob_is_estimated' => (bool) $p->dob_is_estimated,
                'household_id' => $p->household_id, 'relation' => $p->household_id === null ? null : $p->household_relation, 'is_guardian' => (bool) $p->is_guardian,
                'last_visit_at' => $v?->last_at === null ? null : Carbon::parse($v->last_at)->toIso8601String(), 'visit_count' => (int) ($v->n ?? 0),
                'balance_due' => Money::fmt(Money::cents($owed[$p->id]->due ?? 0)),
                'phone_hint' => $this->phoneHint($p->phone),
                'is_vip' => (bool) $p->is_vip, 'is_infectious_risk' => (bool) $p->is_infectious_risk, 'is_pregnant' => (bool) $p->is_pregnant, 'alert_note' => $p->alert_note,
                'matched' => in_array($p->id, $matched, true),
            ];
        })->values();
    }

    /** "•••• 4567": enough to tell numbers apart on screen without printing the whole number on every card. */
    public function phoneHint(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        return $digits === '' ? null : '•••• '.substr($digits, -4);
    }
}
