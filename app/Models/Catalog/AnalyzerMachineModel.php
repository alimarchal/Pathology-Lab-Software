<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One machine of the curated library. Global reference data (no company_id, no PHI): the same rows for every lab, written only by the seeder.
 * Everything a lab builds from it (instrument, profile, maps) is company-scoped.
 */
class AnalyzerMachineModel extends Model
{
    use HasUuids;

    protected $table = 'analyzer_machine_models';

    protected $guarded = ['id'];

    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }

    protected function casts(): array
    {
        return ['code_map' => 'array', 'images' => 'array', 'setup_extra' => 'array', 'links' => 'array', 'has_results' => 'boolean', 'baud' => 'integer', 'popularity' => 'integer'];
    }
}
