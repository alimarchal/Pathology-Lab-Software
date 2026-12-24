<?php

namespace App\Services\Reports;

use App\Models\Platform\Setting;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/**
 * The signature places under a report: up to three signature profiles the lab picked, each one on or off (company-wide setting).
 * Only the places that are on print, in this order. With none on, the people who approved the results print, as before.
 * Being picked never applies anybody's signature image: that still needs the person's own consent AND approval (DigitalSignature::canStamp).
 */
class ReportSignatories
{
    public const SETTING_KEY = 'reports.signatories';

    public const MAX = 3;

    public function __construct(private readonly ReportAudit $audit) {}

    /** @return list<array{signature_id: string, active: bool}> as stored; a deleted profile drops out */
    public function slots(string $companyId): array
    {
        $v = DB::table('settings')->where('company_id', $companyId)->where('key', self::SETTING_KEY)->whereNull('branch_id')->value('value');
        $v = is_string($v) ? json_decode($v, true) : $v;
        $slots = array_values(array_filter(is_array($v) ? $v : [], fn ($s) => is_array($s) && is_string($s['signature_id'] ?? null)));

        if ($slots === []) {
            return [];
        }

        $known = DB::table('user_signatures')->where('company_id', $companyId)->whereNull('deleted_at')->whereIn('id', array_column($slots, 'signature_id'))->pluck('id')->flip();

        return array_slice(array_values(array_map(
            fn (array $s) => ['signature_id' => $s['signature_id'], 'active' => (bool) ($s['active'] ?? false)],
            array_filter($slots, fn (array $s) => $known->has($s['signature_id'])),
        )), 0, self::MAX);
    }

    /** @param  list<array{signature_id: string, active: bool}>  $slots */
    public function save(string $companyId, array $slots): void
    {
        $old = $this->slots($companyId);
        $new = array_slice(array_map(fn (array $s) => ['signature_id' => (string) $s['signature_id'], 'active' => (bool) $s['active']], array_values($slots)), 0, self::MAX);
        app(CurrentTenant::class)->runAs($companyId, null, fn () => Setting::put('reports', self::SETTING_KEY, $new));
        $this->audit->custom($companyId, null, 'report_signatories_changed', 'settings', $companyId, ['slots' => $old], ['slots' => $new]);
    }

    /** @return list<object> active user_signatures rows of the places that are on, in print order */
    public function chosen(string $companyId): array
    {
        $ids = array_column(array_filter($this->slots($companyId), fn (array $s) => $s['active']), 'signature_id');

        if ($ids === []) {
            return [];
        }

        $rows = DB::table('user_signatures')->where('company_id', $companyId)->where('is_active', true)->whereNull('deleted_at')->whereIn('id', $ids)->get()->keyBy('id');

        return array_values(array_filter(array_map(fn (string $id) => $rows->get($id), $ids)));
    }
}
