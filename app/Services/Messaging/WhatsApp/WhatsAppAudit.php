<?php

namespace App\Services\Messaging\WhatsApp;

use App\Models\Messaging\WhatsAppMessage;
use App\Services\AuditLogger;

/** Every WhatsApp send is audited: event "custom", new_values.action = whatsapp_*, ids and codes only (never a number, text or variable). */
class WhatsAppAudit extends AuditLogger
{
    public function message(WhatsAppMessage $m, string $action, array $extra = []): void
    {
        parent::custom((string) $m->company_id, $m->branch_id, 'custom', 'whatsapp_message', (string) $m->getKey(), null, [
            'action' => $action, 'purpose' => $m->purpose, 'kind' => $m->kind, 'status' => $m->status,
        ] + $extra);
    }

    public function event(string $companyId, string $action, array $extra = []): void
    {
        parent::custom($companyId, null, 'custom', 'whatsapp_settings', $companyId, null, ['action' => $action] + $extra);
    }
}
