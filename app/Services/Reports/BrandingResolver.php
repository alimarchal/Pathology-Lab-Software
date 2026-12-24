<?php

namespace App\Services\Reports;

use App\Models\Platform\BrandingProfile;
use App\Services\Reports\Pdf\PdfFactory;
use App\Services\Reports\Pdf\Text;
use App\Support\Fonts\UrduFonts;

/**
 * Turns a branding_profiles row (+ the lab's name/address and the print template's layout JSON) into the flat "style" array the Blade
 * templates read. Every colour is validated, every image is shrunk and inlined as a data: URI, every unknown value falls back to a
 * default - a half-configured profile still prints a clean report.
 *
 * header_blocks / footer_blocks JSON (all optional, plain text, escaped on render):
 *   header_blocks: {style: classic|band|centered|plain, name, tagline, left: [lines under the name], center: [lines], right: [contact lines]}
 *   footer_blocks: {style: classic|band|plain, left: [..], center: [..], right: [..], accreditation: "ISO 15189 ...", branch_line: "..."}
 * template layout JSON: {kind (classic|modern|compact, overrides the profile's layout_preset), show_trend, show_method_line, show_method_column, page_break_per_department, show_range_flag_column, design (ReportDesigns id, overrides the profile's)}
 */
class BrandingResolver
{
    public const HEADER_STYLES = ['classic', 'band', 'centered', 'plain'];

    public const FOOTER_STYLES = ['classic', 'band', 'plain'];

    public function __construct(private readonly ReportStorage $storage) {}

    public function forBranch(?string $branchId): ?BrandingProfile
    {
        return BrandingProfile::effective($branchId);
    }

    /**
     * @param  array<string, mixed>  $lab  name, legal_name, address, city, phone, email, branch_name
     * @param  array<string, mixed>  $layout  report_templates.layout
     * @return array<string, mixed>
     */
    public function resolve(?BrandingProfile $profile, array $lab, array $layout = []): array
    {
        $d = BrandingProfile::DEFAULTS;
        $get = fn (string $key) => $profile?->getAttribute($key) ?? $d[$key] ?? null;

        $accent = Text::colour($get('accent_color'));
        $mode = in_array($get('letterhead_mode'), ['full', 'compact', 'blank_preprinted'], true) ? $get('letterhead_mode') : 'full';
        // layout preset: a report template's layout.kind wins (per-department look), else the profile's choice, else Classic
        $preset = match (true) {
            in_array($layout['kind'] ?? null, BrandingProfile::PRESETS, true) => $layout['kind'],
            in_array($profile?->layout_preset, BrandingProfile::PRESETS, true) => $profile->layout_preset,
            default => 'classic',
        };

        if ($preset === 'compact' && $mode === 'full') {
            $mode = 'compact'; // the dense preset always uses the slim running header
        }
        $hb = is_array($profile?->header_blocks) ? $profile->header_blocks : [];
        $fb = is_array($profile?->footer_blocks) ? $profile->footer_blocks : [];

        $font = (string) $get('font_family');
        $urduPrimary = in_array($font, ['urdu_nastaliq', 'urdu_naskh'], true);
        // Urdu face for Urdu runs: the report template's own choice (layout.urdu_font), else the design's (branding profile), else the company setting (Settings > Urdu font)
        $urduFont = match (true) {
            UrduFonts::valid($layout['urdu_font'] ?? null) => (string) $layout['urdu_font'],
            UrduFonts::valid($profile?->urdu_font) => (string) $profile->urdu_font,
            default => UrduFonts::companyOrDefault(),
        };

        $addressLine = trim(implode(', ', array_filter([$lab['address'] ?? null, $lab['city'] ?? null])));
        $contact = array_values(array_filter([
            ! empty($lab['phone']) ? 'Tel: '.$lab['phone'] : null,
            ! empty($lab['email']) ? $lab['email'] : null,
        ]));

        $logo = $profile?->logo_path ? $this->storage->dataUri($profile->logo_disk, $profile->logo_path, 600, 200) : null;
        $headerImage = $profile?->header_mode === 'image' ? $this->storage->dataUri($profile->logo_disk, $profile->header_image_path, 1600, 400) : null;
        $footerImage = $profile?->footer_mode === 'image' ? $this->storage->dataUri($profile->logo_disk, $profile->footer_image_path, 1600, 300) : null;
        $watermarkLogo = $profile?->watermark_logo_path ? $this->storage->dataUri($profile->logo_disk, $profile->watermark_logo_path, 500, 500) : null;

        $headerStyle = in_array($hb['style'] ?? null, self::HEADER_STYLES, true) ? $hb['style'] : 'classic';
        $footerStyle = in_array($fb['style'] ?? null, self::FOOTER_STYLES, true) ? $fb['style'] : 'classic';

        $top = (int) $get('margin_top_mm');
        $bottom = (int) $get('margin_bottom_mm');

        return [
            'letterhead_mode' => $mode,
            'header_mode' => $profile && $headerImage === null && $profile->header_mode === 'image' ? 'text' : (string) $get('header_mode'),
            'header_style' => $headerStyle,
            'footer_mode' => $profile && $footerImage === null && $profile->footer_mode === 'image' ? 'text' : (string) $get('footer_mode'),
            'footer_style' => $footerStyle,
            // blank_preprinted: the paper already carries header and footer, margins reserve that area
            'reserved_top_mm' => max(10, $top),
            'reserved_bottom_mm' => max(10, $bottom),
            'accent' => $accent,
            'accent_tint' => Text::tint($accent, 0.5),
            'font' => $urduPrimary ? PdfFactory::urduKey($urduFont) : match ($font) {
                'serif' => 'dejavuserif', 'mono' => 'dejavusansmono', default => PdfFactory::FONT_SANS,
            },
            'urdu_primary' => $urduPrimary,
            'urdu_font' => $urduFont,
            'urdu_css' => UrduFonts::pdfCss($urduFont),
            'urdu_lh' => UrduFonts::meta(UrduFonts::pdfId($urduFont))['pdf_lh'],
            'font_size' => max(7, min(14, (int) $get('base_font_size'))),
            'signature_layout' => (string) $get('signature_layout'),
            'watermark_text' => $profile?->watermark_text,
            'watermark_logo' => $watermarkLogo,
            'watermark_opacity' => (float) ($profile?->watermark_opacity ?? 0.08),
            'footer_cta' => $profile?->footer_cta_text,
            'disclaimer' => $profile?->disclaimer ?: 'Results relate only to the sample received. Clinical correlation is advised.',
            'show_qr' => (bool) $get('show_qr'),
            'show_barcode' => (bool) $get('show_barcode'),
            'show_page_numbers' => (bool) $get('show_page_numbers'),
            'logo' => $logo,
            'header_image' => $headerImage,
            'footer_image' => $footerImage,
            'lab_name' => (string) ($hb['name'] ?? $lab['name'] ?? ''),
            'tagline' => (string) ($hb['tagline'] ?? ''),
            'header_left' => $this->lines($hb['left'] ?? null, $addressLine === '' ? [] : [$addressLine]),
            'header_center' => $this->lines($hb['center'] ?? null, []),
            'header_right' => $this->lines($hb['right'] ?? null, $contact),
            'footer_left' => $this->lines($fb['left'] ?? null, []),
            'footer_center' => $this->lines($fb['center'] ?? null, []),
            'footer_right' => $this->lines($fb['right'] ?? null, []),
            'accreditation' => (string) ($fb['accreditation'] ?? ''),
            'branch_line' => (string) ($fb['branch_line'] ?? trim(implode(' | ', array_filter([$lab['branch_name'] ?? null, $addressLine])))),
            'address_line' => $addressLine,
            // template layout switches
            'show_trend' => (bool) ($layout['show_trend'] ?? false),
            'show_method_line' => (bool) ($layout['show_method_line'] ?? $preset === 'classic'),
            'show_method_column' => (bool) ($layout['show_method_column'] ?? false),
            'page_break_per_department' => (bool) ($layout['page_break_per_department'] ?? false),
            'layout_kind' => $layout['kind'] ?? null,
            'preset' => $preset,
            // the ready-made letterhead + footer; a picture letterhead, no letterhead or pre-printed paper leaves nothing for it to arrange
            'design' => $mode === 'blank_preprinted' || $headerImage !== null || $get('header_mode') === 'none' ? ReportDesigns::DEFAULT : ReportDesigns::normalise($layout['design'] ?? $profile?->design),
            'colour_mode' => 'colour',
        ];
    }

    public const COLOUR_MODES = ['colour', 'mono'];

    /**
     * Black-and-white print variant of a resolved style: black accent, no tints, logo and header/footer pictures as high-contrast greyscale.
     * The renderer additionally forces a DeviceGray colour space, so nothing coloured can reach a mono laser printer.
     *
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    public static function mono(array $b): array
    {
        foreach (['logo', 'header_image', 'footer_image', 'watermark_logo'] as $k) {
            $b[$k] = ImageTools::monoDataUri($b[$k] ?? null);
        }

        foreach (['header_style', 'footer_style'] as $k) {
            $b[$k] = ($b[$k] ?? '') === 'band' ? 'classic' : ($b[$k] ?? 'classic'); // a solid band is a block of toner on a mono printer
        }

        return ['colour_mode' => 'mono', 'accent' => '#000000', 'accent_tint' => '#000000'] + $b;
    }

    /**
     * @param  list<string>  $fallback
     * @return list<string>
     */
    private function lines(mixed $lines, array $fallback): array
    {
        if (! is_array($lines) || $lines === []) {
            return $fallback;
        }

        return array_values(array_filter(array_map(fn ($l) => is_scalar($l) ? trim((string) $l) : '', array_slice($lines, 0, 8)), fn ($l) => $l !== ''));
    }
}
