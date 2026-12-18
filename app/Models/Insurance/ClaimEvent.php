<?php

namespace App\Models\Insurance;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ClaimEvent extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'claim_events';

    public $timestamps = false;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
