<?php

namespace App\Services\Reports;

use App\Events\ReportFinalized;
use App\Exceptions\ReportHeldException;
use App\Models\Order\Order;
use App\Models\Result\Report;
use App\Models\User;
use App\Services\ReportAccessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Spatie\Permission\PermissionRegistrar;

/**
 * When a report is rendered and where it goes.
 *  finalize(): approval -> render -> encrypted store -> new version (the previous final becomes `superseded`, its PDF is kept untouched).
 *  pdf():      the stored copy is the cache; a missing / corrupted file is re-rendered transparently.
 *  regenerate(): force a re-render (e.g. the lab changed its letterhead); same version, same verification QR.
 *  release():  lets the report leave the lab; held while unpaid unless the user holds reports.release_unpaid and gives a reason.
 */
class ReportLifecycleService
{
    public function __construct(
        private readonly ReportEngine $engine,
        private readonly ReportStorage $storage,
        private readonly ReleaseGate $gate,
        private readonly ReportAccessService $access,
        private readonly ReportAudit $audit,
        private readonly VerificationLinks $links,
    ) {}

    /**
     * @param  array{is_partial?: bool, amendment_reason?: string, language?: string}  $opts
     */
    public function finalize(Order $order, User $signer, array $opts = []): Report
    {
        $report = DB::transaction(function () use ($order, $signer, $opts) {
            // serialise concurrent approvals of the same order
            Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            $previous = Report::query()->where('order_id', $order->getKey())->where('status', 'final')->lockForUpdate()->first();
            $version = ((int) Report::query()->where('order_id', $order->getKey())->max('version')) + 1;

            if ($version > 1 && empty($opts['amendment_reason']) && $previous !== null && ! ($opts['supersede_partial'] ?? false) && ! $previous->is_partial) {
                throw new InvalidArgumentException('An amendment needs a reason.');
            }

            $partial = $opts['is_partial'] ?? $this->hasPendingItems($order);

            $report = new Report(['order_id' => $order->getKey(), 'version' => $version, 'is_partial' => $partial, 'language' => $opts['language'] ?? 'en']);
            $report->forceFill([
                'status' => 'draft', 'report_no' => $this->reportNo($order, $version), 'amendment_reason' => $version > 1 ? ($opts['amendment_reason'] ?? 'Updated results') : null,
                'generated_by' => $signer->getKey(), 'generated_at' => now(),
            ]);
            $report->save();

            $verifyUrl = $this->links->ensureVerificationLink($report, $signer);
            $this->snapshotSigners($report, $order, $signer);

            $out = $this->engine->render($order, [
                'report_id' => $report->getKey(), 'report_no' => $report->report_no, 'version' => $version, 'is_partial' => $partial,
                'status' => 'final', 'amendment_reason' => $report->amendment_reason, 'verify_url' => $verifyUrl,
            ]);

            if ($out['doc']['sections'] === []) {
                throw new InvalidArgumentException('There are no approved results to print for this order.');
            }

            $stored = $this->storage->putPdf($this->storage->pdfPath((string) $order->company_id, (string) $order->branch_id, (string) $report->getKey()), $out['pdf']);

            $previous?->supersede();
            $report->finalize($signer, $stored['disk'], $stored['path'], $stored['sha256']);
            $report->forceFill(['pdf_encrypted' => true, 'page_count' => $out['pages']])->save();

            $gate = $this->gate->status($order);

            if (! $gate['held']) {
                $report->forceFill(['released_at' => now()])->save();
            }

            $this->audit->custom((string) $order->company_id, (string) $order->branch_id, 'report_finalized', $report->getMorphClass(), (string) $report->getKey(), null, ['version' => $version, 'released' => ! $gate['held']]);

            return $report;
        });

        ReportFinalized::dispatch($report, $report->released_at !== null);

        return $report;
    }

    /** Draft (PRELIMINARY) PDF of whatever is entered so far; never stored. */
    public function preview(Order $order): string
    {
        return $this->engine->render($order, ['status' => 'draft', 'include_unapproved' => true, 'verify_url' => null])['pdf'];
    }

    /** PDF bytes of a stored version (decrypted). Self-healing: missing or altered files are re-rendered. */
    public function pdf(Report $report): string
    {
        if ($report->status === 'draft') {
            throw new InvalidArgumentException('A draft report has no stored PDF.');
        }

        if ($report->pdf_path !== null && $this->storage->pdfExists($report->pdf_path)) {
            try {
                $bytes = $this->storage->getPdf($report->pdf_path);

                if ($report->pdf_sha256 === null || hash_equals($report->pdf_sha256, hash('sha256', $bytes))) {
                    return $bytes;
                }

                Log::warning('report.pdf.checksum_mismatch', ['report' => $report->getKey()]);
            } catch (\Throwable $e) {
                Log::warning('report.pdf.unreadable', ['report' => $report->getKey(), 'error' => $e::class]);
            }
        }

        if ($report->status === 'superseded') {
            // an old version cannot be rebuilt faithfully: the results it showed have been amended since
            throw new \RuntimeException('The stored PDF of a superseded version is missing or damaged; restore it from backup.');
        }

        return $this->regenerate($report, rewrite: true);
    }

    /** Re-render with the CURRENT look (letterhead / logo / signatures). Same version and the same verification QR. */
    public function regenerate(Report $report, bool $rewrite = true): string
    {
        if ($report->status !== 'final') {
            throw new InvalidArgumentException('Only the current final version can be re-rendered; older versions are frozen.');
        }

        $order = $report->order()->withoutGlobalScopes()->where('company_id', $report->company_id)->firstOrFail();
        $out = $this->engine->render($order, [
            'report_id' => $report->getKey(), 'report_no' => $report->report_no, 'version' => $report->version, 'is_partial' => $report->is_partial,
            'status' => 'final', 'amendment_reason' => $report->amendment_reason, 'verify_url' => $this->links->verificationUrl($report),
            'generated_at' => $report->generated_at,
        ]);

        if ($rewrite) {
            $path = $report->pdf_path ?: $this->storage->pdfPath((string) $report->company_id, (string) $order->branch_id, (string) $report->getKey());
            $stored = $this->storage->putPdf($path, $out['pdf']);
            $report->forceFill(['pdf_disk' => $stored['disk'], 'pdf_path' => $stored['path'], 'pdf_sha256' => $stored['sha256'], 'pdf_encrypted' => true, 'page_count' => $out['pages']])->save();
            $this->audit->custom((string) $report->company_id, (string) $order->branch_id, 'report_regenerated', $report->getMorphClass(), (string) $report->getKey());
        }

        return $out['pdf'];
    }

    /**
     * Let the report leave the lab. Paid (or not billed) -> released. Unpaid -> only with reports.release_unpaid AND a reason.
     *
     * @throws ReportHeldException
     */
    public function release(Report $report, ?User $by = null, ?string $overrideReason = null): Report
    {
        if ($report->status !== 'final') {
            throw new InvalidArgumentException('Only the current final version can be released.');
        }

        if ($report->released_at !== null) {
            return $report;
        }

        $order = $report->order()->withoutGlobalScopes()->where('company_id', $report->company_id)->firstOrFail();
        $gate = $this->gate->status($order);

        if (! $gate['held']) {
            $report->forceFill(['released_at' => now(), 'released_by' => $by?->getKey()])->save();

            return $report;
        }

        $reason = trim((string) $overrideReason);

        if ($by === null || ! $this->mayReleaseUnpaid($by, (string) $report->company_id) || mb_strlen($reason) < 5) {
            throw new ReportHeldException($gate['balance']);
        }

        $report->forceFill(['released_at' => now(), 'released_by' => $by->getKey(), 'released_unpaid' => true, 'release_note' => $reason])->save();
        $this->audit->custom((string) $report->company_id, (string) $order->branch_id, 'report_released_unpaid', $report->getMorphClass(), (string) $report->getKey(), null, ['balance' => $gate['balance'], 'reason' => $reason]);

        return $report;
    }

    /** The permission check needs the company as Spatie's team; outside a request (queue, console, tests) nobody has set it. */
    private function mayReleaseUnpaid(User $by, string $companyId): bool
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($companyId);

        try {
            return $by->unsetRelation('roles')->unsetRelation('permissions')->can('reports.release_unpaid');
        } finally {
            $registrar->setPermissionsTeamId($previous);
        }
    }

    /** Billing hook: call after a payment is posted so held reports of that order go out without staff action. */
    public function releaseIfPaid(Order $order): int
    {
        $n = 0;

        foreach (Report::query()->where('order_id', $order->getKey())->where('status', 'final')->whereNull('released_at')->get() as $report) {
            try {
                $this->release($report);
                $n++;
            } catch (ReportHeldException) {
                // still unpaid
            }
        }

        return $n;
    }

    /** Delivery paths call this: auto-releases if the order got paid meanwhile, otherwise refuses. */
    public function assertReleasable(Report $report): void
    {
        if ($report->status !== 'final') {
            throw new InvalidArgumentException('Only the current final version of a report can be sent.');
        }

        if ($report->released_at === null) {
            $this->release($report);
        }
    }

    public function reportNo(Order $order, int $version): string
    {
        $code = (string) DB::table('branches')->where('company_id', $order->company_id)->where('id', $order->branch_id)->value('code');

        return strtoupper($code).'-'.$order->order_no.($version > 1 ? '-R'.$version : '');
    }

    private function hasPendingItems(Order $order): bool
    {
        return DB::table('order_items')->where('company_id', $order->company_id)->where('order_id', $order->getKey())
            ->where('item_type', 'test')->whereNotIn('status', ['approved', 'cancelled'])->exists();
    }

    /** Freeze who signed: name / qualification / registration / signature image are copied, a later profile edit never changes a printed report. */
    private function snapshotSigners(Report $report, Order $order, User $signer): void
    {
        $cid = (string) $order->company_id;
        $ids = DB::table('results as r')->join('order_items as oi', fn ($j) => $j->on('oi.company_id', '=', 'r.company_id')->on('oi.id', '=', 'r.order_item_id'))
            ->where('r.company_id', $cid)->where('oi.order_id', $order->getKey())->whereIn('r.status', ['approved', 'amended'])->whereNotNull('r.approved_by')->distinct()->pluck('r.approved_by')->all();
        $narr = DB::table('narrative_results as n')->join('order_items as oi', fn ($j) => $j->on('oi.company_id', '=', 'n.company_id')->on('oi.id', '=', 'n.order_item_id'))
            ->where('n.company_id', $cid)->where('oi.order_id', $order->getKey())->whereIn('n.status', ['approved', 'amended'])->whereNotNull('n.approved_by')->distinct()->pluck('n.approved_by')->all();

        $userIds = array_slice(array_values(array_unique([...$ids, ...$narr, $signer->getKey()])), 0, 5);
        $profiles = DB::table('user_signatures')->where('company_id', $cid)->where('is_active', true)->whereNull('deleted_at')->whereIn('user_id', $userIds)->get()->keyBy('user_id');
        $names = DB::table('users')->where('company_id', $cid)->whereIn('id', $userIds)->pluck('name', 'id');

        foreach ($userIds as $i => $uid) {
            $p = $profiles->get($uid);
            DB::table('report_signers')->insert([
                'id' => (string) Str::uuid7(), 'company_id' => $cid, 'report_id' => $report->getKey(), 'user_id' => $uid, 'signature_id' => $p?->id,
                'role' => $uid === $signer->getKey() ? 'approver' : 'co_signer', 'sort_order' => $i,
                'signer_name' => $p->display_name ?? $names[$uid] ?? 'Authorised signatory', 'qualification' => $p->qualification ?? null, 'designation' => $p->designation ?? null,
                'registration_no' => ($p->registration_no ?? null) ? trim(($p->registration_body ?: 'Reg.').' No. '.$p->registration_no) : null,
                'signature_disk' => $p->signature_disk ?? null, 'signature_path' => $p->signature_path ?? null, 'signed_at' => now(),
            ]);
        }
    }
}
