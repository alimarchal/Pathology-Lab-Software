<?php

namespace App\Http\Controllers;

use App\Models\Platform\Attachment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Storage\AttachmentService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * File endpoints, used by the web UI (session + CSRF) and by /api/v1 (Sanctum). Always JSON except the signed download.
 * Tenant: attachables and attachments are looked up through the company scope (another lab's id = 404).
 * Permission: per attachment kind (config access.attachment_kinds), checked when the link is issued AND when it is used.
 */
class AttachmentController extends Controller
{
    public function __construct(private readonly AttachmentService $files, private readonly CurrentTenant $tenant) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['attachable_type' => ['required', Rule::in(array_keys(config('access.attachable_types')))], 'attachable_id' => ['required', 'uuid'], 'collection' => ['nullable', 'string', 'max:50']]);
        $attachable = $this->attachable($data['attachable_type'], $data['attachable_id']);

        $rows = Attachment::query()->where('attachable_type', $attachable->getMorphClass())->where('attachable_id', $attachable->getKey())->where('status', 'ready')
            ->when($data['collection'] ?? null, fn ($q, $c) => $q->where('collection', $c))->orderBy('sort_order')->orderBy('created_at')->get()
            ->filter(fn (Attachment $a) => $request->user()->can($this->files->kindForAttachment($a)['view']))
            ->map(fn (Attachment $a) => $this->resource($a))->values();

        return response()->json(['data' => $rows]);
    }

    /** Server-side upload (local disk, encrypted kinds, or S3 without presign). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'string'], 'file' => ['required', 'file'], 'attachable_type' => ['required', Rule::in(array_keys(config('access.attachable_types')))],
            'attachable_id' => ['required', 'uuid'], 'collection' => ['nullable', 'string', 'max:50'], 'caption' => ['nullable', 'string', 'max:255'],
        ]);
        $this->authorizeKind($request->user(), $data['kind'], 'upload');
        $attachable = $this->attachable($data['attachable_type'], $data['attachable_id']);

        $attachment = $this->files->store($attachable, $request->file('file'), $data['kind'], $request->user(), null, $data['caption'] ?? null, $data['collection'] ?? 'default');

        return response()->json(['data' => $this->resource($attachment)], 201);
    }

    public function initUpload(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'string'], 'filename' => ['required', 'string', 'max:255'], 'mime' => ['required', 'string', 'max:120'], 'size' => ['required', 'integer', 'min:1'],
            'checksum_sha256' => ['nullable', 'string', 'size:64', 'regex:/^[A-Fa-f0-9]+$/'], 'attachable_type' => ['required', Rule::in(array_keys(config('access.attachable_types')))],
            'attachable_id' => ['required', 'uuid'], 'collection' => ['nullable', 'string', 'max:50'], 'caption' => ['nullable', 'string', 'max:255'],
        ]);
        $this->authorizeKind($request->user(), $data['kind'], 'upload');

        return response()->json(['data' => $this->files->initUpload($this->attachable($data['attachable_type'], $data['attachable_id']), $request->user(), $data)]);
    }

    public function completeUpload(Request $request, string $attachment): JsonResponse
    {
        $row = Attachment::query()->whereKey($attachment)->firstOrFail();
        $this->authorizeKind($request->user(), $this->files->kindName($row), 'upload');

        return response()->json(['data' => $this->resource($this->files->completeUpload($row, $request->user()))]);
    }

    /** Issue a short-lived signed link (and one for the thumbnail when there is one). */
    public function link(Request $request, string $attachment): JsonResponse
    {
        $row = Attachment::query()->whereKey($attachment)->where('status', 'ready')->firstOrFail();
        $this->authorizeKind($request->user(), $this->files->kindName($row), 'view');
        $this->assertBranchAccess($request->user(), $row);

        return response()->json(['data' => [
            'download' => $this->files->signedUrl($row, $request->user()),
            'thumbnail' => $row->thumbnail_path ? $this->files->signedUrl($row, $request->user(), true) : null,
        ]]);
    }

    public function destroy(Request $request, string $attachment): JsonResponse
    {
        $row = Attachment::query()->whereKey($attachment)->firstOrFail();
        $this->authorizeKind($request->user(), $this->files->kindName($row), 'upload');
        $this->assertBranchAccess($request->user(), $row);
        $this->files->delete($row);

        return response()->json(['message' => 'File deleted.']);
    }

    /**
     * The signed download. Signature (APP_KEY HMAC, short expiry) + the user named in the link + a fresh tenant/branch/permission
     * check, so it works for browser sessions and API clients alike and dies with the user's access.
     */
    public function download(Request $request, string $attachment, AuditLogger $audit): Response
    {
        $actor = $request->user();
        $user = User::query()->whereKey((string) $request->query('u'))->where('is_active', true)->first();

        abort_if($user === null || $user->company_id === null || ($actor !== null && $actor->getKey() !== $user->getKey()), 403);

        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($user->company_id);

        try {
            return $this->tenant->runAs((string) $user->company_id, null, function () use ($attachment, $user, $request, $audit) {
                $row = Attachment::query()->whereKey($attachment)->where('status', 'ready')->firstOrFail();   // company scope: other labs = 404
                $this->authorizeKind($user, $this->files->kindName($row), 'view');
                $this->assertBranchAccess($user, $row);
                $audit->viewed($row, ['via' => 'signed-link']);

                return $this->files->download($row, $request->boolean('thumb'));
            });
        } finally {
            $registrar->setPermissionsTeamId($previous);
        }
    }

    private function authorizeKind(User $user, string $kind, string $action): void
    {
        $permission = $this->files->kind($kind)[$action];

        abort_unless($user->can($permission), 403, 'You do not have permission for this file.');

        // an API token may be narrower than its owner
        abort_if($user->currentAccessToken() !== null && ! $user->tokenCan($permission), 403, 'This token cannot do that.');
    }

    private function assertBranchAccess(User $user, Attachment $row): void
    {
        if ($row->branch_id !== null && ! in_array($row->branch_id, $this->tenant->accessibleBranchIds($user), true)) {
            abort(404);
        }
    }

    private function attachable(string $alias, string $id): Model
    {
        $class = config("access.attachable_types.{$alias}");

        return $class::query()->whereKey($id)->firstOr(fn () => throw ValidationException::withMessages(['attachable_id' => 'Record not found.']));
    }

    /** @return array<string, mixed> */
    private function resource(Attachment $a): array
    {
        return [
            'id' => $a->id, 'kind' => $this->files->kindName($a), 'collection' => $a->collection, 'original_name' => $a->original_name, 'mime_type' => $a->mime_type,
            'size_bytes' => (int) $a->size_bytes, 'checksum_sha256' => $a->checksum_sha256, 'caption' => $a->caption, 'has_thumbnail' => $a->thumbnail_path !== null,
            'encrypted' => (bool) $a->is_encrypted, 'status' => $a->status, 'uploaded_by' => $a->uploaded_by, 'created_at' => $a->created_at?->toIso8601String(),
        ];
    }
}
