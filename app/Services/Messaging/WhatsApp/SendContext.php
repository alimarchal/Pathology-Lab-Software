<?php

namespace App\Services\Messaging\WhatsApp;

/** Who/what a message is about. Everything optional; ids only (never PHI). */
final class SendContext
{
    public function __construct(
        public readonly ?string $branchId = null,
        public readonly ?string $relatedType = null,
        public readonly ?string $relatedId = null,
        public readonly string $locale = 'en',
        public readonly ?string $createdBy = null,
        /** the same key sent twice returns the first message instead of sending again (appointment reminders use "appt:{id}:reminder") */
        public readonly ?string $idempotencyKey = null,
        public readonly ?string $notificationLogId = null,
    ) {}
}
