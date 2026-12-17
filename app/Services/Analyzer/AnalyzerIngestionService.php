<?php

namespace App\Services\Analyzer;

use App\Exceptions\LabRuleViolation;
use App\Models\Inventory\Instrument;
use App\Models\Result\AnalyzerMessage;
use App\Models\Result\AnalyzerReviewItem;
use App\Models\Result\Result;
use App\Models\User;
use App\Notifications\CriticalResultNeedsCall;
use App\Notifications\ResultReadyToVerify;
use App\Services\Lab\LabNotifier;
use App\Services\Lab\OrderStatusSync;
use App\Services\Results\ResultComputer;
use App\Services\Results\ResultEntryService;
use App\Services\Results\SheetContext;
use App\Services\Results\SheetLoader;
use App\Support\Lab\FlagCalculator;
use App\Support\Lab\SystemUsers;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Instrument -> LIS. The raw message is stored first (encrypted, idempotent per instrument+sha256), then each analyte is mapped
 * through analyzer_test_maps and the sample barcode to an order line. Mapped values become `entered` results (source=analyzer,
 * written by the system analyzer user); anything uncertain goes to the review queue instead. Nothing here releases a result
 * to a patient: verification / approval stay with the department workflow (auto-verify is the only exception, and it is rule based).
 */
class AnalyzerIngestionService
{
    /** Instrument flags that mean "do not trust this number blindly". */
    private const OK_FLAGS = ['', 'N', 'H', 'L', 'HH', 'LL', 'A', 'AA', '>', '<', 'U', 'D'];

    /** @var list<AnalyzerParser> */
    private array $parsers;

    public function __construct(
        private CurrentTenant $tenant, private SheetLoader $loader, private ResultComputer $computer, private ResultEntryService $entry,
        private OrderStatusSync $status, private LabNotifier $notifier,
    ) {
        $this->parsers = [new Hl7OruR01Parser, new AstmE1394Parser, new CsvResultParser];
    }

    public function parserFor(Instrument $instrument, string $payload): AnalyzerParser
    {
        foreach ($this->parsers as $p) {
            if ($p->format() === $instrument->interface_type && $p->supports($payload)) {
                return $p;
            }
        }
        foreach ($this->parsers as $p) {
            if ($p->supports($payload)) {
                return $p;
            }
        }
        throw new AnalyzerParseException('Unrecognised message format.');
    }

    /** @return array{message_id: string, status: string, created: int, queued: int, duplicate: bool} */
    public function ingest(Instrument $instrument, string $payload, ?string $forceFormat = null): array
    {
        if ($payload === '' || strlen($payload) > 2_000_000) {
            throw new AnalyzerParseException('Empty or oversized message.');
        }
        $parser = $forceFormat === 'file' ? new CsvResultParser : $this->parserFor($instrument, $payload);
        $parsed = $parser->parse($payload); // structural problems fail before anything is stored

        $hash = hash('sha256', $payload);
        $message = $this->storeMessage($instrument, $parser->format(), $payload, $hash, $parsed);
        if ($message === null) {
            $existing = AnalyzerMessage::query()->where('instrument_id', $instrument->id)->where('payload_sha256', $hash)->firstOrFail();

            return ['message_id' => $existing->id, 'status' => 'duplicate', 'created' => 0, 'queued' => 0, 'duplicate' => true];
        }

        try {
            [$created, $queued] = DB::transaction(fn () => $this->process($instrument, $message, $parsed));
            $message->forceFill(['status' => $queued > 0 ? ($created > 0 ? 'partial' : 'processed') : 'processed', 'results_created' => min(32000, $created), 'results_queued' => min(32000, $queued), 'processed_at' => now()])->save();
        } catch (Throwable $e) {
            report($e);
            $message->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'processed_at' => now()])->save();

            return ['message_id' => $message->id, 'status' => 'failed', 'created' => 0, 'queued' => 0, 'duplicate' => false];
        }

        DB::table('instruments')->where('id', $instrument->id)->update(['last_message_at' => now()]);

        return ['message_id' => $message->id, 'status' => $message->status, 'created' => $created, 'queued' => $queued, 'duplicate' => false];
    }

    /** Accept a queued value: the technician says which parameter / order line it belongs to when the machine could not. */
    public function accept(AnalyzerReviewItem $item, User $by, ?string $parameterId = null, ?string $orderItemId = null, ?string $value = null, bool $rememberMapping = false): Result
    {
        if (! $by->can('analyzer.review')) {
            throw new LabRuleViolation('You are not allowed to review analyzer values.', 'forbidden', 403);
        }

        return DB::transaction(function () use ($item, $by, $parameterId, $orderItemId, $value, $rememberMapping) {
            $item = AnalyzerReviewItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ($item->status !== 'pending') {
                throw new LabRuleViolation('This value was already reviewed.', 'already_resolved', 409);
            }
            $parameterId ??= $item->parameter_id;
            if ($parameterId === null) {
                throw new LabRuleViolation('Choose the parameter this value belongs to.', 'parameter_required', 422);
            }
            $raw = trim((string) ($value ?? ($item->value_text ?? '')));
            if ($raw === '') {
                throw new LabRuleViolation('The value is empty.', 'value_required', 422);
            }

            $itemId = $orderItemId ?? $this->orderItemFor($item->sample_id, $parameterId)
                ?? throw new LabRuleViolation('Choose the order line this value belongs to.', 'order_item_required', 422);
            $line = DB::table('order_items as oi')->join('tests as t', 't.id', '=', 'oi.test_id')->join('test_parameters as tp', 'tp.test_id', '=', 't.id')
                ->where('oi.id', $itemId)->where('tp.id', $parameterId)->where('oi.status', '<>', 'cancelled')->first(['oi.order_id', 'oi.id']);
            if ($line === null) {
                throw new LabRuleViolation('That parameter is not part of that order line.', 'parameter_mismatch', 422);
            }

            if ($rememberMapping && $item->parameter_id === null) {
                DB::table('analyzer_test_maps')->insertOrIgnore([
                    'id' => (string) Str::uuid7(), 'company_id' => $item->company_id, 'instrument_id' => $item->instrument_id, 'parameter_id' => $parameterId,
                    'analyzer_code' => $item->analyzer_code, 'multiplier' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $message = AnalyzerMessage::query()->findOrFail($item->analyzer_message_id);
            $ctx = $this->loader->load($line->order_id);
            $written = $this->write($ctx, [$itemId => [$parameterId => ['value' => $raw, 'run' => $message->run_id]]], $message, $item->instrument_id, $by);
            $result = $written['results'][0] ?? throw new LabRuleViolation('The value could not be stored.', 'not_stored', 409);

            $item->forceFill(['status' => 'accepted', 'resolved_by' => $by->getKey(), 'resolved_at' => now(), 'resolved_result_id' => $result->id, 'sample_id' => $item->sample_id])->save();
            $this->finish($ctx->order->id, $written, $by);

            return $result;
        });
    }

    public function reject(AnalyzerReviewItem $item, User $by, ?string $note = null): AnalyzerReviewItem
    {
        if (! $by->can('analyzer.review')) {
            throw new LabRuleViolation('You are not allowed to review analyzer values.', 'forbidden', 403);
        }
        $item = AnalyzerReviewItem::query()->whereKey($item->id)->where('status', 'pending')->firstOrFail();
        $item->forceFill(['status' => 'rejected', 'resolved_by' => $by->getKey(), 'resolved_at' => now(), 'resolution_note' => $note === null ? null : mb_substr($note, 0, 500)])->save();

        return $item;
    }

    // ------------------------------------------------------------------ internals

    private function storeMessage(Instrument $instrument, string $format, string $payload, string $hash, ParsedMessage $parsed): ?AnalyzerMessage
    {
        try {
            return DB::transaction(fn () => AnalyzerMessage::create([
                'branch_id' => $instrument->branch_id, 'instrument_id' => $instrument->id, 'protocol' => $format, 'external_message_id' => $parsed->controlId === null ? null : mb_substr($parsed->controlId, 0, 80),
                'run_id' => $parsed->runId === null ? null : mb_substr($parsed->runId, 0, 60), 'sample_barcode' => $parsed->firstBarcode() === null ? null : mb_substr($parsed->firstBarcode(), 0, 60),
                'payload' => $payload, 'payload_sha256' => $hash, 'status' => 'received', 'received_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /** @return array{0: int, 1: int} created, queued */
    private function process(Instrument $instrument, AnalyzerMessage $message, ParsedMessage $parsed): array
    {
        $maps = DB::table('analyzer_test_maps')->where('instrument_id', $instrument->id)->where('is_active', true)->get()->keyBy(fn ($m) => mb_strtoupper($m->analyzer_code));
        $barcodes = collect($parsed->results)->pluck('barcode')->filter()->unique()->values();
        $samples = $barcodes->isEmpty() ? collect() : DB::table('samples')->where('company_id', $instrument->company_id)->whereIn('barcode', $barcodes)->get(['id', 'barcode', 'status', 'order_id'])->keyBy('barcode');
        $links = $samples->isEmpty() ? collect() : DB::table('sample_order_items as soi')->join('order_items as oi', 'oi.id', '=', 'soi.order_item_id')->join('test_parameters as tp', 'tp.test_id', '=', 'oi.test_id')
            ->whereIn('soi.sample_id', $samples->pluck('id'))->where('oi.status', '<>', 'cancelled')->get(['soi.sample_id', 'oi.id as item_id', 'oi.order_id', 'tp.id as parameter_id'])->groupBy('sample_id');

        $queue = [];
        $byOrder = []; // order_id => item_id => parameter_id => entry
        $seen = [];

        foreach ($parsed->results as $r) {
            $base = ['analyzer_code' => mb_substr($r->code, 0, 40), 'value_text' => mb_substr($r->value, 0, 2000), 'unit' => $r->unit === null ? null : mb_substr($r->unit, 0, 30), 'raw_flag' => $r->flag === null ? null : mb_substr($r->flag, 0, 20)];
            $map = $maps[mb_strtoupper($r->code)] ?? null;
            $sample = $r->barcode === null ? null : ($samples[$r->barcode] ?? null);
            $base += ['sample_id' => $sample?->id, 'parameter_id' => $map?->parameter_id];

            if ($map === null) {
                $queue[] = $base + ['reason' => 'unmapped_code'];

                continue;
            }
            if ($sample === null || $sample->status === 'rejected') {
                $queue[] = $base + ['reason' => 'unmatched_sample'];

                continue;
            }
            $link = ($links[$sample->id] ?? collect())->firstWhere('parameter_id', $map->parameter_id);
            if ($link === null) {
                $queue[] = $base + ['reason' => 'unmatched_sample'];

                continue;
            }

            $raw = $this->scale($r->value, (float) $map->multiplier);
            $flag = strtoupper((string) $r->flag);
            if ($raw === '' || ! preg_match('/^[\x20-\x7E\x{00A0}-\x{FFFF}]+$/u', $raw)) {
                $queue[] = $base + ['reason' => 'invalid_value'];

                continue;
            }
            if (! in_array($flag, self::OK_FLAGS, true) || in_array(strtoupper((string) $r->status), ['P', 'I', 'X', 'D'], true)) {
                $queue[] = $base + ['reason' => 'flagged'];

                continue;
            }
            $dupKey = $link->item_id.'|'.$map->parameter_id;
            if (isset($seen[$dupKey])) {
                $queue[] = $base + ['reason' => 'duplicate'];

                continue;
            }
            $seen[$dupKey] = true;
            $byOrder[$link->order_id][$link->item_id][$map->parameter_id] = ['value' => $raw, 'run' => $parsed->runId, 'base' => $base];
        }

        $system = User::query()->findOrFail(SystemUsers::analyzer((string) $instrument->company_id));
        $created = 0;

        foreach ($byOrder as $orderId => $entries) {
            $ctx = $this->loader->load($orderId);
            $existing = $ctx->results;
            foreach ($entries as $itemId => $params) {
                foreach ($params as $pid => $entry) {
                    $old = $existing[$ctx->key($itemId, $pid)] ?? null;
                    // never overwrite a person's work or a released value; re-runs may replace an unverified analyzer value
                    if ($old !== null && (in_array($old->status, ['verified', 'approved', 'amended'], true) || ($old->source !== 'analyzer' && $old->status === 'entered'))) {
                        $queue[] = $entry['base'] + ['reason' => 'duplicate'];
                        unset($entries[$itemId][$pid]);
                    }
                }
            }
            $entries = array_filter($entries);
            if ($entries === []) {
                continue;
            }
            $written = $this->write($ctx, $entries, $message, $instrument->id, $system, $queue);
            $created += count($written['results']);
            $this->finish($orderId, $written, $system);
        }

        foreach ($queue as $q) {
            AnalyzerReviewItem::create($q + ['branch_id' => $instrument->branch_id, 'analyzer_message_id' => $message->id, 'instrument_id' => $instrument->id, 'status' => 'pending']);
        }

        return [$created, count($queue)];
    }

    /**
     * @param  array<string, array<string, array{value: string, run?: ?string, base?: array}>>  $entries  item => parameter => entry
     * @param  list<array<string, mixed>>  $queue  receives invalid values
     * @return array{results: list<Result>, criticals: list<array{0: string, 1: string}>}
     */
    private function write(SheetContext $ctx, array $entries, AnalyzerMessage $message, string $instrumentId, User $by, array &$queue = []): array
    {
        $results = [];
        $criticals = [];
        $existing = Result::query()->whereIn('id', $ctx->results->pluck('id'))->lockForUpdate()->get()->keyBy('id');
        $samples = DB::table('sample_order_items as soi')->join('samples as s', 's.id', '=', 'soi.sample_id')->whereIn('soi.order_item_id', array_keys($entries))->where('s.status', '<>', 'rejected')
            ->get(['soi.order_item_id', 'soi.sample_id'])->groupBy('order_item_id')->filter(fn ($g) => $g->count() === 1)->map(fn ($g) => $g->first()->sample_id);

        foreach ($entries as $itemId => $params) {
            $inputs = array_map(fn ($e) => $e['value'], $params);
            $errors = [];
            $computed = $this->computer->section($ctx, $itemId, $inputs, $errors);
            foreach ($errors as $pid => $msg) {
                $queue[] = ($params[$pid]['base'] ?? ['analyzer_code' => '?', 'sample_id' => null, 'parameter_id' => $pid]) + ['reason' => 'invalid_value'];
                unset($params[$pid]);
            }
            $touched = array_fill_keys(array_keys($params), true);
            foreach (($ctx->paramsByTest[$ctx->items[$itemId]->test_id] ?? collect())->where('result_type', 'formula') as $f) {
                $touched[$f->id] = true;
            }

            foreach ($touched as $pid => $_) {
                $c = $computed[$pid] ?? null;
                $old = isset($ctx->results[$ctx->key($itemId, $pid)]) ? $existing[$ctx->results[$ctx->key($itemId, $pid)]->id] : null;
                if ($c === null || ($old !== null && in_array($old->status, ['verified', 'approved', 'amended'], true))) {
                    continue;
                }
                $r = $old ?? new Result;
                $changed = $old === null || $old->value_text !== $c['value_text'];
                $isInput = isset($params[$pid]);
                $r->forceFill([
                    'order_item_id' => $itemId, 'parameter_id' => $pid, 'sample_id' => $samples[$itemId] ?? null,
                    'value_text' => $c['value_text'], 'value_numeric' => $c['value_numeric'], 'unit_snapshot' => $c['unit'], 'flag' => $c['flag'],
                    'reference_range_id' => $c['reference_range_id'], 'ref_low' => $c['ref_low'], 'ref_high' => $c['ref_high'],
                    'ref_critical_low' => $c['ref_critical_low'], 'ref_critical_high' => $c['ref_critical_high'], 'ref_text' => $c['ref_text'],
                    'delta_percent' => $c['delta_percent'], 'delta_flag' => $c['delta_flag'], 'previous_result_id' => $c['previous_result_id'],
                    'status' => 'entered', 'is_default_value' => false, 'entered_by' => $by->getKey(), 'entered_at' => now(),
                    'source' => $isInput ? 'analyzer' : ($old?->source ?? 'analyzer'), 'instrument_id' => $isInput ? $instrumentId : $old?->instrument_id,
                    'instrument_run_id' => $isInput ? ($params[$pid]['run'] ?? $message->run_id) : $old?->instrument_run_id, 'analyzer_message_id' => $isInput ? $message->id : $old?->analyzer_message_id,
                ])->save();
                $results[] = $r;
                if (FlagCalculator::isCritical($c['flag']) && $changed) {
                    $criticals[] = [$r->id, (string) $ctx->paramsByTest[$ctx->items[$itemId]->test_id]->firstWhere('id', $pid)?->name];
                }
            }
        }

        return ['results' => $results, 'criticals' => $criticals];
    }

    private function finish(string $orderId, array $written, User $by): void
    {
        if ($written['results'] === []) {
            return;
        }
        $order = DB::table('orders')->where('id', $orderId)->first(['id', 'order_no', 'branch_id']);
        $this->entry->refreshItems(collect($written['results'])->pluck('order_item_id')->unique()->all());
        $this->status->refresh($orderId);
        $this->entry->autoVerify(collect($written['results'])->pluck('id')->all());

        foreach ($written['criticals'] as [$rid, $name]) {
            $this->notifier->toPermission('results.notify_critical', new CriticalResultNeedsCall($rid, $orderId, $name), $order->branch_id);
        }
        $this->notifier->toPermission('results.verify', new ResultReadyToVerify($orderId, $order->order_no, count($written['results'])), $order->branch_id, [$by->getKey()]);
    }

    private function orderItemFor(?string $sampleId, string $parameterId): ?string
    {
        if ($sampleId === null) {
            return null;
        }

        return DB::table('sample_order_items as soi')->join('order_items as oi', 'oi.id', '=', 'soi.order_item_id')->join('test_parameters as tp', 'tp.test_id', '=', 'oi.test_id')
            ->where('soi.sample_id', $sampleId)->where('tp.id', $parameterId)->where('oi.status', '<>', 'cancelled')->value('oi.id');
    }

    /** Apply the instrument->catalog unit multiplier to plain numbers; qualitative / qualified values pass through untouched. */
    private function scale(string $value, float $multiplier): string
    {
        $value = trim($value);
        if ($multiplier === 1.0 || ! preg_match('/^[+-]?\d+(\.\d+)?$/', $value)) {
            return $value;
        }

        return rtrim(rtrim(number_format((float) $value * $multiplier, 6, '.', ''), '0'), '.');
    }
}
