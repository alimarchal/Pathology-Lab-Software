<?php

namespace App\Services\Reports\Print;

use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Order\Order;
use App\Models\Order\Sample;
use App\Models\Party\Patient;
use App\Services\PatientPortalService;
use App\Services\Reports\BrandingResolver;
use App\Support\Lab\LabSettings;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Database side of the non-report prints (the renderers in DocumentPrinter only see arrays). Explicit company filters on every raw query. */
class PrintDataBuilder
{
    public function __construct(private readonly BrandingResolver $branding) {}

    /** @return array<string, mixed> */
    private function lab(string $companyId, ?string $branchId): array
    {
        $c = DB::table('companies')->where('id', $companyId)->first(['name', 'legal_name', 'phone', 'email', 'ntn', 'address', 'city']);
        $b = $branchId ? DB::table('branches')->where('company_id', $companyId)->where('id', $branchId)->first(['name', 'address', 'city', 'phone', 'email']) : null;
        $address = trim(implode(', ', array_filter([trim((string) ($b->address ?? $c->address ?? '')), trim((string) ($b->city ?? $c->city ?? ''))])));

        return ['name' => $c->name ?? '', 'address' => $address, 'phone' => $b->phone ?? $c->phone ?? '', 'email' => $b->email ?? $c->email ?? '', 'tax_no' => $c->ntn ?? null, 'branch_name' => $b->name ?? ''];
    }

    /** Lab look for the print: the same branding profile as the reports (accent colour, logo, Urdu face, header lines). @return array<string, mixed> */
    private function look(array $lab, ?string $branchId): array
    {
        $r = $this->branding->resolve($this->branding->forBranch($branchId), $lab + ['city' => null]);

        return ['accent' => $r['accent'], 'logo' => $r['logo'], 'urdu_css' => $r['urdu_css'], 'urdu_font' => $r['urdu_font'], 'name' => $r['lab_name'] ?: $lab['name'], 'tagline' => $r['tagline'], 'footer_cta' => $r['footer_cta'],
            'thermal_width' => (int) LabSettings::get('print.thermal_width', 80), 'orientation' => (string) LabSettings::get('print.orientation', 'portrait')];
    }

    private static function ageText(mixed $dob): string
    {
        if (empty($dob)) {
            return '';
        }

        $d = Carbon::parse($dob);
        $y = (int) $d->diffInYears(now());

        return $y >= 2 ? $y.'y' : (int) $d->diffInMonths(now()).'m';
    }

    /** A stored (UTC) time shown in the lab's own time zone, the same zone the report header uses. */
    private function local(mixed $v, string $companyId, string $format): string
    {
        $tz = (string) (DB::table('companies')->where('id', $companyId)->value('timezone') ?: 'UTC');

        return Carbon::parse($v)->setTimezone($tz)->format($format);
    }

    /** @return array<string, mixed> */
    public function invoice(Invoice $inv): array
    {
        // Eloquent (not DB::table): the phone is encrypted at rest and only the model cast decrypts it
        $patient = $inv->patient_id ? Patient::query()->withoutGlobalScopes()->where('company_id', $inv->company_id)->find($inv->patient_id, ['id', 'name', 'mrn', 'phone', 'sex', 'dob']) : null;
        $items = DB::table('invoice_items as ii')
            ->leftJoin('order_items as oi', fn ($j) => $j->on('oi.id', '=', 'ii.order_item_id')->on('oi.company_id', '=', 'ii.company_id'))
            ->leftJoin('tests as t', fn ($j) => $j->on('t.id', '=', 'oi.test_id')->on('t.company_id', '=', 'ii.company_id'))
            ->where('ii.company_id', $inv->company_id)->where('ii.invoice_id', $inv->getKey())->orderBy('ii.id')
            ->get(['ii.description', 'ii.quantity', 'ii.unit_price', 'ii.discount_amount', 'ii.line_total', 't.code as code']);
        $inv->refresh();

        $order = $inv->order_id ? DB::table('orders as o')->leftJoin('referrers as r', fn ($j) => $j->on('r.id', '=', 'o.referrer_id')->on('r.company_id', '=', 'o.company_id'))
            ->where('o.company_id', $inv->company_id)->where('o.id', $inv->order_id)->first(['o.order_no', 'o.ordered_at', 'r.name as referrer']) : null;
        $ready = $inv->order_id ? DB::table('order_items')->where('company_id', $inv->company_id)->where('order_id', $inv->order_id)->max('tat_due_at') : null;
        $pays = DB::table('payments as pa')->leftJoin('users as u', fn ($j) => $j->on('u.id', '=', 'pa.received_by')->on('u.company_id', '=', 'pa.company_id'))
            ->where('pa.company_id', $inv->company_id)->where('pa.invoice_id', $inv->getKey())->whereNull('pa.voided_at')->orderBy('pa.received_at')->get(['pa.received_at', 'pa.method', 'pa.receipt_no', 'pa.amount', 'u.name as by']);
        $methods = $pays->pluck('method')->unique()->map(fn ($m) => ucfirst(str_replace('_', ' ', (string) $m)))->values()->all();
        $payments = $pays->map(fn ($r) => ['date' => $this->local($r->received_at, (string) $inv->company_id, 'd-M-Y'), 'method' => ucfirst(str_replace('_', ' ', (string) $r->method)), 'receipt_no' => $r->receipt_no, 'amount' => $r->amount, 'by' => $r->by])->all();
        $paidOn = $pays->isNotEmpty() ? $this->local($pays->last()->received_at, (string) $inv->company_id, 'd-M-Y') : null;
        $void = in_array($inv->status, ['void', 'cancelled'], true);
        $lab = $this->lab((string) $inv->company_id, (string) $inv->branch_id);
        $portal = $void ? null : $this->portal($inv->patient_id);

        return [
            'lab' => $lab, 'look' => $this->look($lab, (string) $inv->branch_id), 'invoice_no' => $inv->invoice_no, 'date' => ($at = $inv->issued_at ?? $inv->created_at) ? $this->local($at, (string) $inv->company_id, 'd-M-Y') : null, 'time' => $at ? $this->local($at, (string) $inv->company_id, 'H:i') : null,
            'due_date' => $inv->due_date?->format('d-M-Y'), 'status' => $inv->status,
            'patient' => ['name' => $patient->name ?? '', 'mrn' => $patient->mrn ?? '', 'phone' => $patient->phone ?? '', 'sex' => ucfirst((string) ($patient->sex ?? '')), 'age' => self::ageText($patient->dob ?? null)],
            'order_no' => $order->order_no ?? null, 'referrer' => $order->referrer ?? null, 'ready_at' => $ready ? $this->local($ready, (string) $inv->company_id, 'd-M-Y H:i') : null, 'methods' => $methods, 'payments' => $payments, 'paid_on' => $paidOn,
            'samples' => $this->sampleIds($inv),
            'items' => $items->map(fn ($i) => ['description' => $i->description, 'code' => $i->code, 'qty' => $i->quantity, 'unit_price' => $i->unit_price, 'discount' => $i->discount_amount, 'total' => $i->line_total])->all(),
            'discount_kinds' => (float) $inv->discount_total > 0 ? DB::table('discounts')->where('company_id', $inv->company_id)->where('invoice_id', $inv->getKey())->whereNotNull('type_name')->distinct()->orderBy('type_name')->pluck('type_name')->all() : [],
            'insurer_share' => $inv->insurer_share, 'insurer' => (float) $inv->insurer_share > 0 ? DB::table('insurers')->where('company_id', $inv->company_id)->where('id', $inv->insurer_id)->value('name') : null,
            'subtotal' => $inv->subtotal, 'discount' => $inv->discount_total, 'tax' => $inv->tax_total, 'total' => $inv->total, 'paid' => $inv->amount_paid, 'balance' => $inv->balance, 'notes' => $inv->notes ?? '',
            'portal' => $portal, 'qr_url' => rtrim((string) config('app.url'), '/').'/portal/login',
        ];
    }

    /**
     * Optional "Samples" list (lab switch `invoices.print_sample_ids`, default off): tube type and barcode only, so the patient can match the tube.
     *
     * @return list<array{type: string, tube: string, barcode: string}>
     */
    private function sampleIds(Invoice $inv): array
    {
        if (! $inv->order_id || ! LabSettings::get('invoices.print_sample_ids', false)) {
            return [];
        }

        return DB::table('samples as s')
            ->leftJoin('sample_types as st', fn ($j) => $j->on('st.id', '=', 's.sample_type_id')->on('st.company_id', '=', 's.company_id'))
            ->leftJoin('containers as c', fn ($j) => $j->on('c.id', '=', 's.container_id')->on('c.company_id', '=', 's.company_id'))
            ->where('s.company_id', $inv->company_id)->where('s.order_id', $inv->order_id)->where('s.status', '<>', 'rejected')->orderBy('s.created_at')->orderBy('s.barcode')
            ->get(['s.barcode', 'st.name as type', 'c.name as tube', 'c.cap_colour'])
            ->map(fn ($r) => ['type' => (string) $r->type, 'tube' => trim((string) $r->tube.($r->cap_colour ? ' ('.$r->cap_colour.')' : '')), 'barcode' => (string) $r->barcode])->all();
    }

    /**
     * The patient's online-access login for the invoice / receipt (same rules as the report block): created on first print when the lab
     * issues logins automatically, printed only while the temporary password is unused, and switched off by `invoices.print_portal_credentials`.
     *
     * @return array<string, mixed>|null
     */
    private function portal(?string $patientId): ?array
    {
        if ($patientId === null || ! LabSettings::get('invoices.print_portal_credentials', true)) {
            return null;
        }

        $patient = Patient::query()->find($patientId);

        if ($patient === null) {
            return null;
        }

        $portal = app(PatientPortalService::class);

        if (LabSettings::get('portal.auto_issue_on_report', true)) {
            $portal->ensureAccount($patient);
        }

        return $portal->printBlock($patient);
    }

    /** @return array<string, mixed> */
    public function receipt(Invoice $inv, ?Payment $payment): array
    {
        $d = $this->invoice($inv);
        $orderNo = $inv->order_id ? DB::table('orders')->where('company_id', $inv->company_id)->where('id', $inv->order_id)->value('order_no') : null;
        // an invoice-level receipt has no single payment: credit the cashier of the latest one
        $cashierPayment = $payment ?? Payment::query()->withoutGlobalScopes()->where('company_id', $inv->company_id)->where('invoice_id', $inv->getKey())->orderByDesc('received_at')->first();
        $cashier = $cashierPayment?->received_by ? DB::table('users')->where('company_id', $inv->company_id)->where('id', $cashierPayment->received_by)->value('name') : null;

        return [
            'lab' => $d['lab'], 'receipt_no' => $payment?->receipt_no ?? $inv->invoice_no, 'date' => $this->local($payment?->received_at ?? now(), (string) $inv->company_id, 'd-M-Y H:i'), 'order_no' => $orderNo, 'patient' => $d['patient']['name'],
            'items' => array_map(fn ($i) => ['name' => $i['description'], 'amount' => $i['total']], $d['items']), 'subtotal' => $d['subtotal'], 'discount' => $d['discount'], 'total' => $d['total'],
            'paid' => $payment?->amount ?? $d['paid'], 'balance' => $d['balance'], 'method' => $payment?->method, 'cashier' => $cashier ?? '', 'portal' => $d['portal'], 'invoice' => $d, 'payment_ref' => $payment?->reference,
        ];
    }

    /**
     * @param  Collection<int, Sample>  $samples
     * @return list<array<string, string>>
     */
    public function labels(Collection $samples, Order $order): array
    {
        return $samples->map(fn ($s) => [
            'barcode' => (string) $s->barcode, 'patient' => (string) ($order->patient?->name ?? ''), 'mrn' => (string) ($order->patient?->mrn ?? ''), 'order_no' => (string) $order->order_no,
            'sample_type' => (string) ($s->sampleType?->code ?? $s->sampleType?->name ?? ''), 'collected' => ($s->collected_at ? $this->local($s->collected_at, (string) $order->company_id, 'd-M H:i') : ''),
        ])->values()->all();
    }
}
