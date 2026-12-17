@use('App\Services\Reports\Pdf\Text')
@php
    $n = max(1, count($doc['signers']));
    $cols = max(3, min($n, 4));
    $layout = $b['signature_layout'];
    $align = match (true) { $n >= 3 => null, $layout === 'left' => 'left', $layout === 'center' => 'center', default => 'right' };
    $slots = $doc['signers'];
    if ($align !== null && $n < 3) {
        $pad = array_fill(0, 3 - $n, null);
        $slots = match ($align) { 'left' => array_merge($slots, $pad), 'center' => array_merge([null], $slots, [null]), default => array_merge($pad, $slots) };
        if ($align === 'center' && $n === 2) { $slots = [$doc['signers'][0], null, $doc['signers'][1]]; }
        $cols = 3;
    }
@endphp
<table class="sig" style="width:190mm"><tr>
@foreach ($slots as $sg)
    <td style="width:{{ 100 / $cols }}%">
        @if ($sg)
            @if (! empty($sg['signature']))<img src="{{ $sg['signature'] }}" style="height:10mm" /><br />@else<div style="height:10mm">&nbsp;</div>@endif
            <div class="sname" style="border-top:0.2mm solid #888888; padding-top:0.6mm">{!! Text::e($sg['name']) !!}</div>
            @if (! empty($sg['qualification']))<div>{!! Text::e($sg['qualification']) !!}</div>@endif
            @if (! empty($sg['designation']))<div>{!! Text::e($sg['designation']) !!}</div>@endif
            @if (! empty($sg['registration']))<div class="grey">{!! Text::e($sg['registration']) !!}</div>@endif
        @else
            &nbsp;
        @endif
    </td>
@endforeach
</tr></table>
@if ($doc['signers'] !== [])
<div style="text-align:center; font-size:7pt; color:#555555; padding-top:1mm">Electronically verified and signed{{ ! empty($doc['signers'][0]['signed_at']) ? ' on '.$doc['signers'][0]['signed_at'] : '' }}. No physical signature is required.</div>
@endif
