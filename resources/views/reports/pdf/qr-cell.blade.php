{{-- The verification QR with its caption. Same image on every page, drawn at the size the QR policy chose (never scaled down here). --}}
<img src="{{ $qr->dataUri() }}" style="width:{{ round($qr->sizeMm, 2) }}mm; height:{{ round($qr->sizeMm, 2) }}mm" />
<div style="font-size:6.2pt; white-space:nowrap; color:#333333; text-align:center; line-height:1.1">Scan to verify / view online</div>
