<?php

namespace App\Support\Qr;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Encoder\QrCode;
use BaconQrCode\Renderer\Color\Rgb;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\Fill;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use InvalidArgumentException;

/**
 * The one place that turns a URL into a printable QR code (bacon/bacon-qr-code, pure PHP, no extension needed).
 *
 * Output is a vector SVG (every module is an exact rectangle, so it stays crisp at any print resolution) with a quiet zone of
 * 4 modules (the QR specification minimum). Error correction is Q (25 %).
 *
 * Module size is a whole number of 1/600-inch printer dots (default 12 dots = 0.508 mm = 1/50 inch). That is also a whole number of
 * pixels at 600, 300 and 150 dpi, so a laser printer or a scanner never has to split a module across pixels. If Q would need more
 * than `max_mm` at that size (long URLs), the encoder first tries M (15 %), then lets the module shrink (never below `min_dots`).
 */
class QrRenderer
{
    public const QUIET_MODULES = 4;

    /** printer dot at 600 dpi, in millimetres */
    public const DOT_MM = 25.4 / 600;

    /** @var array{ecc: string, module_dots: int, min_dots: int, max_mm: float} */
    private array $opts;

    /** @param array<string, mixed> $options */
    public function __construct(array $options = [])
    {
        $o = $options + (array) config('reports.qr', []);
        $this->opts = [
            'ecc' => strtoupper((string) ($o['ecc'] ?? 'Q')),
            'module_dots' => max(6, (int) ($o['module_dots'] ?? 12)),
            'min_dots' => max(5, (int) ($o['min_dots'] ?? 10)),
            'max_mm' => (float) ($o['max_mm'] ?? 25),
        ];
    }

    public function make(string $text): QrImage
    {
        if ($text === '' || strlen($text) > 600 || preg_match('/[^\x20-\x7E]/', $text) === 1) {
            throw new InvalidArgumentException('QR payload must be 1-600 printable ASCII characters (URLs are percent-encoded).');
        }

        $level = $this->level($this->opts['ecc']);
        [$code, $symbol, $dots] = $this->fit($text, $level);

        // Q does not fit at a comfortable module size: M with bigger modules scans better than Q with tiny ones.
        if ($dots < $this->opts['module_dots'] && $level !== ErrorCorrectionLevel::M()) {
            [$mCode, $mSymbol, $mDots] = $this->fit($text, ErrorCorrectionLevel::M());

            if ($mDots > $dots) {
                $level = ErrorCorrectionLevel::M();
                [$code, $symbol, $dots] = [$mCode, $mSymbol, $mDots];
            }
        }

        $total = $symbol + 2 * self::QUIET_MODULES;
        $mm = $total * $dots * self::DOT_MM;

        $style = new RendererStyle($total * 8, self::QUIET_MODULES, null, null, Fill::uniformColor(new Rgb(255, 255, 255), new Rgb(0, 0, 0)));
        $svg = (new Writer(new ImageRenderer($style, new SvgImageBackEnd)))->writeString($text, Encoder::DEFAULT_BYTE_MODE_ENCODING, $level);

        return new QrImage($svg, $symbol, $total, $mm, $this->name($level), $code->getVersion()->getVersionNumber());
    }

    /** @return array{0: QrCode, 1: int, 2: int} encoded symbol, modules per side, dots per module */
    private function fit(string $text, ErrorCorrectionLevel $level): array
    {
        $code = Encoder::encode($text, $level, Encoder::DEFAULT_BYTE_MODE_ENCODING);
        $symbol = $code->getMatrix()->getWidth();
        $total = $symbol + 2 * self::QUIET_MODULES;
        $dots = (int) floor($this->opts['max_mm'] / ($total * self::DOT_MM));

        $dots = max($this->opts['min_dots'], min($this->opts['module_dots'], $dots));

        // an even dot count is also a whole number of pixels at 300 dpi (and 150 dpi when a multiple of 4)
        return [$code, $symbol, $dots - ($dots % 2)];
    }

    private function level(string $ecc): ErrorCorrectionLevel
    {
        return match ($ecc) {
            'L' => ErrorCorrectionLevel::L(), 'M' => ErrorCorrectionLevel::M(), 'H' => ErrorCorrectionLevel::H(), default => ErrorCorrectionLevel::Q(),
        };
    }

    private function name(ErrorCorrectionLevel $level): string
    {
        return $level === ErrorCorrectionLevel::M() ? 'M' : ($level === ErrorCorrectionLevel::H() ? 'H' : ($level === ErrorCorrectionLevel::L() ? 'L' : 'Q'));
    }
}
