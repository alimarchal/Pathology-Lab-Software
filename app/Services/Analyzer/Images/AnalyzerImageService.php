<?php

namespace App\Services\Analyzer\Images;

use App\Exceptions\LabRuleViolation;
use App\Models\Inventory\Instrument;
use App\Models\Order\Order;
use App\Models\Platform\Attachment;
use App\Models\Result\AnalyzerImage;
use App\Models\Result\AnalyzerMessage;
use App\Models\User;
use App\Services\Analyzer\DropFolder;
use App\Services\Analyzer\ParsedMessage;
use App\Services\Lab\LabAudit;
use App\Services\Storage\AttachmentService;
use Illuminate\Support\Facades\DB;

/**
 * Machine pictures (addendum 27): validate and re-encode (ImageSanitizer), store through AttachmentService (private disk, S3 or local,
 * encrypted as configured), link to the sample's order / order line by barcode, and remember what the picture is (histogram, ECG...).
 * A picture never prints on a report by itself: `print_on_report` follows the test template flag and is then a per-picture choice.
 * Pictures that match nothing are kept as `unmatched` and can be linked by a person later.
 */
class AnalyzerImageService
{
    public function __construct(private AttachmentService $files, private ImageSanitizer $sanitizer, private LabAudit $audit) {}

    /** @return array{stored: int, rejected: int} */
    public function ingestMessage(Instrument $instrument, ParsedMessage $parsed, AnalyzerMessage $message, string $source): array
    {
        $stored = 0;
        $rejected = $parsed->imageErrors;
        $limit = (int) config('analyzer.image.max_per_message');

        foreach ($parsed->images as $i => $img) {
            if ($i >= $limit) {
                $rejected += count($parsed->images) - $i;
                break;
            }
            try {
                $bytes = $img->bytes ?? ($img->reference === null ? null : DropFolder::read($instrument, $img->reference));
                if ($bytes === null) {
                    throw new ImageRejectedException('Referenced picture file not found in the instrument inbox.');
                }
                $this->store($instrument, $bytes, $img->barcode, $img->code, $img->label, $source, $message);
                $stored++;
            } catch (ImageRejectedException) {
                $rejected++;
            }
        }

        return ['stored' => $stored, 'rejected' => $rejected];
    }

    /**
     * @param  ?string  $kindHint  from a file name (`<barcode>__wbc_histogram.png`)
     *
     * @throws ImageRejectedException
     */
    public function store(Instrument $instrument, string $raw, ?string $barcode, string $code, ?string $label, string $source, ?AnalyzerMessage $message = null, ?string $kindHint = null): AnalyzerImage
    {
        $clean = $this->sanitizer->clean($raw);
        $sha = hash('sha256', $clean['bytes']);
        $barcode = $barcode === null ? null : mb_substr(trim($barcode), 0, 80);
        $barcode = $barcode === '' ? null : $barcode;

        $dup = AnalyzerImage::query()->join('attachments as a', 'a.id', '=', 'analyzer_images.attachment_id')->where('analyzer_images.instrument_id', $instrument->id)
            ->where('a.checksum_sha256', $sha)->where('analyzer_images.code', mb_substr($code, 0, 60))
            ->where(fn ($q) => $barcode === null ? $q->whereNull('analyzer_images.barcode_hint') : $q->where('analyzer_images.barcode_hint', $barcode))->first(['analyzer_images.*']);
        if ($dup !== null) {
            return $dup;
        }

        $match = $this->match($instrument, $barcode);
        $kind = $kindHint !== null && in_array($kindHint, AnalyzerImage::KINDS, true) ? $kindHint : $this->classify($instrument, $code, $label);

        return DB::transaction(function () use ($instrument, $clean, $barcode, $code, $label, $source, $message, $match, $kind) {
            $attachable = $match === null ? $instrument : Order::query()->findOrFail($match['order_id']);
            $attachment = $this->files->store($attachable, $clean['bytes'], 'analyzer_image', null, 'machine-'.$kind.'.'.($clean['mime'] === 'image/jpeg' ? 'jpg' : 'png'), $label, 'analyzer_images');

            return AnalyzerImage::query()->create([
                'branch_id' => $instrument->branch_id, 'attachment_id' => $attachment->id, 'instrument_id' => $instrument->id, 'analyzer_message_id' => $message?->id,
                'order_id' => $match['order_id'] ?? null, 'order_item_id' => $match['order_item_id'] ?? null, 'sample_id' => $match['sample_id'] ?? null,
                'kind' => $kind, 'label' => $label === null ? null : mb_substr($label, 0, 120), 'code' => mb_substr($code, 0, 60), 'barcode_hint' => $barcode,
                'match_status' => $match === null ? 'unmatched' : 'matched', 'print_on_report' => (bool) ($match['print'] ?? false),
                'sort_order' => AnalyzerImage::KIND_ORDER[$kind] ?? 9, 'source' => $source, 'width' => $clean['width'], 'height' => $clean['height'],
            ]);
        });
    }

    /** Person links a picture that matched nothing (wrong or missing barcode). */
    public function link(AnalyzerImage $image, string $orderId, ?string $orderItemId, User $by): AnalyzerImage
    {
        return DB::transaction(function () use ($image, $orderId, $orderItemId, $by) {
            $image = AnalyzerImage::query()->whereKey($image->id)->lockForUpdate()->firstOrFail();
            $order = Order::query()->whereKey($orderId)->first() ?? throw new LabRuleViolation('Order not found.', 'not_found', 404);
            $item = DB::table('order_items as oi')->join('tests as t', 't.id', '=', 'oi.test_id')->where('oi.order_id', $order->id)->where('oi.item_type', 'test')->where('oi.status', '<>', 'cancelled')
                ->when($orderItemId, fn ($q) => $q->where('oi.id', $orderItemId))->orderBy('t.sort_order')->first(['oi.id', 't.print_analyzer_images']);
            if ($orderItemId !== null && $item === null) {
                throw new LabRuleViolation('That test is not on this order.', 'order_item_required', 422);
            }

            $image->forceFill([
                'order_id' => $order->id, 'order_item_id' => $item->id ?? null, 'match_status' => 'matched', 'print_on_report' => (bool) ($item->print_analyzer_images ?? false),
            ])->save();
            Attachment::query()->whereKey($image->attachment_id)->update(['attachable_type' => $order->getMorphClass(), 'attachable_id' => $order->id]);
            $this->audit->custom((string) $image->company_id, $image->branch_id, 'analyzer_image_linked', 'analyzer_image', $image->id, null, ['order_id' => $order->id, 'by' => $by->getKey()]);

            return $image;
        });
    }

    public function setPrint(AnalyzerImage $image, bool $print, User $by): AnalyzerImage
    {
        if ($image->match_status !== 'matched') {
            throw new LabRuleViolation('Link this picture to an order first.', 'image_unmatched', 409);
        }
        if ($image->print_on_report !== $print) {
            $image->forceFill(['print_on_report' => $print, 'print_changed_by' => $by->getKey(), 'print_changed_at' => now()])->save();
            $this->audit->custom((string) $image->company_id, $image->branch_id, $print ? 'analyzer_image_print_on' : 'analyzer_image_print_off', 'analyzer_image', $image->id, ['print_on_report' => ! $print], ['print_on_report' => $print]);
        }

        return $image;
    }

    public function destroy(AnalyzerImage $image, User $by): void
    {
        DB::transaction(function () use ($image, $by) {
            $attachment = Attachment::query()->whereKey($image->attachment_id)->first();
            $image->delete();
            if ($attachment !== null) {
                $this->files->delete($attachment);
            }
            $this->audit->custom((string) $image->company_id, $image->branch_id, 'analyzer_image_deleted', 'analyzer_image', $image->id, null, ['by' => $by->getKey()]);
        });
    }

    public function classify(Instrument $instrument, string $code, ?string $label): string
    {
        if ($instrument->profile_id !== null) {
            $k = DB::table('analyzer_profile_maps')->forCompany()->where('profile_id', $instrument->profile_id)->whereNotNull('image_kind')->whereRaw('lower(analyzer_code) = ?', [mb_strtolower($code)])->value('image_kind');
            if (is_string($k) && in_array($k, AnalyzerImage::KINDS, true)) {
                return $k;
            }
        }
        $t = ' '.trim((string) preg_replace('/[^a-z0-9]+/u', ' ', mb_strtolower($code.' '.($label ?? '')))).' '; // WBC_HIST and WBC-HIST read as words
        $kind = match (true) {
            (bool) preg_match('/\bwbc\b|\bwdf\b|\bwnr\b|leuk/', $t) && (bool) preg_match('/hist|dist/', $t) => 'wbc_histogram',
            (bool) preg_match('/\brbc\b|erythro/', $t) => 'rbc_histogram',
            (bool) preg_match('/\bplt\b|thromb|platelet/', $t) => 'plt_histogram',
            (bool) preg_match('/scat|\bdiff\b|\bbaso\b|dscat|\bwdf\b|\bwnr\b|cytogram/', $t) => 'scattergram',
            (bool) preg_match('/urin|sediment|\bufc\b|\bsed\b/', $t) => 'urine_image',
            (bool) preg_match('/\becg\b|\bekg\b|electrocard/', $t) => 'ecg',
            (bool) preg_match('/\busg?\b|ultrason|sonogra/', $t) => 'ultrasound',
            (bool) preg_match('/micro|slide|\bcell\b/', $t) => 'microscope',
            default => null,
        };
        $default = $instrument->image_kind !== null && in_array($instrument->image_kind, AnalyzerImage::KINDS, true) ? $instrument->image_kind : 'other';

        return $kind ?? $default;
    }

    /** @return array{order_id: string, order_item_id: ?string, sample_id: ?string, print: bool}|null */
    private function match(Instrument $instrument, ?string $barcode): ?array
    {
        if ($barcode === null) {
            return null;
        }
        $company = $instrument->company_id;

        $sample = DB::table('samples')->where('company_id', $company)->where('barcode', $barcode)->where('status', '<>', 'rejected')->first(['id', 'order_id']);
        if ($sample !== null) {
            $items = DB::table('sample_order_items as soi')->join('order_items as oi', 'oi.id', '=', 'soi.order_item_id')->join('tests as t', 't.id', '=', 'oi.test_id')
                ->where('soi.sample_id', $sample->id)->where('oi.status', '<>', 'cancelled')->where('oi.item_type', 'test')->orderBy('t.sort_order')
                ->get(['oi.id', 'oi.test_id', 't.print_analyzer_images']);
            $mapped = $items->isEmpty() ? collect() : DB::table('analyzer_test_maps as m')->forCompany()->join('test_parameters as tp', 'tp.id', '=', 'm.parameter_id')
                ->where('m.instrument_id', $instrument->id)->whereIn('tp.test_id', $items->pluck('test_id'))->pluck('tp.test_id');
            $item = $items->first(fn ($x) => $mapped->contains($x->test_id)) ?? $items->first();

            return ['order_id' => $sample->order_id, 'order_item_id' => $item?->id, 'sample_id' => $sample->id, 'print' => (bool) ($item?->print_analyzer_images ?? false)];
        }

        // ECG / ultrasound / microscope software usually knows the order (accession) number, not a tube barcode
        $order = DB::table('orders')->where('company_id', $company)->where('order_no', $barcode)->where('status', '<>', 'cancelled')->first(['id']);
        if ($order === null) {
            return null;
        }
        $item = DB::table('order_items as oi')->forCompany()->join('tests as t', 't.id', '=', 'oi.test_id')->where('oi.order_id', $order->id)->where('oi.status', '<>', 'cancelled')->where('oi.item_type', 'test')
            ->orderByRaw('(t.department_id = ?) DESC', [$instrument->department_id])->orderBy('t.sort_order')->first(['oi.id', 't.print_analyzer_images']);

        return ['order_id' => $order->id, 'order_item_id' => $item?->id, 'sample_id' => null, 'print' => (bool) ($item?->print_analyzer_images ?? false)];
    }
}
