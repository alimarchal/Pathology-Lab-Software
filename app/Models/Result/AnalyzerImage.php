<?php

namespace App\Models\Result;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Inventory\Instrument;
use App\Models\Platform\Attachment;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** The clinical meaning of a machine picture (histogram, scattergram, ECG strip...). The bytes are an Attachment on the private disk. */
class AnalyzerImage extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasUuids, SoftDeletes;

    public const KINDS = ['wbc_histogram', 'rbc_histogram', 'plt_histogram', 'scattergram', 'urine_image', 'ecg', 'ultrasound', 'microscope', 'other'];

    /** Print order on a report: the three histograms first, then the scattergram, then everything else. */
    public const KIND_ORDER = ['wbc_histogram' => 1, 'rbc_histogram' => 2, 'plt_histogram' => 3, 'scattergram' => 4];

    protected $table = 'analyzer_images';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['print_on_report' => 'boolean', 'print_changed_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime', 'deleted_at' => 'datetime'];
    }

    public function attachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'attachment_id');
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class, 'instrument_id');
    }
}
