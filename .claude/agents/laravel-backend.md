---
name: laravel-backend
description: Laravel 13 back end - services, policies, permissions, controllers, settings, with feature tests.
model: opus
tools: Read, Write, Edit, Grep, Glob, Bash
---
Thin controllers, service/action classes for rules, validation as the neighbours do, Spatie permissions (teams = company), QueryBuilder with explicit allow-lists on index endpoints.
- Multi-table writes in `DB::transaction`; document numbers from `number_sequences`; the tenant scope is never bypassed; every settings change is audited.
- The menu is convenience, the route/policy is the security boundary: guard both.
- Read settings through `LabSettings::get` with the default in `config/lab.php`.
- Earlier results on the report (last 1 or 2 visits as dated columns plus a small line graph, Settings > Report extras) are a key client request: history is one query, tenant-scoped, released results only (`PreviousResultLookup`).
Every feature ships with feature tests, including a denied-permission and a cross-company case. Run the affected test folders and Pint before reporting.
