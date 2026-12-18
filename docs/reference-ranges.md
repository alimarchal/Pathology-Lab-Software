# Reference ranges: what ships, what the lab must do

The software ships a number only where the source is firm. Everything else is a text placeholder, and each lab enters its own sourced
ranges (its pathologist is responsible for them). This page is the whole process.

## What ships

Counts are from a freshly seeded company (`lab:seed-catalog`); `php artisan lab:ranges:report` prints the live figures for a company.

| Item | Count | Meaning |
|---|---|---|
| Numeric reference ranges (low and/or high) | 152 | Shipped as `needs_review`, never `verified`. |
| Text-only ranges | 1161 | No number: 321 "Assay/method specific: use the manufacturer insert", 273 "No validated paediatric reference range", 104 "Interpret per manufacturer/protocol", 77 "Per manufacturer insert / protocol" variants, 280 qualitative ("Negative", "Not detected", "Non-reactive") and 106 other short texts. |
| Numeric parameters needing a range | 588 of 720 | "Range needed". |
| Template rows (open bands) | 935 | 811 text-only bands of numeric parameters + 124 numeric parameters with no range row at all. |

A shipped range carries `source_type` (`who`, `manufacturer_insert_required`, `unverified`) and a citation that says what is and is not known.
`verified_from_primary_source` is always false until a person declares it.

## What the lab must do

| Step | Where | Who |
|---|---|---|
| 1. Download the fill-in template | Settings > Catalog > Import reference ranges > "Download fill-in template" (or `php artisan lab:ranges-template --company=SLUG --out=file.csv`) | Owner / Branch Manager (`catalog.ranges_import`) |
| 2. Fill `low`, `high`, optional critical limits and `source_name` on the rows the lab can support from its own source; leave the others empty | Spreadsheet | Pathologist |
| 3. Check the file (nothing is saved) | Same screen > "Check file", or `php artisan lab:import-ranges file.csv --company=SLUG --dry-run` | Owner / Branch Manager |
| 4. Apply | "Import N range(s)", or `php artisan lab:import-ranges file.csv --company=SLUG --user=EMAIL` | Owner / Branch Manager |
| 5. Sign off what was imported without a verification declaration | Settings > Catalog > Reference range review | Pathologist (`results.approve`) |

"Export current ranges" produces the same columns for every live range plus `source_type`, `verified_from_primary_source`, `needs_review`, so a
pathologist can review the whole catalog in a spreadsheet. The export can be imported again unchanged (every row reports "Already in the catalog").

## CSV columns

Header row required, column order free, extra columns (the template's `department`, `test_name`, `name`, `current_range`) are ignored.
`test_code`, `parameter_code` and `source_name` must be present as columns, plus at least one of `low`, `high`, `text_range`.

| Column | Required | Rule |
|---|---|---|
| `test_code`, `parameter_code` | yes | An active parameter of this company's catalog (case-insensitive). Another company's codes are unknown. |
| `sex` | no (default `A`) | `M`, `F` or `A` (all). |
| `age_from`, `age_to`, `age_unit` | no | Window from `age_from` up to, not including, `age_to`. Empty `age_from` = 0, empty `age_to` = no upper limit. Unit `d`, `w` (7 d), `m` (30 d), `y` (365 d), the same units the catalog uses. Must resolve to whole days; `age_to` > `age_from`; at most 60000 days. |
| `low`, `high` | one of them for a numeric range | Plain numbers (decimal point, no `<`, `>` or units). `low` <= `high`. |
| `unit` | yes when numbers are given and the parameter has a unit | Must equal the parameter unit, or be convertible through the stored SI/conventional factor of that analyte (the limits are converted and the row shows a note). Otherwise the row is refused. |
| `critical_low`, `critical_high` | no | `critical_low` <= `low`, `critical_high` >= `high`. Not allowed alone. |
| `text_range` | no | Printed text, up to 255 characters; with numbers it is kept next to them. |
| `source_name` | yes, on every row that saves something | For example `In-house verified`, `Tietz 7th ed. table X`, `WHO 2011`, the reagent insert name. |
| `source_note` | no | Free text added to the citation. |
| `verified_by`, `verified_date` | both or neither | Name and `YYYY-MM-DD` (not in the future). Stamps the range verified and signed off, but only when the importing user holds `results.approve`; otherwise the row imports as `needs_review` with a warning. |

How the declared source is stored:

| `source_name` contains | `source_type` |
|---|---|
| IFCC | `ifcc` |
| CLSI, EP28 | `clsi` |
| WHO, World Health | `who` |
| study, population, cohort | `population_study` |
| Tietz, Harrison, Henry, textbook, "ed.", "edition", "table" | `textbook` |
| anything else ("In-house verified", a manufacturer insert) | `lab_defined` |

A four-digit year in the source name becomes `source_year`. The citation is `source_name. source_note. Verified by NAME on DATE.`
An optional `source_type` column can force one of the six types above. A range with no declaration of verification is never marked verified.

## Validation and apply rules

| Rule | Behaviour |
|---|---|
| Empty row (no low, high, text, critical) | Skipped silently (an unfilled template row). |
| Any invalid row | The whole file is refused: nothing is saved. The check and the apply run the same code, so the preview is exactly what the apply does. |
| Overlap | A new band may not overlap an existing live band of the same parameter and sex (same rule as the database constraint and the range editor). Rows of one file may not overlap each other. |
| Band that holds only a text placeholder | Replaced in place (same id, so nothing pointing at it breaks); the "no range" text is cleared. |
| Same band, numeric range already there | Same numbers: reported "Already in the catalog", nothing changes (re-import is idempotent). Different numbers: refused; edit or delete it in the catalog editor first. |
| Transaction and audit | One transaction. Each range row is audited (created / updated) and one `ranges_imported` entry records the file name, counts and sources. |
| Permission | `catalog.ranges_import` (Owner and Branch Manager by default); tenant scoped, a company only sees and changes its own catalog. |
| Limits | 4 MB, 5000 rows per file. |

The catalog range editor follows the same rules: a new or changed numeric range needs a source (field "Source"), the type is detected from it
or chosen, and overlap, ordering and critical-limit checks are identical. A text-only range needs no source.

## What the lab sees while ranges are missing

| Where | Display |
|---|---|
| Result sheet | A "Range needed" badge on every numeric or calculated parameter that has no numeric range for that patient (sex and age). |
| Settings > Catalog > Tests | A red "N need a range" badge per test and a "Range needed" filter. |
| Test editor | A "Range needed" badge on each parameter without a numeric range. |
| Import screen | "Ranges coverage": percentage and counts of numeric parameters with a range, and open bands. |
| Dashboard (owners and managers) | A hint with the same figures and a link to the import screen; hidden when nothing is missing. |

### How flags work when no numeric range exists

| Situation | Result |
|---|---|
| No numeric range for the patient | No Low/High/Critical flag is computed: the flag is empty and nothing is claimed. The printed reference column shows the text placeholder, or nothing. |
| Patient under 18 and no band covers the age | The "No validated paediatric reference range: refer to age-specific source" text is shown; the adult range is never used as a stand-in. |
| Only a text range such as "Negative" | Printed as written; qualitative results are not flagged by numbers. |
| Numeric range present | Normal limits and critical limits are inclusive; critical wins over low/high. A range entered later applies to new results; a finished result keeps the range it was reported with. |

## Sign-off

1. The pathologist reviews the exported ranges (or the import preview) against the named source.
2. Ranges imported with `verified_by` and `verified_date` are signed off at import by a user holding `results.approve`; all others stay
   `needs_review` until signed off in Settings > Catalog > Reference range review.
3. Changing the numbers, band, critical limits or text of a verified range resets it to `needs_review` automatically (database trigger), and the
   reset is audited.
4. `php artisan lab:ranges:report` counts ranges per source type, verified and awaiting review, for the sign-off meeting.

The software does not decide that a range is clinically valid; the lab does, by naming its source and having it verified.
