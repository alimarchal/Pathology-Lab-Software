<?php

namespace Tests\Feature\Tenancy;

use App\Exceptions\TenantViolationException;
use App\Models\Branch;
use App\Models\Party\Patient;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use ReflectionProperty;
use Tests\TestCase;

/**
 * CurrentTenant::failClosed() only triggers when the app is NOT running in console, so these tests flip the
 * application into "web mode" and exercise real HTTP requests through the web middleware stack.
 */
class FailClosedTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->createLab('Lab A');
        $this->b = $this->createLab('Lab B');
        $this->asSystem(function () {
            Patient::factory()->forBranch($this->a['branch'])->count(2)->create();
            Patient::factory()->forBranch($this->b['branch'])->count(3)->create();
        });

        Route::middleware('web')->get('/__probe/tenant', fn () => response()->json([
            'patients' => Patient::count(),
            'patient_ids' => Patient::pluck('id')->all(),
            'branches' => Branch::count(),
            'raw_find' => Patient::find(Patient::withoutGlobalScopes()->value('id')),
        ]));
    }

    private function runAsWeb(bool $web = true): void
    {
        $prop = new ReflectionProperty($this->app, 'isRunningInConsole');
        $prop->setValue($this->app, ! $web);
        $this->assertSame(! $web, $this->app->runningInConsole());
    }

    public function test_console_without_a_tenant_is_fail_closed_too(): void
    {
        $this->assertTrue($this->app->runningInConsole());
        $this->assertTrue(app(CurrentTenant::class)->failClosed());
        $this->assertSame(0, Patient::count());
        $this->assertSame(5, $this->asSystem(fn () => Patient::count()));
    }

    public function test_creating_or_updating_without_a_tenant_is_refused(): void
    {
        $patient = $this->asSystem(fn () => Patient::query()->first());

        $this->expectException(TenantViolationException::class);
        $patient->update(['name' => 'No tenant']);
    }

    public function test_unauthenticated_web_request_sees_no_tenant_rows(): void
    {
        $this->runAsWeb();

        $this->assertTrue(app(CurrentTenant::class)->failClosed());

        $this->getJson('/__probe/tenant')->assertOk()->assertExactJson([
            'patients' => 0, 'patient_ids' => [], 'branches' => 0, 'raw_find' => null,
        ]);
    }

    public function test_fail_closed_also_applies_to_updates_and_deletes_by_query(): void
    {
        $this->runAsWeb();

        $this->assertSame(0, Patient::query()->update(['name' => 'Hacked']));
        $this->assertSame(0, Patient::query()->delete());

        $this->runAsWeb(false);
        $this->assertSame(5, $this->asSystem(fn () => Patient::count()));
        $this->assertSame(0, $this->asSystem(fn () => Patient::where('name', 'Hacked')->count()));
    }

    public function test_authenticated_web_request_sees_only_its_own_company(): void
    {
        $this->runAsWeb();

        $this->actingAs($this->a['owner'])->getJson('/__probe/tenant')->assertOk()
            ->assertJsonPath('patients', 2)->assertJsonPath('branches', 1);

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($this->b['owner'])->getJson('/__probe/tenant')->assertOk()
            ->assertJsonPath('patients', 3);
    }

    public function test_logging_out_returns_to_fail_closed(): void
    {
        $this->runAsWeb();

        $this->actingAs($this->a['owner']);
        $this->assertSame(2, Patient::count());

        $this->app['auth']->guard()->logout();
        $this->assertSame(0, Patient::count());
    }

    public function test_explicit_run_as_and_without_tenancy_are_the_only_ways_through_in_web_mode(): void
    {
        $this->runAsWeb();
        $tenant = app(CurrentTenant::class);

        $this->assertSame(0, Patient::count());
        $this->assertSame(3, $tenant->runAs($this->b['company']->id, null, fn () => Patient::count()));
        $this->assertSame(5, $tenant->withoutTenancy(fn () => Patient::count()));
        $this->assertSame(0, Patient::count(), 'bypass must not leak after the callback');
    }
}
