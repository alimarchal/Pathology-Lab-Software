# WhatsApp setup (official WhatsApp Business Cloud API)

This guide is for a lab in Pakistan. It takes about 45 minutes the first time, plus waiting for Meta to approve your message templates (usually a few minutes to one day).

You do **not** need a programmer. You need:

- a Facebook account of the lab owner,
- the lab's legal details (name, address, NTN or a bill/registration paper) because Meta verifies the business,
- a mobile number that is **not already registered on WhatsApp or WhatsApp Business** (use a new SIM, or delete WhatsApp from the old number first). This will be the lab's WhatsApp sender number. Patients will see the lab name on it.
- access to the server file `.env` of this software (your IT person or hosting provider can open it).

Without any of this the software still works: every "Send on WhatsApp" button opens a normal WhatsApp chat (wa.me link) with the message already typed, and staff press Send. Automatic sending needs the steps below.

---

## What you will end up with

Five secret values in `.env`, and one web address (the "webhook") pasted into Meta:

| .env key | What it is | Where you find it in Meta |
|---|---|---|
| `WHATSAPP_PHONE_NUMBER_ID` | numeric ID of the sender number (not the phone number itself) | WhatsApp > API Setup |
| `WHATSAPP_BUSINESS_ACCOUNT_ID` | numeric ID of your WhatsApp Business Account | WhatsApp > API Setup |
| `WHATSAPP_ACCESS_TOKEN` | permanent token (does not expire) | Business Settings > System users |
| `WHATSAPP_APP_SECRET` | proves that webhook calls really come from Meta | App settings > Basic > App secret |
| `WHATSAPP_VERIFY_TOKEN` | any password you invent, used once when you register the webhook | you choose it |

---

## Step 1. Create the Meta app

1. Open <https://business.facebook.com> and sign in. Create a **Business portfolio** for the lab if you do not have one (Business Settings > Business info). Fill in the legal name and address exactly as on your papers.
2. Start **Business verification** (Business Settings > Security Center). Upload the document Meta asks for. You can set everything up before verification finishes, but you cannot message the public (only up to 5 test numbers) until it is approved.
3. Open <https://developers.facebook.com/apps> and press **Create app**. Choose the use case **Other**, then app type **Business**. Name it for example "MyLab WhatsApp". Link it to your Business portfolio.
4. In the app dashboard find the product **WhatsApp** and press **Set up**.

## Step 2. Add the sender number

1. In the app go to **WhatsApp > API Setup**. Under "Send and receive messages" press **Add phone number**.
2. Enter the lab name (this is the name patients see; it must match your business), category (Health), and the new mobile number. Meta sends an SMS or calls with a 6 digit code: enter it.
3. After that, API Setup shows the **Phone number ID** and the **WhatsApp Business Account ID**. Copy both into `.env`:

   ```
   WHATSAPP_PHONE_NUMBER_ID=123456789012345
   WHATSAPP_BUSINESS_ACCOUNT_ID=987654321098765
   ```

   Do not copy the "Test number" Meta gives you at the start; use your own number.
4. Add a payment method (WhatsApp > Settings, or Business Settings > Payments). Meta charges per conversation. Utility messages such as reports and receipts are cheap; set a spending limit if you like.

## Step 3. Create a permanent access token

The 24 hour token on the API Setup page expires: do not use it.

1. Business Settings > Users > **System users** > **Add**. Name it "lab-software", role **Admin**.
2. Select the system user > **Add assets** > Apps > choose your app > turn on **Full control**. Also Add assets > WhatsApp accounts > choose your account > **Full control**.
3. Press **Generate new token**. Pick your app, set expiry to **Never**, and tick the permissions **whatsapp_business_messaging** and **whatsapp_business_management**. Press Generate and copy the token **immediately** (Meta shows it once).
4. Put it in `.env`:

   ```
   WHATSAPP_ACCESS_TOKEN=EAAB...very-long-text...
   ```

Treat this token like a bank password. Never email it or paste it in chat. If it leaks, generate a new one and replace it.

## Step 4. App secret and verify token

1. In the app go to **App settings > Basic**. Next to **App secret** press **Show**, type your Facebook password and copy it:

   ```
   WHATSAPP_APP_SECRET=0123abcd...
   ```

2. Invent a long random password for the verify token (for example 30 random letters and digits) and put it in `.env`:

   ```
   WHATSAPP_VERIFY_TOKEN=pick-a-long-random-text-here
   ```

## Step 5. Switch it on and check the file

Also set these lines in `.env`:

```
WHATSAPP_ENABLED=true
WHATSAPP_PROVIDER=cloud
WHATSAPP_API_VERSION=v22.0
WHATSAPP_DEFAULT_COUNTRY_CODE=92
APP_URL=https://your-lab-software-address
```

`APP_URL` must be the public **https** address of this software, because Meta calls it back (next step). Then ask your IT person to restart the application (or run `php artisan config:clear` and restart the queue worker `php artisan queue:restart`).

## Step 6. Register the webhook

The webhook is how WhatsApp tells the software that a message was delivered, read, or failed, and when a patient replies STOP.

1. Open **Settings > Integrations** in the software. Copy the **Callback URL** (it ends with `/webhooks/whatsapp`).
2. In Meta open your app > **WhatsApp > Configuration**. Under **Webhook** press **Edit**. Paste the Callback URL and your `WHATSAPP_VERIFY_TOKEN`, then press **Verify and save**. If it fails, check that `WHATSAPP_VERIFY_TOKEN` in `.env` is exactly the text you typed and that the application was restarted.
3. Under **Webhook fields** press **Manage** and **subscribe** to **messages**.

## Step 7. Create the message templates

WhatsApp only lets a business start a conversation with a template that Meta has approved. Open **Settings > Integrations > Message templates**: for each message it shows the exact text to create. Meta > WhatsApp > **Message templates** > **Create template**:

- Category: **Utility**
- Name: use the suggested name (lower-case letters, numbers and underscore only) or your own and type it in the software afterwards
- Language: **English** (and, if you want Urdu messages, a second template with the same name in **Urdu**)
- Body: paste the text. Keep the `{{1}}`, `{{2}}` markers: the software fills them in
- For the two PDF messages choose **Header: Document** (sample: any small PDF)

The software uses these messages:

| Message | Name | Variables, in order |
|---|---|---|
| Report ready (secure link) | `report_ready` | lab, report number, link |
| Report as PDF | `report_document` (header: document) | lab, patient first name, report number, link |
| Amended report as PDF | `report_amended` (header: document) | lab, patient first name, report number, link |
| Appointment confirmation | `appointment_confirmation` | lab, date and time, branch |
| Appointment reminder | `appointment_reminder` | lab, date and time, branch |
| Payment receipt | `payment_receipt` | lab, receipt number, amount |
| Due balance | `due_balance` | lab, invoice number, amount |
| Patient portal login | `portal_login` | lab, link, user name, temporary password |

If Meta rejects a template, open it in Meta, read the reason, simplify the wording (no promotions, no all-capital text, no emojis) and submit again. If you use other names than the suggested ones, or a language code such as `en_US`, type them in **Settings > Integrations > Message templates** and press Save.

Each lab (company) keeps its own template names, language, daily limit and automatic-sending rules; the keys in `.env` are shared by the whole installation.

## Step 8. Check everything

On the server run:

```
php artisan whatsapp:check
```

It tells you, line by line, what is OK and what is missing, for example:

- which `.env` keys are empty (it prints the exact names),
- whether Meta accepts the token and the phone number ID,
- whether the business account is found and your app is subscribed to the webhook,
- the approval status of every template (Approved / Waiting for Meta / Rejected / not found).

The same result is on **Settings > Integrations > Connection** (button **Check connection**). Secrets are never printed or shown: only "Set" or "Missing".

Finally use **Send a test message** on that page with your own mobile number. A template that is still "Waiting for Meta" will fail until approved.

## Step 9. Turn on automatic sending (optional)

**Settings > Integrations > Automatic sending**:

- **When to send**: *Do not send automatically*, *When the report is released*, or *When released and fully paid*. A report is never sent before it is approved and released. A report released by an override while unpaid is not sent in the "fully paid" mode.
- **What to send**: the PDF report (the same A4 report staff print, with a short message and the secure link as backup) or only the secure link.
- **Copy to the referring doctor**: separate switch, off by default; uses the doctor's mobile number from the referrer list.
- You can override the company setting for a branch or for a department (department wins over branch, branch over company).

Who receives it: the mobile number on the patient. For a child whose family has a guardian registered, the guardian's number. If several family members share one number, each person's report goes only as that person's own message (with their first name); never someone else's. A patient marked **do not WhatsApp**, or a number that replied **STOP**, is skipped. If a report is corrected (amended), the new version is sent again with the word AMENDED. The same report version is never sent twice to the same number. Reception can always press **Send** on a report and choose WhatsApp.

## Daily limits, retries and offline behaviour

- Every message is queued and sent by the background worker (`php artisan queue:work` must be running). Short Meta outages and rate limits are retried automatically with growing waits (30 seconds up to 1 hour, 5 tries). If the internet is down, messages wait in the queue and a yellow banner appears on **Settings > Integrations** and on the report; they go out when the connection returns. After all tries a message shows **Failed** with the reason and a **Retry** button.
- The software sends at most `WHATSAPP_RATE_PER_MINUTE` (default 300) messages per minute and each company at most `WHATSAPP_DAILY_CAP` (default 1000) per day. A company can set its own limit under Options. Messages over the limit are **not sent** and say so in the message log.
- WhatsApp allows free-form replies (text, document, image) only within 24 hours after the patient last wrote to you; otherwise a template is needed.
- Phone numbers are accepted as `0300-1234567`, `+92 300 1234567`, `0092 300 1234567` or `300 1234567` and are converted to the international form.

## When something does not work

| Symptom | Likely cause and fix |
|---|---|
| `whatsapp:check` says token invalid or expired | You used the 24 hour test token. Make a System user token with expiry **Never** (Step 3). |
| Webhook "Verify and save" fails | `WHATSAPP_VERIFY_TOKEN` differs from what you typed in Meta, `APP_URL` is not the public https address, or the application was not restarted after editing `.env`. |
| Messages stay "Queued" | The queue worker is not running, or the internet is down (see the banner). |
| Message "Failed: template does not exist in this language" | The template name or language code in Settings > Integrations does not match Meta. Copy them exactly. |
| Message "Failed: number not on WhatsApp" | The patient's number has no WhatsApp. Use SMS or print. |
| Message "Failed: not allowed (test number list)" | Your business is not verified yet or the app is still in development mode: finish Business verification and switch the app to **Live**. |
| Delivery shows "Sent" but never "Delivered" | The webhook is not registered or not subscribed to **messages** (Step 6). |
| A patient says STOP | The number is blocked automatically for this lab; sending START from the patient re-enables it. |

## Security notes

- Keys live only in `.env`. They are not stored in the database, never shown on screen, never written to logs, and error messages from Meta are scrubbed of them.
- Every webhook call is checked with the app secret (signature `X-Hub-Signature-256`). Calls with a wrong or missing signature are refused and change nothing; repeated deliveries of the same event are ignored.
- Phone numbers and message texts are stored encrypted. Logs and the audit trail contain only masked numbers and message types, never test results.
- Every send (queued, sent, failed, blocked, retried) is recorded in the audit trail and visible in **Settings > Integrations > Message log** and on the report's delivery list.
