{{-- QR cell of a letterhead: the code on page 1, the same empty space on the pages after it (every page looks alike). --}}
@if ($qr)
@if (empty($cont))@include('reports.pdf.qr-cell')@else<img src="{{ \App\Services\Reports\Pdf\Text::BLANK }}" style="width:1mm; height:{{ round($qr->sizeMm + 4.3, 1) }}mm" />@endif
@endif
