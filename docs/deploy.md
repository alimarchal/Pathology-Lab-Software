# Deploying the Pathology LIS

Target: one small server (2 vCPU, 2 GB RAM, 20+ GB SSD), PostgreSQL 19 (primary target; 16 and 18 also supported) on the same host or a managed instance. PHP 8.3 or newer (the Docker image uses 8.4), Node 22 only to build the assets.

Status of these instructions: the application, its migrations and its test suite were developed against PostgreSQL 19.0 and 16.15. The `Dockerfile` and `docker-compose.yml` have **not** been built or run by the maintainers; treat Option A as a starting point and test it on a staging server first. Option B (nginx + PHP-FPM) follows the standard Laravel layout.
The application is PostgreSQL only (partitioned audit table, composite tenant foreign keys, triggers, jsonb).

## 1. Sizing for 2 vCPU / 2 GB

| Part | Setting |
|---|---|
| PHP-FPM | `pm = ondemand`, `pm.max_children = 6`, `memory_limit = 256M` (about 400 MB at peak) |
| PostgreSQL | `shared_buffers = 256MB`, `work_mem = 8MB`, `max_connections = 60`, `effective_cache_size = 768MB` |
| Queue worker | one process, `--memory=200` (restarts itself above 200 MB) |
| Analyzer listener | one process, constant memory |
| Add 1 GB swap | protects against a rare spike |

Everything runs with `QUEUE_CONNECTION=database` and `CACHE_STORE=database`: no Redis is needed. Use Redis only when you outgrow one box.

## 2. Option A: Docker Compose

```
cp .env.example .env          # fill placeholders, see section 6
php artisan key:generate --show   # or: docker compose run --rm app php artisan key:generate --show ; paste into APP_KEY
docker compose up -d --build
```

Services: `app` (nginx + php-fpm, runs migrations at start, port 8080 behind your TLS proxy), `queue`, `scheduler`, `postgres`.
Optional profiles: `docker compose --profile analyzer up -d` (TCP instrument listener, publish the instrument ports in `docker-compose.yml`) and
`--profile realtime` (Reverb, see section 7). In `.env` set `DB_HOST=postgres`, and the same `DB_PASSWORD` the postgres container uses.
First company and platform admin: there is no sign-up screen; create them once from the command line as described in [guides/going-live.md](guides/going-live.md) (`docker compose exec app php artisan tinker`), then load the catalog with `php artisan lab:seed-catalog <company-id>`.
After a release: `docker compose up -d --build` (migrations run on the `app` container start; workers restart with the new image).

## 3. Option B: bare metal (Ubuntu/Debian)

```
apt install nginx php8.4-fpm php8.4-{pgsql,mbstring,xml,zip,gd,intl,bcmath,curl} postgresql supervisor git unzip nodejs npm composer
git clone <repo> /var/www/pathlab && cd /var/www/pathlab
composer install --no-dev --optimize-autoloader
npm ci && npm run build
cp .env.example .env && php artisan key:generate
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan storage:link
chown -R www-data:www-data storage bootstrap/cache
```

nginx (TLS terminated here or at a proxy):

```
server {
    listen 443 ssl http2;
    server_name lab.example.com;
    root /var/www/pathlab/public;
    index index.php;
    client_max_body_size 30M;
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ { fastcgi_pass unix:/run/php/php8.4-fpm.sock; include snippets/fastcgi-php.conf; }
    location ~ /\.(?!well-known) { deny all; }
}
```

Behind a proxy set `TRUSTED_PROXIES` to the proxy address only.

### Queue worker (supervisor) `/etc/supervisor/conf.d/pathlab-queue.conf`

```
[program:pathlab-queue]
command=php /var/www/pathlab/artisan queue:work --sleep=3 --tries=3 --max-time=3600 --memory=200
user=www-data
autostart=true
autorestart=true
stopwaitsecs=3600
```

### Scheduler (cron)

```
* * * * * www-data cd /var/www/pathlab && php artisan schedule:run >> /dev/null 2>&1
```

It runs the dashboard stats, reminders, appointment no-shows, notification pruning, pending-upload pruning, token pruning and the portal temporary-password purge.

### Analyzer listener (supervisor) `/etc/supervisor/conf.d/pathlab-analyzer.conf`

```
[program:pathlab-analyzer]
command=php /var/www/pathlab/artisan analyzer:listen
user=www-data
autorestart=true
[program:pathlab-analyzer-watch]
command=php /var/www/pathlab/artisan analyzer:watch
user=www-data
autorestart=true
```

Details, per-instrument allowed IPs and firewalling: `docs/analyzers.md`. Restart both after each deploy (`supervisorctl restart pathlab-analyzer:*`) and the queue (`php artisan queue:restart`).

## 4. Backups

Nightly, off the box:

```
pg_dump -Fc -h 127.0.0.1 -U lab pathlab > /backup/pathlab-$(date +%F).dump
```

Keep 14 dailies and 12 monthlies, test a restore monthly (`createdb -T template0 -E UTF8 restore_test && pg_restore -d restore_test file.dump`).
Files: with `FILESYSTEM_DISK=local` back up `storage/app` (reports, images, attachments); with S3 enable bucket versioning instead.
Also keep a copy of `.env` (in a password manager, not in git), above all `APP_KEY` (encrypted patient fields and portal temporary passwords cannot be read without it)
and `ACCOUNTING_LEDGER_HMAC_KEY` if used.

## 5. PostgreSQL 16 to 19 notes (19 is the primary target)

* Primary target: 19. Supported: 16 and newer, run by the maintainers on 16 and 19 (18 not run). Create databases `UTF8` (`createdb -E UTF8 -T template0 pathlab`).
* Upgrading a major version: `pg_dump` / `pg_restore` into the new cluster (or `pg_upgrade`), then `php artisan migrate --force` (no pending migrations expected) and `php artisan config:clear`.
* The app role must not own the database objects in production; revoke `TRUNCATE` on `audit_logs` from it.
* Do not restore a dump into a database whose encoding is not UTF8.

## 6. `.env` reference (placeholders only)

| Area | Keys |
|---|---|
| Core | `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`, `APP_URL`, `TRUSTED_PROXIES`, `LOG_LEVEL=warning` |
| Database | `DB_CONNECTION=pgsql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` |
| Session | `SESSION_DRIVER=database`, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, `SESSION_DOMAIN` |
| Queue and cache | `QUEUE_CONNECTION=database`, `CACHE_STORE=database` |
| Mail | `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` |
| S3 / files | `FILESYSTEM_DISK=s3`, `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_ENDPOINT`, `AWS_USE_PATH_STYLE_ENDPOINT`, `AWS_ROOT_PREFIX`, `AWS_SSE`. Existing files must be copied to the bucket before switching: see [guides/storage-s3.md](guides/storage-s3.md) |
| WhatsApp | `WHATSAPP_ENABLED`, `WHATSAPP_PROVIDER`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_BUSINESS_ACCOUNT_ID`, `WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_APP_SECRET`, `WHATSAPP_VERIFY_TOKEN`; check with `php artisan whatsapp:check`; steps in `docs/whatsapp-setup.md` and [guides/whatsapp.md](guides/whatsapp.md) |
| AI | `AI_ENABLED=false` by default; `ANTHROPIC_API_KEY`, `OPENAI_API_KEY`, `GEMINI_API_KEY`, `DEEPSEEK_API_KEY`, `AI_CUSTOM_BASE_URL`; see `docs/ai-analysis.md` |
| Reverb | `LAB_REALTIME`, `BROADCAST_CONNECTION`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` |
| Portal | `LAB_PORTAL_TEMP_PASSWORD_HOURS` (720), `LAB_PORTAL_IDLE_MINUTES` (15), `LAB_PORTAL_SECOND_CHECK_MAX`, `LAB_PORTAL_LOCK_MINUTES` |
| Analyzers | `ANALYZER_LISTEN_HOST`, `ANALYZER_LISTEN_ALLOW_ANY_IP=false`, `ANALYZER_LISTEN_MAX_CONNECTIONS` |
| Security | `LAB_CSP_MODE=enforce`, `LAB_CSP_CONNECT_SRC`, `LAB_CSP_IMG_SRC`, `LAB_HSTS=true`, `LAB_PASSWORD_MIN`, `LAB_API_RATE_LIMIT`, `ACCOUNTING_LEDGER_HMAC_KEY` (optional, keep outside the database), `APPOINTMENTS_PUBLIC_BOOKINGS_PER_PHONE_PER_HOUR`, `REPORTS_VERIFY_LIFETIME_ATTEMPTS` |
| Guides | [WhatsApp](guides/whatsapp.md), [S3 storage](guides/storage-s3.md), [AI](guides/ai-interpretation.md), [analyzers](guides/analyzers.md) |

Never commit `.env`. Every secret in `.env.example` is an empty placeholder.

## 7. Real-time notifications (optional)

Off by default: the bell polls every 25 s from stored (database) notifications, which are always written. To push instantly:

1. `composer require laravel/reverb pusher/pusher-php-server` and `php artisan reverb:install` (publishes the client config).
2. `.env`: `LAB_REALTIME=true`, `BROADCAST_CONNECTION=reverb`, the `REVERB_*` values (generate random id/key/secret yourself).
3. Run `php artisan reverb:start --host=0.0.0.0 --port=8081` under supervisor (or `--profile realtime` in Compose) and proxy `wss://` to it in nginx.
4. If Reverb is down, nothing breaks: the push is skipped and the bell falls back to polling.

## 8. Upgrading existing companies

After deploying a release that adds permissions: `php artisan migrate --force` (the role-upgrade migration adds new stock permissions to untouched
default roles only and never touches customised roles). Preview or repeat by hand: `php artisan lab:upgrade-roles --dry-run`.

## 9. Health checklist

`php artisan about`, `php artisan queue:failed`, `php artisan schedule:list`, `php artisan whatsapp:check --offline`, and a restore test of last night's dump.
