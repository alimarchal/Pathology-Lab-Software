<?php

namespace Tests\Feature\Reports;

use App\Models\Result\ReportAccessToken;
use App\Services\ReportAccessService;
use App\Services\Reports\VerificationLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** Security review 2: wrong proofs on one QR link are also capped cumulatively, so the 5-per-15-minutes lock cannot be waited out forever. */
class ReportVerificationLifetimeTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    private array $lab;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush();
        $this->lab = $this->createLab('Lifetime Lab');
        $x = $this->finalReport($this->lab);
        $this->url = $this->inLab($this->lab, fn () => app(VerificationLinks::class)->verificationUrl($x['report']));
    }

    private function token(): ReportAccessToken
    {
        $key = basename(parse_url($this->url, PHP_URL_PATH));

        return $this->asSystem(fn () => ReportAccessToken::query()->findOrFail(ReportAccessService::expandId(explode('.', $key)[0])));
    }

    public function test_the_lifetime_cap_locks_the_link_until_it_expires_even_after_each_short_lock_ends(): void
    {
        config(['reports.verify.lifetime_attempts' => 7]);
        for ($i = 0; $i < 5; $i++) {
            $this->post($this->url, ['dob' => '2000-01-01']);
        }
        $this->assertSame(5, (int) $this->token()->lifetime_failures);

        // the 15-minute lock ends; two more wrong guesses reach the cumulative cap
        $this->asSystem(fn () => DB::table('report_access_tokens')->where('id', $this->token()->id)->update(['locked_until' => now()->subMinute(), 'failed_attempts' => 0]));
        $this->post($this->url, ['dob' => '2000-01-02']);
        $this->post($this->url, ['dob' => '2000-01-03']);

        $t = $this->token();
        $this->assertSame(7, (int) $t->lifetime_failures);
        $this->assertTrue($t->locked_until->equalTo($t->expires_at), 'locked until the link expires');

        $this->post($this->url, ['dob' => '1990-05-17'])->assertRedirect();
        $this->get($this->url.'/pdf')->assertNotFound();
    }

    public function test_a_correct_proof_does_not_reset_the_lifetime_count(): void
    {
        $this->post($this->url, ['dob' => '2000-01-01']);
        $this->post($this->url, ['dob' => '1990-05-17']);

        $this->assertSame(1, (int) $this->token()->lifetime_failures);
        $this->assertSame(0, (int) $this->token()->failed_attempts);
    }
}
