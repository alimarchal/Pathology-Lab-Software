# AI analysis contracts (decision support; addendum 17 / 17b)

Routes live in `routes/ai.php` (prefix `/lab/ai`, names `ai.*`, middleware `web` + `auth`). Same conventions as `lab-contracts.md`: Inertia for browsers, JSON for `Accept: application/json`,
mutations answer `{message, data, ai_warning}`, errors `{message, reason, context?}` with the codes below. Permissions: `ai.view`, `ai.request`, `ai.review`, `ai.configure`.

**Every JSON response that carries AI text contains `ai_warning`** (a fixed constant, cannot be disabled; the UI must render it in a clearly marked box on every AI panel, PDF and portal view):

```json
"ai_warning": { "version": 1, "en": "AI-assisted analysis — may be wrong. It is not a diagnosis. Please consider other possibilities and clinical context.",
  "ur": "مصنوعی ذہانت کا تجزیہ — غلط بھی ہو سکتا ہے۔ یہ تشخیص نہیں ہے۔ براہِ کرم دیگر امکانات اور مریض کی طبی صورتِ حال کو بھی مدِ نظر رکھیں۔",
  "pending": { "en": "AI-generated, pending doctor review", "ur": "مصنوعی ذہانت سے تیار کردہ، ڈاکٹر کے جائزے کا منتظر" },
  "dir": { "en": "ltr", "ur": "rtl" }, "removable": false }
```

Urdu is `dir="rtl"` with the Urdu font; wrap Latin runs (codes, units, numbers) in `<bdi dir="ltr">`. Apple-style blur on panels, sheets and popovers: `backdrop-filter: blur(20px) saturate(1.6)`, soft border/shadow, light/dark aware, solid fallback without blur support and in print.

## Settings  [ai.configure]

`GET /lab/ai/settings` returns `settings` (never a key), `terms{version,en,ur}`, `ai_warning`:

```
platform_enabled, enabled, active (platform + company + current consent), consent{accepted_by, accepted_at, terms_version, current, required_terms_version},
use_recommended_models (default true), language ("both"|"en"|"ur", default both), monthly_budget_usd (default 25),
advanced{ providers[{provider,model}], ensemble_size, rate_per_hour, allowed_departments (null = all), auto_on_entered,
          custom{base_url,model}, available_providers[{name,label,default_model,configured,key_source: env|company|none}] },
effective_models[{provider, model, key_source}]
```

**The settings screen is one simple card**: on/off switch, consent tick (terms text from `terms`), "Use recommended models" (preselected), optional language, optional monthly budget. `advanced` is a collapsed block;
nothing in it has to be touched. Provider keys and models normally live in `.env`.

* `POST /lab/ai/settings/consent` `{accept: true}` records who/when/terms version (audited). Switching on without current consent: 422 `consent_required`.
* `PUT /lab/ai/settings` any of `enabled, use_recommended_models, language, monthly_budget_usd(>=1), advanced{providers[{provider,model?}] (<=3), ensemble_size 1-3, rate_per_hour, allowed_departments[uuid]|null,
  auto_on_entered, keys{provider: "secret"} (write-only, encrypted), clear_keys[provider], custom{base_url (public https), model}}`. 422 `invalid_ai_url` for a non-public URL.
* `GET /lab/ai/usage?month=YYYY-MM` `{month, analyses{total,done,failed}, calls, tokens_in, tokens_out, cost_estimate_usd, monthly_budget_usd, budget_used_percent, by_provider[{provider,model,calls,ok_calls,tokens_in,tokens_out,cost_estimate}], note}` (cost is an estimate).

## Analyses  [ai.view / ai.request / ai.review]

* `GET /lab/ai/analyses` filters: status, review_decision, order_id, source, confidence_label, models_disagree, pending_review, from, to. Sort: created_at, confidence_score, urgency. Rows are the short shape below plus `order_no`.
* `GET /lab/ai/orders/{order}/analyses` for the approval screen: `analyses[]` (full shape), `can{request,review}`, `ai{active,languages}`, `order_id`.
* `POST /lab/ai/orders/{order}/analyses` `{order_item_id?}` [ai.request]. `202` queued (`data.created: true`), `200` when the same input was already analysed (`created: false`, same analysis). The job runs on the queue: poll `GET /lab/ai/analyses/{id}`
  until `status` is `done` or `failed`. Refusals: `ai_disabled` 403, `consent_required` 403, `no_providers` 422, `department_not_allowed` 422, `no_results` 422, `order_cancelled` 409, `deidentification_failed` 422, `rate_limited` 429, `budget_exceeded` 429.
* `GET /lab/ai/analyses/{id}` full shape (PHI-read audited).
* `POST /lab/ai/analyses/{id}/review` `{decision: accepted|edited|rejected, edited_text (required for edited), edited_text_ur?, note?}` [ai.review]. 409 `not_done`, 422 `edited_text_required`, 422 `urdu_invalid`.
* `POST /lab/ai/analyses/{id}/print` `{print: bool}` [ai.review] (409 `not_reviewed` unless accepted/edited). Makes `Order::$ai_summary` available to the report renderer.
* `POST /lab/ai/analyses/{id}/patient-summary` `{language: en|ur}` [ai.review] 201; 409 `not_reviewed`, 422 `language_not_enabled`, 502 `ai_failed` (also when the Urdu fails the quality guard: write it by hand).
* `POST /lab/ai/analyses/{id}/patient-summary/approve` `{text?}` [ai.review]. Only approved summaries are visible to the patient (`Order::$ai_patient_summary`).

### Analysis shape

```
id, order_id, order_item_id, status (queued|running|done|failed), source (manual|auto), created_at, finished_at, error,
pending_review, label{en,ur}|null (the "pending doctor review" label, null once accepted/edited), review_decision, printed_on_report,
confidence{score, percent, label (high|medium|low), models_disagree}|null, urgency (routine|soon|urgent|critical),
-- when status = done (detail):
prompt_version, schema_version, payload_hash, providers[{provider,model}],
summary{en, ur|null}, urdu{status: ok|regenerated|hidden, hidden}, doctor_note{en, ur|null} (3-5 lines, engine composed, show first, details expandable),
urgency_text{en,ur}, interpretations[{rank,text_en,text_ur,codes[]}], also_consider[{en,ur|null}], could_be_wrong[{en,ur|null}],
followup_tests[{code,name,reason_en,reason_ur}] (validated against the lab's catalogue; unknown codes dropped, tests already ordered not repeated),
confidence_breakdown{formula, weights, components, models_ok, single_model, models_disagree, rule_disagreements, missed_flags[{code,flag}], caps[], patterns_fired[], dropped_followup_codes, models[]},
findings[{id, parameter_id, parameter_code, direction, cluster, urgency, text{en,ur|null}, evidence,
          confidence{score, percent, label, why[]}, agreement{models_agreeing, models_total, value, models_disagree},
          rule_check (agrees|disagrees|neutral), model_certainty, followup_codes[], breakdown}],
review{decision, by, at, text_en, text_ur, note}|null, patient_summary{text, language, approved, approved_at}|null,
usage{tokens_in, tokens_out, cost_estimate, latency_ms}, runs[{provider, model, purpose, parsed_ok, repaired, refused, tokens_in, tokens_out, latency_ms, error}]
```

UI notes: show `models_disagree` and `could_be_wrong` prominently, never collapse doubt away; when `urdu.hidden` show English only plus the engine's note. Raw model output and the sent payload are never returned.

## Print / portal hook (for the reports agent)

`$order->ai_summary` and `$order->ai_patient_summary` (see `docs/ai-analysis.md`). Bilingual, English LTR, Urdu RTL with Latin runs isolated, stacked, A4-safe, warning box always printed with the text.
