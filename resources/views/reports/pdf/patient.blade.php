@use('App\Services\Reports\Pdf\Text')
@php $p = $doc['patient']; $o = $doc['order']; @endphp
@php $preset = $b['preset'] ?? 'classic'; $grp = $doc['meta']['group_label'] ?? null; @endphp
@if ($preset === 'modern')
<div class="mcard" style="margin-top:1.5mm"><table><tr>
    <td style="width:37%">
        <div class="mlbl">Patient</div><div style="font-size:13.5pt; font-weight:bold; padding-bottom:1.2mm">{!! Text::e($p['name']) !!}</div>
        <div class="mlbl">Age / Sex</div><div class="mval">{{ $p['age_text'] }} / {{ $p['sex_label'] }}</div>
        <div class="mlbl">Patient ID</div><div class="mval" style="padding-bottom:0">{{ $p['mrn'] }}</div>
    </td>
    <td style="width:31%">
        <div class="mlbl">Referred by</div><div class="mval">{!! Text::e($o['ref_by'] ?: 'Self') !!}</div>
        <div class="mlbl">Sample collected at</div><div class="mval">{!! Text::e($o['collected_at_place']) !!}</div>@if (! empty($o['processed_at']))<div class="mlbl">Processed at</div><div class="mval">{!! Text::e($o['processed_at']) !!}</div>@endif
        @if ($grp)<div class="mlbl">Report of</div><div class="mval" style="padding-bottom:0">{!! Text::e($grp) !!}</div>@elseif (! empty($o['priority']) && $o['priority'] !== 'routine')<div class="mlbl">Priority</div><div class="mval" style="padding-bottom:0">{{ strtoupper($o['priority']) }}</div>@endif
    </td>
    <td style="width:32%">
        <div class="mlbl">Order / Report no</div><div class="mval">{{ $o['order_no'] }}<br /><span style="font-weight:normal; font-size:7.5pt">{{ $doc['meta']['report_no'] }}</span></div>
        <div class="mlbl">Registered &nbsp;|&nbsp; Collected</div><div class="mval" style="font-size:8pt">{{ $o['registered_at'] }}<br />{{ $o['collected_at'] }}</div>
        <div class="mlbl">Reported</div><div class="mval" style="font-size:8pt; padding-bottom:0">{{ $o['reported_at'] }}</div>
    </td>
</tr></table></div>
@elseif ($preset === 'compact')
<table class="pt strip" style="margin-top:0.8mm"><tr>
    <td style="padding:0.8mm 1.5mm; font-size:9pt"><b style="font-size:10.5pt">{!! Text::e($p['name']) !!}</b> &nbsp;{{ $p['age_text'] }} / {{ $p['sex_label'] }} &nbsp;|&nbsp; ID <b>{{ $p['mrn'] }}</b> &nbsp;|&nbsp; Order <b>{{ $o['order_no'] }}</b></td>
    <td style="padding:0.8mm 1.5mm; font-size:8pt; text-align:right"><span class="lbl">Report</span> <b>{{ $doc['meta']['report_no'] }}</b>@if ($grp) &nbsp;({!! Text::e($grp) !!})@endif</td>
</tr><tr>
    <td colspan="2" style="padding:0 1.5mm 0.8mm; font-size:7.8pt"><span class="lbl">Ref. by</span> <b>{!! Text::e($o['ref_by'] ?: 'Self') !!}</b> &nbsp;|&nbsp; <span class="lbl">At</span> <b>{!! Text::e($o['collected_at_place']) !!}</b>@if (! empty($o['processed_at'])) &nbsp;|&nbsp; <span class="lbl">Processed at</span> <b>{!! Text::e($o['processed_at']) !!}</b>@endif &nbsp;|&nbsp; <span class="lbl">Registered</span> {{ $o['registered_at'] }} &nbsp;|&nbsp; <span class="lbl">Collected</span> {{ $o['collected_at'] }} &nbsp;|&nbsp; <span class="lbl">Reported</span> {{ $o['reported_at'] }}@if (! empty($o['priority']) && $o['priority'] !== 'routine') &nbsp;|&nbsp; <b>{{ strtoupper($o['priority']) }}</b>@endif</td>
</tr></table>
@else
<table class="pt strip"><tr>
    <td class="pt-l">
        <div class="ptname">{!! Text::e($p['name']) !!}</div>
        <div><span class="lbl">Age / Sex :</span> <b>{{ $p['age_text'] }} / {{ $p['sex_label'] }}</b></div>
        <div><span class="lbl">Patient ID :</span> <b>{{ $p['mrn'] }}</b></div>
        <div><span class="lbl">Report No :</span> <b>{{ $doc['meta']['report_no'] }}</b></div>
        @if ($grp)<div><span class="lbl">Report Of :</span> <b>{!! Text::e($grp) !!}</b></div>@endif
    </td>
    <td class="pt-m">
        <div><span class="lbl">Collected At :</span> <b>{!! Text::e($o['collected_at_place']) !!}</b></div>@if (! empty($o['processed_at']))<div><span class="lbl">Processed At :</span> <b>{!! Text::e($o['processed_at']) !!}</b></div>@endif
        <div style="padding-top:1mm"><span class="lbl">Ref. By :</span> <b>{!! Text::e($o['ref_by'] ?: 'Self') !!}</b></div>
        @if (! empty($o['priority']) && $o['priority'] !== 'routine')<div><span class="lbl">Priority :</span> <b>{{ strtoupper($o['priority']) }}</b></div>@endif
    </td>
    <td class="pt-r">
        <div style="font-size:7.5pt; padding-bottom:0.8mm"><span class="lbl">Order No</span> <b>{{ $o['order_no'] }}</b></div>
        <table style="width:100%">
            <tr><td class="lbl" style="font-size:7.5pt; padding:0">Registered</td><td style="text-align:right; font-size:7.5pt; padding:0"><b>{{ $o['registered_at'] }}</b></td></tr>
            <tr><td class="lbl" style="font-size:7.5pt; padding:0">Collected</td><td style="text-align:right; font-size:7.5pt; padding:0"><b>{{ $o['collected_at'] }}</b></td></tr>
            <tr><td class="lbl" style="font-size:7.5pt; padding:0">Reported</td><td style="text-align:right; font-size:7.5pt; padding:0"><b>{{ $o['reported_at'] }}</b></td></tr>
        </table>
    </td>
</tr></table>
@endif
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
