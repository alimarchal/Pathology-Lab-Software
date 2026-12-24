<?php

namespace Tests\Feature\Ai;

use App\Http\Middleware\HandleInertiaRequests;
use App\Services\Ai\AiSettings;
use App\Support\Access\NavBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsAiFixtures;
use Tests\TestCase;

/** The small server glue the AI screens rely on: honest panel state, Inertia page names, nav and settings-hub entries. */
class AiUiGlueTest extends TestCase
{
    use BuildsAiFixtures, RefreshDatabase;

    private array $lab;

    private array $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootAi();
        $this->order = $this->aiOrder($this->lab);
    }

    private function panel(string $who = 'path')
    {
        return $this->ai($this->lab, $who)->getJson(route('ai.orders.analyses', $this->order['order']->id));
    }

    private function inertia(string $who, string $url)
    {
        return $this->ai($this->lab, $who)->withHeaders(['Accept' => 'text/html, application/xhtml+xml', 'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), 'X-Requested-With' => 'XMLHttpRequest'])->get($url);
    }

    public function test_the_order_panel_reports_ready_when_everything_is_on(): void
    {
        $this->panel()->assertOk()->assertJsonPath('ai.state', 'ready')->assertJsonPath('ai.ready', true)->assertJsonPath('ai.active', true)
            ->assertJsonPath('ai_warning.removable', false)->assertJsonPath('can.request', true);
    }

    public function test_the_panel_says_why_it_is_inactive(): void
    {
        config(['ai.enabled' => false]);
        $this->panel()->assertNotFound();

        config(['ai.enabled' => true]);
        $this->inLab($this->lab, fn () => app(AiSettings::class)->update(['enabled' => false], $this->lab['owner']));
        $this->panel()->assertNotFound();

        $this->inLab($this->lab, fn () => app(AiSettings::class)->update(['enabled' => true], $this->lab['owner']));
        config(['ai.terms_version' => '2099-01-01']);
        $this->panel()->assertNotFound();
    }

    public function test_no_key_means_no_models_and_an_honest_unavailable_state(): void
    {
        config(['ai.providers.anthropic.key' => null, 'ai.providers.openai.key' => null, 'ai.providers.gemini.key' => null, 'ai.providers.deepseek.key' => null]);
        $this->panel()->assertJsonPath('ai.state', 'no_models')->assertJsonPath('ai.ready', false)->assertJsonPath('ai.active', true);
        $this->ai($this->lab, 'path')->postJson(route('ai.orders.analyses.store', $this->order['order']->id))->assertStatus(422)->assertJsonPath('reason', 'no_providers');
        Http::assertNothingSent();
    }

    public function test_the_pages_exist_under_their_component_names(): void
    {
        $this->inertia('owner', route('ai.settings.show'))->assertOk()->assertJsonPath('component', 'Lab/Ai/Settings')->assertJsonPath('props.settings.consent.current', true);
        $this->inertia('owner', route('ai.usage'))->assertOk()->assertJsonPath('component', 'Lab/Ai/Usage')->assertJsonStructure(['props' => ['usage' => ['month', 'by_provider', 'monthly_budget_usd']]]);
        $this->inertia('path', route('ai.analyses.index'))->assertOk()->assertJsonPath('component', 'Lab/Ai/Index');
        $this->inertia('path', route('ai.orders.analyses', $this->order['order']->id))->assertOk()->assertJsonPath('component', 'Lab/Ai/Order')->assertJsonPath('props.ai.state', 'ready');
    }

    public function test_the_show_page_carries_languages_and_request_right(): void
    {
        $this->fakeEnsemble();
        $id = $this->ai($this->lab, 'path')->postJson(route('ai.orders.analyses.store', $this->order['order']->id))->json('data.analysis.id');

        $this->inertia('path', route('ai.analyses.show', $id))->assertOk()->assertJsonPath('component', 'Lab/Ai/Show')
            ->assertJsonPath('props.ai.languages', ['en', 'ur'])->assertJsonPath('props.can.review', true)->assertJsonPath('props.can.request', true)
            ->assertJsonPath('props.ai_warning.removable', false);
    }

    public function test_settings_and_usage_stay_behind_ai_configure(): void
    {
        $this->ai($this->lab, 'reception')->getJson(route('ai.settings.show'))->assertForbidden();
        $this->ai($this->lab, 'reception')->getJson(route('ai.usage'))->assertForbidden();
    }

    public function test_the_nav_lists_ai_under_insights_only_while_it_is_on(): void
    {
        $item = fn ($user) => $this->inLab($this->lab, fn () => collect(app(NavBuilder::class)->forUser($user)['items'])->firstWhere('key', 'ai'));

        $this->assertSame('lab', $item($this->lab['path'])['group']);
        $this->assertNull($item($this->lab['reception']));

        $this->inLab($this->lab, fn () => app(AiSettings::class)->update(['enabled' => false], $this->lab['owner']));
        $this->assertNull($item($this->lab['path']), 'switched off for the company: no menu entry');

        $this->inLab($this->lab, fn () => app(AiSettings::class)->update(['enabled' => true], $this->lab['owner']));
        config(['ai.enabled' => false]);
        $this->assertNull($item($this->lab['path']), 'platform switch off: no menu entry');
    }

    public function test_the_settings_hub_links_to_ai_for_the_configurator(): void
    {
        $res = $this->inertia('owner', route('settings'))->assertOk();
        $this->assertSame('/lab/ai/settings', collect($res->json('props.groups'))->flatMap(fn ($g) => $g['items'])->firstWhere('key', 'ai')['href'] ?? null);
        $manager = $this->inertia('manager', route('settings'))->assertOk();
        $this->assertNull(collect($manager->json('props.groups'))->flatMap(fn ($g) => $g['items'])->firstWhere('key', 'ai'), 'not for somebody without the permission');
    }
}
