#!/usr/bin/env bash
# Prepares a fresh git clone for the web installer. Safe to run again at any time; it never touches the database and starts nothing.
#   bash bin/install.sh            composer install + .env + APP_KEY + assets, then prints the install address and key
#   bash bin/install.sh --serve    the same, then starts the built-in PHP server on http://127.0.0.1:8000 (Ctrl+C stops it)
set -euo pipefail
cd "$(dirname "$0")/.."

say()  { printf '\033[1m%s\033[0m\n' "$*"; }
warn() { printf '\033[33m%s\033[0m\n' "$*"; }
die()  { printf '\033[31m%s\033[0m\n' "$*" >&2; exit 1; }

command -v php >/dev/null 2>&1 || die "PHP is not installed. You need PHP 8.3 or newer (Ubuntu/Debian: sudo apt install php8.3-cli php8.3-pgsql php8.3-mbstring php8.3-xml php8.3-zip php8.3-gd php8.3-intl php8.3-bcmath php8.3-curl; macOS: brew install php; Windows: use bin\\install.ps1)."
php -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' || die "PHP $(php -r 'echo PHP_VERSION;') is too old. PHP 8.3 or newer is required."

if [ ! -f vendor/autoload.php ]; then
  command -v composer >/dev/null 2>&1 || die "Composer is not installed. Get it from https://getcomposer.org/download/ (one command), then run this script again."
  say "1/3  Installing PHP libraries (composer install)…"
  composer install --no-dev --optimize-autoloader --no-interaction
else
  say "1/3  PHP libraries already installed."
fi

if [ ! -f public/build/manifest.json ]; then
  if command -v npm >/dev/null 2>&1; then
    say "2/3  Building the web pages (npm ci && npm run build)…"
    if [ -f package-lock.json ]; then npm ci --no-audit --no-fund; else npm install --no-audit --no-fund; fi
    npm run build
  else
    warn "2/3  The web pages are not built and Node.js is not installed."
    warn "     Install Node.js 20 or newer from https://nodejs.org (LTS), then run this script again."
    warn "     Alternatively build on any computer (npm ci && npm run build) and copy the folder public/build to this server."
  fi
else
  say "2/3  Web pages already built."
fi

say "3/3  Preparing .env, APP_KEY, storage folders and the install key…"
php artisan lab:install --web
php artisan storage:link >/dev/null 2>&1 || true

echo
say "Next:"
echo "  • Local try-out:   php artisan serve      then open http://127.0.0.1:8000/install"
echo "  • Real server:     point nginx/Apache at the folder public/ and open https://your-domain/install"
echo "  • Prefer the terminal?   php artisan lab:install"

if [ "${1:-}" = "--serve" ]; then
  say "Starting http://127.0.0.1:8000 (Ctrl+C to stop)…"
  exec php artisan serve --host=127.0.0.1 --port=8000
fi
