<?php

namespace App\Notifications;

/** Stored notification `approval_decided`: ids and short labels only, never patient data. */
class ApprovalDecided extends LabNotification
{
    public function __construct(public string $requestId, public string $kind, public string $status) {}

    public static function event(): string
    {
        return 'approval_decided';
    }

    public static function defaultChannels(): array
    {
        return ['in_app'];
    }

    public function payload(): array
    {
        return ['title' => 'Your request was decided'] + ['request_id' => $this->requestId, 'kind' => $this->kind, 'status' => $this->status];
    }
}
