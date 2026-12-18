<?php

namespace Tests\Feature\Install;

use App\Support\Install\RequirementsChecker;
use Illuminate\Http\Request;

class RequirementsCheckerTest extends InstallTestCase
{
    /** @return array<string, array<string, mixed>> */
    private function byKey(?Request $r = null): array
    {
        $out = [];
        foreach ((new RequirementsChecker)->run($r) as $c) {
            $out[$c['key']] = $c;
        }

        return $out;
    }

    public function test_every_line_has_a_status_a_label_and_a_known_group(): void
    {
        $checks = (new RequirementsChecker)->run();
        $this->assertGreaterThan(25, count($checks));
        foreach ($checks as $c) {
            $this->assertContains($c['status'], ['pass', 'warn', 'fail'], $c['key']);
            $this->assertNotSame('', $c['label']);
            $this->assertNotSame('', $c['detail']);
            $this->assertContains($c['group'], ['php', 'limits', 'files', 'web', 'database', 'system']);
            if ($c['status'] !== 'pass') {
                $this->assertTrue($c['fix'] !== null, "{$c['key']} must explain how to fix it");
            }
        }
    }

    public function test_the_required_php_extensions_are_all_listed(): void
    {
        $keys = array_keys($this->byKey());
        foreach (['pdo_pgsql', 'mbstring', 'intl', 'openssl', 'fileinfo', 'zip', 'bcmath', 'ctype', 'json', 'curl', 'xml'] as $ext) {
            $this->assertContains('ext_'.$ext, $keys, $ext);
        }
    }

    public function test_a_php_that_is_too_old_fails_and_a_new_one_passes(): void
    {
        config(['install.min_php' => '99.0.0']);
        $this->assertSame('fail', $this->byKey()['php']['status']);
        config(['install.min_php' => '8.3.0']);
        $this->assertSame('pass', $this->byKey()['php']['status']);
    }

    public function test_a_missing_env_file_is_created_for_you_and_a_missing_app_key_is_fixable(): void
    {
        @unlink($this->dir.'/.env');
        $c = $this->byKey();
        $this->assertSame('pass', $c['w_env']['status']);
        $this->assertStringContainsString('created', $c['w_env']['detail']);
        $this->assertSame('fail', $c['app_key']['status']);
        $this->assertNotNull($c['app_key']['fixable']);
    }

    public function test_a_missing_public_link_is_a_warning_with_a_one_click_fix_and_a_copyable_command(): void
    {
        $c = $this->byKey()['storage_link'];
        $this->assertSame('warn', $c['status']);
        $this->assertSame('storage_link', $c['fixable']);
        $this->assertStringContainsString('storage:link', (string) $c['command']);
    }

    public function test_a_url_mismatch_and_plain_http_are_warnings_only_and_never_block(): void
    {
        $checks = (new RequirementsChecker)->run(Request::create('http://other-host.test:8123/install'));
        $by = collect($checks)->keyBy('key');
        $this->assertSame('warn', $by['app_url']['status']);
        $this->assertSame('app_url', $by['app_url']['fixable']);
        $this->assertSame('warn', $by['https']['status']);
        $this->assertFalse(collect($checks)->whereIn('key', ['app_url', 'https'])->contains('status', 'fail'));
    }

    public function test_byte_parsing(): void
    {
        $this->assertSame(2 * 1024 ** 2, RequirementsChecker::bytes('2M'));
        $this->assertSame(1024 ** 3, RequirementsChecker::bytes('1G'));
        $this->assertSame(-1, RequirementsChecker::bytes('-1'));
        $this->assertSame(512 * 1024, RequirementsChecker::bytes('512K'));
    }

    public function test_has_failures_only_counts_failures(): void
    {
        $this->assertFalse(RequirementsChecker::hasFailures([['status' => 'pass'], ['status' => 'warn']]));
        $this->assertTrue(RequirementsChecker::hasFailures([['status' => 'pass'], ['status' => 'fail']]));
    }
}
