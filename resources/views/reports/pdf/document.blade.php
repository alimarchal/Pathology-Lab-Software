<html>
<head><style>{!! $css !!}</style></head>
<body>
<htmlpageheader name="hfirst">@include('reports.pdf.header-first')</htmlpageheader>
<htmlpageheader name="hcont">@include('reports.pdf.header-cont')</htmlpageheader>
<htmlpagefooter name="pfooter">@include('reports.pdf.footer')</htmlpagefooter>
@if ($b['letterhead_mode'] !== 'blank_preprinted')@include('reports.pdf.patient')@endif
@foreach ($doc['sections'] as $i => $s)
    @if ($i > 0 && (! empty($s['page_break_before']) || ($b['page_break_per_department'] && ($doc['sections'][$i - 1]['department'] ?? null) !== ($s['department'] ?? null))))<!--keep:0--><pagebreak />@endif
    @php $layout = $s['layout'] ?? 'lab'; $tailK = $loop->last ? (int) ($doc['_tail'] ?? 0) : 0; @endphp
    @if (in_array($layout, ['lab', 'semen'], true))@include('reports.pdf.section-lab')
        @if (! empty($s['analyzer_images']))<div style="page-break-inside:avoid">@include('reports.pdf.partials.analyzer-images', ['images' => $s['analyzer_images']])</div>@endif
    @elseif ($layout === 'culture')@include('reports.pdf.section-culture')
    @else @include('reports.pdf.section-narrative')
    @endif
@endforeach
@if (! empty($doc['range_source']))<div style="margin-top:2mm; font-size:7pt; color:#444444">{!! \App\Services\Reports\Pdf\Text::e($doc['range_source']) !!}</div>@endif
@if (! empty($doc['ranges_unreviewed']))
@php $noteLang = $doc['note_language'] ?? 'both'; @endphp
<table style="width:100%; margin-top:1.5mm" data-footer="ranges-unreviewed"><tr>
    @if ($noteLang !== 'ur')<td style="width:{{ $noteLang === 'en' ? 100 : 50 }}%; font-size:6.5pt; color:#555555; vertical-align:top">{{ \App\Services\Catalog\ClinicalSignoffService::FOOTER_EN }}.</td>@endif
    @if ($noteLang !== 'en')<td dir="rtl" class="ur" style="width:{{ $noteLang === 'ur' ? 100 : 50 }}%; font-size:7.5pt; color:#555555; text-align:right; vertical-align:top">{!! \App\Services\Reports\Pdf\Text::urduBlock([[\App\Services\Catalog\ClinicalSignoffService::FOOTER_UR.'۔', 7.0, false]], $b, $noteLang === 'ur' ? 187.0 : 92.0) !!}</td>@endif
</tr></table>
@endif
</body>
</html>
