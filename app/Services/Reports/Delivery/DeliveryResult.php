<?php

namespace App\Services\Reports\Delivery;

final class DeliveryResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly ?string $providerRef = null,
        public readonly ?string $error = null,
        public readonly string $status = 'sent',
    ) {}

    public static function sent(?string $providerRef = null, string $status = 'sent'): self
    {
        return new self(true, $providerRef, null, $status);
    }

    /** Permanent failure: do not retry. */
    public static function failed(string $error): self
    {
        return new self(false, null, $error, 'failed');
    }
}
