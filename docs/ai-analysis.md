# AI-assisted analysis of results (design notes)

Decision support only (addendum sections 17 and 17b). The AI never enters, verifies, approves or releases a result, never changes a flag and never
writes to `results`, `order_items` or any status. It writes only to `ai_analyses`, `ai_analysis_runs`, `ai_analysis_findings` and (when
settings change) the `settings` row `ai.settings`. A test (`AiAnalysisFlowTest::test_results_flags_and_statuses_are_never_changed`) checksums
the result tables before and after a run.

## Switches (all must be on)

1. `AI_ENABLED=true` in `.env` (default false). Platform switch; with it off nothing is sent and the auto-trigger listener is inert.
2. The company turns AI on in its settings **and** has accepted the current terms (`config('ai.terms_version')`). A new terms version needs new consent.
3. At least one model with a key (company key or `.env`).

## What leaves the server

`AiPayloadBuilder` builds an allow-listed JSON: `patient{age_band, sex, pregnant}`, scrubbed `clinical_note`, `results[]{code,name,test,value,unit,
ref_low,ref_high,critical_low,critical_high,ref_text,flag,delta_percent,delta_flag,previous[]{value,unit,flag,days_before}}` (`previous` = the last two earlier values, never with a date). No name, CNIC, phone, address, MRN, order number, dates or ids.
`PhiScrubber` removes e-mails, links, CNIC, phone-like runs (9+ digits), long digit runs, ID-like tokens after cue words, dates, titled names
(`Mr/Dr/...`), relationship cues (`s/o`, `referred by`...), and every word of the per-patient denylist (patient, guardian, referrer, corporate, address, city, MRN,
order no). Finally `leaks()` re-checks the finished JSON against the denylist (also digit-form of phone/CNIC); a hit refuses the request
(`deidentification_failed`). The note is wrapped in `<clinical_note>` and the prompt calls it untrusted (prompt-injection guard).
The exact sent payload is stored **encrypted** on the analysis (`payload.sent`) with its sha256 (`payload_hash`) so an auditor can prove what was sent.
Department gating: results of departments not in `allowed_departments` are dropped; none left means `department_not_allowed`. `null` = all departments.

## Prompts and schema

`resources/ai/prompts/analysis.v1.md` and `patient_summary.v1.md`; the version string and `schema_version` are stored per analysis. Bump the file name
(`analysis.v2.md`) and `config('ai.prompt_version')` to change wording: old analyses keep their version. The model output schema is `App\Support\Ai\AiSchemas`
(`summary_en/summary_ur`, `urgency`, `urgency_text{en,ur}`, `findings[]`, `interpretations[]`, `also_consider[]`, `could_be_wrong[]`, `follow_up[]`; every human text is an
`{en, ur}` pair). Validated locally (`JsonSchemaValidator`) whatever the provider supports.

## Providers

`App\Services\Ai\Providers\AiProvider` (interface) with drivers: `AnthropicProvider` (Messages API, forced tool with the schema), `OpenAiProvider`
(chat completions, `json_schema` response format), `GeminiProvider` (generateContent + converted response schema), `OpenAiCompatibleProvider` (DeepSeek and any
self-hosted/medical model: `json_object` or none; schema is appended to the system prompt). Plain Laravel `Http`: no SDKs, no redirects, timeouts from `config/ai.php`,
retries with back-off on 429/5xx/connection errors (`Retry-After` honoured, capped), auth errors are not retried. `StructuredRunner` adds: oversize cap, refusal handling, JSON/schema
validation and **one** repair retry that tells the model what was wrong. A failing model becomes a failed `ai_analysis_runs` row; the ensemble continues with the rest.
Company-supplied custom base URLs must be public https (`UrlGuard`; `AI_ALLOW_PRIVATE_HOSTS=true` lifts this for a self-hosted model on your LAN).

## Confidence (computed, shown with its parts)

Per finding (grouped across models by parameter + direction, with an interpretation-cluster bonus):

`confidence = 0.45 * agreement + 0.40 * rules + 0.15 * stated`

* **agreement**: share of the successful models reporting that finding; `x (0.75 + 0.25 * cluster_match)`. One model alone gives a neutral 0.5 and the score is capped at 0.79.
* **rules** (`DeterministicRules`): 1.0 lab flag agrees and a rule pattern supports it (microcytic hypochromic indices, macrocytic/normocytic anaemia, raised ALT/AST, raised ALP, raised creatinine/urea,
  HbA1c bands 5.7 / 6.5, raised LDL/TC/TG, raised WBC, abnormal TSH, Na/K); 0.8 flag agrees only; 0.5 not checkable; **0.0 contradiction** (opposite or normal flag, a parameter that is not in the results, a quoted value that
  differs from the lab value, "critical" when the lab did not flag critical). A contradiction caps the finding at 0.49 (Low): disagreement with the lab's flags always downgrades.
* **stated**: the model's own certainty, shrunk toward 0.5 (deviation halved).

Labels: High >= 0.80, Medium 0.50-0.79, Low < 0.50. `models_disagree` is raised when a finding is not reported by every model or models give opposite directions. The analysis score is the urgency-weighted mean
of its findings minus 0.15 per critical and 0.03 per other lab-flagged parameter the AI did not mention (`missed_flags`), capped like a finding. The full breakdown is stored on the analysis and on every finding.
A critical lab flag always makes the finding and the analysis `critical` (the lab decides urgency, not the model).

## Bilingual output and the Urdu quality guard (17b)

Models return English and Urdu together (Urdu in natural clinical Urdu with parameter codes, values and units in English inline). `UrduGuard` checks Arabic-script share, length against the English twin,
forbidden scripts (Devanagari/CJK), degenerate repetition, JSON residue, and that every finding keeps its parameter code inline. A failure uses the single repair retry as a **regeneration**. If Urdu still fails the
provider's run is kept for English but its Urdu is blanked; if no model produced good Urdu, `urdu_status = hidden`, every `ur` field is `null`, the English text is complete and a note says so. It is never shown broken.
`urdu_status`: `ok`, `regenerated`, `hidden`.

The **doctor note** (3-5 lines, English + Urdu) is composed by the engine from the consolidated result (key findings, overall confidence with the models-agreement, suggested follow-up, urgency, a doubt line), so it
reflects the average of the models rather than one model's voice. `also_consider` and `could_be_wrong` are never empty: the models' own lists plus engine notes (models disagree, low confidence, contradictions with the lab,
unmentioned lab flags, single model, Urdu hidden).

## The fixed warning

`App\Support\Ai\AiWarning` holds the mandatory English and Urdu warning as constants (never model-generated, never configurable, `removable: false`). It is returned as `ai_warning` in every JSON response that carries AI
text and as `warning` in the print payload. Until a doctor accepts, the analysis also carries `label` = "AI-generated, pending doctor review" (en/ur).

## Review, printing and the patient

* `POST .../review` accepted | edited (English text required; Urdu optional and run through the guard) | rejected. A rejected input can be requested again. Every decision is audited.
* `POST .../print` switches the accepted/edited analysis on for the report (only one printed analysis per order).
* `POST .../patient-summary` (en|ur) writes a plain-language text from the **reviewed** summary + de-identified results; `.../approve` (optionally with edited text) releases it. Regenerating withdraws the approval.

### Hook for the report renderer (do not edit the reports templates from here)

```php
$ai = $order->ai_summary;            // null unless a doctor accepted/edited it AND switched "print on report" on
$patient = $order->ai_patient_summary; // null until approved
```

`App\Models\Concerns\HasAiSummary` (used by `Order`) provides both accessors; they only read. `$order->ai_summary` returns:

```
warning{en,ur,pending,dir,removable}, title{en,ur}, languages{en,ur} (company language setting + Urdu guard), dir{en:ltr,ur:rtl},
text{en,ur}, doctor_note{en,ur}, also_consider[{en,ur}], could_be_wrong[{en,ur}], confidence{percent,label,models_disagree}, urgency,
reviewed_by, reviewed_at, decision, layout{a4_safe,stack,isolate_latin_in_urdu}
```

Rendering rules for the reports agent: always print the `warning` box (both languages, if the language setting hides one, still print the warning in both) before the text; English block `dir="ltr"`, Urdu block
`dir="rtl"` with the Urdu font and Latin runs (parameter codes, units, numbers) wrapped in `<bdi dir="ltr">` / `unicode-bidi: isolate`; stack the two blocks (or two columns with `break-inside: avoid`) so the section fits
A4 without clipping; no blur in print (solid background). Print the "reviewed by / date" line. Never print an analysis that is not in `ai_summary`.

## Operations

* Queue: `RunAiAnalysisJob` (tenant-aware, one try, 300 s timeout, atomic claim `queued -> running`, so a duplicate delivery does nothing). Needs a queue worker in production (`QUEUE_CONNECTION=database`).
* Idempotency: `input_hash = sha256(payload_hash | prompt_version | schema_version | sorted providers)`; a partial unique index allows only one non-failed, non-rejected analysis per order and input.
* Budget and rate: per-company monthly budget (estimated USD from tokens and `config/ai.php` prices, default `AI_DEFAULT_MONTHLY_BUDGET_USD=25`) and per-hour limit (default 30). Repeats of the same input are free.
* Auto-trigger (advanced setting `auto_on_entered`, on by default once a lab switched AI on): `AiServiceProvider` starts one debounced `AutoAnalyseOrderJob` per order when results reach `entered` or an entered value is corrected; it requests one analysis per fully entered test. The same input is never sent twice. With `AI_QUEUE=deferred` (default) it runs after the response, without a worker; with a real queue it waits 90 s first.
* Auditing: Auditable models (clinical text masked, raw model output excluded) plus custom events `ai_analysis_requested`, `ai_analysis_reviewed`, `ai_print_toggled`, `ai_patient_summary_generated|approved`, `ai_settings_updated`, `ai_consent_accepted`.
  Provider keys never appear in the audit log, responses or logs. No PHI is logged; provider error text is cut to 200 chars.
* Existing companies need the new permissions: run `DefaultRoles::provision($companyId)` (or save the role once) so `ai.*` rows reach the default roles. Plan modules: `ai` is a switchable module in `ModuleCatalog`.
