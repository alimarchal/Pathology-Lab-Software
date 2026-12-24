{{-- Footer of the two-column letterhead: the laboratory on the left, this report on the right, the same vertical hairline. --}}
@use('App\Services\Reports\Pdf\Text')
@php
    $mono = ($b['colour_mode'] ?? 'colour') === 'mono';
    $soft = $mono ? '#000000' : '#555555';
    $line = $mono ? '#000000' : '#B6B4BE';
    $ver = $doc['meta']['version'] > 1 ? ' (Amended, v'.$doc['meta']['version'].')' : '';
    $no = 'Report No: <b>'.Text::e($doc['meta']['report_no']).'</b>'.$ver;
    $page = $b['show_page_numbers'] ? '<b>Page {PAGENO} of {nbpg}</b>' : '';
    $made = 'Generated on '.$doc['meta']['generated_at']->format('d-M-Y H:i');
    $has = fn (array $l) => array_values(array_filter($l, fn ($v) => trim((string) $v) !== ''));
    $cta = $b['footer_cta'] ?? '';
    $lines = $has([...$b['footer_left'], ...$b['footer_center'], $b['branch_line'], $b['accreditation']]);
@endphp
<table class="ft" style="width:190mm"><tr>
    <td style="width:136mm; border-top:0.3mm solid {{ $b['accent'] }}; padding-top:1mm; height:1mm; font-size:1pt; line-height:1">&nbsp;</td>
    <td style="width:54mm; border-top:0.3mm solid {{ $b['accent'] }}; padding-top:1mm; height:1mm; font-size:1pt; line-height:1">&nbsp;</td>
</tr><tr>
    <td style="width:136mm; vertical-align:top; padding-right:3mm; border-right:0.2mm solid {{ $line }}; color:{{ $soft }}">
        <div>{!! Text::e($b['disclaimer']) !!}</div>
        @foreach ($lines as $l)<div>{!! Text::e($l) !!}</div>@endforeach
        @if ($cta !== '')<div style="font-weight:bold; color:{{ $b['accent'] }}">{!! Text::e($cta) !!}</div>@endif
    </td>
    <td style="width:54mm; vertical-align:top; padding-left:4mm;">
        <div>{!! $no !!}</div>
        <div style="color:{{ $soft }}">{{ $made }}</div>
        @if ($page !== '')<div>{!! $page !!}</div>@endif
        @foreach ($has($b['footer_right']) as $l)<div style="color:{{ $soft }}">{!! Text::e($l) !!}</div>@endforeach
    </td>
</tr></table>
