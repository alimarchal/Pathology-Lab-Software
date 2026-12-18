<?php

namespace App\Services\Ops\Import\Kinds;

use App\Models\Party\Household;
use App\Models\Party\Patient;
use App\Services\NumberSequenceService;
use App\Services\Ops\Import\ImportContext;
use App\Services\Ops\Import\RowResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Patients from an old system. Created through the Patient model exactly as the registration screen does, so the PII columns are encrypted
 * and the phone / CNIC / e-mail blind indexes are filled by the model itself, MRNs come from the company's gapless sequence and patients who
 * share a phone number are put into one household (Patient::created). The old system's MRN is kept as the external id.
 */
class PatientsKind extends BaseKind
{
    /** @var array<string, bool> in-file duplicate keys */
    private array $seen = [];

    /** @var array<string, list<array{id: string, name: string, dob: string}>> existing patients by phone bidx */
    private array $byPhone = [];

    /** @var list<string> */
    public array $createdIds = [];

    public function key(): string
    {
        return 'patients';
    }

    public function label(): string
    {
        return 'Patients';
    }

    public function permission(): string
    {
        return 'patients.import';
    }

    public function entity(): string
    {
        return 'patient';
    }

    public function fields(): array
    {
        return [
            'name' => ['label' => 'Name', 'required' => true, 'aliases' => ['patient_name', 'full_name', 'patient', 'name_of_patient'], 'hint' => 'Required'],
            'sex' => ['label' => 'Sex', 'required' => false, 'aliases' => ['gender', 'sex_m_f'], 'hint' => 'male / female / other (M, F also accepted)'],
            'dob' => ['label' => 'Date of birth', 'required' => false, 'aliases' => ['date_of_birth', 'birth_date', 'birthdate', 'd_o_b'], 'hint' => 'Day first: 31/12/1985 or 1985-12-31. Give this or Age'],
            'age' => ['label' => 'Age (years)', 'required' => false, 'aliases' => ['age_years', 'patient_age'], 'hint' => 'Used when there is no date of birth; the date is then marked as estimated'],
            'phone' => ['label' => 'Phone', 'required' => false, 'aliases' => ['mobile', 'mobile_no', 'phone_no', 'contact', 'cell', 'telephone'], 'hint' => 'Patients with the same phone are linked into one household'],
            'cnic' => ['label' => 'CNIC', 'required' => false, 'aliases' => ['cnic_no', 'nic', 'id_card', 'national_id'], 'hint' => '13 digits, with or without dashes'],
            'email' => ['label' => 'E-mail', 'required' => false, 'aliases' => ['email_address', 'e_mail'], 'hint' => ''],
            'address' => ['label' => 'Address', 'required' => false, 'aliases' => ['street', 'residence'], 'hint' => ''],
            'city' => ['label' => 'City', 'required' => false, 'aliases' => ['town'], 'hint' => ''],
            'old_mrn' => ['label' => 'Old MRN', 'required' => false, 'aliases' => ['mrn', 'old_id', 'patient_id', 'reg_no', 'registration_no', 'old_mr_no', 'external_id'], 'hint' => 'Kept as the external id (finds the patient again; makes re-imports safe)'],
            'registered_at' => ['label' => 'Registered date', 'required' => false, 'aliases' => ['registered', 'registered_on', 'registration', 'registered_date', 'registration_date', 'reg_date', 'created_at', 'date_registered'], 'hint' => 'Becomes the patient\'s created date'],
            'guardian_name' => ['label' => 'Guardian name', 'required' => false, 'aliases' => ['guardian', 'father_name', 'husband_name', 'parent'], 'hint' => ''],
            'blood_group' => ['label' => 'Blood group', 'required' => false, 'aliases' => ['blood', 'bloodgroup'], 'hint' => 'A+, A-, B+, B-, AB+, AB-, O+, O-'],
        ];
    }

    public function template(): array
    {
        return [
            ['name', 'sex', 'dob', 'age', 'phone', 'cnic', 'email', 'address', 'city', 'old_mrn', 'registered_at', 'guardian_name', 'blood_group'],
            ['Ayesha Khan', 'female', '14/03/1991', '', '0300-1234567', '35202-1234567-1', 'ayesha@example.com', 'House 12, Street 4', 'Lahore', 'OLD-1001', '02/01/2019', '', 'B+'],
            ['Bilal Ahmed', 'male', '', '34', '0300-1234567', '', '', 'House 12, Street 4', 'Lahore', 'OLD-1002', '15/06/2020', '', ''],
        ];
    }

    public function prepare(ImportContext $ctx): void
    {
        $this->seen = [];
        $this->byPhone = [];
        $this->createdIds = [];
    }

    public function validate(array $row, int $line, ImportContext $ctx): RowResult
    {
        $r = new RowResult($line);

        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $row['name']));
        if ($name === '') {
            $r->error('Name is empty.');
        } elseif (mb_strlen($name) > 200) {
            $r->error('Name is longer than 200 characters.');
        }

        $sex = null;
        $raw = mb_strtolower((string) ($row['sex'] ?? ''));
        if ($raw === '') {
            $sex = 'other';
            $r->warnings[] = 'No sex given: stored as "other".';
        } elseif (in_array($raw, ['male', 'm', 'man', 'boy'], true)) {
            $sex = 'male';
        } elseif (in_array($raw, ['female', 'f', 'woman', 'girl'], true)) {
            $sex = 'female';
        } elseif (in_array($raw, ['other', 'o', 'transgender', 'khusra', 't'], true)) {
            $sex = 'other';
        } else {
            $r->error("Sex \"{$row['sex']}\" is not male, female or other.");
        }

        $dob = null;
        $estimated = false;
        if (($row['dob'] ?? null) !== null) {
            $dob = BaseKind::date($row['dob']);
            if ($dob === null) {
                $r->error("Date of birth \"{$row['dob']}\" is not a date (use day first, e.g. 31/12/1985).");
            } elseif ($dob > now()->addDay()->toDateString()) {
                $r->error('Date of birth is in the future.');
            } elseif ($dob < '1900-01-01') {
                $r->error('Date of birth is before 1900.');
            }
        } elseif (($row['age'] ?? null) !== null) {
            if (! preg_match('/^\d{1,3}$/', (string) $row['age']) || (int) $row['age'] > 120) {
                $r->error("Age \"{$row['age']}\" is not a whole number of years between 0 and 120.");
            } else {
                $dob = now()->subYears((int) $row['age'])->toDateString();
                $estimated = true;
            }
        } else {
            $r->error('Needs a date of birth or an age.');
        }

        $cnic = null;
        if (($row['cnic'] ?? null) !== null) {
            $digits = preg_replace('/\D+/', '', (string) $row['cnic']);
            if (strlen((string) $digits) !== 13) {
                $r->error("CNIC \"{$row['cnic']}\" does not have 13 digits.");
            } else {
                $cnic = substr($digits, 0, 5).'-'.substr($digits, 5, 7).'-'.substr($digits, 12, 1);
            }
        }

        $phone = null;
        if (($row['phone'] ?? null) !== null) {
            $digits = (string) preg_replace('/\D+/', '', (string) $row['phone']);
            if (strlen($digits) < 7 || strlen($digits) > 15) {
                $r->error("Phone \"{$row['phone']}\" does not look like a phone number.");
            } else {
                $phone = mb_substr((string) $row['phone'], 0, 30);
            }
        }

        $email = null;
        if (($row['email'] ?? null) !== null) {
            if (! filter_var($row['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($row['email']) > 190) {
                $r->error("E-mail \"{$row['email']}\" is not valid.");
            } else {
                $email = $row['email'];
            }
        }

        $blood = null;
        if (($row['blood_group'] ?? null) !== null) {
            $b = strtoupper(str_replace(' ', '', (string) $row['blood_group']));
            if (in_array($b, ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'], true)) {
                $blood = $b;
            } else {
                $r->warnings[] = "Blood group \"{$row['blood_group']}\" ignored.";
            }
        }

        $registered = null;
        if (($row['registered_at'] ?? null) !== null) {
            $registered = BaseKind::date($row['registered_at']);
            if ($registered === null) {
                $r->warnings[] = "Registered date \"{$row['registered_at']}\" ignored (not a date); the import date is used.";
            } elseif ($registered > now()->toDateString()) {
                $registered = null;
                $r->warnings[] = 'Registered date is in the future; the import date is used.';
            }
        }

        $old = ($row['old_mrn'] ?? null) === null ? null : mb_substr((string) $row['old_mrn'], 0, 150);
        $r->externalId = $old ?? ($name !== '' && $dob !== null ? 'row:'.sha1(mb_strtolower($name).'|'.$dob.'|'.preg_replace('/\D+/', '', (string) $phone)) : null);
        $r->summary = trim($name.' · '.($sex ?? '?').' · '.($dob ?? '?').($phone ? ' · '.$phone : ''));
        $r->data = ['name' => $name, 'sex' => $sex, 'dob' => $dob, 'dob_is_estimated' => $estimated, 'cnic' => $cnic, 'phone' => $phone, 'email' => $email, 'address' => $row['address'] ?? null,
            'city' => isset($row['city']) ? mb_substr($row['city'], 0, 100) : null, 'guardian_name' => isset($row['guardian_name']) ? mb_substr($row['guardian_name'], 0, 150) : null, 'blood_group' => $blood, 'registered_at' => $registered, 'old_mrn' => $old];

        if ($r->errors !== []) {
            $r->status = 'error';

            return $r;
        }

        // already imported by an earlier run (same external id)?
        if ($r->externalId !== null) {
            $prior = DB::table('import_external_ids')->where('company_id', $ctx->companyId)->where('entity', 'patient')->where('external_id', $r->externalId)->value('entity_id');
            if ($prior !== null) {
                $r->status = 'already_imported';
                $r->existingId = (string) $prior;

                return $r;
            }
        }

        // the same person: same phone + same name + same birth date (estimated ones within the tolerance), in the database or earlier in the file
        $key = ($phone === null ? '-' : (substr((string) preg_replace('/\D+/', '', $phone), -10))).'|'.mb_strtolower($name).'|'.$dob;
        if (isset($this->seen[$key])) {
            $r->status = 'duplicate';
            $r->warnings[] = 'Same phone, name and date of birth as an earlier row of this file.';

            return $r;
        }
        $this->seen[$key] = true;

        if (($existing = $this->findExisting($ctx, $phone, $name, $dob, $estimated)) !== null) {
            $r->status = 'duplicate';
            $r->existingId = $existing;
            $r->warnings[] = 'Already registered (same phone, name and date of birth).';
        }

        return $r;
    }

    private function findExisting(ImportContext $ctx, ?string $phone, string $name, string $dob, bool $estimated): ?string
    {
        $tol = $estimated ? (int) config('import.duplicate_dob_tolerance_days', 400) : 0;
        $candidates = Patient::query()->where('company_id', $ctx->companyId)
            ->when($phone !== null, fn ($q) => $q->whereBlind('phone', $phone, $ctx->companyId), fn ($q) => $q->whereNull('phone_bidx'))
            ->whereBetween('dob', [Carbon::parse($dob)->subDays($tol)->toDateString(), Carbon::parse($dob)->addDays($tol)->toDateString()])
            ->get(['id', 'name']);

        foreach ($candidates as $c) {
            if (mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $c->name))) === mb_strtolower($name)) {
                return $c->id;
            }
        }

        return null;
    }

    public function commit(RowResult $row, ImportContext $ctx): string
    {
        $d = $row->data;
        $attrs = [
            'name' => $d['name'], 'sex' => $d['sex'], 'dob' => $d['dob'], 'dob_is_estimated' => $d['dob_is_estimated'], 'cnic' => $d['cnic'], 'phone' => $d['phone'], 'email' => $d['email'],
            'address' => $d['address'], 'city' => $d['city'], 'guardian_name' => $d['guardian_name'], 'blood_group' => $d['blood_group'],
            'mrn' => app(NumberSequenceService::class)->next('patient_mrn', null, null, $ctx->companyId), 'registered_branch_id' => $ctx->branchId,
            'created_by' => $ctx->user?->company_id === $ctx->companyId ? $ctx->user?->getKey() : null,
        ];
        if ($d['registered_at'] !== null) {
            $attrs['created_at'] = Carbon::parse($d['registered_at'])->startOfDay();
            $attrs['updated_at'] = $attrs['created_at'];
        }

        $patient = Patient::create($attrs); // encrypts PII, fills the blind indexes, joins the household of the phone
        $this->createdIds[] = $patient->id;

        return $patient->id;
    }

    public function finish(array $rows, ImportContext $ctx): array
    {
        if ($this->createdIds === []) {
            return ['households_linked' => 0];
        }
        // patients created by this run that now share a household with at least one other patient
        $linked = (int) DB::table('patients as p')->forCompany()->whereIn('p.id', $this->createdIds)->whereNotNull('p.household_id')
            ->whereRaw('(SELECT count(*) FROM patients q WHERE q.household_id = p.household_id) > 1')->count();

        return ['households_linked' => $linked, 'households_total' => Household::query()->where('company_id', $ctx->companyId)->count()];
    }
}
