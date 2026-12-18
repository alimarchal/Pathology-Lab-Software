<?php

namespace App\Services\Analyzer;

use App\Models\Catalog\AnalyzerProfile;
use App\Models\Inventory\Instrument;
use App\Services\Lab\LabAudit;
use App\Support\Analyzer\ProfileCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Seeds the generic instrument profiles of a company (create-if-missing, never overwrites edits) and applies a profile to an instrument. */
class ProfileService
{
    public function __construct(private LabAudit $audit) {}

    /** @return int number of profiles created */
    public function seedCompany(string $companyId): int
    {
        $created = 0;
        $now = now();
        foreach (ProfileCatalog::all() as $p) {
            // a profile the lab deleted stays deleted: look at soft-deleted rows too
            if (DB::table('analyzer_profiles')->where('company_id', $companyId)->whereRaw('lower(code) = ?', [strtolower($p['code'])])->exists()) {
                continue;
            }
            $id = Str::uuid7()->toString();
            DB::table('analyzer_profiles')->insert([
                'id' => $id, 'company_id' => $companyId, 'code' => $p['code'], 'name' => $p['name'], 'family' => $p['family'], 'protocol' => $p['protocol'], 'image_kind' => $p['image_kind'] ?? null,
                'description' => $p['description'], 'verify_note' => ProfileCatalog::VERIFY, 'is_system' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $rows = [];
            $row = fn (array $r) => $r + ['id' => Str::uuid7()->toString(), 'company_id' => $companyId, 'profile_id' => $id, 'parameter_code' => null, 'test_code' => null, 'image_kind' => null, 'multiplier' => 1, 'created_at' => $now, 'updated_at' => $now];
            foreach ($p['maps'] ?? [] as $i => [$code, $param, $test, $mult, $label]) {
                $rows[] = $row(['analyzer_code' => $code, 'parameter_code' => $param, 'test_code' => $test, 'multiplier' => $mult, 'label' => $label, 'sort_order' => $i]);
            }
            foreach ($p['images'] ?? [] as $j => [$code, $kind, $label]) {
                $rows[] = $row(['analyzer_code' => $code, 'image_kind' => $kind, 'label' => $label, 'sort_order' => 1000 + $j]);
            }
            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table('analyzer_profile_maps')->insert($chunk);
            }
            $created++;
            if (in_array($p['family'], ['haematology_5part', 'haematology_3part'], true)) {
                // the full CBC prints its histograms by default (the lab can switch it off per test); every other test starts with no pictures on the report
                DB::table('tests')->where('company_id', $companyId)->where('code', 'CBC')->whereNull('deleted_at')->update(['print_analyzer_images' => true, 'updated_at' => $now]);
            }
        }

        return $created;
    }

    /**
     * Copy the profile's parameter codes into the instrument's own code map (analyzer_test_maps) and remember the profile (image codes are read live).
     * Existing maps are kept; nothing is deleted. The lab then edits the instrument's map as needed.
     *
     * @return array{mapped: int, kept: int, missing: list<string>}
     */
    public function apply(Instrument $instrument, AnalyzerProfile $profile): array
    {
        return DB::transaction(function () use ($instrument, $profile) {
            $company = (string) $instrument->company_id;
            $maps = DB::table('analyzer_profile_maps')->forCompany()->where('profile_id', $profile->id)->whereNotNull('parameter_code')->orderBy('sort_order')->get();
            $existingCodes = DB::table('analyzer_test_maps')->forCompany()->where('instrument_id', $instrument->id)->pluck('parameter_id', 'analyzer_code')->mapWithKeys(fn ($v, $k) => [mb_strtoupper($k) => $v]);
            $usedParams = $existingCodes->values()->flip();
            $mapped = 0;
            $kept = 0;
            $missing = [];

            foreach ($maps as $m) {
                if ($existingCodes->has(mb_strtoupper($m->analyzer_code))) {
                    $kept++;

                    continue;
                }
                $pid = $this->resolveParameter($company, (string) $m->parameter_code, $m->test_code);
                if ($pid === null) {
                    $missing[] = $m->analyzer_code.' → '.$m->parameter_code;

                    continue;
                }
                if ($usedParams->has($pid)) { // one analyzer code per parameter per instrument
                    $kept++;

                    continue;
                }
                DB::table('analyzer_test_maps')->insert([
                    'id' => Str::uuid7()->toString(), 'company_id' => $company, 'instrument_id' => $instrument->id, 'parameter_id' => $pid, 'analyzer_code' => $m->analyzer_code,
                    'multiplier' => $m->multiplier, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $usedParams[$pid] = true;
                $mapped++;
            }

            $instrument->forceFill(['profile_id' => $profile->id] + ($instrument->interface_type === 'none' ? ['interface_type' => $profile->protocol] : []) + ($profile->image_kind !== null ? ['image_kind' => $profile->image_kind] : []))->save();
            $this->audit->custom($company, $instrument->branch_id, 'instrument_profile_applied', 'instrument', $instrument->id, null, ['profile' => $profile->code, 'mapped' => $mapped, 'kept' => $kept, 'missing' => count($missing)]);

            return ['mapped' => $mapped, 'kept' => $kept, 'missing' => $missing];
        });
    }

    /** parameter codes the data audit renamed to end a code collision; older profile rows still carry the old code ("TEST|OLD" => new) */
    private const RENAMED_CODES = ['CBC|PCT' => 'PLTCRIT', 'PT|PTT' => 'PT-PAT'];

    private function resolveParameter(string $company, string $code, ?string $testCode): ?string
    {
        $code = self::RENAMED_CODES[strtoupper((string) $testCode).'|'.strtoupper($code)] ?? $code;
        $rows = DB::table('test_parameters as tp')->join('tests as t', 't.id', '=', 'tp.test_id')->where('tp.company_id', $company)->where('tp.kind', 'parameter')
            ->whereNull('tp.deleted_at')->whereNull('t.deleted_at')->whereRaw('lower(tp.code) = ?', [mb_strtolower($code)])->orderBy('t.code')->get(['tp.id', 't.code as test_code']);
        if ($rows->isEmpty()) {
            return null;
        }
        $preferred = $testCode === null ? null : $rows->first(fn ($r) => strcasecmp($r->test_code, $testCode) === 0);

        return ($preferred ?? $rows->first())->id;
    }
}
