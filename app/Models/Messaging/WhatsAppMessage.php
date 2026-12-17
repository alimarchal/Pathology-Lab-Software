<?php

namespace App\Models\Messaging;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One WhatsApp message in or out. The number is kept encrypted (recipient_encrypted) and as an HMAC (recipient_hash); lists only see the
 * masked form. Template variables and inbound text are encrypted (PHI). Audited explicitly by WhatsAppAudit (ids only), not by the model trait.
 */
class WhatsAppMessage extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'whatsapp_messages';

    protected $guarded = ['id', 'company_id'];

    protected $hidden = ['recipient_encrypted', 'params_encrypted', 'body_encrypted', 'recipient_hash'];

    protected function casts(): array
    {
        return [
            'recipient_encrypted' => 'encrypted',
            'params_encrypted' => 'encrypted:array',
            'body_encrypted' => 'encrypted',
            'attempts' => 'integer',
            'next_retry_at' => 'datetime',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function isFinal(): bool
    {
        return in_array($this->status, ['sent', 'delivered', 'read', 'failed', 'blocked', 'received'], true);
    }
}
