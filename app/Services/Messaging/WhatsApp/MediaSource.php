<?php

namespace App\Services\Messaging\WhatsApp;

use App\Models\Platform\Attachment;
use App\Models\Result\Report;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Storage\AttachmentService;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Where the bytes of a document / image come from. Only a reference is queued; the bytes are read at send time (tenant scoped), so the
 * queue never holds a PDF. kind: report_pdf (reports.id) | attachment (attachments.id) | link (public https URL Meta fetches itself).
 */
final class MediaSource
{
    private function __construct(public readonly string $kind, public readonly string $ref, public readonly string $filename, public readonly string $mime) {}

    public static function reportPdf(Report|string $report, ?string $filename = null): self
    {
        $id = $report instanceof Model ? (string) $report->getKey() : $report;
        $no = $report instanceof Report ? preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $report->report_no) : 'report';

        return new self('report_pdf', $id, ($filename ?? $no).'.pdf', 'application/pdf');
    }

    public static function attachment(Attachment|string $attachment, ?string $filename = null): self
    {
        $a = $attachment instanceof Attachment ? $attachment : Attachment::query()->findOrFail($attachment);

        return new self('attachment', (string) $a->getKey(), $filename ?? (string) $a->original_name, (string) $a->mime_type);
    }

    public static function link(string $url, string $filename, string $mime): self
    {
        if (! str_starts_with($url, 'https://')) {
            throw new InvalidArgumentException('A media link must be https.');
        }

        return new self('link', $url, $filename, $mime);
    }

    /** @param  array{kind: string, ref: string, filename: string, mime: string}  $a */
    public static function fromArray(array $a): self
    {
        return new self($a['kind'], $a['ref'], $a['filename'], $a['mime']);
    }

    /** @return array{kind: string, ref: string, filename: string, mime: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'ref' => $this->ref, 'filename' => $this->filename, 'mime' => $this->mime];
    }

    /** Bytes for upload, or null for a link. */
    public function bytes(): ?string
    {
        return match ($this->kind) {
            'report_pdf' => app(ReportLifecycleService::class)->pdf(Report::query()->findOrFail($this->ref)),
            'attachment' => app(AttachmentService::class)->contents(Attachment::query()->findOrFail($this->ref)),
            default => null,
        };
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }
}
