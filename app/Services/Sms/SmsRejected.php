<?php

namespace App\Services\Sms;

use InvalidArgumentException;

/** The gateway (or our own checks) refused this message for good: do not retry. The message is safe to show to staff (no number, no secret). */
class SmsRejected extends InvalidArgumentException {}
