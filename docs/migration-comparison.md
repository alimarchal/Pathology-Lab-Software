# Original schema vs the current schema

The original app (Livewire, 20 migration files, bigint ids) had 17 lab tables. They are all kept in some form. The current schema has **179 tables** (189 with the yearly partitions of `audit_logs` and `stock_movements`) created by 73 raw-SQL PostgreSQL migrations, UUID v7 keys, and every tenant table carries `company_id` (and `branch_id` where it applies).

| Original table | Now | What changed |
|---|---|---|
| `patients` | `patients` + `households` | Company/branch scoped; phone, CNIC, name encrypted with blind-index search; many patients per phone; guardian and relation |
| `sample_details` | `orders`, `order_items`, `samples`, `sample_order_items` | The original had no link between patient, sample and result; now Patient -> Order -> Order items -> Sample -> Result |
| `results` | `results`, `result_amendments`, `result_conflicts`, `narrative_results` | Linked to the order line; draft -> entered -> verified -> approved; amendments kept; machine vs manual conflicts tracked |
| `departments` | `departments`, `department_workflow_settings` | Per company; workflow and revenue-account settings per department |
| `categories` | `test_categories` | Per company |
| `units` | `units`, `unit_conversions` | SI and conventional units with conversion |
| `tests` | `tests`, `test_aliases`, `test_consumables`, `packages`, `package_items` | One catalog (the original had two overlapping ones); aliases, packages, consumables, repeat-warning days |
| `test_titles` + `test_headings` + `test_parameters` | `test_parameters` (kind = heading or parameter, parent_id tree) | Two overlapping catalogs merged into one tree with CHECK constraints |
| `test_methods` | `methods` | Per company, shown on the report |
| `reference_ranges` | `reference_ranges` | Age/sex bands, no-overlap constraint, source and verification status, unit conversion |
| `interpretations` | `interpretations` | Kept |
| `print_notes` | `print_notes` | Kept |
| `comments` | `comments` | Kept |
| `users` + 2FA + tokens | `users`, `branch_user`, `personal_access_tokens`, `user_signatures`, `user_permission_denies` | Branch access, signatures, per-user permission denies on top of Spatie roles |

## New areas that did not exist before
- **Tenancy:** `companies`, `branches`, `branch_user`, `settings`, `number_sequences`, `branding_profiles`
- **Billing:** `invoices`, `invoice_items`, `payments`, `refunds`, `cashier_shifts`, `discounts`, `coupons`, `waivers`, `price_lists`
- **Referrers:** `referrers`, `referrer_commissions`, `commission_payouts`
- **Reports:** `reports`, `report_items`, `report_signers`, `report_templates`, `report_access_tokens`, `report_deliveries`
- **Accounting:** 13 `accounting_*` tables (double entry, periods, bank reconciliation, ledger hash chain) plus `finance_entries` and `finance_entry_payments` for the simple Money in / Money out screen
- **Appointments:** 9 `appointment*` tables (resources, schedules, blackouts, items, messages, status history, settings, day locks), with optional advance payments
- **WhatsApp:** 5 `whatsapp_*` tables
- **Analyzers:** `instruments`, `analyzer_*` (machine library of 447 models, profiles, maps, messages, images, review queue)
- **AI:** `ai_analyses`, `ai_analysis_runs`, `ai_analysis_findings`
- **Stock and quality:** `items`, `stock_batches`, `stock_movements`, `suppliers`, `purchase_orders`, `goods_receipts`, `qc_*`
- **Operations:** `home_collection_visits`, `collection_centres`, `sample_transfers`, `notifications`, `audit_logs`, `daily_*_stats`

Table counts verified on 2026-12-18 by running all migrations on an empty PostgreSQL 19.0 database (179 tables, 189 with the 10 seeded partitions, 73 migrations, 1,058 indexes, 619 foreign keys).
