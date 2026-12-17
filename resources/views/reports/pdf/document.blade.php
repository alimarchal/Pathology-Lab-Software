<html>
<head><style>{!! $css !!}</style></head>
<body>
<htmlpageheader name="hfirst">@include('reports.pdf.header-first')</htmlpageheader>
<htmlpageheader name="hcont">@include('reports.pdf.header-cont')</htmlpageheader>
<htmlpagefooter name="pfooter">@include('reports.pdf.footer')</htmlpagefooter>
@include('reports.pdf.patient')
@foreach ($doc['sections'] as $i => $s)
    @if ($i > 0 && (! empty($s['page_break_before']) || ($b['page_break_per_department'] && ($doc['sections'][$i - 1]['department'] ?? null) !== ($s['department'] ?? null))))<pagebreak />@endif
    @php $layout = $s['layout'] ?? 'lab'; @endphp
    @if (in_array($layout, ['lab', 'semen'], true))@include('reports.pdf.section-lab')
    @elseif ($layout === 'culture')@include('reports.pdf.section-culture')
    @else @include('reports.pdf.section-narrative')
    @endif
@endforeach
</body>
</html>
