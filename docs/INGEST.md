# Sentry ingest

HTTP contract for Sentry SDKs. Security context: [`SECURITY.md`](../SECURITY.md).

## Endpoint

```text
POST /api/{slug}/envelope/
Content-Type: application/x-sentry-envelope
```

`{slug}` is the project slug. SDKs append `/api/<slug>/envelope/` themselves, so
the DSN shown in the UI is `https://<public_key>@<host>/<slug>`.

The legacy `/api/{slug}/store/` endpoint is not served. Use a recent SDK.

## Authentication

```http
X-Sentry-Auth: Sentry sentry_version=7, sentry_key=<public_key>
```

The `Sentry ` prefix is optional. `?sentry_key=<public_key>` also works, but
headers are preferred.

| Situation | HTTP |
|---|---:|
| Missing key | 401 |
| Unknown slug or key mismatch | 404 |
| Project disabled | 403 |
| Invalid body | 400 |
| Body too large | 413 |
| Rate limited | 429 |
| Accepted | 202 |

## Envelope format

- First line: envelope header (JSON).
- Then zero or more pairs: item header (`type`, `length`) plus payload.
- Only `event` items are persisted. `transaction`, `attachment`,
  `client_report`, etc. are counted as dropped.
- `Content-Encoding: gzip` is supported.

Response:

```json
{"id":"42","ids":["42"],"events":1,"dropped":0}
```

An envelope without an event item returns `202` with `events: 0`.

## Limits

| Variable | Default |
|---|---:|
| `BUGBEAT_INGEST_MAX_BODY_BYTES` | 10485760 (10 MiB) |
| `BUGBEAT_INGEST_MAX_ITEMS` | 50 |
| `BUGBEAT_INGEST_MAX_ITEM_BYTES` | 1048576 (1 MiB) |
| `BUGBEAT_SCRUB_SENSITIVE` | `1` (enabled) |
| `INGEST_MAX_BODY_MB` | 12 (bundled Caddyfile only) |

## Sensitive data

Before the raw JSON is stored, `PayloadScrubber` replaces credential-like values
(`password`, `token`, `secret`, `authorization`, `cookie`, `api_key`,
`credit_card`, `ssn`, …) with `[Filtered]`. It handles header objects and
`[name, value]` header pairs.

The columns used by the UI (message, stacktrace, URL, tags) keep their original
values. Set `BUGBEAT_SCRUB_SENSITIVE=0` only if you need untouched payloads.

Keep the proxy body limit at or above `BUGBEAT_INGEST_MAX_BODY_BYTES`.

## Local checks

```bash
composer test
./scripts/smoke-sentry.sh
./scripts/demo-traffic.sh --dsn '<dsn>' --events 30
```

`demo-traffic.sh` sends grouped demo events through the same envelope endpoint
as an SDK. `--help` lists the scenarios.
