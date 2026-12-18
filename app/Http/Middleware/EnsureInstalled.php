<?php

namespace App\Http\Middleware;

use App\Support\Install\Installer;
use App\Support\Install\InstallState;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Installed: /install* does not exist (404). Not installed: only /install* and static assets are served, everything else goes to /install.
 * The installed path is one memoised boolean (InstallState), so it costs nothing per request.
 */
class EnsureInstalled
{
    public function handle(Request $request, Closure $next): Response
    {
        $install = $request->is('install', 'install/*');

        if (InstallState::isInstalled()) {
            if ($install) {
                abort(404);
            }

            return $next($request);
        }

        Installer::applyRuntime(); // file sessions/cache, database from .env: nothing here may need the database

        if ($install || $request->is('up', 'build/*', 'fonts/*', 'css/*', 'favicon.ico', 'robots.txt')) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['message' => 'This server is not installed yet.', 'install_url' => url('/install')], 503);
        }

        return redirect('/install');
    }
}
