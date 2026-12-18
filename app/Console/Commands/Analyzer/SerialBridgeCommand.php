<?php

namespace App\Console\Commands\Analyzer;

use App\Services\Analyzer\SerialBridge;
use Illuminate\Console\Command;

class SerialBridgeCommand extends Command
{
    protected $signature = 'analyzer:serial-bridge
        {device : Serial port, for example COM3 (Windows) or /dev/ttyUSB0 (Linux)}
        {port : The instrument listener port shown in the Add machine wizard}
        {--host=127.0.0.1 : LIS server address (127.0.0.1 when this PC is the LIS server)}
        {--baud=9600 : Baud rate set on the analyzer}
        {--format=8N1 : Data bits, parity and stop bits, for example 8N1 / 7E1}
        {--once : Open, run a few passes and exit (connection check)}';

    protected $description = 'Built-in serial-to-TCP bridge for RS-232 analyzers: no extra gateway software needed. Run it on the PC the analyzer cable is plugged into.';

    public function handle(): int
    {
        $device = (string) $this->argument('device');
        $baud = (int) $this->option('baud');
        $format = strtoupper((string) $this->option('format'));
        $port = (int) $this->argument('port');
        if (! SerialBridge::validDevice($device) || ! SerialBridge::validBaud($baud) || ! SerialBridge::validFormat($format) || $port < 1024 || $port > 65535) {
            $this->error('Check the arguments: device like COM3 or /dev/ttyUSB0, baud 1200-115200, format like 8N1, port 1024-65535.');

            return self::INVALID;
        }

        $cmd = SerialBridge::configureCommand($device, $baud, $format);
        $this->line('Configuring '.$device.' ('.$baud.' '.$format.')');
        exec($cmd.' 2>&1', $out, $code);
        if ($code !== 0) {
            $this->error('Could not configure the port: '.implode(' ', $out));

            return self::FAILURE;
        }
        $serial = @fopen(str_starts_with($device, 'COM') ? '\\\\.\\'.$device : $device, 'r+b');
        if ($serial === false) {
            $this->error('Cannot open '.$device.'. Is another program (the analyzer vendor software) using it?');

            return self::FAILURE;
        }
        stream_set_blocking($serial, false);

        $running = true;
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $s) {
                pcntl_signal($s, function () use (&$running) {
                    $running = false;
                });
            }
        }
        $passes = 0;
        while ($running) {
            $tcp = @stream_socket_client('tcp://'.$this->option('host').':'.$port, $errno, $err, 3.0);
            if ($tcp === false) {
                $this->warn("LIS listener not reachable ({$err}); retrying in 5 s");
                if ($this->option('once')) {
                    return self::FAILURE;
                }
                sleep(5);

                continue;
            }
            stream_set_blocking($tcp, false);
            $this->info('Connected to the LIS listener. Bridging.');
            $bridge = new SerialBridge($serial, $tcp);
            while ($running && $bridge->pump(0.5)) {
                if ($this->option('once') && ++$passes >= 3) {
                    fclose($tcp);

                    return self::SUCCESS;
                }
            }
            fclose($tcp);
            $this->warn('LIS connection closed; reconnecting');
            sleep(2);
        }

        return self::SUCCESS;
    }
}
