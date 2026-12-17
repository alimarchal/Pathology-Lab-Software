@use('App\Services\Reports\Pdf\Text')
@php $pre = $b['letterhead_mode'] === 'blank_preprinted'; @endphp
<table class="ft"><tr>
    @if ($b['show_qr'] && $qrUri)
        <td style="width:19mm; padding-top:1.2mm; vertical-align:top;"><img src="{{ $qrUri }}" style="width:16mm; height:16mm" /></td>
    @endif
    <td style="padding-top:1.2mm; vertical-align:top;">
        @if ($b['show_qr'] && $qrUri)<div class="b">To check report authenticity, scan the QR code</div>@endif
        <div>Report No: {{ $doc['meta']['report_no'] }} @if ($doc['meta']['version'] > 1) &nbsp;(Amended, version {{ $doc['meta']['version'] }}) @endif</div>
        @if (! $pre)
            <div class="grey">{!! Text::e($b['disclaimer']) !!}</div>
            @if ($b['accreditation'] !== '')<div>{!! Text::e($b['accreditation']) !!}</div>@endif
            @if ($b['branch_line'] !== '')<div class="grey">{!! Text::e($b['branch_line']) !!}</div>@endif
            @foreach (array_merge($b['footer_left'], $b['footer_center']) as $line)<div class="grey">{!! Text::e($line) !!}</div>@endforeach
        @endif
    </td>
    <td style="width:46mm; text-align:right; padding-top:1.2mm; vertical-align:top;">
        <div class="grey">Generated on {{ $doc['meta']['generated_at']->format('d-M-Y H:i') }}</div>
        @foreach ($b['footer_right'] as $line)<div class="grey">{!! Text::e($line) !!}</div>@endforeach
        @if ($b['show_page_numbers'])<div class="b" style="font-size:8pt">Page {PAGENO} of {nbpg}</div>@endif
    </td>
</tr></table>
@if (! $pre && $b['footer_mode'] === 'image' && $b['footer_image'])
    <img src="{{ $b['footer_image'] }}" style="width:190mm; height:5mm;" />
@elseif (! $pre && $b['footer_mode'] !== 'none' && $b['footer_style'] !== 'plain' && ($b['footer_cta'] ?? '') !== '')
    <div class="cta">{!! Text::e($b['footer_cta']) !!}</div>
@elseif (! $pre && $b['footer_mode'] !== 'none' && $b['footer_style'] === 'band')
    <div class="cta">{!! Text::e($b['lab_name']) !!}</div>
@endif
