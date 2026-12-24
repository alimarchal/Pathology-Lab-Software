<?php

namespace App\Services\Reports;

use App\Models\Order\Order;
use App\Models\Platform\BrandingProfile;
use App\Models\Scopes\BranchScope;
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

        if (is_array($doc['ai'] ?? null)) {
            $doc['ai']['timezone'] = $tz;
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

    public function previewStyleFor(?BrandingProfile $profile, array $lab, array $layout = []): array
    {
        return $this->branding->resolve($profile, $lab, $layout);
    }
}
