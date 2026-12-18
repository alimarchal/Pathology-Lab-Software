<?php

namespace App\Models\Insurance;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PanelTestRule extends Model
{
    use Auditable, BelongsToCompany, HasUuids;

    protected $table = 'panel_test_rules';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'contract_price' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function panel(): BelongsTo
    {
        return $this->belongsTo(InsurerPanel::class, 'panel_id');
    }
}
