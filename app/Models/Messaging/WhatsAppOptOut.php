<?php

namespace App\Models\Messaging;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A number that asked to stop (inbound STOP). Active while resumed_at is null. */
class WhatsAppOptOut extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'whatsapp_opt_outs';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['opted_out_at' => 'datetime', 'resumed_at' => 'datetime'];
    }
}
