@php
    /** @var array $b */
    $mm = fn ($v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.').'mm';
    $preset = $b['preset'] ?? 'classic';
    $k = max(0.7, min(1.4, $b['font_size'] / 10));
    $pt = fn ($v) => rtrim(rtrim(number_format($v * $k, 2, '.', ''), '0'), '.').'pt';
    // dense = the Compact preset, and pre-printed paper (its blank header/footer areas leave less room, so the rows tighten up to keep one page)
    $dense = $preset === 'compact' || $b['letterhead_mode'] === 'blank_preprinted' || ! empty($b['tight']); // tight: see ReportRenderer::render()
    $rowFs = $dense ? 8.5 : ($preset === 'modern' ? 9.4 : 9.2);
    $rowPad = $dense ? '0.15mm 1mm' : ($preset === 'modern' ? '0.25mm 1.2mm' : '0.22mm 1mm');
    $tint = \App\Services\Reports\Pdf\Text::tint($b['accent'], 0.10);
    $tint2 = \App\Services\Reports\Pdf\Text::tint($b['accent'], 0.18);
@endphp
@php $mono = ($b['colour_mode'] ?? 'colour') === 'mono'; @endphp
@page { size: A4; margin-left: 10mm; margin-right: 10mm; margin-top: {{ $mm($marginTopCont) }}; margin-bottom: {{ $mm($marginBottom) }}; margin-header: {{ $mm($marginHeader) }}; margin-footer: {{ $mm($marginFooter) }}; header: html_hcont; footer: html_pfooter; }
@page :first { margin-top: {{ $mm($marginTopFirst) }}; header: html_hfirst; footer: html_pfooter; }
body { font-family: {{ $b['font'] }}, notosans; font-size: {{ $b['font_size'] }}pt; color: #111111; line-height: {{ ! empty($b['urdu_primary']) ? $b['urdu_lh'] : 1.25 }}; }
{!! $b['urdu_css'] ?? '.ur { font-family: lateef; font-size: 1.3em; line-height: 1.9; }' !!}
.aib-c { font-size: 8.2pt; padding: 0.8mm 1.4mm; vertical-align: top; line-height: 1.2; }
.aib-t { font-weight: bold; font-size: 8pt; color: #222222; padding-bottom: 0.3mm; }
p { margin: 0; padding: 0; }
table { border-collapse: collapse; width: 100%; }
td, th { vertical-align: top; padding: 0; }
.grey { color: #555555; }
.small { font-size: 7pt; }
.b { font-weight: bold; }
.hair { border-bottom: 0.2mm solid #B6B4BE; }

/* header */
.lab-name { font-size: 21pt; font-weight: bold; color: {{ $b['accent'] }}; line-height: 1.05; }
.lab-tag { font-size: 8.5pt; color: #555555; }
.lab-line { font-size: 8pt; color: #333333; }
.band { background-color: {{ $b['accent'] }}; color: #FFFFFF; }
.band .lab-name, .band .lab-tag, .band .lab-line { color: #FFFFFF; }

/* patient strip */
.pt td { padding: 1.2mm 2mm; font-size: 8.5pt; }
.ptname { font-size: 14pt; font-weight: bold; }
.mcard { background-color: {{ $tint }}; border-radius: 2.2mm; padding: 1.4mm 3mm; }
.mlbl { font-size: 6.6pt; color: #555555; text-transform: uppercase; letter-spacing: 0.15mm; }
.mval { font-size: 9pt; font-weight: bold; padding-bottom: 0.7mm; }
.pt-l { width: 38%; border-right: 0.2mm solid #B6B4BE; }
.pt-m { width: 31%; border-right: 0.2mm solid #B6B4BE; }
.pt-r { width: 31%; }
.lbl { color: #555555; }
.strip { border-top: 0.2mm solid #B6B4BE; border-bottom: 0.2mm solid #B6B4BE; }

/* result table */
.title { page-break-after: avoid; text-align: center; font-size: {{ $pt($preset === 'compact' ? 10.5 : 12) }}; font-weight: bold; padding-top: {{ $preset === 'compact' ? '1.6mm' : ($preset === 'modern' ? '2.4mm' : '2.2mm') }}; padding-bottom: 1.2mm; }
@if ($preset === 'modern')
.title { text-align: left; color: {{ $b['accent'] }}; font-size: {{ $pt(13) }}; padding-top: 4mm; padding-bottom: 0.6mm; border-bottom: 0.5mm solid {{ $b['accent'] }}; }
@endif
.sub { page-break-after: avoid; text-align: {{ $preset === 'modern' ? 'left' : 'center' }}; font-size: {{ $pt(8) }}; color: #555555; padding-bottom: 1mm; {{ $preset === 'modern' ? 'padding-top:1mm;' : '' }} }
.res { margin-top: 1mm; }
.res th { font-size: {{ $pt($preset === 'compact' ? 7.8 : 8.5) }}; font-weight: bold; text-align: left; padding: {{ $preset === 'compact' ? '0.6mm 1mm' : '0.9mm 1mm' }}; border-top: 0.25mm solid #333333; border-bottom: 0.25mm solid #333333; }
@if ($preset === 'modern')
.res th { background-color: {{ $tint }}; border-top: 0; border-bottom: 0.4mm solid {{ $b['accent'] }}; padding: 1mm 1.2mm; }
@elseif ($preset === 'compact')
.res th { border-top: 0; border-bottom: 0.3mm solid #333333; }
@endif
.res td { padding: {{ $rowPad }}; border-bottom: 0.15mm solid {{ $preset === 'modern' ? '#ECECF0' : '#E3E2E8' }}; font-size: {{ $pt($rowFs) }}; line-height: {{ $dense ? '1.05' : '1.12' }}; }
.res tr { page-break-inside: avoid; }
.res .grp td { font-weight: bold; text-transform: uppercase; font-size: {{ $pt($preset === 'compact' ? 7.6 : 8.5) }}; padding-top: {{ $preset === 'compact' ? '0.8mm' : '1.1mm' }}; border-bottom: 0.15mm solid #B6B4BE; color: #222222; }
@if ($preset === 'modern')
.res .grp td { background-color: {{ $tint }}; border-left: 1mm solid {{ $b['accent'] }}; border-bottom: 0; padding: 0.9mm 1.4mm; letter-spacing: 0.2mm; }
.res .abn td { background-color: #F3F3F5; }
@elseif ($preset === 'compact')
.res .grp td { border-bottom: 0.1mm solid #999999; padding-bottom: 0.2mm; }
@endif
.res .samp td { font-size: {{ $pt($preset === 'compact' ? 8 : 8.5) }}; color: #333333; border-bottom: 0.15mm solid #E3E2E8; }
.method { font-size: {{ $pt(6) }}; color: #666666; }
.val { font-weight: bold; }
.f-high { color: #C0262D; font-weight: bold; }
.f-low { color: #0B3D91; font-weight: bold; }
.f-border { color: #8F4A00; font-weight: bold; }
.f-crit { color: #A50000; font-weight: bold; font-size: {{ $pt(7.5) }}; white-space: nowrap; }
.f-abn { color: #C0262D; font-weight: bold; }
.unit { color: #333333; font-size: {{ $pt($preset === 'compact' ? 7.8 : 8.5) }}; }
.ref { font-size: {{ $pt($preset === 'compact' ? 7.8 : 8.5) }}; color: #333333; }
.prev { font-size: {{ $pt(8) }}; color: #555555; }
.pv { font-weight: bold; color: #222222; font-size: {{ $pt(8.5) }}; }
.hdelta { font-weight: bold; font-size: {{ $pt(8) }}; color: #222222; }

/* notes */
.note { font-size: 8.5pt; padding-top: 1.6mm; }
.note .nl { font-weight: bold; }
.notes-tbl { margin-top: 1mm; margin-bottom: 1mm; }
.notes-tbl td, .notes-tbl th { border: 0.2mm solid #888888; padding: 0.8mm 1.4mm; font-size: 8pt; }
.notes-tbl th { background-color: #F1F1F4; font-weight: bold; text-align: left; }

/* narrative */
.nar-h { font-weight: bold; font-size: {{ $pt($preset === 'compact' ? 9 : 9.5) }}; padding-top: {{ $preset === 'compact' ? '1.2mm' : '2mm' }}; @if ($preset === 'modern') color: {{ $b['accent'] }}; @endif }
.nar-t { font-size: {{ $pt($preset === 'compact' ? 8.8 : 9.5) }}; padding-top: 0.3mm; text-align: justify; }
.impr { margin-top: 2.5mm; border-top: 0.3mm solid #333333; border-bottom: 0.3mm solid #333333; padding: 1.4mm 0; page-break-inside: avoid; }
@if (! empty($b['tight']))
.nar-h { padding-top: 1.1mm; }
.nar-t { font-size: {{ $pt(9) }}; line-height: 1.15; }
.impr { margin-top: 1.5mm; padding: 0.9mm 0; }
@endif
@if ($preset === 'modern')
.impr { background-color: {{ $tint }}; border-top: 0; border-bottom: 0; border-left: 1mm solid {{ $b['accent'] }}; padding: 1.8mm 2.5mm; }
@elseif ($preset === 'compact')
.impr { margin-top: 1.5mm; padding: 0.8mm 0; }
@endif
.impr .nar-h { padding-top: 0; }
.imgcell { text-align: center; padding: 1mm; }
.imgcap { font-size: 7pt; color: #555555; text-align: center; }

/* culture */
.cs th { font-size: 8.5pt; text-align: left; padding: 1mm 1.4mm; border: 0.2mm solid #888888; background-color: #F1F1F4; }
.cs td { font-size: 9pt; padding: 0.8mm 1.4mm; border: 0.2mm solid #BBBBBB; }
.sir-s { font-weight: bold; color: #1B7F3B; }
.sir-i { font-weight: bold; color: #B26A00; background-color: #EEEEEE; }
.sir-r { font-weight: bold; color: #C00000; background-color: #D9D9D9; }
.org { font-size: 10.5pt; font-weight: bold; padding-top: 2.5mm; }

/* end of report / signatures */
.end td { font-size: 8.5pt; padding-top: 2mm; }
.sig td { text-align: center; line-height: 1.15; font-size: 8pt; vertical-align: bottom; padding: 0 2mm; }
.sig .sname { font-weight: bold; font-size: 9pt; }
.sig .sline { border-top: 0.2mm solid #888888; }

/* footer */
.ft td { font-size: 7pt; color: #333333; vertical-align: middle; }
.ft .top { border-top: 0.2mm solid #B6B4BE; }
.ft td.cta, .cta { color: #FFFFFF; background-color: {{ $b['accent'] }}; color: #FFFFFF; font-size: 8pt; text-align: center; padding: 0.9mm 0; font-weight: bold; }

@if ($mono)
/* BLACK-AND-WHITE PRINT: pure black on white, no tints or light greys; headings by weight and rules, abnormal results by bold + H/L marker + a thin box */
body, .grey, .lbl, .mlbl, .small, .method, .ref, .unit, .prev, .sub, .imgcap, .lab-tag, .lab-line, .note, .nar-t, .nar-h, .ft td, .pv, .hdelta, .res .samp td, .res .grp td { color: #000000; }
.lab-name, .band, .band .lab-name, .band .lab-tag, .band .lab-line { color: #000000; background-color: #FFFFFF; }
.mcard, .res th, .res .grp td, .res .abn td, .notes-tbl th, .cs th, .impr, .res .samp td { background-color: #FFFFFF; }
.res th { border-top: 0.35mm solid #000000; border-bottom: 0.35mm solid #000000; }
.res td { border-bottom: 0.15mm solid #777777; }
.res .grp td { border-bottom: 0.3mm solid #000000; border-left: 0; letter-spacing: 0.15mm; }
.mcard { border: 0.3mm solid #000000; }
.strip { border-top: 0.3mm solid #000000; border-bottom: 0.3mm solid #000000; }
.pt-l, .pt-m { border-right: 0.3mm solid #000000; }
.title { color: #000000; border-bottom: 0.4mm solid #000000; }
.impr { border-left: 0; border-top: 0.4mm solid #000000; border-bottom: 0.4mm solid #000000; }
.f-high, .f-low, .f-border, .f-crit, .f-abn { color: #000000; font-weight: bold; border: 0.25mm solid #000000; }
.f-crit { border: 0.5mm solid #000000; }
.notes-tbl td, .notes-tbl th, .cs td, .cs th { border-color: #000000; }
.ft .top { border-top: 0.3mm solid #000000; }
.ft td.cta, .cta { color: #000000; background-color: #FFFFFF; border-top: 0.4mm solid #000000; border-bottom: 0.4mm solid #000000; }
@endif
