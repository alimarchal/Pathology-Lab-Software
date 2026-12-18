# GitHub "About" proposal

Apply in the repository page: gear icon next to About. Website stays blank.

## Description (max 350 characters)

```
Multi-company, multi-branch laboratory information system (LIS) for pathology labs: orders, billing and insurance claims, results with approval, imaging reports, PDF reports with QR, WhatsApp, analyzers, double-entry accounting, optional AI decision support. Laravel 13, React 19, PostgreSQL. English and Urdu.
```

(Length: 310 characters.)

## Website

(leave blank)

## Topics (max 20, lowercase and hyphens)

```
laboratory-information-system
lis
pathology
laravel
php
react
inertiajs
typescript
postgresql
multi-tenant
healthcare
medical-laboratory
accounting
whatsapp-api
hl7
astm
urdu
rtl
tailwindcss
uuid-v7
```

20 topics. If you prefer fewer, drop `uuid-v7`, `tailwindcss` and `rtl` first.

## Before making the repository public

- A proprietary `LICENSE` file is now in the repository root and `composer.json` says `proprietary`.
- The raw competitor price list and scraped test-name list were moved to the git-ignored `docs/_private/`. Earlier commits on the development branch still contain them in history; if the repository is ever made public, rewrite history or publish from a fresh repository.
- Replace `config/terms.php` (installer terms) with lawyer-reviewed text.
- Do not claim certification, clinical validation or hardware compatibility in the repository description; the README states the real status.
- GitHub About and topics cannot be set from the Claude Code session (settings writes are blocked); paste them in the repository page: gear icon next to About.
