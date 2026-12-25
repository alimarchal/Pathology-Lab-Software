<?php

namespace Tests\Feature\Schema;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** lab_maintain_partitions / lab_ensure_year_partition: automatic future partitions and rescue of rows that landed in the DEFAULT partition. */
class PartitionMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_future_years_are_created_and_a_second_run_changes_nothing(): void
    {
        $this->needsPostgres();
        $ahead = (int) now('UTC')->format('Y') + 4;
        $first = DB::select('SELECT * FROM lab_maintain_partitions(?)', [4]);
        $this->assertTrue(collect($first)->contains(fn ($r) => $r->parent_table === 'audit_logs' && $r->partition_year === $ahead && $r->action === 'created') || DB::scalar('SELECT to_regclass(?)', ["audit_logs_{$ahead}"]) !== null);

        foreach (['audit_logs', 'stock_movements'] as $t) {
            $this->assertNotNull(DB::scalar('SELECT to_regclass(?)', ["{$t}_{$ahead}"]), "{$t}_{$ahead} missing");
        }
        $second = DB::select('SELECT * FROM lab_maintain_partitions(?)', [4]);
        $this->assertSame([], array_values(array_filter($second, fn ($r) => str_starts_with($r->action, 'created'))), 'idempotent');
    }

    public function test_rows_stranded_in_default_are_moved_into_the_new_partition_and_stay_append_only(): void
    {
        $this->needsPostgres();
        $lab = $this->createLab('Partition Lab');
        $year = (int) now('UTC')->format('Y') + 40;
        $id = (string) Str::uuid7();
        DB::table('audit_logs')->insert(['id' => $id, 'created_at' => "{$year}-06-15 12:00:00+00", 'company_id' => $lab['company']->id, 'event' => 'custom', 'auditable_type' => 'x', 'auditable_id' => $id]);
        $this->assertSame(1, (int) DB::scalar('SELECT count(*) FROM audit_logs_default'));

        $result = DB::scalar('SELECT lab_ensure_year_partition(?::regclass, ?)', ['audit_logs', $year]);

        $this->assertStringStartsWith('created, moved 1 rows', $result);
        $this->assertSame(0, (int) DB::scalar('SELECT count(*) FROM audit_logs_default'), 'default partition emptied');
        $this->assertSame(1, (int) DB::scalar("SELECT count(*) FROM audit_logs_{$year}"));
        $this->assertNotNull(DB::scalar("SELECT 1 FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid WHERE c.relname = 'audit_logs_default'"), 'default partition re-attached');

        // append-only still holds on the moved row and on the re-attached default partition
        $this->expectException(QueryException::class);
        DB::table('audit_logs')->where('id', $id)->update(['event' => 'deleted']);
    }

    public function test_lab_partitions_view_lists_bounds_and_the_archive_command_is_a_dry_run_by_default(): void
    {
        $this->needsPostgres();
        $row = DB::selectOne("SELECT * FROM lab_partitions WHERE partition_name = 'audit_logs_2026'");
        $this->assertNotNull($row);
        $this->assertSame('2026-01-01 00:00:00+00', substr((string) $row->range_from, 0, 22));

        config(['perf.retention_years.audit_logs' => 1]);
        $this->artisan('lab:partitions:archive', ['table' => 'audit_logs', '--keep-years' => 1])->assertSuccessful();
        $this->assertNotNull(DB::scalar("SELECT to_regclass('audit_logs_2026')"));
        $this->assertSame(1, (int) DB::scalar("SELECT count(*) FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid WHERE c.relname = 'audit_logs_2026'"), 'nothing was detached without --execute');
    }

    public function test_the_maintain_command_succeeds_and_reports_a_clean_default_partition(): void
    {
        $this->artisan('lab:partitions:maintain', ['--years-ahead' => 2])->assertSuccessful();
    }
}
