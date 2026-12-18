# Pathology Lab Software

Multi-company, multi-branch laboratory information system (LIS) for pathology labs: registration, orders and billing, sample tracking
(including branch-to-branch transfers), result entry with verification and approval, reports (PDF, QR verification, patient portal, WhatsApp),
appointments with advance payments, analyzer interfaces, inventory, accounting and an optional AI decision-support module.

Stack: Laravel 13, PHP 8.3+, PostgreSQL 16+ (required), Inertia + React + TypeScript, Vite, Spatie Permission (teams = company), Spatie QueryBuilder.

## Principles

* Tenant isolation is a global scope plus trait and fails closed; every table carries `company_id` with composite foreign keys.
* UUID v7 primary keys, document numbers from the locked `number_sequences` table, multi-table writes inside `DB::transaction`.
* Thin controllers, service/action classes, FormRequests, Policies bound to permissions; every index endpoint has an explicit allow-list of filters, sorts and includes.
* Append-only audit log; patient data is never written to logs or notification payloads.

## Quick start (development)

```
cp .env.example .env
composer install && npm ci
php artisan key:generate
createdb -E UTF8 -T template0 pathlab        # PostgreSQL, user/password as in .env
php artisan migrate
npm run dev &  php artisan serve
php artisan queue:work                         # optional locally, QUEUE_CONNECTION=database
```

## Tests

```
php artisan test                               # needs a PostgreSQL test database (see phpunit.xml)
vendor/bin/pint --dirty                        # code style
```

Tests run on PostgreSQL 16 and 19 and never call external services (HTTP is faked).

## Deploying

See [docs/deploy.md](docs/deploy.md) (2 vCPU / 2 GB server, Docker Compose or nginx + PHP-FPM, queue worker, scheduler, analyzer listener, backups, `.env` reference).
`Dockerfile` and `docker-compose.yml` are in the repository root.

## More documentation

* [Analyzer interfaces](docs/analyzers.md), [WhatsApp setup](docs/whatsapp-setup.md), [AI analysis](docs/ai-analysis.md)
* [Security reviews](docs/security), [API](docs/api), [design decisions](docs/superpowers/specs)

## Useful commands

| Command | Purpose |
|---|---|
| `lab:upgrade-roles [--company=] [--dry-run]` | add new stock permissions to untouched default roles |
| `lab:seed-catalog` | load the test catalogue |
| `lab:storage:migrate local s3` | move files between disks |
| `analyzer:listen`, `analyzer:watch` | instrument listeners |
| `whatsapp:check` | verify WhatsApp configuration |
| `lab:notify-reminders`, `appointments:send-reminders` | scheduled reminders |

## License

Open source; see the repository for terms.
