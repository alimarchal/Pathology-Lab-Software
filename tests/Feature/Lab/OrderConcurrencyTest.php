<?php

namespace Tests\Feature\Lab;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/**
 * Real concurrency on the whole order-creation path: OS processes race to create orders for the same lab.
 * No RefreshDatabase (its transaction would hide the data from the workers); committed rows are removed in tearDown.
 */
class OrderConcurrencyTest extends TestCase
{
    use BuildsLabFixtures;

    private ?array $lab = null;

    protected function tearDown(): void
    {
        if ($this->lab !== null) {
            $this->wipeCommittedData();
            $this->lab = null;
        }

        parent::tearDown();
    }

    public function test_parallel_order_creation_issues_unique_gapless_numbers_and_barcodes(): void
    {
        $this->lab = $this->bootLab('Race Orders');
        $patient = $this->patient($this->lab);
        $users = [$this->lab['reception'], $this->staff($this->lab, 'Receptionist'), $this->staff($this->lab, 'Receptionist'), $this->staff($this->lab, 'Receptionist')];
        $startAt = microtime(true) + 2.0;

        $env = array_merge(getenv(), $_ENV, [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.'.config('database.default').'.host'), 'DB_PORT' => (string) config('database.connections.'.config('database.default').'.port'),
            'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'), 'DB_USERNAME' => config('database.connections.'.config('database.default').'.username'),
            'DB_PASSWORD' => config('database.connections.'.config('database.default').'.password'), 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);

        $procs = [];
        foreach ($users as $i => $u) {
            $cmd = [PHP_BINARY, base_path('tests/Support/order_worker.php'), (string) $this->lab['company']->id, (string) $this->lab['branch']->id, (string) $u->id,
                (string) $patient->id, $this->lab['hb']->id.','.$this->lab['glu']->id, '6', sprintf('%.6F', $startAt)];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $this->assertIsResource($p, "worker {$i} failed to start");
            $procs[$i] = [$p, $pipes];
        }

        $orders = $invoices = $barcodes = [];
        foreach ($procs as $i => [$p, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($p), "worker {$i} crashed:\n{$stderr}\n{$stdout}");
            $d = json_decode(trim(strrchr("\n".trim($stdout), "\n")), true);
            $this->assertIsArray($d, "worker {$i}: no result\n{$stdout}\n{$stderr}");
            $this->assertSame([], $d['errors'], "worker {$i} errors");
            $orders = array_merge($orders, $d['orders']);
            $invoices = array_merge($invoices, $d['invoices']);
            $barcodes = array_merge($barcodes, $d['barcodes']);
        }

        $this->assertCount(24, $orders);
        $this->assertCount(24, array_unique($orders), 'duplicate order number');
        $this->assertCount(24, array_unique($invoices), 'duplicate invoice number');
        $this->assertSame(count($barcodes), count(array_unique($barcodes)), 'duplicate sample barcode');
        $this->assertGreaterThanOrEqual(24, count($barcodes));

        $num = fn (array $a) => collect($a)->map(fn ($n) => (int) (preg_match('/(\d+)$/', $n, $m) ? $m[1] : 0))->sort()->values()->all();
        $this->assertSame(range(1, 24), $num($orders), 'order numbers must be gapless');
        $this->assertSame(range(1, 24), $num($invoices), 'invoice numbers must be gapless');
        $this->assertSame(24, DB::table('orders')->count());
        $this->assertSame(24, DB::table('invoices')->count());
    }
}
