<?php

namespace App\Notifications;

/** Stored notification `result_ready_to_approve`: ids and short labels only, never patient data. */
class ResultReadyToApprove extends LabNotification
{
    public function __construct(public string $orderId, public string $orderNo, public int $count) {}

    public static function event(): string
    {
        return 'result_ready_to_approve';
    }

    public static function defaultChannels(): array
    {
        return ['in_app'];
    }

    public function payload(): array
    {
        return ['title' => 'Results are ready to approve'] + ['order_id' => $this->orderId, 'order_no' => $this->orderNo, 'count' => $this->count];
    }
}
