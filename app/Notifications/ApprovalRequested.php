<?php

namespace App\Notifications;

/** Stored notification `approval_request`: ids and short labels only, never patient data. */
class ApprovalRequested extends LabNotification
{
    public function __construct(public string $requestId, public string $kind, public string $amount) {}

    public static function event(): string
    {
        return 'approval_requested';
    }

    public static function defaultChannels(): array
    {
        return ['in_app'];
    }

    public function payload(): array
    {
        return ['title' => 'Approval needed'] + ['request_id' => $this->requestId, 'kind' => $this->kind, 'amount' => $this->amount];
    }
}
