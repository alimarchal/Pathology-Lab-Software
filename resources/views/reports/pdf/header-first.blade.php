@use('App\Services\Reports\Pdf\Text')
@use('App\Services\Reports\Pdf\HeaderFit')
@php
    $qrW = HeaderFit::qrWidthMm($qr);
    $compact = $b['letterhead_mode'] === 'compact';
    $logoH = $compact ? 9 : 16;
    $style = $b['header_style'];
    $band = $style === 'band';
    $fit = HeaderFit::name($b, $qr);
    $nameSize = 'font-size:'.$fit['size'].'pt;'.($fit['lines'] > 1 ? 'line-height:1.0;' : '').($band ? 'color:#FFFFFF;' : '');
    $tc = $band ? 'color:#FFFFFF;' : '';
    $preset = $b['preset'] ?? 'classic';
    if ($style === 'centered') { $logoH = min($logoH, 11); }
    // a long name that wraps keeps the header inside its reserved height: only the first address line is printed beneath it
    $leftLines = array_merge($b['header_left'], $b['header_center']);
    if ($fit['lines'] > 1) { $leftLines = array_slice($leftLines, 0, 1); }
    $rule = function () use ($b, $style, $preset) {
        if ($b['header_mode'] === 'image' && $b['header_image']) { return ''; }
        if ($style === 'band') { return ''; }
        if ($style === 'plain' || $preset === 'compact') { return '<div style="border-bottom:0.3mm solid '.($preset === 'compact' ? $b['accent'] : '#B6B4BE').'; height:0.8mm"></div>'; }
        return '<div style="border-bottom:0.35mm solid '.$b['accent'].'; height:0.6mm; font-size:1pt"></div>'; // one thin line, as on a printed letterhead
    };
@endphp
@if ($b['letterhead_mode'] === 'blank_preprinted' && ! empty($cont))
    &nbsp;
@elseif ($b['letterhead_mode'] === 'blank_preprinted')
    <table style="width:190mm"><tr><td style="vertical-align:top; width:{{ 190 - $qrW }}mm;">@include('reports.pdf.patient')</td>@if ($qr)<td style="width:{{ $qrW }}mm; vertical-align:top; text-align:center;">@include('reports.pdf.qr-cell')</td>@endif</tr></table>
@elseif (($b['design'] ?? 'standard') !== 'standard')
    @include('reports.pdf.designs.'.$b['design'].'-header')
@elseif ($b['header_mode'] === 'none')
    @if ($qr && empty($cont))@include('reports.pdf.qr-corner')@else&nbsp;@endif
@else
<table style="width:190mm"><tr><td style="vertical-align:top; width:{{ 190 - $qrW }}mm;">
@if ($b['header_mode'] === 'image' && $b['header_image'])
    <img src="{{ $b['header_image'] }}" style="width:{{ 190 - $qrW }}mm; height:{{ round($headerHeight * (190 - $qrW) / 190, 1) }}mm;" />
@elseif ($style === 'centered')
    <div style="text-align:center">
        @if ($b['logo'])<img src="{{ $b['logo'] }}" style="height:{{ $logoH }}mm" /><br />@endif
        <span class="lab-name" style="{{ $nameSize }}">{!! Text::e($b['lab_name']) !!}</span><br />
        @if ($b['tagline'] !== '')<span class="lab-tag">{!! Text::e($b['tagline']) !!}</span><br />@endif
        <span class="lab-line">{!! implode(' &nbsp;|&nbsp; ', array_map(fn ($l) => Text::e($l), array_merge($b['header_left'], $b['header_center'], $b['header_right']))) !!}</span>
    </div>
@else
    <table style="{{ $band ? 'background-color:'.$b['accent'].'; padding:1.5mm 2mm;' : '' }}"><tr>
        @if ($b['logo'])<td style="width:{{ $band ? 26 : 24 }}mm; vertical-align:middle;"><img src="{{ $b['logo'] }}" style="height:{{ $logoH }}mm" /></td>@endif
        <td style="vertical-align:middle;">
            <div class="lab-name" style="{{ $nameSize }}">{!! Text::e($b['lab_name']) !!}</div>
            @if ($b['tagline'] !== '')<div class="lab-tag" style="{{ $tc }}">{!! Text::e($b['tagline']) !!}</div>@endif
            @foreach ($leftLines as $line)<div class="lab-line" style="{{ $tc }}">{!! Text::e($line) !!}</div>@endforeach
        </td>
        @if ($b['header_right'] !== [])<td style="width:52mm; text-align:right; vertical-align:middle;{{ $band ? ' padding-right:3mm;' : '' }}">
            @foreach ($b['header_right'] as $line)<div class="lab-line" style="{{ $tc }}">{!! Text::e($line) !!}</div>@endforeach
        </td>@endif
    </tr></table>
@endif
</td>@if ($qr)<td style="width:{{ $qrW }}mm; vertical-align:top; text-align:center;">@if (empty($cont))@include('reports.pdf.qr-cell')@else<img src="{{ \App\Services\Reports\Pdf\Text::BLANK }}" style="width:1mm; height:{{ round($qr->sizeMm + 4.3, 1) }}mm" />@endif</td>@endif</tr></table>
{!! $rule() !!}
@endif
