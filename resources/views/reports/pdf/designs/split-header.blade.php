{{-- Two-column letterhead: the laboratory on the left, how to reach it on the right, a vertical hairline between them. --}}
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
    $left = array_merge($b['header_left'], $b['header_center']);
    $rightW = $b['header_right'] === [] ? 0 : ($qr ? 54 : 62);
    $leftW = $w - $rightW;
    $logoW = $b['logo'] ? ($small ? 12 : 17) : 0;
    $nameW = $leftW - $logoW - 6;
    // the name shrinks to fit one line; when that would be too small it wraps onto the next
    $len = max(1, mb_strlen($b['lab_name'])) * 0.215;
    $one = $nameW / $len;
    $size = round($one >= 13 ? min(19, $one) : max(10.5, min(15, 1.8 * $nameW / $len)), 1);
@endphp
<table style="width:190mm"><tr>
    <td style="width:{{ $leftW }}mm; vertical-align:middle; padding-right:3mm;@if ($rightW) border-right:0.2mm solid {{ $line }};@endif">
        <table style="width:{{ $leftW - 4 }}mm"><tr>
            @if ($b['logo'])<td style="width:{{ $logoW }}mm; vertical-align:middle;"><img src="{{ $b['logo'] }}" style="height:{{ $logoW - 3 }}mm" /></td>@endif
            <td style="vertical-align:middle;">
                <div style="font-weight:bold; line-height:1.1; color:{{ $b['accent'] }}; font-size:{{ $size }}pt;">{!! Text::e($b['lab_name']) !!}</div>
                @if ($b['tagline'] !== '')<div class="lab-tag">{!! Text::e($b['tagline']) !!}</div>@endif
            </td>
        </tr></table>
        @if ($left !== [])<table style="width:{{ $leftW - 4 }}mm">@foreach ($left as $l)<tr><td class="lab-line" style="{{ $loop->first ? 'padding-top:1mm;' : '' }}">{!! $fit($l, $leftW - 5) !!}</td></tr>@endforeach
        </table>@endif
    </td>
    @if ($rightW)<td style="width:{{ $rightW }}mm; vertical-align:middle; padding-left:4mm;">
        @foreach ($b['header_right'] as $l)<div class="lab-line" style="line-height:1.45;">{!! $fit($l, $rightW - 5) !!}</div>@endforeach
    </td>@endif
    @if ($qr)<td style="width:{{ $qrW }}mm; vertical-align:top; text-align:center;">@include('reports.pdf.designs._qr')</td>@endif
</tr></table>
<div style="border-bottom:0.3mm solid {{ $b['accent'] }}; height:0.8mm; font-size:1pt"></div>
