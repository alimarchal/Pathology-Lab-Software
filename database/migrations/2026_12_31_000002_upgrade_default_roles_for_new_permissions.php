<?php

use App\Support\Rbac\DefaultRoles;
use Illuminate\Database\Migrations\Migration;

// Existing companies get the permissions that were added after their roles were provisioned (ai.*, appointments.*, accounting.*,
// samples.transfer, samples.receive_transfer) and the stock roles that did not exist yet (Radiologist, Accountant, Patient).
// Only roles that still equal their stock set are touched, and only additively; a customised role is never overwritten
// (`php artisan lab:upgrade-roles --dry-run` lists which ones were left alone). WhatsApp needs no permission of its own: it uses reports.deliver / settings.*.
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
