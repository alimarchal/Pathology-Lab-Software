{{-- Slim letterhead: one compact row, for laboratories that want the most room for results. --}}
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
    $lines = array_merge($b['header_left'], $b['header_center']);
    $logoW = $b['logo'] ? 13 : 0;
    $textW = $lines === [] && $b['header_right'] === [] ? 0 : round(($w - $logoW) * 0.53, 1);
    $nameW = $w - $logoW - $textW - 4;
    $contact = $pack($b['header_right'], $textW / 1.32);
    // the name shrinks to fit one line; when that would be too small it wraps onto the next
    $len = max(1, mb_strlen($b['lab_name'])) * 0.215;
    $one = $nameW / $len;
    $size = round($one >= 11 ? min(15, $one) : max(10.5, min(11.5, 1.8 * $nameW / $len)), 1);
@endphp
<table style="width:190mm"><tr><td style="width:{{ $w }}mm; vertical-align:top;">
    <table style="width:{{ $w - 2 }}mm"><tr>
        @if ($b['logo'])<td style="width:{{ $logoW }}mm; vertical-align:middle;"><img src="{{ $b['logo'] }}" style="height:10mm" /></td>@endif
        <td style="vertical-align:middle; padding-right:2mm;">
            <div style="font-weight:bold; line-height:1.1; color:{{ $b['accent'] }}; font-size:{{ $size }}pt;">{!! Text::e($b['lab_name']) !!}</div>
            @if ($b['tagline'] !== '')<div class="lab-tag" style="font-size:7.4pt;">{!! Text::e($b['tagline']) !!}</div>@endif
        </td>
        @if ($textW)<td style="width:{{ $textW }}mm; vertical-align:middle; text-align:right;">
            @foreach ($lines as $l)<div class="lab-line" style="font-size:7.2pt;">{!! $fit($l, $textW - 1) !!}</div>@endforeach
            @foreach ($contact as $l)<div class="lab-line" style="font-size:7.2pt;">{!! $l !!}</div>@endforeach
        </td>@endif
    </tr></table>
</td>@if ($qr)<td style="width:{{ $qrW }}mm; vertical-align:top; text-align:center;">@include('reports.pdf.designs._qr')</td>@endif</tr></table>
<div style="border-bottom:0.2mm solid {{ $b['accent'] }}; height:0.5mm; font-size:1pt"></div>
