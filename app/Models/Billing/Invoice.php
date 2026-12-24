<?php

namespace App\Models\Billing;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Order\Order;
use App\Models\Party\CorporateClient;
use App\Models\Party\Patient;
use App\Models\Scopes\PortalPatientScope;
use App\Models\User;
use Database\Factories\Billing\InvoiceFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use Auditable, BelongsToBranch, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'invoices';

    /** Workflow/approval columns are written only by the transition methods below, never by mass assignment. */
    protected $guarded = ['id', 'company_id', 'total', 'balance', 'status', 'issued_at', 'amount_paid', 'voided_at', 'voided_by', 'void_reason', 'created_by', 'insurer_id', 'insurer_share'];

    /** Patient-portal users see only their own patient's rows (defence in depth, see PortalPatientScope). */
    protected static function booted(): void
    {
        static::addGlobalScope(new PortalPatientScope('patient_id'));
    }

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'due_date' => 'date',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'balance' => 'decimal:2',
            'insurer_share' => 'decimal:2',
            'voided_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function corporateClient(): BelongsTo
    {
        return $this->belongsTo(CorporateClient::class, 'corporate_client_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function invoiceItems(): HasMany
    {
        return $this->hasMany(InvoiceItem::class, 'invoice_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'invoice_id');
    }

    public function discounts(): HasMany
    {
        return $this->hasMany(Discount::class, 'invoice_id');
    }

    public function issue(?User $by = null): static
    {
        $this->assertStatus(['draft'], 'issue');
        $this->forceFill(['status' => 'issued', 'issued_at' => now(), 'created_by' => $this->created_by ?? $by?->getKey()])->save();

        return $this;
    }

    /** SQL for the day an invoice should be paid by: its due date, or `invoice.due_days` after it was issued when none was agreed (patients at the counter). */
    public static function dueDaySql(string $table = 'invoices'): string
    {
        return "COALESCE({$table}.due_date, {$table}.issued_at::date + ".max(0, (int) (config('lab.defaults')['invoice.due_days'] ?? 7)).')';
    }

    /** Called by the payment service inside its transaction with the recomputed paid total. */
    public function syncAmountPaid(string $amountPaid): static
    {
        $this->assertStatus(['issued', 'partially_paid', 'paid'], 'record a payment on');
        // integer cents: no float drift, no bcmath dependency
        $cents = fn ($v): int => (int) round(((float) $v) * 100);
        $due = $cents($this->subtotal) - $cents($this->discount_total) + $cents($this->tax_total) - $cents($this->insurer_share) - $cents($amountPaid);
        // free of charge: a discount took the whole amount, so nothing is left to pay (an invoice the insurer covers stays open until the claim is settled)
        $free = $due <= 0 && $cents($this->discount_total) > 0 && $cents($this->insurer_share) === 0;
        $status = $free ? 'paid' : ($cents($amountPaid) === 0 ? 'issued' : ($due <= 0 ? 'paid' : 'partially_paid'));
        $this->forceFill(['amount_paid' => $amountPaid, 'status' => $status])->save();

        return $this;
    }

    public function void(User $by, string $reason): static
    {
        $this->assertStatus((float) $this->amount_paid === 0.0 ? ['draft', 'issued', 'partially_paid', 'paid'] : ['draft', 'issued', 'partially_paid'], 'void');
        $this->forceFill(['status' => 'void', 'voided_at' => now(), 'voided_by' => $by->getKey(), 'void_reason' => $reason])->save();

        return $this;
    }

    /** @param  list<string>  $allowed */
    private function assertStatus(array $allowed, string $action): void
    {
        if (! in_array($this->status, $allowed, true)) {
            throw new InvalidArgumentException("Cannot {$action} an invoice that is {$this->status}.");
        }
    }
}
