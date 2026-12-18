<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Platform\BrandingProfile;
use App\Models\Result\UserSignature;
use App\Services\Reports\BrandingResolver;
use App\Services\Reports\ImageTools;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\ReportStorage;
use App\Services\Reports\SampleReports;
use App\Support\Fonts\UrduFonts;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Letterhead / branding profiles (company default or one branch) and the signature profiles printed under reports. */
class BrandingController extends Controller
{
    private const ASSETS = [
        'logo' => ['column' => 'logo_path', 'w' => 800, 'h' => 300],
        'header_image' => ['column' => 'header_image_path', 'w' => 1800, 'h' => 500],
        'footer_image' => ['column' => 'footer_image_path', 'w' => 1800, 'h' => 400],
        'watermark_logo' => ['column' => 'watermark_logo_path', 'w' => 700, 'h' => 700],
    ];

    public function __construct(private readonly ReportStorage $storage, private readonly BrandingResolver $resolver, private readonly ReportRenderer $renderer) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->profiles()->orderBy('name')->get()->map(fn ($p) => $this->row($p))->values()]);
    }

    public function show(string $brandingProfile): JsonResponse
    {
        $p = $this->profiles()->findOrFail($brandingProfile);

        return response()->json(['data' => $this->row($p) + ['header_blocks' => $p->header_blocks, 'footer_blocks' => $p->footer_blocks]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $branch = $data['branch_id'] ?? null;

        if (BrandingProfile::allBranches()->where(fn ($q) => $branch === null ? $q->whereNull('branch_id') : $q->where('branch_id', $branch))->exists()) {
            return response()->json(['message' => 'A profile already exists for this scope; edit it instead.', 'code' => 'profile_exists'], 422);
        }

        $tenant = app(CurrentTenant::class);

        if ($branch !== null && ! in_array($branch, $tenant->accessibleBranchIds(), true)) {
            abort(403, 'You do not have access to that branch.');
        }

        // a branch override is written in that branch's context (the model refuses rows for any other branch)
        $p = $tenant->runAs((string) $tenant->companyId(), $branch ?? $tenant->branchId(), function () use ($data) {
            $p = new BrandingProfile($data);
            $p->save();

            return $p;
        });

        return response()->json(['data' => $this->row($p->refresh())], 201);
    }

    public function update(Request $request, string $brandingProfile): JsonResponse
    {
        $p = $this->profiles()->findOrFail($brandingProfile);
        $data = $this->validated($request, $p);
        unset($data['branch_id']); // the scope of a profile never changes
        $p->fill($data)->save();

        return response()->json(['data' => $this->row($p->refresh())]);
    }

    public function destroy(string $brandingProfile): JsonResponse
    {
        $this->profiles()->findOrFail($brandingProfile)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** POST file + kind (logo|header_image|footer_image|watermark_logo). Re-encoded server side; metadata and active content are dropped. */
    public function asset(Request $request, string $brandingProfile): JsonResponse
    {
        $request->validate(['kind' => ['required', Rule::in(array_keys(self::ASSETS))], 'file' => ['required', 'file', 'max:4096', 'mimes:png,jpg,jpeg,webp']]);
        $p = $this->profiles()->findOrFail($brandingProfile);
        $spec = self::ASSETS[$request->input('kind')];

        $img = ImageTools::normalise((string) file_get_contents($request->file('file')->getRealPath()), $spec['w'], $spec['h']);
        abort_if($img === null, 422, 'That file is not a usable image.');

        $ext = $img[1] === 'image/jpeg' ? 'jpg' : 'png';
        $stored = $this->storage->putAsset($this->storage->assetPath((string) $p->company_id, $p->branch_id, 'branding', $ext), $img[0]);
        $this->storage->deleteAsset($p->logo_disk, $p->{$spec['column']});
        $p->forceFill(['logo_disk' => $stored['disk'], $spec['column'] => $stored['path']])->save();

        return response()->json(['data' => $this->row($p->refresh())]);
    }

    public function removeAsset(Request $request, string $brandingProfile, string $kind): JsonResponse
    {
        abort_unless(isset(self::ASSETS[$kind]), 404);
        $p = $this->profiles()->findOrFail($brandingProfile);
        $col = self::ASSETS[$kind]['column'];
        $this->storage->deleteAsset($p->logo_disk, $p->{$col});
        $p->forceFill([$col => null] + ($kind === 'header_image' ? ['header_mode' => 'text'] : []) + ($kind === 'footer_image' ? ['footer_mode' => 'text'] : []))->save();

        return response()->json(['data' => $this->row($p->refresh())]);
    }

    /** Sample report (synthetic patient) printed with THIS profile, so the lab sees the letterhead before using it. */
    public function preview(Request $request, string $brandingProfile): Response
    {
        $kind = in_array($request->query('kind'), SampleReports::kinds(), true) ? (string) $request->query('kind') : 'cbc';
        $p = $this->profiles()->findOrFail($brandingProfile);
        $lab = ['name' => $request->user()->company?->name ?? 'Your Laboratory', 'address' => '12 Sample Street', 'city' => 'City', 'phone' => '000-0000000', 'email' => 'info@example.test', 'branch_name' => 'Main Branch'];
        // ?preset= previews a preset before it is saved; ?history=1 shows a repeat visit (previous values, dates and trend next to the new ones)
        $history = $request->boolean('history');
        $layout = ['show_trend' => $history] + (in_array($request->query('preset'), BrandingProfile::PRESETS, true) ? ['kind' => (string) $request->query('preset')] : [])
            + (UrduFonts::valid($request->query('urdu_font')) ? ['urdu_font' => (string) $request->query('urdu_font')] : []);
        $style = $this->resolver->resolve($p, $lab, $layout);

        return ReportsController::pdfResponse($this->renderer->render(SampleReports::make($kind, ['watermark' => $request->query('watermark') === 'PRELIMINARY' ? 'PRELIMINARY' : null], $history, $request->boolean('images')), $style)['pdf'], 'preview.pdf', false);
    }

    // ---- signature profiles --------------------------------------------------------------------------------------------------------

    public function signatures(): JsonResponse
    {
        return response()->json(['data' => UserSignature::query()->orderBy('display_name')->get()->map(fn ($s) => $this->sig($s))->values()]);
    }

    public function storeSignature(Request $request): JsonResponse
    {
        $data = $request->validate($this->sigRules() + ['user_id' => ['required', 'uuid']]);
        abort_unless(DB::table('users')->where('company_id', app(CurrentTenant::class)->companyId())->where('id', $data['user_id'])->whereNull('deleted_at')->exists(), 422, 'Unknown user.');

        if (UserSignature::query()->where('user_id', $data['user_id'])->exists()) {
            return response()->json(['message' => 'This user already has a signature profile.', 'code' => 'signature_exists'], 422);
        }

        $s = new UserSignature($data);
        $s->save();

        return response()->json(['data' => $this->sig($s->refresh())], 201);
    }

    public function updateSignature(Request $request, string $userSignature): JsonResponse
    {
        $s = UserSignature::query()->findOrFail($userSignature);
        $s->fill($request->validate($this->sigRules(true)))->save();

        return response()->json(['data' => $this->sig($s->refresh())]);
    }

    public function signatureImage(Request $request, string $userSignature): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:2048', 'mimes:png,jpg,jpeg,webp']]);
        $s = UserSignature::query()->findOrFail($userSignature);
        $img = ImageTools::normalise((string) file_get_contents($request->file('file')->getRealPath()), 600, 250);
        abort_if($img === null, 422, 'That file is not a usable image.');

        // handwritten signatures are identity material: stored encrypted
        $stored = $this->storage->putAsset($this->storage->assetPath((string) $s->company_id, null, 'signatures', 'bin'), $img[0], encrypt: true);
        $this->storage->deleteAsset($s->signature_disk, $s->signature_path);
        $s->forceFill(['signature_disk' => $stored['disk'], 'signature_path' => $stored['path'], 'signature_sha256' => $stored['sha256']])->save();

        return response()->json(['data' => $this->sig($s->refresh())]);
    }

    public function destroySignature(string $userSignature): JsonResponse
    {
        UserSignature::query()->findOrFail($userSignature)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    // ---- helpers ---

    /** Company default + the overrides of every branch the user may work in (the plain query would only see the current branch). */
    private function profiles(): Builder
    {
        $ids = app(CurrentTenant::class)->accessibleBranchIds();

        return BrandingProfile::allBranches()->where(fn ($q) => $q->whereNull('branch_id')->orWhereIn('branch_id', $ids));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?BrandingProfile $p = null): array
    {
        $req = $p ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$req, 'string', 'max:120'],
            'branch_id' => ['nullable', 'uuid', Rule::exists('branches', 'id')->where('company_id', app(CurrentTenant::class)->companyId())],
            'header_mode' => ['sometimes', 'in:image,text,none'], 'footer_mode' => ['sometimes', 'in:image,text,none'],
            'letterhead_mode' => ['sometimes', 'in:full,compact,blank_preprinted'], 'layout_preset' => ['sometimes', Rule::in(BrandingProfile::PRESETS)],
            'margin_top_mm' => ['sometimes', 'integer', 'between:10,120'], 'margin_bottom_mm' => ['sometimes', 'integer', 'between:10,120'],
            'accent_color' => ['sometimes', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'font_family' => ['sometimes', 'in:sans,serif,mono,urdu_nastaliq,urdu_naskh'],
            'urdu_font' => ['sometimes', 'nullable', Rule::in(UrduFonts::ids())],
            'base_font_size' => ['sometimes', 'integer', 'between:7,14'],
            'signature_layout' => ['sometimes', 'in:left,center,right,split'],
            'watermark_text' => ['nullable', 'string', 'max:60'], 'watermark_opacity' => ['sometimes', 'numeric', 'between:0,1'],
            'footer_cta_text' => ['nullable', 'string', 'max:255'], 'disclaimer' => ['nullable', 'string', 'max:1000'],
            'show_qr' => ['sometimes', 'boolean'], 'show_barcode' => ['sometimes', 'boolean'], 'show_page_numbers' => ['sometimes', 'boolean'], 'is_active' => ['sometimes', 'boolean'],
            'header_blocks' => ['sometimes', 'array'], 'header_blocks.style' => ['nullable', Rule::in(BrandingResolver::HEADER_STYLES)],
            'footer_blocks' => ['sometimes', 'array'], 'footer_blocks.style' => ['nullable', Rule::in(BrandingResolver::FOOTER_STYLES)],
            'header_blocks.*' => ['nullable'], 'footer_blocks.*' => ['nullable'],
        ]);

        // only known keys, strings only (these end up inside the PDF template)
        foreach (['header_blocks' => ['style', 'name', 'tagline', 'left', 'center', 'right'], 'footer_blocks' => ['style', 'accreditation', 'branch_line', 'left', 'center', 'right']] as $k => $allowed) {
            if (isset($data[$k])) {
                $data[$k] = collect($data[$k])->only($allowed)->map(fn ($v) => is_array($v) ? array_map(fn ($x) => mb_substr((string) $x, 0, 200), array_slice($v, 0, 4)) : mb_substr((string) $v, 0, 200))->all();
            }
        }

        if (($data['header_mode'] ?? null) === 'image' && ($p === null || $p->header_image_path === null)) {
            abort(422, 'Upload a header image before switching to image mode.');
        }

        if (($data['footer_mode'] ?? null) === 'image' && ($p === null || $p->footer_image_path === null)) {
            abort(422, 'Upload a footer image before switching to image mode.');
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function row(BrandingProfile $p): array
    {
        return $p->only(['id', 'branch_id', 'name', 'header_mode', 'footer_mode', 'letterhead_mode', 'layout_preset', 'margin_top_mm', 'margin_bottom_mm', 'accent_color', 'font_family', 'urdu_font', 'base_font_size', 'signature_layout', 'watermark_text', 'watermark_opacity', 'footer_cta_text', 'disclaimer', 'show_qr', 'show_barcode', 'show_page_numbers', 'is_active'])
            + ['has_logo' => $p->logo_path !== null, 'has_header_image' => $p->header_image_path !== null, 'has_footer_image' => $p->footer_image_path !== null, 'has_watermark_logo' => $p->watermark_logo_path !== null];
    }

    /** @return array<string, mixed> */
    private function sigRules(bool $update = false): array
    {
        $s = $update ? 'sometimes' : 'required';

        return [
            'display_name' => [$s, 'string', 'max:150'], 'qualification' => ['nullable', 'string', 'max:200'], 'designation' => ['nullable', 'string', 'max:120'],
            'registration_body' => ['nullable', 'string', 'max:80'], 'registration_no' => ['nullable', 'string', 'max:60'], 'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    private function sig(UserSignature $s): array
    {
        return $s->only(['id', 'user_id', 'display_name', 'qualification', 'designation', 'registration_body', 'registration_no', 'is_active']) + ['has_image' => $s->signature_path !== null];
    }
}
