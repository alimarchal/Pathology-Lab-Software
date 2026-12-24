<?php

namespace App\Models\Billing;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One step taken about a patient's unpaid balance: promise to pay, reminder, or note (DuesService). */
class DueFollowup extends Model
{
    use Auditable, BelongsToCompany, HasUuids;

    protected $table = 'due_followups';

    protected $guarded = ['id', 'company_id'];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['promised_date' => 'date:Y-m-d', 'created_at' => 'datetime'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
