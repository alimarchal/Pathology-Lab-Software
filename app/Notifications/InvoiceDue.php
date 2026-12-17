<?php

namespace App\Notifications;

/** Stored notification `invoice_due`: ids and short labels only, never patient data. */
class InvoiceDue extends LabNotification
{
    public function __construct(public string $invoiceId, public string $invoiceNo, public string $balance) {}

    public static function event(): string
    {
        return 'invoice_due';
    }

    public static function defaultChannels(): array
    {
        return ['in_app', 'email'];
    }

    public function payload(): array
    {
        return ['title' => 'An invoice is overdue'] + ['invoice_id' => $this->invoiceId, 'invoice_no' => $this->invoiceNo, 'balance' => $this->balance];
    }
}
