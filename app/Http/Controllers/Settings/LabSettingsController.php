<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Platform\Setting;
use App\Models\Result\UserSignature;
use App\Services\Access\EffectivePermissions;
use App\Services\Lab\LabAudit;
use App\Services\Reports\BrandingResolver;
use App\Services\Reports\DigitalSignature;
use App\Services\Reports\Print\InvoiceLayout;
use App\Services\Reports\ReportSignatories;
use App\Support\Lab\LabSettings;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The three everyday settings pages: General (the lab and its counter rules), Approval & signatures, Printing. Every value has a stock default in
 * config('lab.defaults'), is stored company-wide, and every change is audited with old and new values. A page sends only what changed.
 */
class LabSettingsController extends Controller
{
    /** Plain settings of each page: request field => settings key. */
    private const GENERAL = [
        'edit_hours' => 'orders.edit_hours', 'max_open_hours' => 'shift.max_open_hours', 'home_collection_charge' => 'home_collection.charge',
        'require_sample_collected' => 'results.require_sample_collected', 'portal_auto_issue' => 'portal.auto_issue_on_report', 'print_portal_credentials' => 'reports.print_portal_credentials', 'invoice_portal_credentials' => 'invoices.print_portal_credentials', 'force_password_change' => 'portal.force_password_change',
    ];

    private const APPROVAL = ['verifier_can_approve' => EffectivePermissions::VERIFIER_SETTING, 'allow_self_approval' => 'results.allow_self_approval', 'one_step_approval' => 'results.one_step_approval', 'allow_self_verification' => 'results.allow_self_verification'];

    private const PRINTING = [
        'format' => 'print.default_format', 'orientation' => 'print.orientation', 'thermal_width' => 'print.thermal_width', 'colour_mode' => 'print.colour_mode',
        'print_sample_ids' => 'invoices.print_sample_ids', 'show_range_source' => 'reports.show_range_source', 'show_unreviewed_note' => 'reports.show_unreviewed_note',
    ];

    private const PROFILE = ['name', 'legal_name', 'ntn', 'phone', 'email', 'address', 'city'];

    public function __construct(private readonly CurrentTenant $tenant, private readonly LabAudit $audit, private readonly EffectivePermissions $effective, private readonly DigitalSignature $stamps) {}

    // ---- General ------------------------------------------------------------------------------------------------------------------

    public function general(Request $request): Response|JsonResponse
    {
        return $this->respond($request, 'Settings/General', $this->generalProps());
    }

    public function updateGeneral(Request $request): JsonResponse|RedirectResponse
    {
        $d = $request->validate([
            'profile' => ['sometimes', 'array:'.implode(',', self::PROFILE)],
            'profile.name' => ['sometimes', 'required', 'string', 'max:150'], 'profile.legal_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'profile.ntn' => ['sometimes', 'nullable', 'string', 'max:30'], 'profile.phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'profile.email' => ['sometimes', 'nullable', 'email', 'max:150'], 'profile.address' => ['sometimes', 'nullable', 'string', 'max:500'], 'profile.city' => ['sometimes', 'nullable', 'string', 'max:80'],
            'edit_hours' => ['sometimes', 'integer', 'between:0,720'], 'max_open_hours' => ['sometimes', 'integer', 'between:1,72'],
            'home_collection_charge' => ['sometimes', 'numeric', 'between:0,1000000', 'decimal:0,2'],
            'require_sample_collected' => ['sometimes', 'boolean'], 'portal_auto_issue' => ['sometimes', 'boolean'], 'print_portal_credentials' => ['sometimes', 'boolean'], 'invoice_portal_credentials' => ['sometimes', 'boolean'], 'force_password_change' => ['sometimes', 'boolean'],
        ]);

        if (isset($d['home_collection_charge'])) {
            $d['home_collection_charge'] = number_format((float) $d['home_collection_charge'], 2, '.', '');
        }

        if (! empty($d['profile'])) {
            Company::query()->findOrFail($this->tenant->companyId())->update($d['profile']);   // Auditable: old and new values are recorded by the model
        }

        $this->save('general', self::GENERAL, $d, ['edit_hours', 'max_open_hours']);

        return $this->saved($request, $this->generalProps());
    }

    // ---- Approval & signatures ------------------------------------------------------------------------------------------------------

    public function results(Request $request): Response|JsonResponse
    {
        return $this->respond($request, 'Settings/Approval', $this->resultsProps($request));
    }

    /** Who may approve is a workflow decision (workflow.manage, checked by the route); the signature switch keeps its own endpoint and permission. */
    public function updateResults(Request $request): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['verifier_can_approve' => ['sometimes', 'boolean'], 'allow_self_approval' => ['sometimes', 'boolean'], 'one_step_approval' => ['sometimes', 'boolean'], 'allow_self_verification' => ['sometimes', 'boolean']]);
        $this->save('results', self::APPROVAL, $d);
        $this->effective->flush();   // changes what everybody may do, right now

        return $this->saved($request, $this->resultsProps($request));
    }

    // ---- Printing -------------------------------------------------------------------------------------------------------------------

    public function printing(Request $request): Response|JsonResponse
    {
        return $this->respond($request, 'Settings/Printing', $this->printingProps());
    }

    public function updatePrinting(Request $request): JsonResponse|RedirectResponse
    {
        $d = $request->validate([
            'format' => ['sometimes', Rule::in(InvoiceLayout::FORMATS)], 'orientation' => ['sometimes', Rule::in(InvoiceLayout::ORIENTATIONS)],
            'thermal_width' => ['sometimes', 'integer', Rule::in(InvoiceLayout::THERMAL_WIDTHS)], 'colour_mode' => ['sometimes', Rule::in(BrandingResolver::COLOUR_MODES)],
            'print_sample_ids' => ['sometimes', 'boolean'], 'show_range_source' => ['sometimes', 'boolean'], 'show_unreviewed_note' => ['sometimes', 'boolean'],
        ]);
        $this->save('print', self::PRINTING, $d, ['thermal_width']);

        return $this->saved($request, $this->printingProps());
    }

    // ---- shared ---------------------------------------------------------------------------------------------------------------------

    /**
     * Store the changed keys company-wide (whatever branch the person is working in) and write ONE audit entry with old and new values.
     *
     * @param  array<string, string>  $map  request field => settings key
     * @param  array<string, mixed>  $data
     * @param  list<string>  $ints
     */
    private function save(string $group, array $map, array $data, array $ints = []): void
    {
        $company = (string) $this->tenant->companyId();
        $old = $new = [];

        $this->tenant->runAs($company, null, function () use ($group, $map, $data, $ints, &$old, &$new): void {
            foreach ($map as $field => $key) {
                if (! array_key_exists($field, $data)) {
                    continue;
                }

                $default = config('lab.defaults')[$key] ?? null;
                $value = in_array($field, $ints, true) ? (int) $data[$field] : (is_bool($default) ? (bool) $data[$field] : $data[$field]);
                $was = LabSettings::get($key);

                if ($was !== $value) {
                    Setting::put($group, $key, $value);
                    $old[$key] = $was;
                    $new[$key] = $value;
                }
            }
        });

        if ($new !== []) {
            $this->audit->custom($company, null, $group.'_settings_changed', 'settings', $company, $old, $new);
        }
    }

    /** @param array<string, string> $map @return array<string, mixed> */
    private function values(array $map): array
    {
        return $this->tenant->runAs((string) $this->tenant->companyId(), null, fn () => array_map(fn (string $key) => LabSettings::get($key), $map));
    }

    /** @return array<string, mixed> */
    private function generalProps(): array
    {
        $company = Company::query()->findOrFail($this->tenant->companyId());

        return ['profile' => $company->only(self::PROFILE), 'settings' => $this->values(self::GENERAL), 'region' => $company->only(['currency', 'timezone'])];
    }

    /** @return array<string, mixed> */
    private function resultsProps(Request $request): array
    {
        $me = $request->user();
        $company = (string) $this->tenant->companyId();
        $signers = UserSignature::query()->with('user:id,name')->when(! $me->can('signatures.manage') && ! $me->can('branding.view'), fn ($q) => $q->where('user_id', $me->getKey()))->orderBy('display_name')->get();

        return [
            'settings' => $this->values(self::APPROVAL),
            'signature' => ['allowed' => $this->stamps->labAllows($company)],
            'slots' => app(ReportSignatories::class)->slots($company),
            'signers' => $signers->map(fn (UserSignature $s) => [
                'id' => $s->getKey(), 'name' => $s->display_name, 'designation' => $s->designation, 'has_image' => $s->signature_path !== null, 'auto' => (bool) $s->auto_sign_enabled, 'active' => (bool) $s->is_active, 'mine' => $s->user_id === $me->getKey(),
            ])->values(),
            'can' => ['workflow' => $me->can('workflow.manage'), 'signature' => $me->can('branding.manage'), 'signoff' => $me->can('catalog.clinical_signoff')],
        ];
    }

    /** @return array<string, mixed> */
    private function printingProps(): array
    {
        $v = $this->values(self::PRINTING);

        return ['settings' => ['format' => in_array($v['format'], InvoiceLayout::FORMATS, true) ? $v['format'] : 'a4'] + $v];
    }

    /** @param array<string, mixed> $props */
    private function respond(Request $request, string $component, array $props): Response|JsonResponse
    {
        return $request->expectsJson() ? response()->json($props) : Inertia::render($component, $props);
    }

    /** @param array<string, mixed> $props */
    private function saved(Request $request, array $props): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json(['data' => $props]) : back()->with('success', 'Saved.');
    }
}
