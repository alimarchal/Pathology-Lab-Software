@use('App\Services\Reports\Pdf\Text')
{{-- Optional trend page: one small chart per numeric parameter with earlier released results (values converted to this report's unit). SVG images only. --}}
<div style="font-size:11pt; font-weight:bold; margin-bottom:1mm">Trends <span style="font-weight:normal; font-size:8pt; color:#555555">&nbsp;previous released results of this patient against the reference band</span></div>
<table style="width:190mm; border:0">
@foreach (array_chunk($doc['trends'], 2) as $pair)
    <tr>
    @foreach ($pair as $t)
        <td style="width:50%; vertical-align:top; padding:0 2mm 3mm 0">
            <div style="font-size:9pt; font-weight:bold">{!! Text::e($t['name']) !!} <span style="font-weight:normal; color:#555555">({!! Text::e($t['unit']) !!})</span></div>
            <img src="{{ $t['chart'] }}" style="width:88mm; height:26mm" />
            <div style="font-size:7pt; color:#444444">
                @foreach ($t['points'] as $p)<span style="color:{{ $p['colour'] }}">&#9679;</span> {{ $p['label'] }}: <b>{{ $p['value'] }}</b>@if (! $loop->last) &nbsp; @endif @endforeach
            </div>
            @if ($t['low'] !== null || $t['high'] !== null)<div style="font-size:6.8pt; color:#555555">Shaded band: reference range @if ($t['low'] !== null && $t['high'] !== null){{ $t['low'] }} to {{ $t['high'] }}@elseif ($t['high'] !== null)up to {{ $t['high'] }}@else{{ $t['low'] }} and above @endif</div>@endif
        </td>
    @endforeach
    @if (count($pair) < 2)<td style="width:50%"></td>@endif
    </tr>
@endforeach
</table>
<div style="font-size:7pt; color:#555555; margin-top:1mm">Colour: green = within range, amber = outside range, red = critical. Trends help review change over time and do not replace clinical judgement.</div>
