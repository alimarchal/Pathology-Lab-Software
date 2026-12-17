<?php

namespace App\Services\Reports;

use App\Services\Reports\Pdf\PdfFactory;
use App\Support\Qr\QrImage;
use App\Support\Qr\QrRenderer;
use Illuminate\Support\Str;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * Report document -> A4 PDF bytes. Pure function of (document array, style array): it never touches the database, so the same engine
 * renders real reports, branding previews and the sample PDFs. See BrandingResolver for $style and ReportDataBuilder for $doc.
 *
 * Page geometry (A4, all content >= 10 mm from every edge so a laser printer never clips it):
 *   full      : page 1 = letterhead (logo, name, address, accent bars); pages 2+ = one-line patient strip.
 *   compact   : page 1 = slim letterhead; pages 2+ as above.
 *   blank_preprinted : nothing printed in the header/footer area (reserved_*_mm stay blank for pre-printed paper);
 *                      a patient strip, the QR and page numbers sit just inside the reserved area.
 */
class ReportRenderer
{
    private const SIGNATURE_BLOCK_MM = 29;

    private const END_BLOCK_MM = 8;

    public function __construct(private readonly PdfFactory $factory, private readonly QrRenderer $qr) {}

    /**
     * @param  array<string, mixed>  $doc
     * @param  array<string, mixed>  $b
     * @return array{pdf: string, pages: int}
     */
    public function render(array $doc, array $b): array
    {
        $qr = $this->qr($doc, $b);
        $geo = $this->geometry($b, $qr);
        $mpdf = $this->factory->make([
            'margin_top' => $geo['top_first'], 'margin_bottom' => $geo['bottom'], 'margin_header' => $geo['header'], 'margin_footer' => $geo['footer'],
            'default_font' => $b['font'], 'default_font_size' => $b['font_size'],
        ]);

        // The footer (QR + text + band) decides how much room it needs: body text can never run underneath it.
        $mpdf->setAutoBottomMargin = 'stretch';
        $mpdf->autoMarginPadding = 2;

        $mpdf->SetTitle('Report '.($doc['meta']['report_no'] ?? ''));
        $mpdf->SetAuthor((string) ($b['lab_name'] ?? ''));
        $mpdf->SetSubject('Laboratory report');
        $mpdf->SetKeywords(($doc['meta']['report_no'] ?? '').' v'.($doc['meta']['version'] ?? 1));

        $tmpImage = $this->watermarks($mpdf, $doc, $b);

        $css = view('reports.pdf.style', [
            'b' => $b, 'marginTopFirst' => $geo['top_first'], 'marginTopCont' => $geo['top_cont'], 'marginBottom' => $geo['bottom'],
            'marginHeader' => $geo['header'], 'marginFooter' => $geo['footer'],
        ])->render();

        $html = view('reports.pdf.document', [
            'doc' => $doc, 'b' => $b, 'css' => $css, 'qr' => $qr, 'headerHeight' => $geo['image_header_h'],
        ])->render();

        $mpdf->WriteHTML($html, HTMLParserMode::DEFAULT_MODE);

        // "End of Report" flows after the last row; the signature block is pinned to the bottom of the LAST page.
        $trigger = $mpdf->PageBreakTrigger;
        $need = self::END_BLOCK_MM + self::SIGNATURE_BLOCK_MM + 3;

        if ($mpdf->y + $need > $trigger) {
            $mpdf->AddPage();
        }

        $mpdf->WriteHTML(view('reports.pdf.end', ['doc' => $doc, 'b' => $b])->render(), HTMLParserMode::HTML_BODY);

        if (($doc['signers'] ?? []) !== []) {
            $sig = view('reports.pdf.signatures', ['doc' => $doc, 'b' => $b])->render();
            $mpdf->WriteFixedPosHTML($sig, 10, $trigger - self::SIGNATURE_BLOCK_MM, 190, self::SIGNATURE_BLOCK_MM, 'visible');
        }

        $pages = $mpdf->page;
        $pdf = $mpdf->Output('', Destination::STRING_RETURN);

        if ($tmpImage !== null) {
            @unlink($tmpImage);
        }

        return ['pdf' => $pdf, 'pages' => $pages];
    }

    private function qr(array $doc, array $b): ?QrImage
    {
        $url = $doc['meta']['verify_url'] ?? null;

        return ($b['show_qr'] ?? false) && is_string($url) && $url !== '' ? $this->qr->make($url) : null;
    }

    /** @return array{header: float, top_first: float, top_cont: float, bottom: float, footer: float, image_header_h: float} */
    private function geometry(array $b, ?QrImage $qr = null): array
    {
        $mode = $b['letterhead_mode'];
        $qrMm = $qr?->sizeMm ?? 0.0;

        if ($mode === 'blank_preprinted') {
            return [
                'header' => (float) $b['reserved_top_mm'], 'top_first' => (float) $b['reserved_top_mm'], 'top_cont' => $b['reserved_top_mm'] + 12.0,
                'bottom' => $b['reserved_bottom_mm'] + max(20.0, $qrMm + 3.0), 'footer' => (float) $b['reserved_bottom_mm'], 'image_header_h' => 0.0,
            ];
        }

        $min = match ($b['header_style'] ?? 'classic') {
            'centered' => 38.0, 'plain' => 30.0, default => 32.0
        };
        $top = $mode === 'compact' ? 26.0 : max($min, (float) $b['reserved_top_mm']);

        return [
            'header' => 10.0, 'top_first' => $top, 'top_cont' => 24.0,
            'bottom' => max(34.0, (float) $b['reserved_bottom_mm'], 10.0 + $qrMm + 3.0), 'footer' => 10.0, 'image_header_h' => $top - 10.0 - 2.0,
        ];
    }

    /** Sets the text/image watermark; returns the temp image path to delete after output. */
    private function watermarks(Mpdf $mpdf, array $doc, array $b): ?string
    {
        $state = $doc['meta']['watermark'] ?? null;
        $text = $state ?: ($b['watermark_text'] ?: null);

        if ($text) {
            $mpdf->SetWatermarkText((string) $text, $state ? 0.11 : max(0.03, min(0.3, (float) $b['watermark_opacity'])));
            $mpdf->showWatermarkText = true;
            $mpdf->watermark_font = $b['font'] === 'dejavuserif' ? 'dejavuserif' : PdfFactory::FONT_SANS;
        }

        if (! empty($b['watermark_logo']) && preg_match('#^data:image/(png|jpeg);base64,(.+)$#', $b['watermark_logo'], $m)) {
            $path = rtrim((string) config('reports.temp_dir'), '/').'/wm_'.Str::random(16).'.'.($m[1] === 'png' ? 'png' : 'jpg');
            file_put_contents($path, base64_decode($m[2]));
            $mpdf->SetWatermarkImage($path, max(0.03, min(0.3, (float) $b['watermark_opacity'])), [55, 55], 'P');
            $mpdf->showWatermarkImage = true;

            return $path;
        }

        return null;
    }
}
