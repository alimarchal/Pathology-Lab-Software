# Moving in from an old system

Four CSV importers bring a laboratory's data over. Use **Settings > Import** (a 5-step wizard: choose, upload, match columns, preview the first 20 rows with errors, confirm)
or the command line. Every import is **transactional** (an error rolls the whole import back unless you choose to skip invalid rows), **idempotent** (running it again
does not create duplicates) and **per company**. A dry run shows exactly what would happen and writes nothing.

| Import | Permission | Wizard / CLI name |
|---|---|---|
| Patients | `patients.import` | `patients` |
| Referring doctors and centres | `referrers.import` | `referrers` |
| Opening balances | `accounting.opening_balances` | `opening-balances` |
| Legacy reports (PDF/image files) | `patients.import` | `legacy-reports` |

The Owner role has all of them; the Branch Manager gets the patient and referrer imports; opening balances are Owner-only by default (a one-time go-live act). Anyone else can be granted them in Settings > Roles. There is no importer for the test catalog (the catalog is seeded, see going-live.md).

```
php artisan lab:import patients patients.csv --company=<id or slug> --dry-run
php artisan lab:import patients patients.csv --company=<id or slug>
php artisan lab:import patients patients.csv --company=<id> --skip-invalid       # import the good rows, report the bad ones
php artisan lab:import patients old.csv --company=<id> --map="Patient Name=name,Mob=phone"   # when headers are not recognised
```

Templates are downloadable from the wizard (button "Download sample CSV") and are reproduced below. Column headers are matched by English names and common aliases
(`mobile`, `contact`, `gender`, `date_of_birth`, `mrn`...); unmatched columns can be mapped by hand. CSV must be UTF-8; day-first dates (`31/12/1985`) and ISO dates are read.

## 1. Patients

```
name,sex,dob,age,phone,cnic,email,address,city,old_mrn,registered_at,guardian_name,blood_group
Ayesha Khan,female,14/03/1991,,0300-1234567,35202-1234567-1,ayesha@example.com,"House 12, Street 4",Lahore,OLD-1001,02/01/2019,,B+
Bilal Ahmed,male,,34,0300-1234567,,,"House 12, Street 4",Lahore,OLD-1002,15/06/2020,,
```

* Only `name` is required; give `dob` **or** `age` (an age becomes an estimated date of birth).
* Patients are created through the same model as the registration screen, so name, phone, CNIC, e-mail and address are **encrypted** and the **blind indexes** are filled: after import, search by phone or CNIC works exactly as for hand-registered patients. MRNs come from the company's normal gapless sequence.
* `old_mrn` is kept as an **external id** (unique per company): it is the idempotency key, and the way legacy reports and opening balances refer to the patient.
* **Duplicates:** same `old_mrn` already imported means skipped; an existing patient with the same phone, same name and a date of birth within about 13 months is reported as a probable duplicate and skipped; repeats inside the file are caught too.
* **Households:** patients sharing a phone number are linked into one household (as at registration).

## 2. Referring doctors and centres

```
code,name,type,specialization,qualification,pmdc_no,phone,email,address
DR-0001,Dr. Sana Malik,doctor,Physician,"MBBS, FCPS",12345-P,0321-5551234,sana@example.com,"Clinic 3, Main Boulevard"
,City Care Hospital,hospital,,,,042-35551234,,"Gulberg, Lahore"
```

`type` is doctor, hospital, clinic or agent. An empty `code` is generated (REF-000001...). The code is the external id, so a re-import skips known referrers.
Commission rules are not imported; set them in the app.

## 3. Opening balances

```
account,debit,credit,party_type,party,description
1010,150000,,,,Cash in hand at go-live
1100,48000,,patient,OLD-1001,Unpaid invoices
2010,,72000,supplier,SUP-001,Owed to supplier
3000,,126000,,,Opening balance equity (balances the entry)
```

* Posts **one balanced journal entry** (kind "opening") dated the go-live date (wizard field or `--date=YYYY-MM-DD`). **Unbalanced input is refused**: total debits must equal total credits. You supply the balancing equity line yourself, so nothing is invented.
* `account` is a code (or exact name) from the company's chart; the company must already keep books (accounting provisioned).
* Receivable / payable lines can carry a party (patient MRN or old MRN, corporate, insurer, supplier, referrer), so the sub-ledgers open with the right balances.
* One opening entry per company: running it again is a no-op ("already imported"). To correct it, reverse the entry in Accounting.
* Import patients and suppliers first so the parties exist.

## 4. Legacy reports (read-only)

```
patient,title,report_date,source_lab,file
OLD-1001,CBC,12/05/2022,Old Lab System,cbc_old1001_20220512.pdf
```

Each row links a **PDF/JPG/PNG file** to a patient with a date, a title and the source lab. Put the files in a folder next to the CSV (`--files-dir`) or in one zip (`--zip`; in the wizard upload the zip beside the CSV).
Files are stored encrypted on the private PHI disk as attachments of kind `legacy_report`, readable by people with `patients.view`, and cannot be edited as results.
They are **not structured results**: they do not appear in trend charts, delta checks or the repeat-test warning.
The files are reachable through `/patients/{id}/legacy-reports` (JSON); there is not yet a panel for them on the patient screen.

## What is deliberately not here

**Migrating structured historical results (values per parameter, with ranges and flags) is a separate project.** Every old system stores results differently; it needs a mapping of the old parameters to this catalog,
clinical review of units and ranges, and a rehearsal on a copy. The honest, safe approach offered here is to keep the old reports as read-only files. Start new results from go-live.

## Suggested order

1. Install and set up the company, branches, catalog and prices ([going-live.md](going-live.md)).
2. Import referrers, then patients (dry run first, read the report).
3. Import legacy reports.
4. On the go-live day, import the opening balances.
5. Run a backup and `lab:backup:verify` ([backup-restore.md](backup-restore.md)).

Each committed import writes an `import.committed` entry to the audit log (kind, file, rows created, duplicates skipped) and a row in `import_runs`.
