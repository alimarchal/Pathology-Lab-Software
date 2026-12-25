<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Party\Household;
use App\Models\Party\Patient;
use App\Models\User;
use App\Services\NumberSequenceService;
use App\Support\Database\Engine;
use App\Support\Security\BlindIndex;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Registration (MRN, duplicate detection on blind indexes), quick search, merge of duplicates, history timeline. */
class PatientService
{
    public function __construct(private NumberSequenceService $numbers, private LabAudit $audit, private CurrentTenant $tenant, private HouseholdService $households) {}

    /**
     * @param  array<string, mixed>  $data  name, sex, dob | age_years(+age_months, age_days), phone, cnic, email, address, city, guardian_name, blood_group, flags ...
     *                                      household_id (+ household_relation, is_guardian) registers a family member of an existing household
     */
    public function register(array $data, User $by, bool $confirmDuplicate = false): Patient
    {
        $branchId = $this->tenant->branchId() ?? throw new LabRuleViolation('Pick a branch before registering a patient.', 'branch_required');

        return DB::transaction(function () use ($data, $by, $confirmDuplicate, $branchId) {
            $data = $this->withDob($data);
            $household = empty($data['household_id']) ? null : Household::query()->whereKey($data['household_id'])->first() ?? throw new LabRuleViolation('Household not found.', 'not_found', 404);
            if ($household !== null) {
                $data = $this->inheritFromHousehold($data, $household);
            }

            $candidates = $this->findDuplicates($data['phone'] ?? null, $data['cnic'] ?? null, $data['name'] ?? null, $data['dob'] ?? null, $data['sex'] ?? null);

            // only a likely duplicate (same person) blocks; the same phone or CNIC with another name / birth date is a family member
            if (! $confirmDuplicate && $candidates->contains(fn ($c) => $c['blocking'])) {
                throw new LabRuleViolation('This looks like a patient who is already registered (same name and date of birth).', 'duplicate_patient', 409, ['candidates' => $candidates->values()->all()]);
            }

            $relation = $data['household_relation'] ?? null;
            $guardian = (bool) ($data['is_guardian'] ?? false);
            if ($relation !== null && ! in_array($relation, Household::RELATIONS, true)) {
                throw new LabRuleViolation('Unknown relation.', 'invalid_relation');
            }

            $patient = Patient::create($this->fillable($data) + [
                'mrn' => $this->numbers->next('patient_mrn'),
                'registered_branch_id' => $branchId,
                'created_by' => $by->getKey(),
            ] + ($household === null ? array_filter(['household_relation' => $relation, 'is_guardian' => $guardian ?: null], fn ($v) => $v !== null) : ['household_id' => $household->id, 'household_relation' => $relation ?? 'other', 'is_guardian' => $guardian]));

            // no explicit household: Patient::created placed the patient by its phone (relation and guardian flag travelled on the model)
            if ($household !== null && $household->phone_bidx === null && $patient->phone_bidx !== null) {
                $household->forceFill(['phone_bidx' => $patient->phone_bidx])->save();
            }

            return $patient->refresh();
        });
    }

    /**
     * Add a person to the household of $anchor, reusing its phone, address and city (and the guardian's name for a minor), so nothing is retyped.
     *
     * @param  array<string, mixed>  $data  name, sex, dob | age_*, household_relation, is_guardian, optional overrides
     */
    public function addFamilyMember(Patient $anchor, array $data, User $by, bool $confirmDuplicate = false): Patient
    {
        return DB::transaction(function () use ($anchor, $data, $by, $confirmDuplicate) {
            $anchor = Patient::query()->whereKey($anchor->getKey())->lockForUpdate()->firstOrFail();
            $household = $this->households->ensureFor($anchor);

            return $this->register(['household_id' => $household->id] + $data, $by, $confirmDuplicate);
        });
    }

    /** Blank contact fields come from the household (its primary contact), so a family member never needs the phone typed again. */
    private function inheritFromHousehold(array $data, Household $household): array
    {
        $primary = $household->primary_patient_id === null ? null : Patient::query()->find($household->primary_patient_id);
        $primary ??= Patient::query()->where('household_id', $household->id)->orderBy('created_at')->first();
        if ($primary === null) {
            return $data;
        }

        foreach (['phone', 'address', 'city'] as $field) {
            if (! isset($data[$field]) || $data[$field] === '') {
                $data[$field] = $primary->{$field};
            }
        }

        if ((! isset($data['guardian_name']) || $data['guardian_name'] === '') && ! empty($data['dob']) && Carbon::parse($data['dob'])->age < 18) {
            $guardian = Patient::query()->where('household_id', $household->id)->where('is_guardian', true)->orderBy('created_at')->first() ?? $primary;
            $data['guardian_name'] = $guardian->name;
        }

        return $data;
    }

    /** @param  array<string, mixed>  $data */
    public function update(Patient $patient, array $data): Patient
    {
        return DB::transaction(function () use ($patient, $data) {
            $patient = Patient::query()->whereKey($patient->getKey())->lockForUpdate()->firstOrFail();
            $data = $this->withDob($data, $patient);
            $oldBidx = $patient->phone_bidx;
            $patient->update($this->fillable($data));

            if ($patient->phone_bidx !== $oldBidx) {
                $this->households->onPhoneChanged($patient, $oldBidx);
            }

            return $patient->refresh();
        });
    }

    /**
     * Possible duplicates: name + date of birth (or estimated age) + phone similarity. A person is only "likely the same" when the name AND the birth
     * date agree; the same phone or CNIC with another name / birth date is a family member (a parent's CNIC or a shared mobile is normal) and is
     * returned as informational, never blocking.
     *
     * strength: likely (blocks), possible (warns), family (same phone / CNIC only)
     *
     * @return Collection<int, array{id: string, mrn: string, name: string, sex: string, dob: string, strength: string, blocking: bool, household_id: ?string, relation: ?string, score: int}>
     */
    public function findDuplicates(?string $phone, ?string $cnic, ?string $name = null, mixed $dob = null, ?string $sex = null, ?string $excludeId = null): Collection
    {
        $dobStr = $dob === null || $dob === '' ? null : Carbon::parse($dob)->toDateString();
        $name = $name === null ? null : trim($name);
        $hasName = $name !== null && $name !== '' && $dobStr !== null;

        if ($phone === null && $cnic === null && ! $hasName) {
            return collect();
        }

        $rows = Patient::query()
            ->when($excludeId, fn (Builder $q) => $q->whereKeyNot($excludeId))
            ->where(function (Builder $q) use ($phone, $cnic, $name, $dobStr, $hasName) {
                $q->whereRaw('1 = 0');
                if ($phone !== null) {
                    $q->orWhere(fn (Builder $w) => $w->whereBlind('phone', $phone));
                }
                if ($cnic !== null) {
                    $q->orWhere(fn (Builder $w) => $w->whereBlind('cnic', $cnic));
                }
                if ($hasName) {
                    // same-ish name born within about a year of the given date (an estimated age is never exact)
                    $q->orWhere(fn (Builder $w) => $w->whereBetween('dob', [Carbon::parse($dobStr)->subDays(400)->toDateString(), Carbon::parse($dobStr)->addDays(400)->toDateString()])
                        ->where(fn (Builder $n) => $n->whereRaw(Engine::lower('name').' = ?', [mb_strtolower($name)])->when($this->hasTrigram(), fn (Builder $t) => $t->orWhereRaw('name % ?', [$name]))));
                }
            })
            ->orderBy('created_at')
            ->limit(15)
            ->get(['id', 'mrn', 'name', 'sex', 'dob', 'cnic_bidx', 'phone_bidx', 'company_id', 'household_id', 'household_relation']);

        $company = (string) $this->tenant->companyId();
        $cnicHash = $cnic === null ? null : BlindIndex::hash($company, 'cnic', $cnic);
        $phoneHash = $phone === null ? null : BlindIndex::hash($company, 'phone', $phone);

        return $rows->map(function (Patient $p) use ($cnicHash, $phoneHash, $name, $dobStr) {
            $nameScore = $name === null || $name === '' ? 0 : $this->nameMatch($p->name, $name);
            $dobGap = $dobStr === null ? null : abs((int) Carbon::parse($dobStr)->startOfDay()->diffInDays($p->dob->copy()->startOfDay(), false));
            $samePhone = $phoneHash !== null && trim((string) $p->phone_bidx) === $phoneHash;
            $sameCnic = $cnicHash !== null && trim((string) $p->cnic_bidx) === $cnicHash;

            $score = $nameScore
                + ($dobGap === null ? 0 : ($dobGap === 0 ? 2 : ($dobGap <= 366 ? 1 : 0)))
                + ($samePhone ? 1 : 0)
                + ($sameCnic && $nameScore >= 1 ? 1 : 0);
            $strength = $score >= 4 ? 'likely' : ($score >= 3 ? 'possible' : 'family');

            return [
                'id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->name, 'sex' => $p->sex, 'dob' => $p->dob->toDateString(), 'strength' => $strength, 'blocking' => $strength === 'likely',
                'household_id' => $p->household_id, 'relation' => $p->household_id === null ? null : $p->household_relation, 'score' => $score,
            ];
        })->sortByDesc('score')->values();
    }

    /**
     * Name agreement, word by word and order-insensitive (2 = same person's name, 1 = close, 0 = different). Siblings share a surname, so a shared
     * surname alone never counts: every word of the shorter name needs a counterpart in the other.
     */
    private function nameMatch(string $a, string $b): int
    {
        $words = fn (string $n) => array_values(array_filter(preg_split('/[\s.\-]+/u', mb_strtolower(trim($n))) ?: []));
        [$x, $y] = [$words($a), $words($b)];
        if ($x === [] || $y === []) {
            return 0;
        }
        if (count($x) > count($y)) {
            [$x, $y] = [$y, $x];
        }

        $worst = 100.0;
        foreach ($x as $w) {
            $best = 0.0;
            foreach ($y as $v) {
                similar_text($w, $v, $pct);
                $best = max($best, $pct);
            }
            $worst = min($worst, $best);
        }

        return $worst >= 80 ? 2 : ($worst >= 65 ? 1 : 0);
    }

    /**
     * Quick search for the counter: MRN, phone/CNIC (exact through blind index) or name (substring + trigram similarity).
     *
     * @return Collection<int, Patient>
     */
    public function search(string $term, int $limit = 15): Collection
    {
        $term = trim($term);
        if ($term === '') {
            return collect();
        }

        $digits = preg_replace('/\D+/', '', $term) ?? '';
        $query = Patient::query()->select(['id', 'mrn', 'name', 'sex', 'dob', 'dob_is_estimated', 'phone', 'company_id', 'registered_branch_id', 'is_vip', 'alert_note', 'is_infectious_risk', 'is_pregnant', 'household_id', 'household_relation', 'is_guardian']);

        if (preg_match('/^mrn[-\s]?\d+$/i', $term) || (preg_match('/^[A-Za-z]{2,5}-\d+$/', $term))) {
            return $query->whereRaw(Engine::lower('mrn').' = ?', [mb_strtolower($term)])->limit($limit)->get();
        }

        if (strlen($digits) >= 10 && preg_match('/^[\d\s\-+()]+$/', $term)) {
            return $query->where(function (Builder $q) use ($term, $digits) {
                $q->whereBlind('phone', $term);
                if (strlen($digits) === 13) {
                    $q->orWhere(fn (Builder $w) => $w->whereBlind('cnic', $term));
                }
            })->limit($limit)->get();
        }

        // Name search in tiers (docs/database.md, "patient search"): one `name ILIKE '%t%' OR name % 't'` over 200k+ patients fetched thousands of fuzzy
        // candidates just to rank fifteen of them.
        //   1-2 characters: prefix match on lower(name) (patients_name_idx, text_pattern_ops) - a trigram index needs 3 characters.
        //   3+ characters : substring match (GIN trigram), best similarity first.
        //   4+ and fewer than $limit hits: top up with fuzzy matches (typos), at a stricter similarity than pg_trgm's default 0.3.
        $tri = $this->hasTrigram();
        if (mb_strlen($term) < 3) {
            return $query->whereRaw(Engine::lower('name').' like ?', [mb_strtolower(addcslashes($term, '%_\\')).'%'])->orderByRaw(Engine::lower('name'))->limit($limit)->get();
        }

        $like = '%'.addcslashes($term, '%_\\').'%';
        $hits = (clone $query)->where('name', 'ilike', $like)
            ->orderByRaw($tri ? 'similarity(name, ?) DESC, name' : 'name', $tri ? [$term] : [])->limit($limit)->get();

        if (! $tri || $hits->count() >= $limit || mb_strlen($term) < 4) {
            return $hits;
        }

        $fuzzy = DB::transaction(function () use ($query, $hits, $term, $limit) {
            DB::statement('SET LOCAL pg_trgm.similarity_threshold = 0.45'); // transaction-local: never leaks into a pooled session
            $q = (clone $query)->whereRaw('name % ?', [$term]);
            if ($hits->isNotEmpty()) {
                $q->whereNotIn('id', $hits->pluck('id')->all());
            }

            return $q->orderByRaw('similarity(name, ?) DESC, name', [$term])->limit($limit - $hits->count())->get();
        });

        return $hits->concat($fuzzy)->values();
    }

    /** Merge $duplicate into $survivor (same company): history moves to the survivor, the duplicate is soft-deleted and keeps a pointer. */
    public function merge(Patient $duplicate, Patient $survivor, User $by): Patient
    {
        if ($duplicate->is($survivor)) {
            throw new LabRuleViolation('A patient cannot be merged into itself.', 'merge_same');
        }

        return DB::transaction(function () use ($duplicate, $survivor, $by) {
            // lock in id order so two concurrent merges cannot deadlock
            $ids = collect([$duplicate->getKey(), $survivor->getKey()])->sort()->values();
            $locked = Patient::withTrashed()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $dup = $locked[$duplicate->getKey()] ?? throw new LabRuleViolation('Patient not found.', 'not_found', 404);
            $keep = $locked[$survivor->getKey()] ?? throw new LabRuleViolation('Patient not found.', 'not_found', 404);

            if ($dup->merged_into_id !== null || $dup->trashed()) {
                throw new LabRuleViolation('This patient was already merged or removed.', 'already_merged');
            }
            if ($keep->merged_into_id !== null || $keep->trashed()) {
                throw new LabRuleViolation('The surviving patient was already merged or removed.', 'survivor_merged');
            }

            $company = $keep->company_id;
            $moved = [];
            foreach (['orders', 'invoices', 'payments'] as $table) {
                $moved[$table] = DB::table($table)->where('company_id', $company)->where('patient_id', $dup->id)->update(['patient_id' => $keep->id]);
            }

            // portal login: move it when the survivor has none, otherwise disable the duplicate's
            $survivorHasAccount = DB::table('patient_portal_accounts')->where('patient_id', $keep->id)->whereNull('deleted_at')->exists();
            $moved['portal'] = DB::table('patient_portal_accounts')->where('company_id', $company)->where('patient_id', $dup->id)->whereNull('deleted_at')
                ->update($survivorHasAccount ? ['is_active' => false] : ['patient_id' => $keep->id]);

            // fill gaps on the survivor, never overwrite what it already has
            $fill = [];
            foreach (['phone', 'email', 'address', 'city', 'guardian_name', 'cnic', 'blood_group'] as $field) {
                if (($keep->{$field} === null || $keep->{$field} === '') && $dup->{$field} !== null && $dup->{$field} !== '') {
                    $fill[$field] = $dup->{$field};
                }
            }
            if ($fill !== []) {
                $keep->update($fill);
                if (isset($fill['phone'])) {
                    $this->households->onPhoneChanged($keep, null);
                }
            }
            $keep->forceFill(['is_vip' => $keep->is_vip || $dup->is_vip, 'is_infectious_risk' => $keep->is_infectious_risk || $dup->is_infectious_risk])->save();

            $dup->forceFill(['merged_into_id' => $keep->id, 'merged_at' => now(), 'merged_by' => $by->getKey()])->save();
            $dup->delete();
            $this->households->onPatientRetired($dup);

            $this->audit->custom((string) $company, $this->tenant->branchId(), 'patient_merged', $keep->getMorphClass(), $keep->id, ['merged_from' => $dup->id], ['moved' => $moved]);

            return $keep->refresh();
        });
    }

    /**
     * Newest-first history across orders, invoices, payments and releases of the patient and of everything merged into it.
     *
     * @return list<array{type: string, at: string, id: string, title: string, status: ?string, amount: ?string}>
     */
    public function timeline(Patient $patient, int $limit = 100): array
    {
        $company = $this->tenant->companyId();
        $ids = Patient::withTrashed()->where('merged_into_id', $patient->id)->pluck('id')->push($patient->id)->all();

        $orders = DB::table('orders')->where('company_id', $company)->whereIn('patient_id', $ids)->orderByDesc('ordered_at')->limit($limit)
            ->get(['id', 'order_no', 'status', 'ordered_at'])
            ->map(fn ($o) => ['type' => 'order', 'at' => Carbon::parse($o->ordered_at)->toIso8601String(), 'id' => $o->id, 'title' => $o->order_no, 'status' => $o->status, 'amount' => null]);

        $invoices = DB::table('invoices')->where('company_id', $company)->whereIn('patient_id', $ids)->orderByDesc('created_at')->limit($limit)
            ->get(['id', 'invoice_no', 'status', 'created_at', 'total'])
            ->map(fn ($i) => ['type' => 'invoice', 'at' => Carbon::parse($i->created_at)->toIso8601String(), 'id' => $i->id, 'title' => $i->invoice_no, 'status' => $i->status, 'amount' => $i->total]);

        $payments = DB::table('payments')->where('company_id', $company)->whereIn('patient_id', $ids)->orderByDesc('received_at')->limit($limit)
            ->get(['id', 'receipt_no', 'status', 'received_at', 'amount'])
            ->map(fn ($p) => ['type' => 'payment', 'at' => Carbon::parse($p->received_at)->toIso8601String(), 'id' => $p->id, 'title' => $p->receipt_no, 'status' => $p->status, 'amount' => $p->amount]);

        $reports = DB::table('reports as r')->join('orders as o', 'o.id', '=', 'r.order_id')->where('r.company_id', $company)->whereIn('o.patient_id', $ids)->where('r.status', 'final')
            ->orderByDesc('r.signed_at')->limit($limit)->get(['r.id', 'o.order_no', 'r.version', 'r.signed_at'])
            ->map(fn ($r) => ['type' => 'report', 'at' => Carbon::parse($r->signed_at)->toIso8601String(), 'id' => $r->id, 'title' => $r->order_no.' v'.$r->version, 'status' => 'final', 'amount' => null]);

        return $orders->concat($invoices)->concat($payments)->concat($reports)->sortByDesc('at')->take($limit)->values()->all();
    }

    private function hasTrigram(): bool
    {
        static $has = null;

        return $has ??= ! Engine::isMariaDb() && DB::selectOne("SELECT 1 AS ok FROM pg_extension WHERE extname = 'pg_trgm'") !== null;
    }

    /** age_years/months/days -> an estimated dob (flagged), real dob stays as given. */
    private function withDob(array $data, ?Patient $existing = null): array
    {
        if (empty($data['dob']) && (isset($data['age_years']) || isset($data['age_months']) || isset($data['age_days']))) {
            $data['dob'] = now()->subYears((int) ($data['age_years'] ?? 0))->subMonths((int) ($data['age_months'] ?? 0))->subDays((int) ($data['age_days'] ?? 0))->toDateString();
            $data['dob_is_estimated'] = true;
        } elseif (! empty($data['dob']) && ! array_key_exists('dob_is_estimated', $data)) {
            $data['dob_is_estimated'] = false;
        }
        unset($data['age_years'], $data['age_months'], $data['age_days']);

        return $data;
    }

    private function fillable(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'name', 'sex', 'dob', 'dob_is_estimated', 'cnic', 'phone', 'email', 'address', 'city', 'guardian_name', 'blood_group',
            'is_vip', 'is_infectious_risk', 'is_pregnant', 'is_difficult_draw', 'alert_note', 'referrer_report_access',
        ]));
    }
}
