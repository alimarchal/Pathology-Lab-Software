{{-- The verification QR with its caption. Same image on every page, drawn at the size the QR policy chose (never scaled down here). --}}
{{-- clear space above the caption, and below it before the coloured line of the letterhead --}}
<table style="width:100%"><tr><td style="text-align:center; font-size:1pt; line-height:1"><img src="{{ $qr->dataUri() }}" style="width:{{ round($qr->sizeMm, 2) }}mm; height:{{ round($qr->sizeMm, 2) }}mm" /></td></tr>
<tr><td style="font-size:6.2pt; white-space:nowrap; text-align:center; line-height:1.1; padding:0.5mm 0 1.2mm 0">Scan to verify / view online</td></tr></table>
