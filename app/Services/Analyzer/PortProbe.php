<?php

namespace App\Services\Analyzer;

/**
 * "Is the analyzer listener accepting connections on this port?" Only ever probes this server's own listener (loopback or the configured bind
 * address), never an address typed by a user, so it cannot be used to scan a network. Replaced by a fake in tests (no real network there).
 */
class PortProbe
{
    public function isOpen(int $port): bool
    {
        $host = (string) config('analyzer.listen.host', '127.0.0.1');
        if ($host === '' || $host === '0.0.0.0' || $host === '::') {
            $host = '127.0.0.1';
        }
        $socket = @stream_socket_client('tcp://'.$host.':'.$port, $errno, $error, 1.0);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }
}
