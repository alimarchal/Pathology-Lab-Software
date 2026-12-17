{{--
    Analyzer pictures on the printed report (CBC histograms + scattergram, urine analyser, ECG / ultrasound / microscope snapshots).
    Expects:  $images  = app(App\Services\Analyzer\Images\ReportImageProvider::class)->forOrderItems($itemIdsOfThisReport[, greyscale: true])
    Pictures arrive only when a person (or the test template) ticked "print on report". Table layout and inline styles only: mPDF has no grid/flex,
    and nothing relies on colour (thin grey frames, black captions) so a black-and-white printout stays readable. Renders nothing when $images is empty.
    Sizes are fixed millimetres computed from each picture's own aspect ratio (a percentage width with a fixed height gets squashed by mPDF).
--}}
@php
    $images = $images ?? [];
    $byKind = [];
    foreach ($images as $i) { $byKind[$i['kind']][] = $i; }
    $histKinds = [['wbc_histogram', 'WBC Histogram'], ['rbc_histogram', 'RBC Histogram'], ['plt_histogram', 'Platelet Histogram']];
    $hist = array_values(array_filter($histKinds, fn ($h) => ! empty($byKind[$h[0]])));
    $scat = $byKind['scattergram'] ?? [];
    $rest = [];
    foreach ($images as $i) { if (! in_array($i['kind'], ['wbc_histogram', 'rbc_histogram', 'plt_histogram', 'scattergram'], true)) { $rest[] = $i; } }
    $frame = 'border: 0.2mm solid #888888; padding: 1mm; background-color: #FFFFFF; text-align: center;';
    $cap = 'text-align: center; font-size: 8pt; font-weight: bold; color: #111111; padding-top: 0.8mm;';
    $fit = function (array $p, float $maxW, float $maxH): array {
        $ratio = max(0.05, (float) ($p['height'] ?? 1)) / max(0.05, (float) ($p['width'] ?? 1));
        $w = $maxW; $h = $w * $ratio;
        if ($h > $maxH) { $h = $maxH; $w = $h / $ratio; }
        return [round($w, 1), round($h, 1)];
    };
    $cols = max(1, count($hist) + (count($scat) > 0 ? 1 : 0));
    $cell = 178 / $cols;                       // A4 content width in mm
    $boxW = min(56, $cell - 6);
@endphp
@if (count($images) > 0)
<div style="margin-top: 3mm;">
    @if (count($hist) > 0 || count($scat) > 0)
        <div style="text-align: center; font-size: 9pt; font-weight: bold; padding-bottom: 1mm; border-bottom: 0.2mm solid #B6B4BE;">Histograms and Scattergram</div>
        <table style="width: 100%; margin-top: 1.5mm;">
            <tr>
                @foreach ($hist as [$kind, $title])
                    @php $p = $byKind[$kind][0]; [$w, $h] = $fit($p, $boxW, 34); @endphp
                    <td style="width: {{ round($cell, 1) }}mm; text-align: center; vertical-align: top;">
                        <div style="{{ $frame }}"><img src="{{ $p['data_uri'] }}" style="width: {{ $w }}mm; height: {{ $h }}mm;" alt="{{ $title }}" /></div>
                        <div style="{{ $cap }}">{{ $title }}</div>
                    </td>
                @endforeach
                @if (count($scat) > 0)
                    @php $p = $scat[0]; [$w, $h] = $fit($p, $boxW, 34); @endphp
                    <td style="width: {{ round($cell, 1) }}mm; text-align: center; vertical-align: top;">
                        <div style="{{ $frame }}"><img src="{{ $p['data_uri'] }}" style="width: {{ $w }}mm; height: {{ $h }}mm;" alt="{{ $p['caption'] }}" /></div>
                        <div style="{{ $cap }}">{{ $p['caption'] }}</div>
                    </td>
                @endif
            </tr>
        </table>
        @foreach (array_slice($scat, 1) as $p)
            @php [$w, $h] = $fit($p, 56, 34); @endphp
            <table style="width: 100%; margin-top: 1.5mm;"><tr><td style="width: 60mm; text-align: center; vertical-align: top;"><div style="{{ $frame }}"><img src="{{ $p['data_uri'] }}" style="width: {{ $w }}mm; height: {{ $h }}mm;" alt="{{ $p['caption'] }}" /></div><div style="{{ $cap }}">{{ $p['caption'] }}</div></td><td></td></tr></table>
        @endforeach
    @endif

    @if (count($rest) > 0)
        @if (count($hist) > 0 || count($scat) > 0)<div style="height: 2mm;"></div>@endif
        <div style="text-align: center; font-size: 9pt; font-weight: bold; padding-bottom: 1mm; border-bottom: 0.2mm solid #B6B4BE;">Images</div>
        <table style="width: 100%; margin-top: 1.5mm;">
            @foreach (array_chunk($rest, 2) as $pair)
                <tr>
                    @foreach ($pair as $p)
                        @php [$w, $h] = $fit($p, 82, 60); @endphp
                        <td style="width: 89mm; text-align: center; vertical-align: top; padding: 1mm;">
                            <div style="{{ $frame }}"><img src="{{ $p['data_uri'] }}" style="width: {{ $w }}mm; height: {{ $h }}mm;" alt="{{ $p['caption'] }}" /></div>
                            <div style="{{ $cap }}">{{ $p['caption'] }}</div>
                        </td>
                    @endforeach
                    @if (count($pair) === 1)<td style="width: 89mm;"></td>@endif
                </tr>
            @endforeach
        </table>
    @endif
</div>
@endif
