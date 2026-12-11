# Webhooks

Bugbeat can POST a small JSON event when an issue or monitor changes state.
Webhooks are configured per project and per monitor, independently from Telegram.

This is an outbound integration hook, not a generic inbound webhook platform.

## Configuration

In **Project → Edit → Alerts** or **Monitor → Edit → Alerts**:

- enable **Webhook alerts**;
- set an `http://` or `https://` URL;
- optionally set a signing secret.

## Delivery

- One `POST` attempt per event.
- 3 second timeout.
- No retry today; failures are logged.
- Return `2xx` quickly and process asynchronously.

## Headers

| Header | Value |
|---|---|
| `Content-Type` | `application/json` |
| `X-Bugbeat-Event` | event type |
| `X-Bugbeat-Signature` | `sha256=<hmac>` when a secret is set |

The signature is HMAC-SHA256 over the raw body.

```php
$raw = file_get_contents('php://input');
$expected = 'sha256='.hash_hmac('sha256', $raw, $secret);
$received = $_SERVER['HTTP_X_BUGBEAT_SIGNATURE'] ?? '';

if (!hash_equals($expected, $received)) {
    http_response_code(401);
    exit;
}
```

## Events

- `issue.new`
- `issue.regression`
- `issue.threshold`
- `monitor.down`
- `monitor.recovered`

## Payloads

Issue event:

```json
{
  "event": "issue.new",
  "sent_at": "2026-12-11T12:34:56+00:00",
  "project": {"id": "019b...", "name": "Shop", "slug": "shop"},
  "issue": {
    "id": "019b...",
    "title": "RuntimeException: Payment provider returned HTTP 502",
    "level": "error",
    "count": 3,
    "culprit": "Checkout.php::pay",
    "status": "unresolved",
    "url": "https://bugbeat.example/issues/019b..."
  },
  "occurrence": {
    "id": "42",
    "environment": "production",
    "release": "1.4.2",
    "received_at": "2026-12-11T12:34:55+00:00"
  }
}
```

`issue.regression` and `issue.threshold` use the same shape.

Monitor event:

```json
{
  "event": "monitor.down",
  "sent_at": "2026-12-11T12:34:56+00:00",
  "monitor": {
    "id": "019b...",
    "name": "api-prod",
    "url": "https://api.example.com/health",
    "status": "down",
    "error": "HTTP 502",
    "downtime_seconds": null,
    "dashboard_url": "https://bugbeat.example/dashboard/monitors/019b..."
  }
}
```

For `monitor.recovered`, `status` is `up`, `error` is `null`, and
`downtime_seconds` is set when known.

## Consumer checklist

1. Accept `POST` JSON on a private or public endpoint.
2. Verify the signature when a secret is configured.
3. Map Bugbeat project/issue/monitor IDs to your own records.
4. Deduplicate by `event` plus the relevant IDs.
5. Store the raw payload and any normalized fields you need.
6. Ignore unknown event types and return `2xx`.
