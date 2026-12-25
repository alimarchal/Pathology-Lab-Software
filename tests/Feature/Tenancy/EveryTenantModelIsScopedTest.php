<?php

namespace Tests\Feature\Tenancy;

use App\Models\Scopes\CompanyScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** Safety net for new modules: any model on a table with company_id must carry the fail-closed company scope. */
class EveryTenantModelIsScopedTest extends TestCase
{
    use RefreshDatabase;

    /** Global/platform tables that legitimately have a company_id but are resolved before any tenant exists. */
    private const EXEMPT = ['users', 'roles'];

    public function test_every_model_on_a_company_table_has_the_company_scope_and_fails_closed(): void
    {
        $checked = 0;

        foreach ((new Finder)->files()->in(app_path('Models'))->exclude(['Concerns', 'Scopes'])->name('*.php') as $file) {
            $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            /** @var Model $model */
            $model = new $class;

            if (! Schema::hasColumn($model->getTable(), 'company_id') || in_array($model->getTable(), self::EXEMPT, true)) {
                continue;
            }

            $this->assertTrue($class::hasGlobalScope(CompanyScope::class), "{$class} is on a tenant table but has no CompanyScope");

            // no user, no tenant: nothing may be visible
            $this->assertSame(0, $class::query()->count(), "{$class} leaks rows without a tenant");
            $checked++;
        }

        $this->assertGreaterThanOrEqual(60, $checked);
    }

    public function test_every_tenant_table_pins_its_company_with_a_composite_key_or_a_company_fk(): void
    {
        $this->needsPostgres();
        $tables = collect(\DB::select("SELECT table_name FROM information_schema.columns WHERE table_schema = current_schema() AND column_name = 'company_id'"))->pluck('table_name');

        foreach ($tables as $table) {
            $has = \DB::scalar(<<<'SQL'
SELECT count(*) FROM pg_constraint c
WHERE c.conrelid = ?::regclass AND c.contype = 'f'
  AND EXISTS (SELECT 1 FROM unnest(c.conkey) k JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k WHERE a.attname = 'company_id')
SQL, [$table]);
            $this->assertGreaterThan(0, (int) $has, "{$table} has company_id but no foreign key that includes it");
        }

        $this->assertGreaterThan(70, $tables->count());
    }
}
