<?php

namespace Tests\Feature\Analyzer;

use App\Services\Analyzer\SerialBridge;
use Tests\TestCase;

/** The built-in serial-to-TCP bridge, driven with in-process socket pairs (no serial hardware, no network). */
class SerialBridgeTest extends TestCase
{
    public function test_bytes_and_astm_handshake_pass_both_ways_untouched(): void
    {
        [$analyzer, $serialEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        [$lis, $tcpEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        foreach ([$analyzer, $serialEnd, $lis, $tcpEnd] as $s) {
            stream_set_blocking($s, false);
        }
        $bridge = new SerialBridge($serialEnd, $tcpEnd);

        fwrite($analyzer, "\x05");           // ENQ from the analyzer
        $bridge->pump(0.1);
        $this->assertSame("\x05", fread($lis, 100));
        fwrite($lis, "\x06");                // ACK from the LIS listener
        $bridge->pump(0.1);
        $this->assertSame("\x06", fread($analyzer, 100));

        $frame = "\x021H|\\^&|||XN-1000\r\x03A1\r\n";
        fwrite($analyzer, $frame);
        $bridge->pump(0.1);
        $this->assertSame($frame, fread($lis, 1000));
        $this->assertSame(strlen($frame) + 1, $bridge->toLis);
        $this->assertSame(1, $bridge->toAnalyzer);

        fclose($lis);                        // listener goes away: the bridge says so, the command reconnects
        $closed = false;
        for ($i = 0; $i < 5 && ! $closed; $i++) {
            $closed = ! $bridge->pump(0.05);
        }
        $this->assertTrue($closed);
    }

    public function test_only_real_serial_device_names_and_settings_are_accepted(): void
    {
        foreach (['COM3', 'COM12', '/dev/ttyUSB0', '/dev/ttyS1', '/dev/ttyACM0'] as $ok) {
            $this->assertTrue(SerialBridge::validDevice($ok), $ok);
        }
        foreach (['/etc/passwd', '/dev/sda', 'COM3; rm -rf /', '../dev/ttyUSB0', 'COM0', '/dev/ttyUSB0 -F x', ''] as $bad) {
            $this->assertFalse(SerialBridge::validDevice($bad), $bad);
        }
        $this->assertTrue(SerialBridge::validBaud(9600));
        $this->assertFalse(SerialBridge::validBaud(12345));
        $this->assertTrue(SerialBridge::validFormat('7E1'));
        $this->assertFalse(SerialBridge::validFormat('9X9'));
        $this->assertStringContainsString('BAUD=9600 PARITY=N DATA=8 STOP=1', SerialBridge::configureCommand('COM3', 9600, '8N1'));
        $this->assertStringContainsString("stty -F '/dev/ttyUSB0' 19200 cs7 -cstopb parenb -parodd raw", SerialBridge::configureCommand('/dev/ttyUSB0', 19200, '7E1'));
    }

    public function test_command_refuses_a_bad_device_without_touching_anything(): void
    {
        $this->artisan('analyzer:serial-bridge', ['device' => '/etc/passwd', 'port' => 5100])->assertExitCode(2);
    }
}
