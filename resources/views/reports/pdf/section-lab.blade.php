@use('App\Services\Reports\Pdf\Text')
@php
    $trend = $b['show_trend'] && collect($s['rows'])->contains(fn ($r) => ($r['type'] ?? '') === 'param' && ! empty($r['prev']));
    $mcol = $b['show_method_column'];
    $semen = ($s['layout'] ?? 'lab') === 'semen';
    $w = match (true) {
        $mcol && $trend => [27, 11, 11, 11, 18, 9, 13],
        $mcol => [30, 12, 12, 11, 22, 13, 0],
        $trend => [32, 0, 12, 11, 21, 11, 13],
        default => [38, 0, 13, 11, 24, 14, 0],
    };
    $cols = 4 + ($mcol ? 1 : 0) + ($trend ? 1 : 0) + 1;
@endphp
@if (! empty($s['title']))<div class="title">{!! Text::e($s['title']) !!}</div>@endif
@if (! empty($s['subtitle']))<div class="sub">{!! Text::e($s['subtitle']) !!}</div>@endif
<table class="res">
    <thead><tr>
        <th style="width:{{ $w[0] }}%">Investigation</th>
        @if ($mcol)<th style="width:{{ $w[1] }}%">Method</th>@endif
        <th style="width:{{ $w[2] }}%">Result</th>
        <th style="width:{{ $w[3] }}%">&nbsp;</th>
        <th style="width:{{ $w[4] }}%">Reference Value</th>
        <th style="width:{{ $w[5] }}%">Unit</th>
        @if ($trend)<th style="width:{{ $w[6] }}%">Previous</th>@endif
    </tr></thead>
    <tbody>
    @if (! empty($s['sample_type']))
        <tr class="samp"><td colspan="{{ $cols }}"><b>Primary Sample Type :</b> {!! Text::e($s['sample_type']) !!}</td></tr>
    @endif
    @foreach ($s['rows'] as $r)
        @if (($r['type'] ?? 'param') === 'heading')
            <tr class="grp"><td colspan="{{ $cols }}">{!! Text::e($r['text']) !!}</td></tr>
        @else
            <tr>
                <td>{!! Text::e($r['name']) !!}@if ($b['show_method_line'] && ! $mcol && ! empty($r['method']))<div class="method">{!! Text::e($r['method']) !!}</div>@endif</td>
                @if ($mcol)<td class="ref">{!! Text::e($r['method'] ?? '') !!}</td>@endif
                <td class="val {{ $r['flag_class'] ?? '' }}">{!! Text::nl2br($r['value']) !!}</td>
                <td class="{{ $r['flag_class'] ?? '' }}" style="font-size:8.5pt">{!! Text::e($r['flag_word'] ?? '') !!}</td>
                <td class="ref">{!! Text::nl2br($r['ref'] ?? '') !!}</td>
                <td class="unit">{!! Text::e($r['unit'] ?? '') !!}</td>
                @if ($trend)<td class="prev">@if (! empty($r['prev'])){!! Text::e($r['prev']['value']) !!}<br /><span class="small">{{ $r['prev']['date'] }}</span>@endif</td>@endif
            </tr>
        @endif
    @endforeach
    </tbody>
</table>
@include('reports.pdf.notes')
