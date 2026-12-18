# Competitor price research (PKR)

> **REFERENCE PRICES ONLY - REVIEW BEFORE USE.** The `our_price_pkr` values are derived from Chughtai's public list prices (a single list price in almost every case, not a market median), matched by hand with `high`/`medium` confidence. They are a starting point so a new lab does not begin with an empty tariff. Every lab must review and adjust them (cost, margin, city, taxes) before charging patients. Nothing here is a recommendation or an official tariff of any laboratory.

Fetched on **2026-12-17**. Raw downloads: `/tmp/scaf/pricing-raw/` (not committed). Parser scripts: `/tmp/scaf/pricing-scripts/` (`parse_idc.py`, `dump_catalog.php`, `build.py`).

## Files
- `competitor-prices.csv` - every public price captured (source, source_test_name, price_pkr, source_url, fetched_on). 46 IDC rows (packages + Lp(a)) and 2,406 Chughtai rows (every priced entry of Chughtai's public test directory, source test code in the name; includes imaging, vaccines, outsourced and home-care items, only the lab tests are mapped).
- `price-mapping.csv` - one row per catalog test/package (516 rows = 494 tests + 22 packages, re-dumped from `database/seeders/Catalog/*.php` on 2026-12-17) with matched IDC / Chughtai price, `match_confidence`, the Chughtai test code(s) and notes in `match_method`, and the proposed `our_price_pkr`.

## Sources and access result
| Source | Result |
|---|---|
| Chughtai Lab (chughtailab.com) | Now reachable. robots.txt: `User-agent: *` Disallow empty (allowed), `Content-Signal: search=yes, ai-train=no, use=reference` (price comparison for the owner is reference use; nothing here is used for AI training). The public **Test List** (`/tests/`) is a JS page that loads one static file, `/wp-content/uploads/tests-data.json` (name, code, rate PKR, permalink for 2,452 entries). That single file was read instead of crawling 2,450 test pages. About 16 requests in total, sequential, 1 s apart. Prices are plain PKR list rates; no login. |
| IDC (idc.net.pk) | Unchanged: public test list has no prices; only health packages and Lp(a) priced (46 rows). |
| Drlogy | Software/marketplace for India; no PKR prices. |

## Method
1. Chughtai test list parsed with python3 `-I` (data treated as untrusted; names HTML-unescaped).
2. Matching is hand-curated (not fuzzy auto-accept): candidate generation by token overlap against names and synonyms, then each pair reviewed. Mapping table is in `/tmp/scaf/pricing-scripts/build2.py` (our code -> Chughtai code(s), confidence, note).
3. Confidence: `high` = same analyte, specimen and scope; `medium` = same analyte but scope/method/specimen not fully stated, or panel content may differ (reason in `match_method`); `low` = different method (e.g. our rapid card vs their lab immunoassay) or different package contents. Nothing is guessed; no match = blank. Rows that Chughtai only offers as a different specimen, a sum of two tests, or a combined IgM/IgG pair are left blank.
4. **Pricing rule (unchanged):** `our_price_pkr` = MEDIAN of the available competitor list prices (one value per competitor; several Chughtai entries for the same test are first reduced to their median) rounded to the nearest 10, **only for `high` or `medium`**; blank otherwise. Only Lp(a) has two competitors (IDC 2,400 and Chughtai 2,300/2,000 -> 2,280). All other proposed prices are therefore a single Chughtai list price, not a true median.

## Coverage (Chughtai job)
"Chughtai price" = a Chughtai price attached to the row (including low); "priced" = rows with a proposed `our_price_pkr` (high/medium).

| Department | Catalog rows | With Chughtai price | High | Medium | Priced (our_price_pkr) | Low only (no price) | Unmatched |
|---|---|---|---|---|---|---|---|
| chemistry | 114 | 81 | 68 | 13 | 81 | 0 | 33 |
| endocrinology | 58 | 38 | 36 | 2 | 38 | 0 | 20 |
| hematology | 57 | 33 | 27 | 6 | 33 | 0 | 24 |
| histopathology | 25 | 12 | 5 | 7 | 12 | 0 | 13 |
| immunology | 95 | 49 | 28 | 15 | 43 | 6 | 46 |
| microbiology | 29 | 16 | 6 | 10 | 16 | 0 | 13 |
| molecular | 38 | 21 | 16 | 5 | 21 | 0 | 17 |
| toxicology | 17 | 7 | 3 | 4 | 7 | 0 | 10 |
| tumor_markers | 21 | 8 | 7 | 1 | 8 | 0 | 13 |
| urine_stool | 40 | 24 | 17 | 7 | 24 | 0 | 16 |
| packages | 22 | 4 | 0 | 0 | 0 | 7 | 15 |
| **Total** | **516** | **293** | **213** | **70** | **283** | **13** | **220** |

The unmatched rows are mostly niche or send-out tests Chughtai does not list, our add-on variants (pregnancy trimester ranges, 24-hour urine panels, pre-analytic variants), and most packages (Chughtai packages differ from ours in content).

## Caveats
- Competitor prices change frequently; IDC shows promotional ("discounted") prices on many pages. Re-check before use.
- Check each competitor's terms of use before using their prices commercially. Chughtai's robots file reserves AI-training rights.
- IDC packages and our packages differ in content; package matches are `low` and deliberately have no proposed price.
- Panel vs single-test prices differ; collection / home-sampling fees and urgent surcharges are not captured.
- Single-test prices now come from one competitor only (Chughtai); a second source (own costing, other labs' published lists) would make the median meaningful.
- Chughtai list rates may include their processing/handling policy and differ between Lahore and other cities; outsourced tests (marked AKU/outsource in `match_method`) carry referral margins.

## How the prices reach the software
- `database/seeders/Catalog/prices.php` - test code => PKR, generated from the rows of `price-mapping.csv` that have `our_price_pkr` (283 tests; packages have no proposed price).
- `php artisan lab:seed-catalog {company|all}` (also run by `DemoSeeder`) creates the company price list **"Standard (Chughtai-reference)"**, adds one `price_list_items` row per priced test and sets `tests.base_price` where it is still 0. It becomes the company's default list only when the company has none.
- Idempotent. `--refresh` only fills what is missing or unpriced; a `base_price` or price-list row the lab has edited is never overwritten, and lab-added rows are never deleted.
- Client's own tariff: `php artisan lab:import-prices {company} {file.csv} [--list="Name"] [--set-base] [--dry-run]`. CSV header `code,price` (test or package code, PKR, thousands separators allowed). Unknown codes and bad rows are reported and skipped; existing rows of that list are updated (an explicit import is an instruction, unlike the seeder). Without `--list` the company's default list is used (created if none).

### Regenerating prices.php
```bash
python3 -I - <<'PY'
import csv
rows = [(r['our_code'], r['our_price_pkr']) for r in csv.DictReader(open('docs/pricing/price-mapping.csv')) if r['our_price_pkr'].strip()]
body = ''.join(f"    '{c}' => {int(float(p))},\n" for c, p in sorted(rows))
hdr = open('database/seeders/Catalog/prices.php').read().split('return [')[0]
open('database/seeders/Catalog/prices.php', 'w').write(hdr + 'return [\n' + body + '];\n')
PY
```

## Where the raw files went

The raw competitor price list (`competitor-prices.csv`), the code-to-competitor mapping (`price-mapping.csv`) and the scraped test-name list (`test-directory-names.csv`) were moved out of version control into `docs/_private/` (git-ignored) so the repository can be shared with clients without redistributing a competitor's list. The seeded reference prices in `database/seeders/Catalog/prices.php` stay: they are starting points that every lab must review and change. Earlier commits on the development branch still contain the raw files in history.
