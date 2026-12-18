<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Install · Pathology Lab ERP</title>
    <style>
        body { font: 16px/1.55 -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif; background: #f5f5f7; color: #1d1d1f; margin: 0; }
        main { max-width: 680px; margin: 8vh auto; padding: 0 20px; }
        .card { background: #fff; border-radius: 16px; padding: 28px; box-shadow: 0 4px 16px rgb(0 0 0 / .07); }
        h1 { font-size: 26px; margin: 0 0 8px; }
        pre { background: #f5f5f7; padding: 14px; border-radius: 10px; overflow: auto; font-size: 14px; }
        code { background: #f5f5f7; padding: 2px 6px; border-radius: 6px; }
        a { color: #005ec2; }
        .muted { color: #6e6e73; font-size: 14px; }
    </style>
</head>
<body>
<main>
    <div class="card">
        <h1>One step before installation</h1>
        <p>The web pages of the installer have not been built yet (the folder <code>public/build</code> is missing). Run these two commands once in the project folder, then reload this page:</p>
        <pre>npm install
npm run build</pre>
        <p class="muted">Need Node.js? Download the LTS version from <b>nodejs.org</b> (version 20 or newer) on any computer, build there and copy the <code>public/build</code> folder to this server. The server itself does not need Node.</p>
        <p class="muted">Prefer the terminal? You can also install without the browser: <code>php artisan lab:install</code></p>
        @if ($boot['key_required'])
            <p class="muted">When the wizard opens it asks for a one-time install key. Show it with: <code>php artisan lab:install-key</code></p>
        @endif
    </div>
</main>
</body>
</html>
