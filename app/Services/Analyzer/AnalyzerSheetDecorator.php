<?php

namespace App\Services\Analyzer;

use App\Models\Platform\Attachment;
use App\Models\Result\AnalyzerImage;
use App\Models\Result\ResultConflict;
use App\Models\User;
use App\Services\Storage\AttachmentService;
use Illuminate\Support\Facades\DB;

/**
 * Adds the analyzer-specific parts to a result sheet payload without touching the sheet service itself:
 *   section.images        machine pictures of that test line (thumbnail + full link, print-on-report flag)
 *   sheet.order_images    pictures of the order that belong to no particular line
 *   row.conflict          the open manual-vs-machine question of a parameter (both values, instrument, run)
 *   row.result.instrument name of the analyzer that produced the value
 */
class AnalyzerSheetDecorator
{
    public function __construct(private AttachmentService $files) {}

    /** @param  array<string, mixed>  $sheet */
    public function decorate(array $sheet, User $user): array
    {
        $orderId = $sheet['order']['id'];
        $itemIds = [];
        foreach ($sheet['departments'] as $d) {
            foreach ($d['sections'] as $s) {
                $itemIds[] = $s['order_item_id'];
            }
        }

        $images = AnalyzerImage::query()->where('order_id', $orderId)->where('match_status', 'matched')->orderBy('sort_order')->orderBy('created_at')->get();
        $attachments = $images->isEmpty() ? collect() : Attachment::query()->whereIn('id', $images->pluck('attachment_id'))->where('status', 'ready')->get()->keyBy('id');
        $instruments = DB::table('instruments')->forCompany()->whereIn('id', $images->pluck('instrument_id')->all())->pluck('name', 'id');
        $canView = $user->can('results.view');
        $present = fn (AnalyzerImage $i) => $attachments->has($i->attachment_id) && $canView ? [
            'id' => $i->id, 'kind' => $i->kind, 'label' => $i->label, 'instrument' => $instruments[$i->instrument_id] ?? null, 'print_on_report' => $i->print_on_report,
            'width' => $i->width, 'height' => $i->height, 'created_at' => $i->created_at?->toIso8601String(),
            'thumb_url' => $this->files->signedUrl($attachments[$i->attachment_id], $user, true)['url'], 'url' => $this->files->signedUrl($attachments[$i->attachment_id], $user)['url'],
        ] : null;
        $byItem = $images->groupBy('order_item_id');

        $conflicts = $itemIds === [] ? collect() : ResultConflict::query()->whereIn('order_item_id', $itemIds)->where('status', 'pending')->get()->keyBy(fn ($c) => $c->order_item_id.'|'.$c->parameter_id);
        $instrumentNames = $conflicts->isEmpty() ? collect() : DB::table('instruments')->forCompany()->whereIn('id', $conflicts->pluck('instrument_id')->all())->pluck('name', 'id');
        $resultInstruments = [];

        foreach ($sheet['departments'] as $di => $d) {
            foreach ($d['sections'] as $si => $s) {
                $sheet['departments'][$di]['sections'][$si]['images'] = array_values(array_filter(($byItem[$s['order_item_id']] ?? collect())->map($present)->all()));
                foreach ($s['rows'] as $ri => $row) {
                    if (($row['kind'] ?? '') !== 'parameter') {
                        continue;
                    }
                    $c = $conflicts[$s['order_item_id'].'|'.$row['parameter_id']] ?? null;
                    if ($c !== null) {
                        $sheet['departments'][$di]['sections'][$si]['rows'][$ri]['conflict'] = [
                            'id' => $c->id, 'manual_value' => $c->manual_value, 'machine_value' => $c->machine_value, 'machine_unit' => $c->machine_unit, 'machine_flag' => $c->machine_flag,
                            'instrument' => $instrumentNames[$c->instrument_id] ?? null, 'run_id' => $c->run_id, 'created_at' => $c->created_at?->toIso8601String(),
                            'can_resolve' => (bool) ($s['can']['enter'] ?? false),
                        ];
                    }
                    if (($row['result']['source'] ?? null) === 'analyzer') {
                        $resultInstruments[] = $row['result']['id'];
                    }
                }
            }
        }

        if ($resultInstruments !== []) {
            $names = DB::table('results as r')->forCompany()->join('instruments as i', 'i.id', '=', 'r.instrument_id')->whereIn('r.id', $resultInstruments)->pluck('i.name', 'r.id');
            foreach ($sheet['departments'] as $di => $d) {
                foreach ($d['sections'] as $si => $s) {
                    foreach ($s['rows'] as $ri => $row) {
                        if (isset($row['result']['id']) && isset($names[$row['result']['id']])) {
                            $sheet['departments'][$di]['sections'][$si]['rows'][$ri]['result']['instrument'] = $names[$row['result']['id']];
                        }
                    }
                }
            }
        }

        $sheet['order_images'] = array_values(array_filter(($byItem[''] ?? collect())->map($present)->all()));

        return $sheet;
    }
}
