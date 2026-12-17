<?php

namespace App\Models\Order;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HomeCollectionVisit extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'home_collection_visits';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:6',
            'longitude' => 'decimal:6',
            'scheduled_date' => 'date',
            'visit_charge' => 'decimal:2',
            'arrived_at' => 'datetime',
            'completed_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function phlebotomist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'phlebotomist_id');
    }
}
