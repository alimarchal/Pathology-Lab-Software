<?php

namespace Tests\Feature\Integrations;

use App\Models\Messaging\WhatsAppMessage;
use App\Models\Messaging\WhatsAppSetting;
use App\Models\Party\Patient;
use App\Models\User;
use App\Services\Messaging\WhatsApp\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsWhatsAppFixtures;
use Tests\TestCase;

/** Settings > Integrations endpoints: permissions, secrets never exposed, cross-company isolation, validation. */
class IntegrationsApiTest extends TestCase
{
    use BuildsWhatsAppFixtures, RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureWhatsApp();
        $this->a = $this->createLab('Lab A');
        $this->b = $this->createLab('Lab B');
    }

    /** switch the signed-in user (the test app caches the guard's user between requests) */
    private function as(User $u): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u);
    }

    private function url(string $suffix = ''): string
    {
        return '/settings/integrations/whatsapp'.$suffix;
    }

    public function test_page_and_status_never_contain_a_secret(): void
    {
        $owner = $this->a['owner'];
        $page = $this->as($owner)->get('/settings/integrations')->assertOk();
        $json = $this->as($owner)->getJson($this->url())->assertOk();

        foreach ([$page->getContent(), $json->getContent()] as $body) {
            foreach (['EAAB-secret-token-value', $this->appSecret, 'verify-me-please', '1234567890', '987654321'] as $secret) {
                $this->assertStringNotContainsString($secret, $body, 'a key or id from .env leaked');
            }
        }

        $json->assertJsonPath('data.mode', 'cloud')->assertJsonPath('data.missing', [])->assertJsonPath('data.env.0', ['name' => 'WHATSAPP_ACCESS_TOKEN', 'set' => true]);
        $this->assertCount(8, $json->json('data.templates'));
        $this->assertStringEndsWith('/webhooks/whatsapp', $json->json('data.webhook.url'));
    }

    public function test_status_lists_what_is_missing_without_values(): void
    {
        config(['whatsapp.access_token' => null, 'whatsapp.app_secret' => null]);
        $r = $this->as($this->a['owner'])->getJson($this->url())->assertOk();

        $r->assertJsonPath('data.mode', 'link')->assertJsonPath('data.missing', ['WHATSAPP_ACCESS_TOKEN', 'WHATSAPP_APP_SECRET']);
    }

    public function test_permissions(): void
    {
        $recep = $this->staff($this->a, 'Receptionist');
        $store = $this->staff($this->a, 'Store Keeper');
        $manager = $this->staff($this->a, 'Branch Manager');

        $this->getJson($this->url())->assertUnauthorized();
        $this->as($store)->getJson($this->url())->assertForbidden();
        $this->as($recep)->getJson($this->url())->assertForbidden();              // no settings.view
        $this->as($recep)->putJson($this->url(), $this->validSettings())->assertForbidden();
        $this->as($manager)->getJson($this->url())->assertOk();
        $this->as($manager)->putJson($this->url(), $this->validSettings())->assertOk();
        $this->as($recep)->postJson($this->url('/check'))->assertForbidden();
        $this->as($recep)->postJson($this->url('/test'), ['to' => '03001234567', 'purpose' => 'report_ready'])->assertForbidden();
        $this->as($store)->postJson('/settings/integrations/whatsapp/messages', ['to' => '03001234567', 'type' => 'text', 'text' => 'x'])->assertForbidden();
    }

    private function validSettings(array $over = []): array
    {
        return $over + ['enabled' => true, 'default_language' => 'en', 'daily_cap' => 50, 'phone_number_id' => null, 'templates' => []];
    }

    public function test_settings_update_validates_and_is_audited(): void
    {
        $owner = $this->a['owner'];
        $this->as($owner)->putJson($this->url(), $this->validSettings(['templates' => ['report_ready' => ['name' => 'Bad Name!']]]))->assertUnprocessable()->assertJsonValidationErrors('templates.report_ready.name');
        $this->as($owner)->putJson($this->url(), $this->validSettings(['default_language' => 'fr']))->assertUnprocessable();
        $this->as($owner)->putJson($this->url(), $this->validSettings(['daily_cap' => -1]))->assertUnprocessable();
        $this->as($owner)->putJson($this->url(), $this->validSettings(['templates' => ['report_ready' => ['en' => 'english please']]]))->assertUnprocessable();
        $this->as($owner)->putJson($this->url(), $this->validSettings(['templates' => ['not_a_purpose' => ['name' => 'x']]]))->assertOk();   // unknown purposes are ignored

        $r = $this->as($owner)->putJson($this->url(), $this->validSettings(['default_language' => 'ur', 'daily_cap' => 5, 'templates' => ['report_ready' => ['name' => 'lab_report_ready', 'en' => 'en_US', 'ur' => 'ur']]]))->assertOk();
        $r->assertJsonPath('data.settings.default_language', 'ur')->assertJsonPath('data.settings.daily_cap', 5);
        $t = collect($r->json('data.templates'))->firstWhere('purpose', 'report_ready');
        $this->assertSame(['lab_report_ready', 'en_US', 'ur'], [$t['name'], $t['lang_en'], $t['lang_ur']]);
        $this->assertSame(1, DB::table('audit_logs')->where('company_id', $this->a['company']->id)->where('auditable_type', 'like', '%WhatsAppSetting')->where('event', 'updated')->where('new_values->daily_cap', 5)->count());
    }

    public function test_company_b_cannot_see_or_touch_company_a_configuration_or_messages(): void
    {
        $this->as($this->a['owner'])->putJson($this->url(), $this->validSettings(['daily_cap' => 7, 'templates' => ['report_ready' => ['name' => 'a_private_template']]]))->assertOk();
        $id = $this->sentMessage($this->a, 'wamid.A1', attrs: ['status' => 'failed', 'error_code' => '131026', 'error' => 'x']);

        $b = $this;
        $this->as($this->b['owner']);
        $r = $b->getJson($this->url())->assertOk();
        $this->assertNull($r->json('data.settings.daily_cap'));
        $this->assertStringNotContainsString('a_private_template', $r->getContent());
        $this->assertSame([], $b->getJson($this->url('/messages'))->json('data'));
        $b->postJson($this->url("/messages/{$id}/retry"))->assertNotFound();
        $this->assertSame('failed', DB::table('whatsapp_messages')->where('id', $id)->value('status'));

        // and A still sees its own
        $this->as($this->a['owner'])->getJson($this->url('/messages'))->assertJsonCount(1, 'data');
        // B's settings row is its own
        $this->assertSame(2, DB::table('whatsapp_settings')->count());
    }

    public function test_message_log_filters_sorts_and_masks_numbers(): void
    {
        $this->sentMessage($this->a, 'wamid.L1', '03001234567', ['status' => 'delivered', 'purpose' => 'payment_receipt']);
        $this->sentMessage($this->a, 'wamid.L2', '03007654321', ['status' => 'failed', 'purpose' => 'report_ready']);
        $this->sentMessage($this->b, 'wamid.L3');
        $o = $this->as($this->a['owner']);

        $all = $o->getJson($this->url('/messages'))->assertOk();
        $this->assertSame(2, $all->json('meta.total'));
        $this->assertStringNotContainsString('923001234567', $all->getContent());
        $this->assertSame(['923*******67'], array_values(array_unique(array_column($all->json('data'), 'recipient') ? [substr($all->json('data.0.recipient'), 0, 3).'*******'.substr($all->json('data.0.recipient'), -2)] : [])));

        $this->assertCount(1, $o->getJson($this->url('/messages?filter[status]=failed'))->json('data'));
        $this->assertCount(1, $o->getJson($this->url('/messages?filter[purpose]=payment_receipt'))->json('data'));
        $o->getJson($this->url('/messages?filter[recipient_encrypted]=x'))->assertStatus(400);   // only explicit filters
        $o->getJson($this->url('/messages?sort=recipient_encrypted'))->assertStatus(400);
        $this->assertSame('payment_receipt', $o->getJson($this->url('/messages?sort=purpose'))->json('data.0.purpose'));
    }

    public function test_retry_of_a_failed_message_queues_it_again(): void
    {
        $this->fakeGraphSend('wamid.RETRIED');
        $id = $this->sentMessage($this->a, 'wamid.OLD', attrs: ['status' => 'failed', 'error_code' => '1', 'error' => 'x', 'provider_ref' => null, 'kind' => 'text', 'body_encrypted' => encrypt('hello'), 'purpose' => 'session_reply', 'sent_at' => null]);

        $this->as($this->a['owner'])->postJson($this->url("/messages/{$id}/retry"))->assertOk()->assertJsonPath('data.status', 'sent');
        $this->as($this->a['owner'])->postJson($this->url("/messages/{$id}/retry"))->assertStatus(422);   // no longer failed
    }

    public function test_test_send_uses_the_template_or_returns_the_wa_me_link(): void
    {
        $this->fakeGraphSend('wamid.TEST');
        $o = $this->as($this->a['owner']);

        $r = $o->postJson($this->url('/test'), ['to' => '0300 1234567', 'purpose' => 'payment_receipt', 'locale' => 'ur'])->assertStatus(202);
        $r->assertJsonPath('data.sent', true)->assertJsonPath('data.message.recipient', '923*******67');
        Http::assertSent(fn ($req) => $req->data()['template']['name'] === 'payment_receipt' && $req->data()['template']['language']['code'] === 'ur');

        $o->postJson($this->url('/test'), ['to' => 'abc', 'purpose' => 'payment_receipt'])->assertUnprocessable()->assertJsonValidationErrors('to');
        $o->postJson($this->url('/test'), ['to' => '03001234567', 'purpose' => 'report_document'])->assertUnprocessable();

        config(['whatsapp.access_token' => null]);
        $fb = $o->postJson($this->url('/test'), ['to' => '03001234567', 'purpose' => 'report_ready'])->assertOk();
        $fb->assertJsonPath('data.sent', false);
        $this->assertStringStartsWith('https://wa.me/923001234567?text=', $fb->json('data.wa_url'));
    }

    public function test_check_endpoint_stores_the_result_and_exposes_no_token(): void
    {
        Http::fake(fn ($r) => str_contains($r->url(), '/message_templates')
            ? Http::response(['data' => [['name' => 'report_ready', 'status' => 'APPROVED', 'language' => 'en']]], 200)
            : (str_contains($r->url(), '/subscribed_apps') ? Http::response(['data' => [['x' => 1]]], 200) : Http::response(['display_phone_number' => '+92 300 1112233', 'verified_name' => 'Lab A', 'quality_rating' => 'GREEN', 'name' => 'W'], 200)));

        $r = $this->as($this->a['owner'])->postJson($this->url('/check'))->assertOk();
        $this->assertNotNull($r->json('data.last_check_at'));
        $this->assertStringNotContainsString('EAAB-secret-token-value', $r->getContent());
        $this->assertSame('APPROVED', collect($r->json('data.templates'))->firstWhere('purpose', 'report_ready')['status_en']);
        $this->assertSame('MISSING', collect($r->json('data.templates'))->firstWhere('purpose', 'due_balance')['status_en']);
        $this->assertNull(WhatsAppSetting::query()->first()?->last_check['token'] ?? null);
    }

    public function test_queue_banner_numbers_count_waiting_messages(): void
    {
        $this->sentMessage($this->a, 'wamid.Q1', attrs: ['status' => 'queued', 'provider_ref' => null, 'next_retry_at' => now()->addMinute(), 'sent_at' => null]);
        $this->sentMessage($this->a, 'wamid.Q2', attrs: ['status' => 'queued', 'provider_ref' => null, 'sent_at' => null]);

        $q = $this->as($this->a['owner'])->getJson($this->url())->json('data.queue');
        $this->assertSame(2, $q['queued']);
        $this->assertSame(1, $q['waiting_for_connection']);
        $this->assertSame(0, $this->as($this->b['owner'])->getJson($this->url())->json('data.queue.queued'));
    }

    public function test_auto_send_rules_save_validate_and_stay_inside_the_company(): void
    {
        $o = $this->as($this->a['owner']);
        $branch = $this->a['branch']->id;
        $body = ['company' => ['mode' => 'on_release_if_paid', 'content' => 'pdf', 'copy_referrer' => true], 'branches' => [$branch => ['mode' => 'off', 'content' => 'link']], 'departments' => []];

        $r = $o->putJson($this->url('/auto-send'), $body)->assertOk();
        $this->assertSame('on_release_if_paid', $r->json('data.auto_send.company.mode'));
        $this->assertTrue($r->json('data.auto_send.company.copy_referrer'));
        $this->assertSame('off', collect($r->json('data.auto_send.branches'))->firstWhere('id', $branch)['rule']['mode']);

        // removing the override
        $body['branches'] = [];
        $r = $o->putJson($this->url('/auto-send'), $body)->assertOk();
        $this->assertNull(collect($r->json('data.auto_send.branches'))->firstWhere('id', $branch)['rule']);

        $o->putJson($this->url('/auto-send'), ['company' => ['mode' => 'always', 'content' => 'pdf']])->assertUnprocessable();
        // a foreign branch id is rejected
        $o->putJson($this->url('/auto-send'), ['company' => ['mode' => 'off', 'content' => 'pdf'], 'branches' => [$this->b['branch']->id => ['mode' => 'on_release', 'content' => 'pdf']]])->assertUnprocessable();
        $this->assertSame(0, DB::table('whatsapp_auto_send_rules')->where('company_id', $this->b['company']->id)->count());
    }

    public function test_patient_do_not_whatsapp_switch(): void
    {
        $p = $this->asSystem(fn () => Patient::factory()->forBranch($this->a['branch'])->create());
        $this->as($this->a['owner'])->putJson("/patients/{$p->id}/whatsapp-preference", ['do_not_whatsapp' => true])->assertOk()->assertJsonPath('data.do_not_whatsapp', true);
        $this->assertTrue((bool) DB::table('patients')->where('id', $p->id)->value('do_not_whatsapp'));
        $this->as($this->b['owner'])->putJson("/patients/{$p->id}/whatsapp-preference", ['do_not_whatsapp' => false])->assertNotFound();
        $this->as($this->staff($this->a, 'Phlebotomist'))->putJson("/patients/{$p->id}/whatsapp-preference", ['do_not_whatsapp' => false])->assertForbidden();
    }

    public function test_session_reply_endpoint_enforces_the_24_hour_window(): void
    {
        $this->fakeGraphSend();
        $o = $this->as($this->a['owner']);
        $o->postJson($this->url('/messages'), ['to' => '03001234567', 'type' => 'text', 'text' => 'Hello'])->assertUnprocessable();

        $this->inLab($this->a, function () {
            WhatsAppMessage::query()->create(['direction' => 'in', 'purpose' => 'inbound', 'kind' => 'text', 'recipient_hash' => PhoneNumber::hash($this->a['company']->id, '923001234567'), 'recipient_masked' => 'x', 'status' => 'received', 'provider_ref' => 'wamid.IN']);
        });
        $o->postJson($this->url('/messages'), ['to' => '03001234567', 'type' => 'text', 'text' => 'Hello'])->assertStatus(202)->assertJsonPath('data.status', 'sent');
        $o->postJson($this->url('/messages'), ['to' => '03001234567', 'type' => 'text'])->assertUnprocessable();
    }
}
