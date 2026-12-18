<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** To the referring doctor: a report is ready in the portal. Carries the order number and the lab name only: no patient name, no result, no PDF. */
class ReferrerReportReadyMail extends Mailable
{
    public function __construct(public readonly string $labName, public readonly string $orderNo, public readonly string $portalUrl, public readonly bool $amended) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: ($this->amended ? 'Amended report' : 'Report ready').' for order '.$this->orderNo.' - '.$this->labName);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.referrer-report-ready', with: ['lab' => $this->labName, 'orderNo' => $this->orderNo, 'url' => $this->portalUrl, 'amended' => $this->amended]);
    }
}
