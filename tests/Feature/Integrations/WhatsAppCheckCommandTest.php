<?php

namespace Tests\Feature\Integrations;

use App\Models\Messaging\WhatsAppSetting;
use App\Services\Messaging\WhatsApp\TemplateCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsWhatsAppFixtures;
use Tests\TestCase;

/** php artisan whatsapp:check against a faked Graph API. */
class WhatsAppCheckCommandTest extends TestCase
{
    use BuildsWhatsAppFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureWhatsApp();
        $this->lab = $this->createLab('Check Lab');
    }

    /** @param  array<string, string>  $statuses template name => status (English version) */
    private function fakeMeta(array $statuses = [], int $numberStatus = 200, bool $subscribed = true): void
    {
        Http::fake(function (Request $r) use ($statuses, $numberStatus, $subscribed) {
            $u = $r->url();

            if (str_contains($u, '/1234567890')) {
                return $numberStatus === 200
                    ? Http::response(['display_phone_number' => '+92 300 1112233', 'verified_name' => 'Check Lab', 'quality_rating' => 'GREEN', 'name_status' => 'APPROVED'], 200)
                    : Http::response(['error' => ['message' => 'Error validating access token', 'code' => 190]], 401);
            }
            if (str_contains($u, '/message_templates')) {
                $data = [];
                foreach ($statuses as $name => $status) {
                    $data[] = ['name' => $name, 'status' => $status, 'language' => 'en', 'category' => 'UTILITY'] + ($status === 'REJECTED' ? ['rejected_reason' => 'INVALID_FORMAT'] : []);
                }

                return Http::response(['data' => $data], 200);
            }
            if (str_contains($u, '/subscribed_apps')) {
                return Http::response(['data' => $subscribed ? [['whatsapp_business_api_data' => ['id' => '1']]] : []], 200);
            }

            return Http::response(['id' => '987654321', 'name' => 'Check Lab WABA'], 200);
        });
    }

    private function allApproved(): array
    {
        return array_fill_keys(array_map(fn ($p) => TemplateCatalog::resolve($p, 'en')['name'], TemplateCatalog::purposes()), 'APPROVED');
    }

    public function test_everything_in_place_succeeds(): void
    {
        $this->fakeMeta($this->allApproved());

        $this->artisan('whatsapp:check')
            ->expectsOutputToContain('Check Lab')
            ->expectsOutputToContain('WhatsApp is connected')
            ->assertSuccessful();
    }

    public function test_it_never_prints_a_secret(): void
    {
        $this->fakeMeta($this->allApproved());
        Artisan::call('whatsapp:check');
        $out = Artisan::output();

        foreach (['EAAB-secret-token-value', $this->appSecret, 'verify-me-please'] as $secret) {
            $this->assertStringNotContainsString($secret, $out);
        }
    }

    public function test_missing_keys_are_named_exactly_and_meta_is_not_called(): void
    {
        config(['whatsapp.access_token' => null, 'whatsapp.business_account_id' => null, 'whatsapp.app_secret' => '', 'whatsapp.verify_token' => null]);

        $this->artisan('whatsapp:check')
            ->expectsOutputToContain('Missing in .env: WHATSAPP_ACCESS_TOKEN, WHATSAPP_BUSINESS_ACCOUNT_ID, WHATSAPP_APP_SECRET, WHATSAPP_VERIFY_TOKEN')
            ->expectsOutputToContain('NOT fully connected')
            ->assertFailed();
        Http::assertNothingSent();
    }

    public function test_nothing_configured_lists_all_five_keys(): void
    {
        config(['whatsapp.access_token' => null, 'whatsapp.phone_number_id' => null, 'whatsapp.business_account_id' => null, 'whatsapp.app_secret' => null, 'whatsapp.verify_token' => null, 'whatsapp.enabled' => null, 'whatsapp.provider' => null]);

        $this->artisan('whatsapp:check')->expectsOutputToContain('WHATSAPP_ACCESS_TOKEN, WHATSAPP_PHONE_NUMBER_ID, WHATSAPP_BUSINESS_ACCOUNT_ID, WHATSAPP_APP_SECRET, WHATSAPP_VERIFY_TOKEN')->assertFailed();
    }

    public function test_an_expired_token_is_reported_with_the_fix(): void
    {
        $this->fakeMeta($this->allApproved(), numberStatus: 401);

        $this->artisan('whatsapp:check')->expectsOutputToContain('invalid or expired')->expectsOutputToContain('WHATSAPP_ACCESS_TOKEN')->assertFailed();
    }

    public function test_template_statuses_pending_rejected_and_missing_are_shown(): void
    {
        $approved = $this->allApproved();
        $approved['report_ready'] = 'PENDING';
        $approved['payment_receipt'] = 'REJECTED';
        unset($approved['due_balance']);
        $this->fakeMeta($approved);

        $this->artisan('whatsapp:check')->expectsOutputToContain('REJECTED (INVALID_FORMAT)')->expectsOutputToContain('MISSING')->expectsOutputToContain('PENDING')->assertFailed();

        $saved = DB::table('whatsapp_settings')->where('company_id', $this->lab['company']->id)->first();
        $this->assertNotNull($saved->last_check_at);
        $this->assertStringNotContainsString('EAAB-secret', (string) $saved->last_check);
    }

    public function test_pending_only_is_a_warning_not_a_failure(): void
    {
        $approved = $this->allApproved();
        $approved['report_ready'] = 'PENDING';
        $this->fakeMeta($approved);

        $this->artisan('whatsapp:check')->expectsOutputToContain('waiting for Meta')->assertSuccessful();
    }

    public function test_company_template_mapping_is_what_gets_checked(): void
    {
        $this->inLab($this->lab, fn () => WhatsAppSetting::current()->forceFill(['templates' => ['report_ready' => ['name' => 'my_custom_report']]])->save());
        $approved = $this->allApproved();
        $approved['my_custom_report'] = 'APPROVED';
        $this->fakeMeta($approved);

        $this->artisan('whatsapp:check')->expectsOutputToContain('my_custom_report')->assertSuccessful();
    }

    public function test_offline_is_reported_as_a_warning_without_crashing(): void
    {
        Http::fake(fn () => throw new ConnectionException('no route to host'));

        $this->artisan('whatsapp:check')->expectsOutputToContain('Could not reach Meta')->assertSuccessful();
    }

    public function test_unsubscribed_webhook_is_warned_about(): void
    {
        $this->fakeMeta($this->allApproved(), subscribed: false);

        $this->artisan('whatsapp:check')->expectsOutputToContain('No app is subscribed')->assertSuccessful();
    }

    public function test_offline_flag_checks_only_env(): void
    {
        $this->artisan('whatsapp:check --offline')->expectsOutputToContain('Not asked')->assertSuccessful();
        Http::assertNothingSent();
    }
}
