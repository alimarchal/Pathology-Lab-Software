<?php

namespace App\Models\Insurance;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DenialReason extends Model
{
    use Auditable, BelongsToCompany, HasUuids;

    protected $table = 'denial_reasons';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'is_appealable' => 'boolean',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
