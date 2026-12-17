@use('App\Services\Reports\Pdf\Text')
@php
    $compact = $b['letterhead_mode'] === 'compact';
    $logoH = $compact ? 9 : 16;
    $style = $b['header_style'];
    $band = $style === 'band';
    // Lab name: shrink (never below 11 pt) so it stays on ONE line next to the logo / contact column; very long names may wrap at 11 pt.
    $base = $compact ? 15 : ($style === 'centered' ? 17 : 21);
    $avail = $style === 'centered' ? 186 : (190 - ($b['logo'] ? ($band ? 26 : 24) : 0) - ($b['header_right'] !== [] ? 52 : 0) - ($band ? 6 : 2));
    $fit = (int) floor($avail / max(1, mb_strlen((string) $b['lab_name'])) / 0.25);
    $nameSize = 'font-size:'.max(11, min($base, $fit)).'pt;'.($band ? 'color:#FFFFFF;' : '');
    $tc = $band ? 'color:#FFFFFF;' : '';
    if ($style === 'centered') { $logoH = min($logoH, 11); }
@endphp
@if ($b['letterhead_mode'] === 'blank_preprinted' || $b['header_mode'] === 'none')
    &nbsp;
@elseif ($b['header_mode'] === 'image' && $b['header_image'])
    <img src="{{ $b['header_image'] }}" style="width:190mm; height:{{ $headerHeight }}mm;" />
@elseif ($style === 'centered')
    <div style="text-align:center">
        @if ($b['logo'])<img src="{{ $b['logo'] }}" style="height:{{ $logoH }}mm" /><br />@endif
        <span class="lab-name" style="{{ $nameSize }}">{!! Text::e($b['lab_name']) !!}</span><br />
        @if ($b['tagline'] !== '')<span class="lab-tag">{!! Text::e($b['tagline']) !!}</span><br />@endif
        <span class="lab-line">{!! implode(' &nbsp;|&nbsp; ', array_map(fn ($l) => Text::e($l), array_merge($b['header_left'], $b['header_center'], $b['header_right']))) !!}</span>
    </div>
    <div class="bar-a"></div><div class="bar-b"></div>
@else
    <table style="{{ $band ? 'background-color:'.$b['accent'].'; padding:1.5mm 2mm;' : '' }}"><tr>
        @if ($b['logo'])<td style="width:{{ $style === 'band' ? 26 : 24 }}mm; vertical-align:middle;"><img src="{{ $b['logo'] }}" style="height:{{ $logoH }}mm" /></td>@endif
        <td style="vertical-align:middle;">
            <div class="lab-name" style="{{ $nameSize }}">{!! Text::e($b['lab_name']) !!}</div>
            @if ($b['tagline'] !== '')<div class="lab-tag" style="{{ $tc }}">{!! Text::e($b['tagline']) !!}</div>@endif
            @foreach ($b['header_left'] as $line)<div class="lab-line" style="{{ $tc }}">{!! Text::e($line) !!}</div>@endforeach
            @foreach ($b['header_center'] as $line)<div class="lab-line" style="{{ $tc }}">{!! Text::e($line) !!}</div>@endforeach
        </td>
        @if ($b['header_right'] !== [])<td style="width:52mm; text-align:right; vertical-align:middle;{{ $band ? ' padding-right:3mm;' : '' }}">
            @foreach ($b['header_right'] as $line)<div class="lab-line" style="{{ $tc }}">{!! Text::e($line) !!}</div>@endforeach
        </td>@endif
    </tr></table>
    @if ($style !== 'plain' && $style !== 'band')<div class="bar-a"></div><div class="bar-b"></div>@endif
    @if ($style === 'plain')<div class="hair" style="height:1mm"></div>@endif
@endif
