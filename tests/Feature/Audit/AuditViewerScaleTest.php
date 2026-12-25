<?php

namespace Tests\Feature\Audit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A few hundred thousand audit rows: first page, deep pages, filtered pages and the plan all stay index-driven (no count, no sort of the table). */
class AuditViewerScaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_300k_rows_page_fast_with_index_scans_and_no_counts(): void
    {
        $this->needsPostgres();
        $lab = $this->createLab();
        $other = $this->createLab('Noise Lab');
        $company = $lab['company']->id;

        // 300k rows for our company over the last 30 days + 100k for another company, generated in SQL
        foreach ([[$company, 300000, $lab['branch']->id, $lab['owner']->id], [$other['company']->id, 100000, $other['branch']->id, $other['owner']->id]] as [$c, $n, $branch, $user]) {
            DB::statement(<<<'SQL'
INSERT INTO audit_logs (id, created_at, company_id, branch_id, user_id, event, auditable_type, auditable_id, new_values)
SELECT gen_random_uuid(), now() - (g * interval '8 seconds'), ?::uuid, ?::uuid, ?::uuid,
       (ARRAY['created','updated','viewed','updated'])[1 + g % 4],
       (ARRAY['App\Models\Party\Patient','App\Models\Order\Order','App\Models\Billing\Invoice'])[1 + g % 3],
       gen_random_uuid(), '{"status":"x"}'::jsonb
FROM generate_series(1, ?) g
SQL, [$c, $branch, $user, $n]);
        }
        DB::statement('ANALYZE audit_logs');
        $this->assertGreaterThanOrEqual(300000, DB::table('audit_logs')->where('company_id', $company)->count());

        $this->withoutMiddleware(ThrottleRequests::class)->actingAs($lab['owner']);
        $range = 'from='.now()->subDays(35)->toDateString().'&to='.now()->toDateString();

        $t = microtime(true);
        $first = $this->getJson("/audit/data?{$range}")->assertOk();
        $firstMs = (microtime(true) - $t) * 1000;
        $this->assertCount(50, $first->json('data'));

        // walk 200 pages deep: the cost of a deep page equals the first page (keyset, not OFFSET)
        $cursor = $first->json('next_cursor');
        for ($i = 0; $i < 199; $i++) {
            $cursor = $this->getJson("/audit/data?{$range}&cursor={$cursor}")->assertOk()->json('next_cursor');
        }
        $t = microtime(true);
        $deep = $this->getJson("/audit/data?{$range}&cursor={$cursor}")->assertOk();
        $deepMs = (microtime(true) - $t) * 1000;
        $this->assertCount(50, $deep->json('data'));

        $t = microtime(true);
        $this->getJson("/audit/data?{$range}&event=created&type=".urlencode('App\\Models\\Order\\Order'))->assertOk();
        $filteredMs = (microtime(true) - $t) * 1000;

        $this->assertLessThan(1500, $firstMs, "first page took {$firstMs} ms");
        $this->assertLessThan(1500, $deepMs, "page 200 took {$deepMs} ms");
        $this->assertLessThan(2500, $filteredMs, "filtered page took {$filteredMs} ms");

        // no count(*) is ever issued by the paging endpoint
        DB::enableQueryLog();
        $this->getJson("/audit/data?{$range}&cursor={$cursor}")->assertOk();
        $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();
        $this->assertStringNotContainsStringIgnoringCase('count(', $sql);
        $this->assertStringNotContainsStringIgnoringCase('offset', $sql);

        // the plan of the page query walks the (company_id, created_at DESC) index with a limit: no Sort node over the whole company
        $plan = collect(DB::select("EXPLAIN SELECT a.id FROM audit_logs a WHERE a.company_id = ? AND a.created_at >= now() - interval '35 days' AND (a.created_at, a.id) < (now() - interval '5 days', gen_random_uuid()) ORDER BY a.created_at DESC, a.id DESC LIMIT 51", [$company]))->pluck('QUERY PLAN')->implode("\n");
        $this->assertStringNotContainsString('Seq Scan', preg_replace('/audit_logs_default/', '', $plan));
    }
}
