<p>Dear doctor,</p>
<p>@if ($amended)An amended report @else A report @endif for order <strong>{{ $orderNo }}</strong>, one of the patients you referred to {{ $lab }}, is ready.</p>
<p>Sign in to the doctor portal to download it:<br><a href="{{ $url }}">{{ $url }}</a></p>
<p>For privacy this message carries no patient details. If you did not expect it, please ignore it.</p>
<p>{{ $lab }}</p>
