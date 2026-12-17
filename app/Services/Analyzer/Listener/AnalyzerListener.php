<?php

namespace App\Services\Analyzer\Listener;

use App\Models\Inventory\Instrument;
use App\Services\Analyzer\AnalyzerIngestionService;
use App\Services\Analyzer\AnalyzerParseException;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Plain-PHP TCP server for instruments that push results over the LAN: one port per instrument (instruments.tcp_port), HL7 over MLLP or ASTM
 * E1381/E1394, answered at the protocol level (HL7 ACK/NAK, ASTM ACK/NAK + checksum). Built for a small server: a single process, non-blocking
 * sockets with stream_select, hard caps on connections, message size and idle time, no thread per connection.
 *
 * Safety: a connection is accepted only from an address on the instrument's allowed-IP list (exact addresses or CIDR); with no list the connection is refused
 * unless analyzer.listen.allow_any_ip is on. Each complete message goes through AnalyzerIngestionService::ingest() inside the instrument's own
 * company/branch tenant, so mode (off / manual_only / review / direct), mapping, idempotency and images behave exactly as on the HTTP endpoint.
 * `tick()` does one bounded pass, so the loop can be driven by `run()` (the artisan command) or step by step in tests.
 */
final class AnalyzerListener
{
    /** @var array<int, array{instrument: Instrument, socket: resource}> port => listening socket */
    private array $servers = [];

    /** @var array<int, array{socket: resource, instrument: Instrument, framer: MllpFramer|AstmFramer, peer: string, last: int}> */
    private array $clients = [];

    private bool $stop = false;

    private int $lastReload = 0;

    /** @var array<string, int> */
    public array $stats = ['accepted' => 0, 'refused' => 0, 'messages' => 0, 'acks' => 0, 'nak' => 0, 'overflow' => 0, 'errors' => 0, 'timeouts' => 0];

    /** @var list<string> */
    public array $log = [];

    public function __construct(private AnalyzerIngestionService $ingestion, private CurrentTenant $tenant) {}

    /** Bind every configured instrument port. @return list<int> the ports now listening */
    public function open(): array
    {
        $this->reload();

        return array_keys($this->servers);
    }

    /** @return list<int> */
    public function ports(): array
    {
        return array_keys($this->servers);
    }

    public function stop(): void
    {
        $this->stop = true;
    }

    public function run(?callable $heartbeat = null): void
    {
        $this->open();
        while (! $this->stop) {
            $this->tick(1.0);
            if ($heartbeat !== null) {
                $heartbeat($this);
            }
        }
        $this->close();
    }

    public function close(): void
    {
        foreach ($this->clients as $id => $_) {
            $this->drop($id);
        }
        foreach ($this->servers as $s) {
            @fclose($s['socket']);
        }
        $this->servers = [];
    }

    /** One bounded pass: pick up instrument changes, accept, read, answer, time out. */
    public function tick(float $wait = 0.0): void
    {
        if (time() - $this->lastReload >= (int) config('analyzer.listen.reload_every')) {
            $this->reload();
        }

        $read = array_map(fn ($s) => $s['socket'], $this->servers);
        foreach ($this->clients as $c) {
            $read[] = $c['socket'];
        }
        if ($read === []) {
            usleep((int) ($wait * 1_000_000));

            return;
        }
        $write = $except = null;
        $sec = (int) floor($wait);
        if (@stream_select($read, $write, $except, $sec, (int) (($wait - $sec) * 1_000_000)) === false) {
            return;
        }

        foreach ($read as $socket) {
            $port = $this->portOfServer($socket);
            if ($port !== null) {
                $this->accept($port);

                continue;
            }
            $id = (int) $socket;
            if (isset($this->clients[$id])) {
                $this->receive($id);
            }
        }

        $idle = (int) config('analyzer.listen.idle_timeout');
        foreach ($this->clients as $id => $c) {
            if (time() - $c['last'] > $idle) {
                $this->stats['timeouts']++;
                $this->drop($id);
            }
        }
    }

    /** (Re)read instruments: open new ports, close removed/changed ones. */
    public function reload(): void
    {
        $this->lastReload = time();
        $instruments = $this->tenant->withoutTenancy(fn () => Instrument::query()->whereNotNull('tcp_port')->where('is_active', true)->where('status', 'active')
            ->whereIn('interface_type', ['hl7', 'astm'])->get())->keyBy('tcp_port');

        foreach ($this->servers as $port => $s) {
            $now = $instruments[$port] ?? null;
            if ($now === null || $now->interface_type !== $s['instrument']->interface_type) {
                @fclose($s['socket']);
                unset($this->servers[$port]);
                $this->log[] = "closed port {$port}";
            } else {
                $this->servers[$port]['instrument'] = $now; // allowed IPs / mode edits apply to the next connection
            }
        }

        foreach ($instruments as $port => $instrument) {
            if (isset($this->servers[$port])) {
                continue;
            }
            $host = (string) config('analyzer.listen.host');
            $socket = @stream_socket_server("tcp://{$host}:{$port}", $errno, $err);
            if ($socket === false) {
                $this->log[] = "cannot listen on {$host}:{$port} for {$instrument->code}: {$err}";
                $this->stats['errors']++;

                continue;
            }
            stream_set_blocking($socket, false);
            $this->servers[$port] = ['instrument' => $instrument, 'socket' => $socket];
            $this->log[] = "listening on {$host}:{$port} for {$instrument->code} ({$instrument->interface_type})";
        }
    }

    private function portOfServer($socket): ?int
    {
        foreach ($this->servers as $port => $s) {
            if ($s['socket'] === $socket) {
                return $port;
            }
        }

        return null;
    }

    private function accept(int $port): void
    {
        $server = $this->servers[$port];
        $conn = @stream_socket_accept($server['socket'], 0, $peerName);
        if ($conn === false) {
            return;
        }
        $peer = (string) preg_replace('/:\d+$/', '', (string) $peerName);
        $peer = trim($peer, '[]');

        if (count($this->clients) >= (int) config('analyzer.listen.max_connections') || ! self::ipAllowed($peer, $server['instrument']->tcp_allowed_ips)) {
            $this->stats['refused']++;
            $this->log[] = "refused {$peer} on port {$port}";
            @fclose($conn);

            return;
        }
        stream_set_blocking($conn, false);
        $max = (int) config('analyzer.max_message_bytes');
        $this->clients[(int) $conn] = [
            'socket' => $conn, 'instrument' => $server['instrument'], 'peer' => $peer, 'last' => time(),
            'framer' => $server['instrument']->interface_type === 'hl7' ? new MllpFramer($max) : new AstmFramer($max),
        ];
        $this->stats['accepted']++;
    }

    private function receive(int $id): void
    {
        $c = &$this->clients[$id];
        $data = @fread($c['socket'], 65536);
        if ($data === false || ($data === '' && feof($c['socket']))) {
            $this->drop($id);

            return;
        }
        if ($data === '') {
            return;
        }
        $c['last'] = time();

        foreach ($c['framer']->feed($data) as $event) {
            if ($event['type'] === 'reply') {
                $this->write($id, $event['data']);
                $event['data'] === AstmFramer::ACK ? $this->stats['acks']++ : $this->stats['nak']++;
            } elseif ($event['type'] === 'overflow') {
                $this->stats['overflow']++;
                $this->write($id, $c['framer'] instanceof MllpFramer ? MllpFramer::frame('MSH|^~\\&|LIS|LAB|||'.date('YmdHis')."||ACK|A0|P|2.5\rMSA|AR|0|message too large\r") : AstmFramer::NAK);
            } else {
                $this->deliver($id, $event['data']);
            }
        }
        if (isset($this->clients[$id]) && $this->clients[$id]['framer'] instanceof AstmFramer && $this->clients[$id]['framer']->badChecksums > 20) {
            $this->drop($id); // a link that keeps corrupting frames is not worth keeping
        }
    }

    private function deliver(int $id, string $payload): void
    {
        $instrument = $this->clients[$id]['instrument'];
        $hl7 = $this->clients[$id]['framer'] instanceof MllpFramer;
        $this->stats['messages']++;

        try {
            $this->ingest($instrument, $payload);
            $this->stats['acks']++;
            if ($hl7) {
                $this->write($id, MllpFramer::frame(MllpFramer::ack($payload, 'AA')));
            }
        } catch (AnalyzerParseException $e) {
            $this->stats['nak']++; // ASTM has no application-level answer after EOT: the message is simply not stored
            if ($hl7) {
                $this->write($id, MllpFramer::frame(MllpFramer::ack($payload, 'AR', $e->getMessage())));
            }
        } catch (Throwable $e) {
            report($e);
            $this->stats['errors']++;
            if ($hl7) {
                $this->write($id, MllpFramer::frame(MllpFramer::ack($payload, 'AE', 'Internal error, please resend')));
            }
        }
    }

    /** A dropped database connection must not kill a daemon: reconnect once and retry. */
    private function ingest(Instrument $instrument, string $payload): void
    {
        $run = fn () => $this->tenant->runAs((string) $instrument->company_id, (string) $instrument->branch_id, fn () => $this->ingestion->ingest($instrument, $payload));
        try {
            $run();
        } catch (QueryException $e) {
            if (! str_contains($e->getMessage(), 'server closed the connection') && ! str_contains($e->getMessage(), 'no connection to the server') && ! str_contains($e->getMessage(), 'SSL SYSCALL')) {
                throw $e;
            }
            DB::reconnect();
            $run();
        }
    }

    private function write(int $id, string $bytes): void
    {
        if (! isset($this->clients[$id])) {
            return;
        }
        $left = $bytes;
        $deadline = microtime(true) + 2.0; // replies are a few dozen bytes; never block the loop for long on a stalled peer
        while ($left !== '' && microtime(true) < $deadline) {
            $n = @fwrite($this->clients[$id]['socket'], $left);
            if ($n === false) {
                $this->drop($id);

                return;
            }
            if ($n === 0) {
                usleep(2000);
            }
            $left = substr($left, $n);
        }
    }

    private function drop(int $id): void
    {
        if (isset($this->clients[$id])) {
            @fclose($this->clients[$id]['socket']);
            unset($this->clients[$id]);
        }
    }

    /** Exact address or CIDR, IPv4 or IPv6, comma / space separated. */
    public static function ipAllowed(string $ip, ?string $list): bool
    {
        $list = trim((string) $list);
        if ($list === '') {
            return (bool) config('analyzer.listen.allow_any_ip');
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach (preg_split('/[\s,;]+/', $list, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
            [$net, $bits] = array_pad(explode('/', $entry, 2), 2, null);
            $nb = @inet_pton($net);
            if ($nb === false || strlen($nb) !== strlen($bin)) {
                continue;
            }
            $bits = $bits === null ? strlen($bin) * 8 : max(0, min(strlen($bin) * 8, (int) $bits));
            $bytes = intdiv($bits, 8);
            if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0 || ((ord($bin[$bytes]) ^ ord($nb[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }

        return false;
    }
}
