<?php

namespace App\Notifications;

/** Stored notification `period_requested`: ids and short labels only. */
class PeriodRequested extends LabNotification
{
    public function __construct(public string $requestId, public string $period, public string $branch) {}

    public static function event(): string
    {
        return 'period_requested';
    }

    public function payload(): array
    {
        return ['title' => "{$this->branch}: late entry in {$this->period}", 'request_id' => $this->requestId, 'period' => $this->period, 'branch' => $this->branch, 'url' => '/books/periods'];
    }
}
