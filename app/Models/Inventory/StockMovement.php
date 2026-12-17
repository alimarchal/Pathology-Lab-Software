<?php

namespace App\Models\Inventory;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    use AppendOnly, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'stock_movements';

    protected $guarded = ['id', 'company_id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'moved_at' => 'datetime',
            'quantity' => 'decimal:3',
            'unit_cost' => 'decimal:2',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'batch_id');
    }
}
