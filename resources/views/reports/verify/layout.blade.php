<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title', 'Report verification / رپورٹ کی تصدیق')</title>
    <link rel="stylesheet" href="{{ asset('css/verify.css') }}">
</head>
<body>
<main class="card">
    @yield('content')
    <p class="foot">{{ new \Illuminate\Support\HtmlString(\App\Support\Reports\VerifyText::both('foot')) }}</p>
</main>
</body>
</html>
