<?php

namespace App\Services\Messaging\WhatsApp;

use RuntimeException;

/** Permanent provider refusal (bad number, template not approved, expired token). Retrying cannot help. */
class WhatsAppRejected extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $providerCode = null)
    {
        parent::__construct($message);
    }
}
