<?php

namespace App\Models\Party;

use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Branch;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasAttachments;
use App\Models\Concerns\HasBlindIndex;
use App\Models\Order\Order;
use App\Models\Scopes\PortalPatientScope;
use App\Models\User;
use App\Services\Lab\HouseholdService;
use Database\Factories\Party\PatientFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Patient extends Model
{
    /** @use HasFactory<PatientFactory> */
    use Auditable, BelongsToCompany, HasAttachments, HasBlindIndex, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'patients';

    protected $guarded = ['id', 'company_id', 'cnic_bidx', 'phone_bidx', 'email_bidx'];

    /** PHI/PII: the audit log records that these changed, never the values. */
    protected array $auditMask = ['cnic', 'phone', 'email', 'dob', 'address', 'guardian_name', 'alert_note'];

    /** Search hashes are derived data: never logged. */
    protected array $auditExclude = ['cnic_bidx', 'phone_bidx', 'email_bidx'];

    /** Encrypted attribute => blind-index column (exact-match search only, see HasBlindIndex). */
    protected array $blindIndexes = ['cnic' => 'cnic_bidx', 'phone' => 'phone_bidx', 'email' => 'email_bidx'];

    /** Hashes are maintained by HasBlindIndex only. */
    protected $hidden = ['cnic_bidx', 'phone_bidx', 'email_bidx'];

    /** Patient-portal users see only their own patient's rows (defence in depth, see PortalPatientScope). */
    protected static function booted(): void
    {
        static::addGlobalScope(new PortalPatientScope('self'));

        // one phone, many patients: every new patient joins (or opens) the household of its phone
        static::created(fn (Patient $patient) => app(HouseholdService::class)->placeByPhone($patient));
    }

    protected function casts(): array
    {
        return [
            'cnic' => 'encrypted',
            'phone' => 'encrypted',
            'email' => 'encrypted',
            'address' => 'encrypted',
            'guardian_name' => 'encrypted',
            'dob' => 'date',
            'dob_is_estimated' => 'boolean',
            'is_vip' => 'boolean',
            'is_infectious_risk' => 'boolean',
            'is_pregnant' => 'boolean',
            'is_difficult_draw' => 'boolean',
            'is_guardian' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class, 'household_id');
    }

    public function registeredBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'registered_branch_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'patient_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'patient_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'patient_id');
    }
}
