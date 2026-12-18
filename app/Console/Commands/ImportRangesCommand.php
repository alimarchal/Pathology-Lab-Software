<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Catalog\RangeImporter;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Loads a lab's own sourced reference ranges from CSV (see docs/reference-ranges.md). The same rules and the same code as the
 * "Import reference ranges" screen: nothing is saved when a single row is wrong, and --dry-run reports exactly what a real run would do.
 */
class ImportRangesCommand extends Command
{
    protected $signature = 'lab:import-ranges
        {file : CSV (see the template on Settings > Catalog > Import reference ranges, or lab:ranges-template)}
        {--company= : Company id or slug (required)}
        {--user= : E-mail of the user the import is recorded for (required unless --dry-run); needs catalog.ranges_import}
        {--dry-run : Validate and report, change nothing}';

    protected $description = 'Import reference ranges with their source from a CSV (all rows or none; --dry-run previews)';

    public function handle(RangeImporter $importer, CurrentTenant $tenant): int
    {
        $ref = (string) $this->option('company');
        $isUuid = (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $ref);
        $company = $ref === '' ? null : DB::table('companies')->whereNull('deleted_at')->where(fn ($q) => $q->where('slug', $ref)->when($isUuid, fn ($w) => $w->orWhere('id', $ref)))->first();
        if ($company === null) {
            $this->error('Give an existing company with --company=<id or slug>.');

            return self::FAILURE;
        }

        $path = (string) $this->argument('file');
        if (! is_file($path) || ! is_readable($path)) {
            $this->error("Cannot read {$path}.");

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $user = $this->option('user') ? User::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('email', (string) $this->option('user'))->first() : null;
        if ($user === null && ! $dry) {
            $this->error('Give --user=<e-mail of a user of this company> so the import is recorded against a person (or use --dry-run).');

            return self::FAILURE;
        }

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($company->id);
        $user ??= User::query()->withoutGlobalScopes()->where('company_id', $company->id)->orderBy('created_at')->first();

        if ($user === null || (! $dry && ! $user->can('catalog.ranges_import'))) {
            $this->error($user === null ? 'The company has no users.' : "{$user->email} does not hold catalog.ranges_import.");

            return self::FAILURE;
        }

        Auth::setUser($user);
        $result = $tenant->runAs($company->id, null, fn () => $importer->run($company->id, $path, $user, $dry, basename($path)));

        foreach ($result['file_errors'] as $e) {
            $this->error($e);
        }
        foreach ($result['rows'] as $r) {
            if ($r['status'] === 'error') {
                foreach ($r['errors'] as $e) {
                    $this->line("<fg=red>line {$r['line']}</> {$r['test_code']}/{$r['parameter_code']} {$r['band']}: {$e}");
                }
            } else {
                foreach ($r['warnings'] as $w) {
                    $this->line("<fg=yellow>line {$r['line']}</> {$r['test_code']}/{$r['parameter_code']}: {$w}");
                }
            }
        }

        $s = $result['summary'];
        $this->table(['rows', 'created', 'replaced placeholder', 'unchanged', 'blank (skipped)', 'errors', 'warnings'], [[$s['rows'], $s['created'], $s['replaced'], $s['unchanged'], $s['skipped_blank'], $s['errors'], $s['warnings']]]);

        if (! $result['ok']) {
            $this->error('Nothing was saved: fix the rows above and run again.');

            return self::FAILURE;
        }

        $this->info($dry ? 'Dry run: the file is valid, nothing was saved.' : 'Ranges imported.');

        return self::SUCCESS;
    }
}
