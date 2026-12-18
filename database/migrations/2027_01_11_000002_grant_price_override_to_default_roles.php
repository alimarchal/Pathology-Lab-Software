<?php

use App\Support\Rbac\DefaultRoles;
use Illuminate\Database\Migrations\Migration;

// orders.price_override (price an unpriced test at the counter) is part of the stock Owner and Branch Manager roles. Existing companies get it
// additively; a customised role is never overwritten and the Receptionist does not get it (a lab opts in per role).
return new class extends Migration
{
    public function up(): void
    {
        DefaultRoles::upgradeExisting(null, createMissing: false);
    }

    public function down(): void
    {
        // permissions granted to roles are not taken back
    }
};
