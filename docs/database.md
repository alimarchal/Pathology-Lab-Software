# Database guide

PostgreSQL 19 is the primary target; 16 and 18 are supported (verified on 16.15 and 19.0; 18 was not run by the maintainers). Everything here is plain PostgreSQL: no extension beyond `pg_trgm` and `btree_gist`, and nothing that exists only in 18 or 19.
Starting hardware for one small lab: 2 vCPU / 2 GB RAM. That sizing is a reasoned starting point, not a measured limit; what was measured (an 11 GB, 1M-order load database on a shared 4-core machine) and what was not is stated in `docs/deploy.md` section 1.

1. [ERD summary](#1-erd-summary)
2. [Conventions](#2-naming-and-typing-conventions)
3. [Index catalogue](#3-index-catalogue)
4. [Query rules that keep it fast](#4-query-rules-that-keep-it-fast)
5. [Partitioning, retention, archival](#5-partitioning-retention-archival)
6. [Concurrency](#6-concurrency)
7. [PostgreSQL tuning for 2 GB](#7-postgresql-tuning-for-2-gb-ram)
8. [Backup, restore, PITR](#8-backup-restore-and-pitr)
9. [Upgrading, PG18/19 notes, what we do not use](#9-upgrade-notes-pg-1819-and-what-we-do-not-use)
10. [Load test and performance report](#10-load-test-and-performance-report)
11. [Operating commands](#11-operating-commands)

## 1. ERD summary

179 tables (189 counting the 10 yearly partitions of `audit_logs` and `stock_movements`) from 73 migrations, 1,058 indexes and 619 foreign keys (index and foreign-key counts include partitions). Counted on 2026-12-18 on an empty PostgreSQL 19 database after `php artisan migrate --force`, with `pg_class` / `pg_indexes` / `pg_constraint` in schema `public`; the table count includes framework tables (`migrations`, `jobs`, `sessions`...) and Spatie's. The permission catalog has 177 permissions. Every table carries `company_id` (the tenant); operational tables also carry `branch_id`. Children reference parents with a
composite foreign key `(company_id, parent_id) -> parent (company_id, id)`, so a row can never point at another company's row, even through a bug.

```mermaid
erDiagram
    companies ||--o{ branches : has
    companies ||--o{ users : employs
    branches  ||--o{ users : "branch_user"
    companies ||--o{ patients : registers
    patients  ||--o{ orders : places
    branches  ||--o{ orders : "taken at"
    orders    ||--|{ order_items : contains
    tests     ||--o{ order_items : "ordered as"
    orders    ||--o{ samples : "collected as"
    samples   }o--o{ order_items : sample_order_items
    order_items ||--o{ results : "one per parameter"
    test_parameters ||--o{ results : measures
    results   ||--o{ result_amendments : "amended by"
    orders    ||--o{ reports : "printed as"
    reports   ||--o{ report_items : snapshots
    orders    ||--o| invoices : "billed by"
    invoices  ||--|{ invoice_items : lists
    invoices  ||--o{ payments : "paid by"
    invoices  ||--o{ refunds : "refunded by"
    payments  }o--|| cashier_shifts : "taken in"
    invoices  ||--o| accounting_journal_entries : "posts (source_type, source_id)"
    accounting_journal_entries ||--|{ accounting_journal_entry_lines : debits_credits
    accounting_chart_of_accounts ||--o{ accounting_journal_entry_lines : account
    appointments }o--|| patients : books
    items     ||--o{ stock_batches : "received as"
    stock_batches ||--o{ stock_movements : "moves (partitioned by year)"
    companies ||--o{ audit_logs : "audited (partitioned by year)"
```

Table groups

| Group | Tables (main ones) | Notes |
|---|---|---|
| Tenancy and access | companies, branches, users, branch_user, roles, permissions, model_has_roles, personal_access_tokens | Spatie teams = company. Branch access in `branch_user`. |
| Patients | patients, households, patient_portal_accounts | phone, CNIC and email are encrypted; `*_bidx` (HMAC-SHA256, char(64)) columns are the searchable blind indexes. |
| Catalogue | tests, test_parameters, reference_ranges, packages, price_lists, departments, sample_types, containers, instruments | Small tables (hundreds to thousands of rows), cached by the app. |
| Orders and samples | orders, order_items, samples, sample_order_items, sample_transfers, home_collection_visits | `order_items.list_price/net_price` are price snapshots. |
| Results and reports | results, narrative_results, result_amendments, reports, report_items, report_deliveries | `results.reference_*` and `report_items` are snapshots (history must not change). |
| Billing | invoices, invoice_items, payments, refunds, discounts, cashier_shifts, coupons | Money is `numeric(14,2)`. |
| Accounting | accounting_journal_entries, accounting_journal_entry_lines, accounting_chart_of_accounts, accounting_periods, accounting_parties | Triggers: insert guard, immutability after posting, hash chain. |
| Inventory | items, stock_batches, stock_movements, purchase_orders, goods_receipts, suppliers | `stock_movements` is append-only and partitioned. |
| Scheduling | appointments, appointment_schedules, appointment_resources | |
| Operations | notifications, notification_logs, audit_logs, number_sequences, daily_branch_stats, daily_department_stats, jobs, cache, sessions | `daily_*_stats` are the dashboard summary tables. |

## 2. Naming and typing conventions

* Table names plural snake_case. Primary key `id uuid` generated by the application (UUID v7 through `HasUuids`, time ordered, so inserts append to the right edge of the index). No database default. Partitioned tables use `PRIMARY KEY (id, partition_key)`.
* Tenancy: `company_id uuid NOT NULL` on every table, `branch_id uuid` on operational tables. Each parent has `UNIQUE (company_id, id)` so children can use the composite foreign key. `CompanyScope` and `BranchScope` add the predicates to Eloquent queries; raw SQL must add `company_id` itself (see section 4).
* Enums are `varchar` plus a `CHECK (col IN (...))` constraint (cheap to extend with a migration, no `CREATE TYPE` lock-in).
* Money is `numeric(14,2)` with `CHECK (col >= 0)` unless a negative is meaningful (journal lines carry separate non-negative debit and credit columns).
* Timestamps are `timestamptz` in UTC; dates that are business days (`entry_date`, `appointment_date`) are `date` in the lab's time zone.
* Soft delete: `deleted_at timestamptz`; uniqueness is a partial unique index `WHERE deleted_at IS NULL`.
* NOT NULL unless the value is truly optional. Optional foreign keys are indexed with a partial index `WHERE col IS NOT NULL` (no space spent on NULLs).
* Index names: `<table>_<purpose>_idx`, unique `<table>_<purpose>_uq`, foreign-key index `<table>_<columns>_fk_idx` (created by migration `2027_01_10_000002`).
* Snapshots (marked in the migration comments): `order_items.list_price`, `net_price`; `results` reference range, unit and flag; `report_items`; `invoice_items`. They are copied at write time and never recomputed.
* Everything is reversible: each migration has a `down()` and runs in a transaction (PostgreSQL has transactional DDL).

## 3. Index catalogue

Indexes added or changed by the performance work are marked **new**. The full list is `SELECT * FROM pg_indexes WHERE schemaname = 'public'`; `lab:db:health` and `tests/Feature/Schema/ForeignKeyIndexTest.php` keep the rules below true.

Rules enforced by tests: every foreign key is covered by an index whose leading column is the foreign-key column (or `company_id` followed by it); no index is a strict prefix of another with the same predicate; every table has a primary key and a `company_id`.

### Patients (200k at load test)

| Index | Serves |
|---|---|
| `patients_phone_bidx_idx (company_id, phone_bidx) WHERE phone_bidx IS NOT NULL AND deleted_at IS NULL` | global search by phone (equality on the HMAC) |
| `patients_cnic_bidx_idx`, `patients_email_bidx_idx` (same shape) | search by CNIC / email |
| `patients_mrn_uq (company_id, mrn)` | MRN uniqueness |
| `patients_mrn_lower_idx (company_id, lower(mrn)) WHERE deleted_at IS NULL` **new** | search by MRN: the query is `lower(mrn) = ?`; 119 ms seq scan before, index scan now |
| `patients_name_idx (company_id, lower(name) text_pattern_ops)` | 1-2 character name search: `lower(name) LIKE 'ab%'` |
| `patients_name_trgm_idx GIN (name gin_trgm_ops)` | 3+ character substring (`ILIKE '%abc%'`) and fuzzy (`name % ?`) search |

### Orders, items, samples

| Index | Serves |
|---|---|
| `orders_branch_date_idx (company_id, branch_id, ordered_at DESC, id DESC)` **changed** | orders list for one branch, default sort; also the keyset cursor `(ordered_at, id) < (?, ?)` |
| `orders_company_date_idx (company_id, ordered_at DESC, id DESC)` **new** | the same for users who see every branch; date-range scans of the dashboard |
| `orders_open_date_idx (company_id, branch_id, ordered_at DESC, id DESC) WHERE status IN (registered, sample_collected, in_progress)` **new** | "open orders" filter; stays small as history grows |
| `orders_patient_idx (company_id, patient_id, ordered_at DESC)` | one patient's orders |
| `orders_no_uq (branch_id, order_no)` | order number lookup and uniqueness |
| `order_items_order_cover_idx (company_id, order_id) INCLUDE (net_price, status)` **new, replaces order_items_order_idx** | order detail, revenue joins (top referrers, report data) as index-only scans |
| `order_items_worklist_idx (company_id, status, tat_due_at) INCLUDE (order_id) WHERE status IN (pending, sample_collected, in_progress, resulted, verified)` **changed** | worklist (default sort `tat_due_at`) and the dashboard "to verify / to approve" counters |
| `order_items_test_uq (order_id, test_id) WHERE test_id IS NOT NULL AND status <> 'cancelled'` | a test cannot be ordered twice on one order |
| `samples_order_idx (company_id, order_id)`, `samples_barcode_uq (company_id, barcode)` | order detail; barcode scan |

### Results and reports

| Index | Serves |
|---|---|
| `results_order_item_id_parameter_id_key (order_item_id, parameter_id)` | result sheet load (one range scan per order) |
| `results_queue_idx (company_id, status, entered_at) WHERE status IN (entered, verified)` | verification queue |
| `results_critical_idx (company_id, entered_at) WHERE is_critical AND critical_notified_at IS NULL` | critical-call counter |
| `results_trend_idx (company_id, parameter_id, entered_at DESC) INCLUDE (value_numeric, flag) WHERE ...approved` | delta check and patient trend (550 MB at 4M results; not hit by the load test, kept on purpose) |
| `reports_order_idx (company_id, order_id)`, `reports_one_final_per_group_uq (order_id, group_key) WHERE status = 'final'` | report data for an order; one final report per group |
| `reports_generated_idx (company_id, generated_at DESC, id DESC)` **new** | reports list |
| `reports_held_idx (company_id, signed_at) WHERE status = 'final' AND released_at IS NULL` | "signed but not released" |

### Billing

| Index | Serves |
|---|---|
| `invoices_branch_created_idx (company_id, branch_id, created_at DESC, id DESC)` **new** | invoice list, default sort |
| `invoices_outstanding_branch_idx (company_id, branch_id, due_date) INCLUDE (balance) WHERE status IN (issued, partially_paid)` **new** | dashboard dues total and overdue count, index-only |
| `invoices_outstanding_idx (company_id, due_date) INCLUDE (balance) WHERE status IN (...)` | company-wide ageing |
| `invoices_patient_idx`, `invoices_order_idx`, `invoices_corporate_idx` | patient statement, order detail, corporate billing |
| `payments_invoice_idx (company_id, invoice_id)`, `payments_branch_date_idx (company_id, branch_id, received_at DESC)`, `payments_receipt_uq (branch_id, receipt_no)` | invoice detail; cash-up; receipt lookup |

### Accounting

| Index | Serves |
|---|---|
| `accounting_jel_account_branch_idx (company_id, account_id, branch_id, entry_date) INCLUDE (debit, credit) WHERE is_posted` **new** | trial balance, balance sheet (aggregate per account, no sort), account statement opening balance |
| `accounting_jel_account_idx (company_id, account_id, entry_date) INCLUDE (debit, credit, branch_id, department_id) WHERE is_posted` | account statement, all-branch ledger |
| `accounting_jel_branch_idx (company_id, branch_id, entry_date) INCLUDE (...)`, `accounting_jel_department_idx`, `accounting_jel_party_idx` | branch / department / party reports |
| `accounting_je_source_uq (company_id, source_type, source_id, source_event)` | one voucher per business event (idempotent auto-posting) |
| `accounting_je_voucher_uq`, `accounting_je_chain_uq` | voucher numbers, hash chain |
| `accounting_je_list_idx` | journal list of all branches, newest first, without a sort |

### Inventory, scheduling, operations

| Index | Serves |
|---|---|
| `stock_movements_company_moved_idx (company_id, moved_at DESC, id DESC)` **new** (per partition) | movement ledger page; MergeAppend over partitions, LIMIT stops early |
| `stock_movements_batch_idx (company_id, batch_id, moved_at DESC)` | one batch's history |
| `stock_batches_fefo_idx (company_id, branch_id, item_id, expiry_date) INCLUDE (quantity_on_hand) WHERE quantity_on_hand > 0` | first-expiry-first-out pick; stock levels |
| `stock_batches_expiry_idx (company_id, expiry_date) WHERE quantity_on_hand > 0` | expiry alerts |
| `appointments_day_idx (company_id, branch_id, appointment_date, status)` | calendar day view |
| `appointments_resource_day_idx`, `appointments_patient_slot_uq` | resource availability; no double booking of a patient |
| `notifications_unread_idx (notifiable_id, created_at DESC) WHERE read_at IS NULL` | unread badge (polled every 20-30 s) |
| `notifications_inbox_idx (notifiable_id, created_at DESC)` | inbox |
| `audit_logs_entity_idx (company_id, auditable_type, auditable_id, created_at DESC)` | history of one record |
| `audit_logs_time_idx (company_id, created_at DESC)`, `audit_logs_user_idx (company_id, user_id, created_at DESC)` | company timeline; one user's activity |
| `number_sequences_scope_uq (company_id, COALESCE(branch_id, nil), type, year)` | gapless numbers (row lock target) |
| `daily_branch_stats_scope_uq (company_id, branch_id, stat_date)` | dashboard summary upsert |
| `*_fk_idx` (66 indexes, migration `2027_01_10_000002`) **new** | every foreign key that had no usable index: join, `ON DELETE` check and cascade without a scan |

### Dropped (redundant)

`accounting_je_source_idx` (prefix of `accounting_je_source_uq`), `whatsapp_settings_phone_idx` (duplicate of the unique index), `order_items_order_idx` (replaced by the covering `order_items_order_cover_idx`), the old `orders_branch_date_idx` (replaced by the same name with an `id` tie-break). None backed a constraint or foreign key; `lab_fk_gaps()` is still empty afterwards.

### Candidates only (not dropped)

`pg_stat_user_indexes` on the load database after the full budget run showed no scans for `results_trend_idx` (550 MB; used by delta checks, which the benchmark does not exercise), `report_items_item_idx` (286 MB; backs a foreign key, must stay), `accounting_jel_department_idx` (150 MB; department P&L), `invoices_branch_date_idx` (100 MB, `issued_at` ordering, now superseded for the list by `created_at`), `payments_branch_date_idx` (87 MB; cash-up). Review them against real traffic with `lab:db:health` (it lists unused indexes) before dropping.

## 4. Query rules that keep it fast

1. **Every raw `DB::table()`, subquery and `exists` carries `company_id`.** The tenant column leads almost every index; without it PostgreSQL cannot use them. The three correlated invoice subselects of the orders list had no `company_id` and cost 190 ms each per row (10 to 14 s a page). They are now one `LEFT JOIN LATERAL` filtered by company and order.
2. **No offset on big lists.** Orders accept `?cursor=` (empty for the first page): keyset pagination on `(ordered_at, id)`, constant cost at any depth, response `{data, next_cursor, per_page}`. Classic `?page=N` still works; page 300 costs about 200 ms.
3. **Capped totals.** `Pagination::cappedTotal()` counts at most 10,000 rows (1,000 on the worklist) and the UI shows "10,000+". An exact `count(*)` over a million rows is a full scan on every page view. Used by orders, invoices, reports, worklist and the stock movements ledger.
4. **Predicates the planner can prove.** A partial index is used only if the query implies its `WHERE`. The worklist's default "open work" filter is written `status IN (...)` (not `status <> 'approved'`) for that reason.
5. **No `OR EXISTS` across a big join.** The worklist only adds the "inbound transfer" branch when a live transfer to the branch exists (one cheap query); otherwise a plain branch predicate lets the planner probe orders by key.
6. **Aggregate first, join the small table after.** Trial balance and balance sheet group the lines by `account_id` (index-ordered, no sort) and then join the 74-row chart of accounts.
7. **Dashboards read summary tables** (`daily_branch_stats`, `daily_department_stats`, refreshed by `RefreshDailyStats`, one advisory lock per company so concurrent refreshes queue). Only the small "live" counters and top referrers query the base tables.
8. **Search is tiered.** Phone, CNIC, email: equality on the blind index. MRN: `lower(mrn) =`. Name: 1-2 characters prefix on `lower(name)`, 3+ trigram `ILIKE`, and if fewer than the page size were found and the term has 4+ characters a fuzzy `name % ?` at similarity 0.45 (set inside a transaction with `SET LOCAL`, so it never leaks to the pooled connection).
9. **N+1.** `Model::preventLazyLoading()` is on in tests, and `QueryCountScalingTest` asserts that the query count of every list screen is the same for 3 and for 17 rows.

## 5. Partitioning, retention, archival

* `audit_logs` (key `created_at`) and `stock_movements` (key `moved_at`) are range partitioned by year, plus a `_default` partition that must stay empty. Primary key `(id, partition_key)`. `audit_logs` is append-only (trigger).
* `results` (4.2M rows at load test, 2.3 GB with indexes) is **not** partitioned: every query reaches it through `order_item_id` or `(company_id, parameter_id, entered_at)`, the working set fits in cache, and partitioning would force composite primary and foreign keys on its children for no measured gain. Revisit at about 50M rows: then partition by `entered_at` year the same way.
* `lab_ensure_year_partition(parent, year)` creates a yearly partition with autovacuum settings suited to append-only data. If rows for that year already sit in `_default` it moves them (detach default, create, move, attach), so a missed maintenance run is repaired, not fatal.
* `lab_maintain_partitions(years_ahead)` creates this year plus N years ahead for both tables. Scheduled weekly (`lab:partitions:maintain`, Monday 01:15); default is 2 years ahead, so a missed run for 24 months is harmless. View `lab_partitions` lists partitions with bounds, rows estimate and size.
* Retention (`config/perf.php`: audit 8 years, stock movements 10): `php artisan lab:partitions:archive audit_logs` is a dry run that lists whole yearly partitions older than the limit. `--export` writes a gzip COPY file and checks the row count; `--drop --i-accept-data-loss` detaches and drops after a successful export. Nothing is ever deleted row by row.
* `lab:db:health` fails (exit 1) if a `_default` partition has rows or next year's partition is missing.

## 6. Concurrency

Verified by `tests/Feature/Performance/ConcurrencyScenariosTest.php`, which starts real parallel PHP processes against PostgreSQL (not threads inside one connection):

| Situation | Mechanism | Test result |
|---|---|---|
| 20 parallel requests take document numbers | `number_sequences` row `SELECT ... FOR UPDATE` inside the caller's transaction, so a rolled-back request gives its number back (gapless) | 20 workers x 10 numbers: exactly 1..200, no duplicates, `next_value` 201 |
| Double submit of a payment (double click, retry, second terminal) | invoice row locked, balance re-checked after the lock | 6 simultaneous submits: 1 payment, receipt counter advanced once |
| Concurrent approve of the same result | order row locked (`lockOrder`), state re-read | 6 simultaneous approvers: 1 approved result, 1 audit entry with `count > 0` (the five losers find nothing to approve and write a `count = 0` entry; harmless noise) |
| Deadlock on two stock batches taken in opposite order | `StockService::moveMany()` locks batches sorted by id | 6 workers (3 per order) x 12 rounds on two batches: no 40P01, 72 issues per batch, 144 movements |
| Deadlock between a bill and a payment (ledger chain head against receipt number) | every transaction that posts starts with `LedgerChainService::queue()`, before any number or row lock | 4 tills, 40 bills / payments; 3 stock workers: no 40P01 (`AccountingConcurrencyTest`) |
| Parallel dashboard refresh | `pg_advisory_xact_lock(hashtextextended('daily-stats:'||company, 21))` at the start of the refresh transaction | no unique violations on `daily_*_stats_scope_uq` |
| Long transaction | no application transaction holds locks across HTTP or queue waits; `lab:db:health` reports transactions older than 30 s and idle-in-transaction older than 60 s | a writer is not blocked (under 1 s) by an unrelated transaction held open for 5 s; `lab:db:health` flags it (exit 1) |

Rules for new code: lock rows in a fixed order (by primary key) when one action touches several; keep transactions short and free of network calls; use `pg_advisory_xact_lock` for "one at a time per company" jobs; never `lockForUpdate()` outside a transaction.

## 7. PostgreSQL tuning for 2 GB RAM

Assumes PostgreSQL shares the box with PHP-FPM (about 400 MB) and a queue worker (200 MB), as in `docs/deploy.md`. `postgresql.conf` (or `ALTER SYSTEM`):

```
# memory
shared_buffers = 256MB                 # 512MB if the database has the machine alone
effective_cache_size = 1GB             # what the OS cache can hold (planner hint only)
work_mem = 8MB                         # per sort/hash node; with 60 connections the worst case stays well below RAM
maintenance_work_mem = 128MB           # index builds, VACUUM
autovacuum_work_mem = 64MB
huge_pages = off

# planner and execution
jit = off                              # OLTP: JIT compile time (50-450 ms seen in the baseline) is never repaid
random_page_cost = 1.1                 # SSD
effective_io_concurrency = 200         # SSD (PG 16: bitmap prefetch)
default_statistics_target = 100        # hot skewed columns are raised to 500 by migration 2027_01_10_000005
max_parallel_workers_per_gather = 1    # 2 vCPU: parallel plans steal the other core from the web workers
max_worker_processes = 4
max_parallel_workers = 2

# connections
max_connections = 60                   # PHP-FPM max_children 6 + queue + scheduler + admin; use PgBouncer (transaction mode) beyond ~30 busy
idle_in_transaction_session_timeout = 60s
lock_timeout = 10s
statement_timeout = 60s                # set per role for the web user; give reporting/archive roles more

# WAL and checkpoints
wal_compression = on
min_wal_size = 256MB
max_wal_size = 2GB
checkpoint_timeout = 15min
checkpoint_completion_target = 0.9
synchronous_commit = on                # payments and numbers must survive a crash; the load seeder alone uses off, per session

# autovacuum (global defaults; hot tables override, see below)
autovacuum_max_workers = 3
autovacuum_naptime = 30s
autovacuum_vacuum_cost_limit = 1000

# logging
log_min_duration_statement = 250ms
log_lock_waits = on
log_temp_files = 4MB
shared_preload_libraries = 'pg_stat_statements'
```

Per-table settings applied by migration `2027_01_10_000005` (idempotent, reversible):

* Big tables (orders, order_items, results, samples, invoices, payments, appointments, reports, report_items, journal entries and lines, stock_batches, patients, notifications, invoice_items): `autovacuum_vacuum_scale_factor = 0.02`, `autovacuum_analyze_scale_factor = 0.01`, `autovacuum_vacuum_insert_scale_factor = 0.05`. The default 20 % means a 4M-row table is vacuumed after 800,000 dead rows; 2 % is 80,000.
* Tiny, constantly updated tables (`number_sequences`, `jobs`, `sessions`, `cache`, `cache_locks`, `daily_*_stats`, `cashier_shifts`): threshold-based autovacuum (a few dozen dead rows triggers it) because a percentage of 50 rows is nothing. `number_sequences` has `fillfactor = 50` so updates stay on the page (HOT) and no index entry is written.
* Partitions of `audit_logs` and `stock_movements` use insert-driven autovacuum so the visibility map is set soon after loading (index-only scans).
* `STATISTICS 500` on skewed columns (status columns, `branch_id`, `company_id` on the big tables) and extended statistics (`dependencies`, `ndistinct`, `mcv`) on correlated column groups such as `(company_id, branch_id)`; before, the planner under-estimated `company + branch` by 2x.

Operating rules: keep `pg_stat_statements` on and look at it monthly; run `lab:db:health` daily (scheduled 06:30); `VACUUM (ANALYZE)` after a bulk import; `REINDEX ... CONCURRENTLY` only for measured bloat.

## 8. Backup, restore, and PITR

Logical (daily, small and simple, restore to any version):

```
pg_dump -Fc --no-owner -d pathlab -f /backup/pathlab-$(date +%F).dump
pg_restore -d pathlab_restore --no-owner --jobs=2 /backup/pathlab-2027-01-10.dump
```

Restore drill, monthly: create a scratch database `CREATE DATABASE restore_test TEMPLATE template0 ENCODING 'UTF8'`, `pg_restore`, then `php artisan lab:db:health` and `php artisan migrate:status` against it. Always restore into a new database first. `pg_dump` of a partitioned table includes its partitions; an archived (detached) partition is dumped as a separate table: `pg_dump -t audit_logs_2025`.

Physical with point-in-time recovery (recommended for the production box):

```
# postgresql.conf
wal_level = replica
archive_mode = on
archive_command = 'test ! -f /backup/wal/%f && cp %p /backup/wal/%f'    # or pgBackRest / WAL-G to object storage

# weekly base backup
pg_basebackup -D /backup/base/$(date +%F) -Ft -z -X none -P

# restore to a moment (for example, just before a bad import)
# 1. stop PostgreSQL, move the old data directory away, unpack the base backup into it
# 2. in postgresql.conf:   restore_command = 'cp /backup/wal/%f %p'
#                          recovery_target_time = '2027-01-10 14:55:00+05'
#                          recovery_target_action = 'promote'
# 3. touch $PGDATA/recovery.signal ; start PostgreSQL ; check ; the server promotes itself at the target
```

Targets: RPO 5 minutes (WAL archive), RTO under 1 hour for a database of this size (12 GB at 1M orders). Keep 4 weekly base backups and the WAL between them; test the recovery quarterly. Also back up `.env` (the encryption key and blind-index key: without them the encrypted patient columns cannot be read) and `storage/app` (uploaded files) separately.

## 9. Upgrade notes, PG18/19, and what we do not use

Upgrading: `pg_upgrade --link` (minutes) or dump/restore. The application was run end to end (migrations from scratch, the Schema, Performance, Tenancy and Audit suites, the load test) on PostgreSQL 16.15 and 19.0 with the same migrations and the same code. After a major upgrade run `ANALYZE` (pg_upgrade keeps planner statistics only from 18 on) and `php artisan lab:db:health`.

Differences seen between 16 and 19 on this schema: the same queries use the same indexes on both; the PG19 server used for the test had `jit` off while the PG16 one had it on (we recommend off everywhere); `EXPLAIN ANALYZE` on 19 prints fractional row counts (`rows=1.00`), which only matters if you parse plans.

What we do **not** use, so the schema runs on 16 and upwards unchanged:

* `uuidv7()` (PG18): ids are generated by the application (UUID v7 through `HasUuids`) and there is no database default.
* Virtual generated columns (PG18), `OLD`/`NEW` in `RETURNING` (PG18), temporal constraints `WITHOUT OVERLAPS` (PG18; the accounting period overlap guard is a trigger plus `btree_gist`), `NOT ENFORCED` constraints, and the asynchronous I/O subsystem: none is required, and none is assumed in the tuning above.
* B-tree skip scan (PG18): we do not rely on it. Every index starts with the columns the query filters by equality (`company_id`, then `branch_id`), so the plans are the same on 16.
* `MERGE ... RETURNING` and `JSON_TABLE` (PG17), built-in OAuth authentication (PG18): not used.
* Logical replication and extensions beyond `pg_trgm` and `btree_gist`.
* Partitioning features newer than PG 12 (default partition, `DETACH`, indexes created on the parent) and extended statistics beyond the `dependencies`, `ndistinct` and `mcv` kinds (PG 12).

## 10. Load test and performance report

### How to reproduce

```
createdb perf -T template0 -E UTF8 ; DB_DATABASE=perf php artisan migrate --force
DB_DATABASE=perf php artisan lab:load-seed --scale=1 --yes        # --scale=0.3 for a 20 minute run
DB_DATABASE=perf LAB_LOAD=1 LAB_PERF_EXPLAIN=1 LAB_PERF_REPORT=report.md vendor/bin/phpunit --filter LoadBudgetTest
```

`lab:load-seed` is off by default (never part of `db:seed`, refuses to run in production). It generates 3 companies, 10 branches, 63 users and a 540 day history using set-based SQL with real encryption and blind indexes for patients, then `RefreshDailyStats`, `VACUUM ANALYZE`. `LoadBudgetTest` is skipped unless `LAB_LOAD=1` and the load data exist; `LAB_PERF_EXPLAIN=1` writes `EXPLAIN (ANALYZE, BUFFERS)` for every statement slower than 2 ms to `storage/perf/explain/`. **Never run the other test suites against the load database**: several of them `TRUNCATE`.

### Data volume and seeding time

PostgreSQL 16.15, scale 1.0, machine shared with other jobs (load average 10 to 26 on 4 cores): **47.1 minutes**, database size 11 GB (12 GB after the new indexes).

| Table | Rows |
|---|---:|
| companies / branches / users | 3 / 10 / 63 |
| patients | 200,000 |
| orders | 1,000,000 |
| order_items | 3,785,656 |
| results | 4,207,856 |
| samples | 970,295 |
| invoices | 1,000,000 |
| payments | 860,118 |
| reports | 965,227 |
| accounting_journal_entries / lines | 970,295 / 1,940,590 |
| audit_logs | 2,000,000 |
| notifications | 500,000 |
| appointments | 299,979 |
| stock_movements | 1,000,000 |

Stage seconds (PG16, full scale): masters 6, patients 58 (real encryption and HMAC in PHP), orders 182, order items 178, results 719, samples 112, invoices 250, payments 154, reports 302, journal 435, audit 152, notifications 36, appointments 58, stock 39, dashboard summaries for 540 days 127, `VACUUM ANALYZE` 14.
PostgreSQL 19.0, scale 0.3 (300k orders, 1.1M order items, 1.3M results, 600k audit rows): **7.0 minutes** on a quieter machine, 3.9 GB.
Largest tables with their indexes at full scale: results 2.3 GB (1.3 GB of it indexes), order_items 1.4 GB, journal lines 1.4 GB, reports 0.8 GB, invoices 0.8 GB, audit_logs 2026 partition 0.7 GB.

### Budgets and results

Every budget is p95 over 20 authenticated HTTP requests through the whole Laravel stack (middleware, policy, query, serialisation), after one warm-up request, on PostgreSQL with server defaults for memory (`shared_buffers` 128 MB). The query count of each path is asserted too (N+1 guard).

| Path | Budget p95 ms | Before p95 ms (1M orders) | After p95 ms (1M orders, PG16) | After p95 ms (300k orders, PG19) | Queries |
|---|---:|---:|---:|---:|---:|
| patient search: phone (blind index) | 150 | 6 (SQL only) | 20.1 | 26.8 | 6 |
| patient search: CNIC (blind index) | 150 | 3 (SQL only) | 20.9 | 18.8 | 6 |
| patient search: MRN | 150 | 119 (SQL only) | 19.0 | 15.9 | 5 |
| patient search: full name (trigram) | 150 | 103 (SQL only) | 104.6 | 73.3 | 7 |
| patient search: 3-letter fragment | 150 | 72 (SQL only) | 83.4 | 37.8 | 5 |
| orders list: default page 1 | 150 | 10,874 (SQL only) | 104.1 | 103.2 | 3 |
| orders list: status + date range | 150 | 11,051 (SQL only) | 45.1 | 28.2 | 3 |
| orders list: open orders | 150 | 10,531 (SQL only) | 20.8 | 16.8 | 3 |
| orders list: one patient | 150 | 1,976 (SQL only) | 19.2 | 16.2 | 3 |
| orders list: page 300 | 250 | not measured | 191.8 | 185.0 | 3 |
| orders list: cursor (keyset) page 2 | 150 | not measured | 21.5 | 18.5 | 2 |
| worklist: default | 150 | 7,916 | 95.5 | 72.2 | 5 |
| worklist: to verify | 150 | 89.0 | 59.1 | 27.6 | 5 |
| worklist: department + to enter | 150 | 1,920 | 56.7 | 33.6 | 6 |
| result sheet load | 150 | 87.9 | 47.8 | 38.0 | 13 |
| order detail | 150 | 210.0 | 27.7 | 25.6 | 10 |
| invoice list | 150 | 737.4 | 63.4 | 57.9 | 3 |
| invoice detail | 150 | 28.6 | 20.0 | 19.7 | 7 |
| reports list | 150 | 1,748 | 34.4 | 30.6 | 5 |
| report data (show) | 150 | 51.7 | 48.3 | 33.0 | 10 |
| dashboard (summary tables) | 350 | 3,261 | 253.6 | 103.7 | 7 |
| dashboard 30-day range | 350 | 2,967 | 257.9 | 130.8 | 7 |
| trial balance (6 months) | 250 | 701.1 | 162.3 | 70.0 | 2 |
| income statement (6 months) | 250 | 88.6 | 47.2 | 29.6 | 2 |
| balance sheet | 250 | 641.0 | 141.6 | 59.0 | 3 |
| account statement / ledger (1 account, 1 month) | 250 | 308.5 | 143.7 | 125.5 | 5 |
| journal entries list | 150 | 64.7 | 35.4 | 36.6 | 4 |
| appointment calendar (day) | 150 | 132.2 | 43.9 | 51.0 | 6 |
| stock levels | 150 | 30.3 | 22.4 | 16.9 | 4 |
| stock batches | 150 | 42.8 | 21.5 | 19.4 | 6 |
| stock movements | 150 | 280.7 | 44.8 | 25.0 | 4 |
| stock alerts (reorder / expiry) | 150 | 29.8 | 13.8 | 13.8 | 4 |
| notifications: unread count (polled every 20-30 s) | 60 | 15.1 | 8.1 | 4.5 | 2 |
| notifications: inbox | 150 | 24.4 | 10.6 | 6.2 | 3 |
| audit: history of one record | 100 | 3.9 | 4.7 | 4.0 | 1 |
| audit: company timeline page 1 | 100 | 3.1 | 7.9 | 6.6 | 1 |
| audit: one user, last 30 days | 100 | 4.5 | 4.1 | 5.5 | 1 |

"Before" for the patient search and orders rows is the SQL execution time taken from `EXPLAIN (ANALYZE)` (the HTTP run of those paths was stopped, the orders list needed 10 to 14.5 s per request); every other "before" is the HTTP p95 of 5 requests. All "after" budgets are asserted by `LoadBudgetTest` (passes on both servers).

### Notes on the numbers

* The machine was shared with other jobs the whole time (load average 10 to 26 on 4 cores during the baseline). Wall-clock times are therefore pessimistic and noisy; the "before" figures are the more inflated ones. The ratios and the `EXPLAIN (ANALYZE, BUFFERS)` row and buffer counts are the reliable evidence; the plans are stored by the test run.
* "Before" is the same data and the same test with only migration `2027_01_10_000001` applied (no new indexes, original controllers) with 5 requests per path. "After" is 20 requests per path with all migrations and the code changes.
* The orders list "before" is the DB time of the two statements measured by `EXPLAIN ANALYZE` (10.9 s page one), because the HTTP run of 5 requests per path was stopped after the first minutes; the HTTP figure was 10 to 14.5 s per page.
* Root causes found by the profile: correlated subqueries without `company_id` (orders list), a count over a 5-table join of 3.8M rows (worklist, 9 s), an `OR EXISTS` that forced a hash join of every order (worklist), `lower(mrn) =` without a matching index, sorts of 430k journal lines spilled to disk (trial balance), no index for `ORDER BY created_at DESC` on invoices and `generated_at DESC` on reports, `order_items` joined without `company_id` (dashboard top referrers, 1.1 s), and 66 foreign keys without an index.

### Still slow or deliberately limited

* Deep offset pages (`?page=300`) cost about 200 ms. Use `?cursor=` for walking a list.
* Dashboard at 1M orders: about 255 ms (live dues counters read 120k outstanding invoices twice; top referrers is a 30-day aggregate of order items). Budget 350 ms; it is polled rarely and the summary-table part is 1 ms. The next step if it matters is a `daily_referrer_stats` summary table.
* Trial balance and balance sheet at 2M journal lines: about 160 ms for six months on all branches. They read every posted line up to the report date. A monthly `account_balances` roll-up table would make them constant time; not needed yet at this size.
* Account statement with a running balance (about 145 ms): the window function sorts the month's lines; fine below a few thousand lines per account-month.
* Patient fuzzy name search about 105 ms p95 (trigram candidates are ranked by similarity); phone, CNIC and MRN are 20 to 25 ms including the whole HTTP stack.
* The journal rows written by the load seeder bypass the accounting guard triggers (the seeder disables them inside one transaction), so the hash chain of the seeded data cannot be verified; do not use a load database to test chain verification.

## 11. Operating commands

| Command | Purpose |
|---|---|
| `php artisan lab:load-seed --scale=1 --yes` | build the load data set (never in production) |
| `php artisan lab:partitions:maintain [--years-ahead=2]` | create future partitions of `audit_logs` and `stock_movements`; weekly in the scheduler |
| `php artisan lab:partitions:archive audit_logs [--keep-years=8] [--export] [--drop --i-accept-data-loss] [--execute]` | retention; dry run unless `--execute` |
| `php artisan lab:db:health [--json]` | partitions, long transactions, dead tuples, cache hit ratio, foreign keys without an index, unused indexes; daily in the scheduler; exit 1 on ACTION |
| `LAB_LOAD=1 vendor/bin/phpunit --filter LoadBudgetTest` | budgets against the load database |
| `vendor/bin/phpunit tests/Feature/Performance tests/Feature/Schema` | N+1 guard, concurrency scenarios (parallel processes), foreign-key index rule, partition maintenance |

SQL helpers created by the migrations: `lab_ensure_year_partition(regclass, int)`, `lab_maintain_partitions(int)`, `lab_partition_key(regclass)`, view `lab_partitions`, `lab_fk_gaps()` (empty means every foreign key is indexed).
