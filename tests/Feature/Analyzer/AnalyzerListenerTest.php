<?php

namespace Tests\Feature\Analyzer;

use App\Services\Analyzer\Listener\AnalyzerListener;
use App\Services\Analyzer\Listener\AstmFramer;
use App\Services\Analyzer\Listener\MllpFramer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAnalyzerWorld;
use Tests\TestCase;

/** Addendum 27 (3): the TCP listener speaks MLLP and ASTM on real localhost sockets (driven in-process, one bounded pass at a time). */
class AnalyzerListenerTest extends TestCase
{
    use BuildsAnalyzerWorld, RefreshDatabase;

    private AnalyzerListener $listener;

    /** @var list<resource> */
    private array $sockets = [];

    private static int $port = 0;

    protected function tearDown(): void
    {
        foreach ($this->sockets as $s) {
            @fclose($s);
        }
        if (isset($this->listener)) {
            $this->listener->close();
        }
        parent::tearDown();
    }

    private function nextPort(): int
    {
        // Below 32768: Linux hands out higher ports to outgoing connections, so one of those can already be taken.
        for ($try = 0; $try < 50; $try++) {
            self::$port = self::$port === 0 ? random_int(20000, 29000) : self::$port + 1;
            $probe = @stream_socket_server('tcp://'.config('analyzer.listen.host').':'.self::$port);
            if ($probe !== false) {
                fclose($probe);

                return self::$port;
            }
        }
        $this->fail('No free port for the listener test.');
    }

    private function listen(string $mode = 'auto_import_direct', string $type = 'hl7', array $extra = []): int
    {
        $port = $this->nextPort();
        $this->bootAnalyzer($mode, $extra + ['interface_type' => $type, 'tcp_port' => $port, 'tcp_allowed_ips' => '127.0.0.1']);
        $this->listener = app(AnalyzerListener::class);
        $this->assertSame([$port], $this->listener->open());

        return $port;
    }

    /** @return resource */
    private function client(int $port)
    {
        $s = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $err, 2);
        $this->assertNotFalse($s, "connect: {$err}");
        stream_set_blocking($s, false);
        $this->sockets[] = $s;

        return $s;
    }

    private function sendBytes($s, string $bytes): void
    {
        foreach (str_split($bytes, 8192) as $chunk) {
            $left = $chunk;
            while ($left !== '') {
                $n = @fwrite($s, $left);
                if ($n === false || $n === 0) {
                    $this->listener->tick(0.01); // let the server drain
                    $n = (int) $n;
                }
                $left = substr($left, $n);
            }
            $this->listener->tick(0.0);
        }
    }

    /** Pump the server until the client has read at least $min bytes (or ~3 s passed). */
    private function pump($s, int $min = 1, float $seconds = 3.0): string
    {
        $got = '';
        $end = microtime(true) + $seconds;
        while (microtime(true) < $end && strlen($got) < $min) {
            $this->listener->tick(0.02);
            $got .= (string) @fread($s, 65536);
        }
        $this->listener->tick(0.02);

        return $got.(string) @fread($s, 65536);
    }

    private function astmMessage(?string $barcode = null): string
    {
        return implode("\r", ['H|\^&|||XN|||||LIS||P|1|20260101120000', 'P|1||P1', 'O|1|'.($barcode ?? $this->barcode).'||^^^CBC|R', 'R|1|^^^WBC|7.5|10*3/uL||N||F', 'L|1|N'])."\r";
    }

    public function test_mllp_message_is_stored_applied_and_acknowledged_with_aa(): void
    {
        $port = $this->listen();
        $c = $this->client($port);
        $this->sendBytes($c, MllpFramer::frame($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'CTRL77')));
        $reply = $this->pump($c, 10);
        $this->assertStringStartsWith("\x0b", $reply);
        $this->assertStringEndsWith("\x1c\r", $reply);
        $this->assertStringContainsString('MSA|AA|CTRL77', $reply);
        $this->assertSame('7.5', rtrim(rtrim($this->results()[$this->lab['params']['wbc']]->value_text, '0'), '.'));
        $this->assertSame('hl7', $this->asSystem(fn () => (string) DB::table('analyzer_messages')->value('protocol')));
    }

    public function test_redelivery_over_mllp_is_acknowledged_but_stored_once(): void
    {
        $port = $this->listen();
        $c = $this->client($port);
        $frame = MllpFramer::frame($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'DUP1'));
        $this->sendBytes($c, $frame);
        $this->assertStringContainsString('MSA|AA', $this->pump($c, 10));
        $this->sendBytes($c, $frame);
        $this->assertStringContainsString('MSA|AA', $this->pump($c, 10));
        $this->assertSame(1, $this->asSystem(fn () => DB::table('analyzer_messages')->count()));
    }

    public function test_a_message_split_over_many_tcp_segments_and_two_messages_in_one_segment_both_work(): void
    {
        $port = $this->listen();
        $c = $this->client($port);
        $a = MllpFramer::frame($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'S1'));
        foreach (str_split($a, 7) as $piece) {
            fwrite($c, $piece);
            $this->listener->tick(0.0);
        }
        $this->assertStringContainsString('MSA|AA|S1', $this->pump($c, 10));

        $b = MllpFramer::frame($this->hl7([['HGB', '95', 'L', 'F']], null, 'S2')).MllpFramer::frame($this->hl7([['WBC', '7.6', 'N', 'F']], null, 'S3'));
        $this->sendBytes($c, $b);
        $reply = $this->pump($c, 100);
        $this->assertStringContainsString('MSA|AA|S2', $reply);
        $this->assertStringContainsString('MSA|AA|S3', $reply);
    }

    public function test_a_garbage_mllp_message_gets_ar_and_nothing_is_stored(): void
    {
        $port = $this->listen();
        $c = $this->client($port);
        $this->sendBytes($c, MllpFramer::frame('this is not hl7 at all'));
        $reply = $this->pump($c, 10);
        $this->assertStringContainsString('MSA|AR', $reply);
        $this->assertSame(0, $this->asSystem(fn () => DB::table('analyzer_messages')->count()));
    }

    public function test_a_large_message_with_a_picture_goes_through(): void
    {
        $port = $this->listen();
        $c = $this->client($port);
        $obx = [];
        for ($i = 0; $i < 1500; $i++) {
            $obx[] = ["XTRA{$i}", (string) ($i % 90 + 1), 'N', 'F'];
        }
        $noise = '';
        mt_srand(7);
        $im = imagecreatetruecolor(700, 500);
        for ($i = 0; $i < 60000; $i++) {
            imagesetpixel($im, mt_rand(0, 699), mt_rand(0, 499), mt_rand(0, 0xFFFFFF));
        }
        ob_start();
        imagepng($im, null, 1);
        $png = (string) ob_get_clean();
        $this->assertGreaterThan(100000, strlen($png));
        $msg = $this->hl7([['WBC', '7.5', 'N', 'F'], ...$obx], null, 'BIG1', [$this->edLine('WBC_HIST', $png)]);
        $this->assertGreaterThan(150000, strlen($msg));
        $this->sendBytes($c, MllpFramer::frame($msg));
        $this->assertStringContainsString('MSA|AA|BIG1', $this->pump($c, 10, 8.0));
        $this->assertSame(1, $this->asSystem(fn () => DB::table('analyzer_images')->count()));
        $this->assertSame(1, $this->asSystem(fn () => DB::table('analyzer_messages')->count()));
    }

    public function test_an_oversized_message_is_refused_without_exhausting_memory(): void
    {
        config(['analyzer.max_message_bytes' => 3000]);
        $port = $this->listen();
        $c = $this->client($port);
        $this->sendBytes($c, MllpFramer::frame($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'HUGE', [str_repeat('NTE|1||'.str_repeat('x', 90)."\r", 80)])));
        $reply = $this->pump($c, 10);
        $this->assertStringContainsString('MSA|AR', $reply);
        $this->assertSame(0, $this->asSystem(fn () => DB::table('analyzer_messages')->count()));
        $this->assertGreaterThanOrEqual(1, $this->listener->stats['overflow']);
    }

    public function test_astm_enq_ack_frames_checksum_and_eot_store_the_message(): void
    {
        $port = $this->listen('auto_import_direct', 'astm');
        $c = $this->client($port);
        $this->sendBytes($c, AstmFramer::ENQ);
        $this->assertSame(AstmFramer::ACK, $this->pump($c, 1));

        $this->sendBytes($c, AstmFramer::frame(1, $this->astmMessage()));
        $this->assertSame(AstmFramer::ACK, $this->pump($c, 1), 'every good frame is ACKed');
        $this->sendBytes($c, AstmFramer::EOT);
        $this->pump($c, 0, 0.3);
        $this->assertSame('7.5', rtrim(rtrim($this->results()[$this->lab['params']['wbc']]->value_text, '0'), '.'));
        $this->assertSame('astm', $this->asSystem(fn () => (string) DB::table('analyzer_messages')->value('protocol')));
    }

    public function test_an_astm_frame_with_a_wrong_checksum_is_nakked_and_the_retransmission_is_taken(): void
    {
        $port = $this->listen('auto_import_direct', 'astm');
        $c = $this->client($port);
        $this->sendBytes($c, AstmFramer::ENQ);
        $this->pump($c, 1);

        $good = AstmFramer::frame(1, $this->astmMessage());
        $bad = preg_replace('/[0-9A-F]{2}\r\n$/', '00'."\r\n", $good);
        if ($bad === $good) {
            $bad = substr($good, 0, -4).'FF'."\r\n";
        }
        $this->sendBytes($c, $bad);
        $this->assertSame(AstmFramer::NAK, $this->pump($c, 1));
        $this->sendBytes($c, AstmFramer::EOT);
        $this->pump($c, 0, 0.3);
        $this->assertSame(0, $this->asSystem(fn () => DB::table('analyzer_messages')->count()), 'a corrupt frame is never applied');

        $this->sendBytes($c, AstmFramer::ENQ);
        $this->pump($c, 1);
        $this->sendBytes($c, $good);
        $this->assertSame(AstmFramer::ACK, $this->pump($c, 1));
        $this->sendBytes($c, AstmFramer::EOT);
        $this->pump($c, 0, 0.3);
        $this->assertSame(1, $this->asSystem(fn () => DB::table('analyzer_messages')->count()));
        $this->assertGreaterThanOrEqual(1, $this->listener->stats['nak']);
    }

    public function test_astm_multi_frame_message_with_etb_is_reassembled_and_a_repeated_frame_is_ignored(): void
    {
        $port = $this->listen('auto_import_direct', 'astm');
        $c = $this->client($port);
        $msg = $this->astmMessage();
        [$first, $second] = [substr($msg, 0, 60), substr($msg, 60)];
        $this->sendBytes($c, AstmFramer::ENQ);
        $this->pump($c, 1);
        $this->sendBytes($c, AstmFramer::frame(1, $first, false));
        $this->assertSame(AstmFramer::ACK, $this->pump($c, 1));
        $this->sendBytes($c, AstmFramer::frame(1, $first, false)); // the instrument repeats frame 1 (it missed our ACK)
        $this->assertSame(AstmFramer::ACK, $this->pump($c, 1));
        $this->sendBytes($c, AstmFramer::frame(2, $second, true));
        $this->assertSame(AstmFramer::ACK, $this->pump($c, 1));
        $this->sendBytes($c, AstmFramer::EOT);
        $this->pump($c, 0, 0.3);
        $this->assertSame('7.5', rtrim(rtrim($this->results()[$this->lab['params']['wbc']]->value_text, '0'), '.'));
    }

    public function test_a_peer_outside_the_allow_list_is_refused_and_an_empty_list_refuses_everyone(): void
    {
        $port = $this->listen('auto_import_direct', 'hl7', ['tcp_allowed_ips' => '10.99.0.0/16']);
        $c = $this->client($port);
        $this->sendBytes($c, MllpFramer::frame($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'NOPE')));
        $this->assertSame('', $this->pump($c, 1, 0.5));
        $this->assertSame(0, $this->asSystem(fn () => DB::table('analyzer_messages')->count()));
        $this->assertGreaterThanOrEqual(1, $this->listener->stats['refused']);

        $this->assertFalse(AnalyzerListener::ipAllowed('127.0.0.1', ''));
        config(['analyzer.listen.allow_any_ip' => true]);
        $this->assertTrue(AnalyzerListener::ipAllowed('127.0.0.1', ''));
    }

    public function test_cidr_and_exact_matching_for_ipv4_and_ipv6(): void
    {
        $this->assertTrue(AnalyzerListener::ipAllowed('192.168.1.55', '192.168.1.0/24'));
        $this->assertFalse(AnalyzerListener::ipAllowed('192.168.2.55', '192.168.1.0/24'));
        $this->assertTrue(AnalyzerListener::ipAllowed('10.0.0.7', '192.168.1.0/24, 10.0.0.7'));
        $this->assertTrue(AnalyzerListener::ipAllowed('192.168.1.130', '192.168.1.128/25'));
        $this->assertFalse(AnalyzerListener::ipAllowed('192.168.1.5', '192.168.1.128/25'));
        $this->assertTrue(AnalyzerListener::ipAllowed('::1', '::1'));
        $this->assertTrue(AnalyzerListener::ipAllowed('fd00::5', 'fd00::/8'));
        $this->assertFalse(AnalyzerListener::ipAllowed('10.0.0.1', 'fd00::/8'));
        $this->assertFalse(AnalyzerListener::ipAllowed('not-an-ip', '10.0.0.0/8'));
    }

    public function test_connection_cap_idle_timeout_and_off_mode(): void
    {
        config(['analyzer.listen.max_connections' => 2, 'analyzer.listen.idle_timeout' => 1]);
        $port = $this->listen('off');
        $a = $this->client($port);
        $b = $this->client($port);
        $c = $this->client($port);
        $this->pump($a, 1, 0.3);
        $this->assertSame(2, $this->listener->stats['accepted']);
        $this->assertSame(1, $this->listener->stats['refused']);

        $this->sendBytes($a, MllpFramer::frame($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'OFF1')));
        $this->assertStringContainsString('MSA|AA|OFF1', $this->pump($a, 10), 'the analyzer is acknowledged so it does not resend forever');
        $this->assertSame('discarded', $this->asSystem(fn () => (string) DB::table('analyzer_messages')->value('status')));
        $this->assertCount(0, $this->results()->filter(fn ($r) => $r->source === 'analyzer'));

        sleep(2);
        $this->listener->tick(0.05);
        $this->assertGreaterThanOrEqual(1, $this->listener->stats['timeouts']);
    }

    public function test_the_listener_only_serves_instruments_with_a_port_and_follows_changes(): void
    {
        $port = $this->listen();
        $this->asSystem(fn () => DB::table('instruments')->where('id', $this->instrument->id)->update(['tcp_port' => null]));
        $this->listener->reload();
        $this->assertSame([], $this->listener->ports());
        $this->assertNotEmpty(array_filter($this->listener->log, fn ($l) => str_contains($l, "closed port {$port}")));
    }

    public function test_framers_unit_behaviour(): void
    {
        $f = new MllpFramer(1000);
        $ev = $f->feed("garbage\x0bMSH|^~\\&|A|B|||||ORU^R01|C1|P|2.5\r\x1c\r");
        $this->assertSame('message', $ev[0]['type']);
        $this->assertStringStartsWith('MSH|', $ev[0]['data']);
        $this->assertStringContainsString('MSA|AE|C1|boom', MllpFramer::ack("MSH|^~\\&|A|B|||||ORU^R01|C1|P|2.5\r", 'AE', 'boom'));

        $a = new AstmFramer(1000);
        $this->assertSame(AstmFramer::ACK, $a->feed(AstmFramer::ENQ)[0]['data']);
        $this->assertSame(AstmFramer::NAK, $a->feed("\x021H|x\x03ZZ\r\n")[0]['data']);
        $this->assertSame(1, $a->badChecksums);
    }
}
