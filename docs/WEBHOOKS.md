# Webhooks

Bugbeat can POST a small JSON event to an external HTTP endpoint when an issue
or a monitor changes state. Webhooks are configured per project and per monitor;
they are independent from Telegram, so both channels can be enabled together.

This is an **outbound integration hook**, not a generic inbound webhook platform
for end users. The intended use is a private connector between Bugbeat and
another backend you operate.

## Why use a webhook?

A webhook lets another system consume Bugbeat events without polling or reading
the Bugbeat database:

- forward new issues and regressions to an observability backend;
- keep a longer history than Bugbeat's retention window;
- correlate errors with uptime incidents in another tool;
- route notifications through an existing alerting pipeline;
- attach Bugbeat issues to an external incident or support workflow.

The payload is intentionally small and stable. Consumers should ignore unknown
fields so additive changes remain backward compatible.

## Configuration

In **Project → Edit → Alerts** or **Monitor → Edit → Alerts**:

- enable **Webhook alerts**;
- set the webhook URL (`http://` or `https://`);
- optionally set a signing secret.

If no secret is set, Bugbeat sends no signature header.

## Delivery semantics

- One `POST` attempt per event.
- Timeout: 3 seconds.
- No automatic retry today. A non-2xx response or network error is logged and
  the event is not replayed.
- Consumers should respond quickly with a `2xx` status and process the event
  asynchronously if needed.

## Headers

| Header | Value |
|---|---|
| `Content-Type` | `application/json` |
| `X-Bugbeat-Event` | `issue.new`, `issue.regression`, `issue.threshold`, `monitor.down`, `monitor.recovered` |
| `X-Bugbeat-Signature` | `sha256=<hmac>` when a signing secret is configured |

The signature is an HMAC-SHA256 of the **raw request body** using the configured
secret.

### Verifying the signature (PHP)

```php
$raw = file_get_contents('php://input');
$expected = 'sha256='.hash_hmac('sha256', $raw, $secret);
$received = $_SERVER['HTTP_X_BUGBEAT_SIGNATURE'] ?? '';

if (!hash_equals($expected, $received)) {
    http_response_code(401);
    exit;
}
```

## Event types

| Event | Emitted when |
|---|---|
| `issue.new` | A new issue is created. |
| `issue.regression` | A resolved issue is reopened by a newer release. |
| `issue.threshold` | An issue reaches the configured volume threshold. |
| `monitor.down` | A monitor transitions to DOWN. |
| `monitor.recovered` | A monitor recovers. |

## Issue payload

```json
{
  "event": "issue.new",
  "sent_at": "2026-12-11T12:34:56+00:00",
  "project": {
    "id": "019b...",
    "name": "Shop",
    "slug": "shop"
  },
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

`issue.regression` and `issue.threshold` use the same shape with a different
`event` value.

## Monitor payload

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
`downtime_seconds` contains the measured outage duration when available.

## What a consumer needs

An external consumer such as an observability backend needs:

1. A public or internal HTTP endpoint that accepts `POST` JSON.
2. The shared signing secret, if signature verification is enabled.
3. A mapping from Bugbeat IDs to its own project/issue/monitor records.
4. Idempotency or deduplication keyed by `event` plus the relevant IDs
   (`issue.id` + `occurrence.id`, or `monitor.id`).
5. Storage for the raw payload plus the normalized fields it wants to query.
6. Alert routing and suppression rules on its side.
7. A strategy for unknown event types: ignore them and return `2xx`.

Bugbeat remains the capture and triage tool. The consumer owns long-term
history, cross-source correlation, dashboards and notification routing.
