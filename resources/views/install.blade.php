<!DOCTYPE html>
<html lang="{{ $boot['locale'] === 'ur' ? 'ur' : 'en' }}" dir="{{ $boot['locale'] === 'ur' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csp-nonce" content="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    <title>Install · Pathology Lab ERP</title>
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        (function () {
            try {
                var t = localStorage.getItem('theme');
                var dark = t ? t === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
                if (dark) document.documentElement.classList.add('dark');
            } catch (e) {}
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/installer.tsx'])
</head>
<body>
    <div id="installer-root"></div>
    <noscript><p style="padding:24px;font-family:system-ui">The installer needs JavaScript. Please enable it in your browser.</p></noscript>
    <script type="application/json" id="installer-boot">@json($boot)</script>
</body>
</html>
