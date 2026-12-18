# Guide: SMS gateway

Default is `SMS_DRIVER=log`: nothing leaves the server, the log gets a count only (no number, no text). Switch to `http` to talk to any provider that has an HTTP API (Pakistani bulk-SMS gateways, a local modem bridge, a test stub). The same driver sends report links, the Test-send button and appointment messages.

## 1. Keys (only in `.env`)

```dotenv
SMS_DRIVER=http
SMS_HTTP_URL=https://sms.example.pk/api/send
SMS_HTTP_METHOD=POST                      # POST or GET
SMS_HTTP_BODY_FORMAT=json                 # json | form | none (GET: everything in the URL)
SMS_HTTP_BODY={"to":"{to}","message":"{message}","sender":"{sender}"}
SMS_HTTP_HEADERS={"Authorization":"Bearer <token>"}     # or: Name: value|Other: value
SMS_HTTP_NUMBER_FORMAT=digits             # digits (923001234567) | e164 (+92...) | national (0300...)
SMS_HTTP_SUCCESS_STATUS=200-299
SMS_HTTP_SUCCESS_JSON_PATH=status         # optional: JSON path that must match ...
SMS_HTTP_SUCCESS_JSON_VALUE=ok,success    # ... one of these values (empty = must be truthy)
SMS_HTTP_MESSAGE_ID_PATH=data.id          # stored as the provider id
SMS_HTTP_ERROR_PATH=error.message         # shown to staff when a send fails
SMS_HTTP_TIMEOUT=10
SMS_HTTP_TRIES=3                          # tries inside one send: connection errors, 408/425/429/5xx
SMS_SENDER=MYLAB                          # default sender id; companies can set their own
SMS_DEFAULT_COUNTRY_CODE=92
```

Placeholders in the URL, body and headers: `{to}` `{to_digits}` `{to_e164}` `{to_national}` `{message}` `{sender}`. Values are escaped for the format they sit in (JSON, form, URL). Secrets are never stored in the database or shown in the UI.

Then `php artisan config:clear && php artisan queue:restart`.

## 2. Company settings

Settings > SMS gateway (permission `settings.manage`): enable or disable SMS for the company, sender id (blank = `SMS_SENDER`), English and Urdu templates with a live character and segment estimate (160 per segment for plain text, 70 for Urdu or any non-GSM character, 153 or 67 per part when joined), opt-out list, recent messages, and **Send test message**.

## 3. Numbers

Pakistani mobiles are normalised before sending: `0300 1234567`, `+92 300 1234567`, `92300...` and `0092300...` all become `923001234567`. Landlines and malformed numbers are refused with a clear message and never reach the gateway. A number on the opt-out list is skipped and logged as "opted out". Staff add numbers to the opt-out list in the same screen.

## 4. Safety

- The URL goes through the SSRF guard (`UrlGuard`): https only, no credentials in the URL, no private, loopback or link-local addresses. 
- To use a gateway on your own network or this machine (a modem bridge, a stub for testing) set `SMS_ALLOW_PRIVATE_HOSTS=true`. That also allows plain `http`. Never set it for a public gateway.
- Failures: a retryable failure (timeout, 5xx, 429) is retried inside the send, then by the queue with backoff; a permanent one (4xx, bad number, rejected by the JSON check) fails at once. The delivery row (`report_deliveries`) and `notification_logs` show queued, sent, failed and the error text.

## 5. Pointing at a local provider (test on your laptop)

```bash
# 1. a stub gateway that accepts everything
php -r 'echo "listening\n";' ; php -S 127.0.0.1:9099 -t /tmp/smsstub   # /tmp/smsstub/index.php: <?php header("Content-Type: application/json"); error_log(file_get_contents("php://input")); echo json_encode(["status"=>"ok","data"=>["id"=>uniqid()]]);

# 2. .env
SMS_DRIVER=http
SMS_HTTP_URL=http://127.0.0.1:9099/
SMS_ALLOW_PRIVATE_HOSTS=true
SMS_HTTP_SUCCESS_JSON_PATH=status
SMS_HTTP_SUCCESS_JSON_VALUE=ok
SMS_HTTP_MESSAGE_ID_PATH=data.id
```

Open Settings > SMS gateway and press **Send test message**. The stub terminal shows the body. For an Android SMS-gateway app that exposes an HTTP endpoint on the phone, use the phone's LAN address the same way.

## 6. Tests

`tests/Feature/Sms/*` use `Http::fake`; no network is touched. Run: `php artisan test tests/Feature/Sms`.
