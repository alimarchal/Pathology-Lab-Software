<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Result\UserSignature;
use App\Services\Reports\DigitalSignature;
use App\Services\Reports\ReportSignatories;
use App\Services\Reports\ReportStorage;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Digital signature stamp: the lab-level switch, and each signer's own image (uploaded or drawn), auto-sign switch and consent.
 * A signature is identity material: the image is served only to its owner or to someone who manages signature profiles, through an
 * authenticated route (never a public or guessable URL), and is never usable for anybody else's approvals (see DigitalSignature::canStamp).
 */
class DigitalSignatureController extends Controller
{
    public function __construct(private readonly DigitalSignature $stamps, private readonly ReportStorage $storage) {}

    public function settings(): JsonResponse
    {
        return response()->json(['data' => ['allowed' => $this->stamps->labAllows((string) app(CurrentTenant::class)->companyId()), 'consent_version' => DigitalSignature::CONSENT_VERSION]]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate(['allowed' => ['required', 'boolean']]);
        $this->stamps->setLabAllows((string) app(CurrentTenant::class)->companyId(), (bool) $data['allowed']);

        return $this->settings();
    }

    /** The up to three signature places under a report, in print order, each on or off. */
    public function updateSignatories(Request $request, ReportSignatories $signatories): JsonResponse
    {
        $data = $request->validate([
            'slots' => ['present', 'array', 'max:'.ReportSignatories::MAX], 'slots.*.signature_id' => ['required', 'uuid', 'distinct'], 'slots.*.active' => ['required', 'boolean'],
        ]);
        $ids = array_column($data['slots'], 'signature_id');
        // tenant-scoped: a profile of another company does not exist here
        abort_if(UserSignature::query()->whereIn('id', $ids)->count() !== count($ids), 422, 'Choose a signature from the list.');
        $company = (string) app(CurrentTenant::class)->companyId();
        $signatories->save($company, $data['slots']);

        return response()->json(['data' => ['slots' => $signatories->slots($company)]]);
    }

    public function image(Request $request, string $userSignature): Response
    {
        $s = $this->authorised($request, $userSignature);
        $bytes = $this->storage->readAsset($s->signature_disk, $s->signature_path);
        abort_if($bytes === null, 404);

        return response($bytes, 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Disposition' => 'inline; filename="signature.png"']);
    }

    public function storeImage(Request $request, string $userSignature): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:1024', 'mimes:png,jpg,jpeg', 'dimensions:min_width=60,min_height=20,max_width=4000,max_height=2000'],
            'source' => ['sometimes', 'in:upload,drawn'],
        ]);
        $s = $this->authorised($request, $userSignature);
        $this->stamps->replaceImage($s, $request->user(), (string) file_get_contents($request->file('file')->getRealPath()), (string) $request->input('source', 'upload'));

        return response()->json(['data' => BrandingController::signatureRow($s->refresh(), $request->user()->getKey())]);
    }

    public function destroyImage(Request $request, string $userSignature): JsonResponse
    {
        $s = $this->authorised($request, $userSignature);
        $this->stamps->removeImage($s, $request->user());

        return response()->json(['data' => BrandingController::signatureRow($s->refresh(), $request->user()->getKey())]);
    }

    /** PATCH {enabled, consent}: switching ON needs the signer himself, an image and the consent tick; anybody who manages profiles may switch OFF. */
    public function autoSign(Request $request, string $userSignature): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'consent' => ['sometimes', 'boolean']]);
        $s = $this->authorised($request, $userSignature);
        $this->stamps->setAutoSign($s, $request->user(), (bool) $data['enabled'], (bool) ($data['consent'] ?? false));

        return response()->json(['data' => BrandingController::signatureRow($s->refresh(), $request->user()->getKey())]);
    }

    /** The signer himself, or a user who manages signature profiles. A profile of another company does not exist for this query (tenant scope). */
    private function authorised(Request $request, string $id): UserSignature
    {
        $s = UserSignature::query()->findOrFail($id);
        abort_unless($s->user_id === $request->user()->getKey() || $request->user()->can('signatures.manage'), 403);

        return $s;
    }
}
