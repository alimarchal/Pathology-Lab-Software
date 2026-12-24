@use('App\Services\Reports\Pdf\Text')
@if (($i ?? 0) > 0)<!--keep:block-->@endif
@if (! empty($s['title']))<div class="title">{!! Text::e($s['title']) !!}</div>@endif
@if (! empty($s['subtitle']))<div class="sub">{!! Text::e($s['subtitle']) !!}</div>@endif
<table class="res">
    @foreach ($s['facts'] as $fact)
        <tr class="samp"><td style="width:42mm"><b>{!! Text::e($fact['label']) !!}</b></td><td>{!! Text::e($fact['value']) !!}</td></tr>
    @endforeach
</table>
@foreach ($s['organisms'] as $org)
    @if (! $loop->first)<!--keep:block-->@endif
    <div class="org">{!! Text::e($org['name']) !!}@if (! empty($org['colony_count'])) <span style="font-weight:normal; font-size:9pt"> &nbsp;Colony count: <b>{!! Text::e($org['colony_count']) !!}</b></span>@endif</div>
    @if (! empty($org['sensitivity']))
        @php
            $half = (int) ceil(count($org['sensitivity']) / 2);
            $pairs = array_chunk($org['sensitivity'], $half);
            $left = $pairs[0] ?? []; $right = $pairs[1] ?? [];
            $mic = collect($org['sensitivity'])->contains(fn ($r) => ! empty($r[2]));
        @endphp
        <table class="cs" style="margin-top:1.4mm; width:100%"><thead><tr>
            <th style="width:{{ $mic ? 24 : 32 }}%">Antibiotic</th><th style="width:{{ $mic ? 8 : 11 }}%">S/I/R</th>@if ($mic)<th style="width:9%">MIC</th>@endif
            @if ($right !== [])<th style="width:{{ $mic ? 24 : 32 }}%">Antibiotic</th><th style="width:{{ $mic ? 8 : 11 }}%">S/I/R</th>@if ($mic)<th style="width:9%">MIC</th>@endif @endif
        </tr></thead><tbody>
        @foreach ($left as $i => $row)
            @php $r2 = $right[$i] ?? null; @endphp
            <tr style="page-break-inside:avoid">
                <td>{!! Text::e($row[0]) !!}</td><td class="sir-{{ strtolower($row[1] ?? '') }}" style="text-align:center">{{ $row[1] ?? '' }}</td>@if ($mic)<td>{{ $row[2] ?? '' }}</td>@endif
                @if ($right !== [])
                    <td>{!! Text::e($r2[0] ?? '') !!}</td><td class="sir-{{ strtolower($r2[1] ?? '') }}" style="text-align:center">{{ $r2[1] ?? '' }}</td>@if ($mic)<td>{{ $r2[2] ?? '' }}</td>@endif
                @endif
            </tr>
        @endforeach
        </tbody></table>
        <div class="small grey" style="padding-top:0.8mm">S = Sensitive &nbsp; I = Intermediate &nbsp; R = Resistant</div>
    @endif
@endforeach
@if (! empty($tailK) && ! empty($s['impression']))<pagebreak />@endif
@if (! empty($s['impression']))
    <div class="impr"><div class="nar-h">{{ $s['impression_label'] ?? 'Comments' }} :</div><div class="nar-t">{!! Text::nl2br($s['impression']) !!}</div></div>
@endif
@include('reports.pdf.notes')
