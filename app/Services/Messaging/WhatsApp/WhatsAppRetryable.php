<?php

namespace App\Services\Messaging\WhatsApp;

use RuntimeException;

/** Transient provider/network problem: the job releases itself with back-off. The message stays queued. */
class WhatsAppRetryable extends RuntimeException {}
