<?php

namespace App\Services\Admin;

use App\Models\Quality\QcMaterial;
use App\Models\Quality\QcResult;
use App\Models\Quality\QcRun;
use App\Models\Quality\QcTarget;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Quality control: z-scores against the lot's target mean/SD and the classic Westgard multirule over the parameter's history on the same
 * material + instrument. fail = reject (1-3s, 2-2s, R-4s, 4-1s, 10x), warning = 1-2s (look, do not reject). Targets are snapshotted on each result.
 */
class QcService
{
    public const FAIL_RULES = ['1_3s', '2_2s', 'R_4s', '4_1s', '10x'];

    /** @param  list<array{parameter_id: string, value: float|string}>  $values */
    public function record(QcMaterial $material, ?string $instrumentId, array $values, User $by, ?string $runAt = null): QcRun
    {
        $targets = QcTarget::query()->where('material_id', $material->id)->where(fn ($q) => $q->whereNull('instrument_id')->when($instrumentId, fn ($w) => $w->orWhere('instrument_id', $instrumentId)))
            ->get()->groupBy('parameter_id')->map(fn ($g) => $g->sortByDesc(fn ($t) => $t->instrument_id === null ? 0 : 1)->first());

        $missing = collect($values)->filter(fn ($v) => ! $targets->has($v['parameter_id']))->keys();
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages(array_combine($missing->map(fn ($i) => "results.{$i}.parameter_id")->all(), array_fill(0, $missing->count(), ['No target mean/SD is set for this parameter and control lot.'])));
        }

        return DB::transaction(function () use ($material, $instrumentId, $values, $by, $runAt, $targets) {
            $run = QcRun::query()->create(['material_id' => $material->id, 'instrument_id' => $instrumentId, 'run_at' => $runAt ?? now(), 'performed_by' => $by->id, 'status' => 'pending']);
            $worst = 'pass';

            foreach ($values as $v) {
                $t = $targets->get($v['parameter_id']);
                $mean = (float) $t->mean;
                $sd = (float) $t->sd;
                $value = (float) $v['value'];
                $z = ($value - $mean) / $sd;

                $history = $this->history($material->id, $instrumentId, $v['parameter_id'], 9);
                [$status, $rule] = self::evaluate($z, $history);

                QcResult::query()->create(['qc_run_id' => $run->id, 'parameter_id' => $v['parameter_id'], 'value' => $value, 'target_mean' => $mean, 'target_sd' => $sd, 'westgard_rule' => $rule, 'status' => $status]);
                $worst = self::worse($worst, $status);
            }

            $run->forceFill(['status' => $worst])->save();

            return $run;
        });
    }

    /** @return list<float> previous z-scores of one parameter, newest first */
    public function history(string $materialId, ?string $instrumentId, string $parameterId, int $n): array
    {
        return DB::table('qc_results as r')->forCompany()->join('qc_runs as q', 'q.id', '=', 'r.qc_run_id')->where('q.material_id', $materialId)->where('r.parameter_id', $parameterId)
            ->when($instrumentId, fn ($q) => $q->where('q.instrument_id', $instrumentId), fn ($q) => $q->whereNull('q.instrument_id'))
            ->orderByDesc('q.run_at')->limit($n)->pluck('r.z_score')->map(fn ($z) => (float) $z)->all();
    }

    /**
     * @param  list<float>  $prev  previous z-scores, newest first
     * @return array{0: string, 1: ?string} status (pass|warning|fail), rule name
     */
    public static function evaluate(float $z, array $prev): array
    {
        $abs = abs($z);

        if ($abs > 3) {
            return ['fail', '1_3s'];
        }

        $p1 = $prev[0] ?? null;
        if ($p1 !== null && $abs > 2 && abs($p1) > 2 && $z * $p1 > 0) {
            return ['fail', '2_2s'];
        }
        if ($p1 !== null && $z * $p1 < 0 && $abs + abs($p1) > 4) {
            return ['fail', 'R_4s'];
        }

        $same = fn (int $n, float $limit) => count($prev) >= $n - 1 && collect([$z, ...array_slice($prev, 0, $n - 1)])->every(fn ($x) => $z > 0 ? $x > $limit : $x < -$limit);
        if ($same(4, 1.0)) {
            return ['fail', '4_1s'];
        }
        if ($same(10, 0.0)) {
            return ['fail', '10x'];
        }
        if ($abs > 2) {
            return ['warning', '1_2s'];
        }

        return ['pass', null];
    }

    public static function worse(string $a, string $b): string
    {
        $rank = ['pass' => 0, 'pending' => 0, 'warning' => 1, 'fail' => 2];

        return $rank[$b] > $rank[$a] ? $b : $a;
    }
}
