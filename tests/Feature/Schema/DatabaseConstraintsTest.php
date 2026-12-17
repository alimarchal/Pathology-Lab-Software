<?php

namespace Tests\Feature\Schema;

use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Catalog\Test as CatalogTest;
use App\Models\Party\Patient;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Raw-SQL tests: the database itself (not Eloquent guards) must refuse invalid data.
 * Every statement is wrapped in a savepoint so the PostgreSQL transaction survives the expected error.
 */
class DatabaseConstraintsTest extends TestCase
{
    use RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->createLab('Schema Lab');
    }

    /** Assert the statement is rejected by PostgreSQL, optionally naming the violated constraint/index. */
    private function assertRejected(Closure $statement, ?string $constraint = null): void
    {
        try {
            DB::transaction($statement);
        } catch (QueryException $e) {
            if ($constraint !== null) {
                $this->assertStringContainsString($constraint, $e->getMessage());
            }
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected PostgreSQL to reject the statement'.($constraint ? " via [{$constraint}]" : '').', but it was accepted.');
    }

    private function parameter(?int $companyId = null): int
    {
        $companyId ??= $this->lab['company']->id;

        return app(CurrentTenant::class)->withoutTenancy(function () use ($companyId) {
            $test = CatalogTest::factory()->create(['company_id' => $companyId]);

            return DB::table('test_parameters')->insertGetId([
                'company_id' => $companyId, 'test_id' => $test->id, 'code' => 'P'.$test->id, 'name' => 'Param', 'result_type' => 'numeric',
            ]);
        });
    }

    private function range(int $parameterId, array $override = []): array
    {
        return $override + [
            'company_id' => $this->lab['company']->id, 'parameter_id' => $parameterId, 'sex' => 'any',
            'age_min_days' => 0, 'age_max_days' => 365, 'low' => 1, 'high' => 5,
            'effective_from' => '2020-01-01', 'effective_to' => null,
        ];
    }

    public function test_overlapping_reference_ranges_are_rejected(): void
    {
        $p = $this->parameter();
        DB::table('reference_ranges')->insert($this->range($p));

        // overlapping age window, same sex, overlapping dates
        $this->assertRejected(fn () => DB::table('reference_ranges')->insert($this->range($p, ['age_min_days' => 100, 'age_max_days' => 500])), 'reference_ranges_no_overlap');
        // open-ended range overlaps too
        $this->assertRejected(fn () => DB::table('reference_ranges')->insert($this->range($p, ['age_min_days' => 300, 'age_max_days' => null])), 'reference_ranges_no_overlap');
    }

    public function test_adjacent_or_different_sex_or_soft_deleted_ranges_are_allowed(): void
    {
        $p = $this->parameter();
        DB::table('reference_ranges')->insert($this->range($p));

        DB::table('reference_ranges')->insert($this->range($p, ['age_min_days' => 365, 'age_max_days' => null])); // [0,365) then [365,inf)
        DB::table('reference_ranges')->insert($this->range($p, ['sex' => 'male']));                                  // other sex
        DB::table('reference_ranges')->insert($this->range($p, ['effective_from' => '2010-01-01', 'effective_to' => '2020-01-01'])); // earlier dates
        DB::table('reference_ranges')->insert($this->range($p, ['deleted_at' => now()]));                              // soft-deleted ignored

        $this->assertSame(5, DB::table('reference_ranges')->where('parameter_id', $p)->count());
    }

    public function test_reference_range_check_constraints(): void
    {
        $p = $this->parameter();

        $this->assertRejected(fn () => DB::table('reference_ranges')->insert($this->range($p, ['low' => 9, 'high' => 1])), 'check constraint');
        $this->assertRejected(fn () => DB::table('reference_ranges')->insert($this->range($p, ['age_min_days' => 10, 'age_max_days' => 10])), 'check constraint');
        $this->assertRejected(fn () => DB::table('reference_ranges')->insert($this->range($p, ['low' => null, 'high' => null])), 'check constraint');
    }

    private function item(?int $companyId = null): int
    {
        return DB::table('items')->insertGetId(['company_id' => $companyId ?? $this->lab['company']->id, 'sku' => 'SKU'.uniqid(), 'name' => 'Reagent']);
    }

    private function batch(int $item, array $override = []): array
    {
        return $override + [
            'company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'item_id' => $item,
            'batch_no' => 'B1', 'quantity_received' => 10, 'quantity_on_hand' => 10,
        ];
    }

    public function test_negative_stock_is_rejected(): void
    {
        $item = $this->item();
        $this->assertRejected(fn () => DB::table('stock_batches')->insert($this->batch($item, ['quantity_on_hand' => -1])), 'quantity_on_hand');

        $id = DB::table('stock_batches')->insertGetId($this->batch($item));
        // issuing more than what is on hand must fail at the database
        $this->assertRejected(fn () => DB::table('stock_batches')->where('id', $id)->update(['quantity_on_hand' => DB::raw('quantity_on_hand - 11')]), 'quantity_on_hand');
        $this->assertSame('10.000', DB::table('stock_batches')->where('id', $id)->value('quantity_on_hand'));
    }

    private function shift(User $user): int
    {
        return DB::table('cashier_shifts')->insertGetId([
            'company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'user_id' => $user->id,
        ]);
    }

    private function payment(array $override = []): array
    {
        static $n = 0;
        $n++;

        return $override + [
            'company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'receipt_no' => 'RCT-SCHEMA-'.$n,
            'patient_id' => $this->patient()->id, 'method' => 'card', 'amount' => 100, 'received_by' => $this->lab['owner']->id,
        ];
    }

    private function patient(array $override = []): Patient
    {
        return app(CurrentTenant::class)->withoutTenancy(fn () => Patient::factory()->forBranch($this->lab['branch'])->create($override));
    }

    public function test_cash_payment_without_open_shift_is_rejected_but_card_is_fine(): void
    {
        $this->assertRejected(fn () => DB::table('payments')->insert($this->payment(['method' => 'cash', 'shift_id' => null])), 'check constraint');

        DB::table('payments')->insert($this->payment(['method' => 'card']));
        DB::table('payments')->insert($this->payment(['method' => 'cash', 'shift_id' => $this->shift($this->lab['owner'])]));
        $this->assertSame(2, DB::table('payments')->where('company_id', $this->lab['company']->id)->count());
    }

    public function test_a_user_cannot_have_two_open_shifts(): void
    {
        $this->shift($this->lab['owner']);
        $this->assertRejected(fn () => $this->shift($this->lab['owner']), 'cashier_shifts_one_open_uq');
    }

    public function test_refund_approver_must_differ_from_creator(): void
    {
        $payment = DB::table('payments')->insertGetId($this->payment());
        $approver = $this->staff($this->lab, 'Owner');

        $refund = fn (int $createdBy, int $approvedBy, string $no) => [
            'company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'refund_no' => $no,
            'payment_id' => $payment, 'method' => 'card', 'amount' => 50, 'reason' => 'Duplicate charge',
            'created_by' => $createdBy, 'approved_by' => $approvedBy,
        ];

        $this->assertRejected(fn () => DB::table('refunds')->insert($refund($this->lab['owner']->id, $this->lab['owner']->id, 'RF-1')), 'check constraint');

        DB::table('refunds')->insert($refund($this->lab['owner']->id, $approver->id, 'RF-2'));
        $this->assertSame(1, DB::table('refunds')->where('payment_id', $payment)->count());
    }

    public function test_cash_refund_requires_a_shift_and_a_reason(): void
    {
        $payment = DB::table('payments')->insertGetId($this->payment());
        $approver = $this->staff($this->lab, 'Owner');
        $base = [
            'company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'payment_id' => $payment,
            'amount' => 10, 'created_by' => $this->lab['owner']->id, 'approved_by' => $approver->id,
        ];

        $this->assertRejected(fn () => DB::table('refunds')->insert($base + ['refund_no' => 'RF-C', 'method' => 'cash', 'reason' => 'x']), 'check constraint');
        $this->assertRejected(fn () => DB::table('refunds')->insert($base + ['refund_no' => 'RF-R', 'method' => 'card', 'reason' => '   ']), 'check constraint');
    }

    public function test_duplicate_mrn_per_company_is_rejected_but_allowed_across_companies(): void
    {
        $this->patient(['mrn' => 'MRN-0000001']);

        $this->assertRejected(fn () => $this->patient(['mrn' => 'MRN-0000001']), 'patients_mrn_uq');

        $other = $this->createLab('Other Lab');
        $same = app(CurrentTenant::class)->withoutTenancy(fn () => Patient::factory()->forBranch($other['branch'])->create(['mrn' => 'MRN-0000001']));
        $this->assertSame('MRN-0000001', $same->mrn);
    }

    public function test_cross_company_composite_foreign_keys_are_rejected(): void
    {
        $other = $this->createLab('Foreign Lab');
        $foreignPatient = app(CurrentTenant::class)->withoutTenancy(fn () => Patient::factory()->forBranch($other['branch'])->create());

        // payment of company A pointing at a patient of company B
        $this->assertRejected(fn () => DB::table('payments')->insert($this->payment(['patient_id' => $foreignPatient->id])), 'foreign key');

        // invoice of company A in a branch of company B
        $this->assertRejected(fn () => DB::table('invoices')->insert([
            'company_id' => $this->lab['company']->id, 'branch_id' => $other['branch']->id, 'ulid' => (string) Str::ulid(), 'invoice_no' => 'INV-X',
            'patient_id' => $this->patient()->id,
        ]), 'foreign key');

        // reference range of company A on a parameter of company B
        $foreignParam = $this->parameter($other['company']->id);
        $this->assertRejected(fn () => DB::table('reference_ranges')->insert($this->range($foreignParam)), 'foreign key');

        // stock batch of company A for an item of company B
        $this->assertRejected(fn () => DB::table('stock_batches')->insert($this->batch($this->item($other['company']->id))), 'foreign key');
    }

    public function test_invoice_money_invariants(): void
    {
        $patient = $this->patient();
        $invoice = fn (array $o) => $o + [
            'company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'ulid' => (string) Str::ulid(), 'invoice_no' => 'INV-'.uniqid(),
            'patient_id' => $patient->id, 'status' => 'issued', 'issued_at' => now(), 'subtotal' => 100,
        ];

        $this->assertRejected(fn () => DB::table('invoices')->insert($invoice(['discount_total' => 150])), 'check constraint');        // discount > subtotal
        $this->assertRejected(fn () => DB::table('invoices')->insert($invoice(['amount_paid' => 500])), 'check constraint');          // overpaid
        $this->assertRejected(fn () => DB::table('invoices')->insert($invoice(['status' => 'void'])), 'check constraint');            // void without voided_at
        DB::table('invoices')->insert($invoice(['amount_paid' => 100]));
        $this->assertSame(1, DB::table('invoices')->where('company_id', $this->lab['company']->id)->count());

        // factories and models stay compatible with the schema
        $this->assertInstanceOf(Invoice::class, app(CurrentTenant::class)->withoutTenancy(fn () => Invoice::factory()->issued(10)->forBranch($this->lab['branch'])->create()));
        $this->assertTrue(class_exists(Payment::class));
    }
}
