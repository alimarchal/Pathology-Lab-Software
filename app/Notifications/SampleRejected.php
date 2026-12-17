<?php

namespace App\Notifications;

/** Stored notification `sample_rejected`: ids and short labels only, never patient data. */
class SampleRejected extends LabNotification
{
    public function __construct(public string $sampleId, public string $orderId, public string $barcode, public string $reason) {}

    public static function event(): string
    {
        return 'sample_rejected';
    }

    public static function defaultChannels(): array
    {
        return ['in_app'];
    }

    public function payload(): array
    {
        return ['title' => 'A sample was rejected'] + ['sample_id' => $this->sampleId, 'order_id' => $this->orderId, 'barcode' => $this->barcode, 'reason' => $this->reason];
    }
}
