<?php

namespace App\Support\Install;

use App\Services\Reports\BrandingResolver;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use App\Support\Database\Engine;
use App\Support\Qr\QrRenderer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The "is it really installed?" block: schema, constraints, indexes, partitions, seeded catalog, query speed, storage, PDF and QR engines. */
final class Verifier
{
    /**
     * @param  string|null  $companyId  include the seeded catalog counts of this company
     * @return list<array{key: string, label: string, status: 'pass'|'warn'|'fail', detail: string}>
     */
    public function run(?string $companyId = null): array
    {
        $out = [];
        $add = function (string $key, string $label, string $status, string $detail) use (&$out): void {
            $out[] = compact('key', 'label', 'status', 'detail');
        };
        $try = function (string $key, string $label, callable $fn) use ($add): void {
            try {
                $fn();
            } catch (Throwable $e) {
                $add($key, $label, 'fail', mb_substr($e->getMessage(), 0, 220));
            }
        };

        $try('tables', 'Database tables', function () use ($add) {
            $n = (int) DB::scalar('SELECT count(*) FROM information_schema.tables WHERE table_schema = '.(Engine::isMariaDb() ? 'database()' : "'public'")." AND table_type = 'BASE TABLE'");
            $files = count(glob(database_path('migrations/*.php')) ?: []);
            $ran = (int) DB::scalar('SELECT count(*) FROM migrations');
            $add('tables', 'Database tables', $n >= 100 && $ran >= $files ? 'pass' : 'fail', "{$n} tables, {$ran} of {$files} migrations applied");
        });

        if (! Engine::isMariaDb()) {
            $try('constraints', 'Constraints and indexes', function () use ($add) {
                $r = DB::selectOne("SELECT count(*) FILTER (WHERE contype = 'f') AS fk, count(*) FILTER (WHERE contype = 'c') AS chk, count(*) FILTER (WHERE contype IN ('p','u')) AS keys FROM pg_constraint c JOIN pg_namespace n ON n.oid = c.connamespace WHERE n.nspname = 'public'");
                $idx = (int) DB::scalar("SELECT count(*) FROM pg_indexes WHERE schemaname = 'public'");
                $invalid = (int) DB::scalar('SELECT count(*) FROM pg_index WHERE NOT indisvalid');
                $add('constraints', 'Constraints and indexes', $r->fk > 100 && $idx > 200 && $invalid === 0 ? 'pass' : 'fail', "{$r->fk} foreign keys, {$r->chk} checks, {$r->keys} primary/unique keys, {$idx} indexes".($invalid ? ", {$invalid} INVALID indexes" : ''));
                $gaps = (int) DB::scalar('SELECT count(*) FROM lab_fk_gaps()');
                $add('fk_indexes', 'Every foreign key has an index', $gaps === 0 ? 'pass' : 'warn', $gaps === 0 ? 'No gaps' : "{$gaps} foreign keys without a supporting index (slower deletes and joins)");
            });

            $try('partitions', 'Yearly partitions (audit log, stock movements)', function () use ($add) {
                $y = (int) now('UTC')->format('Y');
                $missing = [];
                foreach (['audit_logs', 'stock_movements'] as $t) {
                    foreach ([$y, $y + 1] as $year) {
                        if (! DB::scalar('SELECT to_regclass(?)', [$t.'_'.$year])) {
                            $missing[] = "{$t}_{$year}";
                        }
                    }
                }
                $add('partitions', 'Yearly partitions (audit log, stock movements)', $missing === [] ? 'pass' : 'warn', $missing === [] ? "Partitions exist for {$y} and ".($y + 1) : 'Missing '.implode(', ', $missing).' (run: php artisan lab:partitions:maintain)');
            });

            $try('audit_guard', 'Audit log is tamper-proof', function () use ($add) {
                $n = (int) DB::scalar("SELECT count(*) FROM pg_trigger WHERE NOT tgisinternal AND tgrelid = 'audit_logs'::regclass");
                $add('audit_guard', 'Audit log is tamper-proof', $n > 0 ? 'pass' : 'fail', $n > 0 ? "{$n} protection trigger(s) installed" : 'No protection trigger on audit_logs');
            });

            $try('extensions', 'PostgreSQL extensions', function () use ($add) {
                $have = array_column(DB::select('SELECT extname FROM pg_extension'), 'extname');
                $missing = array_diff((array) config('install.pg_extensions'), $have);
                $add('extensions', 'PostgreSQL extensions', $missing === [] ? 'pass' : 'fail', $missing === [] ? implode(', ', (array) config('install.pg_extensions')).' enabled' : 'Missing '.implode(', ', $missing));
            });

        }

        $try('permissions', 'Permission list', function () use ($add) {
            $n = (int) DB::scalar('SELECT count(*) FROM permissions');
            $add('permissions', 'Permission list', $n >= 100 ? 'pass' : 'fail', "{$n} permissions");
        });

        $try('query_speed', 'Sample query speed', function () use ($add) {
            $t = hrtime(true);
            DB::select('SELECT p.name FROM permissions p ORDER BY p.name LIMIT 50');
            DB::scalar('SELECT count(*) FROM users');
            $ms = (hrtime(true) - $t) / 1e6;
            $add('query_speed', 'Sample query speed', $ms < 500 ? 'pass' : 'warn', round($ms, 1).' ms for two sample queries'.($ms < 500 ? '' : ' (slow: check the database host and disk)'));
        });

        $try('health', 'Database health (lab:db:health)', function () use ($add) {
            if (! array_key_exists('lab:db:health', Artisan::all())) {
                $add('health', 'Database health (lab:db:health)', 'warn', 'Command not available');

                return;
            }
            Artisan::call('lab:db:health', ['--json' => true]);
            $rows = json_decode(trim(Artisan::output()), true) ?: [];
            $action = array_filter($rows, fn ($r) => ($r['status'] ?? '') === 'ACTION');
            $add('health', 'Database health (lab:db:health)', $action === [] ? 'pass' : 'warn', $action === [] ? count($rows).' checks passed' : implode('; ', array_map(fn ($r) => $r['check'], $action)));
        });

        if ($companyId !== null) {
            $try('catalog', 'Seeded test catalog', function () use ($add, $companyId) {
                $c = fn (string $t) => (int) DB::table($t)->where('company_id', $companyId)->count();
                $tests = $c('tests');
                $params = $c('test_parameters');
                $ranges = $c('reference_ranges');
                $depts = $c('departments');
                $add('catalog', 'Seeded test catalog', $tests >= 500 && $ranges >= 500 && $depts >= 5 ? 'pass' : 'fail', "{$tests} tests, {$params} parameters, {$ranges} reference ranges, {$depts} departments");
            });
            $try('accounts', 'Chart of accounts and open period', function () use ($add, $companyId) {
                $acc = (int) DB::table('accounting_chart_of_accounts')->where('company_id', $companyId)->count();
                $per = (int) DB::table('accounting_periods')->where('company_id', $companyId)->count();
                $add('accounts', 'Chart of accounts and open period', $acc > 10 && $per > 0 ? 'pass' : 'fail', "{$acc} accounts, {$per} accounting period(s)");
            });
            $try('roles', 'Default roles', function () use ($add, $companyId) {
                $n = (int) DB::table('roles')->where('company_id', $companyId)->count();
                $add('roles', 'Default roles', $n >= 5 ? 'pass' : 'fail', "{$n} roles for this company");
            });
        }

        // storage and engines
        $link = new StorageLinker;
        $add('storage_link', 'Public storage link (public/storage)', $link->isHealthy() ? 'pass' : 'warn', $link->isHealthy() ? 'Links to storage/app/public' : 'Not present: public files such as the logo will not show until it is created');
        $writable = is_writable(storage_path('app')) && is_writable(storage_path('framework')) && is_writable(storage_path('logs'));
        $add('storage_writable', 'Storage folders writable', $writable ? 'pass' : 'fail', $writable ? 'storage/app, storage/framework and storage/logs are writable' : 'A storage folder is not writable by the web server');

        $try('pdf', 'PDF engine (test report)', function () use ($add) {
            $t = hrtime(true);
            $lab = ['name' => 'Installation Check Laboratory', 'address' => '1 Sample Road', 'city' => 'Karachi', 'phone' => '000-0000000', 'email' => 'check@example.test', 'branch_name' => 'Main Branch'];
            $style = app(BrandingResolver::class)->resolve(null, $lab, []);
            $pdf = app(ReportRenderer::class)->render(SampleReports::make('cbc'), $style)['pdf'];
            $ms = round((hrtime(true) - $t) / 1e6);
            $add('pdf', 'PDF engine (test report)', str_starts_with($pdf, '%PDF') ? 'pass' : 'fail', str_starts_with($pdf, '%PDF') ? 'Rendered a sample blood-count report ('.round(strlen($pdf) / 1024).' KB, '.$ms.' ms)' : 'The engine did not produce a PDF');
        });

        $try('qr', 'QR code engine', function () use ($add) {
            $img = (new QrRenderer)->make('https://example.test/verify/installation-check');
            $add('qr', 'QR code engine', str_contains($img->svg, '<svg') ? 'pass' : 'fail', "Rendered a version {$img->version} QR code ({$img->symbolModules}x{$img->symbolModules} modules)");
        });

        return $out;
    }

    /** @param list<array{status: string}> $checks */
    public static function failed(array $checks): bool
    {
        return collect($checks)->contains('status', 'fail');
    }
}
