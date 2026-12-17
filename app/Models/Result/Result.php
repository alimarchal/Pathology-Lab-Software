<?php

namespace App\Models\Result;

use App\Models\Catalog\ReferenceRange;
use App\Models\Catalog\TestParameter;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Inventory\Instrument;
use App\Models\Order\OrderItem;
use App\Models\Order\Sample;
use App\Models\Scopes\PortalPatientScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class Result extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'results';

    /** Workflow/approval columns are written only by the transition methods below, never by mass assignment. */
    protected $guarded = ['id', 'company_id', 'is_critical', 'status', 'entered_by', 'entered_at', 'verified_by', 'verified_at', 'approved_by', 'approved_at', 'critical_notified_by', 'critical_notified_at', 'defaults_confirmed_by', 'defaults_confirmed_at'];

    /** Patient-portal users see only their own patient's rows (defence in depth, see PortalPatientScope). */
    protected static function booted(): void
    {
        static::addGlobalScope(new PortalPatientScope('order_item_id'));
    }

    protected function casts(): array
    {
        return [
            'value_numeric' => 'decimal:6',
            'is_critical' => 'boolean',
            'is_default_value' => 'boolean',
            'delta_flag' => 'boolean',
            'delta_percent' => 'decimal:2',
            'defaults_confirmed_at' => 'datetime',
            'ref_low' => 'decimal:6',
            'ref_high' => 'decimal:6',
            'ref_critical_low' => 'decimal:6',
            'ref_critical_high' => 'decimal:6',
            'entered_at' => 'datetime',
            'verified_at' => 'datetime',
            'approved_at' => 'datetime',
            'critical_notified_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class, 'instrument_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(TestParameter::class, 'parameter_id');
    }

    public function referenceRange(): BelongsTo
    {
        return $this->belongsTo(ReferenceRange::class, 'reference_range_id');
    }

    public function sample(): BelongsTo
    {
        return $this->belongsTo(Sample::class, 'sample_id');
    }

    public function criticalNotifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'critical_notified_by');
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function resultAmendments(): HasMany
    {
        return $this->hasMany(ResultAmendment::class, 'result_id');
    }

    /**
     * pending|draft -> entered (value must be present; DB CHECK also enforces it).
     * A prefilled default (is_default_value) is confirmed by the same act: the technician has looked at the section.
     */
    public function markEntered(User $by): static
    {
        if ($this->status === 'draft') {
            if ($this->is_default_value) {
                $this->forceFill(['defaults_confirmed_by' => $by->getKey(), 'defaults_confirmed_at' => now()]);
            }

            return $this->advance('draft', 'entered', 'entered', $by);
        }

        return $this->advance('pending', 'entered', 'entered', $by);
    }

    /** Confirm a section's prefilled defaults without touching the value (draft -> entered). */
    public function confirmDefaults(User $by): static
    {
        if ($this->status !== 'draft' || ! $this->is_default_value) {
            throw new InvalidArgumentException('Only a prefilled draft result can be confirmed.');
        }

        return $this->markEntered($by);
    }

    public function markVerified(User $by): static
    {
        return $this->advance('entered', 'verified', 'verified', $by);
    }

    /** A critical value needs a documented call (critical_notifications) before it can be released. */
    public function markApproved(User $by): static
    {
        if ($this->is_critical && $this->critical_notified_at === null) {
            throw new InvalidArgumentException('A critical result needs a documented notification call before approval.');
        }

        return $this->advance('verified', 'approved', 'approved', $by);
    }

    /** Released result corrected through result_amendments: approved|amended -> amended. */
    public function markAmended(): static
    {
        if (! in_array($this->status, ['approved', 'amended'], true)) {
            throw new InvalidArgumentException("Only a released result can be amended, this one is {$this->status}.");
        }

        $this->forceFill(['status' => 'amended'])->save();

        return $this;
    }

    public function criticalNotifications(): HasMany
    {
        return $this->hasMany(CriticalNotification::class, 'result_id');
    }

    public function previousResult(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_result_id');
    }

    public function analyzerMessage(): BelongsTo
    {
        return $this->belongsTo(AnalyzerMessage::class, 'analyzer_message_id');
    }

    /** Writes the call log row (who/when/whom/read-back) and the summary columns in one transaction. */
    public function markCriticalNotified(User $by, string $notifiedTo, string $role = 'physician', bool $readBack = true, ?string $contact = null, ?string $notes = null): static
    {
        if (! $readBack) {
            throw new InvalidArgumentException('The recipient must read the critical value back before the call counts as done.');
        }

        DB::transaction(function () use ($by, $notifiedTo, $role, $readBack, $contact, $notes): void {
            $at = now();

            CriticalNotification::create([
                'result_id' => $this->getKey(), 'called_by' => $by->getKey(), 'called_at' => $at,
                'called_to_name' => $notifiedTo, 'called_to_role' => $role, 'called_to_contact' => $contact,
                'outcome' => 'reached', 'read_back_confirmed' => $readBack, 'read_back_at' => $readBack ? $at : null, 'notes' => $notes,
            ]);

            $this->forceFill(['critical_notified_by' => $by->getKey(), 'critical_notified_to' => $notifiedTo, 'critical_notified_at' => $at])->save();
        });

        return $this;
    }

    private function advance(string $from, string $to, string $prefix, User $by): static
    {
        if ($this->status !== $from) {
            throw new InvalidArgumentException("Result is {$this->status}, expected {$from} before {$to}.");
        }

        $this->forceFill(['status' => $to, "{$prefix}_by" => $by->getKey(), "{$prefix}_at" => now()])->save();

        return $this;
    }
}
