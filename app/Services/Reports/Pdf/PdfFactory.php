<?php

namespace App\Services\Reports\Pdf;

use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

/**
 * One place that knows how to build an mPDF instance: bundled fonts (resources/fonts), scratch directory, Urdu support.
 * Every printed document (report, receipt, invoice, label, list) goes through here so fonts and margins behave the same.
 */
class PdfFactory
{
    /** CSS font-family names usable in templates. */
    public const FONT_SANS = 'notosans';

    /** SIL Lateef (OFL), shipped with mPDF; shapes Urdu correctly where Noto Naskh crashes mPDF's OTL parser. */
    public const FONT_URDU = 'lateef';

    /** @return array<string, array<string, mixed>> */
    public static function fontData(): array
    {
        return [
            self::FONT_SANS => ['R' => 'NotoSans-Regular.ttf', 'B' => 'NotoSans-Bold.ttf', 'I' => 'NotoSans-Italic.ttf', 'BI' => 'NotoSans-BoldItalic.ttf'],
        ];
    }

    /**
     * @param  array<string, mixed>  $config  any mPDF constructor option (format, orientation, margin_*, default_font_size ...)
     */
    public function make(array $config = []): Mpdf
    {
        $tmp = (string) config('reports.temp_dir');

        if (! is_dir($tmp)) {
            @mkdir($tmp, 0775, true);
        }

        $dirs = (new ConfigVariables)->getDefaults()['fontDir'];
        $fonts = (new FontVariables)->getDefaults()['fontdata'];

        $mpdf = new Mpdf($config + [
            'mode' => 'utf-8',
            'format' => 'A4',
            'orientation' => 'P',
            'tempDir' => $tmp,
            'fontDir' => array_merge($dirs, [resource_path('fonts')]),
            'fontdata' => $fonts + self::fontData(),
            'default_font' => self::FONT_SANS,
            'default_font_size' => 10,
            'margin_left' => 10,
            'margin_right' => 10,
            'useSubstitutions' => true,
            'backupSubsFont' => ['dejavusans'],
            'autoScriptToLang' => false,
            'autoLangToFont' => false,
            'simpleTables' => false,
            'packTableData' => false,
            'shrink_tables_to_fit' => 1,
            'allow_charset_conversion' => false,
        ]);

        $mpdf->SetCreator(config('app.name', 'Pathology Lab'));
        $mpdf->SetCompression(true);
        // Reports must never fetch remote URLs (SSRF / tracking pixels): only data: URIs and local files are embedded.
        $mpdf->curlAllowUnsafeSslRequests = false;
        $mpdf->whitelistStreamWrappers = [];
        $mpdf->allow_output_buffering = true;

        return $mpdf;
    }
}
