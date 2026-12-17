<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Party\Patient;
use App\Models\User;
use App\Services\NumberSequenceService;
use App\Support\Security\BlindIndex;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Registration (MRN, duplicate detection on blind indexes), quick search, merge of duplicates, history timeline. */
class PatientService
{
    public function __construct(private NumberSequenceService $numbers, private LabAudit $audit, private CurrentTenant $tenant) {}

    /**
     * @param  array<string, mixed>  $data  name, sex, dob | age_years(+age_months, age_days), phone, cnic, email, address, city, guardian_name, blood_group, flags ...
     */
    public function register(array $data, User $by, bool $confirmDuplicate = false): Patient
    {
        $branchId = $this->tenant->branchId() ?? throw new LabRuleViolation('Pick a branch before registering a patient.', 'branch_required');

        return DB::transaction(function () use ($data, $by, $confirmDuplicate, $branchId) {
            $data = $this->withDob($data);
            $candidates = $this->findDuplicates($data['phone'] ?? null, $data['cnic'] ?? null, $data['name'] ?? null, $data['dob'] ?? null, $data['sex'] ?? null);

            if (! $confirmDuplicate && $candidates->contains(fn ($c) => $c['strength'] !== 'phone')) {
                throw new LabRuleViolation('A patient with the same CNIC, or the same name and date of birth / phone, already exists.', 'duplicate_patient', 409, ['candidates' => $candidates->values()->all()]);
            }

            $patient = Patient::create($this->fillable($data) + [
                'mrn' => $this->numbers->next('patient_mrn'),
                'registered_branch_id' => $branchId,
                'created_by' => $by->getKey(),
            ]);

            return $patient->refresh();
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Patient $patient, array $data): Patient
    {
        return DB::transaction(function () use ($patient, $data) {
            $patient = Patient::query()->whereKey($patient->getKey())->lockForUpdate()->firstOrFail();
            $data = $this->withDob($data, $patient);
            $patient->update($this->fillable($data));

            return $patient->refresh();
        });
    }

    /**
     * Possible duplicates by CNIC / phone (blind index, exact) and by name+dob.
     *
     * @return Collection<int, array{id: string, mrn: string, name: string, sex: string, dob: string, strength: string}>
     */
    public function findDuplicates(?string $phone, ?string $cnic, ?string $name = null, mixed $dob = null, ?string $sex = null, ?string $excludeId = null): Collection
    {
        $dobStr = $dob === null ? null : Carbon::parse($dob)->toDateString();
        $hasName = $name !== null && $dobStr !== null;

        if ($phone === null && $cnic === null && ! $hasName) {
            return collect();
        }

        $rows = Patient::query()
            ->when($excludeId, fn (Builder $q) => $q->whereKeyNot($excludeId))
            ->where(function (Builder $q) use ($phone, $cnic, $name, $dobStr, $sex, $hasName) {
                $q->whereRaw('1 = 0');
                if ($phone !== null) {
                    $q->orWhere(fn (Builder $w) => $w->whereBlind('phone', $phone));
                }
                if ($cnic !== null) {
                    $q->orWhere(fn (Builder $w) => $w->whereBlind('cnic', $cnic));
                }
                if ($hasName) {
                    $q->orWhere(fn (Builder $w) => $w->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->where('dob', $dobStr)->when($sex, fn ($x) => $x->where('sex', $sex)));
                }
            })
            ->limit(10)
            ->get(['id', 'mrn', 'name', 'sex', 'dob', 'cnic_bidx', 'phone_bidx', 'company_id']);

        $cnicHash = $cnic === null ? null : BlindIndex::hash((string) $this->tenant->companyId(), 'cnic', $cnic);

        return $rows->map(function (Patient $p) use ($cnicHash, $name, $dobStr, $hasName) {
            $sameName = $name !== null && similar_text(mb_strtolower($p->name), mb_strtolower($name), $pct) > 0 && $pct >= 70;
            $strength = match (true) {
                $cnicHash !== null && trim((string) $p->cnic_bidx) === $cnicHash => 'cnic',
                $hasName && mb_strtolower($p->name) === mb_strtolower(trim((string) $name)) && $p->dob->toDateString() === $dobStr => 'name_dob',
                $sameName => 'phone_name',
                default => 'phone',
            };

            return ['id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->name, 'sex' => $p->sex, 'dob' => $p->dob->toDateString(), 'strength' => $strength];
        });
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
        $query = Patient::query()->select(['id', 'mrn', 'name', 'sex', 'dob', 'company_id', 'registered_branch_id', 'is_vip', 'alert_note', 'is_infectious_risk', 'is_pregnant']);

        if (preg_match('/^mrn[-\s]?\d+$/i', $term) || (preg_match('/^[A-Za-z]{2,5}-\d+$/', $term))) {
            return $query->whereRaw('lower(mrn) = ?', [mb_strtolower($term)])->limit($limit)->get();
        }

        if (strlen($digits) >= 10 && preg_match('/^[\d\s\-+()]+$/', $term)) {
            return $query->where(function (Builder $q) use ($term, $digits) {
                $q->whereBlind('phone', $term);
                if (strlen($digits) === 13) {
                    $q->orWhere(fn (Builder $w) => $w->whereBlind('cnic', $term));
                }
            })->limit($limit)->get();
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        return $query->where(function (Builder $q) use ($like, $term) {
            $q->where('name', 'ilike', $like);
            if ($this->hasTrigram()) {
                $q->orWhereRaw('name % ?', [$term]);
            }
        })->orderByRaw($this->hasTrigram() ? 'similarity(name, ?) DESC, name' : 'name', $this->hasTrigram() ? [$term] : [])->limit($limit)->get();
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
            }
            $keep->forceFill(['is_vip' => $keep->is_vip || $dup->is_vip, 'is_infectious_risk' => $keep->is_infectious_risk || $dup->is_infectious_risk])->save();

            $dup->forceFill(['merged_into_id' => $keep->id, 'merged_at' => now(), 'merged_by' => $by->getKey()])->save();
            $dup->delete();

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

        return $has ??= DB::selectOne("SELECT 1 AS ok FROM pg_extension WHERE extname = 'pg_trgm'") !== null;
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
            'is_vip', 'is_infectious_risk', 'is_pregnant', 'is_difficult_draw', 'alert_note',
        ]));
    }
}
