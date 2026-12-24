@use('App\Services\Reports\Pdf\Text')
@php
    $pre = $b['letterhead_mode'] === 'blank_preprinted';
    $preset = $b['preset'] ?? 'classic';
    $rw = 190;
    $ver = $doc['meta']['version'] > 1 ? ' (Amended, v'.$doc['meta']['version'].')' : '';
@endphp
{{-- The verification QR lives in the page header; the footer is text + page numbers only. --}}
@if (($b['design'] ?? 'standard') !== 'standard' && ! $pre && $b['footer_mode'] === 'text')
@include('reports.pdf.designs.'.$b['design'].'-footer')
@elseif ($preset === 'compact')
<table class="ft" style="border-top:0.2mm solid #B6B4BE; margin-top:0.5mm"><tr>
    <td style="width:150mm; padding-top:0.8mm; font-size:6.8pt">Report No: <b>{{ $doc['meta']['report_no'] }}</b>{{ $ver }}@if (! $pre) &nbsp;|&nbsp; <span class="grey">{!! Text::e($b['disclaimer']) !!}</span>@endif</td>
    <td style="width:40mm; text-align:right; padding-top:0.8mm; font-size:7pt">@if ($b['show_page_numbers'])<b>Page {PAGENO} of {nbpg}</b>@endif</td>
</tr>@if (! $pre && ($b['accreditation'] !== '' || $b['branch_line'] !== '' || ($b['footer_cta'] ?? '') !== ''))<tr><td colspan="2" style="font-size:6.5pt; color:#555555">{!! Text::e(implode(' | ', array_filter([$b['branch_line'], $b['accreditation'], $b['footer_cta'] ?? '']))) !!}</td></tr>@endif</table>
@else
<table class="ft"><tr>
    <td style="vertical-align:top; width:{{ $rw }}mm;">
        <table style="width:100%; @if (! $pre) height:16mm @endif"><tr><td style="vertical-align:top; @if (! $pre) border-top:{{ $preset === 'modern' ? '0.3mm solid '.$b['accent'] : '0.25mm solid #8A8892' }} @endif">
        {{-- a full-width line, then left and right columns on the same rows: number | page, disclaimer | time, the lab's own lines --}}
        <table style="width:100%; "><tr>
            <td style="padding-top:1.2mm; vertical-align:top;">Report No: <b>{{ $doc['meta']['report_no'] }}</b>@if ($ver !== '')&nbsp;{{ $ver }}@endif</td>
            <td style="width:52mm; text-align:right; padding-top:1.2mm; vertical-align:top;">@if ($b['show_page_numbers'])<b style="font-size:8pt">Page {PAGENO} of {nbpg}</b>@endif</td>
        </tr><tr>
            <td style="padding-top:0.5mm; vertical-align:top;">
                @if (! $pre)
                    <div class="grey">{!! Text::e($b['disclaimer']) !!}</div>
                    @foreach (array_merge($b['footer_left'], $b['footer_center']) as $line)<div class="grey">{!! Text::e($line) !!}</div>@endforeach
                    @if ($b['branch_line'] !== '')<div class="grey">{!! Text::e($b['branch_line']) !!}</div>@endif
                    @if ($b['accreditation'] !== '')<div>{!! Text::e($b['accreditation']) !!}</div>@endif
                @endif
            </td>
            <td style="text-align:right; padding-top:0.5mm; vertical-align:top;">
                <div class="grey">Generated on {{ $doc['meta']['generated_at']->format('d-M-Y H:i') }}</div>
                @foreach ($b['footer_right'] as $line)<div class="grey">{!! Text::e($line) !!}</div>@endforeach
            </td>
        </tr></table>
        </td></tr>@if (! $pre)<tr><td style="vertical-align:bottom">
        @if ($b['footer_mode'] === 'image' && $b['footer_image'])
            <img src="{{ $b['footer_image'] }}" style="width:{{ $rw }}mm; height:5mm;" />
        @elseif ($b['footer_mode'] !== 'none' && $b['footer_style'] !== 'plain' && ($b['footer_cta'] ?? '') !== '')
            @if ($preset === 'modern')
                <div style="margin-top:1.5mm; text-align:center; font-size:8pt; font-weight:bold; color:{{ $b['accent'] }}">{!! Text::e($b['footer_cta']) !!}</div>
            @else
                <table style="margin-top:1.5mm"><tr><td class="cta">{!! Text::e($b['footer_cta']) !!}</td></tr></table>
            @endif
        @elseif ($b['footer_mode'] !== 'none' && $b['footer_style'] === 'band')
            <table style="margin-top:1.5mm"><tr><td class="cta">{!! Text::e($b['lab_name']) !!}</td></tr></table>
        @endif
        </td></tr>@endif</table>
    </td>
</tr></table>
@endif
