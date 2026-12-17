<?php

namespace Tests\Feature\Services;

use App\Models\Branch;
use App\Services\NumberSequenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class NumberSequenceServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_numbers_are_sequential_and_unique_per_branch_type_and_year(): void
    {
        $lab = $this->createLab();
        $north = $this->asSystem(fn () => Branch::factory()->create(['company_id' => $lab['company']->id, 'code' => 'NORTH']));
        $svc = app(NumberSequenceService::class);
        $at = Carbon::parse('2026-12-17');

        $orders = DB::transaction(fn () => collect(range(1, 5))->map(fn () => $svc->next('order', $lab['branch'], $at))->all());

        $this->assertSame(['ORD-26-000001', 'ORD-26-000002', 'ORD-26-000003', 'ORD-26-000004', 'ORD-26-000005'], $orders);
        $this->assertCount(5, array_unique($orders));

        DB::transaction(function () use ($svc, $lab, $north, $at) {
            $this->assertSame('ORD-26-000001', $svc->next('order', $north, $at));   // other branch restarts
            $this->assertSame('INV-26-000001', $svc->next('invoice', $lab['branch'], $at)); // other type
            $this->assertSame('ORD-27-000001', $svc->next('order', $lab['branch'], Carbon::parse('2027-01-02'))); // new year
            $this->assertSame('MRN-0000001', $svc->next('patient_mrn', null, $at, $lab['company']->id)); // company-wide
            $this->assertSame('SMAIN26'.'0000001', $svc->next('sample', $lab['branch'], $at));
        });

        $this->assertSame(6, (int) DB::table('number_sequences')->where('company_id', $lab['company']->id)->where('type', 'order')->where('year', 2026)->where('branch_id', $lab['branch']->id)->value('next_value'));
    }

    public function test_sequences_are_independent_per_company(): void
    {
        $a = $this->createLab('A');
        $b = $this->createLab('B');
        $svc = app(NumberSequenceService::class);

        DB::transaction(function () use ($svc, $a, $b) {
            $svc->next('order', $a['branch']);
            $svc->next('order', $a['branch']);
            $this->assertSame('ORD-'.now()->format('y').'-000001', $svc->next('order', $b['branch']));
        });
    }

    public function test_rolled_back_transaction_does_not_burn_a_number(): void
    {
        $lab = $this->createLab();
        $svc = app(NumberSequenceService::class);
        $at = Carbon::parse('2026-12-17');

        $this->assertSame('INV-26-000001', DB::transaction(fn () => $svc->next('invoice', $lab['branch'], $at)));

        try {
            DB::transaction(function () use ($svc, $lab, $at) {
                $svc->next('invoice', $lab['branch'], $at);
                throw new \RuntimeException('invoice save failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame('INV-26-000002', DB::transaction(fn () => $svc->next('invoice', $lab['branch'], $at)));
    }

    public function test_the_counter_row_is_locked_with_for_update(): void
    {
        $lab = $this->createLab();
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });

        DB::transaction(fn () => app(NumberSequenceService::class)->next('receipt', $lab['branch']));

        $locks = array_filter($queries, fn ($sql) => str_contains($sql, 'number_sequences') && str_contains(strtolower($sql), 'for update'));
        $this->assertNotEmpty($locks, 'the sequence row must be read with FOR UPDATE');
    }

    public function test_it_refuses_to_run_outside_a_transaction_and_for_unknown_types(): void
    {
        $lab = $this->createLab();
        $svc = app(NumberSequenceService::class);

        // RefreshDatabase wraps each test in a transaction: unwind to level 0 to prove the guard.
        $level = DB::transactionLevel();
        for ($i = 0; $i < $level; $i++) {
            DB::rollBack();
        }

        try {
            $svc->next('order', $lab['branch']);
            $this->fail('Expected LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('transaction', $e->getMessage());
        }

        DB::beginTransaction();
        $this->expectException(\InvalidArgumentException::class);
        $svc->next('nonsense', $lab['branch'], null, $lab['company']->id);
    }
}
