<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Billing\DueFollowup;
use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Company;
use App\Models\Party\Patient;
use App\Models\User;
use App\Services\Accounting\LedgerChainService;
use App\Services\Messaging\WhatsApp\SendContext;
use App\Services\Messaging\WhatsApp\WhatsAppService;
use App\Support\Lab\LabDay;
use App\Support\Lab\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Money patients still owe: one row per patient over their open invoices in the branches the user may see. Corporate accounts and the insurer's
 * share are not here (they are billed by statement and claim). A promise hides the patient from "to collect" until its date, then counts as broken.
 */
class DuesService
{
    public function __construct(private readonly PaymentService $payments, private readonly WhatsAppService $whatsapp) {}

    /** Open, patient-payable invoices. Company and branch come from the model's scopes. @return Builder<Invoice> */
    private function open(): Builder
    {
        return Invoice::query()->whereNull('invoices.corporate_client_id')->whereNotNull('invoices.patient_id')->whereIn('invoices.status', ['issued', 'partially_paid'])->where('invoices.balance', '>', 0);
    }

    /** One row per patient with unpaid invoices, with their latest promise and reminder. */
    public function byPatient(): QueryBuilder
    {
        $sums = $this->open()->groupBy('invoices.patient_id')->selectRaw('invoices.patient_id, count(*) AS invoices, sum(invoices.balance) AS balance, min(invoices.issued_at) AS oldest_at, min('.Invoice::dueDaySql().') AS due_date')->toBase();

        // a promise counts only for the debt that exists now: one given before the oldest open invoice was for money that has been paid since
        $latest = fn (string $kind) => DB::table('due_followups as f')->forCompany()->whereColumn('f.patient_id', 'd.patient_id')->where('f.kind', $kind)->whereColumn('f.created_at', '>=', 'd.oldest_at')->orderByDesc('f.created_at')->limit(1);

        $rows = DB::query()->fromSub($sums, 'd')->join('patients as p', 'p.id', '=', 'd.patient_id')
            ->select(['d.patient_id', 'p.name', 'p.mrn', 'd.invoices', 'd.balance', 'd.due_date'])
            ->selectSub($latest('promise')->select('f.promised_date'), 'promised_date')->selectSub($latest('reminder')->select('f.created_at'), 'reminded_at');

        return DB::query()->fromSub($rows, 'x');
    }

    /** @param  'collect'|'promised'|'broken'|'overdue'|'all'  $view */
    public function filter(QueryBuilder $q, string $view, ?string $search): QueryBuilder
    {
        $today = LabDay::today();
        match ($view) {
            'collect' => $q->where(fn ($w) => $w->whereNull('promised_date')->orWhere('promised_date', '<=', $today)),
            'promised' => $q->where('promised_date', '>', $today),
            'broken' => $q->where('promised_date', '<', $today),
            'overdue' => $q->where('due_date', '<', $today),
            default => $q,
        };

        return $search === null || trim($search) === '' ? $q : $q->where(fn ($w) => $w->where('name', 'ilike', '%'.addcslashes(trim($search), '%_\\').'%')->orWhere('mrn', 'ilike', addcslashes(trim($search), '%_\\').'%'));
    }

    /** @return array<string, array{count: int, amount: string}> */
    public function totals(): array
    {
        $today = LabDay::today();
        $r = $this->byPatient()->selectRaw('count(*) AS n, COALESCE(sum(balance), 0) AS amount,
            count(*) FILTER (WHERE due_date < ?) AS overdue_n, COALESCE(sum(balance) FILTER (WHERE due_date < ?), 0) AS overdue_amount,
            count(*) FILTER (WHERE promised_date > ?) AS promised_n, COALESCE(sum(balance) FILTER (WHERE promised_date > ?), 0) AS promised_amount,
            count(*) FILTER (WHERE promised_date < ?) AS broken_n, COALESCE(sum(balance) FILTER (WHERE promised_date < ?), 0) AS broken_amount', array_fill(0, 6, $today))->first();

        $pair = fn (string $n, string $a) => ['count' => (int) $r->{$n}, 'amount' => Money::fmt(Money::cents($r->{$a}))];

        return ['all' => $pair('n', 'amount'), 'overdue' => $pair('overdue_n', 'overdue_amount'), 'promised' => $pair('promised_n', 'promised_amount'), 'broken' => $pair('broken_n', 'broken_amount')];
    }

    /** @return array<string, mixed> */
    public function detail(Patient $patient): array
    {
        $invoices = $this->open()->where('invoices.patient_id', $patient->id)->orderBy('issued_at')->orderBy('id')->get(['id', 'invoice_no', 'issued_at', 'due_date', 'total', 'amount_paid', 'balance']);

        return [
            'invoices' => $invoices->map->only(['id', 'invoice_no', 'issued_at', 'due_date', 'total', 'amount_paid', 'balance'])->values()->all(),
            'balance' => Money::fmt($invoices->sum(fn ($i) => Money::cents($i->balance))),
            'history' => DueFollowup::query()->with('author:id,name')->where('patient_id', $patient->id)->latest('created_at')->limit(10)->get()
                ->map(fn (DueFollowup $f) => ['id' => $f->id, 'kind' => $f->kind, 'promised_date' => $f->promised_date?->toDateString(), 'note' => $f->note, 'by' => $f->author?->name, 'at' => $f->created_at])->all(),
        ];
    }

    /**
     * Take one amount against everything the patient owes, oldest invoice first. Each invoice gets its own receipt.
     *
     * @return list<Payment>
     */
    public function collect(Patient $patient, int $amountCents, string $method, ?string $reference, User $by): array
    {
        return DB::transaction(function () use ($patient, $amountCents, $method, $reference, $by) {
            app(LedgerChainService::class)->queue();
            $invoices = $this->open()->where('invoices.patient_id', $patient->id)->orderBy('issued_at')->orderBy('id')->lockForUpdate()->get();
            $due = $invoices->sum(fn ($i) => Money::cents($i->balance));
            if ($amountCents <= 0 || $amountCents > $due) {
                throw new LabRuleViolation('The payment is more than the amount due.', 'overpayment', 422, ['due' => Money::fmt($due)]);
            }

            $out = [];
            foreach ($invoices as $invoice) {
                $part = min($amountCents, Money::cents($invoice->balance));
                if ($part <= 0) {
                    break;
                }
                $out[] = $this->payments->record($invoice, $method, $part, $by, $reference);
                $amountCents -= $part;
            }

            return $out;
        });
    }

    public function followUp(Patient $patient, string $kind, ?string $date, ?string $note, User $by): DueFollowup
    {
        $branch = $this->owing($patient)->first()->branch_id;

        return DueFollowup::create(['branch_id' => $branch, 'patient_id' => $patient->id, 'kind' => $kind, 'promised_date' => $kind === 'promise' ? $date : null, 'note' => $note, 'created_by' => $by->getKey()]);
    }

    /**
     * Remind on WhatsApp: sent by the lab's connected account, or, when there is none, a link that opens WhatsApp with the text filled in.
     *
     * @return array{sent: bool, link: ?string}
     */
    public function remind(Patient $patient, string $locale, string $currency, User $by): array
    {
        $invoices = $this->owing($patient);
        if (trim((string) $patient->phone) === '') {
            throw new LabRuleViolation('This patient has no phone number.', 'no_phone', 422);
        }

        $more = $invoices->count() - 1;
        $params = [
            'lab' => (string) Company::query()->whereKey($patient->company_id)->value('name'), 'invoice_no' => $invoices->first()->invoice_no.($more > 0 ? " (+{$more})" : ''),
            'amount' => $currency.' '.number_format($invoices->sum(fn ($i) => Money::cents($i->balance)) / 100, 0),
        ];
        // one reminder a day at most, however often the button is pressed
        $message = $this->whatsapp->sendTemplate('due_balance', (string) $patient->phone, $params, new SendContext(relatedType: 'patient', relatedId: $patient->id, branchId: $invoices->first()->branch_id, locale: $locale, idempotencyKey: 'due:'.$patient->id.':'.LabDay::today()));
        $sent = $message !== null && $message->status !== 'blocked';

        if ($message === null || $message->wasRecentlyCreated || ! $sent) {
            $this->followUp($patient, 'reminder', null, null, $by);
        }

        return ['sent' => $sent, 'link' => $sent ? null : $this->whatsapp->fallbackLink('due_balance', (string) $patient->phone, $params, $locale)];
    }

    private function owing(Patient $patient): Collection
    {
        $invoices = $this->open()->where('invoices.patient_id', $patient->id)->orderBy('issued_at')->orderBy('id')->get(['id', 'invoice_no', 'branch_id', 'balance']);
        if ($invoices->isEmpty()) {
            throw new LabRuleViolation('This patient owes nothing.', 'nothing_due', 422);
        }

        return $invoices;
    }
}
