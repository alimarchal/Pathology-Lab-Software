{{-- Footer of the hospital letterhead: the report number in the middle, the laboratory on both sides, the invitation line centred. --}}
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
    $right = $has([$b['branch_line'], $b['accreditation'], ...$b['footer_right']]);
@endphp
<table class="ft" style="width:190mm"><tr>
    <td style="width:65mm; border-top:0.4mm solid {{ $b['accent'] }}; padding-top:1mm; color:{{ $soft }}">{{ $made }}</td>
    <td style="width:60mm; border-top:0.4mm solid {{ $b['accent'] }}; padding-top:1mm; text-align:center;">{!! $no !!}</td>
    <td style="width:65mm; border-top:0.4mm solid {{ $b['accent'] }}; padding-top:1mm; text-align:right;">{!! $page !!}</td>
</tr></table>
<table class="ft" style="width:190mm"><tr><td style="padding-top:0.5mm; text-align:center; color:{{ $soft }}">{!! Text::e($b['disclaimer']) !!}</td></tr></table>
@if ($left !== [] || $right !== [])
<table class="ft" style="width:190mm"><tr>
    <td style="width:105mm; vertical-align:top; padding-top:0.5mm; padding-right:3mm; color:{{ $soft }}">@foreach ($left as $l)<div>{!! Text::e($l) !!}</div>@endforeach</td>
    <td style="width:85mm; vertical-align:top; padding-top:0.5mm; text-align:right; color:{{ $soft }}">@foreach ($right as $l)<div>{!! Text::e($l) !!}</div>@endforeach</td>
</tr></table>
@endif
@if ($cta !== '')<table class="ft" style="width:190mm"><tr><td style="padding-top:0.5mm; text-align:center; font-size:7.6pt; font-weight:bold; color:{{ $b['accent'] }}">{!! Text::e($cta) !!}</td></tr></table>@endif
