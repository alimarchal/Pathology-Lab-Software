<?php

namespace App\Console\Commands;

use App\Models\Platform\BrandingProfile;
use App\Services\Reports\Print\DocumentPrinter;
use App\Services\Reports\Print\PrintableTable;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use Illuminate\Console\Command;

/** Writes sample PDFs (+ PNG previews through pdftoppm when it is installed) built from SYNTHETIC data only: docs and letterhead demos. */
class ReportSamplesCommand extends Command
{
    protected $signature = 'lab:reports:samples {--dir=docs/screenshots/reports : output folder (relative to the project, or absolute)} {--presets : also write every layout preset x every document type under presets/<preset>/} {--only-presets : write only the preset gallery}';

    protected $description = 'Render sample report PDFs and PNG previews from synthetic data (no database needed)';

    public function handle(ReportRenderer $renderer, DocumentPrinter $printer, PrintableTable $table): int
    {
        $given = (string) $this->option('dir');
        $dir = str_starts_with($given, '/') ? $given : base_path($given);
        @mkdir($dir, 0775, true);
        $logo = $this->logo('#0B5FA5', 'SD');

        if ($this->option('presets') || $this->option('only-presets')) {
            $this->presetGallery($renderer, $dir.'/presets', $logo);

            if ($this->option('only-presets')) {
                return self::SUCCESS;
            }
        }

        $reports = [
            'sample-cbc' => ['cbc', ['logo' => $logo, 'accent' => '#0B5FA5', 'header_style' => 'classic']],
            'sample-lft' => ['lft', ['logo' => $logo, 'accent' => '#117A65', 'header_style' => 'band', 'footer_style' => 'band']],
            'sample-ultrasound' => ['ultrasound', ['logo' => $logo, 'accent' => '#6C3483', 'header_style' => 'centered']],
            'sample-urine' => ['urine', ['logo' => $logo, 'accent' => '#B9770E', 'header_style' => 'plain']],
            'sample-histopathology-amended' => ['histopathology', ['logo' => $logo, 'accent' => '#1F618D'], ['watermark' => 'AMENDED', 'version' => 2, 'amendment_reason' => 'Typing error corrected']],
            'sample-semen' => ['semen', ['logo' => $logo, 'accent' => '#0B5FA5', 'letterhead_mode' => 'compact']],
            'sample-cbc-preprinted' => ['cbc', ['letterhead_mode' => 'blank_preprinted', 'reserved_top_mm' => 40, 'reserved_bottom_mm' => 25]],
            'sample-cbc-preliminary' => ['cbc', ['logo' => $logo], ['watermark' => 'PRELIMINARY']],
            'sample-cbc-ai' => ['cbc', ['logo' => $logo, 'accent' => '#0B5FA5']],
            'sample-cbc-ai-english-only' => ['cbc', ['logo' => $logo, 'accent' => '#0B5FA5']],
            'sample-urdu' => ['histopathology', ['lab_name' => 'شفا ڈائیگناسٹک لیبارٹری', 'tagline' => 'درست | قابل اعتماد | فوری', 'accent' => '#117A65'], ['_patient' => 'عائشہ خان (Ayesha Khan)']],
        ];

        foreach ($reports as $name => $def) {
            [$kind, $style] = $def;
            $meta = $def[2] ?? [];
            $doc = SampleReports::make($kind, array_diff_key($meta, ['_patient' => 1]));

            if (str_contains($name, '-ai')) {
                $doc = SampleReports::withAi($doc, ! str_contains($name, 'english-only'));
            }

            if (isset($meta['_patient'])) {
                $doc['patient']['name'] = $meta['_patient'];
            }

            $out = $renderer->render($doc, SampleReports::style($style));
            $this->write($dir, $name, $out['pdf']);
            $this->line("{$name}.pdf ({$out['pages']} page(s))");
        }

        $long = $renderer->render(SampleReports::make('long'), SampleReports::style(['logo' => $logo]));
        $this->write($dir, 'sample-3-page-report', $long['pdf'], png: false);
        $this->write($dir, 'sample-culture', $renderer->render(SampleReports::make('culture'), SampleReports::style(['logo' => $logo]))['pdf'], png: false);

        $this->write($dir, 'sample-receipt-80mm', $printer->receipt([
            'lab' => ['name' => 'Sample Diagnostic Laboratory', 'address' => '12 Jinnah Avenue, Islamabad', 'phone' => '051-1234567'], 'receipt_no' => 'RC-000045', 'date' => '17-Dec-2026 10:15',
            'order_no' => 'ORD-26-000123', 'patient' => 'Ayesha Khan', 'items' => [['name' => 'Complete Blood Count', 'amount' => 800], ['name' => 'Liver Function Test', 'amount' => 1400]],
            'subtotal' => 2200, 'discount' => 200, 'total' => 2000, 'paid' => 1000, 'balance' => 1000, 'method' => 'cash', 'cashier' => 'Sara',
        ])['pdf']);

        $this->write($dir, 'sample-invoice-a4', $printer->invoice([
            'lab' => ['name' => 'Sample Diagnostic Laboratory', 'address' => "12 Jinnah Avenue\nIslamabad", 'phone' => '051-1234567', 'tax_no' => 'NTN 1234567-8'], 'invoice_no' => 'INV-26-000456',
            'date' => '17-Dec-2026', 'due_date' => '24-Dec-2026', 'status' => 'issued', 'patient' => ['name' => 'Ayesha Khan', 'mrn' => 'MRN-0001234', 'phone' => '0300-1234567'],
            'items' => [['description' => 'Complete Blood Count', 'qty' => 1, 'unit_price' => 800, 'discount' => 0, 'total' => 800], ['description' => 'Liver Function Test', 'qty' => 1, 'unit_price' => 1400, 'discount' => 200, 'total' => 1200]],
            'subtotal' => 2200, 'discount' => 200, 'tax' => 0, 'total' => 2000, 'paid' => 1000, 'balance' => 1000, 'notes' => 'Reports are released after payment.', 'accent' => '#0B5FA5',
        ])['pdf']);

        $this->write($dir, 'sample-sample-label', $printer->labels([['barcode' => 'S0000012345', 'patient' => 'Ayesha Khan', 'mrn' => 'MRN-0001234', 'order_no' => 'ORD-26-000123', 'sample_type' => 'EDTA', 'collected' => '17-Dec 09:40']])['pdf']);

        $rows = [];
        foreach (range(1, 60) as $n) {
            $rows[] = ['order' => 'ORD-26-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT), 'patient' => "Patient {$n}", 'tests' => 'CBC, LFT', 'status' => $n % 4 === 0 ? 'pending' : 'completed', 'total' => 2000 + $n * 10];
        }
        $this->write($dir, 'sample-printable-table', $table->render('Orders', ['Date' => '01-Dec-2026 to 17-Dec-2026', 'Status' => 'all'], [
            ['key' => 'order', 'label' => 'Order', 'width' => 2], ['key' => 'patient', 'label' => 'Patient', 'width' => 3], ['key' => 'tests', 'label' => 'Tests', 'width' => 3],
            ['key' => 'status', 'label' => 'Status'], ['key' => 'total', 'label' => 'Total', 'align' => 'right'],
        ], $rows, ['lab_name' => 'Sample Diagnostic Laboratory'])['pdf'], png: false);

        $this->info('Written to '.$dir);

        return self::SUCCESS;
    }

    private function write(string $dir, string $name, string $pdf, bool $png = true): void
    {
        file_put_contents("{$dir}/{$name}.pdf", $pdf);

        if ($png && trim((string) shell_exec('command -v pdftoppm')) !== '') {
            shell_exec('pdftoppm -r 110 -png -f 1 -l 1 -singlefile '.escapeshellarg("{$dir}/{$name}.pdf").' '.escapeshellarg("{$dir}/{$name}"));
        }
    }

    /**
     * Every preset x every document type: <dir>/<preset>/<doc>.pdf, <doc>-<page>.png (colour) and grey/<doc>-<page>.png (greyscale, what a
     * black-and-white laser printer produces). Synthetic data only.
     */
    private function presetGallery(ReportRenderer $renderer, string $dir, string $logo): void
    {
        $accent = ['classic' => '#0B5FA5', 'modern' => '#0F7B6C', 'compact' => '#33414E'];

        foreach (BrandingProfile::PRESETS as $preset) {
            @mkdir("{$dir}/{$preset}/grey", 0775, true);
            $base = ['preset' => $preset, 'logo' => $logo, 'accent' => $accent[$preset]];

            foreach ($this->galleryDocs() as $name => $def) {
                $style = $base + ($def['style'] ?? []);
                $style += ['show_trend' => (bool) ($def['history'] ?? false)];
                $docs = $def['docs'] ?? [[$def['kind'], $def['meta'] ?? []]];

                foreach ($docs as $i => [$kind, $meta]) {
                    $doc = SampleReports::make($kind, $meta, (bool) ($def['history'] ?? false), (bool) ($def['images'] ?? false));

                    if (isset($def['mutate'])) {
                        $doc = ($def['mutate'])($doc);
                    }

                    if (! empty($def['ai'])) {
                        $doc = SampleReports::withAi($doc, $def['ai'] === 'both');
                    }

                    $file = count($docs) > 1 ? "{$name}-".($i + 1) : $name;
                    $out = $renderer->render($doc, SampleReports::style($style));
                    file_put_contents("{$dir}/{$preset}/{$file}.pdf", $out['pdf']);

                    if (trim((string) shell_exec('command -v pdftoppm')) !== '') {
                        shell_exec('pdftoppm -r 110 -png '.escapeshellarg("{$dir}/{$preset}/{$file}.pdf").' '.escapeshellarg("{$dir}/{$preset}/{$file}"));
                        shell_exec('pdftoppm -r 110 -gray -png '.escapeshellarg("{$dir}/{$preset}/{$file}.pdf").' '.escapeshellarg("{$dir}/{$preset}/grey/{$file}"));
                    }

                    $this->line("{$preset}/{$file}.pdf ({$out['pages']} page(s))");
                }
            }
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function galleryDocs(): array
    {
        $urduNote = 'ہیموگلوبن کم ہے اور سرخ خلیے چھوٹے ہیں؛ فیریٹن اور آئرن سٹڈیز کروانے کا مشورہ ہے۔ (Hb low, microcytic picture)';

        return [
            'cbc-first-visit' => ['kind' => 'cbc'],
            'cbc-repeat-visit-trend' => ['kind' => 'cbc', 'history' => true],
            'cbc-with-histograms' => ['kind' => 'cbc', 'images' => true],
            'lft' => ['kind' => 'lft'],
            'lft-repeat-visit-trend' => ['kind' => 'lft', 'history' => true],
            'lipid' => ['kind' => 'lipid'],
            'urine' => ['kind' => 'urine'],
            'stool' => ['kind' => 'stool'],
            'semen' => ['kind' => 'semen'],
            'culture-sensitivity' => ['kind' => 'culture'],
            'ultrasound-images' => ['kind' => 'ultrasound'],
            'xray' => ['kind' => 'xray'],
            'ecg' => ['kind' => 'ecg'],
            'histopathology-amended' => ['kind' => 'histopathology', 'meta' => ['watermark' => 'AMENDED', 'version' => 2, 'amendment_reason' => 'Typing error corrected']],
            'urdu' => ['kind' => 'cbc', 'style' => ['lab_name' => 'شفا ڈائیگناسٹک لیبارٹری', 'tagline' => 'درست | قابل اعتماد | فوری'], 'mutate' => function (array $d) use ($urduNote): array {
                $d['patient']['name'] = 'عائشہ خان (Ayesha Khan)';
                $d['sections'][0]['notes'] = [['label' => 'Comments', 'body' => $urduNote]];

                return $d;
            }],
            'cbc-ai-bilingual' => ['kind' => 'cbc', 'ai' => 'both'],
            'cbc-ai-english-only' => ['kind' => 'cbc', 'ai' => 'en'],
            'cbc-preprinted-paper' => ['kind' => 'cbc', 'style' => ['letterhead_mode' => 'blank_preprinted', 'reserved_top_mm' => 40, 'reserved_bottom_mm' => 25]],
            'cbc-repeat-preprinted-paper' => ['kind' => 'cbc', 'history' => true, 'style' => ['letterhead_mode' => 'blank_preprinted', 'reserved_top_mm' => 40, 'reserved_bottom_mm' => 25]],
            'split-bundle' => ['docs' => [['cbc', ['report_no' => 'MAIN-ORD-26-000123-HEM', 'group_label' => 'Hematology']], ['ultrasound', ['report_no' => 'MAIN-ORD-26-000123-RAD', 'group_label' => 'Radiology & Imaging']], ['histopathology', ['report_no' => 'MAIN-ORD-26-000123-HIS', 'group_label' => 'Histopathology']]]],
            'long-multipage' => ['kind' => 'long'],
            'long-multipage-trend' => ['kind' => 'long', 'history' => true],
            'long-lab-name-header' => ['kind' => 'lft', 'style' => ['lab_name' => 'Al-Shifa International Diagnostic and Research Laboratory (Private) Limited']],
        ];
    }

    /** A made-up logo (coloured badge + initials) so the samples never use anybody's trademark. */
    private function logo(string $hex, string $text): string
    {
        $im = imagecreatetruecolor(300, 100);
        imagealphablending($im, false);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 255, 255, 255, 127));
        imagesavealpha($im, true);
        [$r, $g, $b] = [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
        imagefilledellipse($im, 50, 50, 90, 90, imagecolorallocate($im, $r, $g, $b));
        imagestring($im, 5, 38, 42, $text, imagecolorallocate($im, 255, 255, 255));
        imagestring($im, 4, 110, 30, 'SAMPLE', imagecolorallocate($im, $r, $g, $b));
        imagestring($im, 3, 110, 52, 'DIAGNOSTICS', imagecolorallocate($im, 90, 90, 90));
        ob_start();
        imagepng($im);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }
}
