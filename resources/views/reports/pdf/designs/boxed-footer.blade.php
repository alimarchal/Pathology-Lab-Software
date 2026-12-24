{{-- Footer of the boxed letterhead: the same thin frame - this report on top, the laboratory below. --}}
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
    // short texts side by side, as many as fit on a line, the lines about equally long: no separator or single item left over
    $pack = function (array $items, float $chars, string $sep = '|') {
        $fill = function (float $max) use ($items) {
            $rows = [];
            foreach ($items as $i) {
                $k = array_key_last($rows);
                if ($k !== null && mb_strlen(implode('     ', $rows[$k])) + 5 + mb_strlen($i) <= $max) { $rows[$k][] = $i; } else { $rows[] = [$i]; }
            }

            return $rows;
        };
        $rows = $fill($chars);
        for ($max = $chars - 2; $max > 20 && count($next = $fill($max)) === count($rows); $max -= 2) { $rows = $next; }

        return array_map(fn (array $row) => implode(' &nbsp;'.$sep.'&nbsp; ', array_map(fn ($l) => Text::e($l), $row)), $rows);
    };
    $frame = '0.25mm solid '.($mono ? '#000000' : '#8A8892');
    $lines = $pack($has([...$b['footer_left'], ...$b['footer_center'], ...$b['footer_right'], $b['branch_line'], $b['accreditation']]), 143);
@endphp
<table class="ft" style="width:190mm"><tr><td style="border:{{ $frame }}; padding:0;">
    <table style="width:189.4mm"><tr>
        <td style="width:80mm; border-right:{{ $frame }}; padding:0.8mm 2mm;">{!! $no !!}</td>
        <td style="width:{{ $page !== '' ? 69.4 : 109.4 }}mm;@if ($page !== '') border-right:{{ $frame }};@endif padding:0.8mm 2mm; text-align:center;">{{ $made }}</td>
        @if ($page !== '')<td style="width:40mm; padding:0.8mm 2mm; text-align:center;">{!! $page !!}</td>@endif
    </tr></table>
    <table style="width:189.4mm"><tr><td style="border-top:{{ $frame }}; padding:0.8mm 2mm; color:{{ $soft }}">
        <div>{!! Text::e($b['disclaimer']) !!}</div>
        @foreach ($lines as $l)<div>{!! $l !!}</div>@endforeach
        @if ($cta !== '')<div style="font-weight:bold; color:{{ $b['accent'] }}">{!! Text::e($cta) !!}</div>@endif
    </td></tr></table>
</td></tr></table>
