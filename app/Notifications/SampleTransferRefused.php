<?php

namespace App\Notifications;

/** Stored notification `sample_transfer_refused`: ids and short labels only, never patient data. */
class SampleTransferRefused extends LabNotification
{
    public function __construct(public string $manifestNo, public int $count, public string $branchName) {}

    public static function event(): string
    {
        return 'sample_transfer_refused';
    }

    public static function defaultChannels(): array
    {
        return ['in_app'];
    }

    public function payload(): array
    {
        return ['title' => 'A transferred sample was refused'] + ['manifest_no' => $this->manifestNo, 'count' => $this->count, 'branch' => $this->branchName];
    }
}
