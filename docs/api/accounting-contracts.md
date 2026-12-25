# Accounting API contracts (addendum section 22)

All routes live in `routes/accounting.php` (one `require` in `routes/web.php`), prefix `/accounting`, route names `accounting.*`.
Session auth, JSON only, same tenant bootstrap as the rest of the app: the company always comes from the signed-in user, never from the request.
Send `Accept: application/json`. There are no Inertia pages yet; a UI agent should pick page URLs that do not start with `/accounting/` followed by the paths below
(suggestion: `/books/...`) or negotiate on `Accept`.

Conventions
- Money is a string with two decimals (`"1250.00"`), currency PKR (`config('accounting.currency')`). Send numbers or numeric strings.
- Dates are `YYYY-MM-DD`. Voucher numbers look like `SV-MAIN-26-000001` (`type-branch-year-sequence`, gapless per company, branch and type).
- Lists are Laravel paginators: `{data: [...], links, meta}`; page size via `per_page`. Filters are `filter[name]=`, sorts `sort=-name`, includes `include=`. An unknown filter, sort or include returns 400.
- Errors: validation 422 `{message, errors}`; permission 403; unknown or other-company id 404; accounting rule violations (`AccountingException`) `{message, reason, ...}` with status 409 (state conflicts such as closed period, already reversed, unbalanced) or 403/404 where stated.
- Branch rule: users without `branches.view_all` only ever see and post to their own branches. Asking for another branch is 403.

## Permissions

| Permission | Allows |
| --- | --- |
| `accounting.view` | overview, chart, roles, periods, journal list/show, bank accounts, party payments (read) |
| `accounting.reports` | every report |
| `accounting.journal_create` | create/edit/delete draft entries |
| `accounting.journal_post` | post a draft, or create with `post=true` |
| `accounting.journal_reverse` | reverse a posted entry |
| `accounting.chart_manage` | add/edit accounts, map roles |
| `accounting.periods_manage` | close, reopen, lock periods, answer requests; only for people who work in every branch (others get 403) |
| `accounting.banks_manage` | bank accounts, reconciliation |
| `accounting.payments_create` | supplier/referrer payments and customer receipts, void them |
| `accounting.ledger_verify` | run the hash-chain verification |

Defaults: Owner and Accountant get all; Branch Manager gets `view` and `reports`; nobody else. Per-user grants and denies (`/access/users/{id}/overrides`) apply. The nav item `accounting` (group `finance`, route `accounting.overview`) appears only with `accounting.view`.

## Overview

`GET /accounting` -> `{enabled, currency, current_period:{id,name,starts_on,ends_on,status}, counts:{accounts,draft_entries,open_periods}, ledger_head:{last_seq,last_hash,updated_at}|null, reports:[{key,label,params}], can:{view,reports,journal_create,journal_post,journal_reverse,chart_manage,periods_manage,banks_manage,payments_create,ledger_verify}}`.
`enabled=false` means the company has no chart yet (`php artisan lab:seed-chart {company}`); nothing is auto-posted until it has.

## Chart of accounts

- `GET /accounts` filters: `is_group, is_active, section, parent_id, branch_id, department_id, name~, code~, type (ASSET|LIABILITY|EQUITY|INCOME|EXPENSE, repeatable), search`; sorts `code,name,created_at`; includes `parent,type`; `per_page` up to 500.
- `GET /accounts/{id}`, `POST /accounts`, `PATCH /accounts/{id}`. Account: `{id, code, name, name_ur, parent_id, type, normal_balance (debit|credit), is_group, is_contra, is_active, is_system, section, cash_flow, branch_id, department_id}`.
  Create body: `code, name, parent_id` (a group account; the type is inherited), optional `name_ur, is_contra, section, cash_flow, branch_id, department_id`. Accounts that play a role cannot be deactivated (409).
- `GET /roles` -> `{data:[{id, role, branch_id, department_id, account:{id,code,name}}]}`; `PUT /roles {role, account_id, branch_id?, department_id?}` remaps a role (posting never hard-codes ids). Lookup precedence: role+branch+department, role+branch, role+department, role.

## Periods

`GET /periods` (filters `status`, `year`), `POST /periods/{id}/close | reopen | lock`. A period `{id,name,starts_on,ends_on,status:open|closed|locked,closed_at,locked_at}`. Close is refused while drafts exist in it; locked is final. Periods are created monthly on first posting.

Late entries: `POST /periods/{id}/requests` `{reason}` (someone who writes entries but may not open the month; closed periods only, one waiting request per branch), `GET /period-requests` (own branches; all for people who work in every branch), `POST /period-requests/{id}/decline` `{note}`. Reopening the period answers every waiting request for it.

## Journal entries

- `GET /journal-entries` filters `status, entry_kind (manual|auto|adjustment|reversal|opening), branch_id, source_type, source_id, voucher_number~, reference~, description~, voucher_type, from, to, account_id`; sorts `entry_date, voucher_number, created_at, chain_seq`; includes `lines, lines.account`.
- `GET /journal-entries/{id}` -> `{data: Entry}`.
- `POST /journal-entries` body `{branch_id, entry_date, voucher_type? (default JV), reference?, description, post?, lines:[{account_id, debit?, credit?, branch_id?, department_id?, party_id?, description?}]}` (>= 2 lines, one side per line). `post=true` also posts. 201 `{message, data}`.
- `PUT /journal-entries/{id}` replaces a draft (no `branch_id`); `DELETE` drops a draft; `POST /journal-entries/{id}/post`; `POST /journal-entries/{id}/reverse {reason, date?}` -> 201 with the reversal entry. Posted entries are immutable; entries created from billing events (`entry_kind=auto|adjustment`) cannot be reversed by hand; a reversal cannot be reversed.
- Entry: `{id, branch_id, voucher_type, voucher_number, entry_date, status (draft|posted), entry_kind, reference, description, source_type, source_id, source_event, reversal_of_id, reversed_by_id, chain_seq, entry_hash, posted_at, lines?:[{id,line_no,account_id,account:{id,code,name}|null,branch_id,department_id,party_id,ref_type,ref_id,debit,credit,description}]}`.

## Party payments (supplier, referrer, customer on account)

- `GET /party-payments` filters `status, direction, method, party_id, branch_id, reference~, from, to`.
- `POST /party-payments {branch_id, party_type: supplier|referrer|patient|corporate, entity_id, direction: pay|receive, method: cash|card|bank_transfer|cheque|wallet|online, bank_account_id?, amount, paid_on, reference?, notes?}`. Supplier payments are applied oldest goods receipt first; the entry is posted in the same transaction.
- `POST /party-payments/{id}/void {reason}` reverses its ledger entry. Row: `{id, branch_id, party_id, direction, method, bank_account_id, amount, paid_on, reference, status (posted|void), void_reason}`.

## Bank accounts and reconciliation

- `GET /bank-accounts` (filters `kind, branch_id, is_active, name~`), `POST`, `PATCH /bank-accounts/{id}`. Row `{id,name,kind (bank|cash|card_clearing|wallet),branch_id,bank_name,account_no_masked,is_default,is_active,account}`; the full account number and IBAN are never returned.
- `GET /bank-accounts/{id}/unreconciled?up_to=` -> ledger lines not yet matched; `POST /bank-accounts/{id}/reconcile {statement_date, statement_balance, line_ids[]}` succeeds (201) only when the ticked lines add up to the statement balance, otherwise 422 `recon_difference`; `GET /bank-accounts/{id}/reconciliations`. For a bank account of the whole company (`branch_id` null) these three are 403 `branch_forbidden` unless the user works in every open branch.

## Reports

`GET /reports` lists keys. `GET /reports/{key}` (needs `accounting.reports`); common query: `branch_id` (id | `all`; default the user's current branch), `from`, `to`, `as_of`, `department_id`. Branch-limited users get only their branches, whatever they ask. Every response also has `scope:{company_id, branch_ids|null, department_id}` and `currency`. All amounts are two-decimal strings.

| key | query | result |
| --- | --- | --- |
| `trial-balance` | from,to,include_zero | `rows:[{account_id,code,name,type,section,opening_debit,opening_credit,debit,credit,closing_debit,closing_credit}], totals, balanced` |
| `general-ledger` | from,to,account_ids[],per_account | `accounts:[{account, opening, debits, credits, closing, lines:[...running balance...]}]` |
| `account-statement` | account_id (required), party_id, from,to,page,per_page | opening, rows with running `balance`, `closing_balance`, paging |
| `income-statement` | from,to,compare,department_id | `sections:{revenue,contra_revenue,cost_of_services,operating_expense,other_income,other_expense}` each `{total, accounts:[{account_id,code,name,amount}]}`, `subtotals:{net_revenue,gross_profit,operating_profit,net_profit}`, `net_profit` |
| `balance-sheet` | as_of | `assets{current,noncurrent,total}`, `liabilities{...}`, `equity{accounts,earnings_previous_years,earnings_current_year,total}`, `liabilities_and_equity`, `balanced`. Fiscal year starts in July (`accounting.fiscal_year_start_month`); income and expense are not closed, they roll into the two earnings lines |
| `cash-flow` | from,to | direct method: `operating/investing/financing{total,lines}`, `net_change`, `opening_cash`, `closing_cash`, `reconciles` (cash and cash equivalents: cash, bank, card and wallet clearing) |
| `equity-changes` | from,to | per equity account opening/movement/closing, `earnings_brought_forward`, `profit_for_period`, `opening_equity`, `closing_equity` |
| `ageing-receivables`, `ageing-payables` | as_of, detail | buckets `not_due, 1-30, 31-60, 61-90, over_90`; `parties:[{party_id,party_type,name,mrn,total,<buckets>,unapplied,documents?:[{type,id,number,due_date,open,bucket}]}]`, `totals`, `control_balance`, `control_difference` (ledger control account minus sub-ledger, 0.00 when they tie) |
| `branch-pnl`, `department-pnl` | from,to | `rows:[{branch|department..., revenue, contra_revenue, cost_of_services, operating_expense, other_income, other_expense, net_revenue, gross_profit, operating_profit, net_profit}]`, `totals` |

PDF/Excel export: call `App\Services\Accounting\Reports\ReportCatalog::run($key, ReportScope, $params)`; it returns the same array.

## Ledger integrity

`GET /ledger/verify` (needs `accounting.ledger_verify`) -> `{checked, head_seq, head_hash, problems:[string], ok}`. CLI: `php artisan accounting:verify-ledger {company?}` (exit code 1 on any problem). Throttled to 10 per minute.

## Not an HTTP concern but good to know

- Billing events post by themselves (invoice issue/void/discount, payment, refund, advance, commission accrual/payout, goods receipt, stock issue/consumption/wastage, shift close variance, party payments). They show up in `GET /journal-entries?filter[entry_kind]=auto` and carry `source_type/source_id/source_event`.
- `php artisan lab:seed-chart {company|all}` seeds/repairs the chart; `php artisan accounting:backfill {company} [--from=YYYY-MM-DD]` posts history; both are idempotent.
