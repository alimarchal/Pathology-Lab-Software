<?php

namespace Tests\Feature\MultiBranch;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\BuildsMultiBranchWorld;
use Tests\TestCase;

/**
 * Generic IDOR sweep over every tenant-facing GET route in `route:list`: swap each route parameter for an id that belongs to
 * another company (or, for a branch-limited user, to the other branch of the same company) and require 403/404. Also scans every
 * parameterless GET page for foreign ids in the response body.
 */
class RouteSweepTest extends TestCase
{
    use BuildsMultiBranchWorld, RefreshDatabase;

    /** Routes that are public/token based, devtools or contain no tenant data. */
    private const SKIP = ['_inertia', 'up', 'sanctum/', 'login', 'two-factor-challenge', 'portal', 'v/', 'verify/', 'ui-kit', 'storage/', 'files/', 'api/v1/ping', '_ignition', 'logout', 'password'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    /** @return list<LaravelRoute> */
    private function getRoutes(): array
    {
        return collect(Route::getRoutes()->getRoutes())->filter(function (LaravelRoute $r) {
            if (! in_array('GET', $r->methods(), true)) {
                return false;
            }
            foreach (self::SKIP as $s) {
                if (str_starts_with($r->uri(), $s)) {
                    return false;
                }
            }

            // Inertia shells that only echo the id they were given (the data call behind them is swept too)
            return ! in_array($r->uri(), ['reports/view/{labReport}', 'patients/{patient}/edit'], true) && str_starts_with($r->uri(), 'api/v1/') === false;
        })->values()->all();
    }

    /** param name => list of ids of kind (for one company, optionally one branch only) */
    private function idsOf(string $k, ?int $branch): array
    {
        $d = $branch === null ? array_merge_recursive(...array_map(fn ($i) => $this->flat($this->w[$k]['d'][$i]), [1, 2])) : $this->flat($this->w[$k]['d'][$branch]);
        $c = $this->w[$k]['c'];

        return [
            'order' => array_merge($d['order'], $d['report_order']), 'invoice' => $d['invoice'], 'sample' => $d['samples'], 'labReport' => $d['report'],
            'item' => array_merge($d['order_items'], $d['report_item']), 'result' => $d['result'], 'shift' => $d['shift'], 'coupon' => $d['coupon'],
            'po' => $d['po'], 'instrument' => $d['instrument'], 'run' => $d['qc_run'], 'material' => $d['qc_material'], 'attachment' => $d['attachment'],
            // barcodes carry the branch code, and two companies may both own a branch "MAIN": the same string in OUR company is not foreign
            'barcode' => array_values(array_diff($d['barcodes'], $this->ownBarcodes($k))),
            'patient' => $c['patient'], 'test' => $c['test'], 'package' => $c['package'], 'list' => $c['list'], 'user' => $c['user'], 'role' => $c['role'],
            'branch' => $c['branch'], 'brandingProfile' => $c['brandingProfile'],
        ];
    }

    private function ownBarcodes(string $k): array
    {
        $own = $k === 'A' ? 'B' : 'A';

        return array_merge($this->w[$own]['d'][1]['barcodes'], $this->w[$own]['d'][2]['barcodes']);
    }

    private function flat(array $d): array
    {
        return array_map(fn ($v) => (array) $v, $d);
    }

    private function url(LaravelRoute $route, string $param, string $value): string
    {
        $uri = $route->uri();
        foreach ($route->parameterNames() as $p) {
            $uri = str_replace('{'.$p.'}', $p === $param ? $value : ($p === 'barcode' ? 'ZZZ-000000' : Str::uuid7()->toString()), $uri);
            $uri = str_replace('{'.$p.'?}', $p === $param ? $value : '', $uri);
        }

        return '/'.$uri;
    }

    private function sweep(User $actor, array $foreign): array
    {
        $bad = [];
        $tried = 0;
        foreach ($this->getRoutes() as $route) {
            foreach ($route->parameterNames() as $param) {
                foreach ($foreign[$param] ?? [] as $id) {
                    $tried++;
                    $status = $this->as($actor)->get($this->url($route, $param, $id))->getStatusCode();
                    if (! in_array($status, [403, 404], true)) {
                        $bad[] = "{$status} GET /{$route->uri()} [{$param}={$id}]";
                    }
                }
            }
        }

        return [$bad, $tried];
    }

    private function mergeForeign(array ...$sets): array
    {
        $out = [];
        foreach ($sets as $s) {
            foreach ($s as $p => $ids) {
                $out[$p] = array_merge($out[$p] ?? [], $ids);
            }
        }

        return $out;
    }

    public function test_company_a_owner_gets_403_or_404_for_every_company_b_id_on_every_get_route(): void
    {
        $foreign = $this->idsOf('B', null);
        [$bad, $tried] = $this->sweep($this->w['A']['owner'], $foreign);

        $this->assertGreaterThan(80, $tried, 'sweep must be non-trivial');
        $this->assertSame([], $bad, "IDOR across companies ({$tried} requests):\n".implode("\n", $bad));
    }

    public function test_company_b_owner_gets_403_or_404_for_every_company_a_id(): void
    {
        [$bad, $tried] = $this->sweep($this->w['B']['owner'], $this->idsOf('A', null));

        $this->assertGreaterThan(80, $tried);
        $this->assertSame([], $bad, implode("\n", $bad));
    }

    public function test_branch_limited_admin_gets_403_or_404_for_other_branch_branch_level_ids_and_all_foreign_company_ids(): void
    {
        foreach ([1, 2] as $i) {
            $other = $i === 1 ? 2 : 1;
            // company-level kinds (patient, test, package, price list, users, roles, branding) are legitimately shared inside a company
            $otherBranch = array_diff_key($this->idsOf('A', $other), array_flip(['patient', 'test', 'package', 'list', 'user', 'role', 'brandingProfile', 'branch', 'material']));
            [$bad, $tried] = $this->sweep($this->w['A']['lim'][$i], $this->mergeForeign($otherBranch, $this->idsOf('B', null)));

            $this->assertGreaterThan(80, $tried);
            $this->assertSame([], $bad, "branch {$i}: ".implode("\n", $bad));
        }
    }

    public function test_sweep_is_not_vacuous_own_ids_open_on_a_good_share_of_routes(): void
    {
        $own = $this->idsOf('A', 1);
        $ok = [];
        foreach ($this->getRoutes() as $route) {
            foreach ($route->parameterNames() as $param) {
                foreach (array_slice($own[$param] ?? [], 0, 1) as $id) {
                    $status = $this->as($this->w['A']['lim'][1])->get($this->url($route, $param, $id))->getStatusCode();
                    $ok[$route->uri()] = $status;
                }
            }
        }

        $open = array_keys(array_filter($ok, fn ($s) => $s === 200));
        $this->assertGreaterThanOrEqual(25, count($open), "own-id positive control: only these routes answered 200:\n".implode("\n", $open)."\nall: ".json_encode($ok));
    }

    public function test_no_parameterless_get_page_leaks_foreign_ids_in_its_body(): void
    {
        $foreignIdsFor = fn (string $k, int $b) => array_keys($this->foreignIds($k, $b));
        $leaks = [];
        $pages = 0;

        $actors = [
            ['lim1', $this->w['A']['lim'][1], $foreignIdsFor('A', 1)],
            ['lim2', $this->w['A']['lim'][2], $foreignIdsFor('A', 2)],
            ['rec1', $this->w['A']['rec'][1], $foreignIdsFor('A', 1)],
            ['B.lim1', $this->w['B']['lim'][1], $foreignIdsFor('B', 1)],
        ];

        foreach ($actors as [$name, $actor, $foreign]) {
            foreach ($this->getRoutes() as $route) {
                if ($route->parameterNames() !== []) {
                    continue;
                }
                foreach (['', '?per_page=100'] as $qs) {
                    $r = $this->as($actor)->get('/'.$route->uri().$qs);
                    $pages++;
                    $body = $r->getContent();
                    foreach ($foreign as $id) {
                        if (str_contains((string) $body, $id)) {
                            $leaks[] = "{$name} GET /{$route->uri()}{$qs} leaks {$id} (".($this->foreignIds('A', 1)[$id] ?? $this->foreignIds('A', 2)[$id] ?? $this->foreignIds('B', 1)[$id] ?? '?').')';
                        }
                    }
                }
            }
        }

        $this->assertGreaterThan(100, $pages);
        $this->assertSame([], array_values(array_unique($leaks)), implode("\n", array_unique($leaks)));
    }
}
