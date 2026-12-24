# Guide: digital signature stamp

A lab that issues thousands of reports a day cannot have a doctor sign each page. With the digital signature stamp the system prints the doctor's own signature image on the reports the doctor approved, automatically. Nobody else can cause it to print.

## What it is, and what it is not

- It is a visible stamp: the signature image, name, qualification, registration number, "Digitally signed, Ref XXXXXXXX", and the line "Electronically verified and signed on <time in the lab's time zone>". The QR on every page opens the verification page.
- The 8-character reference is the start of a keyed hash (HMAC with the application key) over the report, the signer and the version. It is stored with the signer record, so a printed report can be matched to what the system issued.
- It is **not** a cryptographic PDF signature (PKCS#7 / PAdES). The installed libraries (mPDF, FPDI) cannot create one, and the server has no certificate, so none is faked. Authenticity rests on the QR / verification page and the reference.

## Set-up

1. **Lab switch** (owner, `branding.manage`): Settings > Report design > Signatures > "Allow digital signature stamps". Default ON. Turning it OFF stops every stamp on newly issued reports; per-signer settings are kept.
2. **Signature profile** (a pathologist or owner with `signatures.manage` creates it: name, qualification, registration).
3. **The signer opens his own profile** and adds an image: upload PNG/JPG (white or transparent background, up to 1 MB and 4000 x 2000 px) or draw it on the canvas with finger, stylus or mouse. A preview is shown.
4. The signer ticks **"I authorise the system to apply my signature to reports I approve"** and switches **"Apply my digital signature automatically on reports I approve"** ON. Only the signer can switch it on; a profile manager can switch it OFF, remove the image, or replace it (which switches it OFF until the signer consents again).

## Which signatures print (up to three)

Settings > Approval & signatures > **Signatures on the report** has three places. Choose a person for each and switch it on or off. Only the places that are on print, in that order, on reports issued from then on. With none on, the people who approved the results print.

- A chosen person who did not approve results on the report prints with name, qualification and an empty line to sign by hand, never with the signature image.
- When the approver is not among the printed names, the line under the signatures says "Results approved by <name>", and the approver stays on record (`report_signers.printed = false`).
- Needs `branding.manage`; every change is in the audit log (`report_signatories_changed`).

## Verify and approve in one step

Settings > Approval & signatures > **Verify and approve in one step** removes the separate Verify button in every department: Approve does both. Who may approve, the own-entry rule and the call for critical values stay as they are.

## One or two people in the lab

On the same page: **May verify own entry** and **May approve own entry**. Both are off; switch on both when one person enters, verifies and approves.

## When a stamp prints

All of these must be true when the report is issued: lab switch on; profile active with an image; the signer's switch on with his own recorded consent; and the signer approved results that appear on this report. A user who only issues the report, or a co-signer who approved nothing on it, gets no stamp.

Otherwise the block prints name, qualification and registration with a blank line for a handwritten signature, and the footer line says the authorised signatory signs where required.

The stamp is frozen when the report is issued (`report_signers.stamped`, `stamp_ref`). Later profile changes never alter an issued report. An amended report is a new version and records the signer of the new approval.

## Storage and audit

Images are re-encoded on upload (metadata and active content removed), stored encrypted under the company's folder on the private disk (local or S3 as in `.env`), and served only through an authenticated route to the signer or a profile manager (`Cache-Control: no-store`). There is no public URL.

Audit log events: `digital_signature_consent_given` (user id and time), `digital_signature_disabled`, `digital_signature_image_changed`, `digital_signature_image_removed`, `digital_signature_lab_setting_changed`; profile edits are also logged by the normal model audit.

## Adding a real certificate signature later

1. Obtain a document-signing certificate (for example from a Pakistani or international CA, or an internal CA trusted by your partners) and keep the private key in an HSM or an encrypted file readable only by the application user.
2. Sign the final PDF bytes after rendering and before storage in `ReportLifecycleService::finalizeGroup` (the call to `ReportStorage::putPdf`). Use a maintained PAdES-capable tool or library (for example pyHanko, JSignPdf or a commercial PDF signer) from a queued job or a small service; it must append an incremental signature so the QR and the stored SHA-256 stay consistent (store the signed file's hash).
3. Check with `pdfsig report.pdf` (poppler) that the signature validates, then record the certificate serial on `report_signers`.

## Result review and AI interpretation

The signing doctor or pathologist (`ai.request`, held by the stock Pathologist and Radiologist roles) requests an AI interpretation from the AI panel on the result review screen. It stays off unless AI is enabled ([ai-interpretation.md](ai-interpretation.md)), and prints, once accepted and switched on, in the report's AI block with the unchanged English and Urdu disclaimer.
