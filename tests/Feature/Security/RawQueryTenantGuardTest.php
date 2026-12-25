<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RawQueryScanner;
use Tests\TestCase;

/**
 * Backstop for raw DB:: calls, which bypass the Eloquent company scope.
 *
 * Every DB::table()/select()/update()/delete()/statement() in app/ that touches a table with a company_id column must name company_id
 * (or use ->forCompany()) next to the statement, or be listed with a written reason in tests/Support/raw-query-allowlist.php.
 */
class RawQueryTenantGuardTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function tenantTables(): array
    {
        return array_map(fn ($r) => $r->table_name, DB::select(
            "SELECT c.table_name FROM information_schema.columns c
               JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name
              WHERE c.table_schema = current_schema() AND c.column_name = 'company_id' AND t.table_type = 'BASE TABLE'
              ORDER BY c.table_name"
        ));
    }

    public function test_every_tenant_table_has_a_not_null_company_id(): void
    {
        $nullable = DB::select(
            "SELECT c.table_name FROM information_schema.columns c
               JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name
              WHERE c.table_schema = current_schema() AND c.column_name = 'company_id' AND c.is_nullable = 'YES' AND t.table_type = 'BASE TABLE'"
        );
        // Plain INSERTs are not flagged by the scanner on the grounds that company_id is mandatory and parents are pinned by composite FKs.
        // Tables where it is legitimately optional (platform-level rows) are named here on purpose.
        $optional = array_map(fn ($r) => $r->table_name, $nullable);
        $this->assertSame([], array_values(array_diff($optional, ['audit_logs', 'users', 'roles', 'model_has_roles', 'model_has_permissions', 'sessions', 'platform_audit_logs', 'install_acceptances'])), 'tenant tables with a nullable company_id: '.implode(', ', $optional));
    }

    public function test_raw_queries_on_tenant_tables_name_company_id_or_are_allowlisted(): void
    {
        $tables = $this->tenantTables();
        $this->assertGreaterThan(50, count($tables), 'tenant table list could not be derived');

        $allow = require base_path('tests/Support/raw-query-allowlist.php');
        $found = RawQueryScanner::violations(app_path(), $tables, base_path());

        $unlisted = [];
        $used = [];
        foreach ($found as $v) {
            $key = $v['file'].'::'.$v['function'];
            if (isset($allow[$key])) {
                $used[$key] = true;

                continue;
            }
            $unlisted[] = "{$v['file']}:{$v['line']} {$v['call']}(".implode(',', $v['tables']).') in '.$v['function'];
        }

        $this->assertSame([], $unlisted, "Raw query on a tenant table without company_id. Add ->forCompany() / where company_id, or allowlist with a reason:\n".implode("\n", $unlisted));

        $stale = array_values(array_diff(array_keys($allow), array_keys($used)));
        $this->assertSame([], $stale, 'Stale allowlist entries (no longer match a raw query): '.implode(', ', $stale));

        foreach ($allow as $key => $reason) {
            $this->assertTrue(is_string($reason) && strlen(trim($reason)) >= 20, "Allowlist entry {$key} needs a written reason.");
        }
    }

    public function test_scanner_catches_an_unscoped_query_and_accepts_a_scoped_one(): void
    {
        $dir = sys_get_temp_dir().'/rqs_'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/Bad.php', "<?php\nclass Bad { function a() { return \\Illuminate\\Support\\Facades\\DB::table('patients')->where('id', 1)->first(); } }\n");
        file_put_contents($dir.'/Good.php', "<?php\nclass Good { function a() { return \\Illuminate\\Support\\Facades\\DB::table('patients')->forCompany()->where('id', 1)->first(); }\n function b() { return DB::table('patients')->where('company_id', 1)->first(); } }\n");
        try {
            $hits = RawQueryScanner::violations($dir, ['patients'], $dir);
            $this->assertCount(1, $hits);
            $this->assertSame('Bad.php', $hits[0]['file']);
        } finally {
            @unlink($dir.'/Bad.php');
            @unlink($dir.'/Good.php');
            @rmdir($dir);
        }
    }

    public function test_for_company_fails_closed_without_a_tenant_and_filters_with_one(): void
    {
        $lab = $this->createLab()['company'];
        $other = $this->createLab()['company'];
        $this->assertSame(0, DB::table('patients')->forCompany()->count(), 'no tenant must see nothing');
        $this->assertSame(0, DB::table('patients')->forCompany($lab->id)->count());
        $this->assertStringContainsString('"patients"."company_id" = ?', str_replace('`', '"', DB::table('patients')->forCompany($other->id)->toSql()));
    }
}
