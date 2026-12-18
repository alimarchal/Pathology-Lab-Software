# Digital signature stamp: screenshots

Taken on a private copy of the app with demo data and a synthetic "Dr. Sana Pathologist" (not a real person) signing in with the Pathologist role. Signature images are synthetic scribbles.

| File | Shows |
|---|---|
| `1440-1-signatures-list.png` | Signatures tab, 1440 px: lab switch "Allow digital signature stamps" and the profile list (a pathologist sees only this tab). |
| `1440-2-digital-signature-on.png` | Signer's sheet: preview, Upload image / Draw, consent, "Apply my digital signature automatically" switched on, consent time. |
| `1440-3-draw-canvas.png` | Drawing the signature with the mouse (touch works the same). |
| `390-1-signatures-list.png`, `390-2-digital-signature-on.png`, `390-3-draw-canvas.png` | The same on a 390 px phone. |
| `printed-report-page-1.png` | Page 1 of the printed A4 sample report (rasterised 100 dpi): still one page, signature block pinned at the bottom. |
| `printed-signature-block-mixed.png` | Rasterised signature block (200 dpi): the middle signer has a stamp with "Digitally signed, Ref ...", the others have a blank line for a wet signature. |
| `printed-signature-block-wet.png` | Nobody has a stamp: name, qualification, registration and blank space for a handwritten signature. |

The printed samples come from `php artisan lab:reports:samples` (synthetic data; the "wet" variant was rendered with the stamp flag off). Time shown in the footer line uses the lab time zone.
