@use('App\Services\Reports\Pdf\Text')
{{--
    AI interpretation: short, white, thin lines (laser printers), English on the left and the same in Urdu on the right. The fixed warning always prints.
    Who accepted it and the full analysis stay on record in the system.
--}}
@php
    $en = (bool) ($ai['languages']['en'] ?? true);
    $ur = (bool) ($ai['languages']['ur'] ?? false);
    $follow = implode(', ', (array) ($ai['follow_up'] ?? []));
    $also = array_slice($ai['also_consider'] ?? [], 0, 2);
    $percent = $ai['confidence']['percent'] ?? null;
    // Urdu needs more room than the same English: a wider column keeps both the same height
    $w = $en ? 98.0 : 181.0;
    $sure = $percent === null ? ['', ''] : [" (AI confidence for this report: {$percent}%)", " (اس رپورٹ پر AI کا اعتماد: {$percent}%)"];
    $list = fn (string $k) => implode("\n", array_filter(array_map(fn ($i) => $i[$k] ?? null, $also)));
    $rows = [
        ['Summary', 'خلاصہ', $ai['text']['en'] ?? '', $ai['text']['ur'] ?? ''],
        ['Also consider', 'یہ بھی ممکن ہے', $list('en'), $list('ur')],
    ];
@endphp
<table style="width:190mm; margin-top:2.5mm; border:0.25mm solid #666666; page-break-inside:avoid;"><tr><td style="padding:1mm 2mm">
<table style="width:100%">
<tr>
    @if ($en)<td class="aib-c" style="border-bottom:0.2mm solid #999999; vertical-align:middle"><b style="font-size:9pt">AI interpretation</b>{{ $sure[0] }}</td>@endif
    @if ($ur)<td class="aib-c" dir="rtl" style="text-align:right; border-bottom:0.2mm solid #999999; vertical-align:middle">{!! Text::urduBlock([['AI تشریح'.$sure[1], 8.4, true]], $b, $w) !!}</td>@endif
</tr>
@foreach ($rows as [$titleEn, $titleUr, $bodyEn, $bodyUr])
@if (($en && $bodyEn !== '') || ($ur && $bodyUr !== ''))
<tr>
    @if ($en)<td class="aib-c"><div class="aib-t">{{ $titleEn }}</div>{!! Text::nl2br($bodyEn) !!}</td>@endif
    @if ($ur)<td class="aib-c" dir="rtl" style="width:{{ $w + 3 }}mm; text-align:right">{!! Text::urduBlock([[$titleUr, 7.8, true], [$bodyUr, 7.8, false]], $b, $w) !!}</td>@endif
</tr>
@endif
@endforeach
@if ($follow !== '')<tr>@if ($en)<td class="aib-c" colspan="{{ $ur ? 2 : 1 }}"><b>Suggested tests:</b> {!! Text::e($follow) !!}</td>@else<td class="aib-c" dir="rtl" style="text-align:right">{!! Text::urduBlock([['تجویز کردہ ٹیسٹ: '.$follow, 7.8, false]], $b, $w) !!}</td>@endif</tr>@endif
<tr>
    @if ($en)<td class="aib-c" style="font-size:7pt; border-top:0.2mm solid #999999">{!! Text::e($ai['warning']['en']) !!}</td>@endif
    @if ($ur)<td class="aib-c" dir="rtl" style="text-align:right; font-size:7pt; border-top:0.2mm solid #999999">{!! Text::urduBlock([[$ai['warning']['ur'], 6.8, false]], $b, $w) !!}</td>@endif
</tr>
@if (! empty($ai['note']))<tr><td class="aib-c" dir="rtl" colspan="{{ $en && $ur ? 2 : 1 }}" style="text-align:center; border-top:0.2mm solid #999999">{!! Text::urduBlock([[$ai['note'], 8.0, true]], $b, 181.0, 'center') !!}</td></tr>@endif
</table>
</td></tr></table>
