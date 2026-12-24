<?php

namespace App\Services\Reports\Pdf;

use App\Support\Fonts\UrduFonts;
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

    /** Legacy key (the Lateef build that ships inside mPDF); new documents use the Urdu font choice, see UrduFonts. */
    public const FONT_URDU = 'lateef';

    /** @return array<string, array<string, mixed>> */
    public static function fontData(): array
    {
        return [
            self::FONT_SANS => ['R' => 'NotoSans-Regular.ttf', 'B' => 'NotoSans-Bold.ttf', 'I' => 'NotoSans-Italic.ttf', 'BI' => 'NotoSans-BoldItalic.ttf'],
        ] + self::urduFontData();
    }

    /**
     * Google Urdu fonts (resources/fonts/urdu, OFL). All are registered; mPDF reads a file only when a document uses it.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function urduFontData(): array
    {
        $out = [];

        foreach (UrduFonts::PDF_SETS as $set) {
            $out[UrduFonts::mpdfKey($set)] = ['R' => "urdu/{$set}-regular.ttf", 'B' => "urdu/{$set}-bold.ttf", 'useOTL' => 0xFF, 'useKashida' => 0];
        }

        return $out;
    }

    /** mPDF font key that prints the given catalogue choice (the default is the company choice). */
    public static function urduKey(?string $choice = null): string
    {
        return UrduFonts::mpdfKey(UrduFonts::pdfId($choice ?? UrduFonts::companyOrDefault()));
    }

    /** @var array<string, true> */
    private static array $warmed = [];

    /**
     * mPDF parses a font's OpenType tables once and caches the result in the temp directory; the parser emits harmless PHP warnings on some
     * glyph tables, which Laravel would turn into exceptions. Build that cache here, once per font, with those warnings muted.
     */
    private function warm(string $fontKey, string $tmp): void
    {
        if (isset(self::$warmed[$fontKey]) || is_file($tmp.'/mpdf/ttfontdata/'.$fontKey.'.GSUBGPOStables.dat')) {
            self::$warmed[$fontKey] = true;

            return;
        }

        set_error_handler(fn (int $no, string $str, string $file) => str_contains(str_replace('\\', '/', $file), '/mpdf/mpdf/src/'), E_WARNING | E_NOTICE | E_DEPRECATED);

        try {
            $dirs = (new ConfigVariables)->getDefaults()['fontDir'];
            $m = new Mpdf(['mode' => 'utf-8', 'tempDir' => $tmp, 'fontDir' => array_merge($dirs, [resource_path('fonts')]), 'fontdata' => (new FontVariables)->getDefaults()['fontdata'] + self::fontData(),
                'default_font' => $fontKey, 'autoScriptToLang' => false, 'autoLangToFont' => false]);
            $m->WriteHTML('<p dir="rtl" style="font-family:'.$fontKey.'"><b>'.UrduFonts::SAMPLE.'</b> '.UrduFonts::SAMPLE.'</p>');
            $m->Output('', 'S');
        } finally {
            restore_error_handler();
        }

        self::$warmed[$fontKey] = true;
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

        // `urdu_font` is ours (a catalogue id): the face used for Urdu runs in this document
        $urduKey = self::urduKey(isset($config['urdu_font']) ? (string) $config['urdu_font'] : null);
        unset($config['urdu_font']);
        $this->warm($urduKey, $tmp);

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

        $mpdf->imageVars = &NastaliqText::$pictures;
        $mpdf->SetCreator(config('app.name', 'Pathology Lab'));
        $mpdf->SetCompression(true);
        // Reports must never fetch remote URLs (SSRF / tracking pixels): only data: URIs and local files are embedded.
        $mpdf->curlAllowUnsafeSslRequests = false;
        $mpdf->whitelistStreamWrappers = [];
        $mpdf->allow_output_buffering = true;

        return $mpdf;
    }
}
