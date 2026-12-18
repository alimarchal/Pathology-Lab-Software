# Guide: connecting analyzers

Honest status: the HL7 (MLLP) / ASTM listener, file-drop reader, serial bridge, mapping and conflict handling are covered by automated tests. **No instrument model has been tested on real hardware.** Every machine in the library is a template from general knowledge: check it against the analyzer's own interface manual and run a few known samples in review mode before trusting it.

Full reference: [../analyzers.md](../analyzers.md) (modes, profiles, listener, conflicts, known gaps) and the generated machine list [../analyzer-machines.md](../analyzer-machines.md) (447 models, protocol / link per model).

## Path A: add a machine with the wizard (recommended)

1. Settings > Instruments > Add machine. Search the vendor or model (library of 447 models; `php artisan analyzer:seed-library` loads or refreshes it).
2. Create it. The instrument starts in mode `manual_only`: nothing is imported yet. The wizard allocates a free listener port (from 5100), the allowed IP, an editable profile and a code map.
3. On the machine, type the values the flow diagram shows at each step (protocol, IP, port, sample ID source).
4. Press Test connection. Each step turns green / amber / red (listener answering, allowed IP, mapped codes, mode, last message). It checks this server only; nothing is sent to the analyzer.
5. Press Send sample message for a dry run: the LIS builds a message in the machine's dialect, parses it and shows how each code maps. Nothing is stored.
6. Press Map missing codes for codes the template could not place; review the suggestions.
7. Print the connection card (A4) for the vendor engineer.
8. Switch the instrument to `auto_import_review` and run known samples. Only move to `auto_import_direct` after you trust the mapping.

## Path B: run the listener (network analyzers)

```bash
# .env
ANALYZER_LISTEN_HOST=127.0.0.1        # 127.0.0.1 = this machine only; use the lab server LAN address to accept analyzers directly
ANALYZER_LISTEN_ALLOW_ANY_IP=false    # keep false: each instrument has its own allowed IP
ANALYZER_LISTEN_MAX_CONNECTIONS=20
```

```bash
php artisan analyzer:listen --once    # connectivity check: open the ports, a few passes, exit
php artisan analyzer:listen           # run under supervisor / systemd in production
```

Supervisor and systemd units: [../deploy.md](../deploy.md) section 3 and [../analyzers.md](../analyzers.md) section 3. Open the instrument ports in the server firewall for the analyzers' IPs only. Raw TCP has no TLS: protect it with the IP allow-list and the network, not the internet.

## Path C: RS-232 analyzers

On the PC the cable is plugged into (Windows `COM3`, Linux `/dev/ttyUSB0`):

```bash
php artisan analyzer:serial-bridge COM3 5101 --baud=9600 --format=8N1 --once   # check
php artisan analyzer:serial-bridge COM3 5101 --baud=9600 --format=8N1          # run as a service
```

`5101` is the listener port shown in the wizard. Bridge on a different PC from the server: add `--host=<LIS server IP>` and put that PC's IP in the instrument's allowed IPs. A USB-serial adapter needs its own driver (FTDI or Prolific).

## Path D: file drop (CSV / pictures)

```bash
php artisan analyzer:watch --init     # create the inbox / processed / failed folders per instrument
php artisan analyzer:watch            # run under supervisor
```

Drop result files (`.csv .txt .hl7 .astm`) or pictures (`.png .jpg .bmp`) in the instrument's inbox folder shown on the instrument screen. Folders are isolated per company (hash of the company id plus a `.company-owner` marker). Extra env keys: `ANALYZER_LISTEN_IDLE_TIMEOUT`, `ANALYZER_MAX_MESSAGE_BYTES`, `ANALYZER_IMAGE_MAX_BYTES`.

## Limits to tell the client

- Results are push only. There is no worklist download or host query: keep "host query" off on the machine.
- Pictures: JPEG / PNG only. DICOM and PDF export are not read.
- One analyzer code maps to one parameter per instrument; units (SI vs conventional) are handled with the unit-conversion table per mapped parameter.
- Microbiology analyzers (VITEK, Phoenix, BACTEC) deliver flags and simple text, not full ID / AST.
