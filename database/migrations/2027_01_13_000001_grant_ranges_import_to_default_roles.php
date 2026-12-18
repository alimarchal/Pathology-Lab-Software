<?php

use App\Support\Rbac\DefaultRoles;
use Illuminate\Database\Migrations\Migration;

// catalog.ranges_import (bulk import of the lab's own sourced reference ranges) belongs to the stock Owner and Branch Manager roles.
// Existing companies get it additively; a customised role is never overwritten.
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
