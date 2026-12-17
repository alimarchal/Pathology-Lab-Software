<?php

namespace Tests\Fixtures;

use App\Jobs\Concerns\TenantAware;
use App\Models\Party\Patient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class CountPatientsJob implements ShouldQueue
{
    use Dispatchable, TenantAware;

    public static ?int $seen = null;

    public function handle(): void
    {
        self::$seen = Patient::count();
    }
}
