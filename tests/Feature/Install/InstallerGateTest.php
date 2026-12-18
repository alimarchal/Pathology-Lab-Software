<?php

namespace Tests\Feature\Install;

use App\Support\Install\InstallKey;
use App\Support\Install\InstallState;

/** Install state, the lock, the redirect, the 404 after install and the takeover key. No database is needed. */
class InstallerGateTest extends InstallTestCase
{
    public function test_testing_environment_behaves_as_installed_unless_enforced(): void
    {
        config(['install.enforce_in_testing' => false]);
        InstallState::flush();
        $this->assertTrue(InstallState::isInstalled());
    }

    public function test_not_installed_without_lock_and_database(): void
    {
        $this->assertFalse(InstallState::isInstalled());
    }

    public function test_everything_else_redirects_to_install_before_installation(): void
    {
        $this->get('/dashboard')->assertRedirect('/install');
        $this->get('/login')->assertRedirect('/install');
        $this->get('/')->assertRedirect('/install');
        $this->getJson('/api/v1/me')->assertStatus(503)->assertJsonPath('install_url', url('/install'));
    }

    public function test_the_installer_page_and_assets_are_served_before_installation(): void
    {
        $this->get('/install')->assertOk();
        $this->get('/up')->assertStatus(200);
        $this->get('/install/api/state')->assertOk()->assertJsonPath('key_required', true)->assertJsonPath('current', 'welcome');
    }

    public function test_every_install_url_is_404_once_the_lock_exists(): void
    {
        InstallState::writeLock(['version' => 'x']);
        InstallState::flush();
        foreach (['/install', '/install/', '/install/api/state', '/install/summary', '/install/anything/else'] as $url) {
            $this->get($url)->assertNotFound();
        }
        foreach (['unlock', 'terms', 'database', 'company', 'branding', 'integrations', 'fix', 'back', 'tasks/finish/run'] as $api) {
            $this->postJson('/install/api/'.$api, [])->assertNotFound();
        }
        $this->get('/dashboard')->assertRedirect('/login'); // the normal application, not the installer
    }

    public function test_a_corrupt_or_empty_lock_file_does_not_count_as_installed(): void
    {
        file_put_contents($this->dir.'/storage/app/installed.json', '{not json');
        InstallState::flush();
        $this->assertFalse(InstallState::isInstalled());
        file_put_contents($this->dir.'/storage/app/installed.json', '{}');
        InstallState::flush();
        $this->assertFalse(InstallState::isInstalled());
    }

    public function test_lock_is_memoised_for_the_process(): void
    {
        InstallState::writeLock(['version' => '1']);
        InstallState::flush();
        $this->assertTrue(InstallState::isInstalled());
        @unlink($this->dir.'/storage/app/installed.json');
        $this->assertTrue(InstallState::isInstalled(), 'the answer is cached per process, so the check costs nothing');
        InstallState::flush();
        $this->assertFalse(InstallState::isInstalled());
    }

    public function test_the_key_is_created_once_with_a_safe_mode_and_a_good_format(): void
    {
        $key = InstallKey::current();
        $this->assertMatchesRegularExpression('/^[0-9A-F]{5}(-[0-9A-F]{5}){3}$/', $key);
        $this->assertSame($key, InstallKey::current());
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir.'/storage/app/install-key.txt')), -4));
        $this->assertTrue(InstallKey::matches(strtolower(str_replace('-', ' ', $key))), 'case and separators do not matter');
        $this->assertFalse(InstallKey::matches(''));
        $this->assertFalse(InstallKey::matches('AAAAA-AAAAA-AAAAA-AAAAA'));
        InstallKey::forget();
        $this->assertFileDoesNotExist($this->dir.'/storage/app/install-key.txt');
    }

    public function test_steps_are_refused_until_the_key_is_entered(): void
    {
        $this->postJson('/install/api/welcome')->assertStatus(403);
        $this->postJson('/install/api/terms', ['accept' => true, 'name' => 'Someone'])->assertStatus(403);
        $this->postJson('/install/api/database', ['host' => 'x', 'port' => 5432, 'database' => 'd', 'username' => 'u'])->assertStatus(403);
        $this->assertFileDoesNotExist($this->dir.'/storage/app/installer-state.json');
    }

    public function test_wrong_key_is_rejected_and_right_key_unlocks(): void
    {
        $key = InstallKey::current();
        $this->postJson('/install/api/unlock', ['key' => 'AAAAA-AAAAA-AAAAA-AAAAA'])->assertStatus(422);
        $this->postJson('/install/api/unlock', ['key' => $key])->assertOk()->assertJsonPath('unlocked', true);
        $this->assertTrue(session('installer_unlocked'));
    }

    public function test_no_key_is_needed_in_a_local_environment_or_with_install_open(): void
    {
        config(['install.open' => true]);
        $this->assertFalse(InstallKey::required());
        $this->postJson('/install/api/welcome')->assertOk();

        config(['install.open' => false]);
        $this->app['env'] = 'local';
        $this->assertFalse(InstallKey::required());
        $this->app['env'] = 'testing';
        $this->assertTrue(InstallKey::required());
    }

    public function test_the_unlock_endpoint_is_throttled(): void
    {
        $statuses = [];
        for ($i = 0; $i < 12; $i++) {
            $statuses[] = $this->postJson('/install/api/unlock', ['key' => 'BBBBB-BBBBB-BBBBB-BBBBB'])->status();
        }
        $this->assertContains(429, $statuses, 'guessing the key must be rate limited');
    }

    public function test_the_install_key_is_never_in_the_state_payload(): void
    {
        $key = InstallKey::current();
        $body = $this->unlocked()->get('/install/api/state')->getContent();
        $this->assertStringNotContainsString($key, (string) $body);
        $this->assertStringNotContainsString($key, (string) $this->get('/install')->getContent());
    }

    public function test_the_installer_needs_no_database_and_no_env_file(): void
    {
        @unlink($this->dir.'/.env');
        $this->get('/install')->assertOk();
        $this->get('/install/api/state')->assertOk();
    }
}
