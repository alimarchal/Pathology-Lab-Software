<?php

namespace App\Models\Insurance;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PreauthorizationItem extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'preauthorization_items';

    public $timestamps = false;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'quoted_amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }
}
