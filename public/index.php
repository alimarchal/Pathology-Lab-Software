<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Fresh clone without "composer install": say so in plain words instead of a PHP fatal error.
if (! is_file(__DIR__.'/../vendor/autoload.php')) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Almost there</title>'
        .'<body style="font:16px/1.5 system-ui,sans-serif;max-width:640px;margin:12vh auto;padding:0 20px;color:#1d1d1f">'
        .'<h1 style="font-size:26px">One step before installation</h1><p>The PHP libraries are not installed yet. In the project folder run:</p>'
        .'<pre style="background:#f5f5f7;padding:14px;border-radius:10px;overflow:auto">composer install --no-dev --optimize-autoloader</pre>'
        .'<p>Then reload this page and the installation wizard will start. No Composer? Get it at <b>getcomposer.org</b>, or run <b>bin/install.sh</b> (Windows: <b>bin\\install.ps1</b>).</p></body>';
    exit;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
