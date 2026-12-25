<?php

namespace App\Notifications;

/** Stored notification `period_request_decided`: ids and short labels only. */
class PeriodRequestDecided extends LabNotification
{
    public function __construct(public string $requestId, public string $period, public string $status) {}

    public static function event(): string
    {
        return 'period_request_decided';
    }

    public function payload(): array
    {
        return ['title' => $this->status === 'opened' ? "{$this->period} is open for your entry" : "{$this->period} stays closed", 'request_id' => $this->requestId, 'period' => $this->period, 'status' => $this->status, 'url' => '/books/periods'];
    }
}
