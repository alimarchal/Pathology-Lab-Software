<?php

namespace App\Services\Analyzer\Listener;

/**
 * HL7 v2 MLLP (minimal lower layer protocol): <VT> message <FS><CR>. Stateful per connection; bytes outside a frame are discarded, an oversized
 * frame is dropped (and reported) instead of buffered without limit.
 */
final class MllpFramer
{
    public const VT = "\x0b";

    public const FS = "\x1c";

    private string $buffer = '';

    private bool $inFrame = false;

    public function __construct(private readonly int $maxBytes) {}

    /**
     * @return list<array{type: 'message'|'overflow', data?: string}>
     */
    public function feed(string $bytes): array
    {
        $out = [];
        $this->buffer .= $bytes;

        while ($this->buffer !== '') {
            if (! $this->inFrame) {
                $start = strpos($this->buffer, self::VT);
                if ($start === false) {
                    $this->buffer = ''; // line noise between frames

                    break;
                }
                $this->buffer = substr($this->buffer, $start + 1);
                $this->inFrame = true;
            }

            $end = strpos($this->buffer, self::FS);
            if ($end === false) {
                if (strlen($this->buffer) > $this->maxBytes) {
                    $out[] = ['type' => 'overflow'];
                    $this->buffer = '';
                    $this->inFrame = false;
                }

                break;
            }

            $data = substr($this->buffer, 0, $end);
            $rest = substr($this->buffer, $end + 1);
            $this->buffer = ltrim($rest, "\r"); // the CR after FS closes the frame
            $this->inFrame = false;
            $out[] = strlen($data) > $this->maxBytes ? ['type' => 'overflow'] : ['type' => 'message', 'data' => $data];
        }

        return $out;
    }

    public static function frame(string $message): string
    {
        return self::VT.$message.self::FS."\r";
    }

    /** Application-level ACK / NAK for an ORU message. $code: AA accepted, AE error (retry), AR rejected (do not retry). */
    public static function ack(string $incoming, string $code, ?string $text = null): string
    {
        $incoming = ltrim($incoming, "\r\n \xEF\xBB\xBF");
        $field = $incoming[3] ?? '|';
        $msh = explode($field, strtok($incoming, "\r\n") ?: '');
        $clean = fn (?string $v) => preg_replace('/[\x00-\x1f|^~\\\\&]/', '', (string) $v) ?? '';
        $controlId = $clean($msh[9] ?? '');
        $text = $text === null ? '' : '|'.$clean(mb_substr($text, 0, 80));

        return 'MSH|^~\\&|LIS|LAB|'.$clean($msh[2] ?? '').'|'.$clean($msh[3] ?? '').'|'.date('YmdHis').'||ACK^R01|A'.bin2hex(random_bytes(4)).'|P|2.5'."\r".'MSA|'.$code.'|'.$controlId.$text."\r";
    }
}
