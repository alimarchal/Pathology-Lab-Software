<?php

namespace App\Events\Lab;

use Illuminate\Foundation\Events\Dispatchable;

/** A released result was corrected: the reporting module listens to re-issue the report as a new, "Amended" version. */
class ResultAmended
{
    use Dispatchable;

    public function __construct(public string $orderId, public string $orderItemId, public string $resultId, public string $amendmentId, public string $reason) {}
}
