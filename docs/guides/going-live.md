# Guide: going live with a new lab

Order of work for a real installation (not the demo). Server setup first: [../deploy.md](../deploy.md). Every step below says who does it and how to check it.

## Before the first patient: sign-off checklist

- [ ] A pathologist has reviewed the catalog, the reference ranges and the report templates (see [../reference-ranges.md](../reference-ranges.md)). The software ships only a subset of ranges, all marked `needs_review`; it never claims a range is verified until a person declares it.
- [ ] Every test the lab sells has a price (Missing prices screen is empty or the remaining ones are deliberately not sold).
- [ ] Imaging templates (ultrasound, X-ray, ECG, echo, histopathology, cytology) were read by the reporting radiologist / pathologist. They ship as `needs_review`.
- [ ] Backups run and a restore was tested ([../deploy.md](../deploy.md) section 4).
- [ ] Demo seeding was NOT run (`DemoSeeder` refuses to run outside `local` / `testing`).

## 1. Install and create the first company

```bash
cp .env.example .env     # fill APP_URL, DB_*, MAIL_*; production checklist is at the top of the file
composer install --no-dev --optimize-autoloader && npm ci && npm run build
php artisan key:generate
php artisan migrate --force
php artisan db:seed --force          # in production this seeds only the global permission list
php artisan analyzer:seed-library    # the 447-model machine reference list (optional now, needed before "Add machine")
```

There is no sign-up screen. The quickest way to create the platform super admin is `php artisan lab:superadmin` (prompts for e-mail and password of at least 12 characters, idempotent, never prints the password), or set `SEED_SUPERADMIN_EMAIL` / `SEED_SUPERADMIN_PASSWORD` in `.env` and run `php artisan db:seed --force` (production never falls back to a default password; remove the password from `.env` afterwards). The manual route: a platform administrator (a user with no company) and the first company are created once from the command line. Run this in `php artisan tinker`, with your own values:

```php
use App\Actions\CreateCompanyWithDefaults;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;

app(CurrentTenant::class)->withoutTenancy(function () {
    $admin = new User(['name' => 'Platform Admin', 'email' => 'admin@your-domain.example', 'password' => '<long random password>']);
    $admin->forceFill(['company_id' => null, 'is_active' => true, 'email_verified_at' => now()])->save();
});

$made = app(CreateCompanyWithDefaults::class)->handle(
    ['name' => 'Example Diagnostics', 'slug' => 'example-diagnostics', 'currency' => 'PKR'],
    ['owner_name' => 'Lab Owner', 'owner_email' => 'owner@your-domain.example', 'owner_password' => '<temporary password>'],
);
echo $made['company']->id;    // note this id: lab:seed-catalog takes the company id (or "all")
```

Company fields you can pass: `name`, `legal_name`, `slug`, `ntn`, `phone`, `email`, `address`, `city`, `country`, `currency`, `timezone`, `locale`, `unit_system`.

`CreateCompanyWithDefaults` does everything in one transaction: the company, its main branch (code `MAIN`), the owner account with branch access, the eleven default roles, a default branding profile, and the accounting books (chart of accounts in PKR, role-to-account mapping, a cash drawer per branch and the current period). Nothing is left half-created if a step fails. The commands above were run against a scratch PostgreSQL 19 database while preparing these docs (platform admin and company created, 61 accounts provisioned).

Sign in as the platform admin to see the Platform console (`/platform`): companies on this installation with their plan, user and branch counts, and an audited "Enter company" button to act inside one lab (recorded in that company's audit log). The console is read-only for plans: caps (`max_users`, `max_branches`, enabled modules; empty means unlimited) are changed through the platform-admin endpoint `PUT /platform/companies/{id}/plan` (a signed-in platform administrator; no screen for it yet), and each company sees its usage read-only at Settings > Company and plan. The owner signs in at `/login` and is asked to change the temporary password.

## 2. Load the catalog

```bash
php artisan lab:seed-catalog <company-id> --dry-run   # counts only, rolls back
php artisan lab:seed-catalog <company-id>
```

Seeds about 1,170 tests (761 laboratory, 341 imaging, 68 narrative), 1,745 parameters, units with SI conversions, 69 packages, 57 narrative templates, 11 departments and 1,313 reference-range rows (`lab:seed-catalog` takes the company id or `all`, not the slug). Re-running is safe; `--refresh` corrects seeder-owned rows only and never deletes anything the lab added. Counts are from a freshly seeded demo database (PostgreSQL 19) and can change with releases.

## 3. Branches

Access > Branches (`branches.manage`): add each branch with its code, address, phone and numbering prefix (order, MRN and report numbers are per branch), optional branch letterhead, price list and staff. A closed branch can neither be chosen nor receive samples. Samples can be transferred between branches of the same company (manifest with QR, receive at the other end).

## 4. Prices

Test prices are never invented. After seeding, only a reference subset is priced (282 of 1,170 on a fresh demo seed); the rest appear on Settings > Catalog > Missing prices (`/catalog/missing-prices`) and on a dashboard hint, and cannot be ordered until priced.

Three ways to price:

1. Type prices one by one on the Missing prices screen (`price_lists.manage`).
2. Import a CSV with a header `code,price` (PKR), from the screen ("Import prices from CSV") or:

```bash
php artisan lab:import-prices example-diagnostics prices.csv --dry-run
php artisan lab:import-prices example-diagnostics prices.csv --set-base
# --list="Corporate 2027" imports into another price list (created if missing)
```

3. At the counter, a user with `orders.price_override` (Owner and Branch Manager by default) can enter a price for one order line when the test has none. Receptionists see "price needed" and are blocked unless granted that permission.

Separate price lists (corporate, referrer, branch) are managed under Settings > Catalog > Price lists.

## 5. Reference ranges

Download the fill-in template, fill in the ranges your pathologist can support from the lab's own source (kit insert, textbook, in-house study), check, import, then sign off.

```bash
php artisan lab:ranges-template --company=example-diagnostics --out=ranges.csv          # fill-in template
php artisan lab:ranges-template --company=example-diagnostics --export --out=current.csv  # current ranges for review
php artisan lab:import-ranges ranges.csv --company=example-diagnostics --dry-run         # validate, saves nothing
php artisan lab:import-ranges ranges.csv --company=example-diagnostics --user=owner@your-domain.example
php artisan lab:ranges:report                                                             # counts per source, verified vs needs review
```

The same code runs on Settings > Catalog > Import reference ranges (`catalog.ranges_import`). The import is all-or-nothing and every row must name its source. Rows imported without a verification declaration stay `needs_review` until a pathologist signs them off at Settings > Catalog > Reference range review. Full column rules: [../reference-ranges.md](../reference-ranges.md).

## 6. Branding and report design

Settings > Report design: logo, header and footer text or images, colours, letterhead on / off (for pre-printed paper), watermark, QR / barcode and page-number switches, and three layout presets (Classic, Modern, Compact; a report template can override the preset per department). Upload pathologist and radiologist signature images under Signatures. Print a sample before the first patient; `php artisan lab:reports:samples` renders sample PDFs from synthetic data (no database needed). Choose the Urdu font at Settings > Urdu font.

## 7. People and permissions

Create staff, assign roles and branches, set discount limits and shift rules: [permissions-and-roles.md](permissions-and-roles.md).

## 8. Integrations (optional, each independent)

- WhatsApp: [whatsapp.md](whatsapp.md)
- Analyzers: [analyzers.md](analyzers.md)
- S3 storage: [storage-s3.md](storage-s3.md)
- AI interpretation: [ai-interpretation.md](ai-interpretation.md)
- Real-time notifications (Reverb): [../deploy.md](../deploy.md) section 7
- Appointments: Settings > Appointments (working hours, resources, closed days, online booking and advance payments).

## 9. Dry run and go-live day

1. Take three test patients through the whole path on a throw-away branch or a staging copy: register, order, pay, collect, enter results, verify, approve, print, deliver, refund one.
2. Check the books: Books > Trial balance should balance; `php artisan accounting:verify-ledger` should report no problems.
3. Run the health checklist in [../deploy.md](../deploy.md) section 9.
4. Brief staff using the role landing pages: each role sees a small, task-focused menu.
5. Keep the first week supervised and check the Missing prices count daily. The audit log is written to the append-only `audit_logs` table; there is no in-app audit viewer yet, so an administrator reads it with SQL when needed.
