<?php

namespace App\Console\Commands;

use App\Support\Rbac\DefaultRoles;
use Illuminate\Console\Command;

/** Re-run the default-role upgrade for existing companies (safe: customised roles are listed, never changed). */
class UpgradeRolesCommand extends Command
{
    protected $signature = 'lab:upgrade-roles {--company= : only this company id} {--dry-run : show what would change}';

    protected $description = 'Add new stock permissions to untouched default roles of existing companies; customised roles are never overwritten';

    public function handle(): int
    {
        $report = DefaultRoles::upgradeExisting($this->option('company') ?: null, createMissing: false, dryRun: (bool) $this->option('dry-run'));

        $this->info(($this->option('dry-run') ? 'Would upgrade ' : 'Upgraded ').count($report['upgraded']).' role(s); created '.count($report['created']).' missing stock role(s).');
        foreach ($report['upgraded'] as $r) {
            $this->line("  {$r['company_id']}  {$r['role']}: +".count($r['added']).' -'.count($r['removed']));
        }
        foreach ($report['customised'] as $r) {
            $this->warn("  left alone (customised): {$r['company_id']}  {$r['role']}".($r['missing'] === [] ? '' : '  lacks '.count($r['missing']).' stock permission(s)'));
        }

        return self::SUCCESS;
    }
}
