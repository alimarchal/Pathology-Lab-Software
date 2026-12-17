<?php

namespace App\Services\Analyzer\Images;

use App\Models\Platform\Attachment;
use App\Models\Result\AnalyzerImage;
use App\Services\Storage\AttachmentService;

/**
 * What the printed report may show of the machine pictures: ONLY pictures a person (or the test template) selected with `print_on_report`, matched
 * to an order, in the print order WBC / RBC / PLT histogram, scattergram, then the rest. Bytes come through AttachmentService (private disk, decrypted
 * on the fly), are scaled to a print-friendly size and handed over as data URIs, so the PDF never needs a public URL. Everything is read through the
 * tenant-scoped models: another company's pictures cannot be returned.
 *
 * Use from a report view:  @include('reports.pdf.partials.analyzer-images', ['images' => app(ReportImageProvider::class)->forOrderItems($itemIds)])
 */
class ReportImageProvider
{
    public const CAPTIONS = [
        'wbc_histogram' => 'WBC Histogram', 'rbc_histogram' => 'RBC Histogram', 'plt_histogram' => 'Platelet Histogram', 'scattergram' => 'Scattergram',
        'urine_image' => 'Urine analyser image', 'ecg' => 'ECG', 'ultrasound' => 'Ultrasound', 'microscope' => 'Microscopy', 'other' => 'Analyzer image',
    ];

    public function __construct(private AttachmentService $files) {}

    /**
     * @param  list<string>  $orderItemIds  order lines printed on THIS report (a split report passes only its own lines)
     * @return list<array{id: string, kind: string, caption: string, label: ?string, order_item_id: ?string, mime: string, width: int, height: int, data_uri: string}>
     */
    public function forOrderItems(array $orderItemIds, bool $greyscale = false, int $maxPx = 900): array
    {
        if ($orderItemIds === []) {
            return [];
        }

        return $this->build(AnalyzerImage::query()->whereIn('order_item_id', $orderItemIds), $greyscale, $maxPx);
    }

    /** All selected pictures of an order that are not tied to one line, plus those of the given lines. */
    public function forOrder(string $orderId, ?array $orderItemIds = null, bool $greyscale = false, int $maxPx = 900): array
    {
        $q = AnalyzerImage::query()->where('order_id', $orderId);
        if ($orderItemIds !== null) {
            $q->where(fn ($w) => $w->whereNull('order_item_id')->orWhereIn('order_item_id', $orderItemIds));
        }

        return $this->build($q, $greyscale, $maxPx);
    }

    /** @return array<string, list<array>> kind => pictures (for custom layouts) */
    public function byKind(array $images): array
    {
        $out = [];
        foreach ($images as $i) {
            $out[$i['kind']][] = $i;
        }

        return $out;
    }

    private function build($query, bool $greyscale, int $maxPx): array
    {
        $rows = $query->where('print_on_report', true)->where('match_status', 'matched')->get();
        $attachments = Attachment::query()->whereIn('id', $rows->pluck('attachment_id'))->where('status', 'ready')->get()->keyBy('id');
        $out = [];

        foreach ($rows->sortBy(fn (AnalyzerImage $r) => [AnalyzerImage::KIND_ORDER[$r->kind] ?? 9, $r->sort_order, $r->created_at])->values() as $r) {
            $a = $attachments[$r->attachment_id] ?? null;
            if ($a === null) {
                continue;
            }
            try {
                [$bytes, $mime, $w, $h] = $this->scale($this->files->contents($a), $greyscale, $maxPx);
            } catch (\Throwable) {
                continue; // a missing or unreadable file must not break the whole report
            }
            $out[] = [
                'id' => $r->id, 'kind' => $r->kind, 'caption' => $r->label ?: (self::CAPTIONS[$r->kind] ?? 'Analyzer image'), 'label' => $r->label, 'order_item_id' => $r->order_item_id,
                'mime' => $mime, 'width' => $w, 'height' => $h, 'data_uri' => 'data:'.$mime.';base64,'.base64_encode($bytes),
            ];
        }

        return $out;
    }

    /** @return array{0: string, 1: string, 2: int, 3: int} */
    private function scale(string $bytes, bool $greyscale, int $maxPx): array
    {
        $img = imagecreatefromstring($bytes);
        if ($img === false) {
            throw new \RuntimeException('not an image');
        }
        [$w, $h] = [imagesx($img), imagesy($img)];
        if (max($w, $h) > $maxPx) {
            $scaled = imagescale($img, (int) round($w * $maxPx / max($w, $h)), -1, IMG_BICUBIC);
            if ($scaled !== false) {
                $img = $scaled;
                [$w, $h] = [imagesx($img), imagesy($img)];
            }
        }
        // flat white background (a transparent histogram would print black on some RIPs)
        $flat = imagecreatetruecolor($w, $h);
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $img, 0, 0, 0, 0, $w, $h);
        if ($greyscale) {
            imagefilter($flat, IMG_FILTER_GRAYSCALE);
        }
        ob_start();
        imagepng($flat, null, 6);

        return [(string) ob_get_clean(), 'image/png', $w, $h];
    }
}
