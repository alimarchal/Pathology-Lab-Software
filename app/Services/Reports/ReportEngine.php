<?php

namespace App\Services\Reports;

use App\Models\Order\Order;
use App\Models\Platform\BrandingProfile;
use App\Models\Scopes\BranchScope;
use App\Services\Ai\AiSettings;
use App\Support\Ai\AiWarning;
use Illuminate\Support\Facades\DB;

/**
 * Order -> PDF. Glues ReportDataBuilder (queries), SignerResolver, BrandingResolver (look) and ReportRenderer (mPDF).
 * Stateless; ReportLifecycleService decides WHEN to render and where the bytes go.
 */
class ReportEngine
{
    public function __construct(
        private readonly ReportDataBuilder $data,
        private readonly SignerResolver $signers,
        private readonly BrandingResolver $branding,
        private readonly ReportRenderer $renderer,
    ) {}

    /**
     * @param  array<string, mixed>  $opts  see ReportDataBuilder; extra: report_id (frozen signers)
     * @return array{pdf: string, pages: int, doc: array<string, mixed>}
     */
    public function render(Order $order, array $opts = []): array
    {
        $doc = $this->data->build($order, $opts);
        $companyId = (string) $order->company_id;

        // Signature and AI-review times use the lab's own zone, the same one the header uses.
        $tz = (string) (DB::table('companies')->where('id', $companyId)->value('timezone') ?: 'UTC');

        $this->settings = [];
        $doc['note_language'] = is_array($doc['ai'] ?? null) || ! empty($doc['ranges_unreviewed']) ? $this->aiLanguage($companyId) : 'both';

        if (is_array($doc['ai'] ?? null)) {
            $doc['ai']['timezone'] = $tz;
            $doc['ai']['warning'] = AiWarning::texts($this->stored($companyId, AiWarning::KEY)) + (array) ($doc['ai']['warning'] ?? []);
            $doc['ai']['note'] = $this->aiNote($companyId, (string) $order->branch_id);
            $doc['ai']['languages'] = $this->printedLanguages($doc['ai'], $doc['ai']['print_language'] ?? $this->aiLanguage($companyId));
        }

        if (! array_key_exists('signers', $opts)) {
            $doc['signers'] = isset($opts['report_id'])
                ? $this->signers->forReport($companyId, (string) $opts['report_id'], $tz)
                : $this->signers->forUsers($companyId, $doc['approver_ids']);
            $doc['approved_by'] = isset($opts['report_id']) ? $this->signers->unprintedApprovers($companyId, (string) $opts['report_id']) : [];
        }

        $profileId = $doc['meta']['branding_profile_id'];
        $profile = $profileId
            ? BrandingProfile::query()->withoutGlobalScope(BranchScope::class)->find($profileId)
            : $this->branding->forBranch((string) $order->branch_id);
        $profile ??= $this->branding->forBranch((string) $order->branch_id);

        $style = $this->branding->resolve($profile, $doc['lab'], $doc['meta']['layout'] ?? []);
        if (($opts['colour_mode'] ?? 'colour') === 'mono') {
            $style = BrandingResolver::mono($style);
        }

        $out = $this->renderer->render($doc, $style);

        return $out + ['doc' => $doc];
    }

    /** Language of the AI block on paper: both side by side, or one of them over the full width. */
    public const AI_LANGUAGE = 'reports.ai_language';

    public const AI_LANGUAGES = ['both', 'ur', 'en'];

    /** One short Urdu line of the lab under the AI block: {on: bool, text: string}; {city} becomes the branch's city. Off until a lab switches it on. */
    public const AI_NOTE = 'reports.ai_note';

    public const AI_NOTE_TEXT = 'اب {city} میں پہلی بار: مصنوعی ذہانت بھی آپ کی میڈیکل رپورٹ کا جائزہ لیتی ہے۔';

    /** @return array{on: bool, text: string} */
    public function aiNoteSetting(string $companyId): array
    {
        $v = $this->stored($companyId, self::AI_NOTE);
        $text = is_array($v) && is_string($v['text'] ?? null) ? trim($v['text']) : '';

        return ['on' => is_array($v) && ($v['on'] ?? false) === true, 'text' => $text === '' ? self::AI_NOTE_TEXT : $text];
    }

    private function aiNote(string $companyId, string $branchId): ?string
    {
        $note = $this->aiNoteSetting($companyId);

        if (! $note['on']) {
            return null;
        }

        $city = DB::table('branches')->where('company_id', $companyId)->where('id', $branchId)->value('city') ?: DB::table('companies')->where('id', $companyId)->value('city');

        return str_replace('{city}', self::cityInUrdu((string) $city), $note['text']);
    }

    /** Cities are stored as they were typed, mostly in English; an Urdu line needs the Urdu name. An unknown city prints as typed. */
    private static function cityInUrdu(string $city): string
    {
        $known = ['lahore' => 'لاہور', 'karachi' => 'کراچی', 'islamabad' => 'اسلام آباد', 'rawalpindi' => 'راولپنڈی', 'faisalabad' => 'فیصل آباد', 'multan' => 'ملتان', 'peshawar' => 'پشاور', 'quetta' => 'کوئٹہ',
            'muzaffarabad' => 'مظفرآباد', 'mirpur' => 'میرپور', 'kotli' => 'کوٹلی', 'rawalakot' => 'راولاکوٹ', 'bagh' => 'باغ', 'bhimber' => 'بھمبر', 'gilgit' => 'گلگت', 'skardu' => 'سکردو', 'abbottabad' => 'ایبٹ آباد', 'mansehra' => 'مانسہرہ',
            'gujranwala' => 'گوجرانوالہ', 'gujrat' => 'گجرات', 'sialkot' => 'سیالکوٹ', 'jhelum' => 'جہلم', 'sargodha' => 'سرگودھا', 'bahawalpur' => 'بہاولپور', 'sahiwal' => 'ساہیوال', 'hyderabad' => 'حیدرآباد', 'sukkur' => 'سکھر', 'larkana' => 'لاڑکانہ',
            'mardan' => 'مردان', 'swat' => 'سوات', 'okara' => 'اوکاڑہ', 'kasur' => 'قصور', 'sheikhupura' => 'شیخوپورہ', 'rahim yar khan' => 'رحیم یار خان', 'dera ghazi khan' => 'ڈیرہ غازی خان', 'dera ismail khan' => 'ڈیرہ اسماعیل خان'];
        $key = strtolower(trim((string) preg_replace('/\s+/', ' ', $city)));

        return $key === '' ? 'آپ کے شہر' : ($known[$key] ?? $known[str_replace(' ', '', $key)] ?? $city);
    }

    /** @var array<string, array<string, mixed>> company id => the settings of the AI block, read once per report */
    private array $settings = [];

    private function stored(string $companyId, string $key): mixed
    {
        $this->settings[$companyId] ??= DB::table('settings')->where('company_id', $companyId)->whereNull('branch_id')->whereIn('key', [self::AI_LANGUAGE, self::AI_NOTE, AiWarning::KEY, AiSettings::KEY])
            ->pluck('value', 'key')->map(fn ($v) => json_decode((string) $v, true))->all();

        return $this->settings[$companyId][$key] ?? null;
    }

    public function aiLanguage(string $companyId): string
    {
        // until the lab chooses one for paper, the language chosen for the AI text itself
        $v = $this->stored($companyId, self::AI_LANGUAGE) ?? $this->stored($companyId, AiSettings::KEY)['language'] ?? null;

        return in_array($v, ['ur', 'en'], true) ? $v : 'both';
    }

    /**
     * The lab's choice, as far as the text exists: an analysis without usable Urdu still prints in English, and the other way round.
     *
     * @param  array<string, mixed>  $ai
     * @return array{en: bool, ur: bool}
     */
    private function printedLanguages(array $ai, string $choice): array
    {
        $has = ['en' => ! empty($ai['text']['en']) && ($ai['languages']['en'] ?? true), 'ur' => ! empty($ai['text']['ur']) && ($ai['languages']['ur'] ?? false)];

        return $choice !== 'both' && $has[$choice] ? ['en' => $choice === 'en', 'ur' => $choice === 'ur'] : $has;
    }

    public function previewStyleFor(?BrandingProfile $profile, array $lab, array $layout = []): array
    {
        return $this->branding->resolve($profile, $lab, $layout);
    }
}
