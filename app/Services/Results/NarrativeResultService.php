<?php

namespace App\Services\Results;

use App\Events\Lab\ResultAmended;
use App\Exceptions\LabRuleViolation;
use App\Models\Catalog\NarrativeTemplate;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Platform\Attachment;
use App\Models\Result\CriticalNotification;
use App\Models\Result\NarrativeResult;
use App\Models\User;
use App\Notifications\ResultReadyToApprove;
use App\Notifications\ResultReadyToVerify;
use App\Services\AuditLogger;
use App\Services\Lab\LabNotifier;
use App\Services\Lab\OrderStatusSync;
use App\Services\Reports\AutoFinalizeService;
use App\Support\Storage\EncryptedStorage;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Ultrasound / X-ray / ECG / echo / histopathology style reports: load the ready template (defaults = proposed "normal" text), edit what differs,
 * add measurements and images, impression, sign (enter -> verify -> approve with the department's permissions), amend with reason.
 *
 * Default text is a proposal, never a result: every section that still holds untouched template text is flagged `is_default` until the
 * reporter confirms it (per section or "confirm all as normal", both audited, or by editing it). The impression is never prefilled; the template's
 * normal impression is inserted only by an explicit, logged action. Submit / verify / approve are blocked server-side while a section is
 * unconfirmed or a required field is empty. Amendments keep the confirmations (they live in the sections snapshot).
 */
class NarrativeResultService
{
    private const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const MAX_IMAGE_BYTES = 15 * 1024 * 1024;

    private const MAX_IMAGES = 40;

    public function __construct(private WorkflowResolver $workflow, private OrderStatusSync $status, private LabNotifier $notifier, private EncryptedStorage $storage, private CurrentTenant $tenant) {}

    /** The report as it would open: the saved one, or a template preview (nothing is created by merely looking). */
    public function load(OrderItem $item, ?User $user = null): array
    {
        [$line, $template, $wf] = $this->context($item->id);
        $o = DB::table('orders as o')->forCompany()->join('patients as p', 'p.id', '=', 'o.patient_id')->where('o.id', $line->order_id)->first(['o.id', 'o.order_no', 'o.priority', 'p.name', 'p.mrn', 'p.sex', 'p.dob']);
        $result = NarrativeResult::query()->where('order_item_id', $item->id)->first();
        $sections = $result?->sections ?? $this->templateSections($template);

        return [
            'order_item_id' => $item->id, 'test' => ['id' => $line->test_id, 'name' => $line->name, 'kind' => $line->kind], 'template' => ['id' => $template->id, 'name' => $template->name, 'modality' => $template->modality, 'version' => $template->version, 'review_status' => $template->review_status],
            'status' => $result?->status ?? 'not_started', 'sections' => $sections, 'impression' => $result?->impression, 'normal_impression' => $template->impression_default,
            'impression_source' => $result?->impression_source, 'impression_inserted_at' => $result?->impression_inserted_at?->toIso8601String(), 'confirm_all_at' => $result?->confirm_all_at?->toIso8601String(),
            'unconfirmed' => count($this->unconfirmed($sections)), 'recommendation' => $result === null ? $template->recommendation_default : $result->recommendation,
            'is_critical' => (bool) $result?->is_critical, 'critical_called' => $result?->critical_notified_at !== null,
            'images' => $result === null ? [] : $result->attachments()->orderBy('sort_order')->get(['id', 'original_name', 'mime_type', 'size_bytes', 'caption', 'sort_order'])->all(),
            'id' => $result?->id,
            'order' => ['id' => $o->id, 'order_no' => $o->order_no, 'priority' => $o->priority],
            'patient' => ['name' => $o->name, 'mrn' => $o->mrn, 'sex' => $o->sex, 'dob' => $o->dob],
            'requires_verification' => (bool) $wf['requires_verification'],
            'can' => $user === null ? null : ['enter' => $user->can($wf['enter_permission']), 'verify' => $user->can($wf['verify_permission']), 'approve' => $user->can($wf['approve_permission']), 'amend' => $user->can($wf['imaging'] ? 'imaging.amend' : 'results.amend'), 'notify_critical' => $user->can('results.notify_critical')],
        ];
    }

    /** Save text/measurements (draft or entered state). Only keys of the template are accepted. */
    public function save(OrderItem $item, array $values, ?string $impression, ?string $recommendation, bool $critical, User $by): NarrativeResult
    {
        return DB::transaction(function () use ($item, $values, $impression, $recommendation, $critical, $by) {
            [$line, $template, $wf] = $this->context($item->id);
            $this->guard($by, $wf['enter_permission'], $line->name);
            $result = $this->lockedOrStart($item->id, $template);

            if (! in_array($result->status, ['draft', 'entered'], true)) {
                throw new LabRuleViolation('A verified or released report can only be changed through an amendment.', 'use_amend', 409);
            }

            $sections = $this->mergeValues($result->sections, $values, $by);
            $newImpression = $impression ?? $result->impression;
            $result->forceFill([
                'sections' => $sections, 'impression' => $newImpression, 'recommendation' => $recommendation ?? $result->recommendation, 'is_critical' => $critical,
                'impression_source' => trim((string) $newImpression) === '' ? null : ($newImpression === $result->impression ? $result->impression_source : 'typed'),
            ])->save();
            $this->touchItem($item->id, 'in_progress', ['pending', 'sample_collected']);

            return $result->refresh();
        });
    }

    /** Hand the report over for verification (draft -> entered). Required sections must be filled, default text confirmed and the impression written. */
    public function submit(OrderItem $item, User $by): NarrativeResult
    {
        return DB::transaction(function () use ($item, $by) {
            [$line, $template, $wf] = $this->context($item->id);
            $this->guard($by, $wf['enter_permission'], $line->name);
            $result = $this->lockedOrStart($item->id, $template);

            $this->assertReportable($result);

            $this->wrap(fn () => $result->markEntered($by));
            $this->touchItem($item->id, 'resulted');
            $orderRow = DB::table('orders')->forCompany()->where('id', $line->order_id)->first(['id', 'order_no', 'branch_id']);
            $needsVerify = $wf['requires_verification'];
            $this->notifier->toPermission($needsVerify ? $wf['verify_permission'] : $wf['approve_permission'], $needsVerify ? new ResultReadyToVerify($orderRow->id, $orderRow->order_no, 1) : new ResultReadyToApprove($orderRow->id, $orderRow->order_no, 1), $orderRow->branch_id, [$by->getKey()]);

            return $result->refresh();
        });
    }

    public function verify(OrderItem $item, User $by): NarrativeResult
    {
        return DB::transaction(function () use ($item, $by) {
            [$line, , $wf] = $this->context($item->id);
            $this->guard($by, $wf['verify_permission'], $line->name);
            $result = NarrativeResult::query()->where('order_item_id', $item->id)->lockForUpdate()->firstOrFail();
            $this->assertReportable($result);

            if (! $wf['requires_verification']) {
                throw new LabRuleViolation('This department does not use a verification step.', 'verification_not_required');
            }
            if ($result->entered_by === $by->getKey() && ! $wf['allow_self_verification']) {
                throw new LabRuleViolation('You entered this report; someone else must verify it.', 'self_verification', 403);
            }
            $this->wrap(fn () => $result->markVerified($by));
            $this->touchItem($item->id, 'verified');
            $this->notifier->toPermission($wf['approve_permission'], new ResultReadyToApprove($line->order_id, (string) DB::table('orders')->forCompany()->where('id', $line->order_id)->value('order_no'), 1), null, [$by->getKey()]);

            return $result->refresh();
        });
    }

    /** Sign the report. Critical findings need the call logged first; the signer must differ from enterer/verifier unless self-approval is on. */
    public function approve(OrderItem $item, User $by): NarrativeResult
    {
        return DB::transaction(function () use ($item, $by) {
            [$line, , $wf] = $this->context($item->id);
            $this->guard($by, $wf['approve_permission'], $line->name);
            $result = NarrativeResult::query()->where('order_item_id', $item->id)->lockForUpdate()->firstOrFail();
            $this->assertReportable($result);

            if ($result->status === 'entered' && $wf['requires_verification']) {
                throw new LabRuleViolation('The report must be verified before it is signed.', 'not_verified');
            }
            if (! WorkflowResolver::allowSelfApproval() && $result->entered_by === $by->getKey()) {
                // a radiologist who reports alone is the normal case: a department that skips verification and allows self verification lets the reporter sign
                if (! ($wf['allow_self_verification'] && ! $wf['requires_verification'])) {
                    throw new LabRuleViolation('You wrote this report; someone else must sign it.', 'self_approval', 403);
                }
            }
            if ($result->is_critical && $result->critical_notified_at === null) {
                throw new LabRuleViolation('A critical finding needs a documented phone call before the report is signed.', 'critical_call_required');
            }
            if ($result->status === 'entered') {
                $result->forceFill(['verified_by' => $by->getKey(), 'verified_at' => now(), 'status' => 'verified'])->save();
            }
            $this->wrap(fn () => $result->markApproved($by));
            $this->touchItem($item->id, 'approved');
            app(AutoFinalizeService::class)->afterApproval(Order::query()->findOrFail($line->order_id), $by);

            return $result->refresh();
        });
    }

    public function logCriticalCall(OrderItem $item, User $by, string $calledTo, string $role, bool $readBack, ?string $contact = null, ?string $notes = null): NarrativeResult
    {
        if (! $by->can('results.notify_critical')) {
            throw new LabRuleViolation('You are not allowed to log critical calls.', 'forbidden', 403);
        }
        if (! $readBack) {
            throw new LabRuleViolation('The recipient must read the critical finding back.', 'read_back_required');
        }

        return DB::transaction(function () use ($item, $by, $calledTo, $role, $contact, $notes) {
            $result = NarrativeResult::query()->where('order_item_id', $item->id)->lockForUpdate()->firstOrFail();
            if (! $result->is_critical) {
                throw new LabRuleViolation('This report is not marked critical.', 'not_critical');
            }
            $at = now();
            CriticalNotification::create([
                'narrative_result_id' => $result->id, 'called_by' => $by->getKey(), 'called_at' => $at, 'called_to_name' => $calledTo, 'called_to_role' => $role,
                'called_to_contact' => $contact, 'outcome' => 'reached', 'read_back_confirmed' => true, 'read_back_at' => $at, 'notes' => $notes,
            ]);
            $result->forceFill(['critical_notified_at' => $at])->save();

            return $result->refresh();
        });
    }

    public function amend(OrderItem $item, array $values, ?string $impression, ?string $recommendation, string $reason, User $by): NarrativeResult
    {
        if (! $by->can(WorkflowResolver::scopeOfItem($item->id).'.amend')) {
            throw new LabRuleViolation('You are not allowed to amend reports.', 'forbidden', 403);
        }

        return DB::transaction(function () use ($item, $values, $impression, $recommendation, $reason, $by) {
            $result = NarrativeResult::query()->where('order_item_id', $item->id)->lockForUpdate()->firstOrFail();
            $sections = $this->mergeValues($result->sections, $values, $by);
            $newImpression = $impression ?? $result->impression;
            if (trim((string) $newImpression) === '') {
                throw new LabRuleViolation('The impression cannot be empty.', 'impression_required');
            }
            $this->assertSectionsReady($sections);
            $oldImpression = $result->impression;
            $this->wrap(fn () => $result->amend($sections, $newImpression, $reason, $by, $recommendation ?? $result->recommendation));
            if ($newImpression !== $oldImpression) {
                $result->forceFill(['impression_source' => 'typed'])->save();
            }
            $orderId = (string) DB::table('order_items')->forCompany()->where('id', $item->id)->value('order_id');
            event(new ResultAmended($orderId, $item->id, $result->id, $result->id, $reason));

            return $result->refresh();
        });
    }

    /** Confirm one section's default text as the reporter's finding (audited). */
    public function confirmSection(OrderItem $item, string $key, User $by): NarrativeResult
    {
        return DB::transaction(function () use ($item, $key, $by) {
            [$line, $template, $wf] = $this->context($item->id);
            $this->guard($by, $wf['enter_permission'], $line->name);
            $result = $this->lockedOrStart($item->id, $template);
            $this->assertEditable($result);

            $sections = $result->sections;
            $found = false;
            foreach ($sections as $i => $s) {
                if ($s['key'] === $key) {
                    $found = true;
                    if (! empty($s['is_default'])) {
                        $sections[$i] = $this->confirmed($s, $by, 'confirmed');
                        $this->audit($result, 'narrative.section_confirmed', ['section' => $key, 'by' => $by->getKey()]);
                    }
                }
            }
            if (! $found) {
                throw new LabRuleViolation("Unknown report section \"{$key}\".", 'unknown_section', 422);
            }
            $result->forceFill(['sections' => $sections])->save();
            $this->touchItem($item->id, 'in_progress', ['pending', 'sample_collected']);

            return $result->refresh();
        });
    }

    /** "Confirm all sections as normal": every section still holding default text is confirmed in one audited action (who / when / which sections). */
    public function confirmAll(OrderItem $item, User $by): NarrativeResult
    {
        return DB::transaction(function () use ($item, $by) {
            [$line, $template, $wf] = $this->context($item->id);
            $this->guard($by, $wf['enter_permission'], $line->name);
            $result = $this->lockedOrStart($item->id, $template);
            $this->assertEditable($result);

            $keys = [];
            $sections = array_map(function (array $s) use ($by, &$keys) {
                if (empty($s['is_default'])) {
                    return $s;
                }
                $keys[] = $s['key'];

                return $this->confirmed($s, $by, 'confirm_all');
            }, $result->sections);

            $result->forceFill(['sections' => $sections, 'confirm_all_by' => $by->getKey(), 'confirm_all_at' => now()])->save();
            $this->audit($result, 'narrative.confirm_all', ['sections' => $keys, 'by' => $by->getKey()]);
            $this->touchItem($item->id, 'in_progress', ['pending', 'sample_collected']);

            return $result->refresh();
        });
    }

    /**
     * The impression is never prefilled. This one-click action inserts the template's normal impression (when it has one) and logs who did it.
     * Allowed only after every section is confirmed, and never over text the reporter already wrote.
     */
    public function insertNormalImpression(OrderItem $item, User $by): NarrativeResult
    {
        return DB::transaction(function () use ($item, $by) {
            [$line, $template, $wf] = $this->context($item->id);
            $this->guard($by, $wf['enter_permission'], $line->name);
            if (trim((string) $template->impression_default) === '') {
                throw new LabRuleViolation('This template has no normal impression: write the impression.', 'no_normal_impression', 422);
            }
            $result = $this->lockedOrStart($item->id, $template);
            $this->assertEditable($result);
            if (trim((string) $result->impression) !== '' && $result->impression !== $template->impression_default) {
                throw new LabRuleViolation('An impression has already been written; clear it first to insert the normal text.', 'impression_not_empty', 409);
            }
            $this->assertSectionsReady($result->sections, 'before the normal impression can be inserted');

            $result->forceFill(['impression' => $template->impression_default, 'impression_source' => 'normal_inserted', 'impression_inserted_by' => $by->getKey(), 'impression_inserted_at' => now()])->save();
            $this->audit($result, 'narrative.normal_impression', ['by' => $by->getKey()]);
            $this->touchItem($item->id, 'in_progress', ['pending', 'sample_collected']);

            return $result->refresh();
        });
    }

    /** Attach an image frame (JPEG/PNG/WebP). Type is detected from the bytes, never from the client; stored encrypted on the PHI disk. */
    public function attachImage(OrderItem $item, UploadedFile $file, ?string $caption, User $by): Attachment
    {
        [$line, $template, $wf] = $this->context($item->id);
        $this->guard($by, $wf['enter_permission'], $line->name);

        $bytes = file_get_contents($file->getRealPath());
        if ($bytes === false || strlen($bytes) === 0 || strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw new LabRuleViolation('The image is empty or larger than 15 MB.', 'image_size');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! isset(self::IMAGE_TYPES[$mime])) {
            throw new LabRuleViolation('Only JPEG, PNG or WebP images are accepted.', 'image_type');
        }

        return DB::transaction(function () use ($item, $bytes, $mime, $file, $caption, $by, $template) {
            $result = $this->lockedOrStart($item->id, $template);
            if (! in_array($result->status, ['draft', 'entered'], true)) {
                throw new LabRuleViolation('Images can only be added before the report is verified.', 'use_amend', 409);
            }
            $count = Attachment::query()->where('attachable_type', $result->getMorphClass())->where('attachable_id', $result->id)->where('collection', 'images')->count();
            if ($count >= self::MAX_IMAGES) {
                throw new LabRuleViolation('Too many images on this report.', 'image_limit');
            }

            $branch = (string) DB::table('orders as o')->forCompany()->join('order_items as oi', 'oi.order_id', '=', 'o.id')->where('oi.id', $item->id)->value('o.branch_id');
            $stored = $this->storage->put("{$result->company_id}/{$branch}/imaging/".Str::uuid7().'.'.self::IMAGE_TYPES[$mime], $bytes);

            return Attachment::create([
                'branch_id' => $branch, 'attachable_type' => $result->getMorphClass(), 'attachable_id' => $result->id, 'collection' => 'images', 'disk' => $stored['disk'], 'path' => $stored['path'],
                'original_name' => mb_substr(preg_replace('/[^\w.\- ]+/u', '_', basename($file->getClientOriginalName())), 0, 150), 'mime_type' => $mime, 'size_bytes' => $stored['size'],
                'checksum_sha256' => $stored['sha256'], 'uploaded_by' => $by->getKey(), 'caption' => $caption === null ? null : mb_substr($caption, 0, 255), 'sort_order' => $count + 1, 'is_encrypted' => true,
            ]);
        });
    }

    // ------------------------------------------------------------------ internals

    /** @return array{0: object, 1: NarrativeTemplate, 2: array<string, mixed>} line (+test), template, workflow of the department */
    private function context(string $itemId): array
    {
        $line = DB::table('order_items as oi')->join('tests as t', 't.id', '=', 'oi.test_id')->where('oi.company_id', $this->tenant->companyId())->where('oi.id', $itemId)
            ->first(['oi.id', 'oi.order_id', 'oi.test_id', 'oi.status', 't.name', 't.kind', 't.department_id', 't.narrative_template_id']);
        if ($line === null || $line->kind === 'lab' || $line->narrative_template_id === null) {
            throw new LabRuleViolation('This test has no narrative report template.', 'not_narrative', 422);
        }
        $template = NarrativeTemplate::query()->with('sections')->findOrFail($line->narrative_template_id);
        $branch = DB::table('orders')->forCompany()->where('id', $line->order_id)->value('branch_id');
        $wf = $this->workflow->forDepartments((string) $this->tenant->companyId(), $branch, [$line->department_id])[$line->department_id];

        return [$line, $template, $wf];
    }

    private function lockedOrStart(string $itemId, NarrativeTemplate $template): NarrativeResult
    {
        return NarrativeResult::query()->where('order_item_id', $itemId)->lockForUpdate()->first() ?? NarrativeResult::startFromTemplate($itemId, $template);
    }

    /** @return list<array<string, mixed>> */
    private function templateSections(NarrativeTemplate $template): array
    {
        return $template->sections->map(fn ($s) => [
            'key' => $s->key, 'title' => $s->title, 'field_type' => $s->field_type, 'unit' => $s->unit, 'options' => $s->options, 'required' => (bool) $s->required, 'value' => $s->default_text,
            'is_default' => trim((string) $s->default_text) !== '', 'confirmed_by' => null, 'confirmed_at' => null, 'confirm_method' => null,
            'normal_low' => $s->normal_low, 'normal_high' => $s->normal_high,
        ])->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @param  array<string, mixed>  $values  section key => new value
     * @return list<array<string, mixed>>
     */
    private function mergeValues(array $sections, array $values, User $by): array
    {
        $keys = array_column($sections, 'key');
        foreach (array_keys($values) as $k) {
            if (! in_array($k, $keys, true)) {
                throw new LabRuleViolation("Unknown report section \"{$k}\".", 'unknown_section', 422);
            }
        }

        return array_map(function (array $s) use ($values, $by) {
            if (! array_key_exists($s['key'], $values)) {
                return $s;
            }
            $v = $values[$s['key']];
            $v = $v === null ? null : (is_scalar($v) ? (string) $v : throw new LabRuleViolation("Section \"{$s['title']}\" must be text.", 'invalid_section', 422));
            if ($v !== null && $s['field_type'] === 'measurement' && trim($v) !== '' && ! is_numeric($v)) {
                throw new LabRuleViolation("\"{$s['title']}\" must be a number.", 'invalid_measurement', 422);
            }
            if ($v !== null && $s['field_type'] === 'select' && trim($v) !== '' && ! empty($s['options']) && ! in_array($v, (array) $s['options'], true)) {
                throw new LabRuleViolation("\"{$v}\" is not an option for \"{$s['title']}\".", 'invalid_option', 422);
            }
            $new = $v === null ? null : mb_substr($v, 0, 20000);
            // changing a section that still held default text is an explicit act of the reporter: the default flag is cleared and the edit is the confirmation
            if (! empty($s['is_default']) && (string) ($s['value'] ?? '') !== (string) ($new ?? '')) {
                $s = $this->confirmed($s, $by, 'edited');
            }
            $s['value'] = $new;

            return $s;
        }, $sections);
    }

    /** @param  array<string, mixed>  $s */
    private function confirmed(array $s, User $by, string $method): array
    {
        return ['is_default' => false, 'confirmed_by' => $by->getKey(), 'confirmed_at' => now()->toIso8601String(), 'confirm_method' => $method] + $s;
    }

    /** Sections that still hold unconfirmed default text. @return list<array<string, mixed>> */
    private function unconfirmed(array $sections): array
    {
        return array_values(array_filter($sections, fn ($s) => ! empty($s['is_default']) && trim((string) ($s['value'] ?? '')) !== ''));
    }

    /** Server-side gate for submit / verify / approve: required fields filled, default text confirmed, impression written. */
    private function assertReportable(NarrativeResult $result): void
    {
        $this->assertSectionsReady($result->sections);
        if (trim((string) $result->impression) === '') {
            throw new LabRuleViolation('The impression is required before the report can be submitted.', 'impression_required');
        }
    }

    private function assertSectionsReady(array $sections, string $when = 'before the report can be submitted, verified or signed'): void
    {
        foreach ($sections as $s) {
            $v = $s['value'] ?? '';
            if (($s['required'] ?? false) && (is_array($v) ? $v === [] : trim((string) $v) === '')) {
                throw new LabRuleViolation("\"{$s['title']}\" is required.", 'section_required', 422, ['key' => $s['key']]);
            }
        }
        $open = $this->unconfirmed($sections);
        if ($open !== []) {
            $titles = implode(', ', array_map(fn ($s) => $s['title'], array_slice($open, 0, 6))).(count($open) > 6 ? ' ...' : '');
            throw new LabRuleViolation(count($open).' section(s) still hold default text that has not been confirmed ('.$titles.'). Review and confirm each section, or use "Confirm all sections as normal", '.$when.'.', 'sections_unconfirmed', 422, ['keys' => array_column($open, 'key')]);
        }
    }

    private function assertEditable(NarrativeResult $result): void
    {
        if (! in_array($result->status, ['draft', 'entered'], true)) {
            throw new LabRuleViolation('A verified or released report can only be changed through an amendment.', 'use_amend', 409);
        }
    }

    private function audit(NarrativeResult $result, string $event, array $new): void
    {
        app(AuditLogger::class)->custom((string) $result->company_id, DB::table('orders as o')->forCompany()->join('order_items as oi', 'oi.order_id', '=', 'o.id')->where('oi.id', $result->order_item_id)->value('o.branch_id'), 'custom', $result->getMorphClass(), (string) $result->getKey(), null, ['event' => $event] + $new);
    }

    private function guard(User $by, string $permission, string $testName): void
    {
        if (! $by->can($permission)) {
            throw new LabRuleViolation("You are not allowed to do this for {$testName}.", 'forbidden', 403);
        }
    }

    private function touchItem(string $itemId, string $to, array $from = ['pending', 'sample_collected', 'in_progress', 'resulted', 'verified']): void
    {
        $orderId = DB::table('order_items')->forCompany()->where('id', $itemId)->value('order_id');
        DB::table('order_items')->forCompany()->where('id', $itemId)->whereIn('status', $from)->update(['status' => $to, 'updated_at' => now()]);
        $this->status->refresh($orderId);
    }

    private function wrap(callable $fn): void
    {
        try {
            $fn();
        } catch (InvalidArgumentException $e) {
            throw new LabRuleViolation($e->getMessage(), 'rule_violation', 409);
        }
    }
}
