<?php

namespace App\Http\Controllers\Lab;

use App\Http\Controllers\Reports\ReportsController;
use App\Http\Requests\Lab\SampleTransferRequest;
use App\Models\Branch;
use App\Models\Order\Sample;
use App\Models\Order\SampleTransfer;
use App\Services\Lab\SampleTransferService;
use App\Services\Reports\Print\TransferManifestPrinter;
use App\Services\Reports\ReportAudit;
use App\Support\Lab\LabDay;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Response as InertiaResponse;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

/** Samples > Transfers: send tubes to another branch of the company, print the manifest, receive by scan. Rules live in SampleTransferService. */
class SampleTransferController extends LabController
{
    public function __construct(private SampleTransferService $transfers, private CurrentTenant $tenant) {}

    public function index(Request $request): InertiaResponse|JsonResponse
    {
        $this->allow('viewAny', SampleTransfer::class);
        $user = $request->user();
        $mine = $this->tenant->branchId() !== null ? [$this->tenant->branchId()] : $this->tenant->accessibleBranchIds($user);

        $list = QueryBuilder::for(SampleTransfer::query()
            ->join('samples', fn ($j) => $j->on('samples.id', '=', 'sample_transfers.sample_id')->on('samples.company_id', '=', 'sample_transfers.company_id'))
            ->join('orders', 'orders.id', '=', 'samples.order_id')->join('patients', 'patients.id', '=', 'orders.patient_id')->join('sample_types', 'sample_types.id', '=', 'samples.sample_type_id')
            ->join('branches as fb', 'fb.id', '=', 'sample_transfers.from_branch_id')->join('branches as tb', 'tb.id', '=', 'sample_transfers.to_branch_id')
            ->select(['sample_transfers.id', 'sample_transfers.manifest_no', 'sample_transfers.status', 'sample_transfers.from_branch_id', 'sample_transfers.to_branch_id', 'sample_transfers.courier', 'sample_transfers.temperature_note', 'sample_transfers.condition_note', 'sample_transfers.reason', 'sample_transfers.rejection_note',
                'sample_transfers.requested_at', 'sample_transfers.dispatched_at', 'sample_transfers.received_at', 'sample_transfers.rejected_at', 'sample_transfers.cancelled_at',
                'samples.barcode', 'sample_types.name as sample_type', 'orders.order_no', 'patients.mrn as patient_mrn', 'patients.name as patient_name', 'fb.name as from_branch', 'tb.name as to_branch']))
            ->allowedFilters(
                AllowedFilter::exact('status', 'sample_transfers.status'), AllowedFilter::exact('from_branch_id', 'sample_transfers.from_branch_id'), AllowedFilter::exact('to_branch_id', 'sample_transfers.to_branch_id'),
                AllowedFilter::exact('manifest_no', 'sample_transfers.manifest_no'), AllowedFilter::partial('barcode', 'samples.barcode'), AllowedFilter::partial('mrn', 'patients.mrn'), AllowedFilter::partial('order_no', 'orders.order_no'),
                AllowedFilter::callback('direction', fn ($q, $v) => match ($v) {
                    'in' => $q->whereIn('sample_transfers.to_branch_id', $mine), 'out' => $q->whereIn('sample_transfers.from_branch_id', $mine), default => $q,
                }),
                AllowedFilter::callback('open', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereIn('sample_transfers.status', ['requested', 'in_transit']) : $q),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('sample_transfers.requested_at', '>=', LabDay::start($v))),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('sample_transfers.requested_at', '<', LabDay::after($v))),
            )
            ->allowedSorts(AllowedSort::field('requested_at', 'sample_transfers.requested_at'), AllowedSort::field('dispatched_at', 'sample_transfers.dispatched_at'), AllowedSort::field('received_at', 'sample_transfers.received_at'), AllowedSort::field('status', 'sample_transfers.status'), AllowedSort::field('manifest_no', 'sample_transfers.manifest_no'), AllowedSort::field('barcode', 'samples.barcode'))
            ->defaultSort('-sample_transfers.requested_at')
            ->paginate($this->perPage($request))->withQueryString();

        $list->through(function ($t) {
            $t->patient = $this->initials((string) $t->patient_name);
            unset($t->patient_name);

            return $t;
        });

        return $this->page($request, 'Lab/Samples/Transfers', [
            'transfers' => $list, 'filters' => $request->query('filter', []),
            'branches' => Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'current_branch_id' => $this->tenant->branchId(),
            'can' => ['send' => $user->can('samples.transfer'), 'receive' => $user->can('samples.receive_transfer')],
        ]);
    }

    /** Scan helper: what is this tube, and may I send it / receive it here? Patient initials + MRN only. */
    public function lookup(Request $request): JsonResponse
    {
        $this->allow('viewAny', SampleTransfer::class);
        $barcode = $request->validate(['barcode' => ['required', 'string', 'regex:/^[A-Za-z0-9\-_.]{3,40}$/']])['barcode'];
        $sample = Sample::query()->where('barcode', $barcode)->first();
        $transfer = DB::table('sample_transfers as st')->join('samples as s', 's.id', '=', 'st.sample_id')->where('st.company_id', $this->tenant->companyId())->where('s.barcode', $barcode)->whereIn('st.status', SampleTransfer::LIVE)
            ->when($this->tenant->branchId() !== null, fn ($q) => $q->where(fn ($w) => $w->where('st.from_branch_id', $this->tenant->branchId())->orWhere('st.to_branch_id', $this->tenant->branchId())))
            ->first(['st.id', 'st.status', 'st.manifest_no', 'st.from_branch_id', 'st.to_branch_id']);

        // an unknown barcode is a normal scan result (answered 200 with a block reason), not an HTTP error the browser would log
        if ($sample === null && $transfer === null) {
            return response()->json(['data' => ['barcode' => $barcode, 'sample_type' => null, 'order_no' => null, 'status' => null, 'patient' => null, 'mrn' => null, 'transfer' => null, 'send_block' => 'not_found', 'receive_block' => 'no_transfer']]);
        }

        $row = DB::table('samples as s')->join('orders as o', 'o.id', '=', 's.order_id')->join('patients as p', 'p.id', '=', 'o.patient_id')->join('sample_types as t', 't.id', '=', 's.sample_type_id')
            ->where('s.barcode', $barcode)->where('s.company_id', $this->tenant->companyId())->first(['s.id', 's.status', 's.branch_id', 'o.order_no', 'p.name', 'p.mrn', 't.name as sample_type']);
        $accessible = $this->tenant->accessibleBranchIds($request->user());
        $current = $this->tenant->branchId();
        $ownBranch = $row !== null && in_array((string) $row->branch_id, $accessible, true) && ($current === null || $current === (string) $row->branch_id);

        $sendBlock = match (true) {
            $row === null || ! $ownBranch => 'not_your_branch', $transfer !== null => 'already_in_transfer', $row->status !== 'collected' => 'not_collected', default => null,
        };
        $receiveBlock = match (true) {
            $transfer === null => 'no_transfer', ! in_array((string) $transfer->to_branch_id, $accessible, true) || ($current !== null && $current !== (string) $transfer->to_branch_id) => 'wrong_branch',
            $transfer->status === 'received' => 'already_received', $transfer->status !== 'in_transit' => 'not_dispatched', default => null,
        };

        return response()->json(['data' => [
            'barcode' => $barcode, 'sample_type' => $row?->sample_type, 'order_no' => $row?->order_no, 'status' => $row?->status, 'patient' => $row ? $this->initials((string) $row->name) : null, 'mrn' => $row?->mrn,
            'transfer' => $transfer ? ['id' => $transfer->id, 'status' => $transfer->status, 'manifest_no' => $transfer->manifest_no] : null,
            'send_block' => $sendBlock, 'receive_block' => $receiveBlock,
        ]]);
    }

    public function store(SampleTransferRequest $request): JsonResponse|RedirectResponse
    {
        $this->allow('send', SampleTransfer::class);
        $r = $this->transfers->create($request->user(), $request->validated('barcodes'), $request->validated('to_branch_id'), $request->safe()->only(['reason', 'courier', 'temperature_note']), (bool) ($request->validated('send_now') ?? true));

        return $this->done($request, 'Manifest created.', ['manifest_no' => $r['manifest_no'], 'count' => $r['transfers']->count(), 'status' => $r['transfers']->first()->status], 201);
    }

    public function manifest(Request $request, string $manifest): JsonResponse
    {
        $this->allow('viewAny', SampleTransfer::class);

        return response()->json(['data' => $this->manifestData($manifest)]);
    }

    public function manifestPdf(Request $request, string $manifest, TransferManifestPrinter $printer, ReportAudit $audit): Response
    {
        $this->allow('viewAny', SampleTransfer::class);
        $d = $this->manifestData($manifest);
        $d['generated_by'] = $request->user()->name;
        $audit->custom((string) $this->tenant->companyId(), $d['from']['id'], 'transfer_manifest_printed', 'sample_transfer_manifest', $d['first_id'], null, ['manifest_no' => $manifest]);

        return ReportsController::pdfResponse($printer->render($d)['pdf'], 'manifest-'.$manifest.'.pdf', false);
    }

    public function dispatchManifest(Request $request, string $manifest): JsonResponse|RedirectResponse
    {
        $this->allow('send', SampleTransfer::class);
        $d = $request->validate(['courier' => ['nullable', 'string', 'max:120'], 'temperature_note' => ['nullable', 'string', 'max:120']]);

        return $this->done($request, 'Manifest sent.', ['manifest_no' => $manifest, 'count' => $this->transfers->dispatch($request->user(), $manifest, $d)->count()]);
    }

    public function cancelManifest(Request $request, string $manifest): JsonResponse|RedirectResponse
    {
        $this->allow('send', SampleTransfer::class);

        return $this->done($request, 'Manifest cancelled.', ['manifest_no' => $manifest, 'count' => $this->transfers->cancelManifest($request->user(), $manifest)->count()]);
    }

    public function cancel(Request $request, string $transfer): JsonResponse|RedirectResponse
    {
        $this->allow('send', SampleTransfer::class);

        return $this->done($request, 'Transfer cancelled.', ['id' => $this->transfers->cancel($request->user(), $transfer)->id]);
    }

    /** Bulk receive by scan: returns what worked and what did not (one bad tube never stops the rest). */
    public function receive(Request $request): JsonResponse
    {
        $this->allow('receive', SampleTransfer::class);
        $d = $request->validate(['barcodes' => ['required', 'array', 'min:1', 'max:200'], 'barcodes.*' => ['string', 'max:40'], 'condition_note' => ['nullable', 'string', 'max:255']]);

        return response()->json(['data' => $this->transfers->receive($request->user(), $d['barcodes'], $d['condition_note'] ?? null)]);
    }

    public function reject(Request $request, string $transfer): JsonResponse|RedirectResponse
    {
        $this->allow('receive', SampleTransfer::class);
        $note = $request->validate(['note' => ['required', 'string', 'min:3', 'max:255']])['note'];

        return $this->done($request, 'Tube refused and returned to the sender.', ['id' => $this->transfers->reject($request->user(), $transfer, $note)->id]);
    }

    /** @return array<string, mixed> */
    private function manifestData(string $manifest): array
    {
        $rows = SampleTransfer::query()->where('sample_transfers.manifest_no', $manifest)
            ->join('samples', fn ($j) => $j->on('samples.id', '=', 'sample_transfers.sample_id')->on('samples.company_id', '=', 'sample_transfers.company_id'))
            ->join('orders', 'orders.id', '=', 'samples.order_id')->join('patients', 'patients.id', '=', 'orders.patient_id')->join('sample_types', 'sample_types.id', '=', 'samples.sample_type_id')
            ->join('users as u', 'u.id', '=', 'sample_transfers.requested_by')
            ->orderBy('samples.barcode')
            ->get(['sample_transfers.*', 'samples.barcode', 'samples.id as sid', 'orders.order_no', 'patients.name as patient_name', 'patients.mrn', 'sample_types.name as sample_type', 'u.name as prepared_by']);

        abort_if($rows->isEmpty(), 404);
        $first = $rows->first();
        $branch = fn (string $id) => (array) DB::table('branches')->where('company_id', $first->company_id)->where('id', $id)->first(['id', 'code', 'name', 'address', 'city', 'phone']);
        $from = $branch($first->from_branch_id);
        $to = $branch($first->to_branch_id);
        $tests = DB::table('sample_order_items as soi')->join('order_items as oi', 'oi.id', '=', 'soi.order_item_id')->join('tests as t', 't.id', '=', 'oi.test_id')->whereIn('soi.sample_id', $rows->pluck('sid'))->get(['soi.sample_id', 't.code'])->groupBy('sample_id');
        $statuses = $rows->pluck('status')->unique();
        $overall = $statuses->count() === 1 ? $statuses->first() : ($statuses->contains('in_transit') ? 'in_transit' : ($statuses->contains('requested') ? 'requested' : 'mixed'));

        return [
            'manifest_no' => $manifest, 'first_id' => (string) $first->id, 'status' => $overall, 'company' => (string) DB::table('companies')->where('id', $first->company_id)->value('name'),
            'from' => $from + ['address' => trim(($from['address'] ?? '').' '.($from['city'] ?? ''))], 'to' => $to + ['address' => trim(($to['address'] ?? '').' '.($to['city'] ?? ''))],
            'courier' => $first->courier, 'temperature_note' => $first->temperature_note, 'reason' => $first->reason, 'prepared_by' => $first->prepared_by,
            'created_at' => Carbon::parse($first->requested_at)->format('d M Y H:i'), 'dispatched_at' => $first->dispatched_at ? Carbon::parse($first->dispatched_at)->format('d M Y H:i') : null,
            'items' => $rows->map(fn ($r) => [
                'transfer_id' => $r->id, 'barcode' => $r->barcode, 'sample_type' => $r->sample_type, 'initials' => $this->initials((string) $r->patient_name), 'mrn' => $r->mrn, 'order_no' => $r->order_no,
                'tests' => ($tests[$r->sid] ?? collect())->pluck('code')->implode(', '), 'status' => $r->status,
            ])->values()->all(),
        ];
    }

    /** "Ali Raza Khan" -> "A.R.K." : the manifest and lists never carry a full patient name. */
    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return $parts === [] ? '-' : collect($parts)->take(4)->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)).'.')->implode('');
    }
}
