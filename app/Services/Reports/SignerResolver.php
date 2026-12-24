<?php

namespace App\Services\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Signature block data: frozen report_signers rows for released reports, live user_signatures profiles for previews. */
class SignerResolver
{
    public function __construct(private readonly ReportStorage $storage, private readonly DigitalSignature $stamps, private readonly ReportSignatories $signatories) {}

    /** @return list<array<string, mixed>> */
    public function forReport(string $companyId, string $reportId, string $tz = 'UTC'): array
    {
        $rows = DB::select(
            'SELECT signer_name, qualification, designation, registration_no, signature_disk, signature_path, signed_at, stamped, stamp_ref
             FROM report_signers WHERE company_id = ? AND report_id = ? AND printed ORDER BY sort_order, signed_at LIMIT 5',
            [$companyId, $reportId],
        );

        return array_map(fn ($r) => $this->shape($r->signer_name, $r->qualification, $r->designation, $r->registration_no, $r->stamped ? $r->signature_disk : null, $r->stamped ? $r->signature_path : null, $r->signed_at, $tz, (bool) $r->stamped, $r->stamp_ref), $rows);
    }

    /** Approvers the lab does not print as a signature: named in the line under the signatures, so a report always says who approved it. @return list<string> */
    public function unprintedApprovers(string $companyId, string $reportId): array
    {
        return DB::table('report_signers')->where('company_id', $companyId)->where('report_id', $reportId)->where('printed', false)->orderBy('sort_order')->limit(5)->pluck('signer_name')->all();
    }

    /**
     * Preview of results that are not issued yet: the places the lab switched on, else the approvers.
     *
     * @param  list<string>  $userIds  the approvers
     * @return list<array<string, mixed>>
     */
    public function forUsers(string $companyId, array $userIds, string $tz = 'UTC'): array
    {
        if ($userIds === []) {
            return [];
        }

        $chosen = $this->signatories->chosen($companyId);
        $rows = $chosen !== [] ? $chosen : DB::select(
            'SELECT display_name, qualification, designation, registration_body, registration_no, signature_disk, signature_path, user_id, is_active, auto_sign_enabled, consent_at, consent_user_id
             FROM user_signatures WHERE company_id = ? AND is_active AND deleted_at IS NULL AND user_id IN ('.implode(',', array_fill(0, count($userIds), '?')).')
             ORDER BY display_name LIMIT 5',
            [$companyId, ...$userIds],
        );

        // preview of approved-but-not-yet-issued results: same rule as the issued report (the stamp only for a consenting approver)
        $labAllows = $this->stamps->labAllows($companyId);

        return array_map(function ($r) use ($tz, $labAllows, $userIds) {
            $stamp = in_array($r->user_id, $userIds, true) && $this->stamps->canStamp($r, $labAllows);

            return $this->shape(
                $r->display_name, $r->qualification, $r->designation,
                $r->registration_no ? trim(($r->registration_body ?: 'Reg.').' No. '.$r->registration_no) : null,
                $stamp ? $r->signature_disk : null, $stamp ? $r->signature_path : null, null, $tz, $stamp, $stamp ? 'PREVIEW' : null,
            );
        }, $rows);
    }

    /** @return array<string, mixed> */
    private function shape(string $name, ?string $qualification, ?string $designation, ?string $registration, ?string $disk, ?string $path, mixed $signedAt, string $tz, bool $stamped = false, ?string $ref = null): array
    {
        return [
            'name' => $name, 'qualification' => $qualification, 'designation' => $designation,
            'registration' => $registration !== null && $registration !== '' && ! preg_match('/Reg|No\./i', $registration) ? 'Reg. No. '.$registration : $registration,
            'signature' => $stamped ? $this->storage->dataUri($disk, $path, 360, 160) : null,
            'stamped' => $stamped, 'ref' => $stamped ? $ref : null,
            'signed_at' => $signedAt === null ? null : CarbonImmutable::parse($signedAt)->setTimezone($tz)->format('d-M-Y H:i'),
        ];
    }
}
