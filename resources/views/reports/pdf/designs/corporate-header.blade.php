{{-- Corporate letterhead: logo and name on the left, below them the contact details as label and value in two columns. --}}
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
    // "UAN: 042-..." becomes a label and its value (an Urdu line stays whole, it reads from the right); an e-mail or web address gets its label
    $pair = fn (string $l) => match (true) {
        preg_match('/^([^:\x{0600}-\x{06FF}]{1,16}):\s+(.+)$/u', $l, $m) === 1 => [$m[1], $m[2]],
        preg_match('/^\S+@\S+$/', $l) === 1 => ['Email', $l],
        preg_match('~^(https?://|www\.)\S+$~i', $l) === 1 => ['Web', $l],
        default => ['', $l],
    };
    $left = array_map($pair, array_merge($b['header_left'], $b['header_center']));
    $right = array_map($pair, $b['header_right']);
    $two = $left !== [] && $right !== [];
    $leftW = $two ? $w - 65 : $w - 3;
    $rightW = $two ? 60 : $w - 3;
    $logoW = $b['logo'] ? ($small ? 13 : 18) : 0;
    $nameW = $w - $logoW - 5;
    // the name shrinks to fit one line; when that would be too small it wraps onto the next
    $len = max(1, mb_strlen($b['lab_name'])) * 0.215;
    $one = $nameW / $len;
    $size = round($one >= 14 ? min(21, $one) : max(10.5, min(14, 1.8 * $nameW / $len)), 1);
@endphp
<table style="width:190mm"><tr><td style="width:{{ $w }}mm; vertical-align:top;">
    <table style="width:{{ $w - 3 }}mm"><tr>
        @if ($b['logo'])<td style="width:{{ $logoW }}mm; vertical-align:middle;"><img src="{{ $b['logo'] }}" style="height:{{ $logoW - 4 }}mm" /></td>@endif
        <td style="vertical-align:middle;">
            <div style="font-weight:bold; line-height:1.1; color:{{ $b['accent'] }}; font-size:{{ $size }}pt;">{!! Text::e($b['lab_name']) !!}</div>
            @if ($b['tagline'] !== '')<div class="lab-tag">{!! Text::e($b['tagline']) !!}</div>@endif
        </td>
    </tr></table>
    @if ($left !== [] || $right !== [])
    <table style="width:{{ $w - 3 }}mm; margin-top:1.2mm"><tr><td colspan="{{ $two ? 2 : 1 }}" style="border-top:0.2mm solid {{ $line }}; height:1mm; font-size:1pt; line-height:1">&nbsp;</td></tr><tr>
        @if ($left !== [])<td style="width:{{ $leftW + ($two ? 2 : 0) }}mm;">@foreach ($left as [$k, $v])<table style="width:{{ $leftW }}mm"><tr>
            @if ($k !== '')<td class="lab-line" style="width:19mm; color:{{ $b['accent'] }}; font-size:7.4pt; font-weight:bold;">{!! Text::e($k) !!}</td><td class="lab-line" style="width:{{ $leftW - 19 }}mm;">{!! $fit($v, $leftW - 19) !!}</td></tr></table>
            @else<td class="lab-line" style="width:{{ $leftW }}mm;">{!! $fit($v, $leftW) !!}</td></tr></table>@endif
        @endforeach</td>@endif
        @if ($right !== [])<td style="width:{{ $rightW }}mm;">@foreach ($right as [$k, $v])<table style="width:{{ $rightW }}mm"><tr>
            @if ($k !== '')<td class="lab-line" style="width:17mm; color:{{ $b['accent'] }}; font-size:7.4pt; font-weight:bold;">{!! Text::e($k) !!}</td><td class="lab-line" style="width:{{ $rightW - 17 }}mm;">{!! $fit($v, $rightW - 17) !!}</td></tr></table>
            @else<td class="lab-line" style="width:{{ $rightW }}mm;">{!! $fit($v, $rightW) !!}</td></tr></table>@endif
        @endforeach</td>@endif
    </tr></table>
    @endif
</td>@if ($qr)<td style="width:{{ $qrW }}mm; vertical-align:top; text-align:center;">@include('reports.pdf.designs._qr')</td>@endif</tr></table>
<div style="border-bottom:0.4mm solid {{ $b['accent'] }}; height:1.2mm; font-size:1pt"></div>
