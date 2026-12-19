# Printing invoices and receipts

Every invoice and receipt can be printed in three paper formats, in colour or black and white. Click **Print invoice** or **Print receipt** (billing, order screen, cashier "done" screen); a preview opens before anything is printed.

| Format | Paper | Use |
|---|---|---|
| Thermal 80 mm | roll, height fits the content | cashier counter |
| A5 (half page) | 148 x 210 mm portrait | saves paper; 3 to 8 test lines fit one page, longer invoices continue on page 2 with a slim repeated header |
| A4 | 210 x 297 mm | full page |

In the preview: switch paper (Thermal / A5 / A4) and Colour / Black and white, then **Print** or **Download**. Your last paper choice is remembered per person (Account settings preferences). A person with the settings permission can press **Use as lab default** to set the paper used when someone has no choice yet. Default if nothing is set: A4 for invoices, thermal for receipts.

Black and white is pure black on white (no tints; the status box is a plain frame). Set the lab default for the Print buttons with `print.colour_mode` (`colour` or `mono`, Settings > Report extras). Download, WhatsApp and e-mail copies stay colour unless black and white is chosen explicitly.

The invoice shows the lab name, address and phone, accent colour and logo from the branding profile (same as reports), patient, order, referring doctor, report-ready time, items, totals, a PAID / PARTIAL / DUE box, one QR code, and the patient's online-access block (portal address, Login ID, temporary password while it is unused and unexpired; never a password once the patient has their own). Switch the block off with `invoices.print_portal_credentials`.

**Layout (A4 / A5).** A clean grid: the info strip is equal columns with the label above the value (A4: Patient, Order, Referred by, Report ready in one row; A5: two rows of two), long doctor or patient names wrap inside their cell. Under the items: payments / samples on the left and the totals on the right, with the status stamp inside the totals block; the online-access block runs full width underneath with the QR on the left and aligned Portal / Login ID / Temporary password rows.

**Due, partial, paid.** An invoice keeps one number for life. Recording a payment turns its status to `partially_paid`, then `paid` (the printed stamp follows the balance, so every reprint shows it): a green PAID box (a plain bordered box in black and white), "Paid in full on <date>" and a "Payments received" list (date, method, receipt no, amount, received by on A4) for every payment. PARTIAL shows the received lines plus the balance due. The receipt stays its own document. A voided or cancelled invoice prints a VOID stamp and never the portal login.

**Sample / tube numbers (optional).** Setting `invoices.print_sample_ids` (default off; Settings > Report design > Printing, needs `settings.update`, audited as `print_sample_ids_changed`). When on and samples exist, the invoice lists each sample's type, tube and barcode (A4/A5 table, compact lines on thermal); when nothing is collected yet nothing is printed. Only barcode values are printed, no extra patient data.

Screenshots: `docs/screenshots/invoice-formats/`.

URL parameters (same endpoints as before): `/print/invoices/{id}` and `/print/receipt?invoice_id=` or `payment_id=` accept `format=thermal|a5|a4`, `colour_mode=colour|mono`, `for=print|view|download`, `download=1`. Anything else is refused with 422. Needs the `invoices.print` permission; every print is audited with its format.

## One report per test (default)

One order is always ONE invoice and ONE receipt (with one online-access login). The result reports are separate: by default every ordered test
gets its own report (`per_test`). A panel or package is one test line, so a Lipid Profile is one report and a CBC is another. Each report has its
own number (`{branch}-{order no}-{TEST code}`), signers, QR / verification link, release rule (unpaid holds only the reports whose department
requires payment), PDF and delivery (WhatsApp, e-mail, portal link). A test that is still pending has no report yet, and approved tests can be
released and printed while it waits; unapproved values never appear on another report.

A lab that prefers fewer papers can switch in Settings > Reports: `combined` (one report for the whole visit), `by_department`, or `per_test`, company-wide,
per branch, or per department (a department setting wins). After a switch, generating reports again issues the new set and supersedes the old ones.
Imaging, histopathology, cytology and ECG/echo tests are always their own report unless a department override says otherwise.
