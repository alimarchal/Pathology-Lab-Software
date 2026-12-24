<?php

namespace App\Services\Reports;

use App\Services\Reports\Pdf\HeaderFit;
use App\Services\Reports\Pdf\NastaliqText;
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
 *   full      : letterhead (logo, name, address, accent bars) on every page; patient details and QR on page 1 only.
 *   compact   : page 1 = slim letterhead; pages 2+ as above.
 *   blank_preprinted : nothing printed in the header/footer area (reserved_*_mm stay blank for pre-printed paper);
 *                      a patient strip, the QR and page numbers sit just inside the reserved area.
 */
class ReportRenderer
{
    /** clear space between the signature block and the footer line */
    private const SIGNATURE_GAP_MM = 1.0;

    /** clear space between a ready-made letterhead and the patient block */
    private const DESIGN_GAP_MM = 2.0;

    /** boxed "Online access" block (login code + temporary password + QR) */
    private const PORTAL_BLOCK_MM = 28;

    /** the same login on one line, when the box would push the end of the report to another page */
    private const PORTAL_STRIP_MM = 9;

    /** caption line with its clear space above and below */
    private const QR_CAPTION_MM = 4.2;

    public function __construct(private readonly PdfFactory $factory, private readonly QrRenderer $qr) {}

    /**
     * @param  array<string, mixed>  $doc
     * @param  array<string, mixed>  $b
     * @return array{pdf: string, pages: int}
     */
    public function render(array $doc, array $b): array
    {
        NastaliqText::$pictures = []; // a queue worker renders many reports: keep only this one's drawings
        $out = $this->renderOnce($doc, $b);

        // Orphan guard: when "End of Report" + the signatures would sit alone on a last page (no result row above them), render again with
        // the last rows of the final section moved to that page, so the signature block always has results on its page.
        foreach ([2, 4, 7] as $tail) {
            if (! $out['orphan']) {
                break;
            }

            $retry = $this->renderOnce(['_tail' => $tail] + $doc, $b);

            if (! $retry['orphan'] || $tail === 7) {
                $out = $retry;
            }
        }

        return ['pdf' => $out['pdf'], 'pages' => $out['pages']];
    }

    /**
     * @param  array<string, mixed>  $doc
     * @param  array<string, mixed>  $b
     * @return array{pdf: string, pages: int, orphan: bool}
     */
    private function renderOnce(array $doc, array $b): array
    {
        $qr = $this->qr($doc, $b);
        $geo = $this->geometry($b, $qr, $doc);
        $mpdf = $this->factory->make([
            'margin_top' => $geo['top_first'], 'margin_bottom' => $geo['bottom'], 'margin_header' => $geo['header'], 'margin_footer' => $geo['footer'],
            'default_font' => $b['font'], 'default_font_size' => $b['font_size'], 'urdu_font' => $b['urdu_font'] ?? null,
        ]);

        // The footer (QR + text + band) decides how much room it needs: body text can never run underneath it.
        if (($b['colour_mode'] ?? 'colour') === 'mono') {
            $mpdf->restrictColorSpace = 1; // DeviceGray only: a mono laser printer never receives an RGB operator
        }

        $mpdf->setAutoBottomMargin = 'stretch';
        $mpdf->autoMarginPadding = 2;

        $mpdf->SetTitle('Report '.($doc['meta']['report_no'] ?? ''));
        $mpdf->SetAuthor((string) ($b['lab_name'] ?? ''));
        $mpdf->SetSubject('Laboratory report');
        $mpdf->SetKeywords(($doc['meta']['report_no'] ?? '').' v'.($doc['meta']['version'] ?? 1));

        $tmpImage = $this->watermarks($mpdf, $doc, $b);

        if (($b['design'] ?? ReportDesigns::DEFAULT) !== ReportDesigns::DEFAULT) {
            // a ready-made template is as tall as the lab's own words make it: measure it, so the body always starts just below it
            $probe = fn (array $g) => view('reports.pdf.style', ['b' => $b, 'marginTopFirst' => $g['top_first'], 'marginTopCont' => $g['top_cont'], 'marginBottom' => $g['bottom'], 'marginHeader' => $g['header'], 'marginFooter' => $g['footer']])->render();
            $measure = $this->factory->make(['margin_top' => 10, 'margin_header' => 10, 'default_font' => $b['font'], 'default_font_size' => $b['font_size'], 'urdu_font' => $b['urdu_font'] ?? null]);
            $measure->WriteHTML($probe($geo), HTMLParserMode::HEADER_CSS);
            $height = (float) $measure->_getHtmlHeight(view('reports.pdf.header-first', ['doc' => $doc, 'b' => $b, 'qr' => $qr, 'headerHeight' => 0])->render());
            $geo['bottom'] = 16.0; // the footer grows this by itself (setAutoBottomMargin); a short one gives its room to the results
            $geo['top_first'] = $geo['top_cont'] = $geo['header'] + $height + self::DESIGN_GAP_MM;
        }

        $css = view('reports.pdf.style', [
            'b' => $b, 'marginTopFirst' => $geo['top_first'], 'marginTopCont' => $geo['top_cont'], 'marginBottom' => $geo['bottom'],
            'marginHeader' => $geo['header'], 'marginFooter' => $geo['footer'],
        ])->render();

        $html = view('reports.pdf.document', [
            'doc' => $doc, 'b' => $b, 'css' => $css, 'qr' => $qr, 'headerHeight' => $geo['image_header_h'],
        ])->render();

        $mpdf->WriteHTML($html, HTMLParserMode::DEFAULT_MODE);

        // "End of Report" flows after the last row. Normally the signature block is pinned to the bottom of the LAST page; when an AI
        // interpretation is printed, signatures flow right after it and the AI block closes the document (addendum 20: nothing in it can
        // be mistaken for part of the signed results).
        $trigger = $mpdf->PageBreakTrigger;
        $ai = $doc['ai'] ?? null;
        $portal = $doc['portal'] ?? null;
        // measured, not assumed: up to five lines per signer plus the verification line, so the block never runs into the footer
        $sig = ($doc['signers'] ?? []) === [] ? null : view('reports.pdf.signatures', ['doc' => $doc, 'b' => $b])->render();
        $sigH = $sig === null ? 0.0 : (float) $mpdf->_getHtmlHeight($sig) + self::SIGNATURE_GAP_MM;
        $end = view('reports.pdf.end', ['doc' => $doc, 'b' => $b])->render();
        $core = (float) $mpdf->_getHtmlHeight($end) + $sigH + 1 + ($ai !== null ? 4.0 : 0.0);

        // the login never decides the page break: boxed when there is room, else on one line; only the results' own end block may move rows
        $left = $trigger - $mpdf->y - $core;
        $strip = $portal !== null && $left < self::PORTAL_BLOCK_MM + 3 && $left >= self::PORTAL_STRIP_MM;
        $need = $core + ($portal === null || $ai !== null ? 0.0 : ($strip ? self::PORTAL_STRIP_MM : self::PORTAL_BLOCK_MM));

        $orphan = $mpdf->y + $need > $trigger;

        if ($ai === null && $orphan) {
            $mpdf->AddPage();
        }

        $mpdf->WriteHTML($end, HTMLParserMode::HTML_BODY);

        if ($portal !== null) {
            // flows after "End of Report" (before the pinned signatures); with an AI block it sits between the signatures and the AI block
            $portalHtml = fn () => view('reports.pdf.portal-block', ['strip' => $strip, 'portal' => $portal, 'portalQr' => $this->portalQr($portal), 'doc' => $doc, 'b' => $b])->render();
        }

        if ($ai !== null) {
            if ($sig !== null) {
                $mpdf->Ln(4); // room above the signature image
                $mpdf->WriteHTML($sig, HTMLParserMode::HTML_BODY);
            }
            if ($portal !== null) {
                $mpdf->WriteHTML($portalHtml(), HTMLParserMode::HTML_BODY);
            }

            $mpdf->WriteHTML(view('reports.pdf.ai-block', ['doc' => $doc, 'ai' => $ai, 'b' => $b])->render(), HTMLParserMode::HTML_BODY);
        } else {
            if ($portal !== null) {
                $mpdf->WriteHTML($portalHtml(), HTMLParserMode::HTML_BODY);
            }
            if ($sig !== null) {
                $mpdf->WriteFixedPosHTML($sig, 10, $trigger - $sigH, 190, $sigH, 'visible');
            }
        }

        // optional extra pages (off unless the lab enabled them; neither contains AI text): trend charts, then the plain-language page
        if (! empty($doc['trends'])) {
            $mpdf->AddPage();
            $mpdf->WriteHTML(view('reports.pdf.trend-page', ['doc' => $doc, 'b' => $b])->render(), HTMLParserMode::HTML_BODY);
        }

        if (! empty($doc['smart'])) {
            $mpdf->AddPage();
            $mpdf->WriteHTML(view('reports.pdf.smart-page', ['doc' => $doc, 'b' => $b])->render(), HTMLParserMode::HTML_BODY);
        }

        $pages = $mpdf->page;
        $pdf = $mpdf->Output('', Destination::STRING_RETURN);

        if ($tmpImage !== null) {
            @unlink($tmpImage);
        }

        return ['pdf' => $pdf, 'pages' => $pages, 'orphan' => $orphan && ($doc['sections'] ?? []) !== []];
    }

    /** @param  array<string, mixed>  $portal */
    private function portalQr(array $portal): ?QrImage
    {
        try {
            return $this->qr->make((string) $portal['url']);
        } catch (\InvalidArgumentException) {
            return null; // an unusual APP_URL never blocks the report: the block prints without its QR
        }
    }

    private function qr(array $doc, array $b): ?QrImage
    {
        $url = $doc['meta']['verify_url'] ?? null;

        return ($b['show_qr'] ?? false) && is_string($url) && $url !== '' ? $this->qr->make($url) : null;
    }

    /**
     * The QR sits top-right in the page header of EVERY page (image + a one-line caption), so the top margin always makes room for it.
     * The footer is text only, so the bottom margin no longer depends on the QR.
     *
     * @return array{header: float, top_first: float, top_cont: float, bottom: float, footer: float, image_header_h: float}
     */
    private function geometry(array $b, ?QrImage $qr = null, array $doc = []): array
    {
        $mode = $b['letterhead_mode'];
        $qrBlock = $qr === null ? 0.0 : $qr->sizeMm + self::QR_CAPTION_MM; // QR + caption line

        if ($mode === 'blank_preprinted') {
            $top = (float) $b['reserved_top_mm'];
            // page 1 carries the patient block inside the header, next to the QR (nothing is wasted on a separate QR row)
            $patientH = match ($b['preset'] ?? 'classic') {
                'modern' => 36.0, 'compact' => 14.0, default => 28.0
            } + (in_array($doc['meta']['watermark'] ?? null, ['PRELIMINARY', 'AMENDED', 'SUPERSEDED'], true) ? 7.0 : 0.0);

            return [
                'header' => $top, 'top_first' => $top + max($qrBlock, $patientH) + 1.5, 'top_cont' => $top + 4.0,
                'bottom' => $b['reserved_bottom_mm'] + 13.0, 'footer' => (float) $b['reserved_bottom_mm'], 'image_header_h' => 0.0,
            ];
        }

        $min = match ($b['header_style'] ?? 'classic') {
            'centered' => 38.0, 'plain' => 30.0, default => 32.0
        };
        $top = $mode === 'compact' ? 26.0 : max($min, (float) $b['reserved_top_mm']);
        $top = max($top, 10.0 + $qrBlock + 2.0);
        // a long lab name wraps onto a second line: reserve it (the header never grows into the body)
        $top += (HeaderFit::name($b, $qr)['lines'] - 1) * ($mode === 'compact' ? 4.0 : 5.0);

        return [
            'header' => 10.0, 'top_first' => $top, 'top_cont' => $top,
            'bottom' => max(28.0, (float) $b['reserved_bottom_mm']), 'footer' => 10.0, 'image_header_h' => $top - 10.0 - 2.0,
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
