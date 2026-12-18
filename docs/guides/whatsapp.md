# Guide: WhatsApp

Two modes. Pick one in `.env`; nothing else in the application changes.

| Mode | `.env` | What staff see |
|---|---|---|
| Click-to-chat (default, no account needed) | `WHATSAPP_PROVIDER=link` (or leave the keys empty) | "Send on WhatsApp" opens WhatsApp Web / the phone app with the message typed; staff press Send. |
| Automatic (WhatsApp Business Cloud API from Meta) | `WHATSAPP_ENABLED=true`, `WHATSAPP_PROVIDER=cloud` plus the five keys below | The server sends reports, appointment confirmations and reminders by itself and tracks delivered / read / failed. |

Without keys, nothing breaks: the click-to-chat button stays.

## 1. Put the keys in `.env`

All values are placeholders. Real ones come from Meta (steps in [../whatsapp-setup.md](../whatsapp-setup.md), about 45 minutes plus template approval).

```dotenv
APP_URL=https://lab.example.com            # public https address: Meta calls it back
WHATSAPP_ENABLED=true
WHATSAPP_PROVIDER=cloud
WHATSAPP_PHONE_NUMBER_ID=<numeric id of the sender number>
WHATSAPP_BUSINESS_ACCOUNT_ID=<numeric id of the WhatsApp Business Account>
WHATSAPP_ACCESS_TOKEN=<permanent system-user token>
WHATSAPP_APP_SECRET=<Meta app secret>
WHATSAPP_VERIFY_TOKEN=<any long random string you invent>
WHATSAPP_API_VERSION=v22.0
WHATSAPP_DEFAULT_COUNTRY_CODE=92
```

Optional tuning (defaults shown in `.env.example`): `WHATSAPP_DAILY_CAP=1000`, `WHATSAPP_RATE_PER_MINUTE=300`, `WHATSAPP_TEMPLATE=report_ready`, `WHATSAPP_TEMPLATE_LANGUAGE=en`.

Secrets live only in `.env`: they are never stored in the database and never shown in the UI.

## 2. Apply and check

```bash
php artisan config:clear
php artisan queue:restart          # the queue worker sends the messages
php artisan whatsapp:check --offline   # reads .env only
php artisan whatsapp:check             # also asks Meta: token, number, business account, webhook, template approval
```

`whatsapp:check` prints exactly what is missing. Run it again after every change.

## 3. Register the webhook in Meta

1. In the application open Settings > Integrations > WhatsApp and copy the Callback URL (ends with `/webhooks/whatsapp`).
2. In Meta: your app > WhatsApp > Configuration > Webhook > Edit. Paste the URL and your `WHATSAPP_VERIFY_TOKEN`, then Verify and save.
3. Subscribe to the `messages` field.

The webhook verifies Meta's `X-Hub-Signature-256` with `WHATSAPP_APP_SECRET`; with no secret set it refuses every POST ([security review 2](../security/review-2.md)).

## 4. Templates and automatic sending

Create and get approved the message templates listed in Step 7 of [../whatsapp-setup.md](../whatsapp-setup.md) (the default report template is named by `WHATSAPP_TEMPLATE`). Per-company template names and English / Urdu language codes are editable in Settings > Integrations > WhatsApp.

Settings > Integrations > Automatic sending lets a company choose: do not send, send when the report is released, or send when released and fully paid. A report is never sent before approval and release.

## 5. Rules worth knowing

- The queue worker must be running (`php artisan queue:work`), otherwise nothing is sent.
- A company cannot save the platform's sender number (or another company's) as its own.
- Patients marked "do not WhatsApp", or who replied STOP, are skipped. Over-limit messages are not sent and are logged as such.
- If the internet is down, messages wait in the queue and go out when it returns.

Screens: [docs/screenshots/README.md](../screenshots/README.md#integrations).
