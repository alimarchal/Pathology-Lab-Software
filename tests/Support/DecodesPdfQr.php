<?php

namespace Tests\Support;

/** Rasterises page 1 of a PDF (the QR is vector, so pdfimages sees nothing) and decodes every QR on it with zbarimg. */
trait DecodesPdfQr
{
    /** @return list<string> */
    protected function qrPayloads(string $pdf, int $page = 1): array
    {
        $base = tempnam(sys_get_temp_dir(), 'qr');
        file_put_contents($base.'.pdf', $pdf);
        shell_exec('pdftoppm -r 300 -png -f '.$page.' -l '.$page.' '.escapeshellarg($base.'.pdf').' '.escapeshellarg($base).' 2>/dev/null');
        $out = [];

        foreach (glob($base.'-*.png') ?: [] as $png) {
            foreach (explode("\n", trim((string) shell_exec('zbarimg --quiet --raw -Sdisable -Sqrcode.enable '.escapeshellarg($png).' 2>/dev/null'))) as $line) {
                if ($line !== '') {
                    $out[] = $line;
                }
            }
            @unlink($png);
        }

        @unlink($base.'.pdf');
        @unlink($base);

        return $out;
    }
}
