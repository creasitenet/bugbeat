# Architecture

Bugbeat is a single-tenant error tracker with basic HTTP uptime monitoring. It
accepts Sentry SDK envelopes, groups events into issues, runs HTTP checks, and
sends alerts asynchronously.

The stack is PostgreSQL 16 + FrankenPHP. There is no Redis, ClickHouse, Kafka,
or object store. The target deployment is one small VPS.

The HTTP contract for ingest is in [`INGEST.md`](INGEST.md); the threat model is
in [`../SECURITY.md`](../SECURITY.md).

## Services

| Service | Role |
|---|---|
| `bugbeat` | FrankenPHP, Symfony HTTP kernel, UI, ingest, migrations on boot |
| `worker` | `messenger:consume` for notifications, scheduler, maintenance |
| `probe` | `app:probe:loop` for HTTP uptime checks |
| `postgres` | PostgreSQL 16, named volume `bugbeat-pgdata` |

The web, worker and probe containers use the same image and differ by
`BUGBEAT_ROLE` and command.

## Ingest flow

`POST /api/{slug}/envelope/` is authenticated by the project DSN key.

1. IP rate limit, then project-key rate limit.
2. Resolve project by slug and check `sentry_key`.
3. Enforce body limits, support gzip, bound decompressed size.
4. Parse the Sentry envelope. Only `event` items are persisted today.
5. `SentryPayloadMapper` extracts level, message, exception, fingerprint,
   culprit, request context and timestamp.
6. Fingerprint: SDK fingerprint first, otherwise exception type plus stack
   frames (line numbers excluded), or a normalized message when there is no
   stacktrace. Issues are unique per `(project_id, fingerprint)`.
7. `IngestService` runs one transaction: find/create issue, apply release-aware
   status rules, persist event, update issue counters and last environment/release.
8. Only the newest event per issue and stack hash keeps its full JSON payload.
9. New, regressed and threshold events are queued in Messenger after commit.

The worker sends Telegram and webhooks; ingest never calls an external alert
channel on the request path.

## Issue lifecycle

- `unresolved` — open.
- `resolved` — closed. Events from the resolution release or older are ignored.
- `resolved_next` — waiting for a newer release. Events during the rollout are
  ignored, then the issue becomes resolved.
- `muted` — visible, but alerts are suppressed until `muted_until`.
- `merged` — hidden from the default list; occurrences belong to the target
  issue. Event rows keep `merged_from_id` so unmerge can move them back.

Issue detail reads the latest stored payload for the chain of exceptions,
source context, local variables, breadcrumbs, request data and user context.

## Uptime

1. `app:probe:loop` wakes every `BUGBEAT_UPTIME_TICK_SECONDS`.
2. `ProbeScheduler` selects due monitors in batches.
3. `HttpProbe` tries HEAD, retries, falls back to GET on 405/501.
4. Redirects are followed manually. Every hop is checked by
   `MetadataEndpointGuard`; cloud metadata endpoints are always blocked.
5. A 2xx/3xx is UP. A monitor becomes DOWN after two consecutive failures.
6. `MetricBucketWriter` upserts one hourly and one daily bucket per check. No
   raw probe is stored.
7. Incidents open on UP→DOWN and close on DOWN→UP.

Operate **one** probe container: the due query is not locked.

## Retention

| Data | Schedule | Default |
|---|---|---:|
| `events` / `issues` | daily | `BUGBEAT_RETENTION_DAYS=15` |
| hourly uptime buckets | hourly | `BUGBEAT_UPTIME_HOUR_RETENTION_DAYS=10` |
| daily uptime buckets + incidents | hourly | `BUGBEAT_UPTIME_RETENTION_DAYS=90` |

Retention is owned by the worker. If the worker stops, prunes and queued alerts
stall; ingest and the UI keep working.

## Data model

| Table | Purpose |
|---|---|
| `projects` | UUID, slug, public key, alert settings |
| `issues` | grouped events, status, level, counters, mute/release/merge fields |
| `events` | occurrences, mapped columns, optional full payload, stack hash |
| `monitors` | URL, interval, status, next check, alert settings |
| `incidents` | uptime transitions and durations |
| `metric_buckets` | hourly/daily uptime aggregates |
| `messenger_messages` | async queue |

Timestamps are UTC. Error timestamps are `TIMESTAMP WITHOUT TIME ZONE`; monitor
timestamps are Unix seconds.

## Security

- Single tenant: every authenticated user sees every project.
- The DSN public key is a bearer secret; rotate it from the project page.
- Payload scrubbing redacts password/token/cookie/authorization values before
  storing the raw JSON.
- CSRF is required on mutations; `/api` errors are JSON; security headers are
  set centrally.
- The app port is loopback-only by default; put TLS and `TRUSTED_PROXIES` in
  front.

## Code map

```text
src/
  Controller/        HTTP UI + ingest
  Entity/            Doctrine entities
  Repository/        Query paths
  Service/
    Ingest/          envelope parsing, mapping, scrubber, ingest transaction
    Issue/           issue list/detail, stacktrace, payload details
    Monitor/         CRUD, metrics, presenters
    Telegram/        transport and alert formatting
    Webhook/         outbound webhooks
    Retention/       prunes
  Probe/             HTTP probe, SSRF guard, scheduler, buckets
  Message/Handler/   async notifications and maintenance
templates/            Twig UI + HTMX fragments
migrations/           PostgreSQL schema
tests/                PHPUnit unit + functional tests
```
