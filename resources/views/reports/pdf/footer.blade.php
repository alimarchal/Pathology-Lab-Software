@use('App\Services\Reports\Pdf\Text')
@php $pre = $b['letterhead_mode'] === 'blank_preprinted'; @endphp
@php $rw = $qr ? round(190 - $qr->sizeMm - 3, 1) : 190; @endphp
{{-- QR on the left, text + coloured band to its right: the footer is only as tall as the QR itself. --}}
<table class="ft"><tr>
    @if ($qr)
        <td style="width:{{ round($qr->sizeMm + 3, 1) }}mm; padding-top:0.5mm; vertical-align:top;"><img src="{{ $qr->dataUri() }}" style="width:{{ round($qr->sizeMm, 2) }}mm; height:{{ round($qr->sizeMm, 2) }}mm" /></td>
    @endif
    <td style="vertical-align:top; width:{{ $rw }}mm;">
        <table style="width:100%; height:{{ $qr ? round($qr->sizeMm, 1) : 18 }}mm"><tr><td style="vertical-align:top">
        <table><tr>
            <td style="padding-top:1.2mm; vertical-align:top;">
                @if ($qr)<div class="b">To check report authenticity, scan the QR code</div>@endif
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
        </td></tr><tr><td style="vertical-align:bottom">
        @if (! $pre && $b['footer_mode'] === 'image' && $b['footer_image'])
            <img src="{{ $b['footer_image'] }}" style="width:{{ $rw }}mm; height:5mm;" />
        @elseif (! $pre && $b['footer_mode'] !== 'none' && $b['footer_style'] !== 'plain' && ($b['footer_cta'] ?? '') !== '')
            <table style="margin-top:1.5mm"><tr><td class="cta">{!! Text::e($b['footer_cta']) !!}</td></tr></table>
        @elseif (! $pre && $b['footer_mode'] !== 'none' && $b['footer_style'] === 'band')
            <table style="margin-top:1.5mm"><tr><td class="cta">{!! Text::e($b['lab_name']) !!}</td></tr></table>
        @endif
        </td></tr></table>
    </td>
</tr></table>
