<?php

namespace App\Http\Controllers\Integrations;

use App\Exceptions\ReportHeldException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Integrations\SendMessageRequest;
use App\Http\Requests\Integrations\TestSendRequest;
use App\Http\Requests\Integrations\UpdateAutoSendRequest;
use App\Http\Requests\Integrations\UpdateWhatsAppSettingsRequest;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Lab\Department;
use App\Models\Messaging\WhatsAppAutoSendRule;
use App\Models\Messaging\WhatsAppMessage;
use App\Models\Messaging\WhatsAppOptOut;
use App\Models\Messaging\WhatsAppSetting;
use App\Models\Party\Patient;
use App\Models\Result\Report;
use App\Services\Messaging\WhatsApp\AutoReportSender;
use App\Services\Messaging\WhatsApp\Diagnostics;
use App\Services\Messaging\WhatsApp\InvalidPhoneNumber;
use App\Services\Messaging\WhatsApp\MediaSource;
use App\Services\Messaging\WhatsApp\PhoneNumber;
use App\Services\Messaging\WhatsApp\SendContext;
use App\Services\Messaging\WhatsApp\SessionWindowClosed;
use App\Services\Messaging\WhatsApp\TemplateCatalog;
use App\Services\Messaging\WhatsApp\WhatsAppAudit;
use App\Services\Messaging\WhatsApp\WhatsAppConfig;
use App\Services\Messaging\WhatsApp\WhatsAppService;
use App\Support\Access\Features;
use App\Support\Lab\LabDay;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** Settings > Integrations JSON API (WhatsApp). Secrets never leave the server: only "set / not set" flags are returned. */
class WhatsAppController extends Controller
{
    public function __construct(private readonly WhatsAppConfig $cfg, private readonly WhatsAppService $service, private readonly WhatsAppAudit $audit) {}

    public function show(): JsonResponse
    {
        Gate::authorize('viewAny', WhatsAppSetting::class);

        return response()->json(['data' => $this->payload(WhatsAppSetting::current())]);
    }

    public function update(UpdateWhatsAppSettingsRequest $request): JsonResponse
    {
        $data = $request->validated();
        $templates = [];

        foreach (TemplateCatalog::purposes() as $p) {
            $row = array_filter((array) ($data['templates'][$p] ?? []), fn ($v) => $v !== null && $v !== '');
            if ($row !== []) {
                $templates[$p] = $row;
            }
        }

        $setting = WhatsAppSetting::current();
        $setting->forceFill([
            'enabled' => $data['enabled'], 'default_language' => $data['default_language'], 'daily_cap' => $data['daily_cap'] ?? null,
            'phone_number_id' => $data['phone_number_id'] ?? null, 'templates' => $templates,
        ])->save();

        return response()->json(['message' => 'WhatsApp settings saved.', 'data' => $this->payload($setting->refresh())]);
    }

    /** Ask Meta now (same checks as `php artisan whatsapp:check`). */
    public function check(Diagnostics $diagnostics): JsonResponse
    {
        Gate::authorize('check', WhatsAppSetting::class);
        $result = $diagnostics->run();
        $this->audit->event((string) WhatsAppSetting::current()->company_id, 'whatsapp_check', ['connected' => $result['connected']]);

        return response()->json(['data' => $this->payload(WhatsAppSetting::current()->refresh())]);
    }

    public function test(TestSendRequest $request): JsonResponse
    {
        $d = $request->validated();
        $company = (string) Company::query()->whereKey(app(CurrentTenant::class)->companyId())->value('name');
        $params = $this->sampleParams($d['purpose'], $company);
        $locale = $d['locale'] ?? WhatsAppSetting::current()->default_language;

        try {
            PhoneNumber::e164($d['to']);
            $m = $this->service->sendTemplate($d['purpose'], $d['to'], $params, new SendContext(locale: $locale, relatedType: 'test'));
        } catch (InvalidPhoneNumber $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['to' => [$e->getMessage()]]], 422);
        }

        if ($m === null) {
            return response()->json(['message' => 'WhatsApp is not connected. Open the link below to send it from WhatsApp on this computer or phone.', 'data' => ['sent' => false, 'wa_url' => $this->service->fallbackLink($d['purpose'], $d['to'], $params, $locale)]]);
        }

        return response()->json(['message' => $m->status === 'blocked' ? (string) $m->error : 'Test message queued.', 'data' => ['sent' => $m->status !== 'blocked', 'message' => $this->row($m)]], 202);
    }

    /** Message log (outbound + inbound), newest first. */
    public function messages(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', WhatsAppMessage::class);

        $page = QueryBuilder::for(WhatsAppMessage::query())
            ->allowedFilters(
                AllowedFilter::exact('status'), AllowedFilter::exact('direction'), AllowedFilter::exact('purpose'), AllowedFilter::exact('related_id'), AllowedFilter::exact('related_type'),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('created_at', '>=', LabDay::start($v))),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('created_at', '<', LabDay::after($v))),
            )
            ->allowedSorts('created_at', 'status', 'purpose')
            ->defaultSort('-created_at')
            ->paginate(min(100, max(1, (int) $request->integer('per_page', 15))))->withQueryString();

        return response()->json([
            'data' => $page->getCollection()->map(fn (WhatsAppMessage $m) => $this->row($m))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function retry(string $message): JsonResponse
    {
        abort_unless(Features::whatsapp(), 404);
        $m = WhatsAppMessage::query()->findOrFail($message);
        Gate::authorize('retry', $m);

        try {
            return response()->json(['data' => $this->row($this->service->retry($m))]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Free-form reply or a released report PDF, inside the 24 h window after the patient's last message. */
    public function send(SendMessageRequest $request): JsonResponse
    {
        abort_unless(Features::whatsapp(), 404);
        $d = $request->validated();
        $ctx = new SendContext(locale: WhatsAppSetting::current()->default_language);

        try {
            if ($d['type'] === 'text') {
                $m = $this->service->sendText($d['to'], $d['text'], $ctx);
            } else {
                $report = Report::query()->whereHas('order')->findOrFail($d['report_id']);

                if ($report->released_at === null) {
                    return response()->json(['message' => 'This report has not been released yet.'], 422);
                }

                $m = $this->service->sendMedia($d['to'], MediaSource::reportPdf($report), $d['caption'] ?? null, new SendContext(locale: $ctx->locale, relatedType: $report->getMorphClass(), relatedId: (string) $report->getKey()));
            }
        } catch (SessionWindowClosed|InvalidPhoneNumber $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['to' => [$e->getMessage()]]], 422);
        }

        if ($m === null) {
            return response()->json(['message' => 'WhatsApp is not connected: use the click-to-chat link instead.'], 409);
        }

        return response()->json(['data' => $this->row($m)], 202);
    }

    /** Save the automatic-sending rules: company default + branch / department overrides. */
    public function updateAutoSend(UpdateAutoSendRequest $request): JsonResponse
    {
        $d = $request->validated();
        $branchIds = array_keys((array) ($d['branches'] ?? []));
        $deptIds = array_keys((array) ($d['departments'] ?? []));

        if (Branch::query()->whereIn('id', $branchIds)->count() !== count($branchIds) || Department::query()->whereIn('id', $deptIds)->count() !== count($deptIds)) {
            return response()->json(['message' => 'Unknown branch or department.', 'errors' => ['branches' => ['Unknown branch or department.']]], 422);
        }

        DB::transaction(function () use ($d) {
            $this->saveRule(['scope' => 'company'], $d['company']);

            foreach ([['branch', 'branches', 'branch_id'], ['department', 'departments', 'department_id']] as [$scope, $key, $col]) {
                foreach ((array) ($d[$key] ?? []) as $id => $row) {
                    $this->saveRule(['scope' => $scope, $col => $id], $row);
                }
                $keep = array_keys((array) ($d[$key] ?? []));
                WhatsAppAutoSendRule::query()->where('scope', $scope)->when($keep !== [], fn ($q) => $q->whereNotIn($col, $keep))->delete();
            }
        });

        return response()->json(['message' => 'Automatic sending saved.', 'data' => $this->payload(WhatsAppSetting::current()->refresh())]);
    }

    /** Reception pressed "Send on WhatsApp": the stored final PDF (or the secure link), now. */
    public function sendReport(Request $request, string $labReport, AutoReportSender $auto): JsonResponse
    {
        abort_unless(Features::whatsapp(), 404);
        Gate::authorize('send', WhatsAppMessage::class);
        $d = $request->validate(['recipient' => ['nullable', 'string', 'max:30'], 'content' => ['required', 'in:pdf,link']]);
        $report = Report::query()->whereHas('order')->findOrFail($labReport);

        try {
            $delivery = $auto->sendNow($report, $d['recipient'] ?? null, $d['content'], $request->user());
        } catch (ReportHeldException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'report_held_unpaid'], 409);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => ['id' => $delivery->id, 'status' => $delivery->status]], 202);
    }

    /** The per-patient "do not WhatsApp" switch. */
    public function patientPreference(Request $request, string $patient): JsonResponse
    {
        abort_unless(Features::whatsapp(), 404);   // WhatsApp is off for this company: the preference does not exist
        abort_unless($request->user()->can('patients.update'), 403);
        $d = $request->validate(['do_not_whatsapp' => ['required', 'boolean']]);
        $p = Patient::query()->findOrFail($patient);
        $p->forceFill(['do_not_whatsapp' => $d['do_not_whatsapp']])->save();

        return response()->json(['data' => ['id' => $p->id, 'do_not_whatsapp' => $p->do_not_whatsapp]]);
    }

    /** @param  array<string, mixed>  $key  @param  array<string, mixed>  $row */
    private function saveRule(array $key, array $row): void
    {
        WhatsAppAutoSendRule::query()->updateOrCreate($key, ['mode' => $row['mode'], 'content' => $row['content'], 'copy_referrer' => (bool) ($row['copy_referrer'] ?? false)]);
    }

    /** @return array<string, mixed> */
    private function payload(WhatsAppSetting $s): array
    {
        $cap = $s->daily_cap ?? $this->cfg->dailyCap();
        $sentToday = WhatsAppMessage::query()->where('direction', 'out')->whereIn('status', ['queued', 'sent', 'delivered', 'read'])->where('created_at', '>=', now()->startOfDay())->count();
        $last = (array) ($s->last_check ?? []);
        $statuses = collect((array) ($last['templates'] ?? []))->keyBy(fn ($t) => $t['purpose'].'|'.$t['locale']);
        $queued = WhatsAppMessage::query()->where('direction', 'out')->where('status', 'queued');

        $templates = collect(TemplateCatalog::PURPOSES)->map(function (array $def, string $purpose) use ($s, $statuses) {
            $en = TemplateCatalog::resolve($purpose, 'en', $s);
            $ur = TemplateCatalog::resolve($purpose, 'ur', $s);

            return [
                'purpose' => $purpose, 'vars' => $def['vars'], 'header' => $def['header'], 'text_en' => $def['en'], 'text_ur' => $def['ur'],
                'name' => $en['name'], 'lang_en' => $en['language'], 'lang_ur' => $ur['language'],
                'status_en' => $statuses->get($purpose.'|en')['status'] ?? null, 'status_ur' => $statuses->get($purpose.'|ur')['status'] ?? null,
                'reason_en' => $statuses->get($purpose.'|en')['reason'] ?? null,
            ];
        })->values();

        return [
            'mode' => $this->cfg->cloudActive() ? 'cloud' : 'link',
            'cloud_active' => $this->cfg->cloudActive() && $s->enabled,
            'connected' => $last === [] ? null : (bool) ($last['connected'] ?? false),
            'missing' => $this->cfg->missing(),
            'env' => collect([
                'WHATSAPP_ACCESS_TOKEN' => $this->cfg->token(), 'WHATSAPP_PHONE_NUMBER_ID' => $this->cfg->phoneNumberId(), 'WHATSAPP_BUSINESS_ACCOUNT_ID' => $this->cfg->businessAccountId(),
                'WHATSAPP_APP_SECRET' => $this->cfg->appSecret(), 'WHATSAPP_VERIFY_TOKEN' => $this->cfg->verifyToken(),
            ])->map(fn ($v, $k) => ['name' => $k, 'set' => $v !== null])->values(),
            'env_allowed' => $this->cfg->allowed(),
            'webhook' => ['url' => route('webhooks.whatsapp'), 'https' => str_starts_with(route('webhooks.whatsapp'), 'https://')],
            'settings' => ['enabled' => $s->enabled, 'default_language' => $s->default_language, 'daily_cap' => $s->daily_cap, 'phone_number_id' => $s->phone_number_id, 'effective_cap' => $cap, 'sent_today' => $sentToday],
            'templates' => $templates,
            'checks' => $last['checks'] ?? [],
            'phone' => $last['phone'] ?? null,
            'last_check_at' => $s->last_check_at?->toIso8601String(),
            'queue' => [
                'queued' => (clone $queued)->count(),
                'waiting_for_connection' => (clone $queued)->whereNotNull('next_retry_at')->count(),
                'oldest_at' => (clone $queued)->min('created_at'),
                'failed_today' => WhatsAppMessage::query()->where('direction', 'out')->where('status', 'failed')->where('created_at', '>=', now()->startOfDay())->count(),
            ],
            'opt_outs' => WhatsAppOptOut::query()->whereNull('resumed_at')->count(),
            'default_country_code' => $this->cfg->defaultCountryCode(),
            'auto_send' => $this->autoSend(),
        ];
    }

    /** @return array<string, mixed> */
    private function row(WhatsAppMessage $m): array
    {
        return [
            'id' => $m->id, 'direction' => $m->direction, 'purpose' => $m->purpose, 'kind' => $m->kind, 'recipient' => $m->recipient_masked, 'status' => $m->status,
            'provider_status' => $m->provider_status, 'error_code' => $m->error_code, 'error' => $m->error, 'attempts' => $m->attempts, 'template' => $m->template_name, 'language' => $m->language,
            'created_at' => $m->created_at?->toIso8601String(), 'sent_at' => $m->sent_at?->toIso8601String(), 'delivered_at' => $m->delivered_at?->toIso8601String(), 'read_at' => $m->read_at?->toIso8601String(),
            'next_retry_at' => $m->next_retry_at?->toIso8601String(),
        ];
    }

    /** @return array<string, string> */
    private function sampleParams(string $purpose, string $lab): array
    {
        return match ($purpose) {
            'report_ready' => ['lab' => $lab, 'report_no' => 'TEST-0001', 'link' => rtrim((string) config('app.url'), '/').'/v/test'],
            'appointment_confirmation', 'appointment_reminder' => ['lab' => $lab, 'when' => now()->addDay()->format('d M Y, h:i A'), 'where' => 'Main branch'],
            'payment_receipt' => ['lab' => $lab, 'receipt_no' => 'RC-TEST', 'amount' => 'Rs 1,500'],
            'due_balance' => ['lab' => $lab, 'invoice_no' => 'INV-TEST', 'amount' => 'Rs 500'],
            default => ['lab' => $lab, 'link' => rtrim((string) config('app.url'), '/').'/login', 'username' => 'demo', 'password' => 'Test-1234'],
        };
    }

    /** @return array<string, mixed> */
    private function autoSend(): array
    {
        $rules = WhatsAppAutoSendRule::query()->get();
        $fmt = fn ($r) => $r === null ? null : ['mode' => $r->mode, 'content' => $r->content, 'copy_referrer' => $r->copy_referrer];
        $company = $rules->first(fn ($r) => $r->scope === 'company');

        return [
            'company' => $fmt($company) ?? ['mode' => 'off', 'content' => 'pdf', 'copy_referrer' => false],
            'branches' => Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'rule' => $fmt($rules->first(fn ($r) => $r->scope === 'branch' && $r->branch_id === $b->id))])->values(),
            'departments' => Department::query()->orderBy('name')->get(['id', 'name'])->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'rule' => $fmt($rules->first(fn ($r) => $r->scope === 'department' && $r->department_id === $d->id))])->values(),
        ];
    }
}
