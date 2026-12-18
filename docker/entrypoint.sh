#!/bin/sh
set -e
cd /var/www/html
# Only the web container migrates and warms caches (RUN_MIGRATIONS=true); workers just start.
if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
  php artisan migrate --force
  php artisan config:cache && php artisan route:cache && php artisan view:cache
  php artisan storage:link 2>/dev/null || true
fi
exec "$@"
