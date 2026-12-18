# Report extras: range bar, trend chart, smart page

All extras are OFF by default, so existing reports do not change. Configure under Settings > Report extras (company or branch); a template layout may override the range bar and trend chart.

## Range bar
A horizontal bar in the reference cell showing where the value sits relative to low/high. Only for numeric parameters with a range.

## Trend chart
Per numeric parameter, a server-rendered SVG chart (no JavaScript, works in mPDF, A4) across the patient's earlier released results with the same test, parameter and unit. Results in another unit are converted via `unit_conversions` into the newest result's unit; points that cannot be converted are excluded and noted. Only parameters with numeric history are charted. Also shown in the patient portal and staff patient page.

## Smart (patient-friendly) page
An extra page in English and Urdu (RTL) with: items worth discussing with the doctor, BMI/BMR only when real height and weight exist (patient vitals; never invented; adults only; height up to 3 years old, weight up to 180 days), and a short "what this test measures" text for about 60 common parameters. It never includes AI output and works offline.
**The glossary is a draft (`needs_clinician_review`). It has not been reviewed by a pathologist and must be before enabling.** Enabling the smart page requires an explicit clinician-review acknowledgement.

## Patient feedback
Off by default. Staff generate a single-use link per order (anonymous token, expires after 14 days by default); the patient gives a rating 1-5 and optional comment. Staff see the average, trend and low scores at Feedback (permission `feedback.view`).
