<?php

namespace App\Services\Analyzer;

use App\Models\Catalog\AnalyzerMachineModel;
use App\Support\Analyzer\Library\Machines;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Writes the curated machine library into analyzer_machine_models (upsert by key: safe to run at every deploy, never touches lab data). */
class MachineSeeder
{
    /** @return array{created: int, updated: int} */
    public function seed(): array
    {
        $created = 0;
        $updated = 0;
        DB::transaction(function () use (&$created, &$updated) {
            $existing = DB::table('analyzer_machine_models')->pluck('id', 'key');
            $now = now();
            foreach (Machines::all() as $m) {
                $row = [
                    'vendor' => $m['vendor'], 'model' => $m['model'], 'aliases' => $m['aliases'], 'category' => $m['category'], 'family' => $m['family'], 'interface_type' => $m['interface_type'], 'transport' => $m['transport'],
                    'direction' => $m['direction'], 'baud' => $m['baud'], 'serial_format' => $m['serial_format'], 'code_style' => $m['code_style'], 'code_map' => json_encode($m['code_map']), 'images' => json_encode($m['images']),
                    'image_support' => $m['image_support'], 'has_results' => $m['has_results'], 'setup_extra' => json_encode($m['setup_extra']), 'notes' => $m['notes'], 'units_note' => $m['units_note'], 'links' => json_encode($m['links']), 'popularity' => $m['popularity'], 'updated_at' => $now,
                ];
                if ($existing->has($m['key'])) {
                    DB::table('analyzer_machine_models')->where('id', $existing[$m['key']])->update($row);
                    $updated++;
                } else {
                    DB::table('analyzer_machine_models')->insert($row + ['id' => Str::uuid7()->toString(), 'key' => $m['key'], 'created_at' => $now]);
                    $created++;
                }
            }
        });

        return compact('created', 'updated');
    }

    /** First use on a fresh install: fill the library when it is empty. */
    public function ensureSeeded(): void
    {
        if (! AnalyzerMachineModel::query()->exists()) {
            $this->seed();
        }
    }
}
