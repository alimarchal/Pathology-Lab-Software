# Analyzers (addendum 27)

How machines feed the LIS: per-instrument mode, family profiles, the TCP listener, the file-drop folder, pictures, and the manual-vs-machine conflict chooser.

> Nothing here claims certified compatibility with any manufacturer. Every profile is a generic template: **verify against your analyzer's interface spec** (codes, units, multipliers, character set, frame options) before switching an instrument on, and run a few known samples in `auto_import_review` first.

## 1. Mode per instrument

Settings > Instruments > (instrument) > Analyzer. Changeable at any time; every change is audited (`instrument_mode_changed`, with old and new mode, user and time).

| Mode | Message is logged | Values | Pictures |
|---|---|---|---|
| `manual_only` (default) | yes | none are applied or queued; a person can send a logged message to review ("Send to review queue") | stored and linked, never printed unless selected |
| `auto_import_review` | yes | every usable value waits in the review queue (reason `awaiting_review`) for one-click accept | stored and linked |
| `auto_import_direct` | yes | written to the sheet as `entered` (source analyzer); flags and critical rules as for typing. Unmapped, unmatched, released or flagged values still go to the queue | stored and linked |
| `off` | yes (status `discarded`) | never applied | never stored |

An instrument without its own mode inherits the **department default** (Settings > Instruments > Defaults); the default for a department is `manual_only`. The device is always acknowledged (HL7 `AA`), so it does not resend forever, even when the mode is `off`.

Redelivery is idempotent in every mode: a message is identified by `(instrument, SHA-256 of the raw message)`; a second copy is acknowledged and not stored again.

A person importing a CSV for a `manual_only` instrument gets review items (they asked for it); an `off` instrument refuses the import (422).

## 2. Profiles

Settings > Instruments > (instrument) > Analyzer > Profile. Twelve generic family templates are created for each company the first time the list is opened (or by `php artisan analyzer:seed-profiles all`): haematology 3-part and 5-part, biochemistry, immunoassay, electrolyte, urine strip, urine sediment, coagulation, blood gas, ECG, ultrasound, microscope. Each maps typical analyzer test codes to catalog parameter codes (`HB`, `WBC`, `NEUP`, `PLT`, `TC`, ...) with a multiplier, plus image codes (`WBC_HIST`, `RBC_HIST`, `PLT_HIST`, `SCATTER`...).

* Profiles are editable (name, codes, multipliers) and can be copied; deleting one leaves the instruments' own maps untouched.
* "Apply" copies the codes your catalog has into the instrument's own map and lists the ones it does not have (`missing`). It never overwrites a map you already have (`kept`).
* One analyzer code maps to one parameter per instrument (a known limit); when a code exists under several tests of the sample the ingestion falls back to the same parameter code on the sample.

## 3. TCP listener

```
php artisan analyzer:listen          # long running; --once opens the ports, runs a few passes and exits (connectivity check)
```

One port per instrument (Instrument > Connection > TCP port, 1024-65535, unique). The protocol follows the instrument's interface type:

* `hl7`: MLLP (`<VT>message<FS><CR>`). The reply is an ACK (`MSA|AA`, or `AE` on an internal error, `AR` for an unreadable or oversized message).
* `astm`: E1381/E1394. `ENQ` is answered `ACK`, each frame (`<STX>FN text <ETX|ETB> C1 C2 <CR><LF>`) is checked (checksum = sum of the bytes from FN through ETX, modulo 256, two hex digits) and answered `ACK`, or `NAK` for a wrong checksum / garbled frame; a repeated frame is acknowledged and ignored; `EOT` ends the message, which is then ingested.

Safety for a small server: a non-blocking single loop (one process, constant memory); max 20 connections (`ANALYZER_LISTEN_MAX_CONNECTIONS`); idle connections closed after 120 s; messages above `ANALYZER_MAX_MESSAGE_BYTES` (12 MB) are refused; a link that sends more than 20 bad frames is dropped; new or changed instruments are picked up every 30 s without a restart; a dropped database connection is re-opened once. **Allowed IPs** per instrument (exact address or CIDR, comma separated) are mandatory: with an empty list the connection is refused unless `ANALYZER_LISTEN_ALLOW_ANY_IP=true`. Raw TCP has no signature, so also firewall the ports to the analyzer VLAN. The HTTP signed endpoint (`POST /api/v1/analyzer/messages`, HMAC) is unchanged and stays the right choice for a gateway that can speak HTTPS.

### systemd

`/etc/systemd/system/pathlab-analyzer.service`

```
[Unit]
Description=Pathology LIS analyzer listener
After=network.target postgresql.service

[Service]
User=www-data
WorkingDirectory=/var/www/pathlab
ExecStart=/usr/bin/php artisan analyzer:listen
Restart=always
RestartSec=3
KillSignal=SIGTERM
TimeoutStopSec=15
# one-line logs go to the journal
StandardOutput=journal
StandardError=journal

[Install]
WantedBy=multi-user.target
```

`/etc/systemd/system/pathlab-analyzer-watch.service` is the same with `ExecStart=/usr/bin/php artisan analyzer:watch`.

```
systemctl daemon-reload && systemctl enable --now pathlab-analyzer pathlab-analyzer-watch
journalctl -u pathlab-analyzer -f
```

### supervisor

`/etc/supervisor/conf.d/pathlab-analyzer.conf`

```
[program:pathlab-analyzer]
command=php /var/www/pathlab/artisan analyzer:listen
user=www-data
autostart=true
autorestart=true
stopsignal=TERM
stopwaitsecs=15
redirect_stderr=true
stdout_logfile=/var/log/pathlab-analyzer.log

[program:pathlab-analyzer-watch]
command=php /var/www/pathlab/artisan analyzer:watch
user=www-data
autostart=true
autorestart=true
stopsignal=TERM
redirect_stderr=true
stdout_logfile=/var/log/pathlab-analyzer-watch.log
```

Restart both after a deploy (`systemctl restart pathlab-analyzer` / `supervisorctl restart pathlab-analyzer:*`).

## 4. File-drop folder (CSV and pictures)

`php artisan analyzer:watch [--once] [--interval=5] [--init]` scans `storage/app/analyzer-drop/<company8>/<instrument-code>/inbox` (`ANALYZER_DROP_ROOT`; the exact path is shown on the instrument's Connection tab). `--init` creates the folders for instruments set up for files or pictures. Share the `inbox` folder with the instrument's PC (SMB/SFTP) with write-only rights.

* `*.csv`, `*.hl7`, `*.txt`, `*.astm`: ingested like a message (CSV header `barcode,code,value[,unit,flag,run_id]`).
* `*.png`, `*.jpg`, `*.jpeg`, `*.bmp`: a picture. Name it `<sample barcode or order number>[__<kind>].<ext>`, with kind one of `wbc_histogram rbc_histogram plt_histogram scattergram urine_image ecg ultrasound microscope other`, for example `SMAIN260000123__wbc_histogram.png`.
* A file must be unchanged for 3 s. Good files move to `processed/`, rejected ones to `failed/` with a `.reason.txt`. Symlinks, dotfiles, other extensions and files above `ANALYZER_DROP_MAX_FILE_BYTES` are refused. `off` instruments are skipped.

## 5. Pictures

Sources: HL7 `OBX` with value type `ED` (base64 PNG/JPEG/BMP, e.g. `^IMAGE^PNG^Base64^<data>`), `RP` and ASTM references that name a file in the instrument's own inbox (URLs and paths are never followed), and the drop folder. ECG, ultrasound and microscope software use the same path (identify the visit by order number or tube barcode).

Validation: type decided by magic bytes only (PNG, JPEG, BMP; SVG, HTML, GIF, PDF and anything else is rejected), at most 5 MB (`ANALYZER_IMAGE_MAX_BYTES`) and 16 to 4096 px a side (checked from the header before decoding), then decoded and re-encoded (EXIF, GPS, text chunks and trailing bytes are dropped, BMP becomes PNG). Rejected pictures never block the numeric results; the count is shown on the message. The picture is stored through `AttachmentService` as kind `analyzer_image` (private `phi` disk, encrypted, thumbnail, signed URLs) and linked to the order and line by sample barcode (or order number). The logged HL7 keeps a short placeholder instead of the base64. Unmatched pictures wait under Analyzer > Pictures where a person links them to an order, or deletes them.

**Print on report**: per picture toggle (audited) on the result sheet and in the message view; the default for new pictures comes from the test template (Settings > Instruments > Defaults > "Print analyzer pictures"; the seeded CBC test has it on). The sheet shows thumbnails under the test; the PDF uses `ReportImageProvider` and `resources/views/reports/pdf/partials/analyzer-images.blade.php` (see `docs/api/report-contracts.md`).

## 6. Manual vs machine conflict

A person's own value is never silently replaced by a machine value, and a machine value is never silently replaced by typing. When both exist and differ the row shows both with source badges (typed / instrument name) and two buttons: keep typed (key **M**) or use analyzer (key **A**); the choice is audited (`result_conflict_resolved`) and may carry a note. Equal values are not a conflict. While a conflict is open the result cannot be verified or approved (`conflict_pending`); a verified or released result is changed only through an amendment. Accepting a queued machine value over a typed one keeps both and opens the same chooser.

## 7. Known gaps

* No host query or worklist download (analyzers cannot ask the LIS what to run); results are push only.
* One analyzer code maps to one parameter per instrument.
* Raw TCP is protected by IP allow-list and network firewalling only (no TLS); use the HTTPS endpoint through a gateway where the network is not trusted.
* Serial (RS-232) instruments need the built-in bridge (section 8) or a serial-to-TCP gateway.
* Profiles are generic; vendor-specific quirks are for you to adapt and verify.

## 8. Machine library, "Add machine" wizard, serial bridge

447 machines (haematology 81, chemistry 97, immunoassay 62, ISE 14, coagulation 25, urine 31, HbA1c 18, blood gas 18, ESR 10, microbiology 9, PCR 18, ELISA 19, ECG/ultrasound/microscope 39, generic 6) are seeded as reference data (`php artisan analyzer:seed-library`, also run by `db:seed`). Full list, one row per vendor and family: **[analyzer-machines.md](analyzer-machines.md)** (generated: `php artisan analyzer:library-docs`).

| Step | Where | What happens |
|---|---|---|
| Pick | Settings > Instruments > Add machine | search vendor/model or chip by type; the protocol, link and code template come from the library |
| Create | same | instrument (mode `manual_only`), free listener port (from 5100), allowed IP, your own editable profile and code map, all in one transaction, audited |
| Connect | flow diagram | `[Analyzer] -> [cable / network] -> [serial bridge] -> [LIS listener] -> [mapping] -> [result sheet]`, with the exact values to type on the machine at each step |
| Test connection | button | green / amber / red per step: listener answering, allowed IP, mapped codes, mode, last message. Checks this server only |
| Send sample message | button | dry run: builds a message in the machine's dialect, parses it, shows how each code maps. Nothing is stored |
| Map missing codes | button | suggests catalog parameters by code, name and test alias for codes the template could not place |
| Connection card | Print | one A4 page for the vendor engineer |

Units: the wizard asks whether the machine sends the catalog's units or SI (mmol/L, umol/L, g/L); for SI each mapped parameter gets multiplier = 1 / factor from the company's unit conversion table (parameters with no conversion, such as U/L enzymes, stay x1 and are listed). Which units a given machine sends is **not verified** for any model: check a printout.

Models with no code template are picture-only devices, washers, or the generic entries (shown as "Mapping needed" / "Pictures only" in the wizard).

Direction: the library records whether a machine can do two-way, but this LIS only receives results. Keep host query / order download **off** on the machine.

### What to install (everything else is built in)

| Situation | Install |
|---|---|
| Network (HL7 / ASTM over TCP/IP) | nothing |
| RS-232 analyzer | nothing if the LIS PC has the cable: run `php artisan analyzer:serial-bridge COM3 <port> --baud=9600 --format=8N1` (Linux: `/dev/ttyUSB0`). A USB-serial adapter needs its own Windows driver (FTDI or Prolific, by chip). Or use a hardware serial-to-TCP gateway (for example a Moxa NPort) as a TCP client to the same port |
| CSV / file export | nothing: share the instrument inbox folder, `analyzer:watch` reads it |
| Pictures (ECG, ultrasound, microscope) | nothing for JPEG/PNG. DICOM-only machines need a converter (for example Orthanc); PDF export and DICOM are not read |

Bridge on a separate PC: `--host=<LIS server IP>` and put that PC's IP in the instrument's allowed IPs. Run it as a service (NSSM on Windows, systemd or supervisor on Linux) like the listener in section 3.

### Setup checklist per vendor family

| Family | Protocol | On the machine | Watch out |
|---|---|---|---|
| Sysmex XN / XP / XS / XT | ASTM (LAN or RS-232) | host interface = ASTM, send automatically, sample ID = barcode | codes like `^^^^WBC^1` are read; KX-21 (not N) may use a Sysmex-specific serial format |
| Mindray BC / BS / CL | HL7 (LAN) | LIS = HL7, auto communication on | BC-series use LOINC-style identifiers; HGB may be g/L |
| Roche cobas c / e, Integra | ASTM | host communication on, result transmission | test codes are defined in the application setup |
| Abbott Architect / Alinity | ASTM | host interface on | codes are the assay numbers |
| Siemens Dimension / Atellica / Immulite / Centaur | ASTM | host interface on | check units per assay |
| Beckman AU / DxH / Access | ASTM | host on, LIS code per channel | DxH needs the host-connectivity licence |
| Erba / Transasia, URIT, Dirui, Rayto, Diatron | ASTM or HL7 (mostly RS-232) | output format and baud | semi-automatic units may not send the sample ID |
| Stago, Sysmex CA, ACL | ASTM | host on | PT/INR/APTT/fibrinogen units |
| Tosoh G8, Bio-Rad D-10 | ASTM / ASCII (RS-232) | data output on | NGSP % vs IFCC are different parameters |
| ISE (Medica, AVL, Erba Lyte) | simple RS-232 ASCII | print/serial output | may need a small converter: unverified |
| GeneXpert | ASTM / HL7 (LAN) | LIS option in GeneXpert Dx | licensed option on some versions |
| ELISA readers, POC readers | CSV | export `barcode,code,value,unit,flag` | cut-off call is done by the reader software |

### Honest limits

* No row was tested on real hardware; every row is flagged "verify against your analyzer's interface manual".
* The proxy used while building this blocked every vendor host: no manual, driver page or video was opened. Links are official home pages only, all marked `unchecked`.
* Chemistry and immunoassay codes are lab-defined on the analyzer; the template uses common names.
* HL7 picture identifiers differ per model: if histograms arrive as "other", copy the identifier from the message log into the profile picture codes.
* Microbiology (VITEK, Phoenix, BACTEC) carries bottle flags and simple text only, not full ID/AST.
* No worklist / host query, no DICOM, no PDF import.

