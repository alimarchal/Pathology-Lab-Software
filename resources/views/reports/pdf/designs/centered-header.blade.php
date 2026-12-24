{{-- Centred letterhead: logo and name in the middle of the page, the contact details below, a double hairline. --}}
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
    // a spacer as wide as the QR keeps the name in the middle of the PAGE, not of the space that is left
    $mid = 190 - 2 * $qrW;
    $nameW = $mid - 4;
    $lines = [...$pack(array_merge($b['header_left'], $b['header_center']), $mid / 1.5), ...$pack($b['header_right'], $mid / 1.5)];
    // the name shrinks to fit one line; when that would be too small it wraps onto the next
    $len = max(1, mb_strlen($b['lab_name'])) * 0.215;
    $one = $nameW / $len;
    $size = round($one >= 14 ? min(19, $one) : max(10.5, min(14, 1.8 * $nameW / $len)), 1);
@endphp
<table style="width:190mm"><tr>
    @if ($qr)<td style="width:{{ $qrW }}mm;">&nbsp;</td>@endif
    <td style="width:{{ $mid }}mm; text-align:center; vertical-align:middle;">
        @if ($b['logo'])<div style="padding-bottom:0.6mm"><img src="{{ $b['logo'] }}" style="height:{{ $small ? 8 : 10 }}mm" /></div>@endif
        <div style="font-weight:bold; line-height:1.1; color:{{ $b['accent'] }}; font-size:{{ $size }}pt;">{!! Text::e($b['lab_name']) !!}</div>
        @if ($b['tagline'] !== '')<div class="lab-tag">{!! Text::e($b['tagline']) !!}</div>@endif
        @foreach ($lines as $l)<div class="lab-line">{!! $l !!}</div>@endforeach
    </td>
    @if ($qr)<td style="width:{{ $qrW }}mm; vertical-align:top; text-align:center;">@include('reports.pdf.designs._qr')</td>@endif
</tr></table>
<table style="width:190mm; margin-top:0.8mm"><tr><td style="border-top:0.2mm solid {{ $b['accent'] }}; border-bottom:0.2mm solid {{ $b['accent'] }}; height:0.8mm; font-size:1pt; line-height:1">&nbsp;</td></tr></table>
