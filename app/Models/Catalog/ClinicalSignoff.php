<?php

namespace App\Models\Catalog;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Lab\Department;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One clinical sign-off: who reviewed which scope of the catalog (all / one department / unassigned templates), when, and the hash of what they reviewed. Append-only. */
class ClinicalSignoff extends Model
{
    use AppendOnly, BelongsToCompany, HasUuids;

    protected $table = 'clinical_signoffs';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime', 'ranges_signed' => 'integer', 'templates_signed' => 'integer', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }

    public function signedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }
}
