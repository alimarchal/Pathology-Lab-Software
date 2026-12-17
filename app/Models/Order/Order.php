<?php

namespace App\Models\Order;

use App\Models\Billing\Invoice;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasAiSummary;
use App\Models\Concerns\HasAttachments;
use App\Models\Lab\PriceList;
use App\Models\Party\CollectionCentre;
use App\Models\Party\CorporateClient;
use App\Models\Party\Patient;
use App\Models\Party\Referrer;
use App\Models\Result\Report;
use App\Models\Scopes\PortalPatientScope;
use App\Models\User;
use Database\Factories\Order\OrderFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use Auditable, BelongsToBranch, BelongsToCompany, HasAiSummary, HasAttachments, HasFactory, HasUuids;

    protected $table = 'orders';

    /** Visible to the branch a live transfer sends it to (BranchScope, bench routes only). */
    public ?string $transferVisibleVia = 'order';

    protected $guarded = ['id', 'company_id'];

    /** Patient-portal users see only their own patient's rows (defence in depth, see PortalPatientScope). */
    protected static function booted(): void
    {
        static::addGlobalScope(new PortalPatientScope('patient_id'));
    }

    protected function casts(): array
    {
        return [
            'ordered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function collectionCentre(): BelongsTo
    {
        return $this->belongsTo(CollectionCentre::class, 'collection_centre_id');
    }

    public function corporateClient(): BelongsTo
    {
        return $this->belongsTo(CorporateClient::class, 'corporate_client_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class, 'price_list_id');
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Referrer::class, 'referrer_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    public function samples(): HasMany
    {
        return $this->hasMany(Sample::class, 'order_id');
    }

    public function homeCollectionVisits(): HasMany
    {
        return $this->hasMany(HomeCollectionVisit::class, 'order_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class, 'order_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'order_id');
    }
}
