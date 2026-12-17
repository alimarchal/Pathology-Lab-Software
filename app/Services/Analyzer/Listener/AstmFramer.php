<?php

namespace App\Services\Analyzer\Listener;

/**
 * ASTM E1381 / LIS01-A low-level transfer: ENQ -> ACK, then frames `<STX><FN>text<ETX|ETB><C1><C2><CR><LF>`, each answered with ACK (good checksum) or
 * NAK (bad checksum / garbled, the instrument resends), until EOT. Checksum = sum of the bytes from FN up to and including ETX/ETB, modulo 256, as two
 * uppercase hex digits. ETB frames continue in the next frame; ETX closes a record block. A retransmitted frame (same FN after a lost ACK) is
 * ACKed but not appended twice. The assembled records are handed on when EOT arrives; the text is then parsed by AstmE1394Parser.
 */
final class AstmFramer
{
    public const ENQ = "\x05";

    public const ACK = "\x06";

    public const NAK = "\x15";

    public const EOT = "\x04";

    private string $buffer = '';

    private string $message = '';

    private ?int $lastFrame = null;

    private bool $overflow = false;

    public int $badChecksums = 0;

    public function __construct(private readonly int $maxBytes) {}

    /**
     * @return list<array{type: 'reply'|'message'|'overflow', data?: string}>
     */
    public function feed(string $bytes): array
    {
        $out = [];
        $this->buffer .= $bytes;

        while ($this->buffer !== '') {
            $c = $this->buffer[0];

            if ($c === self::ENQ) {
                $this->reset();
                $out[] = ['type' => 'reply', 'data' => self::ACK];
                $this->buffer = substr($this->buffer, 1);
            } elseif ($c === self::EOT) {
                $this->buffer = substr($this->buffer, 1);
                if ($this->overflow) {
                    $out[] = ['type' => 'overflow'];
                } elseif ($this->message !== '') {
                    $out[] = ['type' => 'message', 'data' => $this->message];
                }
                $this->reset();
            } elseif ($c === "\x02") {
                $end = strcspn($this->buffer, "\x03\x17", 1) + 1;           // index of ETX / ETB
                $next = strpos($this->buffer, "\x02", 1);
                if ($next !== false && $next < $end) {                       // a new STX before any ETX: garbled frame, refuse and resync
                    $out[] = ['type' => 'reply', 'data' => self::NAK];
                    $this->buffer = substr($this->buffer, $next);

                    continue;
                }
                if ($end >= strlen($this->buffer) - 2) {                      // frame incomplete: wait for the rest (ETX + 2 checksum chars)
                    if (strlen($this->buffer) > 65536) {
                        $out[] = ['type' => 'reply', 'data' => self::NAK];
                        $this->buffer = '';
                    }

                    break;
                }
                $body = substr($this->buffer, 1, $end);                       // FN text ETX
                $given = strtoupper(substr($this->buffer, $end + 1, 2));
                $consume = $end + 3;
                foreach (["\r", "\n"] as $tail) {                             // CR LF after the checksum (some instruments send only one)
                    if (($this->buffer[$consume] ?? '') === $tail) {
                        $consume++;
                    }
                }
                $this->buffer = substr($this->buffer, $consume);

                $sum = 0;
                for ($i = 0, $n = strlen($body); $i < $n; $i++) {
                    $sum = ($sum + ord($body[$i])) & 0xFF;
                }
                $fn = $body[0] ?? '';
                if ($given !== sprintf('%02X', $sum) || ! ctype_digit($fn) || (int) $fn > 7) {
                    $this->badChecksums++;
                    $out[] = ['type' => 'reply', 'data' => self::NAK];

                    continue;
                }
                $out[] = ['type' => 'reply', 'data' => self::ACK];
                if ($this->lastFrame === (int) $fn && $this->message !== '') {
                    continue; // retransmission of a frame we already have
                }
                $this->lastFrame = (int) $fn;
                $text = substr($body, 1, -1);
                if (strlen($this->message) + strlen($text) > $this->maxBytes) {
                    $this->overflow = true;
                    $this->message = '';
                } elseif (! $this->overflow) {
                    $this->message .= $text;
                }
            } else {
                $this->buffer = substr($this->buffer, 1); // noise outside a frame
            }
        }

        return $out;
    }

    public function reset(): void
    {
        $this->message = '';
        $this->lastFrame = null;
        $this->overflow = false;
    }

    /** Build a frame (used by tests and by simulators): <STX><FN>text<ETX><checksum><CR><LF>. */
    public static function frame(int $number, string $text, bool $last = true): string
    {
        $body = ($number % 8).$text.($last ? "\x03" : "\x17");
        $sum = 0;
        for ($i = 0, $n = strlen($body); $i < $n; $i++) {
            $sum = ($sum + ord($body[$i])) & 0xFF;
        }

        return "\x02".$body.sprintf('%02X', $sum)."\r\n";
    }
}
