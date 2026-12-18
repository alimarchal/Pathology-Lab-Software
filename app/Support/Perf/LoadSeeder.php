<?php

namespace App\Support\Perf;

use App\Actions\CreateCompanyWithDefaults;
use App\Jobs\RefreshDailyStats;
use App\Services\Accounting\ChartSeeder;
use App\Support\Security\BlindIndex;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Synthetic production-sized data for performance work (lab:load-seed). NEVER part of normal seeding and never run against a database you care about:
 * it creates three companies (slug load-lab-1..3) with 10 branches and, at scale 1.0, 200k patients, 1M orders, ~4M order items, ~4M results,
 * 1M invoices, ~1M payments, ~1M posted journal entries (2 lines each), 2M audit logs, 500k notifications, 300k appointments and 1M stock movements.
 *
 * How it stays fast: master data goes through the real application services (company onboarding, chart of accounts); patients are written in PHP
 * (they need real encryption and HMAC blind indexes so the search paths behave like production); everything else is set-based INSERT ... SELECT over
 * generate_series, with time-ordered UUID v7 ids generated in SQL (heap order follows time, exactly like rows created by the app).
 * Journal rows are posted by the database guards in production; here those triggers are disabled inside ONE transaction (needs table ownership)
 * and the hash chain is NOT verifiable on seeded data.
 */
class LoadSeeder
{
    /** @var array<string, float> seconds per stage */
    public array $timings = [];

    private CarbonImmutable $now;

    private int $span = 540; // days of history

    /** branch weights per company (sum = 1.0); companies are 50 / 30 / 20 % of the volume */
    private const BRANCH_WEIGHTS = [[0.22, 0.12, 0.09, 0.07], [0.14, 0.09, 0.07], [0.09, 0.06, 0.05]];

    public function __construct(private readonly Closure $say, private readonly float $scale = 1.0, private readonly int $seed = 42) {}

    public function run(): void
    {
        DB::disableQueryLog();
        mt_srand($this->seed);
        $this->now = CarbonImmutable::now();

        if (DB::table('companies')->where('slug', 'like', 'load-lab-%')->exists()) {
            throw new RuntimeException('Load companies already exist in this database. Use a fresh scratch database (migrate:fresh).');
        }

        $this->stage('session', fn () => $this->session());
        $this->stage('partitions (2025 history)', fn () => $this->partitions());
        $this->stage('companies, branches, users, masters', fn () => $this->masters());
        $this->stage('chart of accounts + periods', fn () => $this->accounting());
        $this->stage('patients (encrypted + blind index)', fn () => $this->patients());
        $this->stage('orders', fn () => $this->orders());
        $this->stage('order items', fn () => $this->items());
        $this->stage('results', fn () => $this->results());
        $this->stage('samples', fn () => $this->samples());
        $this->stage('invoices + items', fn () => $this->invoices());
        $this->stage('payments', fn () => $this->payments());
        $this->stage('reports', fn () => $this->reports());
        $this->stage('journal entries + lines', fn () => $this->journal());
        $this->stage('audit logs', fn () => $this->audit());
        $this->stage('notifications', fn () => $this->notifications());
        $this->stage('appointments', fn () => $this->appointments());
        $this->stage('stock', fn () => $this->stock());
        $this->stage('number sequences', fn () => $this->sequences());
        $this->stage('dashboard summaries (RefreshDailyStats)', fn () => RefreshDailyStats::dispatchSync($this->span + 2));
        $this->stage('drop staging', fn () => $this->dropStaging());
        $this->stage('VACUUM (ANALYZE)', fn () => $this->vacuum());
    }

    public function keepStaging(): void
    {
        $this->keep = true;
    }

    private bool $keep = false;

    private function stage(string $name, Closure $fn): void
    {
        $t = microtime(true);
        ($this->say)("  ... {$name}");
        $fn();
        $this->timings[$name] = round(microtime(true) - $t, 1);
        ($this->say)(sprintf('      %s: %.1f s', $name, $this->timings[$name]));
    }

    private function n(int $base): int
    {
        return max(1, (int) round($base * $this->scale));
    }

    private function sql(string $sql, array $tokens = []): int
    {
        // PDO::exec: no placeholder parsing (the SQL contains casts and JSON literals), returns the affected row count
        return (int) DB::connection()->getPdo()->exec($tokens === [] ? $sql : strtr($sql, $tokens));
    }

    private function session(): void
    {
        DB::unprepared("SET work_mem = '256MB'");
        DB::unprepared("SET maintenance_work_mem = '512MB'");
        DB::unprepared('SET synchronous_commit = off');
        DB::unprepared('SET jit = off');
        DB::unprepared('SELECT setseed('.($this->seed / 100).')');
        // time-ordered UUID v7 generated in SQL (no extension, PG 13+): 48-bit ms timestamp + random, version/variant bits set
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION pg_temp.ls_uuid7(ts timestamptz) RETURNS uuid LANGUAGE sql VOLATILE AS $$
    SELECT encode(
        set_bit(set_bit(
            overlay(uuid_send(gen_random_uuid()) placing substring(int8send((extract(epoch FROM ts) * 1000)::bigint) FROM 3) FROM 1 FOR 6),
        52, 1), 53, 1), 'hex')::uuid
$$
SQL);
    }

    private function partitions(): void
    {
        foreach (['audit_logs', 'stock_movements'] as $table) {
            foreach (range((int) $this->now->subDays($this->span + 5)->format('Y'), (int) $this->now->format('Y')) as $year) {
                DB::selectOne('SELECT lab_ensure_year_partition(?::regclass, ?)', [$table, $year]);
            }
        }
    }

    // ------------------------------------------------------------------------------------------------------------ masters

    private function masters(): void
    {
        $hash = Hash::make('load-test-password');
        $companies = [];

        foreach ([1, 2, 3] as $k) {
            $lab = app(CreateCompanyWithDefaults::class)->handle(
                ['name' => "Load Lab {$k}"],
                ['owner_name' => "Load Owner {$k}", 'owner_email' => "owner{$k}@load.test", 'owner_password' => 'load-test-password'],
            );
            $companyId = $lab['company']->id;
            $branches = [['id' => $lab['branch']->id, 'code' => 'MAIN']];
            $extra = count(self::BRANCH_WEIGHTS[$k - 1]) - 1;
            for ($b = 1; $b <= $extra; $b++) {
                $id = Str::uuid7()->toString();
                DB::table('branches')->insert(['id' => $id, 'company_id' => $companyId, 'code' => sprintf('B%02d', $b), 'name' => "Branch {$b}", 'city' => 'Lahore', 'created_at' => $this->now, 'updated_at' => $this->now]);
                $branches[] = ['id' => $id, 'code' => sprintf('B%02d', $b)];
            }
            DB::table('branch_user')->insert(collect($branches)->map(fn ($b) => ['company_id' => $companyId, 'user_id' => $lab['owner']->id, 'branch_id' => $b['id']])->skip(1)->all());
            $companies[] = ['k' => $k, 'id' => $companyId, 'owner' => $lab['owner']->id, 'branches' => $branches];
        }

        $this->sql('DROP TABLE IF EXISTS ls_co, ls_br, ls_test, ls_param, ls_users CASCADE');
        $this->sql('CREATE UNLOGGED TABLE ls_co (company_id uuid PRIMARY KEY, k int, w numeric, pat_cnt int, test_cnt int, ref_ids uuid[], centre_ids uuid[], dept_ids uuid[], sample_type_id uuid, rev_ids uuid[], cash_id uuid, ar_id uuid)');
        $this->sql('CREATE UNLOGGED TABLE ls_br (branch_id uuid PRIMARY KEY, company_id uuid, code text, w numeric, cum numeric, user_ids uuid[], shift_id uuid)');

        $cum = 0;
        foreach ($companies as $c) {
            $w = array_sum(self::BRANCH_WEIGHTS[$c['k'] - 1]);
            DB::table('ls_co')->insert(['company_id' => $c['id'], 'k' => $c['k'], 'w' => $w]);
            foreach ($c['branches'] as $i => $b) {
                $cum += self::BRANCH_WEIGHTS[$c['k'] - 1][$i];
                DB::table('ls_br')->insert(['branch_id' => $b['id'], 'company_id' => $c['id'], 'code' => $b['code'], 'w' => self::BRANCH_WEIGHTS[$c['k'] - 1][$i], 'cum' => round($cum, 4)]);
            }
        }
        $this->sql('UPDATE ls_br SET cum = 1.0 WHERE cum = (SELECT max(cum) FROM ls_br)');

        // 6 staff per branch (shared password hash), reachable through branch_user; owners already reach every branch
        $this->sql(<<<'SQL'
INSERT INTO users (id, name, email, password, company_id, default_branch_id, is_active, email_verified_at, created_at, updated_at)
SELECT pg_temp.ls_uuid7(now()), 'Staff ' || b.code || '-' || u, lower(b.code) || u || '.c' || co.k || '@load.test', :hash, b.company_id, b.branch_id, true, now(), now(), now()
FROM ls_br b JOIN ls_co co USING (company_id) CROSS JOIN generate_series(1, 6) u
SQL, [':hash' => DB::getPdo()->quote($hash)]);
        $this->sql(<<<'SQL'
INSERT INTO branch_user (company_id, user_id, branch_id)
SELECT u.company_id, u.id, u.default_branch_id FROM users u WHERE u.email LIKE '%@load.test' AND u.default_branch_id IS NOT NULL AND u.email NOT LIKE 'owner%'
SQL);
        $this->sql('UPDATE ls_br b SET user_ids = x.ids FROM (SELECT default_branch_id AS bid, array_agg(id ORDER BY id) ids FROM users WHERE email LIKE \'%@load.test\' AND email NOT LIKE \'owner%\' GROUP BY 1) x WHERE x.bid = b.branch_id');

        // departments, sample types, units
        $this->sql(<<<'SQL'
INSERT INTO departments (id, company_id, code, name, sort_order)
SELECT pg_temp.ls_uuid7(now()), co.company_id, d.code, d.name, d.ord
FROM ls_co co CROSS JOIN (VALUES ('HEM','Haematology',1),('BIO','Biochemistry',2),('MIC','Microbiology',3),('IMM','Immunology',4),('SER','Serology',5),('HRM','Hormones',6),('URI','Urinalysis',7),('STL','Stool',8),('COA','Coagulation',9),('HIS','Histopathology',10)) d(code, name, ord)
SQL);
        $this->sql(<<<'SQL'
INSERT INTO sample_types (id, company_id, code, name)
SELECT pg_temp.ls_uuid7(now()), co.company_id, s.code, s.name FROM ls_co co CROSS JOIN (VALUES ('SERUM','Serum'),('EDTA','Whole blood EDTA'),('URINE','Urine'),('STOOL','Stool')) s(code, name)
SQL);
        $this->sql(<<<'SQL'
INSERT INTO units (id, company_id, code, name)
SELECT pg_temp.ls_uuid7(now()), co.company_id, u, u FROM ls_co co CROSS JOIN unnest(ARRAY['mg/dL','g/dL','U/L','mmol/L','x10^3/uL','%','fL','pg','ng/mL','IU/L']) u
SQL);

        // tests (250 per company; every 33rd is a multi-parameter panel) and their parameters
        $this->sql(<<<'SQL'
INSERT INTO tests (id, company_id, department_id, code, name, short_name, sample_type_id, tat_hours, base_price, sort_order)
SELECT pg_temp.ls_uuid7(now()), co.company_id, d.id, 'T' || lpad(i::text, 4, '0'),
       (ARRAY['Complete Blood Count','Haemoglobin','Blood Glucose Fasting','HbA1c','Lipid Profile','Liver Function','Kidney Function','Serum Creatinine','Urea','Uric Acid','TSH','Free T4','Vitamin D','Vitamin B12','Ferritin','Iron','CRP','ESR','PT/INR','D-Dimer','Urine R/E','Urine Culture','Stool R/E','HBsAg','Anti-HCV','HIV Screening','Dengue NS1','Widal','Malaria Parasite','PSA','Calcium','Sodium','Potassium','Chloride','Magnesium','Phosphorus','Albumin','Bilirubin Total','ALT','AST'])[1 + (i % 40)] || ' ' || (1 + i / 40),
       'T' || i, st.id, 24, 200 + ((i * 37) % 96) * 50, i
FROM ls_co co CROSS JOIN generate_series(1, 250) i
JOIN LATERAL (SELECT id FROM departments WHERE company_id = co.company_id ORDER BY sort_order OFFSET (i % 10) LIMIT 1) d ON true
JOIN LATERAL (SELECT id FROM sample_types WHERE company_id = co.company_id ORDER BY code OFFSET (i % 3) LIMIT 1) st ON true
SQL);
        $this->sql(<<<'SQL'
INSERT INTO test_parameters (id, company_id, test_id, code, name, unit_id, result_type, decimals, sort_order)
SELECT pg_temp.ls_uuid7(now()), t.company_id, t.id, 'P' || k, t.name || CASE WHEN np.n > 1 THEN ' #' || k ELSE '' END, u.id, 'numeric', 1, k
FROM tests t
JOIN LATERAL (SELECT CASE WHEN t.sort_order % 33 = 0 THEN 3 + t.sort_order % 9 ELSE 1 END AS n) np ON true
CROSS JOIN LATERAL generate_series(1, np.n) k
JOIN LATERAL (SELECT id FROM units WHERE company_id = t.company_id ORDER BY code OFFSET (k % 10) LIMIT 1) u ON true
WHERE t.company_id IN (SELECT company_id FROM ls_co)
SQL);
        $this->sql(<<<'SQL'
CREATE UNLOGGED TABLE ls_test AS
SELECT t.company_id, row_number() OVER (PARTITION BY t.company_id ORDER BY t.sort_order) AS rn, t.id AS test_id, t.base_price AS price, t.department_id AS dept_id,
       (SELECT count(*) FROM test_parameters p WHERE p.test_id = t.id)::int AS nparams
FROM tests t WHERE t.company_id IN (SELECT company_id FROM ls_co)
SQL);
        $this->sql('CREATE UNIQUE INDEX ON ls_test (company_id, rn)');
        $this->sql(<<<'SQL'
CREATE UNLOGGED TABLE ls_param AS
SELECT p.test_id, p.sort_order AS k, p.id AS parameter_id, u.code AS unit, 4.0 + (p.sort_order % 5) AS lo, 11.0 + (p.sort_order % 7) AS hi
FROM test_parameters p LEFT JOIN units u ON u.id = p.unit_id WHERE p.company_id IN (SELECT company_id FROM ls_co)
SQL);
        $this->sql('CREATE UNIQUE INDEX ON ls_param (test_id, k)');

        // referrers, collection centres, cashier shifts (one closed shift per branch carries the cash payments)
        $this->sql(<<<'SQL'
INSERT INTO referrers (id, company_id, code, name, specialization)
SELECT pg_temp.ls_uuid7(now()), co.company_id, 'R' || lpad(i::text, 3, '0'), 'Dr. ' || (ARRAY['Ahmed','Fatima','Hassan','Ayesha','Bilal','Sana','Imran','Zainab'])[1 + i % 8] || ' ' || (ARRAY['Khan','Malik','Sheikh','Butt','Raza','Qureshi','Siddiqui'])[1 + i % 7], 'General Physician'
FROM ls_co co CROSS JOIN generate_series(1, 80) i
SQL);
        $this->sql(<<<'SQL'
INSERT INTO collection_centres (id, company_id, branch_id, code, name, city)
SELECT pg_temp.ls_uuid7(now()), b.company_id, b.branch_id, 'CC-' || b.code || i, 'Collection centre ' || b.code || '/' || i, 'Lahore' FROM ls_br b CROSS JOIN generate_series(1, 2) i
SQL);
        $this->sql(<<<'SQL'
INSERT INTO cashier_shifts (id, company_id, branch_id, user_id, status, opened_at, opening_cash, closed_at, expected_cash, counted_cash)
SELECT pg_temp.ls_uuid7(now()), b.company_id, b.branch_id, b.user_ids[1], 'closed', now() - interval '800 days', 0, now() - interval '799 days', 0, 0 FROM ls_br b
SQL);
        $this->sql('UPDATE ls_br b SET shift_id = s.id FROM cashier_shifts s WHERE s.branch_id = b.branch_id');

        $this->sql(<<<'SQL'
UPDATE ls_co co SET
  test_cnt = (SELECT count(*) FROM ls_test t WHERE t.company_id = co.company_id),
  ref_ids = (SELECT array_agg(id ORDER BY id) FROM referrers r WHERE r.company_id = co.company_id),
  centre_ids = (SELECT array_agg(id ORDER BY id) FROM collection_centres c WHERE c.company_id = co.company_id),
  dept_ids = (SELECT array_agg(id ORDER BY sort_order) FROM departments d WHERE d.company_id = co.company_id),
  sample_type_id = (SELECT id FROM sample_types s WHERE s.company_id = co.company_id ORDER BY code LIMIT 1)
SQL);

        // stock masters
        $this->sql(<<<'SQL'
INSERT INTO items (id, company_id, sku, name, category, uom, reorder_level, reorder_qty, standard_cost)
SELECT pg_temp.ls_uuid7(now()), co.company_id, 'SKU' || lpad(i::text, 4, '0'), 'Reagent / consumable ' || i, (ARRAY['reagent','consumable','kit','control'])[1 + i % 4], 'pcs', 20, 100, 50 + i
FROM ls_co co CROSS JOIN generate_series(1, 60) i
SQL);
        $this->sql(<<<'SQL'
INSERT INTO stock_batches (id, company_id, branch_id, item_id, batch_no, expiry_date, quantity_received, quantity_on_hand, unit_cost, received_at)
SELECT pg_temp.ls_uuid7(now()), b.company_id, b.branch_id, i.id, 'LOT' || n, (now() + (n * 90 + (random() * 200)::int) * interval '1 day')::date, 100000, 100000, i.standard_cost, now() - interval '500 days'
FROM ls_br b JOIN items i ON i.company_id = b.company_id CROSS JOIN generate_series(1, 2) n
SQL);

    }

    private function accounting(): void
    {
        $companyIds = DB::table('ls_co')->orderBy('k')->pluck('company_id');
        // monthly periods covering history and the coming year
        $this->sql(<<<'SQL'
INSERT INTO accounting_periods (id, company_id, name, starts_on, ends_on)
SELECT pg_temp.ls_uuid7(now()), co.company_id, to_char(m, 'YYYY-MM'), m::date, (m + interval '1 month - 1 day')::date
FROM ls_co co CROSS JOIN generate_series(date '2025-01-01', date '2027-12-01', interval '1 month') m
-- a company may already have periods (accounting is provisioned when a company is created): only add months that do not overlap one
WHERE NOT EXISTS (SELECT 1 FROM accounting_periods p WHERE p.company_id = co.company_id AND daterange(p.starts_on, p.ends_on, '[]') && daterange(m::date, (m + interval '1 month - 1 day')::date, '[]'))
SQL);
        foreach ($companyIds as $id) {
            app(ChartSeeder::class)->seed($id);
        }
        // accounts used by the synthetic sales vouchers
        $this->sql(<<<'SQL'
UPDATE ls_co co SET
  cash_id = (SELECT a.id FROM accounting_chart_of_accounts a JOIN accounting_account_types t ON t.id = a.account_type_id WHERE a.company_id = co.company_id AND t.code = 'ASSET' AND NOT a.is_group AND a.is_active ORDER BY a.code LIMIT 1),
  ar_id = (SELECT a.id FROM accounting_chart_of_accounts a JOIN accounting_account_types t ON t.id = a.account_type_id WHERE a.company_id = co.company_id AND t.code = 'ASSET' AND NOT a.is_group AND a.is_active ORDER BY a.code OFFSET 3 LIMIT 1),
  rev_ids = (SELECT array_agg(x.id ORDER BY x.code) FROM (SELECT a.id, a.code FROM accounting_chart_of_accounts a JOIN accounting_account_types t ON t.id = a.account_type_id WHERE a.company_id = co.company_id AND t.code = 'INCOME' AND NOT a.is_group AND a.is_active ORDER BY a.code LIMIT 4) x)
SQL);
        if (DB::table('ls_co')->whereNull('cash_id')->orWhereNull('rev_ids')->exists()) {
            throw new RuntimeException('Chart of accounts did not provide asset/income posting accounts.');
        }
    }

    // ------------------------------------------------------------------------------------------------------------ patients

    private function patients(): void
    {
        $total = $this->n(200_000);
        $companies = DB::table('ls_co')->orderBy('k')->get();
        $male = ['Muhammad', 'Ahmed', 'Ali', 'Hassan', 'Hussain', 'Usman', 'Bilal', 'Imran', 'Kamran', 'Faisal', 'Zubair', 'Tariq', 'Naveed', 'Adeel', 'Shahid', 'Asif', 'Waseem', 'Saad', 'Hamza', 'Omar'];
        $female = ['Fatima', 'Ayesha', 'Zainab', 'Sana', 'Maryam', 'Khadija', 'Hina', 'Nida', 'Sadia', 'Rabia', 'Amna', 'Bushra', 'Saima', 'Farah', 'Iqra', 'Mehwish', 'Noor', 'Samina', 'Rukhsana', 'Uzma'];
        $last = ['Khan', 'Malik', 'Sheikh', 'Butt', 'Raza', 'Qureshi', 'Siddiqui', 'Ansari', 'Chaudhry', 'Mirza', 'Baig', 'Hashmi', 'Rana', 'Gill', 'Abbasi', 'Jatt', 'Awan', 'Bhatti', 'Javed', 'Iqbal'];
        $cities = ['Lahore', 'Karachi', 'Islamabad', 'Rawalpindi', 'Faisalabad', 'Multan', 'Peshawar', 'Muzaffarabad'];
        $start = $this->now->subDays($this->span + 60);
        $span = ($this->span + 60) * 86400;
        $weightSum = $companies->sum('w');
        $seq = 0;
        $written = 0;

        foreach ($companies as $c) {
            $count = (int) round($total * $c->w / $weightSum);
            $branches = DB::table('ls_br')->where('company_id', $c->company_id)->orderBy('cum')->pluck('branch_id')->all();
            $rows = [];
            for ($i = 1; $i <= $count; $i++) {
                $seq++;
                $isFemale = mt_rand(0, 99) < 52;
                $first = $isFemale ? $female[mt_rand(0, 19)] : $male[mt_rand(0, 19)];
                $name = $first.' '.$last[mt_rand(0, 19)].(mt_rand(0, 4) === 0 ? ' '.$last[mt_rand(0, 19)] : '');
                $phone = '03'.mt_rand(0, 4).mt_rand(0, 9).str_pad((string) mt_rand(0, 9999999), 7, '0', STR_PAD_LEFT);
                $cnic = (string) mt_rand(1, 7).str_pad((string) mt_rand(0, 9999), 4, '0', STR_PAD_LEFT).str_pad((string) mt_rand(0, 9999999), 7, '0', STR_PAD_LEFT).mt_rand(1, 2);
                $created = $start->addSeconds((int) ($span * $seq / $total));
                $rows[] = [
                    'id' => Str::uuid7($created)->toString(), 'company_id' => $c->company_id, 'registered_branch_id' => $branches[array_rand($branches)],
                    'mrn' => 'MRN-'.str_pad((string) $i, 7, '0', STR_PAD_LEFT), 'name' => $name, 'sex' => $isFemale ? 'female' : 'male',
                    'dob' => $this->now->subDays(mt_rand(30, 29000))->toDateString(), 'cnic' => Crypt::encryptString($cnic), 'phone' => Crypt::encryptString($phone),
                    'city' => $cities[mt_rand(0, 7)], 'created_at' => $created, 'updated_at' => $created,
                    'cnic_bidx' => BlindIndex::hash($c->company_id, 'cnic', $cnic), 'phone_bidx' => BlindIndex::hash($c->company_id, 'phone', $phone),
                ];
                if (count($rows) >= 1500) {
                    DB::table('patients')->insert($rows);
                    $written += count($rows);
                    $rows = [];
                }
            }
            if ($rows !== []) {
                DB::table('patients')->insert($rows);
                $written += count($rows);
            }
            DB::table('ls_co')->where('company_id', $c->company_id)->update(['pat_cnt' => $count]);
        }

        $this->sql('CREATE UNLOGGED TABLE ls_pat AS SELECT company_id, row_number() OVER (PARTITION BY company_id ORDER BY id) AS rn, id FROM patients WHERE company_id IN (SELECT company_id FROM ls_co)');
        $this->sql('CREATE UNIQUE INDEX ON ls_pat (company_id, rn)');
    }

    // ------------------------------------------------------------------------------------------------------------ orders & friends

    private function orders(): void
    {
        $this->sql('DROP TABLE IF EXISTS ls_orders CASCADE');
        $this->sql(<<<'SQL'
CREATE UNLOGGED TABLE ls_orders AS
SELECT x.*,
       row_number() OVER (PARTITION BY x.branch_id, extract(year FROM x.ordered_at) ORDER BY x.n) AS seq_y,
       pg_temp.ls_uuid7(x.ordered_at) AS id,
       pg_temp.ls_uuid7(x.ordered_at + interval '1 minute') AS invoice_id,
       pg_temp.ls_uuid7(x.ordered_at + interval '2 minute') AS sample_id,
       CASE WHEN x.status = 'completed' THEN pg_temp.ls_uuid7(x.ordered_at + interval '5 hour') END AS report_id,
       pg_temp.ls_uuid7(x.ordered_at + interval '3 minute') AS journal_id
FROM (
  SELECT g.n, g.ts AS ordered_at, b.company_id, b.branch_id, b.code AS branch_code, p.id AS patient_id,
         b.user_ids[1 + floor(random() * 6)::int] AS user_id,
         CASE
           WHEN g.age < 0.25 THEN CASE WHEN g.rs < 0.5 THEN 'registered' ELSE 'sample_collected' END
           WHEN g.age < 1.5 THEN CASE WHEN g.rs < 0.05 THEN 'registered' WHEN g.rs < 0.30 THEN 'sample_collected' WHEN g.rs < 0.90 THEN 'in_progress' ELSE 'completed' END
           WHEN g.age < 3 THEN CASE WHEN g.rs < 0.20 THEN 'in_progress' ELSE 'completed' END
           ELSE CASE WHEN g.rs < 0.03 THEN 'cancelled' WHEN g.rs > 0.998 THEN 'in_progress' ELSE 'completed' END
         END AS status,
         CASE WHEN g.rsrc < 0.85 THEN 'walk_in' WHEN g.rsrc < 0.92 THEN 'home_collection' ELSE 'centre' END AS source,
         CASE WHEN g.rpr < 0.90 THEN 'routine' WHEN g.rpr < 0.98 THEN 'urgent' ELSE 'stat' END AS priority,
         CASE WHEN g.rref < 0.70 THEN co.ref_ids[1 + floor(cardinality(co.ref_ids) * power(g.rref2, 2))::int] END AS referrer_id,
         co.centre_ids[1 + floor(random() * cardinality(co.centre_ids))::int] AS centre_id,
         least(9, 1 + floor(-ln(1 - g.ri) * 3.6))::int AS n_items,
         floor(co.test_cnt * power(g.rt, 2.2))::int AS test_base, co.test_cnt
  FROM (
    SELECT n, :start::timestamptz + (:span::float8 * n / :total) * interval '1 second' AS ts,
           extract(epoch FROM (:now::timestamptz - (:start::timestamptz + (:span::float8 * n / :total) * interval '1 second'))) / 86400 AS age,
           random() AS rb, random() AS rp, random() AS rs, random() AS rsrc, random() AS rpr, random() AS rref, random() AS rref2, random() AS ri, random() AS rt
    FROM generate_series(1, :total) n
  ) g
  JOIN LATERAL (SELECT * FROM ls_br WHERE cum >= g.rb ORDER BY cum LIMIT 1) b ON true
  JOIN ls_co co ON co.company_id = b.company_id
  JOIN ls_pat p ON p.company_id = b.company_id AND p.rn = 1 + floor(co.pat_cnt * power(g.rp, 1.4))::int
) x
ORDER BY x.n
SQL, [':start' => $this->q($this->now->subDays($this->span)), ':now' => $this->q($this->now), ':span' => (string) ($this->span * 86400), ':total' => (string) $this->n(1_000_000)]);
        $this->sql('CREATE INDEX ON ls_orders (n)');

        $this->sql(<<<'SQL'
INSERT INTO orders (id, company_id, branch_id, order_no, patient_id, referrer_id, collection_centre_id, source, status, priority, ordered_at, created_by, cancelled_at, created_at, updated_at)
SELECT id, company_id, branch_id, 'ORD-' || to_char(ordered_at, 'YY') || '-' || lpad(seq_y::text, 6, '0'), patient_id, referrer_id,
       CASE WHEN source = 'centre' THEN centre_id END, source, status, priority, ordered_at, user_id,
       CASE WHEN status = 'cancelled' THEN ordered_at + interval '15 minute' END, ordered_at,
       CASE WHEN status = 'completed' THEN ordered_at + interval '5 hour' ELSE ordered_at END
FROM ls_orders ORDER BY n
SQL);
    }

    private function items(): void
    {
        $this->sql('DROP TABLE IF EXISTS ls_items CASCADE');
        $this->sql(<<<'SQL'
CREATE UNLOGGED TABLE ls_items AS
SELECT pg_temp.ls_uuid7(o.ordered_at + k * interval '1 millisecond') AS id, o.id AS order_id, o.n, k, o.company_id, o.branch_id, o.user_id, o.ordered_at, o.status AS order_status,
       t.test_id, t.price, t.dept_id, t.nparams,
       CASE o.status WHEN 'cancelled' THEN 'cancelled' WHEN 'completed' THEN 'approved' WHEN 'registered' THEN 'pending' WHEN 'sample_collected' THEN 'sample_collected'
            ELSE (ARRAY['in_progress','in_progress','resulted','resulted','resulted','verified','verified','verified','approved','approved'])[1 + floor(random() * 10)::int] END AS item_status,
       CASE WHEN random() < 0.08 THEN round(t.price * 0.1, 2) ELSE 0 END AS discount
FROM ls_orders o
CROSS JOIN LATERAL generate_series(1, o.n_items) k
JOIN ls_test t ON t.company_id = o.company_id AND t.rn = 1 + ((o.test_base + k * 7) % o.test_cnt)
ORDER BY o.n, k
SQL);
        $this->sql('CREATE INDEX ON ls_items (order_id)');
        $this->sql(<<<'SQL'
INSERT INTO order_items (id, company_id, order_id, item_type, test_id, list_price, discount_amount, status, tat_due_at, created_at, updated_at)
SELECT id, company_id, order_id, 'test', test_id, price, discount, item_status, ordered_at + interval '1 day', ordered_at,
       CASE WHEN item_status IN ('approved','verified','resulted') THEN ordered_at + interval '5 hour' ELSE ordered_at END
FROM ls_items ORDER BY n, k
SQL);
    }

    private function results(): void
    {
        $this->sql(<<<'SQL'
INSERT INTO results (id, company_id, order_item_id, parameter_id, unit_snapshot, value_numeric, flag, ref_low, ref_high, status, source,
                     entered_by, entered_at, verified_by, verified_at, approved_by, approved_at, critical_notified_at, created_at, updated_at)
SELECT pg_temp.ls_uuid7(r.ordered_at + (r.k * 100 + r.pk) * interval '1 millisecond'), r.company_id, r.id, r.parameter_id, r.unit,
       r.val,
       CASE WHEN r.crit THEN 'critical_high' WHEN r.val < r.lo THEN 'low' WHEN r.val > r.hi THEN 'high' ELSE 'normal' END,
       r.lo, r.hi,
       CASE r.item_status WHEN 'resulted' THEN 'entered' ELSE r.item_status END, 'manual',
       r.user_id, r.ordered_at + interval '3 hour',
       CASE WHEN r.item_status IN ('verified','approved') THEN r.user_id END, CASE WHEN r.item_status IN ('verified','approved') THEN r.ordered_at + interval '4 hour' END,
       CASE WHEN r.item_status = 'approved' THEN r.user_id END, CASE WHEN r.item_status = 'approved' THEN r.ordered_at + interval '5 hour' END,
       CASE WHEN r.crit AND r.item_status = 'approved' THEN r.ordered_at + interval '270 minute' END,
       r.ordered_at + interval '3 hour', r.ordered_at + interval '5 hour'
FROM (
  SELECT i.*, pk, p.parameter_id, p.unit, p.lo, p.hi, c.crit,
         CASE WHEN c.crit THEN round((p.hi * 2.5)::numeric, 1) ELSE round((p.lo + (p.hi - p.lo) * (random() * 1.5 - 0.25))::numeric, 1) END AS val
  FROM ls_items i
  CROSS JOIN LATERAL generate_series(1, i.nparams) pk
  JOIN ls_param p ON p.test_id = i.test_id AND p.k = pk
  CROSS JOIN LATERAL (SELECT random() < 0.004 AS crit) c
  WHERE i.item_status IN ('resulted', 'verified', 'approved')
) r
ORDER BY r.n, r.k, r.pk
SQL);
    }

    private function samples(): void
    {
        $this->sql(<<<'SQL'
INSERT INTO samples (id, company_id, order_id, branch_id, sample_type_id, barcode, status, collected_at, collected_by, received_at, received_by, created_at, updated_at)
SELECT o.sample_id, o.company_id, o.id, o.branch_id, co.sample_type_id, 'S' || o.branch_code || to_char(o.ordered_at, 'YY') || lpad(o.seq_y::text, 7, '0'),
       CASE o.status WHEN 'registered' THEN 'pending' WHEN 'sample_collected' THEN 'collected' ELSE 'received' END,
       CASE WHEN o.status <> 'registered' THEN o.ordered_at + interval '10 minute' END, CASE WHEN o.status <> 'registered' THEN o.user_id END,
       CASE WHEN o.status NOT IN ('registered', 'sample_collected') THEN o.ordered_at + interval '30 minute' END, CASE WHEN o.status NOT IN ('registered', 'sample_collected') THEN o.user_id END,
       o.ordered_at, o.ordered_at
FROM ls_orders o JOIN ls_co co ON co.company_id = o.company_id WHERE o.status <> 'cancelled' ORDER BY o.n
SQL);
    }

    private function invoices(): void
    {
        $this->sql('DROP TABLE IF EXISTS ls_inv CASCADE');
        $this->sql(<<<'SQL'
CREATE UNLOGGED TABLE ls_inv AS
SELECT o.n, o.id AS order_id, o.invoice_id, o.journal_id, o.company_id, o.branch_id, o.branch_code, o.patient_id, o.user_id, o.ordered_at, o.seq_y, o.status AS order_status,
       s.subtotal, s.discount, s.subtotal - s.discount AS total,
       CASE WHEN o.status = 'cancelled' THEN 'void' ELSE (ARRAY['paid','paid','paid','paid','paid','paid','paid','paid','paid','partially_paid','issued','issued'])[1 + floor(random() * 12)::int] END AS inv_status
FROM ls_orders o
JOIN (SELECT order_id, sum(price) AS subtotal, sum(discount) AS discount FROM ls_items GROUP BY order_id) s ON s.order_id = o.id
SQL);
        $this->sql('ALTER TABLE ls_inv ADD COLUMN paid numeric(14,2)');
        $this->sql("UPDATE ls_inv SET paid = CASE inv_status WHEN 'paid' THEN total WHEN 'partially_paid' THEN round(total * 0.5, 0) ELSE 0 END");
        $this->sql('CREATE INDEX ON ls_inv (n)');
        $this->sql(<<<'SQL'
INSERT INTO invoices (id, company_id, branch_id, invoice_no, order_id, patient_id, status, issued_at, due_date, subtotal, discount_total, tax_total, amount_paid,
                      voided_at, void_reason, created_by, created_at, updated_at)
SELECT invoice_id, company_id, branch_id, 'INV-' || to_char(ordered_at, 'YY') || '-' || lpad(seq_y::text, 6, '0'), order_id, patient_id, inv_status, ordered_at,
       CASE WHEN inv_status IN ('issued','partially_paid') THEN (ordered_at + interval '15 day')::date END,
       subtotal, discount, 0, paid,
       CASE WHEN inv_status = 'void' THEN ordered_at + interval '15 minute' END, CASE WHEN inv_status = 'void' THEN 'Order cancelled' END,
       user_id, ordered_at, ordered_at
FROM ls_inv ORDER BY n
SQL);
        $this->sql(<<<'SQL'
INSERT INTO invoice_items (id, company_id, invoice_id, description, quantity, unit_price, discount_amount, tax_rate, tax_amount)
SELECT pg_temp.ls_uuid7(ordered_at + interval '1 minute'), company_id, invoice_id, 'Laboratory investigations', 1, subtotal, discount, 0, 0 FROM ls_inv ORDER BY n
SQL);
    }

    private function payments(): void
    {
        $this->sql('DROP TABLE IF EXISTS ls_pay CASCADE');
        // one payment per invoice that has money in it; 7% of the fully paid ones were settled in two instalments (deposit now, balance a day later)
        $this->sql(<<<'SQL'
CREATE UNLOGGED TABLE ls_pay AS
SELECT i.*, part.part_no, part.amount, part.paid_at,
       row_number() OVER (PARTITION BY i.branch_id, extract(year FROM i.ordered_at) ORDER BY i.n, part.part_no) AS rseq
FROM (SELECT *, random() < 0.07 AS split, random() AS rm FROM ls_inv WHERE paid > 0) i
CROSS JOIN LATERAL (
   SELECT 1 AS part_no, CASE WHEN i.split AND i.inv_status = 'paid' THEN round(i.paid * 0.4, 0) ELSE i.paid END AS amount, i.ordered_at + interval '2 minute' AS paid_at
   UNION ALL
   SELECT 2, i.paid - round(i.paid * 0.4, 0), least(i.ordered_at + interval '1 day', :now::timestamptz) WHERE i.split AND i.inv_status = 'paid'
) part
WHERE part.amount > 0
SQL, [':now' => $this->q($this->now)]);
        $this->sql(<<<'SQL'
INSERT INTO payments (id, company_id, branch_id, receipt_no, invoice_id, patient_id, shift_id, method, amount, received_at, received_by, created_at, updated_at)
SELECT pg_temp.ls_uuid7(p.paid_at + p.part_no * interval '1 millisecond'), p.company_id, p.branch_id, 'RCT-' || to_char(p.ordered_at, 'YY') || '-' || lpad(p.rseq::text, 6, '0'), p.invoice_id, p.patient_id,
       CASE WHEN m.method = 'cash' THEN b.shift_id END, m.method, p.amount, p.paid_at, p.user_id, p.paid_at, p.paid_at
FROM ls_pay p
JOIN ls_br b ON b.branch_id = p.branch_id
CROSS JOIN LATERAL (SELECT CASE WHEN p.rm < 0.55 THEN 'cash' WHEN p.rm < 0.75 THEN 'card' WHEN p.rm < 0.85 THEN 'online' WHEN p.rm < 0.93 THEN 'bank_transfer' ELSE 'wallet' END AS method) m
ORDER BY p.n, p.part_no
SQL);
    }

    private function reports(): void
    {
        $this->sql(<<<'SQL'
INSERT INTO reports (id, company_id, order_id, version, status, language, pdf_disk, pdf_path, pdf_sha256, signed_by, signed_at, generated_by, generated_at, report_no, page_count, released_at, released_by, group_key, created_at, updated_at)
SELECT o.report_id, o.company_id, o.id, 1, 'final', 'en', 'local', 'reports/' || o.company_id || '/' || o.report_id || '.pdf', encode(sha256(convert_to(o.report_id::text, 'UTF8')), 'hex'),
       o.user_id, o.ordered_at + interval '5 hour', o.user_id, o.ordered_at + interval '5 hour', 'RPT-' || to_char(o.ordered_at, 'YY') || '-' || lpad(o.n::text, 8, '0'), 2,
       o.ordered_at + interval '5 hour', o.user_id, 'all', o.ordered_at + interval '5 hour', o.ordered_at + interval '5 hour'
FROM ls_orders o WHERE o.report_id IS NOT NULL ORDER BY o.n
SQL);
        $this->sql(<<<'SQL'
INSERT INTO report_items (company_id, report_id, order_item_id, created_at)
SELECT i.company_id, o.report_id, i.id, i.ordered_at + interval '5 hour' FROM ls_items i JOIN ls_orders o ON o.id = i.order_id WHERE o.report_id IS NOT NULL AND i.item_status <> 'cancelled' ORDER BY i.n, i.k
SQL);
    }

    private function journal(): void
    {
        DB::transaction(function () {
            // the posting guards are what production relies on; for bulk seeding they are switched off inside this ONE transaction (rolled back on failure)
            foreach (['accounting_journal_entries', 'accounting_journal_entry_lines'] as $t) {
                DB::unprepared("ALTER TABLE {$t} DISABLE TRIGGER USER");
            }
            $sv = DB::table('accounting_voucher_types')->where('code', 'SV')->value('id');
            $this->sql(<<<'SQL'
INSERT INTO accounting_journal_entries (id, company_id, branch_id, voucher_type_id, voucher_number, entry_date, accounting_period_id, status, entry_kind, description,
                                        source_type, source_id, source_event, created_by, posted_by, posted_at, chain_seq, previous_hash, entry_hash, created_at, updated_at)
SELECT i.journal_id, i.company_id, i.branch_id, ':sv', 'SV-' || to_char(i.ordered_at, 'YY') || '-' || lpad(i.seq_y::text, 6, '0'), (i.ordered_at AT TIME ZONE 'Asia/Karachi')::date, per.id,
       'posted', 'auto', 'Sales invoice ' || i.n, 'invoice', i.invoice_id, 'issued', i.user_id, i.user_id, i.ordered_at + interval '3 minute',
       row_number() OVER (PARTITION BY i.company_id ORDER BY i.n), repeat('0', 64), encode(sha256(convert_to(i.journal_id::text, 'UTF8')), 'hex'), i.ordered_at, i.ordered_at
FROM ls_inv i
JOIN accounting_periods per ON per.company_id = i.company_id AND (i.ordered_at AT TIME ZONE 'Asia/Karachi')::date BETWEEN per.starts_on AND per.ends_on
WHERE i.inv_status <> 'void' AND i.total > 0
SQL, [':sv' => $sv]);
            $this->sql(<<<'SQL'
INSERT INTO accounting_journal_entry_lines (id, company_id, journal_entry_id, line_no, account_id, branch_id, department_id, debit, credit, description, entry_date, is_posted)
SELECT pg_temp.ls_uuid7(e.created_at + l.line_no * interval '1 millisecond'), e.company_id, e.id, l.line_no,
       CASE WHEN l.line_no = 1 THEN CASE WHEN i.inv_status = 'issued' THEN co.ar_id ELSE co.cash_id END ELSE co.rev_ids[1 + (i.n % cardinality(co.rev_ids))::int] END,
       e.branch_id, CASE WHEN l.line_no = 2 THEN co.dept_ids[1 + (i.n % 10)::int] END,
       CASE WHEN l.line_no = 1 THEN i.total ELSE 0 END, CASE WHEN l.line_no = 2 THEN i.total ELSE 0 END, 'Sales invoice ' || i.n, e.entry_date, true
FROM accounting_journal_entries e
JOIN ls_inv i ON i.journal_id = e.id
JOIN ls_co co ON co.company_id = e.company_id
CROSS JOIN (VALUES (1), (2)) l(line_no)
WHERE e.company_id IN (SELECT company_id FROM ls_co) AND e.source_type = 'invoice'
SQL);
            foreach (['accounting_journal_entries', 'accounting_journal_entry_lines'] as $t) {
                DB::unprepared("ALTER TABLE {$t} ENABLE TRIGGER USER");
            }
        });
    }

    private function audit(): void
    {
        $type = 'App\\Models\\Order\\Order';
        // created event for every order
        $this->sql(<<<'SQL'
INSERT INTO audit_logs (id, created_at, company_id, branch_id, user_id, event, auditable_type, auditable_id, new_values, ip_address, request_id)
SELECT pg_temp.ls_uuid7(o.ordered_at), o.ordered_at, o.company_id, o.branch_id, o.user_id, 'created', :type, o.id,
       jsonb_build_object('order_no', 'ORD-' || o.seq_y, 'status', 'registered', 'priority', o.priority), ('10.0.' || (o.n % 250) || '.' || (o.n % 200 + 1))::inet, left(md5(o.n::text), 16)
FROM ls_orders o ORDER BY o.n
SQL, [':type' => DB::getPdo()->quote($type)]);
        // status change for finished orders
        $this->sql(<<<'SQL'
INSERT INTO audit_logs (id, created_at, company_id, branch_id, user_id, event, auditable_type, auditable_id, old_values, new_values, ip_address, request_id)
SELECT pg_temp.ls_uuid7(o.ordered_at + interval '5 hour'), o.ordered_at + interval '5 hour', o.company_id, o.branch_id, o.user_id, 'updated', :type, o.id,
       '{"status":"in_progress"}'::jsonb, '{"status":"completed"}'::jsonb, ('10.0.' || (o.n % 250) || '.' || (o.n % 200 + 1))::inet, left(md5((o.n + 1)::text), 16)
FROM ls_orders o WHERE o.status = 'completed' AND random() < :ratio ORDER BY o.n
SQL, [':type' => DB::getPdo()->quote($type), ':ratio' => '0.8']);
        // everything else: logins and record views (rest of the 2M)
        $rest = max(0, $this->n(2_000_000) - (int) DB::table('audit_logs')->count());
        if ($rest > 0) {
            $this->sql(<<<'SQL'
INSERT INTO audit_logs (id, created_at, company_id, branch_id, user_id, event, auditable_type, auditable_id, old_values, new_values, ip_address, request_id)
SELECT pg_temp.ls_uuid7(g.ts), g.ts, b.company_id, b.branch_id, b.user_ids[1 + (g.n % 6)], (ARRAY['login','viewed','viewed','viewed','exported'])[1 + (g.n % 5)], 'App\Models\User', b.user_ids[1 + (g.n % 6)],
       NULL, '{"via":"web"}'::jsonb, ('10.1.' || (g.n % 250) || '.' || (g.n % 200 + 1))::inet, left(md5((g.n + 7)::text), 16)
FROM (SELECT n, :start::timestamptz + (:span::float8 * n / :rest) * interval '1 second' AS ts, random() AS rb FROM generate_series(1, :rest) n) g
JOIN LATERAL (SELECT * FROM ls_br WHERE cum >= g.rb ORDER BY cum LIMIT 1) b ON true
ORDER BY g.n
SQL, [':start' => $this->q($this->now->subDays($this->span)), ':span' => (string) ($this->span * 86400), ':rest' => (string) $rest]);
        }
    }

    private function notifications(): void
    {
        $this->sql(<<<'SQL'
INSERT INTO notifications (id, company_id, branch_id, type, notifiable_type, notifiable_id, data, read_at, created_at, updated_at)
SELECT pg_temp.ls_uuid7(g.ts), b.company_id, b.branch_id,
       (ARRAY['App\Notifications\ResultReadyToVerify','App\Notifications\ResultReadyToApprove','App\Notifications\CriticalResultNeedsCall','App\Notifications\StockAlert','App\Notifications\InvoiceDue'])[1 + (g.n % 5)],
       'App\Models\User', b.user_ids[1 + (g.n % 6)], jsonb_build_object('message', 'Load-test notification ' || g.n, 'order_no', 'ORD-' || (g.n % 99999)),
       CASE WHEN g.ts < :now::timestamptz - interval '2 day' OR random() < 0.5 THEN g.ts + interval '1 hour' END, g.ts, g.ts
FROM (SELECT n, :start::timestamptz + (:span::float8 * n / :total) * interval '1 second' AS ts, random() AS rb FROM generate_series(1, :total) n) g
JOIN LATERAL (SELECT * FROM ls_br WHERE cum >= g.rb ORDER BY cum LIMIT 1) b ON true
ORDER BY g.n
SQL, [':start' => $this->q($this->now->subDays(90)), ':now' => $this->q($this->now), ':span' => (string) (90 * 86400), ':total' => (string) $this->n(500_000)]);
    }

    private function appointments(): void
    {
        $this->sql(<<<'SQL'
INSERT INTO appointments (id, company_id, branch_id, appointment_no, patient_id, type, source, status, appointment_date, slot_start, slot_end, starts_at, cancelled_at, created_at, updated_at)
SELECT pg_temp.ls_uuid7(a.created), a.company_id, a.branch_id, 'APT-' || to_char(a.created, 'YY') || '-' || lpad(row_number() OVER (PARTITION BY a.branch_id, extract(year FROM a.created) ORDER BY a.n)::text, 6, '0'),
       a.patient_id, 'lab_visit', (ARRAY['phone','walk_in','whatsapp','web_link'])[1 + a.n % 4], a.status, a.d, a.slot, a.slot + interval '15 minute',
       (a.d + a.slot) AT TIME ZONE 'Asia/Karachi', CASE WHEN a.status = 'cancelled' THEN a.created END, a.created, a.created
FROM (
  SELECT g.n, b.company_id, b.branch_id, p.id AS patient_id, g.d, time '08:00' + (g.n % 44) * interval '15 minute' AS slot, g.d::timestamp - interval '3 day' AS created,
         CASE WHEN g.d < :today::date THEN (ARRAY['completed','completed','completed','completed','completed','no_show','cancelled'])[1 + g.n % 7]
              ELSE (ARRAY['confirmed','confirmed','requested','reminded','cancelled'])[1 + g.n % 5] END AS status
  FROM (SELECT n, (:today::date - 60 + floor(random() * 91)::int) AS d, random() AS rb, random() AS rp FROM generate_series(1, :total) n) g
  JOIN LATERAL (SELECT * FROM ls_br WHERE cum >= g.rb ORDER BY cum LIMIT 1) b ON true
  JOIN ls_co co ON co.company_id = b.company_id
  JOIN ls_pat p ON p.company_id = b.company_id AND p.rn = 1 + floor(co.pat_cnt * g.rp)::int
) a
ORDER BY a.n
ON CONFLICT DO NOTHING
SQL, [':today' => $this->q($this->now->startOfDay()), ':total' => (string) $this->n(300_000)]);
    }

    private function stock(): void
    {
        $this->sql('DROP TABLE IF EXISTS ls_batch CASCADE');
        $this->sql('CREATE UNLOGGED TABLE ls_batch AS SELECT row_number() OVER (ORDER BY id) AS rn, id, company_id FROM stock_batches WHERE company_id IN (SELECT company_id FROM ls_co)');
        $this->sql('CREATE UNIQUE INDEX ON ls_batch (rn)');
        $this->sql(<<<'SQL'
INSERT INTO stock_movements (id, moved_at, company_id, batch_id, movement_type, quantity, unit_cost, reference_type)
SELECT pg_temp.ls_uuid7(g.ts), g.ts, b.company_id, b.id, CASE WHEN g.n % 20 = 0 THEN 'receipt' ELSE 'consumption' END, CASE WHEN g.n % 20 = 0 THEN 50 ELSE -(1 + g.n % 5) END, 40, 'order'
FROM (SELECT n, :start::timestamptz + (:span::float8 * n / :total) * interval '1 second' AS ts, 1 + floor(random() * (SELECT count(*) FROM ls_batch))::int AS rn FROM generate_series(1, :total) n) g
JOIN ls_batch b ON b.rn = g.rn ORDER BY g.n
SQL, [':start' => $this->q($this->now->subDays($this->span)), ':span' => (string) ($this->span * 86400), ':total' => (string) $this->n(1_000_000)]);
    }

    private function sequences(): void
    {
        $rows = <<<'SQL'
INSERT INTO number_sequences (id, company_id, branch_id, type, year, prefix, padding, next_value)
SELECT pg_temp.ls_uuid7(now()), company_id, branch_id, :type, yr, :prefix, :pad, mx + 1 FROM (:src) s
ON CONFLICT DO NOTHING
SQL;
        $perBranchYear = fn (string $src, string $type, string $prefix, int $pad) => $this->sql($rows, [':type' => "'{$type}'", ':prefix' => $prefix, ':pad' => (string) $pad, ':src' => $src]);
        $perBranchYear('SELECT company_id, branch_id, extract(year FROM ordered_at)::smallint AS yr, max(seq_y) AS mx FROM ls_orders GROUP BY 1,2,3', 'order', "'ORD-' || lpad((yr % 100)::text, 2, '0') || '-'", 6);
        $perBranchYear("SELECT company_id, branch_id, extract(year FROM ordered_at)::smallint AS yr, max(seq_y) AS mx FROM ls_orders WHERE status <> 'cancelled' GROUP BY 1,2,3", 'sample', "'S' || (SELECT code FROM branches b WHERE b.id = s.branch_id) || lpad((yr % 100)::text, 2, '0')", 7);
        $perBranchYear('SELECT company_id, branch_id, extract(year FROM ordered_at)::smallint AS yr, max(seq_y) AS mx FROM ls_orders GROUP BY 1,2,3', 'invoice', "'INV-' || lpad((yr % 100)::text, 2, '0') || '-'", 6);
        $perBranchYear('SELECT company_id, branch_id, extract(year FROM ordered_at)::smallint AS yr, max(rseq) AS mx FROM ls_pay GROUP BY 1,2,3', 'receipt', "'RCT-' || lpad((yr % 100)::text, 2, '0') || '-'", 6);
        $this->sql(<<<'SQL'
INSERT INTO number_sequences (id, company_id, branch_id, type, year, prefix, padding, next_value)
SELECT pg_temp.ls_uuid7(now()), company_id, NULL, 'patient_mrn', 0, 'MRN-', 7, count(*) + 1 FROM patients WHERE company_id IN (SELECT company_id FROM ls_co) GROUP BY company_id ON CONFLICT DO NOTHING
SQL);
    }

    private function dropStaging(): void
    {
        if ($this->keep) {
            return;
        }
        foreach (['ls_co', 'ls_br', 'ls_test', 'ls_param', 'ls_pat', 'ls_orders', 'ls_items', 'ls_inv', 'ls_pay', 'ls_batch'] as $t) {
            DB::unprepared("DROP TABLE IF EXISTS {$t} CASCADE");
        }
    }

    private function vacuum(): void
    {
        // index-only scans need a visibility map and the planner needs statistics: this is part of "loaded", not an optional extra
        foreach (['companies', 'branches', 'users', 'patients', 'orders', 'order_items', 'results', 'samples', 'invoices', 'invoice_items', 'payments', 'reports', 'report_items',
            'accounting_journal_entries', 'accounting_journal_entry_lines', 'audit_logs', 'notifications', 'appointments', 'stock_batches', 'stock_movements', 'daily_branch_stats', 'daily_department_stats', 'number_sequences', 'tests', 'test_parameters'] as $table) {
            DB::unprepared("VACUUM (ANALYZE) {$table}");
        }
    }

    private function q(CarbonImmutable $t): string
    {
        return DB::getPdo()->quote($t->utc()->format('Y-m-d H:i:s.u').'+00');
    }
}
