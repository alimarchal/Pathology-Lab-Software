# Guide: accounting in plain words

For receptionists, branch managers and owners. You do not need to know debits and credits. The software keeps a full double-entry set of books in the background; this page says what happens by itself and what you record by hand.

## What is posted automatically (you do nothing)

Every one of these creates its ledger entry in the same moment, in the same save. If the books cannot take it (for example the month is locked) the original action is refused with a message instead of silently missing from the books.

| You do this | The books record |
|---|---|
| Confirm an order (invoice issued) | Money owed by the patient or client, revenue under the right department, discounts / coupons / waivers as "discount allowed", tax if any, and the referrer's commission owed |
| Take a payment (cash, card, bank, wallet) | Cash or bank goes up, the amount owed goes down. A payment with no invoice (for example an appointment advance) is kept as "customer advance" until used |
| Refund a payment | The opposite of the payment |
| Void a receipt | The opposite of the receipt |
| Close your cashier shift | If the counted cash differs from what the books expect, the shortage or overage is posted as "cash over / short" |
| Pay out referrer commission | Commission owed goes down, cash or bank goes down |
| Receive stock against a purchase order | Inventory goes up, the supplier is owed |
| Use up, waste or adjust stock | Reagent expense or inventory adjustment, inventory goes down |

A new lab starts ready: when a company is created, its chart of accounts (Pakistani lab layout, PKR), the role-to-account mapping, a cash drawer per branch, a revenue account per department and the current accounting period are created with it. Companies created before this was added were given the same set by a one-time migration, which also posted what already existed. If something ever looks missing, an accountant can run `php artisan accounting:backfill <company-slug>` (safe to repeat; `lab:seed-chart <company-slug>` re-creates the chart if it is missing) and `php artisan accounting:verify-ledger` (checks the hash chain and balances).

## What you record by hand: Money in / Money out

Menu: Finance > Money in / out (`/finance/money`). Six big forms, each shows a one-line preview before you save ("Cash in hand decreases 5,000; Electricity expense increases 5,000"). You never pick an account.

| Form | Use it for |
|---|---|
| Record expense (key `E`) | rent, electricity, salaries, courier, repairs, reagents bought for cash, other |
| Record other income (`I`) | income that is not a test: scrap sale, rent received, other |
| Pay supplier (`P`) | settles the supplier's oldest unpaid deliveries first |
| Receive from corporate client (`R`) | settles the client's oldest open invoices; any extra stays as an advance |
| Cash drawer top-up / withdrawal (`D`) | cash put into or taken out of the drawer |
| Transfer cash to bank, or back (`T`) | banking the day's cash |

Attach a photo or PDF of the bill if you have one (up to 10 MB).

Who can do what (a person only sees what their permissions allow; see [permissions-and-roles.md](permissions-and-roles.md)):

| Permission | Allows |
|---|---|
| `finance.view` | see everyone's entries in your branches (without it you see only your own) |
| `finance.expense_create`, `income_create`, `supplier_pay`, `client_receive`, `cash_transfer` | the matching form |
| `finance.expense_approve` | approve or decline waiting entries; back-date more than 31 days |
| `finance.reverse` | undo any entry |

Default roles: Owner, Branch Manager and Accountant have all of them; the Receptionist has none. A company can grant one or more to a receptionist, or to a single user.

Approval limit (optional): an approver can set an amount on the Money screen. Expenses and supplier payments above it, entered by someone who cannot approve, wait as "pending" and post only when somebody else approves (never the person who entered them) or are declined with a reason.

Undo: nothing is deleted. Press Undo, give a reason; the books get an opposite entry dated today and everything is audited. The maker can undo their own entry on the day they made it.

## Day-end routine for the front desk

1. Make sure every payment of the day is entered against its order.
2. Enter expenses and cash movements that happened at the counter (Money out / drawer forms).
3. Close your shift (Billing > Shifts): count the cash. Any difference posts to "cash over / short" and is visible to the accountant.
4. The owner or accountant reviews Billing > Day close, which is a read-only summary of the same shifts.

## For the accountant

Books menu (`/books`): overview, chart of accounts, journal (every automatic and manual entry, including Money in / out entries), ledger and account statements, trial balance, income statement, balance sheet, cash flow, changes in equity, receivables / payables ageing, branch and department P&L, bank accounts and reconciliation, periods (close and lock), integrity check. Entries are reversed, never edited. Bank account numbers are stored encrypted. Optional `ACCOUNTING_LEDGER_HMAC_KEY` seals new entries with HMAC-SHA256; keep that key outside the database and never lose it.

Limits to know: client receipts entered on the Money screen go into the main bank account and settle only the invoices of the branch the user works in; a cash movement with no drawer open anywhere in that branch is allowed and attached to no shift. The books are a decision-support and bookkeeping tool built to double-entry rules; they have not been audited by a chartered accountant. Have yours review the chart and the tax settings before relying on them for statutory accounts.

Screens: [docs/screenshots/README.md](../screenshots/README.md#accounting-and-money-in--out).
