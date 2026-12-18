<?php

use App\Support\Rbac\DefaultRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Result permissions become department scoped: imaging departments (flag departments.is_imaging, or a code starting with RAD) are entered / verified /
// approved / amended with imaging.* instead of results.*, so a Radiologist can no longer approve haematology or chemistry. Existing companies:
// RAD* departments get the flag, untouched stock roles get the new permissions (Radiologist loses the global results.* ones); customised roles stay as they are.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE departments ADD COLUMN is_imaging boolean NOT NULL DEFAULT false;
UPDATE departments SET is_imaging = true WHERE upper(code) LIKE 'RAD%';
SQL);

        DefaultRoles::upgradeExisting(null, createMissing: false);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE departments DROP COLUMN is_imaging');
    }
};
