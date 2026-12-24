# Report extras: earlier results, range bar, trend chart, smart page

Earlier results are ON by default (last two visits, with the graph); every other extra is OFF. Configure under Settings > Report extras (company or branch); a template layout may override the range bar and trend chart.

## Earlier results
When the patient had the same test before, the report gets one narrow column per earlier visit (last two or last one, under the visit date) and a small line per numeric result: grey band = reference range, dot = today. A first visit prints no empty columns. Only released results of older visits are used, converted to the unit of the row. A method shared by all rows prints once above them, so the report does not get longer. A template layout may override it with `previous_results` (0-2) and `previous_graph`; a template with `show_trend` keeps its own history column. A report file that is already issued stays as it is until it is made again.

## AI analysis
Prints an AI analysis that a doctor accepted and marked with "Print on report"; on by default, and nothing prints until AI is switched on for the lab. See [ai-interpretation.md](ai-interpretation.md).

## Other switches
- Settings > Printing > **Note about ranges not reviewed**: the English and Urdu note under the results (on by default).
- Settings > General settings > Patient portal: print the login on invoices (on) and on lab reports (off); **Patient must choose an own password** (off: the printed 6-digit password keeps working).
- Every page carries the same letterhead and footer; the patient's details and the QR are on page 1 only.

## Range bar
A horizontal bar in the reference cell showing where the value sits relative to low/high. Only for numeric parameters with a range.

## Trend chart
Per numeric parameter, a server-rendered SVG chart (no JavaScript, works in mPDF, A4) across the patient's earlier released results with the same test, parameter and unit. Results in another unit are converted via `unit_conversions` into the newest result's unit; points that cannot be converted are excluded and noted. Only parameters with numeric history are charted. Also shown in the patient portal and staff patient page.

## Smart (patient-friendly) page
An extra page in English and Urdu (RTL) with: items worth discussing with the doctor, BMI/BMR only when real height and weight exist (patient vitals; never invented; adults only; height up to 3 years old, weight up to 180 days), and a short "what this test measures" text for about 60 common parameters. It never includes AI output and works offline.
**The glossary is a draft (`needs_clinician_review`). It has not been reviewed by a pathologist and must be before enabling.** Enabling the smart page requires an explicit clinician-review acknowledgement.

## Patient feedback
Off by default. Staff generate a single-use link per order (anonymous token, expires after 14 days by default); the patient gives a rating 1-5 and optional comment. Staff see the average, trend and low scores at Feedback (permission `feedback.view`).

## Large graph under the result

`reports.result_chart` (on by default; off by default when a lab has set earlier results to 0). For a test with one to three numeric values and at least one earlier released result: a line chart with up to five earlier values and today's, the lab's own limits as dashed lines and the normal range hatched. Bands with a name (for example "Prediabetes") appear only when the lab's reference text defines them. It gets smaller, then disappears, rather than add a page.
