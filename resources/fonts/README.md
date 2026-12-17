# Bundled report fonts

| File | Licence | Use |
| --- | --- | --- |
| NotoSans-{Regular,Bold,Italic,BoldItalic}.ttf | SIL OFL 1.1 (OFL-Noto.txt), from github.com/notofonts | Latin body font for printed reports (`font_family = sans`) |
| `lateef` (ships inside mPDF: `vendor/mpdf/mpdf/ttfonts/LateefRegOT.ttf`) | SIL OFL 1.1 | Urdu / Arabic-script text (names, narrative). Applied automatically to any Arabic-script run and when a branding profile uses `urdu_naskh` / `urdu_nastaliq` |

mPDF embeds only the glyphs a report uses (subsetting), so a PDF stays small (about 40 KB).

Why Lateef and not Noto Naskh / Noto Nastaliq: the current Noto Naskh Arabic build makes mPDF's OpenType layout parser throw
("Undefined array key 0" in TTFontFile) as soon as it is registered with `useOTL`, and without OTL the letters are not joined.
Lateef (a SIL Naskh face designed for Urdu/Sindhi) shapes correctly in mPDF and renders the Urdu-specific letters (ہ ے ٹ ڈ ڑ) well.
Real Nastaliq is not supported by mPDF's shaping engine; `urdu_nastaliq` therefore maps to Lateef too.

To add another font: drop the .ttf here and register it in `App\Services\Reports\Pdf\PdfFactory::fontData()`.
