# Guide: roles, permissions and counter setup

The application has 177 permissions (`module.action`, for example `orders.create`). A user's effective permissions decide which menu items, buttons, dashboard cards and API calls they get, and every screen is also forbidden at the route and policy level, so a hidden screen cannot be opened by typing its address.

## 1. Default roles

Each company gets its own copy of these ten roles when it is created (Spatie Permission with teams = company). A company can rename, clone or edit them and create new roles at Access > Roles (`roles.manage`).

| Role | Lands on after login | Can do (summary) |
|---|---|---|
| Owner | Dashboard | everything in the company |
| Branch Manager | Dashboard | everything except roles, branch management, company-wide branch view, AI review / configure and bookkeeping actions (can read the books of the branch) |
| Receptionist | New order | patients, orders and billing at the counter, appointments, take payments, apply discounts up to their limit, open and close their own shift, deliver reports. No price entry, no money in / out by default |
| Phlebotomist | Sample collection | collect samples, print labels, home collections, send sample transfers |
| Technician | Worklist | receive / reject samples, enter results, analyzer review, QC, stock issue, imaging entry |
| Verifier | Worklist | enter and verify results; cannot approve, unless the lab turns on "Whoever verifies may also approve" (Settings > Approval & signatures, off by default) |
| Pathologist | Approval queue | verify, approve, amend results; sign reports; critical-value calls; narrative templates; AI request and review |
| Radiologist | Approval queue | imaging only: `imaging.enter`, `imaging.verify`, `imaging.approve`, `imaging.amend`; sign imaging reports; AI |
| Accountant | Day close | invoices, refunds, discounts approval, commissions, accounting, Money in / out |
| Store Keeper | Stock | items, suppliers, purchase orders, stock |
| Patient | Patient portal | only their own reports and invoices (enforced in the data layer) |

Department-scoped results: laboratory departments use `results.enter / verify / approve / amend`; imaging departments (the department flag `is_imaging`, set automatically for codes starting `RAD`) use `imaging.*`. A Radiologist therefore cannot approve haematology or chemistry, and a Pathologist without `imaging.*` cannot sign an ultrasound.

Permissions worth knowing: `orders.price_override` (type a price at order time for a test that has none; Owner and Branch Manager by default, grantable to a receptionist), `catalog.ranges_import` (import reference ranges), `price_lists.manage` (Missing prices screen), `reports.release_unpaid` (release an unpaid report with a reason), `samples.transfer` / `samples.receive_transfer`, `finance.*`, `accounting.*`, `ai.*`.

### Role x module matrix (defaults)

Y = full, V = view only / limited, - = none. Owner holds everything in the company; a platform super admin holds nothing in a company until they use the audited "Enter company".

| Module | Owner | Branch Mgr | Receptionist | Phlebotomist | Technician | Pathologist | Radiologist | Accountant | Store Keeper |
|---|---|---|---|---|---|---|---|---|---|
| Patients, orders | Y | Y | Y | V | V | V | V | V | - |
| Billing, payments, shifts | Y | Y | Y (own shift) | - | - | - | - | Y | - |
| Discount approval, refunds | Y | Y | - | - | - | - | - | Y | - |
| Samples | Y | Y | V | Y (collect) | Y (receive, reject) | V | - | - | - |
| Results enter / verify | Y | Y | - | - | enter | Y | imaging only | - | - |
| Results approve / amend | Y | Y | - | - | - | Y | imaging only | - | - |
| Reports sign / deliver | Y | Y | deliver | - | - | Y | Y (imaging) | - | - |
| Accounting and Money in / out | Y | read | - | - | - | - | - | Y | - |
| Inventory, suppliers, POs | Y | Y | - | - | issue stock | - | - | - | Y |
| Users, roles, branches | Y | users only | - | - | - | - | - | - | - |
| Branch scope | all | assigned | assigned | assigned | assigned | assigned | assigned | assigned | assigned |

Revoking is immediate: removing a permission from a role, adding a per-user deny, deactivating the user or removing the role changes the very next request (web session, API token, direct URL and the menus). This is covered by `tests/Feature/Rbac/RevokeSemanticsTest.php`.

## 2. Per-user overrides

Roles give defaults; permissions stay editable per person. At Access > Users > (user):

- Grant extra: give one user a permission their role lacks (direct permission).
- Deny: remove one permission from one user even though their role has it (stored in `user_permission_denies`, checked first). A deny always wins.
- Effective permissions: a screen lists everything the user can do and answers "why can this user do X?" (which role, grant or deny).
- Per-user limits: `discount_limit_percent` (above it a discount needs approval) and `cash_shift_rule` (`none`, `optional` or `required`: whether payments need an open cashier shift).

Branches: users only see branches assigned to them (Access > Users > branches, or Access > Branches > staff). The branch switcher lists only those.

## 3. Setting up a counter (typical small lab)

1. Create the staff accounts at Access > Users: one per person, never shared. Give a temporary password; the user must change it at first login. Optionally enable two-factor at Account > Two-factor.
2. Receptionist: role Receptionist, the branch, `cash_shift_rule = required` if you want every payment tied to a shift, a `discount_limit_percent` (for example 10).
3. Technician / Phlebotomist / Pathologist / Radiologist: the matching role. Pathologists and radiologists upload their signature image at Settings > Report design > Signatures so reports print it with the registration number. Each signer can also switch on the digital signature stamp for himself ([digital-signature.md](digital-signature.md)).
4. Unpriced tests: leave `orders.price_override` off the Receptionist. The Owner or Branch Manager sets missing prices at Settings > Catalog > Missing prices (`/catalog/missing-prices`), or lets the receptionist enter a price for one order by granting that single permission to that single user.
5. Money in / out: grant `finance.expense_create` (and `finance.view` if they should see the day's entries) to the receptionist who handles petty cash. Leave approval and undo with the manager.
6. Check as the user: sign in as that account (or read the effective-permissions screen) and walk through a day: new order, payment, shift close. The sidebar should show only Front desk for a receptionist.
7. Shift routine: open a shift in the morning (Billing > Shifts), close it in the evening; the accountant reviews Day close.

## 4. Existing companies and new permissions

Releases that add permissions give them to untouched default roles only; customised roles are never overwritten. Run `php artisan lab:upgrade-roles --dry-run` to preview and `php artisan lab:upgrade-roles` (optionally `--company=`) to apply. The report lists which roles were upgraded and which were left alone because they were customised; add the new permission to those by hand.

## 5. Platform administrators

A platform administrator is a user with no company. They land on the Platform console (`/platform`): companies on this installation with their plan, user and branch counts, and "Enter company" (audited, recorded in that company's audit log) to act inside one lab. They are not a company role and cannot be created from the Users screen; see [going-live.md](going-live.md).
