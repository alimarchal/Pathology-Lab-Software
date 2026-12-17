# Drlogy-style lab report: design research and print-template spec

Researched 2026-12-17, updated the same day after `images.drlogy.com` became reachable. Read-only research; nothing here is implemented.

## 0. Evidence quality (read this first)

Tags: **[image]** = verified by looking at a downloaded Drlogy sample image (1414 x 2000 px, i.e. A4 ratio, so 1 mm is about 6.7 px; all measurements below are from those images and approximate), **[site]** = Drlogy page text, **[site-demo]** = the on-site Report Design Studio widget (invented data), **[convention]** = standard lab practice not observed on Drlogy.

| Item | Status |
|---|---|
| Sample report images `images.drlogy.com/assets/uploads/lab/image/*.webp` | **Reachable and viewed** (robots.txt of that host allows `/assets/uploads/lab/image/`; the PDF variants were not fetched, to keep volume low). Viewed in full: CBC, CMP, KFT, LFT (normal profile), lipid profile, thyroid profile, dengue panel, TORCH panel, urine culture, peripheral blood smear, semen analysis, MRI brain. The CBC+ESR, CBC absolute count, abnormal LFT, electrolytes, coagulation, arthritis, CT abdomen and X-ray elbow files were downloaded but not individually inspected (same template family). Also viewed: two blog thumbnails (blood report format, SMART report feature list). |
| Not found as public images | **No histopathology sample, no culture & sensitivity antibiotic grid, no urinalysis (routine) sample.** The public URL list has `urine-culture` only, and that sample is a one-line "Present / Absent" culture result with a free-text comment and no organism/antibiotic grid. A Drlogy report with a real sensitivity table or a surgical pathology narrative was not available, so section 4.4 and 4.5 remain **[convention]**. |
| Multi-page behaviour | **Not observable**: every sample is a single page ("Page 1 of 1"). Multi-page rules stay **[convention]**. |
| Terms of use / reuse | `www.drlogy.com/terms` (section 20, Intellectual Property): all site content other than User Content remains Drlogy's intellectual property; no licence to copy is granted. **No Drlogy image was copied into the repository.** `docs/research/reference-images/` was deliberately not created. Everything below is written description of layout, not reproduced artwork. Raw downloads are only in `/tmp/scaf/drimg/` (untrusted, not committed). |
| `plus.drlogy.com` | React login shell, robots `Disallow: /`; not crawled. |
| Chughtai / IDC report design | Chughtai site is reachable now (pricing job), but no sample report images were looked for in this job. IDC has no sample page. |

## 1. What Drlogy's site says a report contains

**[site]** (report-format pages and home page):

- Drlogy lists "Prime & Abnormality" report formats: a standard report, a visual **trend report** (past values), and an **abnormal-result summary**. Also a **SMART report** (patient-friendly view with BMI, body fat, BMR, vitals, hydration and nutrition guidance, plain-language notes), "Original SMART Report 1 of 4" implying a 4-page patient report.
- Ten department-wise formats are offered. Index names group into Hematology, Biochemistry, Clinical Pathology, Immunology, Microbiology, Molecular Genetics, Histopathology, Cytopathology, Endocrinology, Tumor Markers (plus Radiology: MRI, CT, X-ray, ultrasound, etc.).
- Result marking options: plain value, **H / L markers**, **range bar** (colour-coded bar and graph-based reference range showing how far a value sits from normal), bold values.
- Extras: **trend chart of past visits**, **interpretation note** under a result ("Haemoglobin is below the reference range. Correlate clinically."), "2 of 4 results are outside the example range" summary line, multi-doctor digital signatures ("Digital signatures for 5+ doctors"; the designer also offers "Two doctor signatures"), optional education/marketing page appended to the report ("Optional additional page"), QR code on the printed report, report print and share status, WhatsApp/SMS/email sharing.
- Branding: "Your logo, colours, fonts and letterhead on every report", "1000+ custom header/footer", letterhead catalogue of 1000+ designs sold at Rs. 799 each (any design can be customised with own text and logo), bills in "100+ bill formats", 7 billing formats.
- Sample barcode: samples get a barcode at collection for tracking (not stated to be printed on the report).
- Drlogy's 10-point LFT report guideline (**[site]**): 1 header with facility name/logo, report title, unique identifier or accession number; 2 patient information (full name, date of birth, gender, date of sample collection, ordering physician); 3 test components with units; 4 reference ranges, with age/gender variations and units; 5 results, clear headings and sub-headings, highlight abnormal; 6 interpretation per parameter; 7 quality control information, lab certification/accreditation, instruments and methods; 8 additional comments from the interpreting physician; 9 conclusion/recommendations, "clinical correlation"; 10 contact information including emergency contact, authorised signature and date.

## 2. Configurable per client **[site-demo]** (the Report Design Studio controls)

Exactly the options the demo exposes:

| Control | Options |
|---|---|
| Lab name | text (max 60 chars) |
| Logo | upload PNG / JPEG / WebP |
| Brand colour | 5 swatches: Blue `#1965e8` (default), Teal `#0b827d`, Purple `#7750b6`, Slate `#46576d`, Gold `#a16a21` |
| Header style | Classic (top 5 px accent rule + 2 px accent bottom rule), Colour band (solid accent background, white text), Centered (logo and name centred, report-ref hidden), Plain (1 px grey bottom rule) |
| Footer style | Classic (1 px accent top rule), Colour band (solid accent), Minimal (1 px light grey rule) |
| Font | Arial, Georgia, Verdana, Trebuchet MS, Tahoma, Times New Roman, Courier New, Segoe UI, Calibri, System UI |
| Text size | Small 9, Medium 10 (default), Large 11 (px in the demo; use pt in print) |
| Include letterhead | checkbox (on/off) |
| Signature fields | checkbox (on/off) |
| Additional page | checkbox (appends a patient-information / marketing page, "View page 2") |
| Design presets | Classic, Modern, Premium, Minimal |

Also seen in the billing demo (bill layout, step 5): header = Full letterhead / Compact header / Blank top (pre-printed paper); "Show footer with terms and signature" toggle; lab name, address and contact, brand colour, logo, payment mode, footer message, sign-off label are editable. Presumably the same machinery serves reports.

Not exposed in the demo, but claimed elsewhere on the site: watermark (letterhead guide advises "subtle watermark or background design"), 5+ doctor signatures, different layout per department, trend chart, range bars.

## 3. Demo layout measurements **[site-demo]**

This is the on-screen mock (width 365 px, min-height 377 px, A4-ish only in spirit). Useful for proportion and hierarchy, not for print sizes.

- Paper: white, 1 px `#dce5f1` border, stacked-sheet shadow, body colour `#273548`, base font 10 px (`--rs`).
- Header block: padding 13/13/11 px, min-height 62 px, flex row with 8 px gap: logo box 34x34 px (9 px radius, 1 px currentColor border, `object-fit: contain`), lab name (weight 800, 1.6em, line-height 1.1) with a tagline `small` (0.82em, `#53657b`), right-aligned report reference block ("DEMO REPORT / LAB-0248", 0.7em, right aligned, nowrap).
- Patient meta box: 2-column grid, gap 4 px 8 px, padding 7 px, background `#f5f7fa`, 1 px `#e8edf3` border, 3 px radius, font 0.83em; labels bold `#223c5c`. Fields: Patient, Date, Sample, Ref. doctor.
- Report title: centred, accent colour, weight 800, 1.16em, margin 13 px 0 9 px.
- Result table: full width, `table-layout: fixed`, font 0.87em, header row background = accent mixed 9% with white, header text accent colour weight 700, cell padding 7 px 4 px, 1 px `#e6ebf1` row rules, first column 43% wide; columns Investigation | Result | Unit. (The demo has no reference-range column; real reports need one.)
- Note line: 0.78em, `#607086`.
- Signature row: flex, space-between, each signature = italic Georgia 15 px name in accent colour over a 1 px `#c8d3e1` rule, caption beneath at 0.72em `#526782` ("Lab technician", "Authorized doctor").
- Footer: flex space-between, 8/13 px padding, 0.75em `#53657b`, left = lab/contact line + "For illustrative purposes only", right = "Page 1 of 1".
- Palette summary: accent (one brand colour, default `#1965e8`), ink `#273548`/`#223c5c`, muted `#53657b`/`#607086`, hairlines `#e6ebf1`/`#dce5f1`, panel `#f5f7fa`. Everything except the accent is neutral grey-blue.

## 4. Drlogy-style report anatomy (verified from images)

All twelve inspected lab samples share one A4 portrait template; radiology (MRI) uses the same chrome with a different patient block. Proportions are approximate fractions of page height (297 mm) and width (210 mm).

### 4.1 Header (top ~ 36 mm) **[image]**

- Top band (about 0 to 31 mm): white. Left: circular logo (about 15 mm diameter, solid brand blue `#004eac`, white medical-cross/stethoscope glyph) at the left margin (about 7 mm). Right of it, lab name in a heavy geometric sans (Montserrat-like extra-bold), about 11 mm cap height: "DRLOGY" in black, "PATHOLOGY LAB" in the brand blue. Under it a tagline line "Accurate | Caring | Instant" with a small microscope icon, medium weight, about 5 mm. Under that a single full-width address line in small uppercase (about 2.6 mm cap height, near black).
- Right column of the top band: two contact lines, each with a coloured icon (green phone, yellow envelope): two phone numbers separated by a vertical bar; email.
- Accent bar (about 31 to 37 mm, full bleed to both page edges): split diagonal band, left 40% pale blue `#80a5d6`, a diagonal hatch of black stripes at the 40% mark as a transition, right 60% solid dark blue `#014dae`; website URL right-aligned in white inside the dark part.
- No watermark in the header; the watermark is separate (4.8).

### 4.2 Patient / visit block (about 40 to 67 mm) **[image]**

Three cells separated by two thin vertical grey rules, closed below by a thin full-width grey rule.
1. Left cell: patient name in bold large (about 6 mm tall, e.g. "Yash M. Patel"); below it three lines in lighter grey regular, "Age : 21 Years", "Sex : Male", "PID : 555" (label: value with a space before the colon; some samples show "UHID" instead of PID; the radiology sample adds "Apt ID"). A **QR code** (about 16 mm square) sits at the right end of this cell, vertically centred.
2. Middle cell: "Sample Collected At:" (bold), then address text (regular grey, two lines), then "Ref. By: **Dr. Hiren Shah**" (label regular, name bold). Semen sample replaces the address wrap with "Sample Collected By: Mr Suresh".
3. Right cell: a long **1-D barcode** (about 38 mm wide by 8 mm high, with a very small numeric caption under it), then three right-aligned lines "Registered on:", "Collected on:", "Reported on:" (label bold, timestamp regular, format `02:31 PM 02 Dec, 2X`). Three timestamps, no "received" and no printed-by.
- Result: patient name is the largest text under the header; everything else in the block is secondary grey.

### 4.3 Test title and column header **[image]**

- Report title centred, bold, black, all caps for most panels ("LIVER FUNCTION TEST (LFT)", "KIDNEY FUNCTION TEST (KFT)"), Title Case for CBC ("Complete Blood Count (CBC)"). About 4.5 mm cap height. One title per report; no department band.
- Column header row between two thin grey rules, bold sans, no fill: **Investigation | Result | Reference Value | Unit**. Four columns, no Method column (method is a sub-line, see 4.4). Column left edges at roughly 7%, 31%, 55%, 78% of page width (CBC); the whole group shifts to wider Result/Reference positions when the test has long names or no unit (urine culture, dengue), i.e. columns are positioned per template, not fixed.
- First data row on most panels: "Primary Sample Type :" with the sample name (Blood, Serum) in the Result column.

### 4.4 Result rows, flags, reference ranges, methods **[image]**

- Panel/group heading rows: bold all caps in black (HEMOGLOBIN, RBC COUNT, BLOOD INDICES, WBC COUNT, DIFFERENTIAL WBC COUNT, PLATELET COUNT; PHYSICAL / MICROSCOPIC / MORPHOLOGY / CHEMICAL EXAMINATION for semen). No fill, no rule, just extra space above (about 3 mm).
- Test name: regular weight in simple panels (CBC), **bold** in chemistry panels (LFT, KFT, CMP, lipid); about 3.4 mm cap height. Under the name a **method or "Calculated" sub-line** in a much smaller size (about 2 mm cap height, about 55% of the name size, regular, black), e.g. "IFCC without P5P", "Modified Jaffe, Kinetic", "Urease UV", "Calculated", "CLIA", "Spectrophotometry", "Microscopy". The method sits inside the name cell directly under the name, so rows with methods are about 8.7 mm tall versus about 5 mm for rows without.
- Result value: regular black; **abnormal results coloured and bold**: high = red (about `#e03c3c`), low = blue (about `#0f4aae`), "Borderline" = orange (about `#f2994a`, also bold), "Equivocal" blue, positive red. Normal results are plain black, not bold (in the CBC the normal numbers are regular weight).
- **Flag text instead of arrow or H/L letters**: a word "High", "Low", "Borderline", "Equivocal", "Positive" (the TORCH sample misspells it "Posotive") in the same colour and bold, placed in its own invisible column between Result and Reference Value (about 41-50% of page width), vertically aligned with the value. Colour plus word, not colour alone.
- **Reference range: plain text, no range bar, no graph.** Formats seen: `13.0 - 17.0`, `4000-11000`, `< 200.00`, `> 40.00`, `<1.00`, `Absent`, `Fast progressive` (semen), blank when none (dengue, derived ratios). One range per row, not age/sex-specific lines; the range shown is already the patient's (male in the CBC). No critical/panic marker and no repeat of the unit in the range cell.
- Unit column: plain text, e.g. g/dL, mill/cumm, fL, pg, %, U/L, mg/dL, mmol/L, mL/min/1.73 m2.
- Number formatting: two decimals for enzymes and lipids (`16.00`, `250.00`), one decimal for CBC indices; no thousands separators in ranges (`150000 - 410000`).
- No trend sparkline, no previous-value column, no delta flag in any sample. (The site markets trend reports as a separate format; those are not among the public samples.)

### 4.5 Notes, interpretation, comment blocks **[image]**

- Under the table, bold labels "Note :", "Interpretation :", "Comments :", "Instruments:", "ADVICE: CKD RISK MAP" followed by regular text. No box, no tint, no left bar: just a bold label, normal-size text with generous line spacing (about 1.5), left-aligned at the table margin. Notes are numbered (1., 2., 3.) as hanging paragraphs.
- Instrument line (CBC): "**Instruments:** Fully automated cell counter - Mindray 300" and one-line "**Interpretation:** Further confirm for Anemia" printed in small body size.
- **Reference tables for interpretation** are real bordered tables: the lipid sample prints the "NLA - 2014 RECOMMENDATIONS" grid (Optimal / Above optimal / Borderline high / High / Very high by Total, HDL, LDL, Triglycerides); the dengue sample prints a three-column Antibody / Result in index / Remarks grid with merged first-column cells (IgG, IgM); the TORCH sample prints an Infection / Unit / Negative / Equivocal / Positive grid. Table style: 1 px grey grid lines (about `#b6b4be`), regular text, no header fill, table width about 80-90% of the content width (left aligned, not full width).
- Clinical comment paragraph (dengue, urine culture) is a free-text "Comments :" block.

### 4.6 Qualitative, semen, serology, PBS, culture **[image]**

- **Serology (dengue, TORCH):** Result is numeric (index/ratio) in colour when abnormal, with the flag word; unit "Index", "IU/mL", "AU/mL". Interpretation grid follows.
- **Peripheral blood smear:** three rows (RBC Morphology, WBC Morphology, Platelets), value is free text in the Result column ("Normocytic Normochromic", "Normal & Adequate in Number"), method sub-line "Microscopy", no unit, no range. The footer sits directly under the data, leaving the lower half of the page blank (no stretching).
- **Semen analysis:** four group headings (PHYSICAL, MICROSCOPIC, MORPHOLOGY, CHEMICAL EXAMINATION), 30 or so rows with mixed numeric and descriptive results; normal-in-range morphology values shown in **green** (a fifth colour, `#2e9e2e`-like) rather than black, which is the only case of a "good" colour. The reference column contains descriptive text ("Fast progressive", "Slow progressive", "Immotile") as labels. A "To Check Report Authenticity by Scanning QR Code on Top" line appears in the footer area only on this sample.
- **Urine culture:** one row "CULTURE, URINE" with the method sub-line "Conventional culture, Automated Identification & Sensitivity", Result "Present" (red), Reference "Absent", then "Comments : Actinomyces species grown after 7 days incubation." **No organism table, no colony count, no antibiotic sensitivity grid.** So Drlogy's public sample does not show how a C&S grid is laid out; our grid (organism heading, colony count, antibiotic x S/I/R with optional MIC, method) remains **[convention]** (see 4.9).
- **Histopathology:** no sample available **[convention]**: narrative (clinical history, gross, microscopic, diagnosis, comment) in the same chrome as the MRI narrative (below).
- **Imaging narrative (MRI brain):** header becomes "DRLOGY IMAGING CENTER" with tagline "X-Ray | CT-SCan | MRI | USG"; the patient block loses the barcode and the sample-collected cell: left cell name/age/sex + QR, middle cell label/value rows PID, Apt ID, Ref By with a colon column, right cell "Registered on:" and "Reported on:" on two lines each (label bold, time below). The body is a title then **free-text report with bullets** (justified paragraphs, solid round bullets, about 11-12 pt) and a two-image grid (two 4 x 6 contact sheets side by side, each about 90 mm wide) below the text. Signatories: "Radiologic Technologists" + two doctors with MD, Radiologist. Footer bar shows WhatsApp number and "24X7 Services".

### 4.7 End of report, signatures, footer **[image]**

- Immediately below the last note, a thin full-width grey rule, then one line: "Thanks for Reference" left (small, at the margin) and "\*\*\*\*End of Report\*\*\*\*" centred (small, regular). Short reports (thyroid, urine culture, PBS) keep this line right under the content and leave a large blank area before the signatures; the signature block is **pinned to the bottom of the page** (about 250 to 278 mm), not to the content.
- Signature block: three equal columns at about 4%, 40%, 69% of page width: handwritten **signature image** (about 18 x 8 mm, dark ink PNG) above a bold name/designation line (about 4.2 mm cap height) and a regular qualification line below, e.g. "Medical Lab Technician (DMLT, BMLT)", "Dr. Payal Shah (MD, Pathologist)", "Dr. Vimal Shah (MD, Pathologist)". One technician + two pathologists in every sample; no registration number, no "electronically signed" wording, no date under the signature.
- A thin grey rule closes the signature area. Under it a single line with "Generated on : 02 Dec, 202X 05:00 PM" (small, centre-right) and "Page 1 of 1" right-aligned at the margin.
- **Footer band** (full-bleed, about 11.5 mm high, last strip of the page): a mirror of the header band: left 25% pale blue with a black diagonal hatch, rest solid dark blue; inside the dark part, an illustration of a delivery person on a scooter, then "Sample Collection" in bold yellow and a white WhatsApp glyph with the phone number in large white bold (about 6 mm). It is the marketing slot of the template (home-collection CTA); labs change it. In the semen sample the left of the band also shows the website.
- No footer disclaimer ("results relate only to the sample tested"), no accreditation line, no branch/address line in the footer, no "printed by".

### 4.8 Colour, type, spacing, watermark **[image]**

- Palette: brand dark blue `#014dae` / logo `#004eac`, pale blue `#80a5d6`, black text, grey secondary text (patient labels about `#555`), hairlines about `#b6b4be`, flag colours red / blue / orange / green. White page, no panels, no row banding, no cell fills; hierarchy is created only by weight, size and whitespace.
- Fonts: Roboto-like sans for body (regular and bold), a Montserrat-like extra-bold for the lab name. Approximate sizes if the page is 210 mm: lab name 11 mm cap, patient name 6 mm cap, title 4.5 mm cap, body rows 3.4 mm cap (about 10 pt), method sub-lines 2 mm (about 6 pt), notes 3.2 mm (about 9-10 pt), footer line 2.2 mm (about 7 pt).
- Margins: left/right about 7 mm for text, header and footer bands full bleed. Row pitch about 5 mm (no method line) to 8.7 mm (with method line). Section spacing about 3 mm before group headings.
- **Watermark**: a large pale-blue (about 6% tint) microscope-in-circle logo, about 50 mm wide, behind the table at page centre, plus two lines of pale text "Smart Pathology Laboratory / Drlogy.com" in a rounded sans at about 20 mm cap height, horizontal and centred, behind the data. Both are very faint; text stays legible; flag colours still read over them.
- Page chrome is identical for every department; only title, rows and blocks change.

### 4.9 Multi-page behaviour **[convention]**

No sample exceeds one page. Retain the earlier convention: repeat header (compact on page 2+), repeat table header, never split a row, keep signatures with end-of-report line, footer and "Page X of Y" on every page. Note that Drlogy pins signatures to the page bottom on a short report; on a multi-page report they would follow the content on the last page.

### 4.10 Report variants **[site]** names, **[image]** where seen

| Variant | Content |
|---|---|
| Standard numeric (CBC, LFT, KFT, CMP, lipid, thyroid) | Investigation / Result / Reference Value / Unit, flag word, method sub-line, Note/Interpretation text, optional reference table **[image]** |
| Serology (dengue, TORCH) | Index value + flag word, then a bordered interpretation grid and Note + Comments **[image]** |
| Descriptive (PBS, semen) | Group headings, free-text or mixed results, no flag colours except semen's green **[image]** |
| Culture | Single present/absent row + comment on the public sample; full C&S grid not shown **[image] for the sample, [convention] for the grid** |
| Histopathology / cytology | Narrative sections **[convention]** |
| Imaging | Same chrome, free-text findings with bullets, image grid **[image]** |
| Visual / trend, abnormality summary, SMART patient report | Marketed on the site **[site]**; not visible in the public samples. The SMART report thumbnail is only a feature-list graphic (14 features listed: online test booking, ref doctor portal, SMART report, mobile app, report tracking, patient portal, custom header/footer, customer support, QR code report, collection centre, report format, insurance/TPA, WhatsApp/SMS/email share, advanced billing). |

## 5. Proposed print-template spec for our Laravel + mPDF implementation

Our `composer.json` already requires `mpdf/mpdf ^8.3`, `spatie/laravel-permission` and `spatie/laravel-query-builder`; the schema has `ReportTemplate`, `PrintNote` and `Report` models. The spec fits those. Items marked "match Drlogy" were verified from images; "improve" items go beyond what the samples show.

### 5.1 Page and typography

- A4 portrait, 210 x 297 mm. Header block 36 mm on page 1 (logo + name + tagline + address line + contacts + accent bar), footer block 12 mm full bleed; margins left/right 7-10 mm. Letterhead off (pre-printed stationery): reserve the same top and bottom space blank, configurable per branch (`header_reserve_mm`, `footer_reserve_mm`).
- Fonts: bundled Roboto-like sans (Inter, Noto Sans or DejaVu Sans) for body, a heavy geometric sans for the lab name; Noto Nastaliq for Urdu names. Sizes: body 10 pt, method sub-line 6 pt, notes 9 pt, patient name 14 pt bold, title 12 pt bold, lab name 24-28 pt, footer 7 pt. Whitelist of client fonts; no web-only fonts.
- Colour: one `accent` per client (default `#014dae`, plus a lighter tint `#80a5d6` derived by mixing with white), black body text, grey `#555` secondary labels, hairline `#b6b4be`, flags red `#e03c3c` high, blue `#0f4aae` low, orange `#f2994a` borderline. Abnormal = coloured + bold + flag word, so it survives black and white printing.

### 5.2 Blocks (all toggleable per template or branch)

1. **Header** (match Drlogy): logo circle/image left, name + tagline + address line, contact column right, full-bleed accent bar with website. Modes `classic` (this) | `band` | `centered` | `plain`, plus **header image** (full-bleed artwork that replaces the generated header) and **logo upload** (PNG/JPEG/WebP, auto-fit, 600x200 px max). Clients change text, logo and colours without touching code.
2. **Patient block** (match Drlogy): three cells, divided by hairlines. Left: name (bold, large), age, sex, patient ID, QR (16 mm); middle: collection address/centre, "Ref. By"; right: Code 128 barcode of the accession ID (38 x 8 mm) with three right-aligned timestamps (registered, collected, reported; add "received" and "printed" as toggles, Drlogy shows only three).
3. **Verification QR**: encodes a signed URL `https://<host>/v/<uuid-or-ulid>?s=<hmac>` (never content or numeric id); optional second factor before showing results. Footer line "To check report authenticity, scan the QR code" (Drlogy shows it on one sample only; we should show it on every page).
4. **Result table** (match Drlogy): title centred; column header row between hairlines; columns `Investigation | Result | Reference Value | Unit` at about 40% / 14% / 24% / 14% with a narrow flag column (about 8%) between Result and Reference, placed inside the Result cell area; group-heading rows in bold caps; "Primary Sample Type" first row; method / "Calculated" sub-line under the test name. **Improve:** offer an optional Method column for labs that prefer it, and an optional second line under Reference Value for age/sex-specific ranges.
5. **Flags** (match Drlogy): word flag (High / Low / Borderline / Equivocal / Positive) in colour + bold, and also `HH/LL` "Critical" as a red pill (not in Drlogy). Fix their typo risk: flag text comes from a fixed enum, not free text.
6. **Range bar / trend** (not in the Drlogy samples; site-only claim). Keep as optional per-template differentiators: 28 x 3 mm inline SVG range bar and 3-4 point sparkline under the value.
7. **Notes** (match Drlogy): bold label ("Note :", "Interpretation :", "Comments :", "Advice :") + text, numbered notes as hanging paragraphs; supports bordered **reference/interpretation tables** (lipid NLA grid, dengue and TORCH interpretation grids) as a reusable `PrintNote` type `table`.
8. **Instrument/method line**: "Instruments: ..." small line under the table when an analyser is bound to the result.
9. **End-of-report line** (match Drlogy): hairline, then "Thanks for Reference" left and "\*\*\*\*End of Report\*\*\*\*" centre. Add the standard disclaimer "Results relate only to the sample received" (Drlogy omits it).
10. **Signature block** (match Drlogy): three columns at the bottom of the last page, each = signature PNG (about 18 x 8 mm), bold name, qualification and designation. **Improve:** add registration number (PMDC), e-signature timestamp and an "Electronically verified" note; up to 5 signatories (Drlogy site claim); technologist vs pathologist selected per department.
11. **Footer**: hairline, "Generated on <timestamp>" and "Page X of Y" on one line, then a full-bleed footer bar mirroring the header (client-editable CTA: home collection + WhatsApp number). Add branch/address line, accreditation line (CAP/ISO) and report ID repeated; Drlogy omits these.
12. **Watermark** (match Drlogy): faint logo mark (6% opacity, 50 mm) and lab name text behind the table; plus automatic "PRELIMINARY" / "AMENDED" overlays (not in Drlogy).
13. **Optional extra page** (patient information/marketing) appended after the report.

### 5.3 Per-department layouts

- **Standard panels:** 5.2 table. Two decimals for chemistry, as the samples.
- **Serology:** value + flag + bordered interpretation grid + Note + Comments.
- **Descriptive/semen/PBS/urinalysis:** group headings, free-text results, optional reference-text column; green "within normal" colour is optional for morphology.
- **Microbiology (C&S):** not demonstrated by Drlogy; design ourselves: specimen and method row, colony count, organism heading rows, sensitivity grid (antibiotic | S/I/R | MIC optional) in a bordered table styled like Drlogy's interpretation grid, comment block. Start on a new page when long.
- **Histopathology/cytology:** no tables; sections "Clinical history / Gross / Microscopy / Diagnosis / Comment" as Drlogy-style bold label + paragraph blocks; same header and signature chrome; diagnosis in bold.
- **Imaging:** narrative with bullets, image grid (1-4 images), radiologist signatures; reuse header/footer with imaging tagline.

### 5.4 Configuration model

Hierarchy: platform defaults -> company -> branch -> template -> test-department override. JSON on `ReportTemplate`: `header_mode`, `footer_mode`, `accent`, `font`, `font_size`, `show_letterhead`, `header_image_path`, `footer_image_path`, `logo_path`, `footer_cta_text`, `footer_cta_phone`, `signatories[]`, `show_qr`, `show_barcode`, `show_method_line`, `show_method_column`, `show_range_bar`, `show_trend`, `watermark_text`, `watermark_logo`, `extra_page_html`, `header_reserve_mm`, `footer_reserve_mm`, `page_break_per_department`. One Blade template renders both the HTML preview and the mPDF output.

### 5.5 mPDF implementation notes

- `<htmlpageheader>/<htmlpagefooter>` with `{PAGENO}` / `{nbpg}`; different first-page header (`@page :first`); full-bleed bands via negative margins or background images.
- `<table repeat_header>`, fixed `table-layout`, `page-break-inside: avoid` on `tr` and on note blocks. `<barcode code="..." type="C128A" />` for the barcode and `type="QR"` for the QR.
- Embed subset fonts; pre-resize images (logo, signature, header art); keep each page under about 300 KB. Watermark via `SetWatermarkImage/Text` with alpha 0.06.
- PDF with metadata; optional PKI signature on final reports; WhatsApp/email share uses the same PDF through a signed time-limited link.

### 5.6 Ten most important changes to our print spec (from the images)

1. Replace panel/box styling with Drlogy's flat style: no fills, hairline rules, hierarchy by weight and whitespace only.
2. Four result columns (Investigation, Result, Reference Value, Unit) plus a flag word column, with the method as a 6 pt sub-line under the test name rather than a fifth column.
3. Flag by coloured bold **word** (High/Low/Borderline/Equivocal/Positive) next to the value; reference ranges are plain text (no range bar needed); keep range bars optional.
4. Three-cell patient block with name large, QR beside it, "Sample collected at / Ref. By" in the middle, barcode with three timestamps at the right.
5. Header = logo circle + heavy lab name + tagline + address line + contact column, then a full-bleed two-tone accent bar with website; footer = mirrored bar with a client-editable CTA (WhatsApp).
6. Group heading rows in bold caps and a "Primary Sample Type" first row; panels group CBC into Hemoglobin / RBC / Indices / WBC / Differential / Platelets.
7. "Note :" / "Interpretation :" / "Comments :" blocks as bold label + text, plus bordered interpretation tables (lipid NLA, dengue, TORCH) as a reusable note type.
8. Signature block pinned to the page bottom: three columns with signature image, bold name and qualification; "Thanks for Reference" and "End of Report" line above it. Add registration number and e-signature note (Drlogy lacks them).
9. Faint watermark of the logo and lab name behind the table; keep flags readable; add PRELIMINARY / AMENDED states.
10. Add what Drlogy samples lack and the market needs: disclaimer line, accreditation/branch footer line, per-page patient ID in a compact repeat header, critical-value marker, verification QR on every page, culture sensitivity grid and histopathology narrative templates (neither is shown by Drlogy).

### 5.7 Gaps versus Drlogy to close

- Drlogy samples show only plain tables; our differentiators are range bar, trend, abnormality summary, age/sex-specific ranges, method column option and QR privacy step.
- The sample images show an Indian layout (PID, DMLT/BMLT, MD Pathologist). Pakistan labs will want PMDC numbers and "Consultant Pathologist" designations.
