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

class ReportSigner extends Model
{
    use AppendOnly, Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'report_signers';

    protected $guarded = ['id', 'company_id'];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'signed_at' => 'datetime',
            'created_at' => 'datetime',
            'sort_order' => 'integer',
        ];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class, 'report_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function signature(): BelongsTo
    {
        return $this->belongsTo(UserSignature::class, 'signature_id');
    }
}
