<?php

namespace Tests\Feature\Appointments;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAppointments;
use Tests\TestCase;

/**
 * Real concurrency: OS processes race for the last place of a slot / for the one order of an appointment.
 * No RefreshDatabase (its transaction would hide the data from the workers); committed rows are removed in tearDown.
 */
class AppointmentConcurrencyTest extends TestCase
{
    use BuildsAppointments;

    private ?array $lab = null;

    protected function tearDown(): void
    {
        if ($this->lab !== null) {
            $this->wipeCommittedData();
            $this->lab = null;
        }

        parent::tearDown();
    }

    /** @param  list<list<string>>  $jobs  argv tail per worker @return list<array<string, mixed>> */
    private function race(string $mode, array $jobs): array
    {
        $startAt = microtime(true) + 2.0;
        $env = array_merge(getenv(), $_ENV, [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.'.config('database.default').'.host'), 'DB_PORT' => (string) config('database.connections.'.config('database.default').'.port'),
            'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'), 'DB_USERNAME' => config('database.connections.'.config('database.default').'.username'),
            'DB_PASSWORD' => config('database.connections.'.config('database.default').'.password'), 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);

        $procs = [];
        foreach ($jobs as $i => $args) {
            $cmd = [PHP_BINARY, base_path('tests/Support/appointment_worker.php'), $mode, (string) $this->lab['company']->id, (string) $this->lab['branch']->id, $args[0], sprintf('%.6F', $startAt), ...array_slice($args, 1)];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $this->assertIsResource($p, "worker {$i} failed to start");
            $procs[$i] = [$p, $pipes];
        }

        $results = [];
        foreach ($procs as $i => [$p, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($p), "worker {$i} crashed:\n{$stderr}\n{$stdout}");
            $d = json_decode(trim(strrchr("\n".trim($stdout), "\n")), true);
            $this->assertIsArray($d, "worker {$i}: no result\n{$stdout}\n{$stderr}");
            $this->assertSame([], $d['errors'], "worker {$i} errors");
            $results[] = $d;
        }

        return $results;
    }

    public function test_six_processes_race_for_the_single_place_of_a_slot_and_exactly_one_wins(): void
    {
        $this->lab = $this->bootApt('Race Appointments');
        $room = $this->resource($this->lab, ['code' => 'USX', 'capacity_per_slot' => 1]);
        $date = $this->day();
        $jobs = [];
        for ($i = 0; $i < 6; $i++) {
            $jobs[] = [$this->lab['reception']->id, $room->id, $date, '10:00', $this->patient($this->lab)->id];
        }

        $res = $this->race('book', $jobs);

        $this->assertSame(1, array_sum(array_column($res, 'ok')), 'exactly one booking may win the last place');
        $this->assertSame(5, array_sum(array_column($res, 'refused')));
        $this->assertSame(1, DB::table('appointments')->where('resource_id', $room->id)->where('slot_start', '10:00')->count());
        $this->assertSame(1, DB::table('appointments')->count());
    }

    public function test_capacity_of_three_lets_exactly_three_of_six_in_and_numbers_stay_unique(): void
    {
        $this->lab = $this->bootApt('Race Appointments 3');
        $room = $this->resource($this->lab, ['code' => 'USY', 'capacity_per_slot' => 3]);
        $jobs = [];
        for ($i = 0; $i < 6; $i++) {
            $jobs[] = [$this->lab['reception']->id, $room->id, $this->day(), '11:00', $this->patient($this->lab)->id];
        }

        $res = $this->race('book', $jobs);

        $this->assertSame(3, array_sum(array_column($res, 'ok')));
        $this->assertSame(3, array_sum(array_column($res, 'refused')));
        $nos = DB::table('appointments')->pluck('appointment_no')->all();
        $this->assertCount(3, array_unique($nos));
    }

    public function test_parallel_conversion_creates_exactly_one_order(): void
    {
        $this->lab = $this->bootApt('Race Convert');
        $this->openShift($this->lab);
        $id = $this->book($this->lab, $this->lab['reception'])->assertCreated()->json('data.id');

        $res = $this->race('convert', array_fill(0, 4, [$this->lab['reception']->id, $id]));

        $this->assertSame(1, array_sum(array_column($res, 'ok')), 'one worker creates the order');
        $this->assertSame(3, array_sum(array_column($res, 'refused')), 'the others get the same order back');
        $this->assertSame(1, DB::table('orders')->where('appointment_id', $id)->count());
        $this->assertCount(1, array_unique(array_merge(...array_column($res, 'orders'))));
    }
}
