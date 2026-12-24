# Bundled fonts

Everything here is open source (SIL OFL 1.1) and used offline: nothing is fetched from a CDN at runtime.

## Latin (printed reports)
NotoSans-{Regular,Bold,Italic,BoldItalic}.ttf, licence OFL-Noto.txt (github.com/notofonts).

## Urdu (Google Fonts) - Settings > Urdu font
| Choice | Screens (public/fonts/urdu/<id>/, woff2, Arabic block, 400+700) | PDF (resources/fonts/urdu/, TTF) |
| --- | --- | --- |
| Noto Nastaliq Urdu (default) | yes | yes, with HarfBuzz (`hb-view`); else Lateef |
| Gulzar | yes (400 only) | yes, with HarfBuzz (`hb-view`); else Lateef |
| Noto Naskh Arabic | yes | prints as Scheherazade New |
| Noto Sans Arabic | yes | prints as Vazirmatn |
| Amiri | yes | yes |
| Lateef | yes | yes |
| Scheherazade New | yes | yes |
| Harmattan | yes | prints as Vazirmatn |
| Vazirmatn | yes | yes |

Sources: npm `@fontsource/<font>` (woff2) and `@expo-google-fonts/<font>` (TTF). Licence text of each family: `public/fonts/urdu/<id>/LICENSE.txt` and `resources/fonts/urdu/<pdf>-OFL.txt`.

Why some choices print with another face: mPDF's OpenType engine does not support part of the GSUB/GPOS tables in Noto Nastaliq (it exhausts memory), Noto Naskh and Noto Sans Arabic (medial Yeh becomes "?") and Harmattan (GPOS crash). The Settings screen says so next to each such choice. Noto Nastaliq and Gulzar are therefore not given to mPDF at all: `App\Services\Reports\Pdf\NastaliqText` shapes them with HarfBuzz and places the outlines as SVG (`nastaliq-variable.ttf`, `gulzar-regular.ttf`, from github.com/google/fonts).

The PDF TTFs of Amiri, Lateef and Scheherazade are made mPDF-safe with `resources/fonts/urdu/prepare_mpdf_font.py` (fontTools): contextual substitution format 3 is rewritten as chaining format 3, contextual positioning and GDEF mark-glyph-sets are dropped. mPDF caches its parsed copy in `storage/framework/mpdf`; `PdfFactory` builds that cache once per font with mPDF's harmless parser warnings muted.

Screens load only the chosen font (about 160 KB for Nastaliq) and only while Urdu is on (or an Urdu text block such as the AI summary is shown).
