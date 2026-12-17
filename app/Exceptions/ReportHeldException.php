<?php

namespace App\Exceptions;

use RuntimeException;

/** The report exists but may not leave the lab yet (order unpaid, no override). Mapped to HTTP 409 with code report_held_unpaid. */
class ReportHeldException extends RuntimeException
{
    public function __construct(public readonly string $balance = '0.00', string $message = 'This report is held until the invoice is paid. A user with the release-unpaid permission can release it with a reason.')
    {
        parent::__construct($message);
    }
}
