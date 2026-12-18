<?php

namespace App\Services\Ops\Import\Kinds;

use App\Models\Party\Referrer;
use App\Services\Ops\Import\ImportContext;
use App\Services\Ops\Import\RowResult;
use Illuminate\Support\Facades\DB;

/** Referring doctors and centres (hospital, clinic, agent). Duplicates: the same code, or the same name and phone. */
class ReferrersKind extends BaseKind
{
    /** @var array<string, bool> */
    private array $seen = [];

    private int $generated = 0;

    public function key(): string
    {
        return 'referrers';
    }

    public function label(): string
    {
        return 'Referring doctors and centres';
    }

    public function permission(): string
    {
        return 'referrers.import';
    }

    public function entity(): string
    {
        return 'referrer';
    }

    public function fields(): array
    {
        return [
            'name' => ['label' => 'Name', 'required' => true, 'aliases' => ['doctor_name', 'referrer', 'referrer_name', 'dr_name', 'centre_name', 'center_name', 'hospital_name'], 'hint' => 'Required'],
            'code' => ['label' => 'Code', 'required' => false, 'aliases' => ['referrer_code', 'doctor_code', 'dr_code', 'old_code', 'old_id', 'id'], 'hint' => 'Your short code; generated (REF-000001...) when empty. Also the external id'],
            'kind' => ['label' => 'Type', 'required' => false, 'aliases' => ['type', 'referrer_type', 'category'], 'hint' => 'doctor, hospital, clinic or agent (default doctor)'],
            'specialization' => ['label' => 'Specialization', 'required' => false, 'aliases' => ['speciality', 'specialty'], 'hint' => ''],
            'qualification' => ['label' => 'Qualification', 'required' => false, 'aliases' => ['degree', 'qualifications'], 'hint' => ''],
            'pmdc_no' => ['label' => 'PMDC no.', 'required' => false, 'aliases' => ['pmdc', 'pmdc_number', 'registration_no'], 'hint' => ''],
            'phone' => ['label' => 'Phone', 'required' => false, 'aliases' => ['mobile', 'contact', 'phone_no', 'cell'], 'hint' => ''],
            'email' => ['label' => 'E-mail', 'required' => false, 'aliases' => ['email_address', 'e_mail'], 'hint' => ''],
            'address' => ['label' => 'Address', 'required' => false, 'aliases' => ['clinic_address', 'location'], 'hint' => ''],
        ];
    }

    public function template(): array
    {
        return [
            ['code', 'name', 'type', 'specialization', 'qualification', 'pmdc_no', 'phone', 'email', 'address'],
            ['DR-0001', 'Dr. Sana Malik', 'doctor', 'Physician', 'MBBS, FCPS', '12345-P', '0321-5551234', 'sana@example.com', 'Clinic 3, Main Boulevard'],
            ['', 'City Care Hospital', 'hospital', '', '', '', '042-35551234', '', 'Gulberg, Lahore'],
        ];
    }

    public function prepare(ImportContext $ctx): void
    {
        $this->seen = [];
        $this->generated = 0;
    }

    public function validate(array $row, int $line, ImportContext $ctx): RowResult
    {
        $r = new RowResult($line);
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $row['name']));
        if ($name === '' || mb_strlen($name) > 200) {
            $r->error($name === '' ? 'Name is empty.' : 'Name is longer than 200 characters.');
        }

        $kind = mb_strtolower((string) ($row['kind'] ?? 'doctor'));
        $kind = ['dr' => 'doctor', 'physician' => 'doctor', 'centre' => 'clinic', 'center' => 'clinic', 'lab' => 'clinic', 'laboratory' => 'clinic'][$kind] ?? $kind;
        if (! in_array($kind, ['doctor', 'hospital', 'clinic', 'agent'], true)) {
            $r->error("Type \"{$row['kind']}\" is not doctor, hospital, clinic or agent.");
        }

        $code = isset($row['code']) ? mb_substr(trim($row['code']), 0, 30) : null;
        if (isset($row['code']) && mb_strlen(trim($row['code'])) > 30) {
            $r->error('Code is longer than 30 characters.');
        }
        $email = $row['email'] ?? null;
        if ($email !== null && (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190)) {
            $r->error("E-mail \"{$email}\" is not valid.");
        }

        $phoneDigits = isset($row['phone']) ? substr((string) preg_replace('/\D+/', '', $row['phone']), -10) : '';
        $r->externalId = $code ?? ($name !== '' ? 'row:'.sha1(mb_strtolower($name).'|'.$phoneDigits) : null);
        $r->summary = trim($name.' · '.$kind.($code ? ' · '.$code : ''));
        $r->data = ['code' => $code, 'name' => $name, 'kind' => $kind, 'specialization' => isset($row['specialization']) ? mb_substr($row['specialization'], 0, 120) : null,
            'qualification' => isset($row['qualification']) ? mb_substr($row['qualification'], 0, 150) : null, 'pmdc_no' => isset($row['pmdc_no']) ? mb_substr($row['pmdc_no'], 0, 40) : null,
            'phone' => isset($row['phone']) ? mb_substr($row['phone'], 0, 30) : null, 'email' => $email, 'address' => $row['address'] ?? null];

        if ($r->errors !== []) {
            return $r;
        }

        if ($r->externalId !== null) {
            $prior = DB::table('import_external_ids')->where('company_id', $ctx->companyId)->where('entity', 'referrer')->where('external_id', $r->externalId)->value('entity_id');
            if ($prior !== null) {
                $r->status = 'already_imported';
                $r->existingId = (string) $prior;

                return $r;
            }
        }

        $key = $code !== null ? 'c|'.mb_strtolower($code) : 'n|'.mb_strtolower($name).'|'.$phoneDigits;
        if (isset($this->seen[$key])) {
            $r->status = 'duplicate';
            $r->warnings[] = 'Same code (or same name and phone) as an earlier row of this file.';

            return $r;
        }
        $this->seen[$key] = true;

        $q = Referrer::query()->where('company_id', $ctx->companyId);
        $existing = $code !== null
            ? (clone $q)->whereRaw('lower(code) = ?', [mb_strtolower($code)])->value('id')
            : null;
        $existing ??= (clone $q)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->get(['id', 'phone'])
            ->first(fn ($x) => substr((string) preg_replace('/\D+/', '', (string) $x->phone), -10) === $phoneDigits)?->id;
        if ($existing !== null) {
            $r->status = 'duplicate';
            $r->existingId = $existing;
            $r->warnings[] = 'Already in your referrer list (same code, or same name and phone).';
        }

        return $r;
    }

    public function commit(RowResult $row, ImportContext $ctx): string
    {
        $d = $row->data;
        $code = $d['code'] ?? $this->nextCode($ctx->companyId);
        $ref = Referrer::create(['code' => $code, 'name' => $d['name'], 'kind' => $d['kind'], 'specialization' => $d['specialization'], 'qualification' => $d['qualification'],
            'pmdc_no' => $d['pmdc_no'], 'phone' => $d['phone'], 'email' => $d['email'], 'address' => $d['address']]);

        return $ref->id;
    }

    private function nextCode(string $companyId): string
    {
        do {
            $code = 'REF-'.str_pad((string) (DB::table('referrers')->where('company_id', $companyId)->count() + 1 + $this->generated++), 6, '0', STR_PAD_LEFT);
        } while (DB::table('referrers')->where('company_id', $companyId)->whereRaw('lower(code) = ?', [strtolower($code)])->exists());

        return $code;
    }
}
