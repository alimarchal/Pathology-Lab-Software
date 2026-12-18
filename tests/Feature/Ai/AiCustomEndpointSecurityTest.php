<?php

namespace Tests\Feature\Ai;

use App\Models\Platform\Setting;
use App\Services\Ai\AiSettings;
use App\Services\Ai\UrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\BuildsAiFixtures;
use Tests\TestCase;

/** Security review 2: the platform's .env custom key never travels to a company-chosen URL; the URL guard covers IPv6 and pins the address. */
class AiCustomEndpointSecurityTest extends TestCase
{
    use BuildsAiFixtures, RefreshDatabase;

    public function test_the_env_custom_key_is_not_sent_to_a_company_supplied_base_url(): void
    {
        config(['ai.providers.custom.key' => 'PLATFORM-SECRET-KEY', 'ai.providers.custom.model' => 'm', 'ai.providers.custom.base_url' => null]);
        $lab = $this->bootAi();
        $this->inLab($lab, function () {
            Setting::put('ai', 'ai.settings', ['advanced' => ['custom' => ['base_url' => 'https://93.184.216.34/v1', 'model' => 'x']]]);
            $cfg = app(AiSettings::class)->providerConfig('custom');
            $this->assertSame('', $cfg['key']);
            $this->assertSame('none', $cfg['key_source']);
        });
    }

    public function test_the_env_custom_key_still_works_with_the_env_base_url(): void
    {
        config(['ai.providers.custom.key' => 'PLATFORM-SECRET-KEY', 'ai.providers.custom.model' => 'm', 'ai.providers.custom.base_url' => 'https://llm.example.com/v1']);
        $lab = $this->bootAi();
        $this->inLab($lab, function () {
            $cfg = app(AiSettings::class)->providerConfig('custom');
            $this->assertSame('PLATFORM-SECRET-KEY', $cfg['key']);
            $this->assertSame('env', $cfg['key_source']);
        });
    }

    public function test_ipv6_literals_and_mapped_addresses_are_judged_by_range(): void
    {
        foreach (['::1', 'fe80::1', 'fd00::1', '::ffff:10.0.0.5', '::ffff:127.0.0.1', '10.1.1.1'] as $ip) {
            $this->assertFalse(UrlGuard::isPublic($ip), $ip);
        }
        $this->assertTrue(UrlGuard::isPublic('2606:4700:4700::1111'));
        $this->assertTrue(UrlGuard::isPublic('8.8.8.8'));
        foreach (['https://[fd00::1]/v1', 'https://[::ffff:10.0.0.5]/v1'] as $url) {
            try {
                UrlGuard::assertAllowed($url);
                $this->fail("accepted {$url}");
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_an_unresolvable_host_fails_closed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        UrlGuard::assertAllowed('https://no-such-host-zzzz-12345.example.invalid/v1');
    }

    public function test_pin_options_are_empty_for_literal_ips_and_when_private_hosts_are_allowed(): void
    {
        $this->assertSame([], UrlGuard::pinOptions('https://8.8.8.8/v1'));
        $this->assertSame([], UrlGuard::pinOptions('https://anything.example/v1', true));
    }
}
