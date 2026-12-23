<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Production seeds only the global permission list; demo data is for local/testing. */
    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);

        if (app()->environment(['local', 'testing'])) {
            $this->call(DemoSeeder::class);
            $this->call(DemoStaffSeeder::class);
            $this->call(AdminDemoSeeder::class);
            $this->call(AnalyzerProfileSeeder::class);
            $this->call(DemoActivitySeeder::class);
        }
    }
}
