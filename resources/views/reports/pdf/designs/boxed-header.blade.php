{{-- Boxed letterhead: one thin frame divided into cells - logo, laboratory, contact details, QR. --}}
@use('App\Services\Reports\Pdf\Text')
@php
    $mono = ($b['colour_mode'] ?? 'colour') === 'mono';
    $soft = $mono ? '#000000' : '#555555';
    $line = $mono ? '#000000' : '#B6B4BE';
    $small = $b['letterhead_mode'] === 'compact';
    $w = 190 - $qrW;
    // an e-mail or web address wider than its column may break after "@" or "."; otherwise mPDF shrinks the whole row, the QR with it
    $fit = function ($l, float $mm) {
        $l = preg_replace('/ (?=[\w-]{1,6}$)/', "\u{00A0}", (string) $l); // a postcode never stands alone on the next line
        $longest = max(array_map('mb_strlen', preg_split('/\s+/u', (string) $l) ?: ['']));

        return $longest * 1.55 > $mm ? preg_replace('/([@.])(?=\w)/', '$1&#8203;', Text::e($l)) : Text::e($l);
    };
    $frame = '0.25mm solid '.($mono ? '#000000' : '#8A8892');
    $left = array_merge($b['header_left'], $b['header_center']);
    $logoW = $b['logo'] ? ($small ? 15 : 20) : 0;
    $rightW = $b['header_right'] === [] ? 0 : ($qr ? 47 : 58);
    $midW = $w - $logoW - $rightW;
    $nameW = $midW - 4.5;
    // the name shrinks to fit one line; when that would be too small it wraps onto the next
    $len = max(1, mb_strlen($b['lab_name'])) * 0.215;
    $one = $nameW / $len;
    $size = round($one >= 13 ? min(19, $one) : max(10.5, min(15, 1.8 * $nameW / $len)), 1);
@endphp
<table style="width:190mm; border:{{ $frame }}"><tr>
    @if ($b['logo'])<td style="width:{{ $logoW }}mm; vertical-align:middle; text-align:center; border:{{ $frame }}; padding:1.5mm 1mm;"><img src="{{ $b['logo'] }}" style="height:{{ $logoW - 6 }}mm" /></td>@endif
    <td style="width:{{ $midW }}mm; vertical-align:middle; border:{{ $frame }}; padding:1.5mm 2mm;">
        <div style="font-weight:bold; line-height:1.1; color:{{ $b['accent'] }}; font-size:{{ $size }}pt;">{!! Text::e($b['lab_name']) !!}</div>
        @if ($b['tagline'] !== '')<div class="lab-tag">{!! Text::e($b['tagline']) !!}</div>@endif
        @foreach ($left as $l)<div class="lab-line" style="font-size:7.6pt;">{!! $fit($l, $midW - 5) !!}</div>@endforeach
    </td>
    @if ($rightW)<td style="width:{{ $rightW }}mm; vertical-align:middle; border:{{ $frame }}; padding:1.5mm 2mm;">
        @foreach ($b['header_right'] as $l)<div class="lab-line" style="line-height:1.45;">{!! $fit($l, $rightW - 5) !!}</div>@endforeach
    </td>@endif
    @if ($qr)<td style="width:{{ $qrW }}mm; vertical-align:top; text-align:center; border:{{ $frame }}; padding-top:1mm;">@include('reports.pdf.designs._qr')</td>@endif
</tr></table>
