<?php

namespace Tests\Feature\Reports;

use App\Services\Reports\Pdf\Text;
use App\Services\Reports\Print\DocumentPrinter;
use App\Services\Reports\Print\PrintableTable;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** Page breaks and long texts on paper: no title alone at the foot of a page, no table cut in two, no paper wasted for one small box, one label per tube. */
class ReportPageFlowTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    /** @return list<string> text of every page */
    private function pages(string $pdf): array
    {
        return array_slice(explode("\f", $this->pdfText($pdf)), 0, -1);
    }

    private function filler(int $rows): array
    {
        $s = SampleReports::make('lft')['sections'][0];
        $s['title'] = 'FILLER';
        $s['notes'] = [];
        $s['rows'] = array_map(fn (int $i) => ['name' => 'Row '.$i] + $s['rows'][0], range(1, $rows));

        return $s;
    }

    public function test_a_title_is_never_alone_and_a_culture_table_is_never_split(): void
    {
        // the second test starts at every height near the foot of the page
        foreach (range(20, 38, 3) as $rows) {
            foreach (['urine' => ['URINE ROUTINE EXAMINATION', 'Pale yellow'], 'culture' => ['Amoxicillin', 'Amikacin'], 'lipid' => ['NLA 2014', 'Borderline']] as $kind => [$first, $second]) {
                $doc = SampleReports::make($kind);
                array_unshift($doc['sections'], $this->filler($rows));

                foreach ($this->pages(app(ReportRenderer::class)->render($doc, SampleReports::style())['pdf']) as $n => $page) {
                    $this->assertNotSame('', trim($page));
                    $this->assertSame(str_contains($page, $first), str_contains($page, $second), "{$kind} after {$rows} rows, page ".($n + 1));
                }
            }
        }
    }

    public function test_the_end_of_a_narrative_report_keeps_text_on_the_page_with_the_signatures(): void
    {
        foreach (range(4, 16, 2) as $n) {
            $doc = SampleReports::make('ultrasound');
            $doc['sections'][0]['images'] = [];
            $doc['sections'][0]['blocks'] = array_slice(array_merge($doc['sections'][0]['blocks'], $doc['sections'][0]['blocks']), 0, $n);
            $pages = $this->pages(app(ReportRenderer::class)->render($doc, SampleReports::style())['pdf']);
            $last = (string) end($pages);

            $this->assertStringContainsString('Dr. Farhan Ahmed', $last);
            $this->assertMatchesRegularExpression('/Impression|Recommendation/', $last, "{$n} blocks");
        }
    }

    public function test_an_urdu_note_with_english_in_it_is_ordered_from_the_right(): void
    {
        $this->assertTrue(Text::mostlyUrdu('ہیموگلوبن کم ہے۔ (Hb low)'));
        $this->assertFalse(Text::mostlyUrdu('Haemoglobin is low (کم)'));
        $this->assertFalse(Text::mostlyUrdu('Normal'));
    }

    public function test_one_tube_prints_one_label_whatever_the_length_of_the_names(): void
    {
        $label = ['barcode' => 'SMAIN260000001', 'patient' => 'Ayesha Khan', 'mrn' => 'MRN-0001234', 'order_no' => 'ORD-26-000123', 'sample_type' => 'EDTA', 'collected' => '17-Dec 09:40'];
        $long = ['barcode' => 'MAIN-26-00001234-02', 'patient' => 'Muhammad Abdur Rehman Khan Durrani', 'order_no' => 'JHR-ORD-26-000123', 'sample_type' => 'Sodium Fluoride / Oxalate'] + $label;
        $out = app(DocumentPrinter::class)->labels([$label, $long, $label]);

        $this->assertSame(3, $out['pages']);
        $this->assertSame(3, $this->pdfPages($out['pdf']));
        $this->assertStringContainsString('MAIN-26-00001234-02', $this->pdfText($out['pdf']));
    }

    public function test_the_login_box_does_not_cost_an_a5_invoice_a_second_page(): void
    {
        $item = ['description' => 'Complete Blood Count', 'qty' => 1, 'unit_price' => 800, 'discount' => 0, 'total' => 800];
        $data = fn (int $n, string $turn) => [
            'lab' => ['name' => 'Sample Laboratory', 'address' => 'Lahore', 'phone' => '042-0'], 'look' => ['orientation' => $turn], 'invoice_no' => 'INV-1', 'date' => '25-Dec-2026', 'patient' => ['name' => 'Ayesha Khan', 'mrn' => 'MRN-1'],
            'items' => array_fill(0, $n, $item), 'subtotal' => $n * 800, 'discount' => 0, 'total' => $n * 800, 'paid' => 0, 'balance' => $n * 800,
            'portal' => ['url' => 'https://lab.example/portal/login', 'login' => 'MRN-1', 'state' => 'temp', 'password' => 'K7mPq2Xz', 'expires_at' => '08-Jan-2027'],
        ];

        foreach ([[2, 'landscape'], [7, 'portrait']] as [$n, $turn]) {
            $out = app(DocumentPrinter::class)->invoice($data($n, $turn), 'a5');
            $this->assertSame(1, $out['pages'], $turn);
            $this->assertStringContainsString('K7mPq2Xz', $this->pdfText($out['pdf']));
        }
    }

    public function test_a_list_prints_whole_order_numbers_and_does_not_count_its_total_line(): void
    {
        $columns = array_map(fn (int $i) => ['key' => 'c'.$i, 'label' => 'Column '.$i], range(1, 14));
        $row = array_fill_keys(array_column($columns, 'key'), 'x');
        $rows = [['c2' => 'MAIN-ORD-26-000001'] + $row, ['c2' => 'MAIN-ORD-26-000002'] + $row, ['c1' => 'Total', 'c14' => '12.00']];
        $text = $this->pdfText(app(PrintableTable::class)->render('Orders', [], $columns, $rows)['pdf']);

        $this->assertStringContainsString('MAIN-ORD-26-000002', $text, 'not broken over two lines');
        $this->assertStringContainsString('2 row(s)', $text);
    }
}
