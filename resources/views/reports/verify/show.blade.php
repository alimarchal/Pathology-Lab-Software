@extends('reports.verify.layout')
@section('title', 'Report verification / رپورٹ کی تصدیق')
@section('content')
    @php
        $labels = ['valid' => ['valid', 'ok'], 'amended' => ['amended', 'warn'], 'revoked' => ['revoked', 'bad'], 'expired' => ['expired', 'warn']];
        [$label, $class] = $labels[$info['state']];
        $T = fn (string $k) => new \Illuminate\Support\HtmlString(\App\Support\Reports\VerifyText::both($k));
    @endphp
    <div class="badge {{ $class }}">{{ $T($label) }}</div>
    <h1>{{ $info['lab'] }}</h1>
    <dl>
        <dt>{{ $T('report_no') }}</dt><dd>{{ $info['report_no'] }}@if ($info['version'] > 1) ({{ $T('version') }} {{ $info['version'] }})@endif</dd>
        <dt>{{ $T('date') }}</dt><dd>{{ $info['date'] ?? '-' }}</dd>
        <dt>{{ $T('status') }}</dt><dd>{{ $T($label) }}</dd>
    </dl>

    @if ($info['state'] === 'amended')
        <p class="note">{{ $T('amended_note') }}</p>
    @elseif ($info['state'] === 'revoked')
        <p class="note">{{ $T('revoked_note') }}</p>
    @endif

    @if ($unlocked && $details)
        <hr>
        <h2>{{ $details['patient'] }}</h2>
        <ul>@foreach ($details['tests'] as $t)<li>{{ $t }}</li>@endforeach</ul>
        @if (! empty($details['bundle']))
            <h2>{{ $T('visit') }}</h2>
            <ul>@foreach ($details['bundle'] as $b)<li>{{ $b['report_no'] }}@if ($b['label']) - {{ $b['label'] }}@endif @if ($b['pages'])({{ $b['pages'] }} p)@endif
                <a class="btn" href="{{ $b['current'] ? route('reports.v.pdf', $key) : route('reports.v.pdf.sibling', [$key, $b['id']]) }}">{{ $T('open_pdf') }}</a></li>@endforeach</ul>
        @else
            <p><a class="btn" href="{{ route('reports.v.pdf', $key) }}">{{ $T('open_pdf_report') }}</a></p>
        @endif
    @elseif ($canUnlock)
        <hr>
        <h2>{{ $T('view') }}</h2>
        <p>{{ $T('confirm') }}</p>
        @if ($locked || $error === 'locked')
            <p class="error">{{ $T('too_many') }}</p>
        @else
            @if ($error === 'expired')<p class="error">{{ $T('too_long') }}</p>@endif
            @if ($error === 'mismatch')<p class="error">{{ $T('mismatch') }}</p>@endif
            <form method="post" action="{{ route('reports.v.unlock', $key) }}" autocomplete="off">
                @csrf
                @if ($needsDob)
                    <label for="dob">{{ $T('dob') }}</label>
                    <input id="dob" name="dob" type="text" inputmode="numeric" placeholder="17-05-1990" required maxlength="20">
                @endif
                @if ($needsPin)
                    <label for="pin">{{ $T('pin') }}</label>
                    <input id="pin" name="pin" type="password" inputmode="numeric" required maxlength="12">
                @endif
                <button type="submit" class="btn">{{ $T('open') }}</button>
            </form>
        @endif
    @endif
@endsection
