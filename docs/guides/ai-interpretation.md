# Guide: AI interpretation (decision support, off by default)

The AI never enters, verifies, approves or releases a result and never changes a flag. It writes a suggested interpretation that a doctor must Accept, Edit or Reject. Only an accepted analysis can be switched on to print on the report, always with the advice that it may be wrong, is not a diagnosis, and that the report must be shown to a qualified doctor (a lab may word it differently at Settings > Report extras, never leave it out). Design notes: [../ai-analysis.md](../ai-analysis.md).

## Three switches, all must be on

1. Platform: `AI_ENABLED=true` in `.env` (default `false`).
2. Company: an owner (`ai.configure`) turns AI on at Lab > AI analysis > Settings and accepts the current terms (a new terms version needs new consent).
3. At least one provider with a key: a platform key in `.env` or the company's own key (entered in the Advanced section, stored encrypted, never shown again).

## Configure providers

```dotenv
AI_ENABLED=true
AI_DEFAULT_PROVIDERS=anthropic,openai,gemini     # first AI_DEFAULT_ENSEMBLE_SIZE names that have a key are used
AI_DEFAULT_ENSEMBLE_SIZE=2                       # 2 or 3 models: confidence uses their agreement; 1 is enough with one key (confidence then stops at Medium)
AI_DEFAULT_MONTHLY_BUDGET_USD=25
AI_DEFAULT_RATE_PER_HOUR=30
ANTHROPIC_API_KEY=<key>      # AI_ANTHROPIC_MODEL overrides the model name
OPENAI_API_KEY=<key>         # AI_OPENAI_MODEL
GEMINI_API_KEY=<key>         # AI_GEMINI_MODEL
DEEPSEEK_API_KEY=<key>       # AI_DEEPSEEK_MODEL=deepseek-flash (thinking is switched off: AI_DEEPSEEK_THINKING)
```

Self-hosted or medical-tuned model (any OpenAI-compatible endpoint, for example Ollama on your LAN):

```dotenv
AI_CUSTOM_BASE_URL=http://10.0.0.5:11434/v1     # without /chat/completions
AI_CUSTOM_KEY=<key or empty>
AI_CUSTOM_MODEL=<model name>
AI_CUSTOM_JSON_MODE=json_object                  # none | json_object | json_schema
AI_ALLOW_PRIVATE_HOSTS=true                      # needed for a LAN address; a company-typed URL must otherwise be public https
```

No queue worker is needed: an analysis runs in the web request, after the answer has gone to the browser (`AI_QUEUE=deferred`, the default). A busy server that runs `queue:work` can set `AI_QUEUE=database`. After editing `.env`: `php artisan config:clear`.

## What leaves the server

Only an allow-listed, de-identified payload: age band, sex, pregnancy flag, scrubbed clinical note, and results with units, ranges and flags, each with the patient's last two earlier released values, their flags and how many days before (never a date). No name, CNIC, phone, address, MRN, order number or dates. A scrubber removes emails, links, phone and ID-like numbers, dates and titled names, then re-checks the finished JSON; a hit refuses the request. The exact payload sent is stored encrypted with its SHA-256 so an auditor can prove what was sent. Not sent at all unless the company has consented.

## Day-to-day use

1. A user with `ai.request` (Owner, Pathologist and Radiologist by default) opens Lab > AI analysis > (order) and requests an analysis. When more than one test was ordered, choose one test or all together: the analysis of one test prints on that test's report. It takes a few seconds and keeps running when the page is closed. Automatic analysis (as soon as the results of a test are entered) is off; only the super admin can switch it on, inside the company at AI settings. Either way the same values are never sent twice: the stored answer is used. A corrected value is analysed once more.
   The model works as the specialist of the test's department: haematologist, chemical pathologist, endocrinologist, microbiologist, immunologist, molecular pathologist, or clinical pathologist for the rest and for mixed visits (`App\Services\Ai\Specialist`).
2. A user with `ai.review` (Owner, Pathologist, Radiologist by default) reads the summary, "also consider", "what could make this wrong", the doctor note and the confidence, then Accepts, Edits (English required, Urdu optional) or Rejects. Every decision is audited.
3. An accepted or edited analysis goes on the report (and its preview) by itself; "Print on report" takes it off or puts it back. It is the block to the end of the report, after the signatures. If the report is already issued, the block is put into it (or taken out) at once, in the same version, and this is written to the audit log. At Settings > Report extras > AI analysis the lab switches the block on or off and picks its language on paper: both, Urdu only or English only (one language uses the full width). The block is short and white: summary, two other possibilities, suggested tests, the confidence and the fixed warning; who accepted it stays in the system. If a value is corrected later, the old text no longer prints. English is left-to-right; Urdu is right-to-left with English terms, values and units kept readable inline.
4. Optional plain-language patient summary (English or Urdu) is shown to the patient only after staff approval.

## Who can see it

Four permissions: `ai.view`, `ai.request`, `ai.review`, `ai.configure`. Without them there is no menu entry, button, panel, settings card or page, and the addresses answer "forbidden", for an administrator or owner too. Give or take them per role (Roles & permissions) or per person (Users > a person > Permissions). A manager role does not include them.

## Short line under the analysis

Settings > Report extras > "Short Urdu line": off by default. `{city}` becomes the city of the branch. Say only what is true for your lab.

## Confidence

A computed score, not the model's own claim: agreement between models (45%), consistency with the lab's flags and simple deterministic rules (40%), the models' stated certainty shrunk toward neutral (15%). It is shown with its parts (High at 80% and above, Medium 50-79%, Low below 50%). A contradiction with the lab's flags caps a finding at Low; a critical lab flag always makes the finding critical.

## Urdu text, quality guard and the Urdu font

Models return English and Urdu together. A guard checks Arabic-script share, length, forbidden scripts and that parameter codes stay inline; if Urdu still fails, the Urdu part is hidden and the English text stands. Company language choice: English, Urdu or both (Lab > AI analysis > Settings).

Urdu typeface: Settings > Urdu font (company choice, plus an optional personal choice for your own screens while the company allows it; a separate choice and line spacing for paper). On screens all fonts are self-hosted. On paper Noto Nastaliq Urdu and Gulzar are joined by HarfBuzz and drawn as outlines; this needs the free command `hb-view` on the server (Ubuntu/Debian: `apt install libharfbuzz-bin`, macOS: `brew install harfbuzz`; `REPORTS_HB_VIEW` sets another path or `off`). Without it they print in Lateef. Compare: [pdf-ai-block-compare.png](../screenshots/urdu-fonts/pdf-ai-block-compare.png).

## Budget and limits

Per-company monthly budget (estimated from tokens, `config/ai.php` prices) and per-hour rate limit; repeats of the same input are free. Usage: Lab > AI analysis > Usage. Offline or no key: the panel says so and nothing else changes.

## Honest limits

- Decision support only. It has not been clinically validated by the maintainers; a doctor owns every conclusion.
- Provider calls are tested against faked HTTP responses. DeepSeek (`deepseek-flash`) was also tried live on 2026-12-24 with an invented patient; the other providers were not.
- Data sent to a cloud provider leaves your server (de-identified). Decide with your pathologist and your data-protection obligations before enabling it, or use a self-hosted endpoint.
