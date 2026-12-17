<?php

namespace App\Models\Messaging;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Webhook idempotency ledger: platform level (a webhook names no company), holds an opaque key only. */
class WhatsAppWebhookEvent extends Model
{
    use HasUuids;

    protected $table = 'whatsapp_webhook_events';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }
}
