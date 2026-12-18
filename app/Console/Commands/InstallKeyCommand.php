<?php

namespace App\Console\Commands;

use App\Support\Install\InstallKey;
use App\Support\Install\InstallState;
use Illuminate\Console\Command;

/** Prints the one-time key the web installer asks for on its first step. */
class InstallKeyCommand extends Command
{
    protected $signature = 'lab:install-key {--regenerate : Replace the key with a new one}';

    protected $description = 'Show the one-time install key the web installer (/install) asks for';

    public function handle(): int
    {
        if (InstallState::isInstalled()) {
            $this->components->info('This server is already installed; the installer is locked and needs no key.');

            return self::SUCCESS;
        }

        if ($this->option('regenerate')) {
            InstallKey::forget();
        }

        $key = InstallKey::current();
        $this->newLine();
        $this->line('  Install key:  <options=bold>'.$key.'</>');
        $this->line('  Open:         '.rtrim((string) config('app.url'), '/').'/install');
        $this->line('  The key is also stored in storage/app/install-key.txt (readable only by the server user) and is deleted when the installation finishes.');
        if (! InstallKey::required()) {
            $this->components->warn('The key is NOT being asked for right now (APP_ENV=local or INSTALL_OPEN=true).');
        }
        $this->newLine();

        return self::SUCCESS;
    }
}
