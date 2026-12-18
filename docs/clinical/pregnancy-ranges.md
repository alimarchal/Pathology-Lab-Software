# Pregnancy reference ranges

Status: structure only. **This installation ships no pregnancy values.**

Some analytes (for example haemoglobin, TSH, creatinine, ALP) have trimester-specific reference intervals. We do not invent them. A
laboratory must enter the intervals it has validated (or adopted from a source its pathologist signs off on) itself.

## What exists in the product

- `reference_ranges.context` (`general` or `pregnancy`, default `general`). Every existing range is `general`.
- The range selector ignores a `pregnancy` range unless the order is flagged pregnant (`orders.is_pregnant`). When the order is pregnant and
  a `pregnancy` range matches the patient, it wins over the general one; when none matches, the general range is used as before.
- A `general` and a `pregnancy` range may cover the same sex/age window (the no-overlap constraint includes the context).
- A pregnancy range is a normal reference range: it starts as `needs_review`, it drives H/L and critical flags only as the lab has configured,
  and it goes through the same Clinical sign-off (Settings > Clinical sign-off) as every other range. Changing a signed-off range's clinical
  fields puts that row back to `needs_review`.

## How a laboratory adds pregnancy ranges

1. Open the test's reference ranges and add a range with context `pregnancy` (the API accepts `context: "pregnancy"`).
2. Enter the lower/upper limits, age and sex window, and critical limits the laboratory has validated. Optionally add the trimester in the
   range label or note.
3. A pathologist reviews the range on the Clinical sign-off page.

## Not done on purpose

- No default numbers, no import of published tables, no automatic trimester detection (the order records only "pregnant").
- Trimester-specific selection (gestational age) is not modelled; if the laboratory needs it, add one range per trimester with distinct
  labels and decide which is used at the counter.
