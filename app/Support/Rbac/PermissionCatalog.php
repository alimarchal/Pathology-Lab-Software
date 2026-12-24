<?php

namespace App\Support\Rbac;

/** Single source of truth for permission names (module.action) and the default role -> permission map. */
final class PermissionCatalog
{
    public const GUARD = 'web';

    /** @var array<string, list<string>> */
    public const MODULES = [
        'dashboard' => ['view'],
        'analytics' => ['view', 'financial'],
        'patients' => ['view', 'create', 'update', 'delete', 'merge', 'export', 'import'],
        'referrers' => ['view', 'create', 'update', 'delete', 'portal_manage', 'import'],
        // the referring doctor's own portal login (account_type = referrer); feedback = patient ratings dashboard and settings
        'referrer_portal' => ['view'],
        'feedback' => ['view', 'manage'],
        'collection_centres' => ['view', 'create', 'update', 'delete'],
        'corporate_clients' => ['view', 'create', 'update', 'delete'],
        'orders' => ['view', 'create', 'update', 'cancel', 'print', 'price_override'],
        'home_collections' => ['view', 'create', 'assign', 'complete'],
        'appointments' => ['view', 'create', 'manage', 'override'],
        'samples' => ['view', 'collect', 'receive', 'reject', 'print_label', 'transfer', 'receive_transfer', 'edit_barcode'],
        'results' => ['view', 'enter', 'verify', 'approve', 'amend', 'notify_critical'],
        // imaging departments (radiology, ultrasound, X-ray, ECG ...: departments flagged is_imaging or coded RAD*) use these instead of results.enter/verify/approve/amend
        'imaging' => ['enter', 'verify', 'approve', 'amend'],
        'reports' => ['view', 'print', 'deliver', 'sign', 'release_unpaid'],
        'invoices' => ['view', 'create', 'update', 'void', 'print'],
        'payments' => ['view', 'create', 'refund'],
        'discounts' => ['apply', 'approve'],
        'coupons' => ['view', 'manage', 'redeem'],
        'waivers' => ['request', 'approve'],
        'branding' => ['view', 'manage'],
        'workflow' => ['manage'],
        'signatures' => ['manage'],
        'narrative_templates' => ['view', 'manage'],
        'analyzer' => ['view', 'review'],
        'portal' => ['manage_accounts', 'view_own'],
        'shifts' => ['open', 'close', 'view_all'],
        'commissions' => ['view', 'manage', 'pay'],
        'tests' => ['view', 'create', 'update', 'delete'],
        'packages' => ['view', 'create', 'update', 'delete'],
        'masters' => ['view', 'manage'],
        'price_lists' => ['view', 'manage'],
        // bulk import / export of the lab's own sourced reference ranges (Owner and Branch Manager by default); clinical_signoff = the Settings page where a pathologist signs off ranges and templates (Owner and Pathologist)
        'catalog' => ['ranges_import', 'clinical_signoff'],
        'items' => ['view', 'create', 'update', 'delete'],
        'suppliers' => ['view', 'create', 'update', 'delete'],
        'purchase_orders' => ['view', 'create', 'approve', 'receive'],
        'stock' => ['view', 'issue', 'adjust'],
        'instruments' => ['view', 'manage', 'maintain'],
        'qc' => ['view', 'run', 'approve'],
        'users' => ['view', 'create', 'update', 'delete', 'assign_roles'],
        'roles' => ['view', 'manage'],
        'branches' => ['view', 'manage', 'view_all'],
        'settings' => ['view', 'update'],
        'audit' => ['view'],
        'ai' => ['view', 'request', 'review', 'configure'],
        'accounting' => ['view', 'reports', 'journal_create', 'journal_post', 'journal_reverse', 'chart_manage', 'periods_manage', 'banks_manage', 'payments_create', 'payments_void', 'ledger_verify', 'opening_balances'],
        // "Money in / Money out" (simple mode, no debits and credits): who may record what, who approves, who may undo
        'finance' => ['view', 'expense_create', 'income_create', 'supplier_pay', 'client_receive', 'cash_transfer', 'expense_approve', 'reverse'],
        // optional Insurance & claims module (switched on per company in Settings > Insurance)
        'insurance' => ['view', 'manage', 'verify', 'preauth', 'reports'],
        'claims' => ['create', 'submit', 'post_remittance', 'write_off'],
        // instance backups (Settings > Backups): Owner only; imports from an old system use patients.import / referrers.import / accounting.opening_balances
        'backups' => ['manage'],
    ];

    /**
     * Permissions that were part of a default role earlier and were taken out of it: role name => permissions.
     * DefaultRoles::provision removes them only from roles that still equal the previous stock set.
     *
     * @var array<string, list<string>>
     */
    public const RETIRED = [
        'Branch Manager' => ['branches.view_all'],
        // a radiologist signs imaging only: the global result permissions (which also opened haematology and chemistry) were replaced by imaging.*
        'Radiologist' => ['results.enter', 'results.verify', 'results.approve', 'results.amend'],
    ];

    /** Permission groups added after the first release, per feature. Existing companies get them through DefaultRoles::upgradeExisting (never by overwriting a customised role). */
    public const INTRODUCED_SAMPLE_TRANSFER = ['samples.transfer', 'samples.receive_transfer'];

    /** Change the number of an existing tube (Owner and Branch Manager by default). Settings > Sample numbering itself needs settings.update. */
    public const INTRODUCED_SAMPLE_NUMBERING = ['samples.edit_barcode'];

    /** Enter a price at order time for a test that has none (Owner / Branch Manager by default; the Receptionist can be granted it per lab). */
    public const INTRODUCED_PRICING = ['orders.price_override'];

    /** Import the lab's own sourced reference ranges from CSV (Settings > Catalog > Import reference ranges). */
    public const INTRODUCED_RANGES = ['catalog.ranges_import'];

    /** Settings > Clinical sign-off (Owner and Pathologist; signing itself also needs results.approve). */
    public const INTRODUCED_SIGNOFF = ['catalog.clinical_signoff'];

    /** Referring-doctor portal (issue / reset / disable logins; the doctor's own view) and the patient feedback dashboard. */
    public const INTRODUCED_DOCTOR_PORTAL = ['referrers.portal_manage', 'referrer_portal.view', 'feedback.view', 'feedback.manage'];

    public const INTRODUCED_AI = ['ai.view', 'ai.request', 'ai.review', 'ai.configure'];

    public const INTRODUCED_APPOINTMENTS = ['appointments.view', 'appointments.create', 'appointments.manage', 'appointments.override'];

    public const INTRODUCED_ACCOUNTING = ['accounting.view', 'accounting.reports', 'accounting.journal_create', 'accounting.journal_post', 'accounting.journal_reverse', 'accounting.chart_manage', 'accounting.periods_manage', 'accounting.banks_manage', 'accounting.payments_create', 'accounting.payments_void', 'accounting.ledger_verify'];

    public const INTRODUCED_INSURANCE = ['insurance.view', 'insurance.manage', 'insurance.verify', 'insurance.preauth', 'insurance.reports', 'claims.create', 'claims.submit', 'claims.post_remittance', 'claims.write_off'];

    /** Backups (Owner only) and the data-migration imports. Branch Manager gets the two plain imports, never backups or opening balances. */
    public const INTRODUCED_OPS = ['backups.manage', 'patients.import', 'referrers.import', 'accounting.opening_balances'];

    public const INTRODUCED_FINANCE = ['finance.view', 'finance.expense_create', 'finance.income_create', 'finance.supplier_pay', 'finance.client_receive', 'finance.cash_transfer', 'finance.expense_approve', 'finance.reverse'];

    /**
     * Everything introduced after the first release; ignored when judging whether a role is still "untouched" (a company that has not been
     * upgraded yet lacks these, so their absence is not a customisation).
     *
     * @var list<string>
     */
    public const INTRODUCED_IMAGING = ['imaging.enter', 'imaging.verify', 'imaging.approve', 'imaging.amend'];

    public const INTRODUCED = [...self::INTRODUCED_DOCTOR_PORTAL, ...self::INTRODUCED_RANGES, ...self::INTRODUCED_SIGNOFF, ...self::INTRODUCED_PRICING, ...self::INTRODUCED_IMAGING, ...self::INTRODUCED_SAMPLE_TRANSFER, ...self::INTRODUCED_SAMPLE_NUMBERING, ...self::INTRODUCED_AI, ...self::INTRODUCED_APPOINTMENTS, ...self::INTRODUCED_ACCOUNTING, ...self::INTRODUCED_FINANCE, ...self::INTRODUCED_INSURANCE, ...self::INTRODUCED_OPS];

    /** Stock roles that did not exist in the first release: DefaultRoles::upgradeExisting creates them for companies that lack them. @var list<string> */
    public const ADDED_ROLES = ['Radiologist', 'Accountant', 'Patient', 'Referring Doctor', 'Verifier'];

    /** @return list<string> */
    public static function all(): array
    {
        $names = [];

        foreach (self::MODULES as $module => $actions) {
            foreach ($actions as $action) {
                $names[] = "{$module}.{$action}";
            }
        }

        return $names;
    }

    /**
     * Permissions of the accounting module (section 22).
     *
     * @param  list<string>  $except  actions to leave out
     * @return list<string>
     */
    public static function accounting(array $except = []): array
    {
        return array_map(fn (string $a) => "accounting.{$a}", array_values(array_diff(self::MODULES['accounting'], $except)));
    }

    /** @return list<string> permissions of the simple Money in / Money out module */
    public static function finance(): array
    {
        return array_map(fn (string $a) => "finance.{$a}", self::MODULES['finance']);
    }

    /** @return array<string, list<string>> role name => permission names */
    public static function defaultRoles(): array
    {
        $all = self::all();
        $view = fn (string ...$m) => array_map(fn ($x) => "{$x}.view", $m);

        return [
            'Owner' => $all,
            // AI costs money and sends data out: the owner gives it to whoever should have it, nobody gets it with a manager role
            // managers read the books of their branch (accounting.view / .reports); keeping the books is the Accountant's job
            'Branch Manager' => array_values(array_diff($all, ['catalog.clinical_signoff', 'roles.manage', 'branches.manage', 'branches.view_all', ...self::INTRODUCED_AI, 'referrer_portal.view', 'backups.manage', ...self::accounting(except: ['view', 'reports'])])),
            'Receptionist' => [
                'dashboard.view', 'patients.view', 'patients.create', 'patients.update',
                ...$view('referrers', 'collection_centres', 'corporate_clients', 'tests', 'packages', 'price_lists', 'samples', 'payments'),
                'orders.view', 'orders.create', 'orders.update', 'orders.cancel', 'orders.print',
                'home_collections.view', 'home_collections.create', 'appointments.view', 'appointments.create',
                'reports.view', 'reports.print', 'reports.deliver',
                'invoices.view', 'invoices.create', 'invoices.print', 'payments.create',
                'discounts.apply', 'coupons.view', 'coupons.redeem', 'waivers.request', 'portal.manage_accounts', 'shifts.open', 'shifts.close',
                // insurance front desk: see coverage, verify it, ask for pre-authorisation, attach insurance to an order (claims are the Accountant's)
                'insurance.view', 'insurance.verify', 'insurance.preauth',
            ],
            'Phlebotomist' => [
                'dashboard.view', 'patients.view', 'orders.view', 'tests.view',
                'samples.view', 'samples.collect', 'samples.print_label',
                'home_collections.view', 'home_collections.complete', 'appointments.view',
                'samples.transfer',
            ],
            'Technician' => [
                'dashboard.view', 'orders.view', 'tests.view', 'samples.view', 'samples.receive', 'samples.reject',
                'results.view', 'results.enter', 'analyzer.view', 'analyzer.review', 'instruments.view', 'instruments.maintain',
                'qc.view', 'qc.run', 'items.view', 'stock.view', 'stock.issue',
                'samples.transfer', 'samples.receive_transfer', 'imaging.enter',
            ],
            // Senior technologist: second pair of eyes on the bench. Verifies what others entered (own entries stay blocked by the workflow) but never signs off.
            'Verifier' => [
                'dashboard.view', 'orders.view', 'tests.view', 'samples.view', 'results.view', 'results.enter', 'results.verify', 'reports.view', 'qc.view',
            ],
            'Pathologist' => [
                'dashboard.view', 'patients.view', 'orders.view', 'tests.view', 'samples.view',
                'results.view', 'results.verify', 'results.approve', 'results.amend', 'results.notify_critical',
                'reports.view', 'reports.print', 'reports.deliver', 'reports.sign', 'qc.view', 'qc.approve',
                'waivers.approve', 'signatures.manage', 'narrative_templates.view', 'narrative_templates.manage', 'analyzer.view', 'analyzer.review',
                'ai.view', 'ai.request', 'ai.review', 'catalog.clinical_signoff',
            ],
            // Imaging reporter: signs ultrasound / X-ray / ECG / echo narrative reports (department "Radiology & Imaging").
            'Radiologist' => [
                'dashboard.view', 'patients.view', 'orders.view', 'tests.view', 'samples.view',
                'results.view', 'imaging.enter', 'imaging.verify', 'imaging.approve', 'imaging.amend', 'results.notify_critical',
                'reports.view', 'reports.print', 'reports.deliver', 'reports.sign', 'signatures.manage',
                'narrative_templates.view', 'narrative_templates.manage',
                'ai.view', 'ai.request', 'ai.review',
            ],
            // Patient-portal login: sees only its own patient's records (PortalPatientScope enforces it in the data layer).
            'Patient' => ['portal.view_own'],
            // Referring-doctor portal login: sees only the orders that name this doctor (ReferrerScope enforces it in the data layer).
            'Referring Doctor' => ['referrer_portal.view'],
            'Accountant' => [
                'dashboard.view', 'analytics.view', 'analytics.financial', 'patients.view', 'orders.view',
                'invoices.view', 'invoices.print', 'payments.view', 'payments.refund',
                'discounts.approve', 'coupons.view', 'coupons.manage', 'waivers.approve', 'shifts.view_all', 'commissions.view', 'commissions.manage', 'commissions.pay',
                'suppliers.view', 'purchase_orders.view', 'referrers.view', 'corporate_clients.view',
                ...self::accounting(['opening_balances']), ...self::finance(),
                // claims desk: build, submit, post what the insurer paid (writing money off stays with the Owner / Manager)
                'insurance.view', 'insurance.reports', 'claims.create', 'claims.submit', 'claims.post_remittance',
            ],
            'Store Keeper' => [
                'dashboard.view', 'items.view', 'items.create', 'items.update', 'items.delete',
                'suppliers.view', 'suppliers.create', 'suppliers.update', 'suppliers.delete',
                'purchase_orders.view', 'purchase_orders.create', 'purchase_orders.receive',
                'stock.view', 'stock.issue', 'stock.adjust', 'instruments.view',
            ],
        ];
    }
}
