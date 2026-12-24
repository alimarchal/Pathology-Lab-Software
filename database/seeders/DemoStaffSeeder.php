<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Result\UserSignature;
use App\Models\User;
use App\Services\Access\BranchService;
use App\Services\Reports\DigitalSignature;
use App\Support\Rbac\DefaultRoles;
use App\Support\Tenancy\CurrentTenant;
use Database\Seeders\Demo\DemoClock;
use Database\Seeders\Demo\DemoData;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

/**
 * Local/testing demo: three branches of "Demo Lab" and one sign-in per role (LOGINS), all with DemoSeeder::OWNER_PASSWORD. Idempotent: an account or
 * branch that exists is left exactly as it is. The patient and the referring doctor get their portal logins in DemoActivitySeeder.
 */
class DemoStaffSeeder extends Seeder
{
    /** branch code => [name, numbering prefix, phone, address] */
    public const BRANCHES = [
        'JHR' => ['Johar Town Branch', 'JHR', '042-0000020', '12 Demo Road, Johar Town'],
        'DHA' => ['DHA Collection Centre', 'DHA', '042-0000030', '5 Demo Avenue, DHA'],
    ];

    /** e-mail name => [display name, role, branch codes (the first is the default one)] */
    public const LOGINS = [
        'manager' => ['Demo Manager', 'Branch Manager', ['MAIN', 'JHR', 'DHA']],
        'reception' => ['Demo Receptionist', 'Receptionist', ['MAIN', 'DHA']],
        'reception2' => ['Demo Receptionist (Johar Town)', 'Receptionist', ['JHR']],
        'phlebotomist' => ['Demo Phlebotomist', 'Phlebotomist', ['MAIN', 'JHR', 'DHA']],
        'technician' => ['Demo Technician', 'Technician', ['MAIN']],
        'technician2' => ['Demo Technician (Johar Town)', 'Technician', ['JHR']],
        'verifier' => ['Demo Verifier', 'Verifier', ['MAIN', 'JHR', 'DHA']],
        'pathologist' => ['Dr. Demo Pathologist', 'Pathologist', ['MAIN', 'JHR', 'DHA']],
        'radiologist' => ['Dr. Demo Radiologist', 'Radiologist', ['MAIN', 'JHR', 'DHA']],
        'accountant' => ['Demo Accountant', 'Accountant', ['MAIN', 'JHR', 'DHA']],
        'store' => ['Demo Store Keeper', 'Store Keeper', ['MAIN']],
    ];

    /** The demo lab "opened" this many days ago; its history starts a little later. */
    public const OPENED_DAYS_AGO = 95;

    public static function email(string $name): string
    {
        return $name.'@demo-lab.test';
    }

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DemoStaffSeeder runs only in the local or testing environment.');
        }

        $company = app(CurrentTenant::class)->withoutTenancy(fn () => Company::query()->where('slug', 'demo-lab')->first());
        if ($company === null) {
            return;
        }

        $opened = now()->subDays(self::OPENED_DAYS_AGO);
        DemoClock::run(function () use ($company, $opened) {
            DemoClock::at($opened);
            DB::transaction(fn () => app(CurrentTenant::class)->runAs((string) $company->id, null, function () use ($company) {
                DefaultRoles::provision((string) $company->id); // a demo company made before the Verifier role existed
                $branches = $this->branches($company);
                $this->logins($company, $branches);
                $this->signatures();
            }));
        });
    }

    /** @return array<string, string> code => id */
    private function branches(Company $company): array
    {
        $main = Branch::query()->where('is_main', true)->firstOrFail();
        if ($main->address === null) {
            $main->fill(['city' => 'Lahore', 'phone' => '042-0000010', 'address' => '1 Demo Street, Gulberg'])->save();
        }

        $ids = ['MAIN' => (string) $main->id];
        foreach (self::BRANCHES as $code => [$name, $prefix, $phone, $address]) {
            $branch = Branch::query()->where('code', $code)->first()
                ?? app(BranchService::class)->create(['code' => $code, 'name' => $name, 'numbering_prefix' => $prefix, 'phone' => $phone, 'address' => $address, 'city' => 'Lahore']);
            $ids[$code] = (string) $branch->id;
        }
        DemoSeeder::provisionBooks((string) $company->id); // each branch gets its own cash account

        User::query()->where('company_id', $company->id)->where('email', DemoSeeder::OWNER_EMAIL)->first()?->grantBranches(array_values($ids));

        return $ids;
    }

    /** @param  array<string, string>  $branches */
    private function logins(Company $company, array $branches): void
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($company->id);
        $password = Hash::make(DemoSeeder::OWNER_PASSWORD);

        try {
            foreach (self::LOGINS as $handle => [$name, $role, $codes]) {
                if (User::withTrashed()->where('email', self::email($handle))->exists()) {
                    continue;
                }
                $user = new User(['name' => $name, 'email' => self::email($handle), 'password' => $password]);
                $user->forceFill(['company_id' => $company->id, 'default_branch_id' => $branches[$codes[0]], 'is_active' => true, 'email_verified_at' => now()])->save();
                $user->grantBranches(array_map(fn (string $c) => $branches[$c], $codes));
                $user->assignRole($role);
            }
        } finally {
            $registrar->setPermissionsTeamId($previous);
        }
    }

    /** Signer profiles. The pathologist drew a signature and ticked the consent himself; the radiologist and the verifier print name and designation only. */
    private function signatures(): void
    {
        $profiles = [
            'pathologist' => ['Dr. Demo Pathologist', 'MBBS, FCPS (demo)', 'Consultant Pathologist', true],
            'radiologist' => ['Dr. Demo Radiologist', 'MBBS, FCPS (demo)', 'Consultant Radiologist', false],
            'verifier' => ['Demo Verifier', 'BSc MLT (demo)', 'Senior Lab Technologist', false],
        ];

        foreach ($profiles as $handle => [$name, $qualification, $designation, $signs]) {
            $user = User::query()->where('email', self::email($handle))->first();
            if ($user === null || UserSignature::query()->where('user_id', $user->id)->exists()) {
                continue;
            }
            $profile = new UserSignature(['user_id' => $user->id, 'display_name' => $name, 'qualification' => $qualification, 'designation' => $designation, 'registration_no' => 'DEMO-0000']);
            $profile->save();
            if ($signs) {
                $stamps = app(DigitalSignature::class);
                $stamps->replaceImage($profile->refresh(), $user, (new DemoData)->scribble(), 'drawn');
                $stamps->setAutoSign($profile, $user, enabled: true, consent: true);
            }
        }
    }
}
