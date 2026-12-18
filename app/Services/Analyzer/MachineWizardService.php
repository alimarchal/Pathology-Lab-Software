<?php

namespace App\Services\Analyzer;

use App\Models\Catalog\AnalyzerMachineModel;
use App\Models\Catalog\AnalyzerProfile;
use App\Models\Inventory\Instrument;
use App\Services\Lab\LabAudit;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** "Add machine": library model -> company profile + instrument + the instrument's own code map, in one transaction. */
class MachineWizardService
{
    public function __construct(private ProfileService $profiles, private LabAudit $audit, private CurrentTenant $tenant) {}

    /**
     * @param  array{code: string, name: string, branch_id: string, department_id?: ?string, machine_ip?: ?string, serial_no?: ?string}  $in
     * @return array{instrument: Instrument, profile: AnalyzerProfile, applied: array{mapped: int, kept: int, missing: list<string>}, units: array{converted: int, unchanged: list<string>}}
     */
    public function create(AnalyzerMachineModel $model, array $in, string $companyId): array
    {
        $tcp = $model->has_results && in_array($model->interface_type, ['hl7', 'astm'], true);
        for ($attempt = 0; ; $attempt++) {
            try {
                return DB::transaction(fn () => $this->build($model, $in, $companyId, $tcp ? $this->freePort($attempt) : null));
            } catch (UniqueConstraintViolationException $e) {
                if (! $tcp || $attempt >= 4 || ! str_contains($e->getMessage(), 'instruments_tcp_port_uq')) {
                    throw $e;
                }
            }
        }
    }

    /** @return array{instrument: Instrument, profile: AnalyzerProfile, applied: array{mapped: int, kept: int, missing: list<string>}} */
    private function build(AnalyzerMachineModel $model, array $in, string $companyId, ?int $port): array
    {
        $kind = $model->images[0][1] ?? null;
        $instrument = $this->tenant->runAs($companyId, $in['branch_id'], fn () => Instrument::query()->create([
            'code' => strtoupper($in['code']), 'name' => $in['name'], 'department_id' => $in['department_id'] ?? null, 'manufacturer' => $model->vendor, 'model' => $model->model, 'serial_no' => $in['serial_no'] ?? null,
            'interface_type' => $model->has_results || $model->images !== [] ? $model->interface_type : 'none', 'analyzer_mode' => 'manual_only', 'analyzer_mode_changed_at' => now(), 'tcp_port' => $port,
            'tcp_allowed_ips' => $port !== null ? ($in['machine_ip'] ?? null) : null, 'image_kind' => in_array($model->family, ['ecg', 'ultrasound', 'microscope'], true) ? $kind : null,
        ]));

        $profile = $this->profileFor($model, $companyId);
        $applied = $model->has_results || $model->images !== [] ? $this->profiles->apply($instrument, $profile) : ['mapped' => 0, 'kept' => 0, 'missing' => []];
        $units = ($in['unit_system'] ?? 'catalog') === 'si' ? $this->applySiUnits($instrument) : ['converted' => 0, 'unchanged' => []];
        $this->audit->custom($companyId, $instrument->branch_id, 'instrument_created_from_library', 'instrument', $instrument->id, null, ['model' => $model->key, 'port' => $port, 'mapped' => $applied['mapped'], 'missing' => count($applied['missing']), 'unit_system' => $in['unit_system'] ?? 'catalog', 'unit_converted' => $units['converted']]);

        return ['instrument' => $instrument->refresh(), 'profile' => $profile, 'applied' => $applied, 'units' => $units];
    }

    /**
     * The machine reports SI units: multiply by 1 / factor from the company's unit_conversions (SI = conventional x factor), so the stored value is in the
     * catalog's unit. Parameters without a conversion keep x1 (enzymes in U/L, counts, ratios) and are listed so the lab can check them.
     *
     * @return array{converted: int, unchanged: list<string>}
     */
    private function applySiUnits(Instrument $i): array
    {
        $rows = DB::table('analyzer_test_maps as m')->join('test_parameters as tp', 'tp.id', '=', 'm.parameter_id')
            ->leftJoin('unit_conversions as uc', function ($j) {
                $j->on('uc.company_id', '=', 'tp.company_id')->whereRaw('lower(uc.analyte_code) = lower(tp.code)')->on('uc.conventional_unit_id', '=', 'tp.unit_id')->whereNull('uc.deleted_at');
            })->where('m.instrument_id', $i->id)->get(['m.id', 'm.multiplier', 'm.analyzer_code', 'uc.factor', 'uc.offset_value']);
        $converted = 0;
        $unchanged = [];
        foreach ($rows as $r) {
            if ($r->factor === null || (float) $r->offset_value !== 0.0) {
                $unchanged[] = $r->analyzer_code;

                continue;
            }
            DB::table('analyzer_test_maps')->forCompany()->where('id', $r->id)->update(['multiplier' => round((float) $r->multiplier / (float) $r->factor, 6), 'updated_at' => now()]);
            $converted++;
        }

        return ['converted' => $converted, 'unchanged' => $unchanged];
    }

    /** The company's own editable copy of the model's map (created once per model; later edits by the lab are kept). */
    public function profileFor(AnalyzerMachineModel $model, string $companyId): AnalyzerProfile
    {
        $code = 'LIB-'.strtoupper(substr(preg_replace('/[^a-z0-9]/i', '', $model->key) ?: 'M', 0, 26)).'-'.substr(hash('crc32b', $model->key), 0, 8);
        $existing = AnalyzerProfile::query()->whereRaw('lower(code) = ?', [strtolower($code)])->first();
        if ($existing) {
            return $existing;
        }

        $now = now();
        $id = Str::uuid7()->toString();
        DB::table('analyzer_profiles')->insert([
            'id' => $id, 'company_id' => $companyId, 'code' => $code, 'name' => mb_substr($model->vendor.' '.$model->model, 0, 150), 'family' => $model->family, 'protocol' => $model->interface_type, 'image_kind' => $model->images[0][1] ?? null,
            'description' => 'From the machine library ('.$model->category.', '.$model->transport.'). '.($model->notes ?? ''), 'verify_note' => (string) $model->verify_note, 'is_system' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $rows = [];
        $seen = [];
        $base = ['company_id' => $companyId, 'profile_id' => $id, 'parameter_code' => null, 'test_code' => null, 'image_kind' => null, 'multiplier' => 1, 'created_at' => $now, 'updated_at' => $now];
        foreach ($model->code_map as $i => [$c, $param, $test, $mult, $label]) {
            if (isset($seen[strtoupper($c)])) {
                continue;
            }
            $seen[strtoupper($c)] = true;
            $rows[] = ['id' => Str::uuid7()->toString(), 'analyzer_code' => $c, 'parameter_code' => $param, 'test_code' => $test, 'multiplier' => $mult, 'label' => $label, 'sort_order' => $i] + $base;
        }
        foreach ($model->images as $j => [$c, $kind, $label]) {
            if (! isset($seen[strtoupper($c)])) {
                $rows[] = ['id' => Str::uuid7()->toString(), 'analyzer_code' => $c, 'image_kind' => $kind, 'label' => $label, 'sort_order' => 1000 + $j] + $base;
            }
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('analyzer_profile_maps')->insert($chunk);
        }

        return AnalyzerProfile::query()->findOrFail($id);
    }

    /** Lowest unused listener port from the start of the range (global: a port belongs to one instrument on this server). */
    private function freePort(int $attempt): int
    {
        $used = DB::table('instruments')->forCompany()->whereNotNull('tcp_port')->whereNull('deleted_at')->pluck('tcp_port')->map(fn ($p) => (int) $p)->flip();
        $port = (int) config('analyzer.library_port_start', 5100);
        while ($used->has($port)) {
            $port++;
        }

        return min(65535, $port + $attempt);
    }
}
