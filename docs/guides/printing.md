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

URL parameters (same endpoints as before): `/print/invoices/{id}` and `/print/receipt?invoice_id=` or `payment_id=` accept `format=thermal|a5|a4`, `colour_mode=colour|mono`, `for=print|view|download`, `download=1`. Anything else is refused with 422. Needs the `invoices.print` permission; every print is audited with its format.
