@use('App\Services\Reports\Pdf\Text')
@php
    $s = $doc['smart'];
    $cat = ['underweight' => ['Below the usual range', 'معمول سے کم'], 'healthy' => ['Within the usual range', 'معمول کی حد میں'], 'overweight' => ['Above the usual range', 'معمول سے زیادہ'], 'obese' => ['Well above the usual range', 'معمول سے کافی زیادہ']];
    $dir = ['low' => ['lower than', 'سے کم'], 'high' => ['higher than', 'سے زیادہ'], 'other' => ['outside', 'سے ہٹ کر']];
@endphp
<table style="width:190mm"><tr>
    <td style="font-size:12pt; font-weight:bold">Your results in plain language</td>
    <td dir="rtl" style="text-align:right"><b class="ur" style="font-size:13pt">آپ کے نتائج آسان زبان میں</b></td>
</tr></table>
<table style="width:190mm; margin-top:1mm; border:0.3mm solid #777777; background-color:#F5F5F5"><tr>
    <td style="padding:1.5mm 2.5mm; width:50%; font-size:8pt">This page is a general guide made from your approved results. It is not a diagnosis. Please discuss your results with your doctor.</td>
    <td dir="rtl" style="padding:1.5mm 2.5mm; width:50%; text-align:right; font-size:8.5pt" class="ur">یہ صفحہ آپ کے منظور شدہ نتائج سے بنائی گئی ایک عمومی رہنمائی ہے۔ یہ تشخیص نہیں ہے۔ اپنے نتائج کے بارے میں اپنے ڈاکٹر سے بات کریں۔</td>
</tr></table>

<table style="width:190mm; margin-top:3mm"><tr>
    <td style="font-size:10pt; font-weight:bold">Worth discussing with your doctor</td>
    <td dir="rtl" style="text-align:right"><b class="ur" style="font-size:11pt">ڈاکٹر سے بات کرنے کی چیزیں</b></td>
</tr></table>
@if ($s['all_clear'])
    <table style="width:190mm"><tr>
        <td style="width:50%; font-size:8.5pt; padding:1mm 0">All the numbers on this report are within their reference ranges.</td>
        <td dir="rtl" class="ur" style="width:50%; text-align:right; font-size:9pt">اس رپورٹ کے تمام نمبر اپنی حوالہ حد کے اندر ہیں۔</td>
    </tr></table>
@else
    <table style="width:190mm; border-collapse:collapse">
    @foreach ($s['attention'] as $a)
        <tr>
            <td style="width:50%; vertical-align:top; border-bottom:0.2mm solid #CCCCCC; padding:1mm 2mm 1mm 0; font-size:8.5pt">
                <b>{!! Text::e($a['name']) !!}</b>: {!! Text::e($a['value'].' '.$a['unit']) !!}
                ({{ $a['critical'] ? 'needs prompt attention' : ($a['borderline'] ? 'borderline' : $dir[$a['direction']][0].' the reference range') }}@if ($a['ref']), range {!! Text::e($a['ref']) !!}@endif)
                @if ($a['meaning_en'])<div style="font-size:7.8pt; color:#444444">{!! Text::e($a['meaning_en']) !!}</div>@endif
            </td>
            <td dir="rtl" style="width:50%; vertical-align:top; border-bottom:0.2mm solid #CCCCCC; padding:1mm 0 1mm 2mm; text-align:right; font-size:9pt" class="ur">
                <b>{!! Text::e($a['name']) !!}</b>: {!! Text::e($a['value'].' '.$a['unit']) !!}
                ({{ $a['critical'] ? 'فوری توجہ درکار ہے' : ($a['borderline'] ? 'سرحدی' : 'حوالہ حد '.$dir[$a['direction']][1]) }})
                @if ($a['meaning_ur'])<div style="font-size:8.4pt; color:#444444">{!! Text::e($a['meaning_ur']) !!}</div>@endif
            </td>
        </tr>
    @endforeach
    </table>
    @if ($s['attention_more'] > 0)<div style="font-size:7.5pt; color:#555555">and {{ $s['attention_more'] }} more: see the main report.</div>@endif
@endif

@if (! empty($s['body']) && $s['body']['adult'])
    @php $bd = $s['body']; @endphp
    <table style="width:190mm; margin-top:3mm"><tr>
        <td style="font-size:10pt; font-weight:bold">Body measurements</td>
        <td dir="rtl" style="text-align:right"><b class="ur" style="font-size:11pt">جسمانی پیمائش</b></td>
    </tr></table>
    <table style="width:190mm; font-size:8.5pt"><tr>
        <td style="width:50%">Height {{ $bd['height_cm'] }} cm, weight {{ $bd['weight_kg'] }} kg (recorded {{ $bd['measured_on'] }}).<br />
            BMI <b>{{ $bd['bmi'] }}</b>: {{ $cat[$bd['category']][0] }}.@if ($bd['bmr'] !== null)<br />Estimated resting energy use (BMR): about <b>{{ $bd['bmr'] }}</b> kcal per day.@endif</td>
        <td dir="rtl" style="width:50%; text-align:right" class="ur">قد {{ $bd['height_cm'] }} سینٹی میٹر، وزن {{ $bd['weight_kg'] }} کلوگرام۔<br />
            باڈی ماس انڈیکس <b>{{ $bd['bmi'] }}</b>: {{ $cat[$bd['category']][1] }}۔@if ($bd['bmr'] !== null)<br />آرام کی حالت میں اندازاً توانائی: تقریباً <b>{{ $bd['bmr'] }}</b> کلو کیلوری روزانہ۔@endif</td>
    </tr></table>
    <div style="font-size:7pt; color:#555555">BMI and BMR are screening estimates for adults and do not apply to everyone (for example during pregnancy or for athletes).</div>
@endif

@if ($s['meanings'] !== [])
    <table style="width:190mm; margin-top:3mm"><tr>
        <td style="font-size:10pt; font-weight:bold">What these tests measure</td>
        <td dir="rtl" style="text-align:right"><b class="ur" style="font-size:11pt">یہ ٹیسٹ کیا ناپتے ہیں</b></td>
    </tr></table>
    <table style="width:190mm; border-collapse:collapse">
    @foreach ($s['meanings'] as $m)
        <tr>
            <td style="width:50%; vertical-align:top; border-bottom:0.2mm solid #DDDDDD; padding:0.8mm 2mm 0.8mm 0; font-size:8pt"><b>{!! Text::e($m['name']) !!}</b>: {!! Text::e($m['en']) !!}</td>
            <td dir="rtl" class="ur" style="width:50%; vertical-align:top; border-bottom:0.2mm solid #DDDDDD; padding:0.8mm 0 0.8mm 2mm; text-align:right; font-size:8.6pt">{!! Text::e($m['ur']) !!}</td>
        </tr>
    @endforeach
    </table>
@endif

<div style="margin-top:3mm; font-size:7pt; color:#555555">Descriptions come from a general reference list prepared for patient information and are not a substitute for medical advice. Always follow your doctor's guidance.</div>
