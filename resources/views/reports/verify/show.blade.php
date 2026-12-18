@extends('reports.verify.layout')
@section('title', 'Report verification')
@section('content')
    @php
        $labels = ['valid' => ['Valid report', 'ok'], 'amended' => ['Amended - newer version issued', 'warn'], 'revoked' => ['Revoked', 'bad'], 'expired' => ['Link expired', 'warn']];
        [$label, $class] = $labels[$info['state']];
    @endphp
    <div class="badge {{ $class }}">{{ $label }}</div>
    <h1>{{ $info['lab'] }}</h1>
    <dl>
        <dt>Report number</dt><dd>{{ $info['report_no'] }}@if ($info['version'] > 1) (version {{ $info['version'] }})@endif</dd>
        <dt>Report date</dt><dd>{{ $info['date'] ?? '-' }}</dd>
        <dt>Status</dt><dd>{{ $label }}</dd>
    </dl>

    @if ($info['state'] === 'amended')
        <p class="note">This version has been replaced by a corrected report. Please ask the laboratory for the current version.</p>
    @elseif ($info['state'] === 'revoked')
        <p class="note">This report was withdrawn by the laboratory and must not be relied upon.</p>
    @endif

    @if ($unlocked && $details)
        <hr>
        <h2>{{ $details['patient'] }}</h2>
        <ul>@foreach ($details['tests'] as $t)<li>{{ $t }}</li>@endforeach</ul>
        @if (! empty($details['bundle']))
            <h2>All reports of this visit</h2>
            <ul>@foreach ($details['bundle'] as $b)<li>{{ $b['report_no'] }}@if ($b['label']) - {{ $b['label'] }}@endif @if ($b['pages'])({{ $b['pages'] }} p)@endif
                <a class="btn" href="{{ $b['current'] ? route('reports.v.pdf', $key) : route('reports.v.pdf.sibling', [$key, $b['id']]) }}">Open PDF</a></li>@endforeach</ul>
        @else
            <p><a class="btn" href="{{ route('reports.v.pdf', $key) }}">Open PDF report</a></p>
        @endif
    @elseif ($canUnlock)
        <hr>
        <h2>View your report</h2>
        <p>To open the full report, confirm who you are.</p>
        @if ($locked || $error === 'locked')
            <p class="error">Too many wrong attempts. Please try again in 15 minutes or ask the laboratory.</p>
        @else
            @if ($error === 'expired')<p class="error">This page was open for too long. Please enter the details again.</p>@endif
            @if ($error === 'mismatch')<p class="error">The details did not match. Please check and try again.</p>@endif
            <form method="post" action="{{ route('reports.v.unlock', $key) }}" autocomplete="off">
                @csrf
                @if ($needsDob)
                    <label for="dob">Patient date of birth (DD-MM-YYYY)</label>
                    <input id="dob" name="dob" type="text" inputmode="numeric" placeholder="17-05-1990" required maxlength="20">
                @endif
                @if ($needsPin)
                    <label for="pin">PIN given by the laboratory</label>
                    <input id="pin" name="pin" type="password" inputmode="numeric" required maxlength="12">
                @endif
                <button type="submit" class="btn">Open report</button>
            </form>
        @endif
    @endif
@endsection
