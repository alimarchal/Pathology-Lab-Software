<?php

namespace App\Support\Fonts;

use App\Models\Platform\Setting;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Str;

/**
 * The Urdu font catalogue (all Google Fonts, SIL OFL 1.1, self-hosted: nothing is fetched at runtime) and who may choose what.
 *
 * Screens: public/fonts/urdu/<id>/<id>-{400,700}.woff2 (Arabic-script subset, loaded on demand only while the Urdu language is active).
 * PDFs:    resources/fonts/urdu/<pdf>-{regular,bold}.ttf, embedded by mPDF. mPDF's OpenType engine cannot shape Noto Nastaliq, Noto Naskh,
 *          Noto Sans Arabic or Harmattan (unsupported/crashing GSUB/GPOS; see resources/fonts/README.md), so those four choices print with the nearest
 *          mPDF-safe face
 *          (`pdf` below); the Settings screen says so next to the choice.
 *
 * Storage (existing `settings` table, company wide): `ui.urdu_font` = {font, user_override, enabled} and `ui.urdu_font.user.<user id>` = {font}.
 * The per-user choice only changes that person's screens; printed documents always follow the company (and report template) font.
 */
final class UrduFonts
{
    public const DEFAULT = 'nastaliq';

    public const KEY = 'ui.urdu_font';

    /** Screen value while the lab font is switched off: the device's own Urdu font. Never used for PDFs, which must embed a font. */
    public const SYSTEM = 'system';

    /**
     * label/label_ur: shown in Settings. kind: nastaliq|naskh|sans. pdf: id of the TTF set mPDF embeds. pdf_size: font-size multiplier of
     * the Urdu run against the Latin body text; pdf_lh: its line-height (CSS multiple of the run's own size).
     *
     * @var array<string, array{label: string, label_ur: string, family: string, kind: string, pdf: string, pdf_size: float, pdf_lh: float}>
     */
    private const FONTS = [
        'nastaliq' => ['label' => 'Noto Nastaliq Urdu', 'label_ur' => 'نوٹو نستعلیق اردو', 'family' => 'Noto Nastaliq Urdu', 'kind' => 'nastaliq', 'pdf' => 'lateef', 'pdf_size' => 1.45, 'pdf_lh' => 1.9],
        'gulzar' => ['label' => 'Gulzar', 'label_ur' => 'گلزار', 'family' => 'Gulzar', 'kind' => 'nastaliq', 'pdf' => 'lateef', 'pdf_size' => 1.45, 'pdf_lh' => 1.9],
        'naskh' => ['label' => 'Noto Naskh Arabic', 'label_ur' => 'نوٹو نسخ', 'family' => 'Noto Naskh Arabic', 'kind' => 'naskh', 'pdf' => 'scheherazade', 'pdf_size' => 1.15, 'pdf_lh' => 1.8],
        'notosans' => ['label' => 'Noto Sans Arabic', 'label_ur' => 'نوٹو سینز عربی', 'family' => 'Noto Sans Arabic', 'kind' => 'sans', 'pdf' => 'vazirmatn', 'pdf_size' => 1.08, 'pdf_lh' => 1.75],
        'amiri' => ['label' => 'Amiri', 'label_ur' => 'امیری', 'family' => 'Amiri', 'kind' => 'naskh', 'pdf' => 'amiri', 'pdf_size' => 1.15, 'pdf_lh' => 2.1],
        'lateef' => ['label' => 'Lateef', 'label_ur' => 'لطیف', 'family' => 'Lateef', 'kind' => 'naskh', 'pdf' => 'lateef', 'pdf_size' => 1.45, 'pdf_lh' => 1.9],
        'scheherazade' => ['label' => 'Scheherazade New', 'label_ur' => 'شہرزاد نیو', 'family' => 'Scheherazade New', 'kind' => 'naskh', 'pdf' => 'scheherazade', 'pdf_size' => 1.15, 'pdf_lh' => 2.1],
        'harmattan' => ['label' => 'Harmattan', 'label_ur' => 'ہرمتن', 'family' => 'Harmattan', 'kind' => 'sans', 'pdf' => 'vazirmatn', 'pdf_size' => 1.08, 'pdf_lh' => 1.75],
        'vazirmatn' => ['label' => 'Vazirmatn', 'label_ur' => 'وزیرمتن', 'family' => 'Vazirmatn', 'kind' => 'sans', 'pdf' => 'vazirmatn', 'pdf_size' => 1.08, 'pdf_lh' => 2.0],
    ];

    /** Printed as shaped outlines (Services\Reports\Pdf\NastaliqText), where the server has HarfBuzz; `pdf` above is the stand-in without it. */
    public const PRINT_SHAPED = ['nastaliq', 'gulzar'];

    /** TTF sets mPDF embeds (file stem: resources/fonts/urdu/<stem>-regular.ttf and -bold.ttf). */
    public const PDF_SETS = ['lateef', 'scheherazade', 'vazirmatn', 'amiri'];

    /** Line spacing of printed Urdu, as a factor on the face's own line-height. */
    public const SPACINGS = ['compact' => 0.85, 'normal' => 1.0, 'wide' => 1.2];

    /** Urdu pangram-like sample used for live previews (Settings) and the font check pages. */
    public const SAMPLE = 'مریض کا نام: محمد علی خان — ہیموگلوبن 13.5 g/dL، ٹھیک ہے۔ ڈاکٹر کی ہدایات: پانی زیادہ پئیں۔';

    /** Faces a lab may pick for paper. @return list<string> */
    public static function printFonts(): array
    {
        return [...self::PRINT_SHAPED, ...self::PDF_SETS];
    }

    /** @return list<string> */
    public static function ids(): array
    {
        return array_keys(self::FONTS);
    }

    public static function valid(?string $id): bool
    {
        return $id !== null && isset(self::FONTS[$id]);
    }

    public static function normalise(?string $id): string
    {
        return self::valid($id) ? (string) $id : self::DEFAULT;
    }

    /** @return array{label: string, label_ur: string, family: string, kind: string, pdf: string, pdf_size: float, pdf_lh: float} */
    public static function meta(string $id): array
    {
        return self::FONTS[self::normalise($id)];
    }

    /** Catalogue for the Settings screen. @return list<array<string, mixed>> */
    public static function catalog(): array
    {
        $out = [];

        foreach (self::FONTS as $id => $f) {
            $out[] = ['id' => $id, 'label' => $f['label'], 'label_ur' => $f['label_ur'], 'kind' => $f['kind'], 'pdf_label' => self::FONTS[self::pdfId($id)]['label'], 'pdf_same' => self::pdfId($id) === $id];
        }

        return $out;
    }

    /** The catalogue id of the face that is really embedded in a PDF when $id is chosen. */
    public static function pdfId(string $id): string
    {
        $pdf = self::meta($id)['pdf'];

        return isset(self::FONTS[$pdf]) ? $pdf : 'lateef';
    }

    // ---- stored choice ------------------------------------------------------------------------------------------------

    /**
     * `enabled` false = screens use the device's own Urdu font. Printed documents use `print_font` (one of the faces a PDF can really embed), or follow
     * `font` while none is chosen.
     *
     * @return array{font: string, user_override: bool, enabled: bool, print_font: ?string, print_spacing: string}
     */
    public static function company(): array
    {
        $v = self::rowValue(self::read(self::KEY));

        return ['font' => self::normalise($v['font'] ?? null), 'user_override' => (bool) ($v['user_override'] ?? true), 'enabled' => (bool) ($v['enabled'] ?? true),
            'print_font' => in_array($v['print_font'] ?? null, self::printFonts(), true) ? (string) $v['print_font'] : null, 'print_spacing' => isset(self::SPACINGS[$v['print_spacing'] ?? '']) ? (string) $v['print_spacing'] : 'normal'];
    }

    public static function forUser(?User $user): string
    {
        $cache = $user === null ? null : request()->attributes; // one lookup per request (shared Inertia prop + root view)
        $ck = $user === null ? '' : 'urdu_font.'.$user->id;

        if ($cache !== null && $cache->has($ck)) {
            return (string) $cache->get($ck);
        }

        $company = self::company();
        $font = $company['enabled'] ? $company['font'] : self::SYSTEM;

        if ($user !== null && $company['enabled'] && $company['user_override']) {
            $v = self::rowValue(self::read(self::userKey($user->id)));
            $font = self::valid($v['font'] ?? null) ? (string) $v['font'] : $font;
        }

        $cache?->set($ck, $font);

        return $font;
    }

    /** Forget the per-request memo after a change. */
    public static function forget(?User $user): void
    {
        if ($user !== null) {
            request()->attributes->remove('urdu_font.'.$user->id);
        }
    }

    /** The user's own override, or null when they follow the company. */
    public static function userChoice(User $user): ?string
    {
        $v = self::rowValue(self::read(self::userKey($user->id)));

        return self::valid($v['font'] ?? null) ? (string) $v['font'] : null;
    }

    public static function userKey(string $userId): string
    {
        return self::KEY.'.user.'.$userId;
    }

    /** Company-wide row (branch_id null) whatever branch is selected: the font is a company choice, not a branch one. */
    private static function read(string $key): ?Setting
    {
        return Setting::query()->withoutGlobalScope(BranchScope::class)->where('key', $key)->whereNull('branch_id')->first();
    }

    /** Create/update the company-wide row. Model events are off on purpose: they would stamp the current branch on it. */
    public static function write(string $key, array $value): Setting
    {
        $row = self::read($key);

        if ($row !== null) {
            $row->value = $value;
            Setting::withoutEvents(fn () => $row->save());

            return $row;
        }

        $row = new Setting(['group' => 'ui', 'key' => $key, 'value' => $value]);
        $row->forceFill(['id' => (string) Str::uuid(), 'company_id' => app(CurrentTenant::class)->companyId(), 'branch_id' => null]);
        Setting::withoutEvents(fn () => $row->save());

        return $row;
    }

    public static function erase(string $key): void
    {
        Setting::withoutEvents(fn () => Setting::query()->withoutGlobalScope(BranchScope::class)->where('key', $key)->whereNull('branch_id')->delete());
    }

    /** @return array<string, mixed> */
    private static function rowValue(?Setting $row): array
    {
        return $row !== null && is_array($row->value) ? $row->value : [];
    }

    /** The font of printed documents. Safe for code that may run without a tenant (queue, CLI, tests): falls back to the default. */
    public static function companyOrDefault(): string
    {
        try {
            $c = self::company();

            return $c['print_font'] ?? $c['font'];
        } catch (\Throwable) {
            return self::DEFAULT;
        }
    }

    public static function spacing(): float
    {
        try {
            return self::SPACINGS[self::company()['print_spacing']];
        } catch (\Throwable) {
            return 1.0;
        }
    }

    // ---- printed documents --------------------------------------------------------------------------------------------

    /** CSS for Urdu runs (`<span class="ur">`) in a PDF set in the given catalogue font. */
    public static function pdfCss(?string $id = null): string
    {
        $face = self::pdfId($id ?? self::companyOrDefault());
        $m = self::meta($face);

        return '.ur{font-family:'.self::mpdfKey($face).';font-size:'.$m['pdf_size'].'em;line-height:'.round($m['pdf_lh'] * self::spacing(), 2).';}';
    }

    /** The mPDF font key of a PDF set. */
    public static function mpdfKey(string $pdfSet): string
    {
        return 'urdu_'.$pdfSet;
    }
}
