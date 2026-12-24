@use('App\Services\Reports\Pdf\Text')
@php
    $en = (bool) ($ai['languages']['en'] ?? true);
    $ur = (bool) ($ai['languages']['ur'] ?? false);
    $lbl = ['low' => ['Low', 'کم'], 'medium' => ['Medium', 'درمیانہ'], 'high' => ['High', 'زیادہ']];
    $conf = $ai['confidence'] ?? null;
    $cl = $lbl[strtolower((string) ($conf['label'] ?? ''))] ?? [ucfirst((string) ($conf['label'] ?? '')), (string) ($conf['label'] ?? '')];
    $edited = ($ai['decision'] ?? '') === 'edited';
    $at = ! empty($ai['reviewed_at']) ? \Carbon\CarbonImmutable::parse($ai['reviewed_at'])->setTimezone((string) ($ai['timezone'] ?? 'UTC'))->format('d-M-Y H:i') : null;
    // one row = the same content in English (left, LTR) and Urdu (right, RTL)
    $row = function (string $titleEn, string $titleUr, ?string $bodyEn, ?string $bodyUr) use ($en, $ur) {
        if (($bodyEn === null || $bodyEn === '' || ! $en) && ($bodyUr === null || $bodyUr === '' || ! $ur)) { return ''; }
        $l = $en ? '<div class="aib-t">'.Text::e($titleEn).'</div><div>'.Text::nl2br((string) $bodyEn).'</div>' : '';
        $r = $ur ? '<div class="aib-t">'.Text::e($titleUr).'</div><div>'.Text::nl2br((string) $bodyUr).'</div>' : '';
        return '<tr><td class="aib-c" style="width:50%">'.$l.'</td><td class="aib-c aib-r" dir="rtl" style="width:50%; text-align:right">'.$r.'</td></tr>';
    };
    $list = fn (array $items, string $k) => implode("\n", array_map(fn ($i) => '- '.($i[$k] ?? ''), array_filter($items, fn ($i) => ! empty($i[$k]))));
@endphp
<table style="width:190mm; margin-top:3mm; border:0.4mm solid #444444; background-color:#F0F0F0; page-break-inside:avoid;"><tr><td style="padding:2mm 3mm">
    <div style="text-align:center; font-size:11pt; font-weight:bold; padding-bottom:1mm">Interpretation</div>
    <table style="width:100%"><tr>
        <td style="vertical-align:middle"><span style="background-color:#222222; color:#FFFFFF; font-weight:bold; font-size:8pt; padding:0.4mm 1.6mm">&nbsp;AI&nbsp;</span>
            <b style="font-size:9.5pt">&nbsp;AI-generated interpretation</b></td>
        <td dir="rtl" style="text-align:right; vertical-align:middle"><b class="ur" style="font-size:11pt">مصنوعی ذہانت سے تیار کردہ تشریح</b></td>
    </tr></table>
    <table style="width:100%; margin-top:1mm; background-color:#FFFFFF; border:0.25mm solid #777777"><tr>
        <td class="aib-c" style="width:50%; font-size:7.6pt; font-weight:bold">{!! Text::e($ai['warning']['en']) !!}</td>
        <td class="aib-c" dir="rtl" style="width:50%; text-align:right; font-size:8pt; font-weight:bold">{!! Text::e($ai['warning']['ur']) !!}</td>
    </tr></table>
    <table style="width:100%; margin-top:1mm">
        {!! $row('Summary', 'خلاصہ', $ai['text']['en'] ?? null, $ai['text']['ur'] ?? null) !!}
        {!! $row('Also consider', 'ان امکانات پر بھی غور کریں', $list($ai['also_consider'] ?? [], 'en'), $list($ai['also_consider'] ?? [], 'ur')) !!}
        {!! $row('What could make this wrong', 'یہ تجزیہ کن وجوہات سے غلط ہو سکتا ہے', $list($ai['could_be_wrong'] ?? [], 'en'), $list($ai['could_be_wrong'] ?? [], 'ur')) !!}
        {!! $row('Key points', 'اہم نکات', $ai['doctor_note']['en'] ?? null, $ai['doctor_note']['ur'] ?? null) !!}
    </table>
    <table style="width:100%; margin-top:1mm; border-top:0.25mm solid #777777"><tr>
        <td class="aib-c" style="width:50%; font-size:7.6pt">
            @if ($conf)<b>Confidence:</b> {{ $cl[0] }} ({{ $conf['percent'] }}%)@if (($conf['models'] ?? 2) > 1) &nbsp;|&nbsp; <b>Models:</b> {{ ! empty($conf['models_disagree']) ? 'disagree - treat with extra caution' : 'agree' }}@endif<br />@endif
            <b>{{ $edited ? 'Edited and accepted by' : 'Accepted by' }}:</b> {!! Text::e($ai['reviewed_by'] ?? 'the reporting doctor') !!}{{ $at ? ' on '.$at : '' }}
        </td>
        <td class="aib-c" dir="rtl" style="width:50%; text-align:right; font-size:8pt">
            @if ($conf){!! Text::e('اعتماد: '.$cl[1]) !!} ({{ $conf['percent'] }}%)@if (($conf['models'] ?? 2) > 1) &nbsp;|&nbsp; {!! Text::e('ماڈلز: '.(! empty($conf['models_disagree']) ? 'ماڈلز میں اختلاف ہے، مزید احتیاط کریں' : 'ماڈلز متفق ہیں')) !!}@endif<br />@endif
            {!! Text::e(($edited ? 'ڈاکٹر نے ترمیم کے بعد قبول کیا' : 'ڈاکٹر نے قبول کیا').': '.($ai['reviewed_by'] ?? '')) !!}
        </td>
    </tr></table>
</td></tr></table>
