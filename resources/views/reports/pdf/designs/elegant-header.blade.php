{{-- Elegant letterhead: the name in a serif face over one short accent rule, plenty of air, the logo on the right. --}}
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
    $logoW = $b['logo'] ? ($small ? 14 : 21) : 0;
    $textW = $w - $logoW;
    $nameW = $textW - 5;
    $left = array_merge($b['header_left'], $b['header_center']);
    $lines = [...$pack($left, $textW / 1.5, '&middot;'), ...$pack($b['header_right'], $textW / 1.5, '&middot;')];
    // the name shrinks to fit one line; when that would be too small it wraps onto the next
    $len = max(1, mb_strlen($b['lab_name'])) * 0.245;
    $one = $nameW / $len;
    $size = round($one >= 14 ? min(20, $one) : max(10.5, min(14, 1.8 * $nameW / $len)), 1);
@endphp
<table style="width:190mm"><tr>
    <td style="width:{{ $textW }}mm; vertical-align:middle;">
        <table style="width:{{ $textW - 2 }}mm"><tr><td style="padding-bottom:1.2mm;">
            <div style="font-family:dejavuserif; line-height:1.15; color:{{ $b['accent'] }}; font-size:{{ $size }}pt;">{!! Text::e($b['lab_name']) !!}</div>
        </td></tr></table>
        <table style="width:{{ $textW - 2 }}mm"><tr><td style="width:24mm; border-top:0.4mm solid {{ $b['accent'] }}; height:1.4mm; font-size:1pt; line-height:1">&nbsp;</td><td style="width:{{ $textW - 26 }}mm; font-size:1pt; line-height:1">&nbsp;</td></tr></table>
        <table style="width:{{ $textW - 2 }}mm">
        @if ($b['tagline'] !== '')<tr><td class="lab-tag" style="font-family:dejavuserif; font-size:8pt;">{!! Text::e($b['tagline']) !!}</td></tr>@endif
        @foreach ($lines as $l)<tr><td class="lab-line" style="padding-top:0.5mm;">{!! $l !!}</td></tr>@endforeach
        </table>
    </td>
    @if ($b['logo'])<td style="width:{{ $logoW }}mm; vertical-align:middle; text-align:center;"><img src="{{ $b['logo'] }}" style="height:{{ $logoW - 5 }}mm" /></td>@endif
    @if ($qr)<td style="width:{{ $qrW }}mm; vertical-align:top; text-align:center;">@include('reports.pdf.designs._qr')</td>@endif
</tr></table>
<div style="border-bottom:0.2mm solid {{ $line }}; height:0.8mm; font-size:1pt"></div>
