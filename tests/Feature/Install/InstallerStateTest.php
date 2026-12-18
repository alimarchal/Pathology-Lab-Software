<?php

namespace Tests\Feature\Install;

use App\Support\Install\InstallerState;

/** The wizard state machine: server-side, resumable, never holds secrets. */
class InstallerStateTest extends InstallTestCase
{
    public function test_a_fresh_installer_starts_at_welcome_and_only_welcome_is_open(): void
    {
        $s = InstallerState::load();
        $this->assertSame('welcome', InstallerState::firstOpen($s));
        $this->assertTrue(InstallerState::unlocked($s, 'welcome'));
        $this->assertFalse(InstallerState::unlocked($s, 'terms'));
        $this->assertFalse(InstallerState::unlocked($s, 'finish'));
    }

    public function test_completing_a_step_opens_the_next_one_in_order(): void
    {
        $order = InstallerState::STEPS;
        $this->assertSame(['welcome', 'terms', 'requirements', 'database', 'install', 'company', 'branding', 'integrations', 'finish'], $order);
        foreach (array_slice($order, 0, -1) as $i => $step) {
            $s = InstallerState::complete($step);
            $this->assertTrue(InstallerState::unlocked($s, $order[$i + 1]), "after {$step} the next step opens");
            if ($i + 2 < count($order)) {
                $this->assertFalse(InstallerState::unlocked($s, $order[$i + 2]), 'but steps cannot be skipped');
            }
        }
    }

    public function test_completing_twice_is_idempotent_and_resume_lands_on_the_first_open_step(): void
    {
        InstallerState::complete('welcome');
        $a = InstallerState::complete('terms');
        $b = InstallerState::complete('terms');
        $this->assertSame($a['done'], $b['done']);
        $this->assertSame(['welcome', 'terms'], $b['done']);
        $this->assertSame('requirements', InstallerState::firstOpen(InstallerState::load()), 'a refresh or crash resumes here');
        $this->assertTrue(InstallerState::exists());
    }

    public function test_state_file_is_private_and_clear_removes_it(): void
    {
        InstallerState::complete('welcome');
        $file = $this->dir.'/storage/app/installer-state.json';
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        InstallerState::clear();
        $this->assertFileDoesNotExist($file);
        $this->assertFalse(InstallerState::exists());
    }

    public function test_a_corrupt_state_file_falls_back_to_the_defaults(): void
    {
        file_put_contents($this->dir.'/storage/app/installer-state.json', '{broken');
        $this->assertSame('welcome', InstallerState::firstOpen(InstallerState::load()));
    }

    public function test_going_back_and_to_a_locked_step_over_http(): void
    {
        $this->unlocked()->postJson('/install/api/welcome')->assertOk();
        $this->unlocked()->postJson('/install/api/back', ['step' => 'welcome'])->assertOk()->assertJsonPath('current', 'welcome');
        $this->unlocked()->postJson('/install/api/back', ['step' => 'database'])->assertStatus(422);
        $this->unlocked()->postJson('/install/api/back', ['step' => 'nonsense'])->assertStatus(422);
    }
}
