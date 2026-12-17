<?php

namespace App\Services\Reports\Delivery;

use Closure;

/** Everything a channel needs; built by the job at send time so secrets never sit in the queue payload. */
final class DeliveryPayload
{
    /**
     * @param  Closure(): string  $pdf  decrypts the PDF only when a channel really attaches it
     */
    public function __construct(
        public readonly string $recipient,
        public readonly string $link,
        public readonly string $labName,
        public readonly string $reportNo,
        public readonly string $mode,
        public readonly string $pinHint,
        public readonly Closure $pdf,
        public readonly string $locale = 'en',
        /** reports of this visit the link opens (> 1 = bundle link) */
        public readonly int $bundleCount = 1,
    ) {}

    /** Short text for SMS / WhatsApp. No patient name, no test names. */
    public function message(): string
    {
        if ($this->bundleCount > 1) {
            return "{$this->labName}: your {$this->bundleCount} reports are ready. Open them all here: {$this->link}\n{$this->pinHint}";
        }

        return "{$this->labName}: your report {$this->reportNo} is ready. Open it here: {$this->link}\n{$this->pinHint}";
    }
}
