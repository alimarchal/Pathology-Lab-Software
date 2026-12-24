<?php

namespace Tests\Feature\Seeding;

use App\Support\Rbac\PermissionCatalog;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoStaffSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Demo data never reaches a real installation. */
class DemoSeedGuardTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('demoSeeders')]
    public function test_demo_seeders_refuse_production(string $seeder): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->expectException(RuntimeException::class);
        (new $seeder)->run();
    }

    /** @return array<string, array{class-string}> */
    public static function demoSeeders(): array
    {
        return ['staff' => [DemoStaffSeeder::class], 'activity' => [DemoActivitySeeder::class]];
    }

    public function test_a_production_seed_creates_permissions_only(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        (new DatabaseSeeder)->setContainer($this->app)->run();

        $this->assertSame(count(PermissionCatalog::all()), DB::table('permissions')->count());
        $this->assertSame(0, DB::table('companies')->count());
        $this->assertSame(0, DB::table('users')->count());
    }
}
