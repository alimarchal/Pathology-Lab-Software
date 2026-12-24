# Installing Pathology Lab ERP

A guided installer takes a fresh copy of the code to a working laboratory system: database, tables, catalog, company, owner,
logo and settings. You can use it in the browser (`/install`) or in the terminal (`php artisan lab:install`). Both run the
same checks and the same tasks, and both stop for good (the web installer returns 404) once the system is installed.

## The shortest path

```bash
git clone <repository-url> pathlab && cd pathlab
bash bin/install.sh            # Windows PowerShell: .\bin\install.ps1
php artisan serve              # local try-out; on a real server point nginx/Apache at public/
```

Then open the address printed by the script (`http://127.0.0.1:8000/install`) and enter the **install key** it printed.

`bin/install.sh` is safe to run again at any time. It never touches the database and starts nothing unless you pass `--serve`.
It does this for you:

1. runs `composer install` (if `vendor/` is missing);
2. builds the web pages with `npm ci && npm run build` (if `public/build` is missing and Node.js is installed; otherwise it tells you
   exactly what to install, or to build on any computer and copy `public/build`);
3. creates `.env` from `.env.example` with a generated `APP_KEY`, creates the storage folders, creates the `public/storage` link and
   creates the install key.

Doing it by hand is just `composer install --no-dev`, `npm ci && npm run build`, `php artisan lab:install --web`.
(`composer run install-app` is the same as the last command.) Creating `.env` and `APP_KEY` also happens automatically the
first time the application starts, so even `composer install` followed by opening `/install` works.

If `public/build` is missing, `/install` still opens: it shows a small plain page that names the one command to run
(`npm install && npm run build`). If `vendor/` is missing, the front controller shows the same kind of page.

## What you need

| Need | Detail |
|---|---|
| PHP | 8.3 or newer with `pdo_pgsql`, `mbstring`, `intl`, `openssl`, `fileinfo`, `gd` or `imagick`, `zip`, `bcmath`, `ctype`, `json`, `curl`, `xml` |
| PostgreSQL | 16 or newer (18 or 19 recommended). The database must be **UTF8**. The user needs `CREATE` on schema `public`; with the `CREATEDB` privilege the installer can create the database for you |
| PHP limits | `memory_limit` 256M, `upload_max_filesize` 20M, `post_max_size` larger than that (warnings only) |
| Node.js | 20 or newer, only on the machine that builds `public/build` |
| Web server | any that serves `public/`. HTTPS is strongly recommended before real patient data goes in |
| A queue worker and cron | see "After installation" |

## The install key (takeover protection)

A brand-new server has no administrator, so anyone who finds `/install` first could take it over. To prevent that the installer
asks for a one-time key on the first step.

* It is generated automatically into `storage/app/install-key.txt` (readable by the server user only).
* Show it with `php artisan lab:install-key` (`--regenerate` makes a new one). `bin/install.sh` and `lab:install --web` print it.
* Under `php artisan serve` (or `php -S`) it is also printed in the terminal that runs the server whenever `/install` is opened.
* It is **not** required when `APP_ENV=local` (development) or when `INSTALL_OPEN=true` is set in the environment.
* It is deleted when the installation finishes. Wrong guesses are slowed down and rate limited (8 per minute).

A freshly created `.env` always has `APP_ENV=production`, so a server on the internet is never accidentally in "open" mode. On your own
laptop set `APP_ENV=local` in `.env` if you do not want to type the key.

## The web wizard, step by step

Every step has **Back** and **Next**, progress is saved on the server (closing the page or a crash resumes where you stopped), and
every step can be repeated safely. English and Urdu (right-to-left) are available from the header.

1. **Welcome**: language, install key, a checklist of what to have ready.
2. **Terms and Conditions**: read the terms and the patient-data responsibility notice, type your name and tick *I accept*. The version,
   a hash of the text, your name, time and network address are stored in the database (`install_acceptances`) and in `installed.json`.
   The text in `config/terms.php` is a **template**: the vendor must replace it with legal text reviewed by a lawyer.
3. **Requirements**: one line per check (PHP, every extension, limits, writable folders, `.env`, `APP_KEY`, `public/build`, symlinks,
   disk space, APP_URL, HTTPS, PostgreSQL driver, timezone). Green is fine, amber is advice, red blocks *Next*. Where the installer can
   repair something it shows a **Fix automatically** button (create folders, fix permissions, create `.env`, generate `APP_KEY`, create the
   storage link, set `APP_URL` to the address in your browser). Where it cannot, it shows a copyable command. **Check again** re-runs everything.
4. **Database**: host, port, database, user, password (defaults `127.0.0.1`, `5432`, `pathlab`, `lab`). **Test connection** reports the server
   version, UTF8, privileges and the extensions `pg_trgm` and `btree_gist`, and offers **Create the database for me** when the user may.
   `.env` is written only after a successful test; the password is never displayed again.
5. **Install**: runs one task per request so web time limits cannot kill it, with a live list and timings: extensions, migrations, permission
   list, analyzer machine library, record of the terms, storage folders and the `public/storage` symbolic link (created or repaired
   automatically), then a verification block (tables, constraints, indexes, partitions, audit trigger, query speed, `lab:db:health`, storage,
   PDF and QR test renders). A failure shows the exact error and **Retry**; nothing is left half installed. A tick-box offers demo data
   (development machines only, `APP_ENV=local`).
6. **Company and owner**: laboratory name, contact details, country, timezone, currency, tax number, first branch, and the owner account
   (password strength meter, same rules as the application). It creates the company with the standard onboarding (roles, chart of accounts,
   accounting period, branding defaults) and then loads the test catalog, reference ranges, packages and report templates.
7. **Branding** (skippable): logo (PNG, JPG or WebP up to 4 MB; SVG is rejected because it can carry scripts), report header and footer text,
   accent colour and layout (Classic, Modern, Compact) with a live preview. Everything can be changed later in Settings.
8. **Integrations** (all skippable, default off): file storage (local or S3), e-mail (log or SMTP), WhatsApp Cloud API, AI interpretation.
   Secrets go into `.env` only, never into the database or the logs.
9. **Finish**: summary, then final checks, production settings, config/route/view caches (default on in production) and the lock file.
   The last page has **Open the sign-in page**, **Print installation summary** and **Export settings (no secrets)**.

### After installation

* Queue worker (supervisor or systemd): `php artisan queue:work --tries=3 --max-time=3600`
* Cron: `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`
* Back up the database every night and keep a safe copy of `.env`, above all `APP_KEY` (encrypted patient data cannot be read without it).
* Analyzer machines: `php artisan analyzer:listen` under supervisor (see `docs/analyzers.md`).
* Every reference range must be signed off by a pathologist before clinical use.

## The terminal installer

```bash
php artisan lab:install                  # interactive, the same eight steps with questions
php artisan lab:install --check          # only the requirements and database checks; changes nothing
php artisan lab:install --web            # prepare .env, APP_KEY and the key, print the /install address
php artisan lab:install-key              # show the install key
```

Scripted, no questions (every option can also be an environment variable `LAB_INSTALL_<OPTION>`; prefer the environment for passwords
because command lines are visible to other users):

```bash
LAB_INSTALL_DB_PASSWORD='secret' LAB_INSTALL_OWNER_PASSWORD='Str0ng-Passw0rd!' \
php artisan lab:install --no-interaction --accept-terms --accepted-by="Dr Jane Doe" \
  --db-host=127.0.0.1 --db-port=5432 --db-name=pathlab --db-user=lab --create-db \
  --company="Alpha Diagnostic Laboratory" --phone="+92 21 3456789" --email=info@alpha.example \
  --address="12 Clifton Road" --city=Karachi --owner-name="Dr Jane Doe" \
  --owner-email=jane@alpha.example --owner-phone=0300-1234567
```

Optional: `--legal-name`, `--short-code`, `--ntn`, `--country=PK`, `--timezone=Asia/Karachi`, `--currency=PKR`, `--branch-name`, `--branch-code`,
`--logo=/path/logo.png`, `--accent='#0B5FA5'`, `--preset=classic|modern|compact`, `--no-optimize`, `--demo` (APP_ENV=local only).
Terms must be accepted explicitly with `--accept-terms`. If a run stops, run the same command again: it resumes.

## Shared hosting, Docker and other setups

* **Shared hosting (cPanel and similar):** point the domain's document root at `public/`. Build `public/build` on your own computer and upload it
  if the host has no Node.js. Create an empty PostgreSQL database and user in the host's panel, then use the wizard. If the host disables
  `symlink()`, the installer shows a warning and the fix: run `php artisan storage:link` over SSH, ask the host to enable `symlink()`, or serve
  `storage/app/public` at `/storage` with a web-server alias (section "No symlinks" below).
* **Docker:** the image does not contain `.env`. Mount a persistent volume for `storage/app` (it holds `installed.json`; without it the
  installer would open again after every container rebuild) and mount or provide your `.env`. Set `RUN_MIGRATIONS=true` only on the web container.
  For fully unattended deployments run `php artisan lab:install --no-interaction ...` once, or set `INSTALL_OPEN=true` and use the browser on a
  private network.
* **Behind a proxy or load balancer:** make sure the proxy sends the real host and `X-Forwarded-Proto`; the requirements step warns when `APP_URL`
  does not match the address in your browser and offers a one-click fix.

### No symlinks

Serve the folder `storage/app/public` at the URL `/storage`. nginx: `location /storage/ { alias /var/www/pathlab/storage/app/public/; }`.
Apache: `Alias /storage /var/www/pathlab/storage/app/public` with `Require all granted` for that directory.

## Troubleshooting

| Symptom | Fix |
|---|---|
| Every page redirects to `/install` | The server is not installed yet (no `storage/app/installed.json`). Finish the wizard. |
| `/install` shows 404 | The server is already installed (see "Unlock and re-run"). |
| "That install key is not correct" | Run `php artisan lab:install-key` on the server, or read `storage/app/install-key.txt`. |
| The page says to run `npm install && npm run build` | `public/build` is missing. Run it on any computer and copy `public/build`. |
| The page says to run `composer install` | `vendor/` is missing. Run `composer install --no-dev`. |
| Database "is not UTF8" | Create the database with `CREATE DATABASE pathlab ENCODING 'UTF8' TEMPLATE template0;`. |
| "permission denied for schema public" | PostgreSQL 15+: `GRANT ALL ON SCHEMA public TO lab;` (or make `lab` the database owner). |
| Storage folders not writable | Press *Fix automatically*, or `chown -R www-data:www-data storage bootstrap/cache && chmod -R ug+rwX storage bootstrap/cache`. |
| A task failed during install | Read the message, fix the cause, press **Retry**. Nothing is half installed; Retry continues. |
| Logo does not show | `public/storage` link missing: `php artisan storage:link`. |
| Wizard stops for a second under `php artisan serve` | `artisan serve` restarts itself when `.env` changes; the wizard retries automatically. |

Logs: `storage/logs/laravel.log`. The installer never writes passwords or keys to logs.

## Unlock and re-run

Once `storage/app/installed.json` exists the web installer is gone (404) and `php artisan lab:install` refuses to run. To run it again
delete that file **by hand** on the server (`rm storage/app/installed.json`). This does not touch the database. Re-running against a database that
already has tables and a company is only sensible for a test machine: use an empty database (`php artisan migrate:fresh` empties it, destroying
all data) or a new database name.

Servers that were running before the installer existed need nothing: if the configured database already holds a company, the lock file is
written automatically the first time the application starts, and nobody is redirected.

## Move to a new server

1. **Old server:** put the application in maintenance mode (`php artisan down`) and dump the database:
   `pg_dump -Fc -h 127.0.0.1 -U lab pathlab > pathlab.dump`.
2. **Copy** `storage/app/` (patient files, reports, logos, the lock file `installed.json`) and `.env`. Keep `APP_KEY` identical: encrypted data
   cannot be read with a different key.
3. **New server:** get the code (`git clone`, then `composer install --no-dev` and `npm ci && npm run build`), put `.env` and `storage/app/` in
   place, edit the database host/user/password and `APP_URL` in `.env`, create the empty UTF8 database and restore it:
   `createdb -E UTF8 -T template0 pathlab && pg_restore -d pathlab --no-owner pathlab.dump`.
4. Check everything: `php artisan lab:install --check` (the same checker as the wizard's Requirements step, plus the database), then
   `php artisan migrate --force` (applies migrations newer than the dump, a no-op otherwise), `php artisan storage:link`,
   `php artisan optimize`, restart the queue worker and put the site back up (`php artisan up`).
5. The settings you chose during installation are in the **Export settings (no secrets)** file from the last installer page; it lists the
   non-secret choices so you can compare them on the new server. Secrets always stay in `.env`.

## Security notes

The installer only ever connects to the database host you typed, with a 4 second timeout. It never runs shell commands with typed values (it calls
Artisan directly), validates host/database/user names, writes `.env` atomically with mode 0640 and correct quoting, refuses SVG logos, re-encodes
uploaded pictures, uses CSRF protection and rate limits, keeps the wizard state (which never holds passwords or keys) in a 0600 file, and answers 404
for every `/install` URL after installation.

## Platform super admin

`php artisan migrate:fresh --seed` creates a platform super admin (no company; opens the Platform console and may enter any company, audited). Set `SEED_SUPERADMIN_EMAIL` / `SEED_SUPERADMIN_PASSWORD` (min 12 characters) in `.env` first. In `local` / `testing` the empty values fall back to `superadmin@lab.test` / `super-admin-demo-123` (printed after the seed; password change forced at first login). In production nothing is created without them: run `php artisan lab:superadmin` instead.
