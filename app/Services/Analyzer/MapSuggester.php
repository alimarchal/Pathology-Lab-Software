<?php

namespace App\Services\Analyzer;

use App\Models\Inventory\Instrument;
use App\Services\Lab\LabAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** "Map missing codes": for every code of the instrument's profile that has no map yet, suggest catalog parameters by code, name and test alias. */
class MapSuggester
{
    public function __construct(private LabAudit $audit) {}

    /** @return list<array{analyzer_code: string, label: ?string, multiplier: float, candidates: list<array{parameter_id: string, parameter: string, code: string, test: string, score: int, reason: string}>}> */
    public function suggest(Instrument $i): array
    {
        if ($i->profile_id === null) {
            return [];
        }
        $mapped = DB::table('analyzer_test_maps')->where('instrument_id', $i->id)->get(['analyzer_code', 'parameter_id']);
        $codesDone = $mapped->pluck('analyzer_code')->map(fn ($c) => mb_strtoupper($c))->flip();
        $paramsDone = $mapped->pluck('parameter_id')->flip();
        $open = DB::table('analyzer_profile_maps')->where('profile_id', $i->profile_id)->whereNotNull('parameter_code')->orderBy('sort_order')->get(['analyzer_code', 'parameter_code', 'label', 'multiplier'])
            ->reject(fn ($m) => $codesDone->has(mb_strtoupper($m->analyzer_code)))->values();
        if ($open->isEmpty()) {
            return [];
        }

        $params = DB::table('test_parameters as tp')->join('tests as t', 't.id', '=', 'tp.test_id')->where('tp.company_id', $i->company_id)->where('tp.kind', 'parameter')->where('tp.is_active', true)
            ->whereNull('tp.deleted_at')->whereNull('t.deleted_at')->get(['tp.id', 'tp.code', 'tp.name', 't.id as test_id', 't.code as test_code', 't.name as test_name']);
        $aliases = DB::table('test_aliases')->where('company_id', $i->company_id)->get(['test_id', 'alias'])->groupBy('test_id');
        $perTest = $params->countBy('test_id');

        $out = [];
        foreach ($open as $m) {
            $needleName = $this->norm($this->stripUnit((string) $m->label));
            $needleCode = $this->norm($m->parameter_code);
            $analyzer = $this->norm($m->analyzer_code);
            $cands = [];
            foreach ($params as $p) {
                if ($paramsDone->has($p->id)) {
                    continue;
                }
                [$score, $why] = $this->score($p, $needleName, $needleCode, $analyzer, $aliases->get($p->test_id, collect())->pluck('alias'), ($perTest[$p->test_id] ?? 0) === 1);
                if ($score >= 60) {
                    $cands[] = ['parameter_id' => $p->id, 'parameter' => $p->name, 'code' => $p->code, 'test' => $p->test_name, 'score' => $score, 'reason' => $why];
                }
            }
            usort($cands, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['code'], $b['code']));
            $out[] = ['analyzer_code' => $m->analyzer_code, 'label' => $m->label, 'multiplier' => (float) $m->multiplier, 'candidates' => array_slice($cands, 0, 3)];
        }

        return $out;
    }

    /** @return array{0: int, 1: string} */
    private function score(object $p, string $name, string $code, string $analyzer, $aliases, bool $soleParameter): array
    {
        $pc = $this->norm($p->code);
        $pn = $this->norm($p->name);
        if ($pc === $code || $pc === $analyzer) {
            return [100, 'same code'];
        }
        if ($name !== '' && $pn === $name) {
            return [95, 'same name'];
        }
        if ($soleParameter) {
            foreach ($aliases as $a) {
                $na = $this->norm($a);
                if ($na !== '' && ($na === $name || $na === $code || $na === $analyzer)) {
                    return [90, 'test alias "'.$a.'"'];
                }
            }
        }
        if ($name !== '' && strlen($name) >= 4 && (str_contains($pn, $name) || str_contains($name, $pn)) && strlen($pn) >= 4) {
            return [80, 'similar name'];
        }
        if ($name !== '') {
            similar_text($pn, $name, $pct);
            if ($pct >= 82) {
                return [(int) round($pct * 0.75), 'close name'];
            }
        }

        return [0, ''];
    }

    private function norm(?string $v): string
    {
        return preg_replace('/[^a-z0-9%#]+/', '', Str::lower(Str::ascii((string) $v))) ?? '';
    }

    /** "Haemoglobin (g/dL; use 0.1 if ...)" -> "Haemoglobin"; also fold the common spelling variants */
    private function stripUnit(string $label): string
    {
        $label = preg_replace('/\(.*$/', '', $label) ?? $label;

        return str_replace(['haemo', 'haema', 'leucocyte', 'leukocyte'], ['hemo', 'hema', 'leucocyte', 'leucocyte'], Str::lower($label));
    }

    /**
     * @param  list<array{analyzer_code: string, parameter_id: string}>  $choices
     * @return array{created: int, skipped: int}
     */
    public function accept(Instrument $i, array $choices): array
    {
        return DB::transaction(function () use ($i, $choices) {
            $created = 0;
            $skipped = 0;
            $profileRows = DB::table('analyzer_profile_maps')->where('profile_id', $i->profile_id)->get()->keyBy(fn ($m) => mb_strtoupper($m->analyzer_code));
            foreach ($choices as $c) {
                $code = mb_strtoupper($c['analyzer_code']);
                $row = $profileRows->get($code);
                $ok = $row !== null && $row->parameter_code !== null
                    && DB::table('test_parameters')->where('id', $c['parameter_id'])->where('company_id', $i->company_id)->where('kind', 'parameter')->whereNull('deleted_at')->exists();
                if (! $ok) {
                    throw ValidationException::withMessages(['choices' => ['Unknown code or parameter: '.$c['analyzer_code'].'.']]);
                }
                $taken = DB::table('analyzer_test_maps')->where('instrument_id', $i->id)->where(fn ($q) => $q->whereRaw('upper(analyzer_code) = ?', [$code])->orWhere('parameter_id', $c['parameter_id']))->exists();
                if ($taken) {
                    $skipped++;

                    continue;
                }
                DB::table('analyzer_test_maps')->insert(['id' => Str::uuid7()->toString(), 'company_id' => $i->company_id, 'instrument_id' => $i->id, 'parameter_id' => $c['parameter_id'], 'analyzer_code' => $row->analyzer_code,
                    'multiplier' => $row->multiplier, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
                $created++;
            }
            $this->audit->custom((string) $i->company_id, $i->branch_id, 'instrument_suggested_maps_accepted', 'instrument', $i->id, null, ['created' => $created, 'skipped' => $skipped]);

            return compact('created', 'skipped');
        });
    }
}
