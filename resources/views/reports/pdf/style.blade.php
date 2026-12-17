@php
    /** @var array $b */
    $mm = fn ($v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.').'mm';
@endphp
@page { size: A4; margin-left: 10mm; margin-right: 10mm; margin-top: {{ $mm($marginTopCont) }}; margin-bottom: {{ $mm($marginBottom) }}; margin-header: {{ $mm($marginHeader) }}; margin-footer: {{ $mm($marginFooter) }}; header: html_hcont; footer: html_pfooter; }
@page :first { margin-top: {{ $mm($marginTopFirst) }}; header: html_hfirst; footer: html_pfooter; }
body { font-family: {{ $b['font'] }}, notosans; font-size: {{ $b['font_size'] }}pt; color: #111111; line-height: 1.25; }
.ur { font-family: lateef; font-size: 1.3em; }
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
.bar-a { background-color: {{ $b['accent'] }}; height: 1.4mm; }
.bar-b { background-color: {{ $b['accent_tint'] }}; height: 0.7mm; }
.band { background-color: {{ $b['accent'] }}; color: #FFFFFF; }
.band .lab-name, .band .lab-tag, .band .lab-line { color: #FFFFFF; }

/* patient strip */
.pt td { padding: 1.2mm 2mm; font-size: 8.5pt; }
.ptname { font-size: 14pt; font-weight: bold; }
.pt-l { width: 38%; border-right: 0.2mm solid #B6B4BE; }
.pt-m { width: 31%; border-right: 0.2mm solid #B6B4BE; }
.pt-r { width: 31%; }
.lbl { color: #555555; }
.strip { border-top: 0.2mm solid #B6B4BE; border-bottom: 0.2mm solid #B6B4BE; }

/* result table */
.title { text-align: center; font-size: 12pt; font-weight: bold; padding-top: 3mm; padding-bottom: 1.2mm; }
.sub { text-align: center; font-size: 8pt; color: #555555; padding-bottom: 1mm; }
.res { margin-top: 1mm; }
.res th { font-size: 8.5pt; font-weight: bold; text-align: left; padding: 1.2mm 1mm; border-top: 0.25mm solid #333333; border-bottom: 0.25mm solid #333333; }
.res td { padding: 0.3mm 1mm; border-bottom: 0.15mm solid #E3E2E8; font-size: 9.2pt; line-height: 1.15; }
.res tr { page-break-inside: avoid; }
.res .grp td { font-weight: bold; text-transform: uppercase; font-size: 8.5pt; padding-top: 1.1mm; border-bottom: 0.15mm solid #B6B4BE; color: #222222; }
.res .samp td { font-size: 8.5pt; color: #333333; border-bottom: 0.15mm solid #E3E2E8; }
.method { font-size: 6pt; color: #666666; }
.val { font-weight: bold; }
.f-high { color: #C0262D; font-weight: bold; }
.f-low { color: #0B3D91; font-weight: bold; }
.f-border { color: #8F4A00; font-weight: bold; }
.f-crit { color: #A50000; font-weight: bold; font-size: 7.5pt; white-space: nowrap; }
.f-abn { color: #C0262D; font-weight: bold; }
.unit { color: #333333; font-size: 8.5pt; }
.ref { font-size: 8.5pt; color: #333333; }
.prev { font-size: 8pt; color: #555555; }

/* notes */
.note { font-size: 8.5pt; padding-top: 1.6mm; }
.note .nl { font-weight: bold; }
.notes-tbl { margin-top: 1mm; margin-bottom: 1mm; }
.notes-tbl td, .notes-tbl th { border: 0.2mm solid #888888; padding: 0.8mm 1.4mm; font-size: 8pt; }
.notes-tbl th { background-color: #F1F1F4; font-weight: bold; text-align: left; }

/* narrative */
.nar-h { font-weight: bold; font-size: 9.5pt; padding-top: 2mm; }
.nar-t { font-size: 9.5pt; padding-top: 0.3mm; text-align: justify; }
.impr { margin-top: 2.5mm; border-top: 0.3mm solid #333333; border-bottom: 0.3mm solid #333333; padding: 1.4mm 0; page-break-inside: avoid; }
.impr .nar-h { padding-top: 0; }
.imgcell { text-align: center; padding: 1mm; }
.imgcap { font-size: 7pt; color: #555555; text-align: center; }

/* culture */
.cs th { font-size: 8.5pt; text-align: left; padding: 1mm 1.4mm; border: 0.2mm solid #888888; background-color: #F1F1F4; }
.cs td { font-size: 9pt; padding: 0.8mm 1.4mm; border: 0.2mm solid #BBBBBB; }
.sir-s { font-weight: bold; color: #1B7F3B; }
.sir-i { font-weight: bold; color: #B26A00; }
.sir-r { font-weight: bold; color: #C00000; }
.org { font-size: 10.5pt; font-weight: bold; padding-top: 2.5mm; }

/* end of report / signatures */
.end td { font-size: 8.5pt; padding-top: 2mm; }
.sig td { text-align: center; font-size: 8pt; vertical-align: bottom; padding: 0 2mm; }
.sig .sname { font-weight: bold; font-size: 9pt; }
.sig .sline { border-top: 0.2mm solid #888888; }

/* footer */
.ft td { font-size: 7pt; color: #333333; vertical-align: middle; }
.ft .top { border-top: 0.2mm solid #B6B4BE; }
.ft td.cta, .cta { color: #FFFFFF; background-color: {{ $b['accent'] }}; color: #FFFFFF; font-size: 8pt; text-align: center; padding: 0.9mm 0; font-weight: bold; }
