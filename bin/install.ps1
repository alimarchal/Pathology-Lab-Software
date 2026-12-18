# Prepares a fresh git clone for the web installer (Windows PowerShell). Safe to run again; never touches the database.
#   powershell -ExecutionPolicy Bypass -File bin\install.ps1            prepare and print the install address and key
#   powershell -ExecutionPolicy Bypass -File bin\install.ps1 -Serve     then start the built-in server on http://127.0.0.1:8000
param([switch]$Serve)
$ErrorActionPreference = 'Stop'
Set-Location (Join-Path $PSScriptRoot '..')

function Has($c) { return [bool](Get-Command $c -ErrorAction SilentlyContinue) }

if (-not (Has 'php')) { throw 'PHP is not installed. Install PHP 8.3 or newer (https://windows.php.net/download, or: winget install PHP.PHP.8.3) and run this script again.' }
$ok = & php -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);'
if ($LASTEXITCODE -ne 0) { throw 'PHP 8.3 or newer is required.' }

if (-not (Test-Path 'vendor/autoload.php')) {
    if (-not (Has 'composer')) { throw 'Composer is not installed. Get it from https://getcomposer.org/download/ and run this script again.' }
    Write-Host '1/3  Installing PHP libraries (composer install)...' -ForegroundColor White
    & composer install --no-dev --optimize-autoloader --no-interaction
} else { Write-Host '1/3  PHP libraries already installed.' }

if (-not (Test-Path 'public/build/manifest.json')) {
    if (Has 'npm') {
        Write-Host '2/3  Building the web pages (npm ci; npm run build)...'
        if (Test-Path 'package-lock.json') { & npm ci --no-audit --no-fund } else { & npm install --no-audit --no-fund }
        & npm run build
    } else {
        Write-Warning '2/3  The web pages are not built and Node.js is not installed. Install Node.js 20+ LTS from https://nodejs.org and run this script again, or build on another computer and copy the folder public\build here.'
    }
} else { Write-Host '2/3  Web pages already built.' }

Write-Host '3/3  Preparing .env, APP_KEY, storage folders and the install key...'
& php artisan lab:install --web
try { & php artisan storage:link | Out-Null } catch { }

Write-Host ''
Write-Host 'Next: php artisan serve   then open http://127.0.0.1:8000/install   (or: php artisan lab:install in the terminal)'
if ($Serve) { & php artisan serve --host=127.0.0.1 --port=8000 }
