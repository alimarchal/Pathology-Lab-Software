<?php

use App\Support\Rbac\DefaultRoles;
use Illuminate\Database\Migrations\Migration;

// backups.manage (Owner), patients.import / referrers.import (Owner, Branch Manager), accounting.opening_balances (Owner only by default: a one-time go-live act; grant it to the accountant in Settings > Roles) reach the UNTOUCHED
// stock roles of existing companies. A customised role is never overwritten (same rule as every earlier permission migration).
return new class extends Migration
{
    public function up(): void
    {
        DefaultRoles::upgradeExisting(null, createMissing: false);
    }

    public function down(): void
    {
        // granted permissions are never taken back by a rollback
    }
};
