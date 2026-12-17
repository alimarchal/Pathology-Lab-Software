<?php

namespace App\Events\Lab;

use Illuminate\Foundation\Events\Dispatchable;

/** Every non-cancelled test of the order is approved (order status became `completed`): reports/delivery modules listen to render and send. */
class ResultsReleased
{
    use Dispatchable;

    public function __construct(public string $orderId) {}
}
