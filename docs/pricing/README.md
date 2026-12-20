# Market reference prices (PKR)

> **REFERENCE PRICES ONLY - REVIEW BEFORE CHARGING.** The prices in `database/seeders/Catalog/prices.php` are a starting point so a new lab does not begin with an empty tariff. Each is the **median** of the public list prices of the labs that list a matching test (in practice almost always one lab). Every lab must review them (cost, margin, city, taxes) before charging patients. Nothing here is a recommendation or an official tariff of any laboratory. Competitor names never appear in patient-facing screens or in the seeded data.

> **Legal caveat.** The terms of some of the source sites limit use of their price lists to "reference" (for example Chughtai publishes `Content-Signal: search=yes, ai-train=no, use=reference`). Nothing was bypassed and nothing is used for AI training, but whether a *client release* may include prices derived from them is a decision for the owner/lawyer. `database/seeders/Catalog/prices.php` and `prices_sources.php` ship with the app; `docs/_private/**` (raw captures, mapping, scripts) is git-ignored and does not ship. If the owner decides not to ship them, delete `prices.php` (the seeder then creates an empty list) or replace it with the lab's own tariff via `lab:import-prices`.

## Sources and access result (fetched 2026-12-17, extended 2026-12-20)
| Source | Result | Rows |
|---|---|---|
| Chughtai Lab (chughtailab.com) | robots.txt: `User-agent: *`, empty Disallow (allowed); `Content-Signal: search=yes, ai-train=no, use=reference`. Public Test List reads one static file (`/wp-content/uploads/tests-data.json`, 2,452 entries, plain PKR rates, no login). Re-used the 2026-12-17 capture (no new requests needed); it includes imaging. | 2,406 priced entries |
| IDC (idc.net.pk) | robots.txt (Yoast): `User-agent: *`, empty Disallow (allowed). Reachable now (earlier 403 not repeated). Test directory and the 113 `/service/` pages carry **no prices** (6 sampled, 1 s apart, no PKR figures); only health packages and Lp(a) have prices (captured earlier). No more IDC prices exist on public pages. | 46 rows (packages + Lp(a)) |
| Excel Labs, Dr Essa, Citilab, AKU, Shaukat Khanum and other Pakistani labs | **Not reachable**: the session network proxy allows only idc.net.pk, chughtailab.com and common hosts; connections to the other lab hosts were refused (HTTP 403 from the proxy). Not bypassed. Recorded as **blocked**; they can be added later from a machine that may reach them. | 0 |
| Drlogy | Software/marketplace for India; no PKR prices. | 0 |

So the "median of competitors" is, for 782 of 783 prices, a single lab (Chughtai). Only Lp(a) has two labs (IDC and Chughtai).

## Method
1. Parsed with python3 `-I` (all downloaded data treated as untrusted; names HTML-unescaped).
2. Matching is hand-curated, not auto-accepted. A token-overlap candidate generator proposes pairs; each pair is judged by hand. Imaging was matched by reading Chughtai's CT/MRI/MRA/USG/X-ray/Doppler/fluoroscopy/neurophysiology entries side by side with our names.
3. Confidence: `high` = same analyte/study, specimen and scope; `medium` = same analyte/study but scope, views, method or specimen not fully stated, or the lab only lists the send-out/outsourced version (reason in `match_method`); `low` = different method or different package contents. Only `high` and `medium` receive a price; `low` and no match stay blank. No "similar test" guessing, no percentage markups, no extrapolation.
4. CT and MRI: our names state no contrast, so they are matched at `medium` to the lab's plain (non-contrast) rate; contrast-only entries were used only where no plain rate exists and are noted.
5. **Price rule:** one value per lab (several entries of one lab for the same test are first reduced to their median); price = **median** of those values, rounded to the nearest 10 PKR. The median is used instead of the mean so one outlier lab cannot distort the price; the mean is stored beside it in the private mapping (`mean_pkr`) for comparison. A match from only one lab is flagged `single source` (count 1 in `prices_sources.php`).

## Coverage (priced = high/medium match with a price)
| Kind | Seeded tests | Priced before | Priced after | High | Medium | Still unpriced |
|---|---|---|---|---|---|---|
| Laboratory | 761 | 252 | **462** | 350 | 112 | 299 |
| Imaging (USG, X-ray, CT, MRI/MRA, Doppler, fluoroscopy, mammography, DEXA, ECG, echo, EEG, EMG/NCS, audiometry) | 341 | 0 | **291** | 159 | 132 | 50 |
| Narrative (histopathology, cytology, molecular, microbiology reports) | 68 | 30 | **30** | 10 | 20 | 38 |
| **Tests total** | **1,170** | **282** | **783** | 519 | 264 | **387** |
| Packages | 69 | 0 | 0 | 0 | 0 | 69 |

Single-source prices: 782 of 783 (Chughtai only); two-lab median: 1 (Lp(a)). Packages stay unpriced: package contents differ between labs, so every package match is `low`. Unpriced imaging is mostly nuclear medicine/PET (not listed by either lab), special views, obstetric add-ons and procedures without an equivalent public entry; unpriced lab tests are mostly panels whose content differs, add-on variants and niche send-out tests.

## Files (private, git-ignored, in `docs/_private/`)
- `competitor-prices.csv` - every public price captured (2,406 Chughtai + 46 IDC rows).
- `price-mapping.csv` - one row per seeded test and package (1,170 + 22): matched lab prices, `labs_matched`, `match_confidence`, `match_method` (lab test code and notes), `mean_pkr`, `single_source`, `our_price_pkr`.
- `raw/` - raw captures (Chughtai `tests-data.json`, IDC service sitemap); `scripts/` - `map_imaging.py`, `map_lab2.py` (hand-curated matches), `candidates.py`, `build_prices.py` (regenerates `prices.php`, `prices_sources.php` and the mapping).

## Caveats
- Competitor prices change often; re-check before use. IDC shows promotional prices on some pages.
- Prices are list prices without collection/home-sampling fees, urgent surcharges or taxes; they differ by city and panel vs single test.
- Chughtai outsourced/send-out items carry referral margins; imaging rates are for the plain study unless noted.
- Median of one lab is just that lab's price. A second and third lab (blocked in this session) would make the median meaningful.
- The database has no note column on price lists, so the "reference only, review before charging" flag lives in `TestCatalogSeeder::PRICE_NOTE`, this document and the README; UI that lists the seeded price list can show that constant.

## How the prices reach the software
- `database/seeders/Catalog/prices.php` - test code => PKR (783 tests). `database/seeders/Catalog/prices_sources.php` - test code => number of labs behind the price (1 = single source, 2 = median of two). Neither names a competitor. Both are generated by `docs/_private/scripts/build_prices.py`.
- `php artisan lab:seed-catalog {company|all}` (also run by `DemoSeeder`) creates the company price list **"Market reference (median of public lab prices)"** (`TestCatalogSeeder::PRICE_LIST_NAME`; description constant `PRICE_NOTE` = "Reference only, review before charging"), adds one `price_list_items` row per priced test and sets `tests.base_price` where it is still 0. It becomes the company's default list only when the company has none.
- **Upgrade path:** an install seeded earlier has a list named "Standard (Chughtai-reference)"; on the next seed (with or without `--refresh`) that list is renamed in place to the new name (same id, same items, same default flag) - no second list, no duplicated items, no price the lab edited is touched.
- Idempotent. `--refresh` only fills what is missing or unpriced; a `base_price` or price-list row the lab has edited is never overwritten, and lab-added rows are never deleted.
- Client's own tariff: `php artisan lab:import-prices {company} {file.csv} [--list="Name"] [--set-base] [--dry-run]`. CSV header `code,price` (test or package code, PKR, thousands separators allowed). Unknown codes and bad rows are reported and skipped; existing rows of that list are updated (an explicit import is an instruction, unlike the seeder). Without `--list` the company's default list is used (created if none).

### Regenerating prices.php
`python3 -I docs/_private/scripts/build_prices.py` (needs the private raw files; not available in a client checkout). It rewrites `prices.php`, `prices_sources.php` and `docs/_private/price-mapping.csv`.

## Where the raw files went

The raw competitor price list (`competitor-prices.csv`), the code-to-competitor mapping (`price-mapping.csv`) and the scraped test-name list (`test-directory-names.csv`) were moved out of version control into `docs/_private/` (git-ignored) so the repository can be shared with clients without redistributing a competitor's list. The seeded reference prices in `database/seeders/Catalog/prices.php` stay: they are starting points that every lab must review and change. Earlier commits on the development branch still contain the raw files in history.
