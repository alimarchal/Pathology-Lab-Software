<!DOCTYPE html>
@php($urduFont = rescue(fn () => auth()->check() ? \App\Support\Fonts\UrduFonts::forUser(auth()->user()) : \App\Support\Fonts\UrduFonts::DEFAULT, \App\Support\Fonts\UrduFonts::DEFAULT, false))
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-urdu-font="{{ $urduFont }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csp-nonce" content="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    <title inertia>{{ config('app.name') }}</title>
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        (function () {
            try {
                var t = localStorage.getItem('theme');
                var dark = t ? t === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
                if (dark) document.documentElement.classList.add('dark');
                var l = localStorage.getItem('locale');
                if (l === 'ur') { document.documentElement.lang = 'ur'; document.documentElement.dir = 'rtl'; }
            } catch (e) {}
        })();
    </script>
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.tsx'])
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
