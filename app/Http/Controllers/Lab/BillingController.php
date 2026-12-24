<?php

namespace App\Http\Controllers\Lab;

use App\Http\Requests\Lab\ApprovalOpenRequest;
use App\Http\Requests\Lab\PaymentRequest;
use App\Http\Requests\Lab\ReasonRequest;
use App\Http\Requests\Lab\WaiveRequest;
use App\Models\Billing\ApprovalRequest;
use App\Models\Billing\Invoice;
use App\Services\DiscountAuthority;
use App\Services\Lab\ApprovalRequestService;
use App\Services\Lab\DiscountTypes;
use App\Services\Lab\PaymentService;
use App\Support\Lab\LabDay;
use App\Support\Lab\Money;
use App\Support\Perf\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

/** Invoices, payments and the maker-checker approvals (discount above limit, waiver, refund). */
class BillingController extends LabController
{
    public function __construct(private PaymentService $payments, private ApprovalRequestService $approvals) {}

    public function invoices(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', Invoice::class);

        $list = QueryBuilder::for(Invoice::query()->join('patients', 'patients.id', '=', 'invoices.patient_id')
            ->select(['invoices.id', 'invoices.invoice_no', 'invoices.order_id', 'invoices.patient_id', 'invoices.corporate_client_id', 'invoices.status', 'invoices.due_date', 'invoices.subtotal', 'invoices.discount_total', 'invoices.tax_total', 'invoices.total', 'invoices.amount_paid', 'invoices.balance', 'invoices.created_at', 'patients.name as patient_name', 'patients.mrn as patient_mrn']))
            ->allowedFilters(
                AllowedFilter::exact('status', 'invoices.status'), AllowedFilter::exact('patient_id', 'invoices.patient_id'), AllowedFilter::exact('corporate_client_id', 'invoices.corporate_client_id'),
                AllowedFilter::exact('order_id', 'invoices.order_id'), AllowedFilter::exact('created_by', 'invoices.created_by'),
                AllowedFilter::partial('invoice_no', 'invoices.invoice_no'), AllowedFilter::partial('patient_name', 'patients.name'),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('invoices.created_at', '>=', LabDay::start($v))),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('invoices.created_at', '<', LabDay::after($v))),
                AllowedFilter::callback('due_before', fn ($q, $v) => $q->where('invoices.due_date', '<', $v)),
                AllowedFilter::callback('outstanding', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('invoices.status', '<>', 'void')->whereRaw('invoices.balance > 0') : $q),
                AllowedFilter::callback('overdue', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('invoices.status', '<>', 'void')->whereRaw('invoices.balance > 0')->whereRaw(Invoice::dueDaySql().' < ?', [LabDay::today()]) : $q),
            )
            ->allowedSorts(AllowedSort::field('created_at', 'invoices.created_at'), AllowedSort::field('invoice_no', 'invoices.invoice_no'), AllowedSort::field('total', 'invoices.total'), AllowedSort::field('balance', 'invoices.balance'), AllowedSort::field('due_date', 'invoices.due_date'), AllowedSort::field('status', 'invoices.status'))
            ->defaultSort('-invoices.created_at');

        // capped total (exact up to 10,000 then "10,000+"): counting a million invoices on every page view is what made this list slow
        $cap = [];
        $list = $list->paginate($this->perPage($request), ['*'], 'page', null, Pagination::cappedTotal($list, $cap))->withQueryString();

        return $this->page($request, 'Lab/Billing/Invoices', ['invoices' => $list, 'invoices_total_capped' => $cap['capped'] ?? false, 'filters' => $request->query('filter', [])]);
    }

    public function showInvoice(Request $request, string $invoice): Response|JsonResponse
    {
        $model = Invoice::query()->with(['invoiceItems', 'payments', 'discounts'])->findOrFail($invoice);
        $this->allow('view', $model);
        $patient = $model->patient()->first(['id', 'name', 'mrn']);

        return $this->page($request, 'Lab/Billing/InvoiceShow', ['invoice' => $model, 'patient' => $patient?->only(['id', 'name', 'mrn']), 'refunds' => DB::table('refunds')->forCompany()->whereIn('payment_id', $model->payments->pluck('id'))->get(), 'approvals' => ApprovalRequest::query()->where(fn ($q) => $q->where(fn ($i) => $i->where('subject_type', 'invoice')->where('subject_id', $model->id))->orWhere(fn ($p) => $p->where('subject_type', 'payment')->whereIn('subject_id', $model->payments->pluck('id'))))->latest()->get()]);
    }

    public function pay(PaymentRequest $request, string $invoice): JsonResponse|RedirectResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        $this->allow('pay', $model);
        $p = $this->payments->record($model, $request->validated('method'), Money::cents($request->validated('amount')), $request->user(), $request->validated('reference'));

        return $this->done($request, 'Payment recorded.', ['payment' => $p->only(['id', 'receipt_no', 'method', 'amount', 'status']), 'invoice' => $model->refresh()->only(['id', 'invoice_no', 'status', 'total', 'amount_paid', 'balance'])], 201);
    }

    /** Discount on an existing invoice, by type or free text. Above the person's limit it becomes an approval request. */
    public function discount(Request $request, string $invoice): JsonResponse|RedirectResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        $this->allow('view', $model);
        $d = $request->validate([
            'mode' => ['required', 'in:percent,amount'], 'value' => ['required', 'numeric', 'gt:0', 'max:99999999'], 'type' => ['nullable', 'string', 'max:40'],
            'reason' => ['required_without:type', 'nullable', 'string', 'min:3', 'max:255'],
        ]);
        $r = $this->approvals->discountInvoice($model, $d, $request->user());

        return $this->done($request, $r['applied'] ? 'Discount given.' : 'Request sent for approval.', ['applied' => $r['applied'], 'approval' => $r['approval']?->only(['id', 'kind', 'status']), 'invoice' => $model->refresh()->only(['id', 'invoice_no', 'status', 'total', 'discount_total', 'amount_paid', 'balance'])], $r['applied'] ? 200 : 202);
    }

    /** What the person at the counter may choose from, and how much they may give without asking. */
    public function discountTypes(Request $request, DiscountTypes $types, DiscountAuthority $authority): JsonResponse
    {
        abort_unless($request->user()->can('discounts.apply'), 403);
        $limit = $authority->limitFor($request->user());

        return response()->json(['data' => ['types' => $types->active(), 'limit' => $authority->unlimited($request->user()) ? null : ['percent' => $limit['percent'], 'amount' => $limit['amount']]]]);
    }

    public function approvalsIndex(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', ApprovalRequest::class);
        $user = $request->user();
        $kinds = collect(ApprovalRequestService::PERMISSION)->filter(fn ($perm) => $user->can($perm))->keys()->all();

        $list = QueryBuilder::for(ApprovalRequest::query()->where(fn ($q) => $q->where('requested_by', $user->getKey())->orWhereIn('kind', $kinds)))
            ->allowedFilters(AllowedFilter::exact('kind'), AllowedFilter::exact('status'), AllowedFilter::exact('requested_by'), AllowedFilter::exact('subject_id'), AllowedFilter::exact('decided_by'),
                AllowedFilter::callback('mine', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('requested_by', $user->getKey()) : $q),
                AllowedFilter::callback('to_decide', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('status', 'pending')->where('requested_by', '<>', $user->getKey()) : $q),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('created_at', '>=', LabDay::start($v))))
            ->allowedSorts('created_at', 'status', 'kind')->defaultSort('-created_at')
            ->paginate($this->perPage($request))->withQueryString();

        return $this->page($request, 'Lab/Billing/Approvals', ['approvals' => $list, 'filters' => $request->query('filter', [])]);
    }

    public function openApproval(ApprovalOpenRequest $request): JsonResponse|RedirectResponse
    {
        $d = $request->validated();
        $r = $this->approvals->open($d['kind'], $d['payload'], $d['reason'], $d['subject_id'], $request->user());

        return $this->done($request, 'Request sent for approval.', $r->only(['id', 'kind', 'status']), 201);
    }

    public function approve(Request $request, string $approval): JsonResponse|RedirectResponse
    {
        $model = ApprovalRequest::query()->findOrFail($approval);
        $this->allow('decide', $model);

        return $this->done($request, 'Approved.', $this->approvals->approve($model, $request->user(), $request->input('note'))->only(['id', 'kind', 'status', 'decided_by', 'decided_at']));
    }

    public function reject(ReasonRequest $request, string $approval): JsonResponse|RedirectResponse
    {
        $model = ApprovalRequest::query()->findOrFail($approval);
        $this->allow('decide', $model);

        return $this->done($request, 'Rejected.', $this->approvals->reject($model, $request->user(), $request->validated('reason'))->only(['id', 'kind', 'status']));
    }

    public function cancelApproval(Request $request, string $approval): JsonResponse|RedirectResponse
    {
        $model = ApprovalRequest::query()->findOrFail($approval);
        $this->allow('cancel', $model);

        return $this->done($request, 'Request cancelled.', $this->approvals->cancel($model, $request->user())->only(['id', 'kind', 'status']));
    }

    /** Owner-category waiver that the waiver approver grants straight away (no second person needed for the owner's own decision). */
    public function waive(WaiveRequest $request, string $invoice): JsonResponse|RedirectResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        $this->allow('pay', $model);
        $d = $request->validated();
        $w = $this->approvals->waiveDirect($model, $d['category'], Money::cents($d['amount']), $d['reason'], $request->user());

        return $this->done($request, 'Waiver applied.', $w->only(['id', 'category', 'amount']), 201);
    }
}
