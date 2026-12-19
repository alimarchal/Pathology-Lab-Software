@use('App\Services\Reports\Pdf\Text')
@use('App\Services\Reports\Pdf\Sparkline')
@php
    $preset = $b['preset'] ?? 'classic';
    $trend = $b['show_trend'] && collect($s['rows'])->contains(fn ($r) => ($r['type'] ?? '') === 'param' && (! empty($r['prev']) || ! empty($r['history'])));
    $mcol = $b['show_method_column'];
    $semen = ($s['layout'] ?? 'lab') === 'semen';
    $short = $preset === 'compact';
    $dense = $short || $b['letterhead_mode'] === 'blank_preprinted';
    // column widths in %: Investigation, Method, Result, Flag, Reference, Unit, Previous/Trend (the unit column is wider for long units such as "million/ejaculate")
    $w = match (true) {
        $mcol && $trend => [20, 9, 9, 13, 15, 12, 22],
        $mcol => [24, 12, 10, 14, 20, 20, 0],
        $trend => [24, 0, 10, 14, 16, 12, 24],
        $semen => [29, 0, 12, 14, 24, 21, 0],
        default => [37, 0, 11, 15, 21, 16, 0],
    };
    $cols = 4 + ($mcol ? 1 : 0) + ($trend ? 1 : 0) + 1;
    // Orphan guard (renderer, second pass): the last rows of the final table move to a fresh page together with the end block and the signatures.
    $chunks = [$s['rows']];
    if (! empty($tailK)) {
        $cut = max(1, count($s['rows']) - (int) $tailK);
        while ($cut > 1 && (($s['rows'][$cut - 1]['type'] ?? '') === 'heading')) { $cut--; }
        $chunks = [array_slice($s['rows'], 0, $cut), array_slice($s['rows'], $cut)];
    }
@endphp
@if (! empty($s['title']))<div class="title">{!! Text::e($s['title']) !!}</div>@endif
@if (! empty($s['subtitle']))<div class="sub">{!! Text::e($s['subtitle']) !!}</div>@endif
@foreach ($chunks as $ci => $chunk)
@if ($ci > 0)<pagebreak />@endif
<table class="res">
    <thead><tr>
        <th style="width:{{ $w[0] }}%">Investigation</th>
        @if ($mcol)<th style="width:{{ $w[1] }}%">Method</th>@endif
        <th style="width:{{ $w[2] }}%">Result</th>
        <th style="width:{{ $w[3] }}%">&nbsp;</th>
        <th style="width:{{ $w[4] }}%">Reference Value</th>
        <th style="width:{{ $w[5] }}%">Unit</th>
        @if ($trend)<th style="width:{{ $w[6] }}%">Previous @if ($preset !== 'compact')/ Trend @endif</th>@endif
    </tr></thead>
    <tbody>
    @if (! empty($s['sample_type']) && $ci === 0)
        <tr class="samp"><td colspan="{{ $cols }}"><b>Primary Sample Type :</b> {!! Text::e($s['sample_type']) !!}</td></tr>
    @endif
    @foreach ($chunk as $ri => $r)
        @if (($r['type'] ?? 'param') === 'heading')
            {{-- a heading is never stranded at the foot of a page. mPDF's keep-with-next look-ahead skips the row right after the avoiding row, so a hairline spacer row takes that slot and the first data row is the one it measures. --}}
            <tr class="grp" style="page-break-after:avoid"><td colspan="{{ $cols }}">{!! Text::e($r['text']) !!}</td></tr>
            @if (($chunk[$ri + 1]['type'] ?? '') === 'param')<tr style="page-break-after:avoid"><td colspan="{{ $cols }}" style="padding:0; border:0; font-size:1pt; line-height:1pt">&nbsp;</td></tr>@endif
        @else
            @include('reports.pdf.lab-row')
        @endif
    @endforeach
    </tbody>
</table>
@endforeach
@include('reports.pdf.notes')
