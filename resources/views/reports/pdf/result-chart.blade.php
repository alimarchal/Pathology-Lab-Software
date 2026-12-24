@use('App\Services\Reports\Pdf\Text')
@use('App\Services\Reports\Pdf\TrendChart')
@use('App\Services\Reports\Pdf\NastaliqText')
{{--
    Line chart under a test with one to three numeric results (sugar, thyroid ...): $charts from ReportDataBuilder::resultCharts, $chartH mm high.
    ReportRenderer decides the height, and leaves the chart out when it would cost a page. White, hair lines, readable in black and white.
--}}
@php
    $lang = $doc['note_language'] ?? 'both';
    $mono = ($b['colour_mode'] ?? 'colour') === 'mono';
    $n = count($charts);
    $wide = round((190 - ($n - 1) * 4) / $n, 1);
    $drawn = $lang !== 'ur' ? [] : ['urdu' => fn (string $w) => NastaliqText::path($w, (string) ($b['urdu_font'] ?? ''), 8.0), 'words' => ['high' => 'زیادہ', 'normal' => 'نارمل', 'low' => 'کم']];
@endphp
<table style="width:190mm; margin-top:2mm; page-break-inside:avoid"><tr>
@foreach ($charts as $k => $c)
    @if ($k > 0)<td style="width:4mm">&nbsp;</td>@endif
    @php
        // the lab's own wording of the bands: in the reference text of the result, else in a note of the test
        $bands = TrendChart::bands($c['ref']);
        foreach ($n === 1 && $bands === [] ? ($s['notes'] ?? []) : [] as $note) { $bands = $bands ?: TrendChart::bands($note['body'] ?? ''); }
        $svg = TrendChart::large($c, $wide, $chartH, ['line' => $b['accent'], 'mono' => $mono, 'bands' => $bands] + ($bands === [] ? $drawn : []));
        $name = 'chart_'.md5((string) $svg);
        NastaliqText::$pictures[$name] = (string) $svg;
    @endphp
    <td style="width:{{ $wide }}mm; vertical-align:top">
        <table style="width:100%"><tr>
            <td style="font-size:8pt; vertical-align:bottom; border-bottom:0.15mm solid {{ $mono ? '#777777' : '#C9CCD2' }}; padding-bottom:0.4mm"><b>{!! Text::e($c['name']) !!}</b>@if ($c['unit'] !== '')<span class="grey"> {!! Text::e($c['unit']) !!}</span>@endif @if ($lang !== 'ur')<span class="grey" style="font-size:7pt"> &nbsp;{{ $n === 1 ? 'earlier results and today' : 'earlier and today' }}</span>@endif</td>
            @if ($lang !== 'en')<td dir="rtl" style="width:{{ $n === 1 ? 60 : 34 }}mm; text-align:right; vertical-align:bottom; border-bottom:0.15mm solid {{ $mono ? '#777777' : '#C9CCD2' }}">{!! Text::urduBlock([['پچھلے نتائج اور آج', 7.2, false]], $b, $n === 1 ? 60.0 : 34.0) !!}</td>@endif
        </tr></table>
        <img src="var:{{ $name }}" style="width:{{ $wide }}mm; height:{{ $chartH }}mm" />
    </td>
@endforeach
</tr></table>
