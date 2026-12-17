<?php

namespace App\Services\Ai\Providers;

use RuntimeException;

/** A provider call failed. The message is already sanitised (status + short provider message, never request content). */
class AiProviderException extends RuntimeException
{
    public function __construct(string $message, public readonly string $kind = 'http', public readonly ?int $status = null, public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}
