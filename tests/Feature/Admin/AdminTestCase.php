<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsLabFixtures;
use Tests\Support\CountsQueries;
use Tests\TestCase;

abstract class AdminTestCase extends TestCase
{
    use BuildsLabFixtures, CountsQueries, RefreshDatabase;

    /** @var array<string, mixed> */
    protected array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab('Admin Lab');
    }

    protected function owner(): User
    {
        return $this->lab['owner'];
    }

    protected function api(string $path = ''): string
    {
        return '/admin/api/'.ltrim($path, '/');
    }
}
