@use('App\Services\Reports\Pdf\Text')
@php $p = $doc['patient']; $o = $doc['order']; @endphp
<table class="pt strip"><tr>
    <td class="pt-l">
        <div class="ptname">{!! Text::e($p['name']) !!}</div>
        <div><span class="lbl">Age / Sex :</span> <b>{{ $p['age_text'] }} / {{ $p['sex_label'] }}</b></div>
        <div><span class="lbl">Patient ID :</span> <b>{{ $p['mrn'] }}</b></div>
        <div><span class="lbl">Report No :</span> <b>{{ $doc['meta']['report_no'] }}</b></div>
    </td>
    <td class="pt-m">
        <div class="lbl">Sample Collected At :</div>
        <div><b>{!! Text::e($o['collected_at_place']) !!}</b></div>
        <div style="padding-top:1mm"><span class="lbl">Ref. By :</span> <b>{!! Text::e($o['ref_by'] ?: 'Self') !!}</b></div>
        @if (! empty($o['priority']) && $o['priority'] !== 'routine')<div><span class="lbl">Priority :</span> <b>{{ strtoupper($o['priority']) }}</b></div>@endif
    </td>
    <td class="pt-r">
        @if ($b['show_barcode'])<div><barcode code="{{ $o['order_no'] }}" type="C128B" size="0.6" height="0.7" /></div>
        <div style="font-size:7pt; padding-bottom:0.8mm">{{ $o['order_no'] }}</div>@endif
        <table style="width:100%">
            <tr><td class="lbl" style="font-size:7.5pt; padding:0">Registered</td><td style="text-align:right; font-size:7.5pt; padding:0"><b>{{ $o['registered_at'] }}</b></td></tr>
            <tr><td class="lbl" style="font-size:7.5pt; padding:0">Collected</td><td style="text-align:right; font-size:7.5pt; padding:0"><b>{{ $o['collected_at'] }}</b></td></tr>
            <tr><td class="lbl" style="font-size:7.5pt; padding:0">Reported</td><td style="text-align:right; font-size:7.5pt; padding:0"><b>{{ $o['reported_at'] }}</b></td></tr>
        </table>
    </td>
</tr></table>
@php
    $state = $doc['meta']['watermark'] ?? null;
    $banner = match ($state) {
        'PRELIMINARY' => 'PRELIMINARY REPORT - some results are not yet approved and may change.',
        'AMENDED' => 'AMENDED REPORT (version '.($doc['meta']['version'] ?? 2).')'.(! empty($doc['meta']['amendment_reason']) ? ' - Reason: '.$doc['meta']['amendment_reason'] : ''),
        'SUPERSEDED' => 'SUPERSEDED - a newer version of this report exists. Do not use for clinical decisions.',
        default => null,
    };
@endphp
@if ($banner)<div style="margin-top:1.5mm; padding:1mm 2mm; border:0.3mm solid #B00020; color:#B00020; font-size:8.5pt;"><b>{!! Text::e($banner) !!}</b></div>@endif
