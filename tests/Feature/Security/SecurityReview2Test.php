<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Security review 2: CSP log hygiene, patient search throttle + audit, safe .env.example defaults. */
class SecurityReview2Test extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    public function test_csp_reports_are_truncated_and_stripped_of_control_characters(): void
    {
        Log::spy();
        $evil = "script-src\r\nFAKE LOG LINE ".str_repeat('A', 5000);
        $this->postJson('/csp-report', ['csp-report' => ['violated-directive' => $evil, 'blocked-uri' => "https://evil.example\n/x", 'document-uri' => str_repeat('b', 3000)]])->assertNoContent();

        Log::shouldHaveReceived('warning')->withArgs(function ($m, $ctx) {
            $all = json_encode($ctx);

            return $m === 'csp_violation' && mb_strlen((string) $ctx['directive']) <= 60 && ! preg_match('/[\x00-\x1F]/', (string) $ctx['directive'].(string) $ctx['blocked'])
                && mb_strlen((string) $ctx['document']) <= 40 && strlen($all) < 400;
        })->once();
    }

    public function test_patient_search_is_rate_limited_and_audited_without_the_search_term(): void
    {
        $lab = $this->bootLab('Search Lab');
        config(['lab.patient_search_per_minute' => 3]);
        $term = 'Zubaida Qureshi';

        foreach (range(1, 3) as $_) {
            $this->as($lab['reception'])->getJson('/lab/patients/search?q='.urlencode($term))->assertOk();
        }
        $this->as($lab['reception'])->getJson('/lab/patients/search?q='.urlencode($term))->assertStatus(429);

        $rows = DB::table('audit_logs')->where('company_id', $lab['company']->id)->whereRaw("new_values->>'action' = 'patient_search'")->get();
        $this->assertCount(3, $rows);
        $this->assertStringNotContainsString('Zubaida', json_encode($rows));
        // another user has their own allowance
        $this->as($lab['manager'])->getJson('/lab/patients/search?q='.urlencode($term))->assertOk();
    }

    public function test_env_example_ships_safe_defaults(): void
    {
        $env = (string) file_get_contents(base_path('.env.example'));
        $this->assertMatchesRegularExpression('/^APP_DEBUG=false$/m', $env);
        $this->assertMatchesRegularExpression('/^SESSION_ENCRYPT=true$/m', $env);
        $this->assertMatchesRegularExpression('/^# SESSION_SECURE_COOKIE=true$/m', $env);
        $this->assertMatchesRegularExpression('/^ANALYZER_LISTEN_HOST=127\.0\.0\.1$/m', $env);
    }
}
