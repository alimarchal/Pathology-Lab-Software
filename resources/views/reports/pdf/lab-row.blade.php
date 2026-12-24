@use('App\Services\Reports\Pdf\Text')
@use('App\Services\Reports\Pdf\Sparkline')
@use('App\Services\Reports\Pdf\Arrow')
@php $abn = ! in_array($r['flag'] ?? 'normal', ['normal', null, ''], true);
    // a sentence instead of a range ("use the manufacturer insert") is set small beside earlier-visit columns, so the row stays short
    $longRef = ! empty($visits) && mb_strlen((string) ($r['ref'] ?? '')) > 34 && ! str_contains((string) $r['ref'], "\n"); @endphp
<tr @if ($abn) class="abn" @endif @if (! empty($keepNext)) style="page-break-after:avoid" @endif>
    <td style="width:{{ $w[0] }}%">{!! Text::e($r['name']) !!}@if ($b['show_method_line'] && ! ($dense ?? false) && ! $mcol && empty($oneMethod) && ! empty($r['method']))@php $inlineMethod = mb_strlen((string) $r['name']) + mb_strlen((string) $r['method']) * 0.65 + 2 + (! empty($visits) ? 0.4 * preg_match_all('/[MW]/', (string) $r['name']) + 0.15 * preg_match_all('/[A-Z]/', (string) $r['name']) : 0) <= (! empty($visits) ? $w[0] * 1.2275 : 37); @endphp{{-- the method shares the name's line when both fit (saves a line per row); long ones stack under the name --}}@if ($inlineMethod)<span class="method" style="white-space:nowrap">&nbsp;&middot; {!! Text::e($r['method']) !!}</span>@else<div class="method">{!! Text::e($r['method']) !!}</div>@endif @endif</td>
    @if ($mcol)<td class="ref" style="width:{{ $w[1] }}%{{ ! empty($visits) ? '; font-size:7.2pt' : '' }}">{!! Text::e($r['method'] ?? '') !!}</td>@endif
    <td class="val {{ $r['flag_class'] ?? '' }}" style="width:{{ $w[2] }}%">{!! Text::nl2br($r['value']) !!}</td>
    <td class="{{ $r['flag_class'] ?? '' }}" style="width:{{ $w[3] }}%; font-size:{{ $short ? 7.8 : 8.5 }}pt; white-space:nowrap">{!! Text::flagWord($r['flag_word'] ?? '', $short) !!}</td>
    <td class="ref" style="width:{{ $w[4] }}%{{ $longRef ? '; font-size:6.8pt; line-height:1.15' : '' }}">{!! Text::nl2br($r['ref'] ?? '') !!}@if (! empty($r['range_bar']))<div style="margin-top:0.4mm"><img src="{{ $r['range_bar'] }}" style="width:22mm; height:2.5mm" /></div>@endif</td>
    <td class="unit" style="width:{{ $w[5] }}%{{ ! empty($visits) && mb_strlen((string) ($r['unit'] ?? '')) > 8 ? '; font-size:7.4pt' : '' }}">{!! Text::unit($r['unit'] ?? '') !!}</td>
    @if ($trend)
        @php
            $hist = $r['history'] ?? [];
            $last = $hist !== [] ? $hist[count($hist) - 1] : (! empty($r['prev']) ? ['value' => $r['prev']['value'], 'numeric' => null, 'date' => $r['prev']['date']] : null);
            $dir = null;
            if ($last && ($last['numeric'] ?? null) !== null && ($r['numeric'] ?? null) !== null && (float) $last['numeric'] != 0.0) {
                $chg = ($r['numeric'] - $last['numeric']) / abs($last['numeric']);
                $dir = $chg > 0.03 ? 'up' : ($chg < -0.03 ? 'down' : 'flat');
            }
            $spark = count($hist) < 2 || $short ? null : Sparkline::dataUri([...array_map(fn ($h) => $h['numeric'], $hist), $r['numeric'] ?? null], $r['low'] ?? null, $r['high'] ?? null);
        @endphp
        <td class="prev" style="width:{{ $w[6] }}%">
            @if ($last)
                <span class="pv">{!! Text::e(\Illuminate\Support\Str::limit($last['value'], 12, '.')) !!}</span> <span class="small">{{ $last['date'] }}</span>@if ($dir) {!! Arrow::img($dir, 1.9, '#222222') !!}@endif
                @if ($spark || (count($hist) > 1 && ! $short))
                    <table style="margin-top:0.4mm"><tr>
                        <td style="width:16mm; padding:0">@if ($spark)<img src="{{ $spark }}" style="width:15.5mm; height:4.2mm" />@endif</td>
                        @if (count($hist) > 1 && ! $short)<td class="small" style="padding:0 0 0 1mm; font-size:6.3pt; line-height:1.1">{{ $hist[0]['date'] }} to {{ $hist[count($hist) - 1]['date'] }}</td>@endif
                    </tr></table>
                    @if (count($hist) > 1 && ! $short)<div class="small" style="font-size:6.3pt; line-height:1.1">{!! Text::e(implode(' > ', array_map(fn ($h) => \Illuminate\Support\Str::limit($h['value'], 9, '.'), $hist))) !!}</div>@endif
                @endif
            @endif
        </td>
    @endif
    @foreach ($visits ?? [] as $vi => $date)
        @php $was = \Illuminate\Support\Str::limit((string) ($r['earlier'][$vi]['value'] ?? ''), 40, '...'); @endphp
        <td class="prev" style="width:{{ $vw }}%{{ mb_strlen($was) > 9 ? '; font-size:6.6pt; line-height:1.1' : '' }}">{!! Text::e($was) !!}</td>
    @endforeach
    @if ($graph ?? false)<td class="prev" style="width:{{ $gw }}%">@if (! empty($r['graph']))<img src="{{ $r['graph'] }}" style="width:15mm; height:4mm" />@endif</td>@endif
</tr>
