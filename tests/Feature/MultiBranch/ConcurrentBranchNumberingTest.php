<?php

namespace Tests\Feature\MultiBranch;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsMultiBranchWorld;
use Tests\TestCase;

/**
 * Real OS processes create orders in all four branches of two companies at the same instant. Each branch must end up with its own gapless
 * order/invoice series, no duplicates, no errors, and branches must not block or renumber each other. Committed rows are removed in tearDown.
 */
class ConcurrentBranchNumberingTest extends TestCase
{
    use BuildsMultiBranchWorld;

    private bool $built = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('companies')) {
            Artisan::call('migrate', ['--force' => true]);
        }

        $this->wipeCommittedData();
    }

    protected function tearDown(): void
    {
        if ($this->built) {
            $this->wipeCommittedData();
        }

        parent::tearDown();
    }

    /** @return array<string, string> */
    private function env(): array
    {
        return array_merge(getenv(), $_ENV, [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.'.config('database.default').'.host'), 'DB_PORT' => (string) config('database.connections.'.config('database.default').'.port'),
            'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'), 'DB_USERNAME' => config('database.connections.'.config('database.default').'.username'),
            'DB_PASSWORD' => config('database.connections.'.config('database.default').'.password'), 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);
    }

    public function test_four_branches_two_companies_race_without_duplicates_gaps_or_cross_talk(): void
    {
        $this->buildWorld();
        $this->built = true;
        // start from a clean slate of orders so the series are easy to read (the fixture already issued number 1 in every branch)
        $perWorker = 5;
        $startAt = microtime(true) + 3.0;
        $procs = [];

        foreach (['A', 'B'] as $k) {
            foreach ([1, 2] as $i) {
                $users = [$this->w[$k]['rec'][$i], $this->w[$k]['lim'][$i]];
                foreach ($users as $u) {
                    $lab = $this->w[$k]['lab'][$i];
                    $cmd = [PHP_BINARY, base_path('tests/Support/order_worker.php'), (string) $this->w[$k]['company']->id, (string) $this->w[$k]['br'][$i]->id, (string) $u->id,
                        (string) $this->w[$k]['patient']->id, $lab['hb']->id.','.$lab['glu']->id, (string) $perWorker, sprintf('%.6F', $startAt)];
                    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $this->env());
                    $this->assertIsResource($p);
                    $procs[] = [$p, $pipes, "{$k}{$i}"];
                }
            }
        }

        $got = [];
        foreach ($procs as [$p, $pipes, $tag]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($p), "worker {$tag} crashed\n{$err}\n{$out}");
            $d = json_decode(trim(strrchr("\n".trim($out), "\n")), true);
            $this->assertIsArray($d, "worker {$tag}: {$out}{$err}");
            $this->assertSame([], $d['errors'], "worker {$tag}");
            $got[$tag]['orders'] = array_merge($got[$tag]['orders'] ?? [], $d['orders']);
            $got[$tag]['invoices'] = array_merge($got[$tag]['invoices'] ?? [], $d['invoices']);
            $got[$tag]['barcodes'] = array_merge($got[$tag]['barcodes'] ?? [], $d['barcodes']);
        }

        $num = fn (array $a) => collect($a)->map(fn ($n) => (int) substr($n, strrpos($n, '-') + 1))->sort()->values()->all();

        foreach ($got as $tag => $g) {
            $this->assertCount(2 * $perWorker, $g['orders']);
            $this->assertSame(range(2, 2 * $perWorker + 1), $num($g['orders']), "branch {$tag}: order numbers gapless after the fixture's #1 and unique");
            $this->assertSame(range(2, 2 * $perWorker + 1), $num($g['invoices']), "branch {$tag}: invoice numbers gapless");
            $this->assertSame(count($g['barcodes']), count(array_unique($g['barcodes'])), "branch {$tag}: duplicate barcode");
        }

        foreach (['A', 'B'] as $k) {
            $codes = DB::table('samples')->where('company_id', $this->w[$k]['company']->id)->pluck('barcode');
            $this->assertSame($codes->count(), $codes->unique()->count(), "company {$k}: a barcode was minted twice");
        }

        foreach (['A', 'B'] as $k) {
            foreach ([1, 2] as $i) {
                $this->assertSame(2 * $perWorker, DB::table('invoices')->where('branch_id', $this->w[$k]['br'][$i]->id)->where('invoice_no', 'not like', '%-000001')->count(), "{$k}{$i} invoices");
            }
        }
        $this->assertSame(0, DB::table('number_sequences')->where('type', 'order')->whereNull('branch_id')->count(), 'order counters are never company-wide');
        $this->assertSame(4, DB::table('number_sequences')->where('type', 'order')->count());
    }
}
