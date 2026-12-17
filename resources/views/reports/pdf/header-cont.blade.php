@use('App\Services\Reports\Pdf\Text')
@php $qrW = $qr ? max(31.0, round($qr->sizeMm + 2, 1)) : 0; @endphp
<table style="width:190mm"><tr><td style="vertical-align:top; width:{{ 190 - $qrW }}mm;">
<div style="border-bottom:0.25mm solid {{ $b['accent'] }}"><table><tr>
    <td style="font-size:8.5pt; padding-bottom:1mm;">
        <b>{!! Text::e($doc['patient']['name']) !!}</b>
        <span class="grey"> &nbsp;{{ $doc['patient']['age_text'] }} / {{ $doc['patient']['sex_label'] }} &nbsp;|&nbsp; ID {{ $doc['patient']['mrn'] }} &nbsp;|&nbsp; Order {{ $doc['order']['order_no'] }}</span>
    </td>
    <td style="text-align:right; font-size:8pt; padding-bottom:1mm;"><span class="b" style="color:{{ $b['accent'] }}">{!! Text::e($b['lab_name']) !!}</span><br /><span class="grey">Report {{ $doc['meta']['report_no'] }}</span></td>
</tr></table></div>
</td>@if ($qr)<td style="width:{{ $qrW }}mm; vertical-align:top; text-align:center;">@include('reports.pdf.qr-cell')</td>@endif</tr></table>
