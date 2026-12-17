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
* Serial (RS-232) instruments need a serial-to-TCP gateway.
* Profiles are generic; vendor-specific quirks are for you to adapt and verify.
