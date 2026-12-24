<?php

namespace App\Services\Reports;

use App\Events\ReportFinalized;
use App\Events\ReportReleased;
use App\Exceptions\ReportHeldException;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Party\Patient;
use App\Models\Result\Report;
use App\Models\User;
use App\Services\Ai\AiAnalysisPresenter;
use App\Services\Catalog\ClinicalSignoffService;
use App\Services\PatientPortalService;
use App\Services\ReportAccessService;
use App\Services\Reports\Split\ReportGroup;
use App\Services\Reports\Split\ReportGrouper;
use App\Support\Lab\LabSettings;
use Carbon\CarbonImmutable;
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
 *
 * Report groups (addendum 21.2): an order prints as one report ('all') or as several (per department / per test, see ReportGrouper). Every group
 * has its OWN report number, version chain (amendment / partial -> complete), QR link, release gate, signer(s) and delivery. One final per
 * (order, group). The invoice is untouched: still one per order.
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
        private readonly ReportGrouper $grouper,
    ) {}

    /**
     * Issue the report(s) of an order. Returns the first one (the only one in `combined` mode); use finalizeAll() for the whole visit.
     *
     * @param  array{is_partial?: bool, amendment_reason?: string, language?: string, groups?: list<string>, only_changed?: bool}  $opts
     */
    public function finalize(Order $order, User $signer, array $opts = []): Report
    {
        return $this->finalizeAll($order, $signer, $opts)[0];
    }

    /**
     * One report per report group that has approved results. A group is skipped (not an error) when it has nothing approved yet; with
     * `only_changed` a group whose final report is still up to date is skipped too, so approving the radiology report never amends the CBC.
     *
     * @param  array{is_partial?: bool, amendment_reason?: string, language?: string, groups?: list<string>, only_changed?: bool}  $opts
     * @return non-empty-list<Report>
     */
    public function finalizeAll(Order $order, User $signer, array $opts = []): array
    {
        $all = $this->grouper->groupsFor($order);
        $wanted = isset($opts['groups']) ? array_flip($opts['groups']) : null;
        $reports = [];

        foreach ($all as $group) {
            if ($wanted !== null && ! isset($wanted[$group->key])) {
                continue;
            }

            if (! $this->hasApprovedContent($order, $group->itemIds)) {
                continue;
            }

            if (($opts['only_changed'] ?? false) && ! $this->isStale($order, $group)) {
                continue;
            }

            // clinical sign-off: with "Block approval while ranges are unreviewed" on, a report is not issued while one of its results uses an unreviewed range
            if (ClinicalSignoffService::blockEnabled()) {
                $hits = app(ClinicalSignoffService::class)->unreviewedForItems((string) $order->company_id, $group->itemIds);
                if ($hits !== []) {
                    ClinicalSignoffService::refuse($hits, 'issue this report');
                }
            }

            $reports[] = $this->finalizeGroup($order, $signer, $group, $opts);
        }

        if ($reports === []) {
            throw new InvalidArgumentException('There are no approved results to print for this order.');
        }

        // the lab switched the split mode: finals of groups that no longer exist were re-issued under the new groups
        if ($wanted === null) {
            $this->supersedeOrphans($order, array_map(fn (ReportGroup $g) => $g->key, $all));
        }

        foreach ($reports as $report) {
            ReportFinalized::dispatch($report, $report->released_at !== null);
        }

        return $reports;
    }

    /** @param  array<string, mixed>  $opts */
    private function finalizeGroup(Order $order, User $signer, ReportGroup $group, array $opts): Report
    {
        return DB::transaction(function () use ($order, $signer, $group, $opts) {
            // serialise concurrent approvals of the same order
            Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            $previous = Report::query()->where('order_id', $order->getKey())->where('group_key', $group->key)->where('status', 'final')->lockForUpdate()->first();
            $version = ((int) Report::query()->where('order_id', $order->getKey())->where('group_key', $group->key)->max('version')) + 1;

            if ($version > 1 && empty($opts['amendment_reason']) && $previous !== null && ! ($opts['supersede_partial'] ?? false) && ! $previous->is_partial) {
                throw new InvalidArgumentException('An amendment needs a reason.');
            }

            $partial = $opts['is_partial'] ?? $this->hasPendingItems($order, $group->itemIds);

            $report = new Report(['order_id' => $order->getKey(), 'version' => $version, 'is_partial' => $partial, 'language' => $opts['language'] ?? 'en']);
            $report->forceFill([
                'status' => 'draft', 'report_no' => $this->reportNo($order, $version, $group), 'amendment_reason' => $version > 1 ? ($opts['amendment_reason'] ?? 'Updated results') : null,
                'group_key' => $group->key, 'group_label' => $group->label, 'department_id' => $group->departmentId,
                'generated_by' => $signer->getKey(), 'generated_at' => now(),
            ]);
            $ai = $this->aiPayload($order, $group, $opts);
            $report->forceFill(['ai_print' => $ai]);
            $report->save();

            DB::table('report_items')->insert(array_map(fn (string $id) => ['company_id' => $order->company_id, 'report_id' => $report->getKey(), 'order_item_id' => $id, 'created_at' => now()], $group->itemIds));

            $verifyUrl = $this->links->ensureVerificationLink($report, $signer);
            $this->snapshotSigners($report, $order, $signer, $group->itemIds, ! $group->isCombined());

            $out = $this->engine->render($order, [
                'report_id' => $report->getKey(), 'report_no' => $report->report_no, 'version' => $version, 'is_partial' => $partial,
                'status' => 'final', 'amendment_reason' => $report->amendment_reason, 'verify_url' => $verifyUrl,
                'item_ids' => $group->itemIds, 'group_label' => $group->label, 'ai' => $ai, 'portal' => $this->portalBlock($order, issue: true),
            ]);

            if ($out['doc']['sections'] === []) {
                throw new InvalidArgumentException('There are no approved results to print for this order.');
            }

            $stored = $this->storage->putPdf($this->storage->pdfPath((string) $order->company_id, (string) $order->branch_id, (string) $report->getKey()), $out['pdf']);

            $previous?->supersede();
            $report->finalize($signer, $stored['disk'], $stored['path'], $stored['sha256']);
            $report->forceFill(['pdf_encrypted' => true, 'page_count' => $out['pages']])->save();

            $gate = $this->gate->status($order, $group->itemIds);

            if (! $gate['held']) {
                $report->forceFill(['released_at' => now()])->save();
            }

            $this->audit->custom((string) $order->company_id, (string) $order->branch_id, 'report_finalized', $report->getMorphClass(), (string) $report->getKey(), null, ['version' => $version, 'group' => $group->key, 'released' => ! $gate['held']]);

            return $report;
        });
    }

    /**
     * The accepted AI interpretation to print at the very end of THIS report, frozen into the report (reports.ai_print) so a re-render never
     * swaps in a newer analysis. Printed when the doctor accepted it with 'Print on report'; the company / branch setting `reports.print_ai_interpretation` can switch it off (default on) and opts['print_ai'] overrides;
     * an analysis tied to one test prints on the report that carries that test, one of the whole visit on every report of the visit that has none of its own.
     *
     * @return array<string, mixed>|null
     */
    private function aiPayload(Order $order, ReportGroup $group, array $opts): ?array
    {
        $on = $opts['print_ai'] ?? $this->settingOn((string) $order->company_id, $order->branch_id, 'reports.print_ai_interpretation', true);

        return $on ? app(AiAnalysisPresenter::class)->printable($order, $group->itemIds) : null;
    }

    /**
     * The doctor switched "Print on report" on or off after the report was issued: put the accepted text into the final report(s) of the visit, or
     * take it out, and write the PDF again. Same version and number, because no result changes; audited. A report whose results were corrected after
     * it was issued is left alone: it needs a new version anyway, and the new version picks the text up by itself.
     *
     * @return int reports written again
     */
    public function syncAi(Order $order): int
    {
        $on = $this->settingOn((string) $order->company_id, $order->branch_id, 'reports.print_ai_interpretation', true);
        $done = 0;

        foreach (Report::query()->where('order_id', $order->getKey())->where('status', 'final')->orderBy('created_at')->orderBy('id')->get() as $report) {
            $items = $this->itemIdsOf($report);
            $payload = $on ? app(AiAnalysisPresenter::class)->printable($order, $items) : null;
            $latest = $this->approvalStamp($order, $items ?? OrderItem::query()->where('order_id', $order->getKey())->pluck('id')->all())['latest'];
            $corrected = $latest !== null && CarbonImmutable::parse($latest)->startOfSecond()->greaterThan($report->generated_at);

            if ($corrected || [$payload['analysis_id'] ?? null, $payload['print_language'] ?? null] === [$report->ai_print['analysis_id'] ?? null, $report->ai_print['print_language'] ?? null]) {
                continue;
            }

            $report->forceFill(['ai_print' => $payload])->save();
            $this->regenerate($report);
            $this->audit->custom((string) $report->company_id, (string) $order->branch_id, $payload === null ? 'report_ai_removed' : 'report_ai_added', $report->getMorphClass(), (string) $report->getKey(), null, ['analysis_id' => $payload['analysis_id'] ?? null]);
            $done++;
        }

        return $done;
    }

    /**
     * The "Online access" block (addendum 19): portal address, login ID, and the temporary password while it is unused. Issuing a report creates the
     * patient's portal login when the company allows it (setting `portal.auto_issue_on_report`); a reprint never creates one, it shows what exists now.
     *
     * @return array<string, mixed>|null
     */
    private function portalBlock(Order $order, bool $issue): ?array
    {
        $print = (bool) LabSettings::get('reports.print_portal_credentials', false);
        $create = $issue && LabSettings::get('portal.auto_issue_on_report', true);

        if ((! $print && ! $create) || ($patient = Patient::query()->find($order->patient_id)) === null) {
            return null;
        }

        $portal = app(PatientPortalService::class);

        if ($create) {
            $portal->ensureAccount($patient);
        }

        return $print ? $portal->printBlock($patient) : null;
    }

    private function settingOn(string $companyId, ?string $branchId, string $key, bool $default = false): bool
    {
        $v = DB::table('settings')->where('company_id', $companyId)->where('key', $key)
            ->where(fn ($q) => $q->whereNull('branch_id')->when($branchId, fn ($w) => $w->orWhere('branch_id', $branchId)))->orderByRaw('branch_id IS NULL')->value('value');

        return $v === null ? $default : (bool) json_decode((string) $v, true);
    }

    /** @param  list<string>  $liveGroupKeys */
    private function supersedeOrphans(Order $order, array $liveGroupKeys): void
    {
        DB::transaction(function () use ($order, $liveGroupKeys) {
            $orphans = Report::query()->where('order_id', $order->getKey())->where('status', 'final')->whereNotIn('group_key', $liveGroupKeys)->lockForUpdate()->get();

            foreach ($orphans as $old) {
                $old->supersede();
                $this->audit->custom((string) $order->company_id, (string) $order->branch_id, 'report_superseded_by_split_change', $old->getMorphClass(), (string) $old->getKey());
            }
        });
    }

    /** The report groups of an order as the UI lists them: group, its current final report (if any) and what is still missing. */
    public function groupsOverview(Order $order): array
    {
        $finals = Report::query()->where('order_id', $order->getKey())->where('status', 'final')->get()->keyBy('group_key');

        return array_map(function (ReportGroup $g) use ($order, $finals) {
            $r = $finals->get($g->key);

            return $g->toArray() + [
                'has_approved' => $this->hasApprovedContent($order, $g->itemIds), 'pending' => $this->hasPendingItems($order, $g->itemIds),
                'report_id' => $r?->getKey(), 'report_no' => $r?->report_no, 'released' => $r?->released_at !== null, 'stale' => $this->isStale($order, $g),
            ];
        }, $this->grouper->groupsFor($order));
    }

    /** Draft (PRELIMINARY) PDF of whatever is entered so far; never stored. */
    public function preview(Order $order, ?string $groupKey = null, string $colourMode = 'colour'): string
    {
        $extra = [];

        if ($groupKey !== null) {
            $group = collect($this->grouper->groupsFor($order))->firstWhere('key', $groupKey) ?? throw new InvalidArgumentException('Unknown report group.');
            $extra = ['item_ids' => $group->itemIds, 'group_label' => $group->label];
        }

        // the accepted AI text shows in the preview as it will on the report
        $on = $this->settingOn((string) $order->company_id, $order->branch_id, 'reports.print_ai_interpretation', true);
        $ai = $on ? app(AiAnalysisPresenter::class)->printable($order, $extra['item_ids'] ?? null) : null;

        return $this->engine->render($order, ['status' => 'draft', 'include_unapproved' => true, 'verify_url' => null, 'colour_mode' => $colourMode, 'ai' => $ai] + $extra)['pdf'];
    }

    /** PDF bytes of a stored version (decrypted). Self-healing: missing or altered files are re-rendered. */
    public function pdf(Report $report, string $colourMode = 'colour'): string
    {
        // mono is a print-time rendering of the same frozen content (same version, same QR); it is never stored
        if ($colourMode === 'mono' && $report->status === 'final') {
            return $this->regenerate($report, rewrite: false, colourMode: 'mono');
        }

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
    public function regenerate(Report $report, bool $rewrite = true, string $colourMode = 'colour'): string
    {
        if ($report->status !== 'final') {
            throw new InvalidArgumentException('Only the current final version can be re-rendered; older versions are frozen.');
        }

        $order = $report->order()->withoutGlobalScopes()->where('company_id', $report->company_id)->firstOrFail();
        $items = $this->itemIdsOf($report);
        $out = $this->engine->render($order, [
            'report_id' => $report->getKey(), 'report_no' => $report->report_no, 'version' => $report->version, 'is_partial' => $report->is_partial,
            'status' => 'final', 'amendment_reason' => $report->amendment_reason, 'verify_url' => $this->links->verificationUrl($report),
            'generated_at' => $report->generated_at, 'group_label' => $report->group_label, 'ai' => $report->ai_print, 'portal' => $this->portalBlock($order, issue: false), 'colour_mode' => $colourMode,
        ] + ($items === null ? [] : ['item_ids' => $items]));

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
        $gate = $this->gate->status($order, $this->itemIdsOf($report));

        if (! $gate['held']) {
            $report->forceFill(['released_at' => now(), 'released_by' => $by?->getKey()])->save();
            ReportReleased::dispatch($report);

            return $report;
        }

        $reason = trim((string) $overrideReason);

        if ($by === null || ! $this->mayReleaseUnpaid($by, (string) $report->company_id) || mb_strlen($reason) < 5) {
            throw new ReportHeldException($gate['balance']);
        }

        $report->forceFill(['released_at' => now(), 'released_by' => $by->getKey(), 'released_unpaid' => true, 'release_note' => $reason])->save();
        $this->audit->custom((string) $report->company_id, (string) $order->branch_id, 'report_released_unpaid', $report->getMorphClass(), (string) $report->getKey(), null, ['balance' => $gate['balance'], 'reason' => $reason]);
        ReportReleased::dispatch($report);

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

    /** "{branch}-{order no}" for the combined report, "{branch}-{order no}-{DEPT or TEST code}" for a split one, "-R{n}" from the 2nd version. */
    public function reportNo(Order $order, int $version, ?ReportGroup $group = null): string
    {
        $code = (string) DB::table('branches')->where('company_id', $order->company_id)->where('id', $order->branch_id)->value('code');
        $base = strtoupper($code).'-'.$order->order_no;
        $suffix = $group === null || $group->isCombined() ? '' : '-'.preg_replace('/[^A-Z0-9]+/', '', $group->suffix);

        if ($group !== null && $group->mode === 'per_test') {
            // the same test twice on one visit must still get two numbers
            $n = 1;
            $candidate = $suffix;

            while (DB::table('reports')->where('company_id', $order->company_id)->where('order_id', $order->getKey())->where('group_key', '<>', $group->key)
                ->where(fn ($q) => $q->where('report_no', $base.$candidate)->orWhere('report_no', 'like', $base.$candidate.'-R%'))->exists()) {
                $candidate = $suffix.'-'.(++$n);
            }

            $suffix = $candidate;
        }

        return $base.$suffix.($version > 1 ? '-R'.$version : '');
    }

    /** @return list<string>|null the order lines this report prints (null = legacy report: every line of the order) */
    public function itemIdsOf(Report $report): ?array
    {
        $ids = DB::table('report_items')->where('company_id', $report->company_id)->where('report_id', $report->getKey())->pluck('order_item_id')->all();

        return $ids === [] ? null : $ids;
    }

    /**
     * True when this group could be issued right now without human choices: nothing approved is missing, nothing is still pending in it and no
     * final report exists yet (re-issues of an existing report are amendments and need a person's reason, so they are never automatic).
     */
    public function readyForFirstIssue(Order $order, ReportGroup $group): bool
    {
        return $group->itemIds !== []
            && ! Report::query()->where('order_id', $order->getKey())->where('group_key', $group->key)->where('status', 'final')->exists()
            && ! $this->hasPendingItems($order, $group->itemIds)
            && $this->hasApprovedContent($order, $group->itemIds);
    }

    /** @param  list<string>  $itemIds */
    private function hasPendingItems(Order $order, array $itemIds): bool
    {
        return DB::table('order_items')->where('company_id', $order->company_id)->where('order_id', $order->getKey())->whereIn('id', $itemIds)
            ->where('item_type', 'test')->whereNotIn('status', ['approved', 'cancelled'])->exists();
    }

    /** @param  list<string>  $itemIds */
    private function hasApprovedContent(Order $order, array $itemIds): bool
    {
        return $this->approvalStamp($order, $itemIds)['count'] > 0;
    }

    /** @param  list<string>  $itemIds @return array{count: int, latest: ?string} */
    private function approvalStamp(Order $order, array $itemIds): array
    {
        if ($itemIds === []) {
            return ['count' => 0, 'latest' => null];
        }

        $in = implode(',', array_fill(0, count($itemIds), '?'));
        $row = DB::selectOne(
            "SELECT sum(n) AS n, max(t) AS t FROM (
                SELECT count(*) AS n, max(updated_at) AS t FROM results WHERE company_id = ? AND order_item_id IN ({$in}) AND status IN ('approved','amended')
                UNION ALL
                SELECT count(*), max(updated_at) FROM narrative_results WHERE company_id = ? AND order_item_id IN ({$in}) AND status IN ('approved','amended')
             ) x",
            [$order->company_id, ...$itemIds, $order->company_id, ...$itemIds],
        );

        return ['count' => (int) $row->n, 'latest' => $row->t];
    }

    /** True when the group has no final report yet, prints other lines than the final did, or has results approved / amended after it was issued. */
    private function isStale(Order $order, ReportGroup $group): bool
    {
        $final = Report::query()->where('order_id', $order->getKey())->where('group_key', $group->key)->where('status', 'final')->first();

        if ($final === null) {
            return true;
        }

        $printed = $this->itemIdsOf($final) ?? [];
        $now = $group->itemIds;
        sort($printed);
        sort($now);

        if ($printed !== $now) {
            return true;
        }

        $latest = $this->approvalStamp($order, $now)['latest'];

        // generated_at is stored to the second while updated_at carries microseconds: compare at whole seconds or a fresh report looks stale
        return $latest !== null && CarbonImmutable::parse($latest)->startOfSecond()->greaterThan($final->generated_at);
    }

    /**
     * Freeze who signed: name / qualification / registration / signature image are copied, a later profile edit never changes a printed report.
     * A split report is signed by the people who approved ITS lines (radiology -> the radiologist), plus the finalizing user only when nobody else did.
     * When the lab chose signature places (ReportSignatories) exactly those print, in that order; an approver who is not among them stays on record
     * with printed = false, and a chosen person who approved nothing here gets a blank line, never a signature image.
     *
     * @param  list<string>  $itemIds
     */
    private function snapshotSigners(Report $report, Order $order, User $signer, array $itemIds, bool $onlyOwnApprovers): void
    {
        $cid = (string) $order->company_id;
        $ids = DB::table('results as r')->join('order_items as oi', fn ($j) => $j->on('oi.company_id', '=', 'r.company_id')->on('oi.id', '=', 'r.order_item_id'))
            ->where('r.company_id', $cid)->where('oi.order_id', $order->getKey())->whereIn('oi.id', $itemIds)->whereIn('r.status', ['approved', 'amended'])->whereNotNull('r.approved_by')->distinct()->pluck('r.approved_by')->all();
        $narr = DB::table('narrative_results as n')->join('order_items as oi', fn ($j) => $j->on('oi.company_id', '=', 'n.company_id')->on('oi.id', '=', 'n.order_item_id'))
            ->where('n.company_id', $cid)->where('oi.order_id', $order->getKey())->whereIn('oi.id', $itemIds)->whereIn('n.status', ['approved', 'amended'])->whereNotNull('n.approved_by')->distinct()->pluck('n.approved_by')->all();

        $own = array_values(array_unique([...$ids, ...$narr]));
        $userIds = $onlyOwnApprovers && $own !== [] ? $own : array_values(array_unique([...$own, $signer->getKey()]));
        $userIds = array_slice($userIds, 0, 5);
        $primary = in_array($signer->getKey(), $userIds, true) ? $signer->getKey() : ($userIds[0] ?? $signer->getKey());
        $approvers = $userIds;
        $chosen = array_column(app(ReportSignatories::class)->chosen($cid), 'user_id');
        $userIds = array_values(array_unique([...$chosen, ...$approvers]));
        $profiles = DB::table('user_signatures')->where('company_id', $cid)->where('is_active', true)->whereNull('deleted_at')->whereIn('user_id', $userIds)->get()->keyBy('user_id');
        $names = DB::table('users')->where('company_id', $cid)->whereIn('id', $userIds)->pluck('name', 'id');
        $stamps = app(DigitalSignature::class);
        $labAllows = $stamps->labAllows($cid);
        $now = now();

        foreach ($userIds as $i => $uid) {
            $p = $profiles->get($uid);
            // the stamp is applied only for a person who really approved lines of THIS report, with his own switch + consent, and the lab's switch on
            $stamp = $p !== null && in_array($uid, $own, true) && $stamps->canStamp($p, $labAllows);
            DB::table('report_signers')->insert([
                'id' => (string) Str::uuid7(), 'company_id' => $cid, 'report_id' => $report->getKey(), 'user_id' => $uid, 'signature_id' => $p?->id,
                'role' => match (true) {
                    $uid === $primary => 'approver', in_array($uid, $approvers, true) => 'co_signer', default => 'signatory'
                }, 'sort_order' => $i, 'printed' => $chosen === [] || in_array($uid, $chosen, true),
                'signer_name' => $p->display_name ?? $names[$uid] ?? 'Authorised signatory', 'qualification' => $p->qualification ?? null, 'designation' => $p->designation ?? null,
                'registration_no' => ($p->registration_no ?? null) ? trim(($p->registration_body ?: 'Reg.').' No. '.$p->registration_no) : null,
                'signature_disk' => $stamp ? $p->signature_disk : null, 'signature_path' => $stamp ? $p->signature_path : null, 'signature_sha256' => $stamp ? $p->signature_sha256 : null,
                'stamped' => $stamp, 'stamp_ref' => $stamp ? $stamps->reference((string) $report->getKey(), $uid, (int) $report->version) : null,
                'consent_at' => $stamp ? $p->consent_at : null, 'signed_at' => $now,
            ]);
        }
    }
}
