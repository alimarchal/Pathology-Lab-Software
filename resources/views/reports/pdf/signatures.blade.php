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
{{-- one table row per line of the block, so every signature line and name sits on the same level whatever each person has filled in --}}
@php $w = round((190 - ($cols - 1) * 6) / $cols, 2); @endphp
<table class="sig" style="width:190mm">
<tr>@foreach ($slots as $k => $sg)@if ($k > 0)<td style="width:6mm">&nbsp;</td>@endif
    {{-- a stamped signature image only exists for the approver who switched auto-sign on; everyone else gets a blank line for a wet signature --}}
    <td style="width:{{ $w }}mm; height:9mm; vertical-align:bottom">@if ($sg && ! empty($sg['signature']))<img src="{{ $sg['signature'] }}" style="height:8mm" />@else&nbsp;@endif</td>
@endforeach</tr>
<tr>@foreach ($slots as $k => $sg)@if ($k > 0)<td></td>@endif
    <td class="sname" style="@if ($sg) border-top:0.25mm solid #666666; @endif padding-top:0.8mm; vertical-align:top">{!! $sg ? Text::e($sg['name']) : '&nbsp;' !!}</td>
@endforeach</tr>
<tr>@foreach ($slots as $k => $sg)@if ($k > 0)<td></td>@endif
    <td style="vertical-align:top">@if ($sg)
        @if (! empty($sg['qualification']))<div>{!! Text::e($sg['qualification']) !!}</div>@endif
        @if (! empty($sg['designation']))<div>{!! Text::e($sg['designation']) !!}</div>@endif
        @if (! empty($sg['registration']))<div class="grey">{!! Text::e($sg['registration']) !!}</div>@endif
        @if (! empty($sg['stamped']) && ! empty($sg['ref']))<div class="grey" style="font-size:6.5pt">Digitally signed &middot; Ref {{ $sg['ref'] }}</div>@endif
    @endif</td>
@endforeach</tr>
</table>
@if ($doc['signers'] !== [])
@php
    $stampedN = count(array_filter($doc['signers'], fn ($x) => ! empty($x['stamped'])));
    $at = ! empty($doc['signers'][0]['signed_at']) ? ' on '.$doc['signers'][0]['signed_at'] : '';
    $by = ($doc['approved_by'] ?? []) !== [] ? 'Results approved by '.implode(', ', $doc['approved_by']).'. ' : '';
@endphp
<div class="grey" style="text-align:center; font-size:7pt; padding-top:1.5mm">{!! Text::e($by) !!}
@if ($stampedN === count($doc['signers']))Electronically verified and signed{{ $at }}. No physical signature is required.
@elseif ($stampedN > 0)Electronically verified{{ $at }}. Signatories without a digital stamp sign above where required.
@else Electronically verified{{ $at }}. The authorised signatory signs above where required.
@endif
</div>
@endif
