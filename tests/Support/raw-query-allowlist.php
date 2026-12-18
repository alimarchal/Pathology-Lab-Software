<?php

/*
| Raw DB calls on a tenant table that legitimately do NOT filter by company_id.
|
| Key   = "<path from the project root>::<function name>" (the function that contains the call; "(class)" for a property default).
| Value = the reason, in words. A reviewer reads this list: an entry needs a real reason, "it works" is not one.
| tests/Feature/Security/RawQueryTenantGuardTest.php fails for a raw call that is neither filtered nor listed here, and for a listed entry
| that no longer matches anything (so the list cannot rot).
|
| Everything else uses ->forCompany() (App\Support\Tenancy\RawQueryScope) or names company_id explicitly.
*/

return [
    // ---- identity checks that must look across ALL companies (a login e-mail is globally unique)
    'app/Console/Commands/CompanyCreateCommand.php::handle' => 'owner e-mail must be unique across every company (global login identity), checked before the company exists',
    'app/Http/Controllers/Platform/PlatformController.php::store' => 'platform admin creating a company: the owner e-mail must be unique across every company',

    // ---- sign-in / session code that runs BEFORE a tenant can exist (explicit withoutTenancy, keyed by the account's own id)
    'app/Http/Controllers/Doctor/DoctorSessionController.php::store' => 'doctor-portal sign-in finds the user (and therefore the company) from the e-mail; no tenant exists yet',
    'app/Support/Tenancy/CurrentTenant.php::portalPatientId' => 'runs while the tenant itself is being resolved; filtered by the signed-in user id (globally unique)',
    'app/Services/PatientPortalService.php::claimSession' => 'portal sign-in slot, explicit withoutTenancy, updated by the account primary key',
    'app/Services/PatientPortalService.php::releaseSession' => 'portal sign-out / staff release, explicit withoutTenancy, by the account primary key',
    'app/Services/PatientPortalService.php::checkSession' => 'portal session check in middleware before the tenant is resolved, by the user id / account primary key',
    'app/Services/PatientPortalService.php::purgeExpiredTemporaryPasswords' => 'scheduled sweep across every company (clears expired temporary passwords), explicit withoutTenancy',
    'app/Services/Referrer/ReferrerPortalService.php::claimSession' => 'doctor-portal sign-in slot, explicit withoutTenancy, updated by the account primary key',
    'app/Services/Referrer/ReferrerPortalService.php::releaseSession' => 'doctor-portal sign-out / staff release, explicit withoutTenancy, by the account primary key',
    'app/Services/Referrer/ReferrerPortalService.php::checkSession' => 'doctor-portal session check in middleware before the tenant is resolved, by the user id / account primary key',

    // ---- installer, health checks, operations across the whole installation
    'app/Support/Install/InstallTasks.php::terms' => 'the installer records the accepted Terms once per installation (install_acceptances is not tenant data)',
    'app/Support/Install/Verifier.php::run' => 'installer self-check counts rows of the whole installation',
    'app/Services/Ops/BackupService.php::notifyOwners' => 'a backup covers the whole installation: its failure notice goes to the Owner of every company',

    // ---- load-test tooling (local / testing only)
    'app/Console/Commands/LoadSeedCommand.php::handle' => 'load-test seeder (artisan lab:load-seed) counts and fills tables of the whole database; never run in production',
    'app/Support/Perf/LoadSeeder.php::audit' => 'load-test seeder summary count over the whole audit table',
];
