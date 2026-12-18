<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\RunBackup;
use App\Models\Company;
use App\Models\Ops\Backup;
use App\Services\Lab\LabAudit;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Settings > Backups (Owner only). A backup holds EVERY company on this installation, so the screen is open only when the person may see all of
 * that data: the Owner of an installation that hosts a single lab, or the platform operator. On a shared host a lab Owner never sees it.
 */
class BackupController extends Controller
{
    public function __construct(private readonly LabAudit $audit, private readonly CurrentTenant $tenant) {}

    public function show(Request $request): Response|JsonResponse
    {
        $this->authorizeBackups($request);

        $rows = Backup::query()->whereIn('status', ['running', 'succeeded', 'failed'])->orderByDesc('started_at')->limit(30)->get()->map(fn (Backup $b) => [
            'id' => $b->id, 'status' => $b->status, 'source' => $b->trigger_source, 'started_at' => $b->started_at?->toIso8601String(), 'finished_at' => $b->finished_at?->toIso8601String(),
            'size_bytes' => $b->size_bytes, 'encrypted' => $b->encrypted, 'verified_at' => $b->verified_at?->toIso8601String(), 'app_version' => $b->app_version,
            'error' => $b->status === 'failed' ? mb_substr((string) $b->error, 0, 300) : null, 'downloadable' => $b->status === 'succeeded' && $b->path !== null,
        ])->values();

        $props = [
            'backups' => $rows,
            'config' => [
                'enabled' => (bool) config('backup.enabled'), 'time' => config('backup.time'), 'passphrase_set' => (string) config('backup.passphrase') !== '',
                'disk' => config('backup.disk'), 'disk_driver' => config('filesystems.disks.'.config('backup.disk').'.driver'), 'keep' => config('backup.keep'), 'version' => config('lab.version'),
            ],
            'last_success_at' => Backup::query()->usable()->max('finished_at'),
            'last_verified_at' => Backup::query()->whereNotNull('verified_at')->max('verified_at'),
            'running' => Backup::query()->where('status', 'running')->where('started_at', '>', now()->subHours(3))->exists(),
        ];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Settings/Backups', $props);
    }

    public function run(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeBackups($request);

        if (Backup::query()->where('status', 'running')->where('started_at', '>', now()->subHours(3))->exists()) {
            return $request->expectsJson() ? response()->json(['message' => 'A backup is already running.', 'reason' => 'already_running'], 409) : back()->with('error', 'A backup is already running.');
        }

        RunBackup::dispatch($request->user()->getKey());
        $this->auditAll($request, 'backup.run_requested', 'backup', (string) $request->user()->getKey(), ['via' => 'settings']);

        return $request->expectsJson() ? response()->json(['message' => 'Backup started.'], 202) : back()->with('success', 'Backup started. It appears in the list when it finishes.');
    }

    /** A short-lived signed link; the download route re-checks the permission when the link is used. */
    public function link(Request $request, string $backup): JsonResponse
    {
        $this->authorizeBackups($request);
        $row = Backup::query()->usable()->findOrFail($backup);

        return response()->json(['url' => URL::temporarySignedRoute('settings.backups.download', now()->addMinutes((int) config('backup.download_link_minutes', 10)), ['backup' => $row->id, 'u' => $request->user()->getKey()], absolute: false)]);
    }

    public function download(Request $request, string $backup): StreamedResponse
    {
        $this->authorizeBackups($request);
        abort_unless($request->query('u') === (string) $request->user()->getKey(), 403, 'This link was issued to someone else.');
        $row = Backup::query()->usable()->findOrFail($backup);
        $disk = Storage::disk($row->disk);
        abort_unless($disk->exists($row->path), 404, 'The archive file is no longer on the backup disk.');

        $this->auditAll($request, 'backup.downloaded', 'backup', $row->id, ['size_bytes' => $row->size_bytes, 'encrypted' => $row->encrypted]);

        return $disk->download($row->path, basename($row->path), ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'no-store']);
    }

    private function authorizeBackups(Request $request): void
    {
        $user = $request->user();
        $ok = $user !== null && ! $user->isPortalUser() && ($user->isPlatformAdmin() || ($user->can('backups.manage') && $this->hostsOneCompany()));
        abort_unless($ok, 403, 'Backups are managed by the Owner of the installation.');
    }

    /** More than one company on the installation means the archive is not "this lab's data": only the platform operator may then see it. */
    private function hostsOneCompany(): bool
    {
        return $this->tenant->withoutTenancy(fn () => Company::query()->count()) === 1;
    }

    /** Recorded in the audit trail of the person's own company, or of every company (a platform operator touches all of them). */
    private function auditAll(Request $request, string $event, string $type, string $id, array $context): void
    {
        $user = $request->user();
        $companies = $user->isPlatformAdmin() ? DB::table('companies')->pluck('id')->all() : [(string) $user->company_id];
        foreach ($companies as $company) {
            $this->audit->custom((string) $company, null, $event, $type, $id, null, $context + ['by' => $user->getKey()]);
        }
    }
}
