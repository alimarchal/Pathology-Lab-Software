<?php

namespace Tests\Feature\Reports;

use App\Services\Reports\Print\DocumentPrinter;
use Tests\TestCase;

/**
 * Regression (persona pass): the 50 x 25 mm tube label printed its Code 128 almost edge to edge, so the quiet zone was ~1 mm and a real
 * barcode scanner (zbar here) could not read it. The label must stay scannable for a realistic 14-character sample barcode.
 */
class SampleLabelScanTest extends TestCase
{
    private function tool(string $name): bool
    {
        return trim((string) shell_exec('command -v '.escapeshellarg($name).' 2>/dev/null')) !== '';
    }

    public function test_label_barcode_is_decodable_with_its_quiet_zone(): void
    {
        if (! $this->tool('pdftoppm') || ! $this->tool('zbarimg')) {
            $this->markTestSkipped('pdftoppm (poppler) and zbarimg (zbar-tools) are needed to scan the label; not installed here.');
        }

        $labels = array_map(fn (string $code) => ['barcode' => $code, 'patient' => 'Bilal Ahmed', 'mrn' => 'MRN-0000002', 'order_no' => 'M01-ORD-26-000011', 'sample_type' => 'WB'], ['SMB01260000013', 'SMB01260000014']);
        $r = app(DocumentPrinter::class)->labels($labels);
        $this->assertSame(2, $r['pages']);

        $dir = sys_get_temp_dir().'/label-scan-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/l.pdf", $r['pdf']);
        shell_exec('pdftoppm -png -r 250 '.escapeshellarg("{$dir}/l.pdf").' '.escapeshellarg("{$dir}/p"));

        $decoded = [];
        foreach (glob("{$dir}/p-*.png") as $png) {
            $decoded[] = trim((string) shell_exec('zbarimg --quiet --raw '.escapeshellarg($png).' 2>/dev/null'));
        }
        array_map('unlink', array_merge(glob("{$dir}/*") ?: []));
        rmdir($dir);

        $this->assertSame(['SMB01260000013', 'SMB01260000014'], $decoded, 'every label page must decode to its own barcode');
    }
}
