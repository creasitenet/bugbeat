# Architecture

Bugbeat is a **single-tenant, self-hosted error tracker and HTTP uptime
monitor**. It accepts Sentry SDK envelopes, groups exceptions into issues,
checks HTTP endpoints, and sends Telegram alerts on new issues and uptime
transitions.

The whole product runs on **PostgreSQL 16 + FrankenPHP**. There is no Redis,
ClickHouse, Kafka, object store, or managed dependency. The target deployment is
one small VPS and one team; the code is intentionally small enough to read
end-to-end.

This document describes how the pieces fit together and why. The HTTP contract
for Sentry ingest lives in [`INGEST.md`](INGEST.md); the threat model lives in
[`../SECURITY.md`](../SECURITY.md).

## 1. Services

The stack has four Compose services. The web, worker, and probe containers use
the same image and differ only by `BUGBEAT_ROLE` and command.

| Service | Role | What it runs |
|---|---|---|
| `bugbeat` | Web + ingest + UI | FrankenPHP, Symfony HTTP kernel, Doctrine migrations on boot |
| `worker` | Background work | `messenger:consume` on `scheduler_default`, `notifications`, `maintenance` |
| `probe` | Uptime checks | `app:probe:loop` (long-lived PHP process) |
| `postgres` | Storage | PostgreSQL 16, named volume `bugbeat-pgdata` |

```text
Sentry SDK ──POST /api/{slug}/envelope/──► bugbeat (web)
                                              │
                                              ├─► PostgreSQL (projects, issues, events)
                                              │
                                              └─► Messenger notifications queue
                                                        │
Browser ──Twig UI / HTMX──────────────────────► bugbeat (web)
                                                        │
                                                        └─► PostgreSQL

HTTP targets ◄──app:probe:loop── probe ──► PostgreSQL (metric buckets, incidents)
                                              │
                                              └─► Messenger notifications queue

worker ── messenger:consume + Symfony Scheduler
            ├─► Telegram
            ├─► error retention prune (daily)
            └─► uptime retention prune (hourly)
```

## 2. Ingest: Sentry envelope → issue

`POST /api/{slug}/envelope/` is public but authenticated by the project DSN key.

1. **Rate limits.** The client IP is limited first (`api_ingest_ip`, 300/min) so
   an unknown or unauthenticated caller cannot turn ingest into a database
   amplifier. The project key then gets `api_write` (60/min).
2. **Project resolution.** The slug is looked up in `projects`; the
   `sentry_key` from `X-Sentry-Auth` (or `?sentry_key=`) must match the project
   `public_key`. Unknown slug or key mismatch returns `404`; a disabled project
   returns `403`.
3. **Body limits.** The controller reads at most
   `BUGBEAT_INGEST_MAX_BODY_BYTES` (10 MiB by default), supports gzip, and bounds
   the decompressed size so a compression bomb cannot exhaust memory.
4. **Envelope parsing.** `SentryEnvelopeParser` reads the envelope header and
   item pairs. Today it persists **`event` items only**; `transaction`,
   `attachment`, `session`, `client_report`, etc. are counted as dropped. Limits:
   `BUGBEAT_INGEST_MAX_ITEMS` (50) and `BUGBEAT_INGEST_MAX_ITEM_BYTES` (1 MiB).
5. **Mapping.** `SentryPayloadMapper` extracts:
   - level (Sentry defaults to `error`),
   - message / exception type / exception value,
   - fingerprint,
   - culprit (first in-app frame, or first frame),
   - request/client context (URL, method, OS, browser, server, IP, user agent),
   - event timestamp.
6. **Fingerprint.** The SDK fingerprint wins when present. Otherwise Bugbeat
   hashes the exception type plus frames up to the first `in_app` frame. If
   there is no exception, it hashes the message. The fingerprint is scoped by
   project: `issues` is unique on `(project_id, fingerprint)`.
7. **Persistence.** `IngestService` wraps the batch in one Doctrine transaction:
   - find or create the issue,
   - reopen a resolved issue,
   - persist the event,
   - increment the issue count and update `last_seen_at`,
   - update the issue's last environment/release and max level.
8. **Payload trimming.** Only the newest occurrence per issue and stack hash
   keeps its full JSON payload. Older rows keep their metadata and stack hash,
   so storage stays bounded while stack divergence remains visible.
9. **Notifications.** After commit, new or reopened issues are queued as
   Messenger messages. The worker sends Telegram asynchronously; ingest never
   calls Telegram on the request path.

Response: `202` with the event ids and a `dropped` count. A malformed item is
counted, not fatal to the rest of the envelope.

## 3. UI

The dashboard is server-rendered Twig with HTMX for partial updates. There is no
JavaScript build step and no chart library: monitor charts are inline SVG.

- Authentication is a Symfony form login with a local user table. There is **no
  web signup**: the first admin is created with `app:owner:create`.
- Every authenticated user can see all projects, issues, and monitors. Only
  `ROLE_ADMIN` can open Settings. This is a deliberate single-tenant model.
- All timestamps are displayed in UTC, matching what is stored and queried.
- Issue list filters: status, project, free text, exact level, environment,
  release, and a time range.
- Issue detail shows the latest full payload's stacktrace, tags, request
  context, recent occurrences, and divergence between the first and latest
  stack hash.
- Overview uses cheap counts and recent rows; it never scans full payloads.

## 4. Uptime: probe loop → buckets → incidents

The probe is a separate long-lived process so a busy web request cannot delay
checks.

1. `app:probe:loop` wakes every `BUGBEAT_UPTIME_TICK_SECONDS` (10 s).
2. `ProbeScheduler` selects enabled monitors whose `next_check_at` is due, up to
   `BUGBEAT_UPTIME_PROBE_BATCH` (20) per tick.
3. `HttpProbe` runs **HEAD first**, retries within the cycle
   (`BUGBEAT_UPTIME_RETRY_COUNT`, default 2), and falls back to GET when the
   server rejects HEAD with 405/501.
4. Redirects are followed manually (max 10 hops, `http(s)` only). Every hop is
   checked by `MetadataEndpointGuard` before the request is sent. Cloud metadata
   endpoints are always blocked; RFC1918/loopback targets are intentionally
   allowed because self-hosters often monitor their own LAN.
5. A final 2xx/3xx is **UP**. A transport error or non-2xx is **DOWN** for that
   cycle, but a monitor only flips to `DOWN` after **2 consecutive failed
   cycles**. A single blip does not open an incident.
6. `MetricBucketWriter` upserts one hourly and one daily bucket per probe:
   `probe_count`, `up_count`, `down_count`, latency sum/count/max. **No raw
   check is stored.**
7. `ProbeScheduler` opens an incident on an UP→DOWN transition, closes it on
   DOWN→UP, and updates `last_error` while down.
8. Down monitors are re-checked at `interval × 2` (minimum 120 s) to avoid
   hammering a dead host.
9. The probe writes a heartbeat file for its Docker healthcheck. The scheduler
   clears Doctrine's identity map after each tick so pause/resume changes made
   in the web process are visible to the long-lived probe process.

The due query is not locked. Run **one** probe container; multiple replicas
would probe the same monitors concurrently.

## 5. Retention

Retention is owned by the worker, not by a host cron.

| Data | Schedule | Window |
|---|---|---|
| Errors: `events`, `issues` | Symfony Scheduler, daily at 03:05 | `BUGBEAT_RETENTION_DAYS` (default 15) |
| Uptime: hourly buckets | Symfony Scheduler, hourly | `BUGBEAT_UPTIME_HOUR_RETENTION_DAYS` (default 10) |
| Uptime: daily buckets + closed incidents | Symfony Scheduler, hourly | `BUGBEAT_UPTIME_RETENTION_DAYS` (default 90) |

Error retention is throttled to roughly once per day using a state file in the
shared `bugbeat-runtime` volume (`RETENTION_STATE_FILE`). Deletion is batched
(2 000 rows by default) to avoid long transactions. Issues are pruned by
`last_seen_at`; events by `received_at`.

If the worker is stopped, errors and uptime data can grow beyond policy and
Telegram messages queue up. Probe checks still run; the UI and ingest still
work.

## 6. Data model

| Table | Purpose | Key points |
|---|---|---|
| `users` | Local operators | Username, password hash, JSON roles; no signup |
| `projects` | Sentry projects | UUID, slug, public key, active flag |
| `issues` | Grouped errors | UUIDv7, unique `(project_id, fingerprint)`, count, level, first/last seen |
| `events` | Error occurrences | Bigint id, project/issue, mapped columns, optional full payload, stack hash |
| `monitors` | HTTP endpoints | UUID, URL, interval, status, fail streak, next check (Unix seconds) |
| `incidents` | Uptime transitions | Monitor, started/ended (Unix seconds), last error |
| `metric_buckets` | Uptime aggregates | PK `(monitor_id, granularity, bucket_start)`; hour/day |
| `messenger_messages` | Queue | Doctrine transport for notifications, maintenance, failed, scheduler |

Indexes follow the read paths: issue list by project/status/last seen, event
occurrence by issue/received, retention by received/last seen, due monitors by
`(is_enabled, next_check_at)`, and incidents by monitor/started.

Error timestamps are `TIMESTAMP WITHOUT TIME ZONE` in UTC. Monitor timestamps
are Unix seconds UTC because they are compared and bucketed in SQL.

## 7. Failure modes

| Failure | Effect | Recovery |
|---|---|---|
| PostgreSQL down | `/healthz` fails; UI and ingest return errors | Restore DB; app reconnects |
| Worker down | Telegram and retention stall; probe still checks | Restart `worker`; queued messages resume |
| Probe down | No uptime checks; worker/UI/ingest still work | Restart `probe` |
| Telegram down/unconfigured | Messages retry (3 attempts) then land in `failed` | Restart worker / configure channel |
| Ingest overload | IP/project rate limits return `429`; oversized bodies `413` | Tune limits or wait |
| Web replica > 1 at boot | Concurrent migrations are possible | Run one web replica; migrate out-of-band for HA |

`/healthz` checks the database only. The Compose healthchecks also watch the
worker and probe heartbeat files, which are container-local.

## 8. Security model

- **Single tenant**: all authenticated users share one instance and see all
  projects. Use separate instances for unrelated teams.
- **Ingest is public by DSN**: the public key is a bearer secret. Rotate it from
  the project page if leaked. Rate limits and body limits are the first line of
  defence.
- **Payload scrubbing**: `PayloadScrubber` replaces values under keys such as
  `password`, `token`, `authorization`, `cookie`, `api_key`, `private_key`,
  `credit_card`, `ssn`, etc. with `[Filtered]`. It also handles header arrays
  sent as `[name, value]` pairs. Mapped columns (message, stacktrace, URL) come
  from the original event and keep their debugging value.
- **Payloads can still contain PII.** Retention is short by design; backups are
  plain SQL and must be encrypted or stored on encrypted media.
- **SSRF**: probes are admin-supplied URLs. Cloud metadata endpoints are always
  blocked, redirects are manual, and every hop is checked. Private/loopback
  targets are allowed on purpose.
- **Headers**: CSP `script-src 'self'`, HSTS when HTTPS, `X-Frame-Options: DENY`,
  `nosniff`, referrer/permissions policies, and `no-store` on authenticated
  responses.
- **Network**: the app port is published on `127.0.0.1` by default; put TLS in
  front and set `TRUSTED_PROXIES`.

## 9. Design decisions

| Decision | Why |
|---|---|
| PostgreSQL only | One dependency, easy backups, enough for a small instance |
| No Redis | Doctrine Messenger + Symfony Scheduler cover the background work |
| No raw uptime checks | Buckets keep the DB small and make 24 h / 30 d charts cheap |
| No full APM/log platform | Bugbeat stays an error tracker + uptime monitor; that is the product |
| Twig + HTMX, server SVG | No frontend build step, no chart dependency, small attack surface |
| FrankenPHP classic (no Octane) | No cross-request state leaks; enough for a dashboard |
| Synchronous event ingest | Simple, predictable; notifications are the only async path |
| Single tenant | The OSS instance is one host/one team; multi-tenancy is a different product |
| UTC everywhere | Dashboard, DB, and logs agree; no timezone drift |

## 10. Code map

```text
src/
  Controller/           HTTP UI + Sentry ingest
  Entity/               Doctrine entities
  Repository/           Query paths
  Service/
    Ingest/             Envelope parser, mapper, scrubber, ingest transaction
    Issue/              Issue list/detail, stacktrace reader
    Monitor/            Monitor CRUD, metrics, presenters
    Notification/       Messenger queue
    Overview/           Dashboard counts
    Retention/          Error retention
    Telegram/           Telegram transport + alert formatting
  Probe/                HTTP probe, SSRF guard, scheduler, buckets, uptime prune
  Message/              Async messages
  MessageHandler/       Notification + maintenance handlers
  Schedule.php          Symfony Scheduler (daily/hourly)
templates/              Twig UI + HTMX fragments
migrations/             PostgreSQL schema
tests/                  PHPUnit unit + functional tests
```

Read next: [`INGEST.md`](INGEST.md) for the HTTP contract,
[`COMPARISON.md`](COMPARISON.md) for the scope comparison,
[`../SECURITY.md`](../SECURITY.md) for hardening.
