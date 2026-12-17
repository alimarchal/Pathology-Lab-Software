<?php

namespace App\Models\Platform;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class NumberSequence extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory;

    protected $table = 'number_sequences';

    protected $guarded = ['id', 'company_id'];

    public bool $branchOptional = true;

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
