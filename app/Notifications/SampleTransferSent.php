<?php

namespace App\Notifications;

/** Stored notification `sample_transfer_sent`: ids and short labels only, never patient data. */
class SampleTransferSent extends LabNotification
{
    public function __construct(public string $manifestNo, public int $count, public string $branchName) {}

    public static function event(): string
    {
        return 'sample_transfer_sent';
    }

    public static function defaultChannels(): array
    {
        return ['in_app'];
    }

    public function payload(): array
    {
        return ['title' => 'Samples are on their way to your branch'] + ['manifest_no' => $this->manifestNo, 'count' => $this->count, 'branch' => $this->branchName];
    }
}
