<?php

namespace App\Http\Controllers\Lab;

use App\Models\Billing\Invoice;
use App\Models\Party\Patient;
use App\Services\Lab\DuesService;
use App\Services\Lab\PaymentService;
use App\Support\Lab\LabDay;
use App\Support\Lab\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Response;

/** Money > Dues: which patient owes how much, collect it, note a promise to pay, remind on WhatsApp. */
class DuesController extends LabController
{
    private const SORTS = ['balance', 'due_date', 'name'];

    public function __construct(private readonly DuesService $dues) {}

    public function index(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', Invoice::class);
        $filter = (array) $request->query('filter', []);
        $view = in_array($filter['view'] ?? '', ['collect', 'promised', 'broken', 'overdue', 'all'], true) ? $filter['view'] : 'all';
        $sort = (string) $request->query('sort', '-balance');
        $column = in_array(ltrim($sort, '-'), self::SORTS, true) ? ltrim($sort, '-') : 'balance';

        $rows = $this->dues->filter($this->dues->byPatient(), $view, is_string($filter['q'] ?? null) ? $filter['q'] : null)
            ->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc')->orderBy('patient_id')->paginate($this->perPage($request))->withQueryString();

        if ($request->user()->can('patients.view')) {   // the phone is stored encrypted: read through the model, only for the rows on this page
            $phones = Patient::query()->whereIn('id', $rows->pluck('patient_id'))->get(['id', 'phone'])->pluck('phone', 'id');
            $rows->through(fn ($r) => (array) $r + ['phone' => $phones[$r->patient_id] ?? null]);
        }

        return $this->page($request, 'Lab/Billing/Dues', ['dues' => $rows, 'totals' => $this->dues->totals(), 'filters' => $filter]);
    }

    public function show(string $patient): JsonResponse
    {
        $this->allow('viewAny', Invoice::class);

        return response()->json(['data' => $this->dues->detail(Patient::query()->findOrFail($patient))]);
    }

    public function collect(Request $request, string $patient): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['amount' => ['required', 'numeric', 'gt:0', 'max:99999999'], 'method' => ['required', Rule::in(PaymentService::METHODS)], 'reference' => ['nullable', 'string', 'max:80']]);
        $paid = $this->dues->collect(Patient::query()->findOrFail($patient), Money::cents($d['amount']), $d['method'], $d['reference'] ?? null, $request->user());

        return $this->done($request, 'Payment recorded.', ['payments' => array_map(fn ($p) => $p->only(['id', 'receipt_no', 'invoice_id', 'method', 'amount']), $paid)], 201);
    }

    public function followUp(Request $request, string $patient): JsonResponse|RedirectResponse
    {
        $d = $request->validate([
            'kind' => ['required', 'in:promise,note'], 'promised_date' => ['required_if:kind,promise', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.LabDay::today(), 'before:+1 year'],
            'note' => ['required_if:kind,note', 'nullable', 'string', 'max:300'],
        ]);
        $row = $this->dues->followUp(Patient::query()->findOrFail($patient), $d['kind'], $d['promised_date'] ?? null, $d['note'] ?? null, $request->user());

        return $this->done($request, 'Saved.', $row->only(['id', 'kind']), 201);
    }

    public function remind(Request $request, string $patient): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['locale' => ['nullable', 'in:en,ur']]);

        return $this->done($request, 'Reminder ready.', $this->dues->remind(Patient::query()->findOrFail($patient), $d['locale'] ?? 'ur', 'Rs', $request->user()));
    }
}
