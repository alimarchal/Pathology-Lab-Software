<?php

namespace App\Mail;

use App\Services\Reports\Delivery\DeliveryPayload;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Sent from inside the (queued, retried) delivery job, so it is not queued a second time. Subject and body carry no patient data. */
class ReportReadyMail extends Mailable
{
    public function __construct(public readonly DeliveryPayload $payload) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Your laboratory report {$this->payload->reportNo} is ready");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.report-ready', with: ['p' => $this->payload]);
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        if ($this->payload->mode !== 'attachment') {
            return [];
        }

        $pdf = $this->payload->pdf;

        return [Attachment::fromData(fn () => $pdf(), 'report-'.$this->payload->reportNo.'.pdf')->withMime('application/pdf')];
    }
}
