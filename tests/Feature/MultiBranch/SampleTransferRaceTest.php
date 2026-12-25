<?php

namespace Tests\Feature\MultiBranch;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsMultiBranchWorld;
use Tests\TestCase;

/** Real OS processes scan the same in-transit tubes at the same instant: every tube is received exactly once, the losers are told `already_received`. */
class SampleTransferRaceTest extends TestCase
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

    public function test_four_processes_receiving_the_same_tubes_receive_each_exactly_once(): void
    {
        $this->built = true; // even a failed fixture build leaves committed rows: clean them
        $this->buildWorld();
        $barcodes = $this->w['A']['d'][1]['barcodes'];
        $this->assertGreaterThanOrEqual(2, count($barcodes));

        $this->as($this->w['A']['tech'][1])->postJson('/lab/transfers', ['barcodes' => $barcodes, 'to_branch_id' => $this->w['A']['br'][2]->id, 'send_now' => true])->assertCreated();

        $startAt = microtime(true) + 3.0;
        $procs = [];
        for ($n = 0; $n < 4; $n++) {
            $cmd = [PHP_BINARY, base_path('tests/Support/transfer_worker.php'), $this->w['A']['company']->id, $this->w['A']['br'][2]->id, $this->w['A']['tech'][2]->id, implode(',', $barcodes), sprintf('%.6F', $startAt)];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $this->env());
            $this->assertIsResource($p);
            $procs[] = [$p, $pipes];
        }

        $received = [];
        $already = 0;
        foreach ($procs as [$p, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($p), "worker crashed\n{$err}\n{$out}");
            $d = json_decode(trim(strrchr("\n".trim($out), "\n")), true);
            $this->assertIsArray($d, $out.$err);
            $this->assertNull($d['crash'], (string) $d['crash']);
            $received = array_merge($received, $d['received']);
            foreach ($d['failed'] as $f) {
                $this->assertSame('already_received', $f['reason'], 'a lost race must say already_received');
                $already++;
            }
        }

        sort($received);
        $expected = $barcodes;
        sort($expected);
        $this->assertSame($expected, $received, 'every tube is received by exactly one process');
        $this->assertSame(3 * count($barcodes), $already, 'the other three processes were told already_received for each tube');
        $this->assertSame(count($barcodes), DB::table('sample_transfers')->where('status', 'received')->count());
        $this->assertSame(count($barcodes), DB::table('audit_logs')->where('new_values->action', 'sample_transfer_received')->count(), 'one audit row per receipt, no duplicates');
        $this->assertSame(0, DB::table('order_items')->where('order_id', $this->w['A']['d'][1]['order'])->where('status', 'sample_collected')->count(), 'lines moved to in_progress once');
    }
}
