{{-- Hospital letterhead: the emblem in the middle between the address and the contact details, the name across below them. --}}
@use('App\Services\Reports\Pdf\Text')
@php
    $mono = ($b['colour_mode'] ?? 'colour') === 'mono';
    $soft = $mono ? '#000000' : '#555555';
    $line = $mono ? '#000000' : '#B6B4BE';
    $small = $b['letterhead_mode'] === 'compact';
    $w = 190 - $qrW;
    // short texts side by side, as many as fit on a line, the lines about equally long: no separator or single item left over
    $pack = function (array $items, float $chars, string $sep = '|') {
        $fill = function (float $max) use ($items) {
            $rows = [];
            foreach ($items as $i) {
                $k = array_key_last($rows);
                if ($k !== null && mb_strlen(implode('     ', $rows[$k])) + 5 + mb_strlen($i) <= $max) { $rows[$k][] = $i; } else { $rows[] = [$i]; }
            }

            return $rows;
        };
        $rows = $fill($chars);
        for ($max = $chars - 2; $max > 20 && count($next = $fill($max)) === count($rows); $max -= 2) { $rows = $next; }

        return array_map(fn (array $row) => implode(' &nbsp;'.$sep.'&nbsp; ', array_map(fn ($l) => Text::e($l), $row)), $rows);
    };
    // an e-mail or web address wider than its column may break after "@" or "."; otherwise mPDF shrinks the whole row, the QR with it
    $fit = function ($l, float $mm) {
        $l = preg_replace('/ (?=[\w-]{1,6}$)/', "\u{00A0}", (string) $l); // a postcode never stands alone on the next line
        $longest = max(array_map('mb_strlen', preg_split('/\s+/u', (string) $l) ?: ['']));

        return $longest * 1.55 > $mm ? preg_replace('/([@.])(?=\w)/', '$1&#8203;', Text::e($l)) : Text::e($l);
    };
    $left = array_merge($b['header_left'], $b['header_center']);
    $logoW = $b['logo'] ? 26 : 0;
    $sideW = ($w - $logoW - 2) / 2;
    $nameW = $w - 6;
    // no emblem: the name comes first, the two sides below it (a single side is centred under the name)
    $sides = ! $b['logo'] && $left !== [] && $b['header_right'] !== [];
    $under = $pack(array_merge($left, $b['header_right']), $w / 1.5);
    // the name shrinks to fit one line; when that would be too small it wraps onto the next
    $len = max(1, mb_strlen($b['lab_name'])) * 0.215;
    $one = $nameW / $len;
    $size = round($one >= 14 ? min(20, $one) : max(10.5, min(14, 1.8 * $nameW / $len)), 1);
@endphp
<table style="width:190mm"><tr><td style="width:{{ $w }}mm; vertical-align:middle;">
    @if ($b['logo'])
    <table style="width:{{ $w - 2 }}mm"><tr>
        <td style="width:{{ $sideW }}mm; vertical-align:middle;">@foreach ($left as $l)<div class="lab-line">{!! $fit($l, $sideW - 1) !!}</div>@endforeach</td>
        <td style="width:{{ $logoW }}mm; vertical-align:middle; text-align:center;"><img src="{{ $b['logo'] }}" style="height:{{ $small ? 10 : 14 }}mm" /></td>
        <td style="width:{{ $sideW }}mm; vertical-align:middle; text-align:right;">@foreach ($b['header_right'] as $l)<div class="lab-line">{!! $fit($l, $sideW - 1) !!}</div>@endforeach</td>
    </tr></table>
    @endif
    <table style="width:{{ $w - 2 }}mm"><tr><td style="text-align:center; padding-top:1mm;">
        <div style="font-weight:bold; line-height:1.1; color:{{ $b['accent'] }}; font-size:{{ $size }}pt;">{!! Text::e($b['lab_name']) !!}</div>
        @if ($b['tagline'] !== '')<div class="lab-tag">{!! Text::e($b['tagline']) !!}</div>@endif
        @if (! $b['logo'] && ! $sides)@foreach ($under as $l)<div class="lab-line">{!! $l !!}</div>@endforeach
        @endif
    </td></tr></table>
    @if ($sides)
    <table style="width:{{ $w - 2 }}mm"><tr>
        <td style="width:{{ $sideW }}mm; padding-top:1mm;">@foreach ($left as $l)<div class="lab-line">{!! $fit($l, $sideW - 1) !!}</div>@endforeach</td>
        <td style="width:{{ $sideW }}mm; padding-top:1mm; text-align:right;">@foreach ($b['header_right'] as $l)<div class="lab-line">{!! $fit($l, $sideW - 1) !!}</div>@endforeach</td>
    </tr></table>
    @endif
</td>@if ($qr)<td style="width:{{ $qrW }}mm; vertical-align:top; text-align:center;">@include('reports.pdf.designs._qr')</td>@endif</tr></table>
<div style="border-bottom:0.4mm solid {{ $b['accent'] }}; height:1.4mm; font-size:1pt"></div>
