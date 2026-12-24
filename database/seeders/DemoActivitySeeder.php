<?php

namespace Database\Seeders;

use App\Models\Appointment\Appointment;
use App\Models\Appointment\AppointmentResource;
use App\Models\Billing\ApprovalRequest;
use App\Models\Billing\CashierShift;
use App\Models\Billing\Coupon;
use App\Models\Billing\DiscountPolicy;
use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Company;
use App\Models\Insurance\InsurancePolicy;
use App\Models\Insurance\PatientCoverage;
use App\Models\Inventory\Item;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderLine;
use App\Models\Inventory\StockBatch;
use App\Models\Lab\RejectionReason;
use App\Models\Order\HomeCollectionVisit;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Order\Sample;
use App\Models\Party\Patient;
use App\Models\Party\Referrer;
use App\Models\Platform\Setting;
use App\Models\Result\Result;
use App\Models\User;
use App\Services\Accounting\FinanceService;
use App\Services\Admin\StockService;
use App\Services\Appointments\AppointmentConversion;
use App\Services\Appointments\AppointmentService;
use App\Services\Appointments\SlotService;
use App\Services\DailyStatsRefresher;
use App\Services\Insurance\ClaimService;
use App\Services\Insurance\RemittanceService;
use App\Services\Insurance\SubmissionService;
use App\Services\Lab\ApprovalRequestService;
use App\Services\Lab\CommissionService;
use App\Services\Lab\LabAudit;
use App\Services\Lab\OrderService;
use App\Services\Lab\PatientService;
use App\Services\Lab\PaymentService;
use App\Services\Lab\SampleService;
use App\Services\Lab\SampleTransferService;
use App\Services\Lab\ShiftService;
use App\Services\NumberSequenceService;
use App\Services\PatientPortalService;
use App\Services\Referrer\ReferrerPortalService;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Results\NarrativeResultService;
use App\Services\Results\ResultEntryService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\Demo\DemoClock;
use Database\Seeders\Demo\DemoData;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use SplPriorityQueue;

/**
 * Local/testing demo: three months of work in "Demo Lab", done by the demo staff THROUGH the application services, so document numbers, the ledger,
 * stock, notifications and the audit trail are real. The work is a queue of events replayed in time order on DemoClock; an event that would fall
 * after the present simply has not happened yet. Every event commits on its own: one transaction for all of it would hold thousands of locks.
 * Runs once per company: the setting `demo.activity` is written first and marked finished last, so an interrupted seed is never continued or doubled.
 */
class DemoActivitySeeder extends Seeder
{
    public const MARKER = 'demo.activity';

    /** Not priced in the catalogue: the manager prices them on the first orders, and by today they are on the price list so the counter can order them. */
    private const IMAGING_PRICES = ['USG-ABD' => 2500, 'XR-CHEST' => 1200, 'ECG' => 800];

    public const PATIENT_EMAIL = 'patient@demo-lab.test';

    public const DOCTOR_EMAIL = 'doctor@demo-lab.test';

    private const HISTORY_DAYS = 90;

    private const HISTORY_ORDERS = 58;

    private const STAGES = ['pending', 'collected', 'received', 'drafted', 'entered', 'verified', 'approved', 'reported'];

    private const ANALYZED = 'patients, orders, order_items, samples, results, reports, invoices, invoice_items, payments, tests, test_parameters, reference_ranges, accounting_journal_entries, accounting_journal_entry_lines, referrer_commissions';

    private DemoData $data;

    private CarbonImmutable $now;

    private string $tz;

    private string $company;

    /** @var array<string, string> branch code => id */
    private array $branch = [];

    /** @var array<string, User> */
    private array $staff = [];

    /** @var array<string, string> test code => id */
    private array $tests = [];

    /** @var array<int, Patient> registered so far, by index in DemoData::PATIENTS */
    private array $patients = [];

    /** @var array<string, string> referrer code => id */
    private array $referrers = [];

    /** @var array<int, string> patient index => coverage id */
    private array $coverages = [];

    private SplPriorityQueue $queue;

    private int $sequence = 0;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DemoActivitySeeder runs only in the local or testing environment.');
        }

        $tenant = app(CurrentTenant::class);
        $company = $tenant->withoutTenancy(fn () => Company::query()->where('slug', 'demo-lab')->first());
        if ($company === null) {
            return;
        }
        $marker = $tenant->runAs((string) $company->id, null, fn () => Setting::query()->where('key', self::MARKER)->first());
        if ($marker !== null) {
            isset($marker->value['finished_at']) || throw new RuntimeException('The demo activity was interrupted halfway. Run "php artisan migrate:fresh --seed" on this demo database to build it again.');

            return;
        }

        $this->company = (string) $company->id;
        $this->tz = (string) ($company->timezone ?: 'Asia/Karachi');
        $this->now = CarbonImmutable::now();
        $this->data = new DemoData;
        $this->queue = new SplPriorityQueue;

        // seventy report PDFs in one process need more than PHP's default 128 MB
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $limit > 0 && $limit < 512 * 1024 * 1024 && ini_set('memory_limit', '512M');

        $this->sandboxed(function () use ($tenant) {
            $tenant->runAs($this->company, null, function () {
                $this->load();
                Setting::put('demo', self::MARKER, ['started_at' => $this->now->toIso8601String()]);
                $this->plan();
            });
            $this->replay();
            DemoClock::at($this->now);
            $tenant->runAs($this->company, null, fn () => $this->finish());
        });
    }

    /** Nothing leaves the machine and nothing is left on a queue: jobs run inline, mail stays in memory, real-time push is off. */
    private function sandboxed(Closure $work): void
    {
        $config = ['queue.default' => config('queue.default'), 'mail.default' => config('mail.default'), 'lab.realtime' => config('lab.realtime')];
        $registrar = app(PermissionRegistrar::class);
        $team = $registrar->getPermissionsTeamId();
        $user = Auth::guard('web')->user();
        $rounds = (int) config('hashing.bcrypt.rounds', 12);

        config(['queue.default' => 'sync', 'mail.default' => 'array', 'lab.realtime' => false]);
        $registrar->setPermissionsTeamId($this->company);
        Hash::setRounds(4); // the one-time portal passwords printed on demo reports; the documented logins keep the normal cost

        try {
            DemoClock::run($work);
        } finally {
            config($config);
            $registrar->setPermissionsTeamId($team);
            Hash::setRounds($rounds);
            $this->actAs($user);
        }
    }

    private function actAs(?Authenticatable $user): void
    {
        $user === null ? Auth::guard('web')->forgetUser() : Auth::guard('web')->setUser($user);
    }

    private function load(): void
    {
        $this->branch = DB::table('branches')->where('company_id', $this->company)->whereNull('deleted_at')->pluck('id', 'code')->all();
        $this->branch['MAIN'] = (string) DB::table('branches')->where('company_id', $this->company)->where('is_main', true)->value('id');
        foreach (['owner' => null] + DemoStaffSeeder::LOGINS as $handle => $_) {
            $this->staff[$handle] = User::query()->where('company_id', $this->company)->where('email', DemoStaffSeeder::email($handle))->firstOrFail();
        }
        $codes = array_unique([...array_merge(...DemoData::VISITS), 'RBS', 'TROPI', 'USG-ABD', 'XR-CHEST', 'ECG']);
        $this->tests = DB::table('tests')->where('company_id', $this->company)->whereNull('deleted_at')->whereIn('code', $codes)->pluck('id', 'code')->all();
        $this->referrers = DB::table('referrers')->where('company_id', $this->company)->pluck('id', 'code')->all();
    }

    // ------------------------------------------------------------------ time

    /** Queue one event; false when it lies in the future (it has not happened yet). */
    private function at(CarbonImmutable $time, Closure $event): bool
    {
        if ($time->gt($this->now)) {
            return false;
        }
        $this->queue->insert([$time, $event], [-$time->getTimestamp(), -$this->sequence++]);

        return true;
    }

    private function replay(): void
    {
        for ($done = 0; ! $this->queue->isEmpty(); $done++) {
            // a freshly migrated database has no planner statistics yet, and autovacuum comes too late for a run this short
            in_array($done, [0, 60, 250, 600], true) && DB::statement('ANALYZE '.self::ANALYZED);
            [$time, $event] = $this->queue->extract();
            DemoClock::at($time);
            DB::transaction(fn () => $event($time));
        }
    }

    /** A moment on a past day of the lab's own calendar. */
    private function day(int $daysAgo, string $time = '09:00'): CarbonImmutable
    {
        return $this->now->setTimezone($this->tz)->subDays($daysAgo)->setTimeFromTimeString($time)->utc();
    }

    private function as(string $who, string $branch, Closure $work): mixed
    {
        $this->actAs($this->staff[$who]);

        return app(CurrentTenant::class)->runAs($this->company, $this->branch[$branch], fn () => $work($this->staff[$who]));
    }

    // ------------------------------------------------------------------ the plan

    private function plan(): void
    {
        $this->at($this->day(self::HISTORY_DAYS + 1), fn () => $this->openForBusiness());
        $this->planHistory();
        $this->planOpenWork();
        $this->planImaging();
        $this->planInsurance();
        $this->planMoney();
        $this->planStock();
        $this->planAppointments();
    }

    /** Set-up a lab does before its first patient: doctor portal, commission, a coupon, the counter's discount limit. */
    private function openForBusiness(): void
    {
        $this->as('owner', 'MAIN', function (User $by) {
            DB::table('referrer_commission_rules')->insert(['id' => (string) str()->uuid7(), 'company_id' => $this->company, 'referrer_id' => $this->referrers['DR001'], 'scope' => 'all', 'rate_type' => 'percent', 'rate' => 10]);
            DB::table('referrer_commission_rules')->insert(['id' => (string) str()->uuid7(), 'company_id' => $this->company, 'referrer_id' => $this->referrers['CLN01'], 'scope' => 'all', 'rate_type' => 'percent', 'rate' => 8]);
            Coupon::query()->create(['code' => 'WELCOME10', 'name' => 'Welcome 10%', 'kind' => 'percent', 'value' => 10, 'max_discount_amount' => 500, 'max_per_patient' => 1, 'valid_from' => now(), 'valid_to' => $this->now->addMonths(3), 'created_by' => $by->id]);
            if (! DiscountPolicy::query()->exists()) {
                DiscountPolicy::query()->create(['scope_type' => 'role', 'scope_name' => 'Receptionist', 'max_percent' => 10, 'approval_permission' => 'discounts.approve']);
            }

            $portal = app(ReferrerPortalService::class);
            $login = $portal->issue(Referrer::query()->findOrFail($this->referrers['DR001']), $by);
            $this->giveDemoLogin($login['user'], self::DOCTOR_EMAIL, fn (string $password) => $portal->completePasswordChange($login['account'], $password));
        });
    }

    /** A portal login as after the first sign-in: own password (the documented demo one) and an address that is easy to remember. */
    private function giveDemoLogin(User $user, string $email, Closure $chooseOwnPassword): void
    {
        if (User::withTrashed()->where('email', $email)->exists()) {
            return;
        }
        $chooseOwnPassword(DemoSeeder::OWNER_PASSWORD);
        $user->refresh()->forceFill(['email' => $email])->save();
    }

    /** Finished work of the last three months, busier towards today. */
    private function planHistory(): void
    {
        for ($i = 0; $i < self::HISTORY_ORDERS; $i++) {
            $daysAgo = 2 + (int) round((self::HISTORY_DAYS - 3) * (1 - $i / (self::HISTORY_ORDERS - 1)) ** 1.25);
            $time = $this->day($daysAgo, sprintf('%02d:%02d', $this->data->rnd->getInt(8, 16), $this->data->rnd->getInt(0, 59)));
            $local = $time->setTimezone($this->tz);
            $time = $local->isSunday() ? $time->addDay() : $time;
            $roll = $this->data->rnd->getInt(1, 100);

            $this->order($time, [
                // patient 0 (the portal login) and a few regulars come back; everybody else comes in turn
                'patient' => $i % 13 === 4 ? 0 : ($i % 9 === 7 ? 1 + intdiv($i, 9) : $i % count(DemoData::PATIENTS)),
                'branch' => $i % 8 === 5 ? 'DHA' : ($i % 4 === 2 ? 'JHR' : 'MAIN'),
                'tests' => $i % 13 === 4 ? ['FBS', 'HBA1C', 'LIPID'] : DemoData::VISITS[$i % count(DemoData::VISITS)],
                'kind' => in_array($i, [11, 36], true) ? 'critical' : ($this->data->chance(35) ? 'abnormal' : 'normal'),
                'referrer' => [null, 'DR001', null, 'DR002', 'DR001', 'CLN01', null, 'HOS01'][$i % 8],
                'corporate' => in_array($i, [20, 38, 47, 55], true) ? 'CORP01' : null,
                'coupon' => in_array($i, [9, 31], true) ? 'WELCOME10' : null,
                'discount' => in_array($i, [15, 33, 44], true) ? 5 : null,
                'stage' => in_array($i, [17, 42, 50], true) ? 'cancelled' : 'reported',
                'pay' => in_array($i, [20, 38, 47, 55, 17, 42, 50], true) ? 'none' : ($roll <= 72 ? 'full' : ($roll <= 86 ? 'later' : ($roll <= 94 ? 'part' : 'none'))),
                'pace' => $this->data->chance(8) ? 6.0 : 1.0, // now and then a sample waits for the next day
                'amend' => $i === 54, // a CBC
            ]);
        }
    }

    /** Today's bench: something waiting at every step. */
    private function planOpenWork(): void
    {
        $open = [
            // minutes ago, patient, branch, tests, kind, stops at, payment, more
            [330, 2, 'MAIN', ['CBC', 'LFT'], 'normal', 'reported', 'full'], [310, 9, 'MAIN', ['LIPID', 'FBS'], 'abnormal', 'reported', 'part'], [295, 24, 'JHR', ['URE'], 'normal', 'reported', 'full'],
            [280, 13, 'MAIN', ['TFT'], 'abnormal', 'approved', 'full'], [270, 21, 'JHR', ['CBC'], 'normal', 'approved', 'none'],
            [255, 5, 'MAIN', ['RFT'], 'abnormal', 'verified', 'full'], [245, 28, 'MAIN', ['CBC', 'CRPQ'], 'abnormal', 'verified', 'part'], [240, 32, 'JHR', ['HBSAGC', 'ANTIHCVC'], 'abnormal', 'verified', 'full'],
            [220, 11, 'MAIN', ['CBC'], 'critical', 'entered', 'full', ['priority' => 'urgent']], [205, 19, 'MAIN', ['ELEC'], 'critical', 'entered', 'full', ['priority' => 'stat']], [200, 16, 'JHR', ['LFT'], 'normal', 'entered', 'none'],
            [190, 34, 'MAIN', ['VITD'], 'abnormal', 'entered', 'full'], [180, 7, 'MAIN', ['CBC', 'URE'], 'normal', 'drafted', 'full'],
            [160, 26, 'MAIN', ['LIPID'], 'normal', 'received', 'full'], [150, 30, 'MAIN', ['FERR', 'CBC'], 'normal', 'received', 'part'], [140, 36, 'JHR', ['FBS', 'HBA1C'], 'normal', 'received', 'full'],
            [120, 3, 'MAIN', ['PT'], 'normal', 'collected', 'full'], [110, 18, 'MAIN', ['CBC', 'DENNS1'], 'normal', 'collected', 'none', ['discount' => 25]], [100, 22, 'JHR', ['TFT'], 'normal', 'collected', 'full'],
            [90, 14, 'DHA', ['CBC'], 'normal', 'sent', 'full'], [80, 35, 'DHA', ['LFT'], 'normal', 'sent', 'none'],
            [70, 27, 'MAIN', ['CBC'], 'normal', 'rejected', 'full'],
            [45, 8, 'MAIN', ['RFT'], 'normal', 'pending', 'full', ['priority' => 'urgent']], [35, 38, 'MAIN', ['CBC'], 'normal', 'pending', 'none'], [25, 31, 'JHR', ['STRE'], 'normal', 'pending', 'full'], [12, 39, 'MAIN', ['VITD', 'CBC'], 'normal', 'pending', 'part'],
        ];

        foreach ($open as $o) {
            $this->order($this->now->subMinutes($o[0]), ['patient' => $o[1], 'branch' => $o[2], 'tests' => $o[3], 'kind' => $o[4], 'stage' => $o[5], 'pay' => $o[6], 'pace' => ($o[0] - 5) / 200, 'referrer' => $o[1] % 3 === 0 ? 'DR001' : null] + ($o[7] ?? []));
        }

        // requests waiting for a manager: a refund that was granted, a waiver that was not decided yet
        $this->order($this->day(6, '10:20'), ['patient' => 12, 'branch' => 'MAIN', 'tests' => ['VITD'], 'stage' => 'pending', 'pay' => 'cash', 'then' => fn (Order $o, CarbonImmutable $t) => $this->refundAndCancel($o, $t)]);
        $this->order($this->now->subMinutes(60), ['patient' => 25, 'branch' => 'MAIN', 'tests' => ['CBC', 'LFT', 'RFT'], 'stage' => 'pending', 'pay' => 'none', 'then' => fn (Order $o) => $this->as('reception', 'MAIN', fn (User $by) => app(ApprovalRequestService::class)
            ->open('waiver', ['category' => 'charity', 'amount' => 1500], 'Family cannot pay the full amount.', (string) Invoice::query()->where('order_id', $o->id)->value('id'), $by))]);

        // home collections: one done yesterday, one planned for tomorrow
        $home = fn (int $days) => ['phlebotomist_id' => $this->staff['phlebotomist']->id, 'address' => '7 Demo Lane, Model Town', 'city' => 'Lahore', 'contact_phone' => '0300-0000002', 'scheduled_date' => $this->now->setTimezone($this->tz)->addDays($days)->toDateString(), 'slot_start' => '09:00', 'slot_end' => '10:00', 'visit_charge' => 300];
        $this->order($this->day(1, '08:10'), ['patient' => 1, 'branch' => 'MAIN', 'tests' => ['CBC', 'FBS'], 'stage' => 'reported', 'pay' => 'full', 'home' => $home(-1), 'pace' => 0.8]);
        $this->order($this->now->subMinutes(55), ['patient' => 10, 'branch' => 'MAIN', 'tests' => ['TFT'], 'stage' => 'pending', 'pay' => 'none', 'home' => $home(1)]);
    }

    /** Ultrasound, X-ray and ECG: no list price in the catalogue, so the manager prices them on the order (that is the real rule). */
    private function planImaging(): void
    {
        foreach ([[52, 4, 'USG-ABD', 'reported'], [30, 6, 'XR-CHEST', 'reported'], [16, 23, 'ECG', 'reported'], [5, 29, 'USG-ABD', 'reported']] as [$days, $patient, $test, $stage]) {
            $this->order($this->day($days, '11:15'), ['patient' => $patient, 'branch' => 'MAIN', 'tests' => [$test], 'stage' => $stage, 'pay' => 'card', 'referrer' => 'DR002', 'by' => 'manager']);
        }
        foreach ([[170, 33, 'XR-CHEST', 'verified'], [150, 0, 'USG-ABD', 'entered'], [40, 37, 'ECG', 'pending']] as [$minutes, $patient, $test, $stage]) {
            $this->order($this->now->subMinutes($minutes), ['patient' => $patient, 'branch' => 'MAIN', 'tests' => [$test], 'stage' => $stage, 'pay' => 'card', 'by' => 'manager', 'pace' => 0.5]);
        }
    }

    // ------------------------------------------------------------------ one order from the counter to the report

    /** @param  array<string, mixed>  $o */
    private function order(CarbonImmutable $time, array $o): void
    {
        $o += ['kind' => 'normal', 'pace' => 1.0, 'by' => $o['branch'] === 'JHR' ? 'reception2' : 'reception', 'transfer' => $o['branch'] === 'DHA'];
        $this->at($time, function () use ($time, $o) {
            $order = $this->as($o['by'], $o['branch'], function (User $by) use ($o) {
                $patient = $this->patient($o['patient'], $by);
                $imaging = isset(self::IMAGING_PRICES[$o['tests'][0]]);
                $result = app(OrderService::class)->create(array_filter([
                    'patient_id' => $patient->id, 'priority' => $o['priority'] ?? 'routine', 'home_collection' => $o['home'] ?? null, 'coupon_code' => $o['coupon'] ?? null,
                    'items' => array_map(fn (string $t) => ['type' => 'test', 'id' => $this->tests[$t]] + ($imaging ? ['price' => self::IMAGING_PRICES[$t]] : []), $o['tests']),
                    'referrer_id' => isset($o['referrer']) ? $this->referrers[$o['referrer']] : null,
                    'corporate_client_id' => isset($o['corporate']) ? (string) DB::table('corporate_clients')->where('company_id', $this->company)->where('code', $o['corporate'])->value('id') : null,
                    'discount' => isset($o['discount']) ? ['mode' => 'percent', 'value' => $o['discount'], 'reason' => 'Regular family of the lab'] : null,
                    'insurance' => isset($o['insurer']) ? ['patient_coverage_id' => $this->coverage($o['patient'], $o['insurer'], $by)] : null,
                ], fn ($v) => $v !== null), $by);
                $this->pay($result['invoice'], $o['pay'], $by, $o['branch']);

                return $result['order'];
            });

            $o['pay'] === 'later' && $this->at($time->addHours(21), fn () => $this->as($o['by'], $o['branch'], fn (User $by) => $this->pay(Invoice::query()->where('order_id', $order->id)->firstOrFail(), 'full', $by, $o['branch'])));
            isset($o['then']) && ($o['then'])($order, $time);
            $this->work($order, $time, $o);
        });
    }

    private function patient(int $index, User $by): Patient
    {
        if (isset($this->patients[$index])) {
            return $this->patients[$index];
        }
        [$name, $sex, $age, $area] = DemoData::PATIENTS[$index];
        $family = DemoData::FAMILIES[$index] ?? $index;

        return $this->patients[$index] = app(PatientService::class)->register([
            'name' => $name, 'sex' => $sex, 'dob' => $this->now->subYears($age)->subDays(17 * ($index + 1) % 350)->toDateString(), 'phone' => sprintf('0300-0000%03d', $family + 1),
            'cnic' => $age >= 18 && $index % 3 === 0 ? sprintf('00000-0000%03d-%d', $index + 1, $sex === 'male' ? 1 : 2) : null, 'address' => ($index + 1).' Demo Street, '.$area, 'city' => 'Lahore',
        ], $by, confirmDuplicate: true);
    }

    /** @param  'full'|'cash'|'card'|'part'|'later'|'none'  $mode */
    private function pay(Invoice $invoice, string $mode, User $by, string $branch): ?Payment
    {
        $due = Money::cents($invoice->refresh()->balance);
        if ($due <= 0 || $mode === 'none' || $mode === 'later') {
            return null;
        }
        $method = in_array($mode, ['cash', 'card'], true) ? $mode : ($branch === 'DHA' ? $this->data->pick(['card', 'wallet']) : $this->data->pick(['cash', 'cash', 'cash', 'card', 'wallet', 'bank_transfer']));
        $method === 'cash' && $this->openDrawer($by, $branch);

        return app(PaymentService::class)->record($invoice, $method, $mode === 'part' ? max(100, intdiv($due, 200) * 100) : $due, $by, $method === 'cash' ? null : 'DEMO-'.$this->data->rnd->getInt(10000, 99999));
    }

    /** The cashier's shift of the day: opened at the first cash of the day, counted and closed in the evening (still open today). */
    private function openDrawer(User $by, string $branch): void
    {
        $shifts = app(ShiftService::class);
        if ($shifts->current($by) !== null) {
            return;
        }
        $shift = $shifts->open($by, 2000);
        $evening = CarbonImmutable::now($this->tz)->setTime(20, 30)->utc();
        $who = $branch === 'JHR' ? 'reception2' : 'reception';
        $evening->isFuture() && $this->at($evening, fn () => $this->as($who, $branch, function (User $by) use ($shift, $shifts) {
            $shift = CashierShift::query()->findOrFail($shift->id);
            $short = $this->data->chance(12) ? 50 : 0;
            $shifts->close($shift, (float) $shifts->summary($shift)['expected_cash'] - $short, $by, $short > 0 ? 'Rs 50 short, change given wrongly.' : null);
        }));
    }

    /**
     * Collect, receive, enter, verify, approve, report: each step when its time comes, up to the stage this order stops at.
     *
     * @param  array<string, mixed>  $o
     */
    private function work(Order $order, CarbonImmutable $start, array $o): void
    {
        if ($o['stage'] === 'cancelled') {
            $this->at($start->addMinutes(20), fn () => $this->as('manager', $o['branch'], fn (User $by) => app(OrderService::class)->cancel(Order::query()->findOrFail($order->id), 'Patient left before the sample was taken.', $by)));

            return;
        }

        $imaging = isset(self::IMAGING_PRICES[$o['tests'][0]]);
        $lab = $o['branch'];
        $tech = $lab === 'JHR' ? 'technician2' : 'technician';
        $last = match ($o['stage']) {
            'sent', 'rejected' => 2,
            default => array_search($o['stage'], self::STAGES, true),
        };
        $step = fn (int $stage, int $minutes, Closure $do) => $stage <= $last && $this->at($start->addSeconds((int) round($minutes * 60 * $o['pace'])), $do);

        $step(1, 8, fn () => $imaging || $this->collect($order, $lab, $o));
        $step(2, 35, fn () => $imaging || $this->receive($order, $lab, $tech, $o));
        if ($o['stage'] === 'sent' || $o['stage'] === 'rejected') {
            return;
        }

        if ($imaging) {
            $step(4, 60, fn () => $this->describe($order, $lab, $o['tests'][0]));
            $step(5, 95, fn () => $this->as('radiologist', $lab, fn (User $by) => app(NarrativeResultService::class)->verify($this->line($order), $by)));
            $step(6, 100, fn () => $this->as('radiologist', $lab, fn (User $by) => app(NarrativeResultService::class)->approve($this->line($order), $by)));
            $step(7, 105, fn () => $this->as('radiologist', $lab, fn (User $by) => app(ReportLifecycleService::class)->finalizeAll($order->refresh(), $by)));

            return;
        }

        $step(3, 100, fn () => $this->enter($order, $lab, $tech, $o));
        $step(5, 130, fn () => $this->as('verifier', $lab, fn (User $by) => app(ResultEntryService::class)->verify($order, $by)));
        $step(6, 165, fn () => $this->approve($order, $lab));
        $step(7, 170, fn () => $this->as('pathologist', $lab, fn (User $by) => app(ReportLifecycleService::class)->finalizeAll($order->refresh(), $by)));
        ($o['amend'] ?? false) && $this->at($start->addDay(), fn () => $this->amend($order, $lab));
    }

    /** @param  array<string, mixed>  $o */
    private function collect(Order $order, string $lab, array $o): void
    {
        $this->as('phlebotomist', $lab, function (User $by) use ($order, $lab, $o) {
            foreach (Sample::query()->where('order_id', $order->id)->where('status', 'pending')->get() as $tube) {
                app(SampleService::class)->collect($tube, $by);
            }
            if (isset($o['home'])) {
                HomeCollectionVisit::query()->where('order_id', $order->id)->firstOrFail()->forceFill(['status' => 'collected', 'arrived_at' => now(), 'completed_at' => now()])->save();
            }
            if ($lab === 'DHA') { // the centre has no bench: its tubes go to the main lab
                app(SampleTransferService::class)->create($by, Sample::query()->where('order_id', $order->id)->pluck('barcode')->all(), $this->branch['MAIN'], ['reason' => 'Processing at the main lab', 'courier' => 'Lab rider', 'temperature_note' => 'Cool box'], sendNow: true);
            }
        });
    }

    /** @param  array<string, mixed>  $o */
    private function receive(Order $order, string $lab, string $tech, array $o): void
    {
        if ($o['stage'] === 'sent') {
            return; // still on the road
        }
        $tubes = $this->as($tech, $lab === 'DHA' ? 'MAIN' : $lab, fn () => Sample::allBranches()->where('order_id', $order->id)->where('status', 'collected')->get());
        if ($lab === 'DHA') {
            $done = $this->as($tech, 'MAIN', fn (User $by) => app(SampleTransferService::class)->receive($by, $tubes->pluck('barcode')->all(), 'Cold, intact'));
            $done['failed'] === [] || throw new RuntimeException('Demo transfer was not received: '.json_encode($done['failed']));

            return;
        }

        $this->as($tech, $lab, function (User $by) use ($tubes, $o) {
            foreach ($tubes as $tube) {
                $o['stage'] === 'rejected'
                    ? app(SampleService::class)->reject($tube, RejectionReason::query()->where('code', 'HEMOLYSED')->firstOrFail(), 'Pink serum after spinning.', $by)
                    : app(SampleService::class)->receive($tube, $by);
            }
        });
    }

    /** @param  array<string, mixed>  $o */
    private function enter(Order $order, string $lab, string $tech, array $o): void
    {
        $sex = DemoData::PATIENTS[$o['patient']][1];
        $lines = DB::table('order_items as oi')->join('tests as t', 't.id', '=', 'oi.test_id')->where('oi.order_id', $order->id)->pluck('t.code', 'oi.id');
        $entries = [];
        foreach ($lines as $line => $code) {
            $params = DB::table('test_parameters')->where('company_id', $this->company)->where('test_id', $this->tests[$code])->whereNull('deleted_at')->get(['id', 'code', 'decimals'])->keyBy('code');
            foreach ($this->data->values($code, $sex, $o['kind']) as $param => $value) {
                $p = $params[$param] ?? throw new RuntimeException("The demo has a value for {$code}/{$param}, which the catalogue does not know.");
                $entries[] = ['order_item_id' => $line, 'parameter_id' => $p->id, 'value' => is_string($value) ? $value : number_format($value, (int) $p->decimals, '.', '')];
            }
        }
        // half a sheet, saved as a draft, when the technician was called away
        $draft = $o['stage'] === 'drafted';
        $this->as($tech, $lab === 'DHA' ? 'DHA' : $lab, fn (User $by) => app(ResultEntryService::class)->save($order, $by, $draft ? array_slice($entries, 0, intdiv(count($entries), 2)) : $entries, $draft ? 'draft' : 'enter'));
    }

    private function approve(Order $order, string $lab): void
    {
        $this->as('pathologist', $lab, function (User $by) use ($order) {
            $results = app(ResultEntryService::class);
            $critical = Result::query()->whereIn('order_item_id', OrderItem::query()->where('order_id', $order->id)->select('id'))->where('is_critical', true)->whereNull('critical_notified_at')->get();
            foreach ($critical as $r) {
                $results->logCriticalCall($r, $by, 'Dr. on duty', 'physician', true, '042-0000099', 'Value repeated on the same sample.');
            }
            $results->approve($order, $by);
        });
    }

    /** A typing mistake found the next day: the released value is corrected and the report issued again. */
    private function amend(Order $order, string $lab): void
    {
        $this->as('pathologist', $lab, function (User $by) use ($order) {
            $result = Result::query()->whereIn('order_item_id', OrderItem::query()->where('order_id', $order->id)->select('id'))->where('status', 'approved')->where('is_critical', false)->whereNotNull('value_numeric')
                ->whereIn('parameter_id', DB::table('test_parameters')->where('company_id', $this->company)->where('result_type', 'numeric')->select('id'))->orderBy('id')->firstOrFail();
            app(ResultEntryService::class)->amend($result, $by, (string) round((float) $result->value_numeric * 1.02, 1), 'Typing mistake: the analyzer printout shows the corrected value.');
            $reports = app(ReportLifecycleService::class);
            $reports->finalizeAll($order->refresh(), $by, ['amendment_reason' => 'Corrected value', 'only_changed' => true]);
        });
    }

    private function line(Order $order): OrderItem
    {
        return OrderItem::query()->where('order_id', $order->id)->firstOrFail();
    }

    private function describe(Order $order, string $lab, string $test): void
    {
        $this->as('technician', $lab, function (User $by) use ($order, $test) {
            $narrative = app(NarrativeResultService::class);
            $line = $this->line($order);
            [$values, $impression] = match ($test) {
                'USG-ABD' => [['liver_span' => '13.8', 'gallbladder' => 'Distended, with a single mobile echogenic focus of 9 mm casting an acoustic shadow. Wall not thickened.', 'cbd_diameter' => '4', 'spleen_length' => '10.2', 'rk_length' => '10.6', 'lk_length' => '10.9'], 'Cholelithiasis without signs of cholecystitis.'],
                'ECG' => [['rhythm' => null, 'rate' => '76', 'axis' => null, 'pr' => '158', 'qrs' => '88', 'qtc' => '412', 'st_t' => null], 'Normal sinus rhythm. No acute ischaemic changes.'],
                default => [[], 'No active lung lesion. Normal cardiac size.'],
            };
            foreach ($narrative->load($line)['sections'] as $s) { // required choices take the first (normal) option of the template
                if ($s['field_type'] === 'select' && $s['required'] && ! isset($values[$s['key']])) {
                    $values[$s['key']] = (string) array_values((array) $s['options'])[0];
                }
            }
            $narrative->save($line, $values, $impression, null, false, $by);
            $narrative->confirmAll($line, $by);
            $narrative->submit($line, $by);
        });
    }

    /** Paid, then the patient changed his mind: refund asked for at the counter, granted by the manager, order cancelled. */
    private function refundAndCancel(Order $order, CarbonImmutable $time): void
    {
        $this->at($time->addMinutes(25), function () use ($order) {
            $request = $this->as('reception', 'MAIN', function (User $by) use ($order) {
                $payment = Payment::query()->where('invoice_id', Invoice::query()->where('order_id', $order->id)->value('id'))->firstOrFail();

                return app(ApprovalRequestService::class)->open('refund', ['amount' => $payment->amount, 'method' => 'cash'], 'Patient does not want the test any more.', $payment->id, $by);
            });
            $this->as('manager', 'MAIN', function (User $by) use ($request, $order) {
                app(ApprovalRequestService::class)->approve(ApprovalRequest::query()->findOrFail($request->id), $by, 'Sample was not taken yet.');
                app(OrderService::class)->cancel(Order::query()->findOrFail($order->id), 'Refunded at the patient\'s request.', $by);
            });
        });
    }

    // ------------------------------------------------------------------ insurance

    /** Six insured visits, so that a claim waits at every desk: draft, ready, in a batch, partly approved, paid. */
    private function planInsurance(): void
    {
        $visits = [[38, 5, 'SAMPLE-PVT', ['LFT', 'RFT']], [33, 13, 'SAMPLE-PVT', ['TFT']], [27, 22, 'SAMPLE-GOV', ['CBC', 'LIPID']], [20, 5, 'SAMPLE-PVT', ['CBC', 'VITD']], [9, 22, 'SAMPLE-GOV', ['HBA1C', 'FBS']], [3, 13, 'SAMPLE-PVT', ['LIPID']]];
        foreach ($visits as [$days, $patient, $insurer, $tests]) {
            // the sample policies run for the calendar year: early in January the older visits do not exist
            if ($this->day($days)->setTimezone($this->tz)->year === $this->now->setTimezone($this->tz)->year) {
                $this->order($this->day($days, '12:10'), ['patient' => $patient, 'branch' => 'MAIN', 'tests' => $tests, 'kind' => 'abnormal', 'stage' => 'reported', 'pay' => 'card', 'insurer' => $insurer]);
            }
        }

        $this->at($this->day(15, '15:00'), fn () => $this->submitClaims('SAMPLE-PVT', send: true));
        $this->at($this->day(10, '15:00'), fn () => $this->decideClaims());
        $this->at($this->day(6, '15:00'), fn () => $this->receiveRemittance());
        $this->at($this->day(5, '15:00'), fn () => $this->submitClaims('SAMPLE-GOV', send: false));
    }

    private function coverage(int $patient, string $insurer, User $by): string
    {
        return $this->coverages[$patient] ??= (string) PatientCoverage::query()->create([
            'patient_id' => $this->patients[$patient]->id, 'policy_id' => InsurancePolicy::query()->where('policy_no', 'DEMO-'.$insurer)->firstOrFail()->id, 'member_no' => sprintf('DEMO-M%03d', $patient + 1), 'relationship' => 'self',
            'valid_from' => now()->startOfYear()->toDateString(), 'valid_to' => now()->endOfYear()->toDateString(), 'is_primary' => true, 'created_by' => $by->id,
        ])->id;
    }

    private function claims(string $insurer, array $statuses): array
    {
        return DB::table('claims as c')->join('insurers as i', 'i.id', '=', 'c.insurer_id')->where('c.company_id', $this->company)->where('i.code', $insurer)->whereIn('c.status', $statuses)->orderBy('c.claim_no')->pluck('c.id')->all();
    }

    private function submitClaims(string $insurer, bool $send): void
    {
        $this->as('accountant', 'MAIN', function (User $by) use ($insurer, $send) {
            $ids = $this->claims($insurer, ['draft']);
            foreach ($ids as $id) {
                app(ClaimService::class)->ready($id, $by);
            }
            if ($ids === []) {
                return;
            }
            $batch = app(SubmissionService::class)->create(['insurer_id' => (string) DB::table('insurers')->where('company_id', $this->company)->where('code', $insurer)->value('id'), 'claim_ids' => $send ? $ids : [$ids[0]], 'cover_note' => 'Monthly claims of the demo lab.'], $by);
            $send && app(SubmissionService::class)->markSent((string) $batch->id, 'email', 'DEMO-MAIL-1', $by);
        });
    }

    private function decideClaims(): void
    {
        $this->as('accountant', 'MAIN', function (User $by) {
            $claims = app(ClaimService::class);
            foreach ($this->claims('SAMPLE-PVT', ['submitted']) as $i => $id) {
                $claims->acknowledge($id, $by, sprintf('DEMO-REF-%03d', $i + 1));
                if ($i === 0) {
                    $claims->adjudicate($id, 'approved', [], null, null, $by);
                } elseif ($i === 1) {
                    $line = DB::table('claim_lines')->where('company_id', $this->company)->where('claim_id', $id)->orderBy('id')->first();
                    $reason = (string) DB::table('denial_reasons')->where('company_id', $this->company)->where('code', 'PRC-01')->value('id');
                    $claims->adjudicate($id, 'partially_approved', [$line->id => ['approved_amount' => Money::fmt(intdiv(Money::cents($line->billed_amount) * 8, 10)), 'denial_reason_id' => $reason]], $reason, 'Paid at the contracted rate.', $by);
                }
            }
        });
    }

    private function receiveRemittance(): void
    {
        $this->as('accountant', 'MAIN', function (User $by) {
            foreach ($this->claims('SAMPLE-PVT', ['approved']) as $id) {
                $claim = DB::table('claims')->where('company_id', $this->company)->where('id', $id)->first(['insurer_id', 'billed_amount']);
                app(RemittanceService::class)->post(['insurer_id' => $claim->insurer_id, 'received_on' => now($this->tz)->toDateString(), 'method' => 'bank_transfer', 'reference' => 'DEMO-ADVICE-1', 'amount' => $claim->billed_amount,
                    'allocations' => [['claim_id' => $id, 'amount' => $claim->billed_amount]]], $by);
            }
        });
    }

    // ------------------------------------------------------------------ money in and out

    private function planMoney(): void
    {
        $bank = (string) DB::table('accounting_bank_accounts')->where('company_id', $this->company)->where('kind', 'bank')->where('is_active', true)->orderBy('created_at')->value('id');
        $record = fn (int $days, array $d, string $branch = 'MAIN', string $time = '13:30') => $this->at($this->day($days, $time), fn () => $this->as('accountant', $branch, fn (User $by) => app(FinanceService::class)->create($d + ['branch_id' => $this->branch[$branch], 'method' => 'bank'], $by)));

        // before the counter opens, so that no cashier's drawer is involved
        $record(self::HISTORY_DAYS, ['kind' => 'drawer_topup', 'method' => 'cash', 'amount' => 600000, 'note' => 'Owner puts in working capital'], time: '07:00');
        $record(self::HISTORY_DAYS, ['kind' => 'cash_to_bank', 'method' => 'cash', 'amount' => 550000, 'bank_account_id' => $bank, 'note' => 'Banked'], time: '07:10');
        foreach ([80, 50, 20] as $i => $days) {
            $record($days, ['kind' => 'expense', 'category' => 'rent', 'amount' => 45000, 'bank_account_id' => $bank, 'reference' => 'RENT-'.($i + 1), 'note' => 'Rent of the main branch']);
            $record($days - 2, ['kind' => 'expense', 'category' => 'electricity', 'amount' => 12500 + 900 * $i, 'bank_account_id' => $bank, 'note' => 'Electricity bill']);
            $record($days - 5, ['kind' => 'expense', 'category' => 'salaries', 'amount' => 85000, 'bank_account_id' => $bank, 'note' => 'Salaries']);
        }
        foreach ([75, 61, 47, 33, 19, 8, 1] as $days) {
            $record($days, ['kind' => 'expense', 'category' => 'courier', 'method' => 'cash', 'amount' => 450, 'note' => 'Rider between the branches']);
        }
        $record(36, ['kind' => 'expense', 'category' => 'repairs', 'amount' => 6500, 'bank_account_id' => $bank, 'note' => 'Centrifuge brushes replaced']);
        $record(14, ['kind' => 'income', 'category' => 'scrap', 'method' => 'cash', 'amount' => 1800, 'note' => 'Old cartons sold']);
        $record(12, ['kind' => 'client_receipt', 'amount' => 1500, 'bank_account_id' => $bank, 'corporate_client_id' => (string) DB::table('corporate_clients')->where('company_id', $this->company)->where('code', 'CORP01')->value('id'), 'note' => 'Part payment of the open invoices']);

        // the doctor's commission of the first two months, paid out
        $this->at($this->day(25, '16:00'), fn () => $this->as('accountant', 'MAIN', fn (User $by) => app(CommissionService::class)
            ->payout($this->referrers['DR001'], $this->day(self::HISTORY_DAYS + 1)->toDateString(), $this->day(30)->toDateString(), 'bank_transfer', $by, 'DEMO-PAYOUT-1')));
    }

    // ------------------------------------------------------------------ store

    private function planStock(): void
    {
        // sku => [batch, expires in days (from today), quantity]: one batch runs out in under two weeks, needles are nearly gone, slides were never bought
        $opening = ['SKU-CBC-RGT' => ['L2406', 90, 18], 'SKU-GLU-RGT' => ['G1190', 45, 12], 'SKU-EDTA' => ['E8841', 200, 40], 'SKU-SST' => ['S7712', 12, 26], 'SKU-NEEDLE' => ['N3301', 400, 15], 'SKU-CTRL-N' => ['C220', 25, 6]];
        $this->at($this->day(self::HISTORY_DAYS, '10:00'), fn () => $this->as('store', 'MAIN', function (User $by) use ($opening) {
            foreach ($opening as $sku => [$batch, $days, $quantity]) {
                $item = Item::query()->where('sku', $sku)->firstOrFail();
                if (! StockBatch::query()->where('item_id', $item->id)->exists()) {
                    app(StockService::class)->opening(['item_id' => $item->id, 'batch_no' => $batch, 'expiry_date' => $this->now->addDays($days)->toDateString(), 'quantity' => $quantity, 'unit_cost' => 1500], $by, $this->branch['MAIN']);
                }
            }
        }));

        foreach (range(84, 7, -7) as $days) {
            $this->at($this->day($days, '08:20'), fn () => $this->as('technician', 'MAIN', function (User $by) {
                foreach (['SKU-CBC-RGT', 'SKU-EDTA', 'SKU-SST', 'SKU-NEEDLE'] as $sku) {
                    $batch = StockBatch::query()->where('item_id', Item::query()->where('sku', $sku)->value('id'))->where('quantity_on_hand', '>', 1)->orderBy('expiry_date')->first();
                    $batch !== null && app(StockService::class)->move($batch, 'issue', 1, $by, 'Weekly issue to the bench');
                }
            }));
        }

        $this->purchase(62, 'SUP01', [['SKU-GLU-RGT', 6, 1650], ['SKU-CTRL-N', 4, 2100]], receive: 1.0, invoice: 'DEMO-SI-101');
        $this->purchase(13, 'SUP02', [['SKU-EDTA', 20, 950], ['SKU-SST', 20, 1050]], receive: 0.5, invoice: 'DEMO-SI-207');
        $this->purchase(4, 'SUP01', [['SKU-CBC-RGT', 10, 8200]]);
        $this->purchase(1, 'SUP02', [['SKU-NEEDLE', 20, 780], ['SKU-SLIDES', 10, 420]], send: false);

        $bank = (string) DB::table('accounting_bank_accounts')->where('company_id', $this->company)->where('kind', 'bank')->where('is_active', true)->orderBy('created_at')->value('id');
        $this->at($this->day(32, '14:00'), fn () => $this->as('accountant', 'MAIN', fn (User $by) => app(FinanceService::class)->create(['kind' => 'supplier_payment', 'branch_id' => $this->branch['MAIN'], 'method' => 'bank', 'bank_account_id' => $bank, 'amount' => 18300,
            'supplier_id' => (string) DB::table('suppliers')->where('company_id', $this->company)->where('code', 'SUP01')->value('id'), 'reference' => 'DEMO-SI-101', 'note' => 'Supplier invoice paid'], $by)));
    }

    /** @param  list<array{0: string, 1: int, 2: int}>  $lines  sku, quantity, unit cost */
    private function purchase(int $daysAgo, string $supplier, array $lines, float $receive = 0.0, ?string $invoice = null, bool $send = true): void
    {
        $this->at($this->day($daysAgo, '11:00'), function (CarbonImmutable $time) use ($supplier, $lines, $receive, $invoice, $send) {
            $po = $this->as('store', 'MAIN', function (User $by) use ($supplier, $lines) {
                $po = PurchaseOrder::query()->create(['po_no' => app(NumberSequenceService::class)->next('purchase_order', $this->branch['MAIN']), 'supplier_id' => (string) DB::table('suppliers')->where('company_id', $this->company)->where('code', $supplier)->value('id'),
                    'ordered_at' => now($this->tz)->toDateString(), 'expected_at' => now($this->tz)->addDays(7)->toDateString(), 'created_by' => $by->id]);
                foreach ($lines as [$sku, $quantity, $cost]) {
                    PurchaseOrderLine::query()->create(['purchase_order_id' => $po->id, 'item_id' => Item::query()->where('sku', $sku)->firstOrFail()->id, 'qty_ordered' => $quantity, 'unit_cost' => $cost]);
                }
                app(LabAudit::class)->custom($this->company, $this->branch['MAIN'], 'purchase_order_created', 'purchase_order', $po->id, null, ['po_no' => $po->po_no]);

                return $po;
            });
            $send && $this->at($time->addHour(), fn () => $this->as('manager', 'MAIN', function (User $by) use ($po) {
                PurchaseOrder::query()->findOrFail($po->id)->forceFill(['status' => 'sent', 'approved_by' => $by->id])->save();
                app(LabAudit::class)->custom($this->company, $this->branch['MAIN'], 'purchase_order_sent', 'purchase_order', $po->id);
            }));
            $receive > 0 && $this->at($time->addDays(4), fn () => $this->as('store', 'MAIN', function (User $by) use ($po, $receive, $invoice) {
                $lines = PurchaseOrderLine::query()->where('purchase_order_id', $po->id)->get();
                app(StockService::class)->receive(PurchaseOrder::query()->findOrFail($po->id), $lines->map(fn ($l, $i) => ['line_id' => $l->id, 'qty' => (float) $l->qty_ordered * $receive, 'batch_no' => $invoice.'-'.($i + 1), 'expiry_date' => $this->now->addMonths(10)->toDateString()])->all(), $by, $invoice, null);
            }));
        });
    }

    // ------------------------------------------------------------------ appointments

    /** Bookings for today and tomorrow (the next open day when one of them is a Sunday) and what became of the earlier ones. */
    private function planAppointments(): void
    {
        $today = $this->now->setTimezone($this->tz)->startOfDay();
        $open = fn (CarbonImmutable $d, int $step) => $d->isSunday() ? $d->addDays($step) : $d;
        $day = ['before' => $open($today->subDays(2), -1), 'today' => $open($today, 1)];
        $day['tomorrow'] = $open($day['today']->addDay(), 1);

        $bookings = [
            ['before', 15, 'lab_visit', '09:00', ['CBC'], 'completed'], ['before', 17, 'lab_visit', '10:30', ['LFT'], 'no_show'], ['before', 20, 'lab_visit', '11:00', ['TFT'], 'cancelled'],
            ['today', 4, 'lab_visit', '09:15', ['LIPID', 'FBS'], 'confirmed'], ['today', 6, 'lab_visit', '11:30', ['CBC'], 'confirmed'], ['today', 16, 'imaging', '12:00', ['USG-ABD'], 'confirmed'], ['today', 33, 'lab_visit', '16:00', ['VITD'], 'requested'],
            ['tomorrow', 1, 'lab_visit', '08:30', ['FBS', 'HBA1C'], 'confirmed'], ['tomorrow', 12, 'home_collection', '09:00', ['CBC', 'LFT'], 'confirmed'], ['tomorrow', 29, 'imaging', '10:20', ['USG-ABD'], 'requested'], ['tomorrow', 37, 'lab_visit', '17:15', ['TFT'], 'requested'],
        ];

        $this->at($this->day(5, '09:30'), fn () => $this->as('manager', 'MAIN', function () {
            app(SlotService::class)->ensureDefaults($this->branch['MAIN']);
            AppointmentResource::query()->create(['kind' => 'modality', 'code' => 'US1', 'name' => 'Ultrasound room', 'modality' => 'ultrasound', 'capacity_per_slot' => 1]);
        }));

        foreach ($bookings as $i => [$when, $patient, $type, $slot, $tests, $status]) {
            $date = $day[$when];
            $this->at($this->day(4, '14:00')->addMinutes($i * 6), fn () => $this->as('reception', 'MAIN', function (User $by) use ($patient, $type, $slot, $tests, $status, $date) {
                $service = app(AppointmentService::class);
                $a = $service->book(['patient_id' => $this->patient($patient, $by)->id, 'type' => $type, 'date' => $date->toDateString(), 'slot_start' => $slot, 'source' => 'phone', 'items' => array_map(fn (string $t) => ['type' => 'test', 'id' => $this->tests[$t]], $tests)]
                    + ($type === 'imaging' ? ['resource_id' => (string) AppointmentResource::query()->where('code', 'US1')->value('id')] : []) + ($type === 'home_collection' ? ['address' => '13 Demo Street, Johar Town', 'city' => 'Lahore'] : []), $by);
                if ($status === 'requested') {
                    return;
                }
                $service->transition($a, 'confirmed', $by);
                $later = $date->setTimeFromTimeString($slot)->utc();
                $status === 'no_show' && $this->at($later->addHours(2), fn () => $this->as('reception', 'MAIN', fn (User $by) => $service->transition($a, 'no_show', $by, 'Did not come')));
                $status === 'cancelled' && $this->at($later->subHours(3), fn () => $this->as('reception', 'MAIN', fn (User $by) => $service->cancel($a, 'Patient is travelling.', $by)));
                $status === 'completed' && $this->at($later, fn (CarbonImmutable $t) => $this->arrive($a->id, $t, $tests));
            }));
        }
    }

    /** The patient came: the booking becomes an order and is worked like any other. */
    private function arrive(string $appointment, CarbonImmutable $time, array $tests): void
    {
        $order = $this->as('reception', 'MAIN', function (User $by) use ($appointment) {
            $a = app(AppointmentService::class)->transition(Appointment::query()->findOrFail($appointment), 'arrived', $by);
            $order = app(AppointmentConversion::class)->convert($a, $by)['order'];
            $this->pay(Invoice::query()->where('order_id', $order->id)->firstOrFail(), 'full', $by, 'MAIN');

            return $order;
        });
        $this->work($order, $time, ['patient' => 15, 'branch' => 'MAIN', 'tests' => $tests, 'kind' => 'normal', 'stage' => 'reported', 'pace' => 1.0]);
        $this->at($time->addMinutes(15), fn () => $this->as('reception', 'MAIN', fn (User $by) => app(AppointmentService::class)->transition(Appointment::query()->findOrFail($appointment), 'completed', $by)));
    }

    // ------------------------------------------------------------------ the end

    private function finish(): void
    {
        foreach (self::IMAGING_PRICES as $code => $price) {
            DB::table('tests')->where('id', $this->tests[$code])->update(['base_price' => $price]);
        }

        $this->actAs($this->staff['owner']);

        // the patient login: patient 0 already got one with the first report
        $portal = app(PatientPortalService::class);
        $account = $portal->ensureAccount($this->patients[0]);
        $user = User::query()->findOrFail($account->user_id);
        $this->giveDemoLogin($user, self::PATIENT_EMAIL, fn (string $password) => $portal->completePasswordChange($account, $password));

        // people read their notices; only the last day is still unread
        DB::table('notifications')->whereIn('notifiable_id', User::query()->where('company_id', $this->company)->select('id'))->whereNull('read_at')->where('created_at', '<', $this->now->subDay())->update(['read_at' => DB::raw('created_at')]);

        app(DailyStatsRefresher::class)->refresh($this->company, $this->now->subDays(DemoStaffSeeder::OPENED_DAYS_AGO), $this->now->addDay());
        Setting::put('demo', self::MARKER, ['started_at' => $this->now->toIso8601String(), 'finished_at' => CarbonImmutable::now()->toIso8601String()]);
    }
}
