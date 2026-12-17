<?php

namespace App\Console\Commands\Analyzer;

use App\Services\Analyzer\Listener\AnalyzerListener;
use Illuminate\Console\Command;

class AnalyzerListenCommand extends Command
{
    protected $signature = 'analyzer:listen {--once : Open the ports, run a few passes and exit (connectivity check)}';

    protected $description = 'TCP listener for analyzers: HL7 over MLLP and ASTM E1381/E1394, one port per instrument (instrument settings). Run it under systemd or supervisor.';

    public function handle(AnalyzerListener $listener): int
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $sig) {
                pcntl_signal($sig, fn () => $listener->stop());
            }
        }

        $ports = $listener->open();
        foreach ($listener->log as $line) {
            $this->line($line);
        }
        if ($ports === []) {
            $this->warn('No instrument has a TCP port yet (Settings > Instruments > Connection). Waiting for one; the list is re-read every '.config('analyzer.listen.reload_every').' s.');
        }

        if ($this->option('once')) {
            for ($i = 0; $i < 3; $i++) {
                $listener->tick(0.2);
            }
            $listener->close();

            return $ports === [] ? self::FAILURE : self::SUCCESS;
        }

        $seen = 0;
        $listener->run(function (AnalyzerListener $l) use (&$seen) {
            foreach (array_slice($l->log, $seen) as $line) {
                $this->line(date('c').' '.$line);
            }
            $seen = count($l->log);
            if ($seen > 500) { // a daemon must not grow without bound
                $l->log = [];
                $seen = 0;
            }
        });
        $this->line('analyzer:listen stopped.');

        return self::SUCCESS;
    }
}
