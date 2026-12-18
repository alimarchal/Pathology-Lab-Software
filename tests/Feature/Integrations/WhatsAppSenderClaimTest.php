<?php

namespace Tests\Feature\Integrations;

use App\Models\User;
use App\Services\Messaging\WhatsApp\OptOuts;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsWhatsAppFixtures;
use Tests\TestCase;

/** Security review 2: a tenant cannot claim the platform sender or another company's sender to hijack inbound messages / STOPs. */
class WhatsAppSenderClaimTest extends TestCase
{
    use BuildsReportFixtures, BuildsWhatsAppFixtures, RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureWhatsApp();
        $this->a = $this->createLab('Lab A');
        $this->b = $this->createLab('Lab B');
    }

    private function as(User $u): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u);
    }

    private function save(array $lab, ?string $phoneId)
    {
        return $this->as($lab['owner'])->putJson('/settings/integrations/whatsapp', ['enabled' => true, 'default_language' => 'en', 'phone_number_id' => $phoneId]);
    }

    public function test_a_tenant_cannot_save_the_platform_sender_id(): void
    {
        $this->save($this->b, '1234567890')->assertJsonValidationErrors('phone_number_id');
        $this->assertNull(DB::table('whatsapp_settings')->where('company_id', $this->b['company']->id)->value('phone_number_id'));
    }

    public function test_a_sender_id_belongs_to_one_company_only(): void
    {
        $this->save($this->a, '5550001111')->assertOk();
        $this->save($this->b, '5550001111')->assertJsonValidationErrors('phone_number_id');
        $this->save($this->a, '5550001111')->assertOk(); // re-saving your own is fine

        $this->expectException(QueryException::class); // and the database refuses it even if validation were bypassed
        DB::table('whatsapp_settings')->where('company_id', $this->b['company']->id)->update(['phone_number_id' => '5550001111']);
    }

    public function test_a_legacy_claim_on_the_platform_sender_no_longer_steals_inbound_stops(): void
    {
        $this->ins('whatsapp_settings', ['company_id' => $this->a['company']->id, 'templates' => '{}']);
        $this->ins('whatsapp_settings', ['company_id' => $this->b['company']->id, 'templates' => '{}', 'phone_number_id' => '1234567890']);

        $this->webhook($this->inboundPayload('923001234567', 'STOP', 'wamid.IN-HIJ'))->assertOk();

        $this->assertTrue($this->asSystem(fn () => app(OptOuts::class)->isOptedOut($this->a['company']->id, '923001234567')), 'the company on the shared sender gets the STOP');
    }

    public function test_a_stop_also_reaches_the_company_that_wrote_to_the_number(): void
    {
        $this->ins('whatsapp_settings', ['company_id' => $this->a['company']->id, 'templates' => '{}', 'phone_number_id' => '5550002222']);
        $this->ins('whatsapp_settings', ['company_id' => $this->b['company']->id, 'templates' => '{}']);
        $this->sentMessage($this->b, 'wamid.OUT-B', '03001234567');

        // the STOP arrives on A's sender, but B is the company that messaged the patient
        $p = $this->inboundPayload('923001234567', 'STOP', 'wamid.IN-X');
        $p['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = '5550002222';
        $this->webhook($p)->assertOk();

        $this->assertTrue($this->asSystem(fn () => app(OptOuts::class)->isOptedOut($this->a['company']->id, '923001234567')));
        $this->assertTrue($this->asSystem(fn () => app(OptOuts::class)->isOptedOut($this->b['company']->id, '923001234567')));
    }
}
