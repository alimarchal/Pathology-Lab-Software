{{-- Footer of the corporate letterhead: the report's own details in one ruled row, the laboratory in two columns below. --}}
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
    $left = $has([...$b['footer_left'], ...$b['footer_center']]);
    $right = $has([$b['accreditation'], $b['branch_line'], ...$b['footer_right']]);
@endphp
<table class="ft" style="width:190mm"><tr>
    <td style="width:80mm; border-top:0.4mm solid {{ $b['accent'] }}; border-bottom:0.2mm solid {{ $line }}; padding:0.8mm 0;">{!! $no !!}</td>
    <td style="width:70mm; border-top:0.4mm solid {{ $b['accent'] }}; border-bottom:0.2mm solid {{ $line }}; padding:0.8mm 0; color:{{ $soft }}">{{ $made }}</td>
    <td style="width:40mm; border-top:0.4mm solid {{ $b['accent'] }}; border-bottom:0.2mm solid {{ $line }}; padding:0.8mm 0; text-align:right;">{!! $page !!}</td>
</tr></table>
<table class="ft" style="width:190mm"><tr><td style="padding-top:0.8mm; color:{{ $soft }}">{!! Text::e($b['disclaimer']) !!}</td></tr></table>
@if ($left !== [] || $right !== [] || $cta !== '')<table class="ft" style="width:190mm"><tr>
    <td style="width:120mm; vertical-align:top; padding-top:0.4mm; padding-right:3mm;">@foreach ($left as $l)<div>{!! Text::e($l) !!}</div>@endforeach
        @if ($cta !== '')<div style="font-weight:bold; color:{{ $b['accent'] }}">{!! Text::e($cta) !!}</div>@endif</td>
    <td style="width:70mm; vertical-align:top; padding-top:0.4mm; text-align:right;">@foreach ($right as $l)<div>{!! Text::e($l) !!}</div>@endforeach</td>
</tr></table>@endif
