# Walkthrough: CBC + Lipid Profile, paid by cash and by card

Made by `tests/e2e/walkthrough-cbc-lipid.mjs` (fictional people, 1440 px wide). Pictures are in `patientA-cash/` and `patientB-card/`; the same file name in both folders is the same screen.
Prices come from the seeded default price list: CBC 900 + Lipid Profile 2,700 = PKR 3,600. Nothing was overridden.

Patient A, Ayesha Khan, 34, female, 0300-1234567, pays CASH. Patient B, Bilal Ahmed, 41, male, 0301-7654321, pays by CARD. B shares his mobile with his son Hamza Bilal (8, already registered).

## Sequence

| No. | Screen | Who | What they do / type |
|---|---|---|---|
| 01 | New order, "Find patient" | Receptionist | Types the mobile number. A: nothing found. B: the family strip shows "Family on ...4321" with Hamza Bilal, so B is recognised as the same household. |
| 02 | Register patient (Patients > New) | Receptionist | Full name, Sex, Age (years), Phone, CNIC (82101-...), City, Address. Save. |
| 03 | Patient 360 page | Receptionist | Checks the new record. |
| 04 | New order | Receptionist | Finds the patient, types CBC then LIPID in the test box (Enter adds), picks "Referred by" Dr. Sample Doctor. No discount. |
| 05 | Payment panel (same screen, right side) | Receptionist | See the cash and card sections below. |
| 06 | Invoice page, Print preview | Receptionist | Invoice shows PAID. "Print invoice" opens the Print preview sheet: A5 (half page) selected, colour. |
| 07 | Printed pages | Receptionist | A5 invoice (one page, with QR and portal login) and the 80 mm receipt, rasterised from the real PDFs. |
| 08 | Samples (Phlebotomist) | Phlebotomist | Sees the 2 tubes waiting, collects them, prints the barcode labels (08b). The Technician then receives them. |
| 09 | Result sheet (09a CBC, 09b Lipid) | Technician | Types values: Hb 12.8, RBC 4.6, PCV 38.5, MCV 86, MCH 28, MCHC 33, TLC 7.4, Platelets 265; Total Chol 212, TG 178, HDL 44, LDL 132 (VLDL and non-HDL fill in by themselves). Submit results. |
| 10 | Result sheet | Pathologist | 10a: one pathologist verifies. 10b/10c: a second pathologist approves (the person who verifies is not the one who approves). |
| 11 | Report page and printed A4 report | Pathologist | 11a the report page, 11b page 1 of the A4 PDF (CBC and Lipid together on one page). |
| 12 | Cashier: shift and day close | Receptionist / Owner | A: 12a the open shift, 12 day close with cash only. B: 12 day close with Card 3,600 and Cash 3,600; 12b shift closed; 12c day close after the shift is closed (expected cash 4,600 = 1,000 opening + 3,600 cash, card is not in the drawer). |

## Cash versus card (read from the code and the database)

| | Cash (A) | Card (B) |
|---|---|---|
| Fields on the payment panel | Amount only | Amount and "Reference / slip no." (free text, optional, max 80 characters). There is no separate last-4-digits, card type or approval-code field: the receptionist types whatever they want (here `POS-4821-AP778`) into the one reference box. |
| Open shift needed | Yes. `PaymentService`: cash calls `requireOpen`. With no open shift, Confirm order opens an "Open cash shift" box (opening cash, e.g. 1,000) first (05b). | No. Card calls `current`, so it works without a shift; if a shift is open the payment is linked to it (it was in this run) but it is not counted as drawer cash. |
| Partial then rest | Shown: 2,000 at the order (balance 1,600), the rest 1,600 taken later on the order page "Take payment" (05a to 05d). Two receipts. | Paid in full, one receipt (05). |
| Account debited (auto-posting, `PaymentPoster`, `moneyAccount`) | 1110-MAIN "Cash in Hand - Main Branch" (the branch cash drawer) | 1130 "Card Payment Clearing (POS)" |
| Account credited | 1141 "Receivables - Patients" (both) | 1141 "Receivables - Patients" |
| Day close | Cash row, and counts in "Net cash to deposit" and in the shift's expected cash | Card row, counts in "Net collection" only |

Other methods (bank transfer, cheque, online) debit the default bank account (1121); wallet debits 1135.

## UX observations

- The button says "Print invoice" but the sheet that opens lets you pick Thermal / A5 / A4; the format is chosen only after opening it. Fine, just not obvious.
- Card has no last-4 / approval-code field, only one reference box; labs that reconcile POS slips may want a second field.
- To pay the rest of a partly-paid cash order the receptionist leaves the done screen and goes to the order page, then "Take payment" (3 clicks).
- The family strip marks the found child as "Self" even though the receptionist searched with the father's phone and wants the father; Bilal has to be registered with "New patient" or "Add family member" and the wording does not say which.
- On the result sheet a row shows "Not performed" under the parameter name while a value is being typed, until the field loses focus (seen on MCHC and LDL).
- The seeded reference ranges all carry "Range not clinically reviewed" tags, so every sheet and the printed report show a warning. Expected for demo data, noisy for a walkthrough.
- Times: the printed invoice and receipt show 09:34 while the report for the same order shows 14:35 (company time zone Asia/Karachi). See the bug note in the run report: invoices and receipts format times in the server time zone (UTC), reports use the company time zone.
