<?php

namespace App\Models\Billing;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class Refund extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'refunds';

    /** Workflow/approval columns are written only by the transition methods below, never by mass assignment. */
    protected $guarded = ['id', 'company_id', 'created_by', 'approved_by'];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'refunded_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'shift_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Maker-checker: a refund is only ever created with two different people (DB CHECK repeats this rule). */
    public static function post(array $attributes, User $createdBy, User $approvedBy): static
    {
        if ($createdBy->is($approvedBy)) {
            throw new InvalidArgumentException('A refund must be approved by someone other than its creator.');
        }

        $refund = new static($attributes);
        $refund->forceFill(['created_by' => $createdBy->getKey(), 'approved_by' => $approvedBy->getKey()])->save();

        return $refund;
    }
}
