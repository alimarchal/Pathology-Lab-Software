<?php

namespace App\Models\Inventory;

use App\Models\Catalog\AnalyzerTestMap;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasAttachments;
use App\Models\Lab\Department;
use App\Models\Quality\QcRun;
use App\Models\Quality\QcTarget;
use App\Models\Result\Result;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Instrument extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasAttachments, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'instruments';

    protected $guarded = ['id', 'company_id'];

    /** HMAC credentials never leave the server. */
    protected $hidden = ['api_secret'];

    protected array $auditExclude = ['api_secret'];

    protected function casts(): array
    {
        return [
            'api_secret' => 'encrypted',
            'last_message_at' => 'datetime',
            'analyzer_mode_changed_at' => 'datetime',
            'tcp_port' => 'integer',
            'installed_on' => 'date',
            'calibration_due_on' => 'date',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function analyzerTestMaps(): HasMany
    {
        return $this->hasMany(AnalyzerTestMap::class, 'instrument_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(Result::class, 'instrument_id');
    }

    public function maintenanceLogs(): HasMany
    {
        return $this->hasMany(MaintenanceLog::class, 'instrument_id');
    }

    public function qcTargets(): HasMany
    {
        return $this->hasMany(QcTarget::class, 'instrument_id');
    }

    public function qcRuns(): HasMany
    {
        return $this->hasMany(QcRun::class, 'instrument_id');
    }
}
