<?php

namespace App\Models\Order;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SampleOrderItem extends Model
{
    use BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'sample_order_items';

    protected $guarded = ['id', 'company_id'];

    public $timestamps = false;

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    public function sample(): BelongsTo
    {
        return $this->belongsTo(Sample::class, 'sample_id');
    }
}
