<?php

namespace Tests\Feature\Schema;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * "Index every FK": PostgreSQL does not index the referencing side of a foreign key, so each parent DELETE/UPDATE would scan (and lock) the child.
 * lab_fk_gaps() (migration 2027_01_10_000002) lists keys no index can serve. A failure here means a new migration added a foreign key without one:
 * add `CREATE INDEX ... (company_id, <col>) [WHERE <col> IS NOT NULL]` next to it (a partial index on a nullable column is free for NULL rows).
 */
class ForeignKeyIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_foreign_key_has_a_supporting_index(): void
    {
        $this->needsPostgres();
        $gaps = DB::select('SELECT table_name, constraint_name, columns FROM lab_fk_gaps()');

        $this->assertSame([], array_map(fn ($g) => "{$g->table_name}.{$g->constraint_name} {$g->columns}", $gaps), 'foreign keys without an index');
    }

    public function test_no_index_is_an_exact_prefix_duplicate_of_another(): void
    {
        $this->needsPostgres();
        $dups = DB::select(<<<'SQL'
SELECT a.indrelid::regclass::text AS tbl, ca.relname AS redundant, cb.relname AS covered_by
FROM pg_index a JOIN pg_index b ON a.indrelid = b.indrelid AND a.indexrelid <> b.indexrelid
JOIN pg_class ca ON ca.oid = a.indexrelid JOIN pg_class cb ON cb.oid = b.indexrelid
JOIN pg_class t ON t.oid = a.indrelid AND t.relkind IN ('r', 'p') JOIN pg_namespace n ON n.oid = t.relnamespace AND n.nspname = current_schema()
WHERE a.indisvalid AND b.indisvalid AND NOT a.indisprimary AND NOT a.indisunique AND a.indexprs IS NULL AND b.indexprs IS NULL
  AND COALESCE(pg_get_expr(a.indpred, a.indrelid), '') = COALESCE(pg_get_expr(b.indpred, b.indrelid), '')
  AND (b.indkey::int2[])[0:a.indnkeyatts - 1] = (a.indkey::int2[])[0:a.indnkeyatts - 1]
  AND (b.indclass::oid[])[0:a.indnkeyatts - 1] = (a.indclass::oid[])[0:a.indnkeyatts - 1]
  AND (b.indoption::int2[])[0:a.indnkeyatts - 1] = (a.indoption::int2[])[0:a.indnkeyatts - 1]
  AND (b.indnkeyatts > a.indnkeyatts OR (b.indnkeyatts = a.indnkeyatts AND (b.indisunique OR a.indexrelid > b.indexrelid)))
SQL);

        // spatie/laravel-permission owns its own team index; everything else is ours
        $dups = array_filter($dups, fn ($d) => ! in_array($d->tbl, ['roles', 'model_has_roles', 'model_has_permissions'], true));

        $this->assertSame([], array_values(array_map(fn ($d) => "{$d->tbl}: {$d->redundant} is covered by {$d->covered_by}", $dups)), 'redundant indexes cost every write for nothing');
    }

    public function test_every_table_has_a_primary_key_and_a_company_id(): void
    {
        $this->needsPostgres();
        $exempt = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens', 'sessions', 'companies', 'permissions', 'roles', 'users',
            'accounting_account_types', 'accounting_voucher_types', 'analyzer_machine_models', 'personal_access_tokens', 'whatsapp_webhook_events' /* provider-wide idempotency ledger, written before a company is known */, 'model_has_permissions', 'model_has_roles', 'role_has_permissions',
            'backups' /* instance-wide: one database backup covers every company */, 'system_state' /* instance-wide key/value (installed version) */];
        $rows = DB::select(<<<'SQL'
SELECT c.relname AS t, EXISTS (SELECT 1 FROM pg_index i WHERE i.indrelid = c.oid AND i.indisprimary) AS pk,
       EXISTS (SELECT 1 FROM pg_attribute a WHERE a.attrelid = c.oid AND a.attname = 'company_id' AND NOT a.attisdropped) AS co
FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = current_schema() WHERE c.relkind IN ('r', 'p') AND NOT c.relispartition
SQL);
        $missing = [];
        foreach ($rows as $r) {
            if (! $r->pk) {
                $missing[] = "{$r->t}: no primary key";
            }
            if (! $r->co && ! in_array($r->t, $exempt, true)) {
                $missing[] = "{$r->t}: no company_id";
            }
        }

        $this->assertSame([], $missing);
    }
}
