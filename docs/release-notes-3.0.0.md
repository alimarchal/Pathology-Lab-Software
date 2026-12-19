First numbered release of the Pathology Lab ERP / LIS (supersedes the 1.0.0-rc.1 candidate; version 3 is the owner's chosen number).
Supervised pilot use only: ranges and report templates still need pathologist / radiologist sign-off, and analyzers, WhatsApp, SMS, S3
and AI providers have not been run against real services (see `docs/feature-status.md`).

### Added

- **Digital signature stamps.** Per-signer upload or drawn signature, consent, auto-apply only on reports that signer approved, lab-wide switch, audit trail. Guide: `docs/guides/digital-signature.md`.
- **Clinical sign-off gate.** Unreviewed reference ranges and templates are marked on the sheet and the printed report (EN/UR footer); optional block on approval; Settings > Clinical sign-off.
- **Tenant safety net.** `forCompany()` scope on raw queries, guard test over every raw query, RLS evaluation (`docs/security/rls-evaluation.md`), CSP enforced by default in production.
- **Operations.** Encrypted backup and restore, `lab:upgrade`, data import wizard, release packaging, CI workflow.
- **Report gallery.** 38 sample orders across all categories with numbered screenshots (`docs/screenshots/report-gallery/`).

### Fixed

- Signature and AI-review times now use the lab time zone (they were UTC).
- AI notes containing Urdu line breaks no longer crash report PDF generation.
- AI interpretation prints by default when the doctor accepts it with "Print on report" (can be switched off per lab).
- An amended result that becomes newly critical now needs a new read-back call.
- Day-close totals use the lab time zone; feedback ratings no longer leak across branches.
- Result-entry grid rows have more vertical space (single separator line).

### Known limits

- No real PDF certificate signature (visible stamp, reference and QR only).
- Typing a value equal to a lab default leaves the row a draft until the section is confirmed.
- An amended result keeps printing the old value on the released report until a new version is issued.
- Many parameters have no seeded reference range; blank space remains at the bottom of page 1 on some reports.


---
