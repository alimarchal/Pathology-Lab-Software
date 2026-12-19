# Guide: sample (tube) numbering

Every tube gets a number that is printed on its label, scanned at the bench and sent to the analyzer as the sample ID. This guide covers how a lab chooses that number. Screen: **Settings > Sample numbering** (needs `settings.update`).

## Modes

| Mode | What happens |
|---|---|
| **Automatic** (default) | The system numbers every tube from the format below. Nothing to type. |
| **Automatic, or scan a pre-printed tube** | Numbered automatically; at collection the phlebotomist may scan a tube that already carries a printed barcode and that number is used instead. |
| **Scan or type every time** | No automatic number. A new tube waits (internally marked `TMP-...`, never printed) until the collection desk scans or types its barcode: *Collect* then asks for it, autofocused, Enter confirms. The order screen's "collect now" is not offered one-step in this mode. |

A typed or scanned barcode is upper-cased and must use `A-Z 0-9 - /` only (the characters every analyzer accepts), 3 to 30 characters. A barcode that is already used anywhere in the lab is refused with the order that holds it.

## Format

Write the format as text with tokens: `{BRANCH}` branch code, `{YY}` / `{YYYY}` year, `{MM}` month, `{DD}` day, `{SEQ:n}` running number zero-padded to n digits (exactly one per format). Ready-made formats:

| Format | Restart | Example |
|---|---|---|
| `S{BRANCH}{YY}{SEQ:7}` (the stock format, unchanged) | every year | `SMAIN260000012` |
| `{YY}{MM}{DD}-{SEQ:4}` (daily desk number) | every day | `261219-0001` |
| `{BRANCH}-{YY}-{SEQ:6}` (yearly lab number) | every year | `MAIN-26-000012` |
| `{YY}{MM}-{SEQ:5}` | every month | `2612-00012` |
| `L{SEQ:8}` | never | `L00000012` |

- **Restart period:** never / yearly / monthly / daily. Days and months are cut at midnight in the **lab's time zone** (Settings > company), not UTC. A restarting format must contain the date parts it restarts on (year; year + month; year + month + day), otherwise the same number would repeat and the screen refuses to save it.
- **Starting number** applies when a period's counter starts. **Set next number** moves the counter now (to continue a paper register).
- A format with `{BRANCH}` counts per branch; without it one counter serves the whole lab. Either way numbers are unique across the lab (a unique index on company + barcode backs it).
- **Letter per tube type** (off by default): a 1 to 3 character prefix per sample type (for example `H` haematology, `B` biochemistry) placed in front of the number. The running number is shared, so `H` and `B` tubes never collide.
- **Per-branch rule:** choose a branch in "Applies to" and save to give it its own rule; "Use the lab default again" removes it.
- A live preview shows the next three numbers. Changing the format affects new tubes only.

## Analyzer safety

Numbers longer than 30 characters are refused. Numbers longer than 20 are saved but flagged: many analyzers accept only about 20 characters in the HL7 / ASTM sample ID, so check the analyzer's setup card first. Both limits are in `config/lab.php` (`sample_numbering`).

## Changing a tube's number later

Needs `samples.edit_barcode` (Owner and Branch Manager by default; grant it per role in Access > Roles). Samples > Tubes > *Change number*: validated like a scanned barcode, recorded in the audit log (`sample_barcode_changed`, old and new number) and the new label opens for printing. Rejected tubes cannot be renumbered. Results already received from an analyzer under the old number stay with that number.

## How it works (for developers)

`App\Support\Lab\SampleNumbering` is the pure rule set; `App\Services\Lab\SampleNumberer` stores the rule in `settings` (`samples.numbering`, company row plus optional branch row) and draws the running number from `number_sequences` with a row lock inside the order's transaction, so a rolled-back order gives its number back and concurrent desks never share one. Yearly counters keep the original `type = sample, year = YYYY` row (existing counters continue); monthly and daily counters carry the period in `type` (`sample:202612`, `sample:20261219`) because `year` is a smallint. If a hand-typed barcode already holds the next automatic value, that value is skipped. Tests: `tests/Feature/Lab/SampleNumberingTest.php`, `SampleNumberingConcurrencyTest.php`.
