<?php

namespace App\Models\Messaging;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** When a released report goes out on WhatsApp by itself. Most specific rule wins: department > branch > company. */
class WhatsAppAutoSendRule extends Model
{
    use Auditable, BelongsToCompany, HasUuids;

    protected $table = 'whatsapp_auto_send_rules';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['copy_referrer' => 'boolean'];
    }
}
