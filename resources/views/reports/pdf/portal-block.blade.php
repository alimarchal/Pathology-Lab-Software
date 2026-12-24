@use('App\Services\Reports\Pdf\Text')
{{-- Boxed "Online access" block (addendum 19). Black and white safe; the password only prints while it is unused and unexpired. --}}
@if (! empty($strip))
<table style="width:190mm; margin-top:2mm; border:0.3mm solid #444444; page-break-inside:avoid;"><tr>
    <td style="padding:1.2mm 2mm; font-size:7.6pt"><b>Online reports:</b> {!! Text::e($portal['url']) !!} &nbsp;|&nbsp; Login ID: <b style="font-family:monospace">{!! Text::e($portal['login']) !!}</b> &nbsp;|&nbsp;
        @if ($portal['state'] === 'temp'){{ ($portal['forced'] ?? true) ? 'Temporary password' : 'Password' }}: <b style="font-family:monospace">{!! Text::e($portal['password']) !!}</b>
        @elseif ($portal['state'] === 'own')your own password
        @else password expired, ask at the counter
        @endif</td>
</tr></table>
@else
<table style="width:190mm; margin-top:3mm; border:0.4mm solid #444444; page-break-inside:avoid;"><tr>
    <td style="padding:2mm 3mm; vertical-align:top">
        <b style="font-size:9pt">Online access to your reports</b><br />
        <span style="font-size:8pt">Portal: <b>{!! Text::e($portal['url']) !!}</b></span><br />
        <span style="font-size:8pt">Login ID: <b style="font-family:monospace">{!! Text::e($portal['login']) !!}</b></span><br />
        @if ($portal['state'] === 'temp')
            <span style="font-size:8pt">{{ ($portal['forced'] ?? true) ? 'Temporary password' : 'Password' }}: <b style="font-family:monospace">{!! Text::e($portal['password']) !!}</b></span><br />
            <span style="font-size:7pt" class="grey">First sign-in asks for your date of birth (or the last 4 digits of your phone){{ ($portal['forced'] ?? true) ? ' and a new password' : '' }}.@if (! empty($portal['expires_at'])) Valid until {{ $portal['expires_at'] }}.@endif</span>
        @elseif ($portal['state'] === 'own')
            <span style="font-size:8pt">Use your own password. If you forgot it, ask at the counter to reset it.</span>
        @else
            <span style="font-size:8pt">Your password has expired. Ask at the counter for a new one.</span>
        @endif
    </td>
    @if (! empty($portalQr))
        <td style="width:{{ max(24.0, round($portalQr->sizeMm + 2, 1)) }}mm; text-align:center; vertical-align:top; padding:1.5mm"><img src="{{ $portalQr->dataUri() }}" style="width:{{ round($portalQr->sizeMm, 2) }}mm; height:{{ round($portalQr->sizeMm, 2) }}mm" /></td>
    @endif
</tr></table>
@endif
