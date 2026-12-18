<?php

namespace App\Notifications;

/** Stored notification `result_ready_processing`: results of a transferred tube are ready where it is processed. Ids and labels only. */
class ResultReadyAtProcessingBranch extends LabNotification
{
    public function __construct(public string $orderId, public string $orderNo, public int $count, public string $stage) {}

    public static function event(): string
    {
        return 'result_ready_processing';
    }

    public static function defaultChannels(): array
    {
        return ['in_app'];
    }

    public function payload(): array
    {
        return ['title' => 'Results of a transferred sample are ready'] + ['order_id' => $this->orderId, 'order_no' => $this->orderNo, 'count' => $this->count, 'stage' => $this->stage];
    }
}
