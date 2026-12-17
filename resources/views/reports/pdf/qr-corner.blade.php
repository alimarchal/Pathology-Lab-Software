{{-- Pre-printed paper: nothing of ours in the reserved area; the QR sits at the top-right just inside it. --}}
<table style="width:190mm"><tr><td>&nbsp;</td><td style="width:{{ max(31.0, round($qr->sizeMm + 2, 1)) }}mm; text-align:center; vertical-align:top;">@include('reports.pdf.qr-cell')</td></tr></table>
