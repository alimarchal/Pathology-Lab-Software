@use('App\Services\Reports\Pdf\Text')
@if (($i ?? 0) > 0)<!--keep:28-->@endif
@if (! empty($s['title']))<div class="title">{!! Text::e($s['title']) !!}</div>@endif
@if (! empty($s['subtitle']))<div class="sub">{!! Text::e($s['subtitle']) !!}</div>@endif
@foreach ($s['blocks'] as $blk)
    @if (! $loop->first)<!--keep:14-->@endif
    @if (($blk['type'] ?? 'text') === 'measure')
        <table style="width:100%"><tr><td style="width:55mm; font-size:9.5pt; padding-top:0.8mm"><b>{!! Text::e($blk['title']) !!}</b></td><td style="font-size:9.5pt; padding-top:0.8mm">{!! Text::e($blk['text']) !!}</td></tr></table>
    @elseif (($blk['type'] ?? 'text') === 'table' && ! empty($blk['rows']))
        <div class="nar-h">{!! Text::e($blk['title']) !!}</div>
        <table class="notes-tbl">
            @if (! empty($blk['head']))<thead><tr>@foreach ($blk['head'] as $h)<th>{!! Text::e($h) !!}</th>@endforeach</tr></thead>@endif
            <tbody>@foreach ($blk['rows'] as $row)<tr>@foreach ($row as $cell)<td>{!! Text::e($cell) !!}</td>@endforeach</tr>@endforeach</tbody>
        </table>
    @else
        <div class="nar-h">{!! Text::e($blk['title']) !!}</div>
        <div class="nar-t">{!! Text::nl2br($blk['text']) !!}</div>
    @endif
@endforeach
@if (! empty($tailK) && empty($s['images']) && (! empty($s['impression']) || ! empty($s['recommendation'])))<!--keep:0--><pagebreak />@endif
@if (! empty($s['impression']))
    <div class="impr"><div class="nar-h">{{ $s['impression_label'] ?? 'Impression' }} :</div><div class="nar-t" style="font-weight:bold">{!! Text::nl2br($s['impression']) !!}</div></div>
@endif
@if (! empty($s['recommendation']))
    <div class="nar-h">Recommendation :</div><div class="nar-t">{!! Text::nl2br($s['recommendation']) !!}</div>
@endif
@if (! empty($s['images']))
    @if (! empty($tailK))<pagebreak />@endif
    @php $imgs = array_values($s['images']); $per = count($imgs) === 1 ? 1 : 2; $h = count($imgs) <= 2 ? 52 : 42; @endphp
    <table style="width:100%; page-break-inside:avoid">
        <tr><td colspan="{{ $per }}" class="nar-h">Images :</td></tr>
        @foreach (array_chunk($imgs, $per) as $row)
            <tr>@foreach ($row as $img)<td class="imgcell" style="width:{{ 100 / $per }}%"><img src="{{ $img['uri'] }}" style="height:{{ $h }}mm" />@if (! empty($img['caption']))<div class="imgcap">{!! Text::e($img['caption']) !!}</div>@endif</td>@endforeach</tr>
        @endforeach
    </table>
@endif
@include('reports.pdf.notes')
