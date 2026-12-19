# Invoice formats (screenshots)

Rasterised PDF pages (110 dpi) from the real renderer with fictional data (lab, patient, items, login); the temporary password shown is sample data.

- `3-tests-due-{thermal,a5,a4}-1.png` 3-test invoice with an unused temporary password, discount, DUE
- `partial-{thermal,a5,a4}-1.png` PARTIAL: two payments received, balance due
- `paid-samples-on-{thermal,a5,a4}-1.png` PAID: green stamp, "Paid in full on", payments received, plus the optional Samples list (`invoices.print_sample_ids` on)
- `mono-paid-{thermal,a5,a4}-1.png` the same PAID invoice in black and white (bordered stamp)
- `long-names-{thermal,a5,a4}-1.png` long patient and doctor names wrapping inside the info grid
- `long-25-a4-{1,2}.png`, `long-25-a5-{1,2}.png` 25 lines, two pages, header repeated on page 2, PARTIAL
- `urdu-patient-{thermal,a5,a4}-1.png` Urdu patient name (samples list on)
- `void-{thermal,a5,a4}-1.png` VOID invoice: no portal credentials
- `preview-modal-{1440,390}-{a4,a5,thermal-mono}.png` the print preview in the app (taken before this layout change; the preview shows the PDF inside the iframe)
