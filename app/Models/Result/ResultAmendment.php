<?php

namespace App\Models\Result;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResultAmendment extends Model
{
    use AppendOnly, Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'result_amendments';

    protected $guarded = ['id', 'company_id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'old_value_numeric' => 'decimal:6',
            'new_value_numeric' => 'decimal:6',
            'amended_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    public function amendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'amended_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(Result::class, 'result_id');
    }
}
