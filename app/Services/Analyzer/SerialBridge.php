<?php

namespace App\Services\Analyzer;

/**
 * Copies bytes both ways between a serial device (RS-232 / USB-serial, COMx or /dev/ttyUSBx) and the LIS TCP listener, so an old analyzer needs no
 * extra gateway hardware or software: ENQ/ACK/NAK and the data frames pass through untouched and the listener does the protocol work.
 * The two ends are plain stream resources, so it is testable with in-process socket pairs.
 */
final class SerialBridge
{
    public int $toLis = 0;

    public int $toAnalyzer = 0;

    /** @param  resource  $serial @param  resource  $tcp */
    public function __construct(private $serial, private $tcp) {}

    /** One bounded pass. @return bool false when the TCP side closed (caller reconnects) */
    public function pump(float $timeout = 0.2): bool
    {
        $read = [$this->serial, $this->tcp];
        $w = $e = null;
        $sec = (int) $timeout;
        if (@stream_select($read, $w, $e, $sec, (int) (($timeout - $sec) * 1_000_000)) === false) {
            return true;
        }
        foreach ($read as $r) {
            $data = fread($r, 8192);
            if ($data === '' || $data === false) {
                if ($r === $this->tcp && feof($this->tcp)) {
                    return false;
                }

                continue;
            }
            if ($r === $this->serial) {
                $this->toLis += strlen($data);
                fwrite($this->tcp, $data);
            } else {
                $this->toAnalyzer += strlen($data);
                fwrite($this->serial, $data);
            }
        }

        return true;
    }

    /** Accept only real serial device names: never a path typed from outside. */
    public static function validDevice(string $device): bool
    {
        return (bool) preg_match('#^(COM[1-9][0-9]{0,2}|/dev/tty(S|USB|ACM|AMA)[0-9]{1,3}|/dev/cu\.[A-Za-z0-9._-]{1,40})$#', $device);
    }

    public static function validFormat(string $f): bool
    {
        return (bool) preg_match('/^[78][NEO][12]$/', $f);
    }

    public static function validBaud(int $b): bool
    {
        return in_array($b, [1200, 2400, 4800, 9600, 19200, 38400, 57600, 115200], true);
    }

    /** Command that configures the port before opening it (Windows `mode`, Linux/macOS `stty`). */
    public static function configureCommand(string $device, int $baud, string $format): string
    {
        $data = (int) $format[0];
        $parity = ['N' => 'N', 'E' => 'E', 'O' => 'O'][$format[1]];
        $stop = (int) $format[2];
        if (str_starts_with($device, 'COM')) {
            return "mode {$device}: BAUD={$baud} PARITY={$parity} DATA={$data} STOP={$stop} to=off xon=off odsr=off octs=off dtr=off rts=off";
        }
        $flags = ['N' => '-parenb', 'E' => 'parenb -parodd', 'O' => 'parenb parodd'][$parity];

        return 'stty -F '.escapeshellarg($device)." {$baud} cs{$data} ".($stop === 2 ? 'cstopb' : '-cstopb')." {$flags} raw -echo -crtscts";
    }
}
