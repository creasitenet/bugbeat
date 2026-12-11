# Bugbeat

![Bugbeat overview dashboard](docs/screenshots/overview.png)

**Lightweight, self-hosted error tracking and HTTP uptime monitoring.**
Sentry-compatible ingest, a Twig dashboard, and Telegram alerts for errors and
HTTP checks. One Docker Compose stack: **PostgreSQL 16** plus the app on
FrankenPHP. No Redis, ClickHouse, Kafka, or managed dependency.

Bugbeat is built for a small, legible deployment: ~1.5 GB RAM, one host, one
team. It is deliberately **not** an APM, a log platform, or a multi-tenant
observability suite.

**In scope:** Sentry SDK errors/events, issue grouping, stacktraces, Telegram
on first occurrence, HTTP uptime monitors (status, latency, incidents), Twig UI.
**Out of scope by design:** OpenTelemetry, APM/traces, log management, audit,
multi-tenancy, billing, managed hosting.
**UI language:** English only — no translation layer.

**Status:** early-stage, single-maintainer project. No hosted service. The scope
above is the contract; issues and PRs that widen it are out of scope.

Screens: [overview](docs/screenshots/overview.png) · [issues](docs/screenshots/issues.png) · [monitors](docs/screenshots/monitors.png) · [monitor detail](docs/screenshots/monitor-detail.png).

## Why another error tracker?

Self-hosted Sentry is powerful but heavy: 16 GB+ RAM, dozens of containers,
Kafka, ClickHouse and a monthly upgrade path. Bugbeat makes the opposite trade:
a small Symfony/PostgreSQL application you can read end-to-end, run on a modest
VPS, and extend without a platform team.

If you need traces, log search, audit, multi-tenant RBAC, or managed operations,
Bugbeat is not the right tool. That narrowness is intentional.

## Documentation

- [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) — services, ingest/probe flows, data model, retention, failure modes.
- [`docs/COMPARISON.md`](docs/COMPARISON.md) — Bugbeat vs Sentry self-hosted, GlitchTip, Bugsink, Uptime Kuma, Gatus.
- [`docs/INGEST.md`](docs/INGEST.md) — Sentry envelope HTTP contract, limits, errors.
- [`docs/WEBHOOKS.md`](docs/WEBHOOKS.md) — outbound webhook payloads, signature and consumer checklist.
- [`SECURITY.md`](SECURITY.md) — threat model, DSN handling, proxy/TLS, SSRF guard.
- [`docs/DESIGN.md`](docs/DESIGN.md) — UI direction and scope.

## Requirements

- Docker 24+ with Compose v2
- A reachable host:port (default: `:8080`)
- ~1.5 GB RAM available for the full Compose stack (Postgres, app, worker, probe)
- ~250 MB for the image, plus disk for the database and backups

## Install

```bash
cp .env.example .env
```

Edit `.env`:

- `APP_SECRET` — generate one with `openssl rand -hex 32`. The app refuses to
  start with `APP_ENV=prod` while the placeholder from `.env.example` is in place.
- `APP_PUBLIC_URL` — public HTTPS URL (e.g. `https://bugbeat.example.com`)
- `POSTGRES_PASSWORD` — **required**: Compose refuses to start while it is empty.
  Generate one with `openssl rand -hex 32`.
- `APP_HTTP_PORT` — host port published by Docker (default `8080`; change it,
  and `APP_PUBLIC_URL` with it, if the port is already taken)
- `TRUSTED_PROXIES` — the proxy IP/CIDR when TLS is terminated in front of the app
  (needed for real client IPs, `Secure` cookies and HSTS)

```bash
docker compose up -d --build
curl http://localhost:8080/healthz
# {"status":"ok","db":"up"}
```

Migrations run automatically when the app container starts. The `postgres`
data lives in the `bugbeat-pgdata` named volume, so `docker compose down`
keeps it (`down -v` deletes it).

Create admin (no web signup):

```bash
docker compose exec bugbeat bin/console app:owner:create admin --password='choose-one' --admin
```

Log in at `http://localhost:8080/` — you land on **Overview** (projects, monitors,
issues, 24 h ingest). Create a project, copy the DSN from **Projects**.

Security (proxy, DSN, NPM): [`SECURITY.md`](SECURITY.md).

Smoke test: `./scripts/smoke-sentry.sh` (see [`CONTRIBUTING.md`](CONTRIBUTING.md)).

### Prebuilt image (no clone)

Multi-arch images (`linux/amd64`, `linux/arm64`) are published to GitHub
Container Registry by CI on every push to `main` and every `v*` tag:

```bash
docker pull ghcr.io/creasitenet/bugbeat:latest
```

With `compose.yaml` and `.env` at hand, run the published image instead of
building locally:

```bash
BUGBEAT_IMAGE=ghcr.io/creasitenet/bugbeat:latest docker compose up -d --no-build
```

On `main` CI publishes `latest`, `main` and `sha-<short>`. Pushing a `v*` tag
adds the matching semver tags (`1.0.0`, `1.0`, `1`). If the GHCR package is
still private, log in first with `docker login ghcr.io`.

## Point a Sentry SDK at Bugbeat

DSN shape:

```text
http://<public_key>@<host>:8080/<project-slug>
```

```python
import sentry_sdk
sentry_sdk.init(dsn="http://<public_key>@localhost:8080/<slug>")
```

The DSN ends with the project slug: SDKs append `/api/<project-slug>/envelope/`
themselves. Browser SDKs only enforce a *numeric* project id in debug builds, so
keep `__SENTRY_DEBUG__` disabled (the default in production bundles).

HTTP ingest details: [`docs/INGEST.md`](docs/INGEST.md).

No SDK wired yet? `./scripts/demo-traffic.sh --dsn '<dsn>'` pushes realistic
grouped demo events (PHP/browser exceptions, tags, releases, `--loop` mode).

### Levels

Sentry events carry a level (`fatal`, `error`, `warning`, `info`, `debug`; some
SDKs also emit the legacy JS `log` level). Exceptions default to `error`, while
`captureMessage` usually defaults to `info`. Bugbeat accepts all of them.

`BUGBEAT_INGEST_MIN_LEVEL` is a **noise gate** applied before storage: the
default `6` drops `info`/`debug`/`trace`. Lower it to keep those levels; the
Issues filter and each project's alert threshold then expose the same values.
`log` is stored in the `info` bucket.

## Optional: Telegram alerts

Set `BUGBEAT_TELEGRAM_BOT_TOKEN` and `BUGBEAT_TELEGRAM_CHAT_ID` in `.env`, restart. One message per **new** issue (not per repeat). Test from **Settings → Send test message**.

Each project and each monitor can override the destination chat ID while reusing the same bot token. Add the bot to the target group/channel first; a single bot can message several chats, but Bugbeat sends each alert to exactly one destination (override or global fallback).

Resolved issues reopen automatically when a new event arrives. Enable **Alert when a resolved issue comes back** in the project's alert settings to also send an alert on that transition (disabled by default). When an issue is resolved with a release, events from that release or older are ignored; only newer releases can reopen it. **Resolve in next release** stays quiet during the rollout and auto-resolves when a newer release arrives.

Duplicate issues can be merged from the issue sidebar. Merged issues are hidden from the default list (filter **Merged** to find them) and can be unmerged; their occurrences move back to their original issue.

The same credentials power uptime alerts: `[uptime] DOWN` and `[uptime] RECOVERED` are sent on status transitions only. Per-monitor alert toggles and chat ID overrides live in **Edit monitor → Alerts**.

Projects and monitors can also send a generic JSON webhook alongside Telegram. Configure the URL in the project/monitor alert settings; set an optional signing secret to receive `X-Bugbeat-Signature: sha256=…`. Events are `issue.new`, `issue.regression`, `issue.threshold`, `monitor.down` and `monitor.recovered`. Payload and signature details: [`docs/WEBHOOKS.md`](docs/WEBHOOKS.md).

## Uptime monitors

Add monitors from **Monitors** in the dashboard (`http(s)` URLs only, interval
≥ 60 s). The list shows a 24-bar sparkline (height = latency, red = down) and
the 24 h uptime; the detail page has a 24 h / 7 d / 30 d range switch, uptime
bars, a latency chart and the incident history. All charts are server-rendered
SVG — no chart library, no extra JS.

Checks are aggregated on write: **no raw check is stored.** Each probe updates
one hourly and one daily bucket (`BUGBEAT_UPTIME_HOUR_RETENTION_DAYS` / `BUGBEAT_UPTIME_RETENTION_DAYS`),
so 60 probes at a 60 s interval become a single hourly row. Uptime is always
`up_count / probe_count`; gaps with no probes are drawn as empty, never as 0 %.
Day buckets are aligned on **UTC midnight** and every timestamp is displayed in
UTC, so what you read in the dashboard matches the database and your logs.
A monitor flips to `DOWN` after **2 consecutive failures**, so a single blip
does not open an incident.

Checks run in a dedicated `probe` container so a busy web process never delays
them:

```bash
docker compose ps
docker compose logs -f probe
```

The probe reuses the web image (`bugbeat:prod`) with `BUGBEAT_ROLE=probe`,
which skips migrations and FrankenPHP, then runs `app:probe:loop`. It waits for
the web container to be healthy, so the schema is always migrated first.

Tuning (`.env`, restart required):

| Variable | Default | Purpose |
|----------|---------|---------|
| `BUGBEAT_UPTIME_TICK_SECONDS` | `10` | Scheduler wake-up interval |
| `BUGBEAT_UPTIME_PROBE_BATCH` | `20` | Max monitors probed per tick |
| `BUGBEAT_UPTIME_HTTP_TIMEOUT_MS` | `5000` | Per-request timeout |
| `BUGBEAT_UPTIME_RETRY_COUNT` | `2` | Retries within a single cycle |
| `BUGBEAT_UPTIME_RETRY_DELAY_SECONDS` | `1` | Delay between retries |
| `BUGBEAT_UPTIME_HOUR_RETENTION_DAYS` | `10` | Hourly buckets kept |
| `BUGBEAT_UPTIME_RETENTION_DAYS` | `90` | Daily buckets + incidents kept |

A monitor that goes DOWN is re-checked every `interval × 2` (minimum 120 s) to
avoid hammering a dead host.

## Behind a reverse proxy

Set `TRUSTED_PROXIES` and `APP_PUBLIC_URL` to your public HTTPS URL.

By default the app port is published on **`127.0.0.1` only**, so it cannot be
reached from the Internet without a proxy. Do not widen that binding unless you
have a firewall rule you trust.

**Case 1 — proxy on the host** (Caddy on the VPS, not in Docker): forward to the
published port, e.g. `127.0.0.1:${APP_HTTP_PORT}`.

```caddy
bugbeat.example.com {
    reverse_proxy localhost:8080
}
```

**Case 2 — NPM (or similar) in Docker on a shared network** (several stacks on one
machine): copy the proxy override and recreate the stack:

```bash
cp compose.override.yaml.example compose.override.yaml
docker compose up -d
```

The override attaches `bugbeat` to the external `proxy-tier` network. In NPM set
Forward Hostname to `bugbeat`, port `8080` (not the loopback host-mapped port).
Keep the override in place: it is gitignored, so `git pull` cannot silently drop
the proxy wiring. The external network name (`proxy-tier`, `web`, …) is yours —
adjust it in the override. Postgres and `probe` stay on `bugbeat-net` only.

Once the proxy is in front, set `TRUSTED_PROXIES` to its IP/CIDR. Without it,
Symfony sees the proxy as the client: rate limits are shared by every visitor,
the session cookie is not marked `Secure`, and HSTS is not emitted.

## Backups

```bash
docker compose exec bugbeat bin/console app:db:backup
docker compose exec bugbeat bin/console app:db:restore /app/var/backups/bugbeat-YYYYmmdd-HHMMSS.sql --force
```

`app:db:backup` runs `pg_dump` (plain SQL, `--clean --if-exists --no-owner`)
against the same connection as the app and writes to `./var/backups/` by
default (`--output/-o` to change). The dump is created with mode `0600` because
it contains event payloads, but it is **not encrypted**: encrypt it or store it
on an encrypted volume before copying it off the host. Restore drops and
recreates the schema, so stop `bugbeat`, `probe` and `worker` first. Copy dumps
off the host: the Postgres data itself lives in a Docker volume, not in
`./var/data/`.

Without the container, plain Postgres tools work too:

```bash
pg_dump --clean --if-exists --no-owner "$DATABASE_URL" > bugbeat.sql
psql "$DATABASE_URL" -f bugbeat.sql
```

## Maintenance & database size

**Retention is automatic** (default `BUGBEAT_RETENTION_DAYS=15`): the **`worker`**
service runs Symfony Scheduler + Messenger — error retention prune once per day (throttled,
state in `bugbeat-runtime` at `/data/.retention_last_run`), uptime retention prune
hourly. Telegram alerts are queued on the same worker (not on the ingest or probe
path). No host cron.

If the **`worker` service is stopped**, automatic retention prunes and outbound alerts queue
up (or stall) until it is back. Uptime **checks** still run when only `probe` is up;
ingest and the UI keep working. Manual error prune:
`docker compose exec bugbeat bin/console app:retention:cleanup`.

```bash
docker compose logs -f worker
```

- Tune: `BUGBEAT_RETENTION_DAYS` in `.env`, restart.
- Force prune: `docker compose exec bugbeat bin/console app:retention:cleanup`
- **Overview** (`/dashboard`): headline counts and recent issues (cheap queries).
- **Settings** (admin): retention status, Telegram test, payload-based capacity projection.

Steady-state sizing (typical PHP error, ~4–5 KiB per occurrence with full payload today):

```text
rows kept    ≈  occurrences per day × BUGBEAT_RETENTION_DAYS
disk usage   ≈  rows × ~4–5 KiB  (plus indexes, ~×1.5)
```

| Occurrences / day | ~15 days retention |
|--------------------|--------------------|
| 20 | ~2 MiB |
| 200 | ~20 MiB |
| 2 000 | ~200 MiB |

Comfort zone: **tens to low hundreds of MiB**. Postgres handles multi-GB data
fine, but backups and issue detail load get heavier — shorten retention or trim
SDK context first.

## Architecture

```text
Sentry SDK → POST /api/{slug}/envelope/ → IngestService → PostgreSQL (issues + events)
                                              ↓
                              Messenger (notifications queue)
Twig UI ← Overview, IssueService, MonitorPresenter

app:probe:loop → HTTP probes → PostgreSQL (metric buckets + incidents, aggregated per tick)
              ↓
   Messenger (monitor alerts)

worker: messenger:consume + Scheduler → error/uptime retention prune, Telegram send
```

See [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) for the full service
topology, request/probe flows, data model, retention, failure modes, and design
decisions.

Symfony layout: `Controller/`, `Service/<feature>/`, `Repository/`, `Entity/`. See [`CONTRIBUTING.md`](CONTRIBUTING.md).

### Database schema

| Environment | How the schema is created |
|-------------|---------------------------|
| **Docker / PostgreSQL** | Doctrine migrations on container start (`doctrine:migrations:migrate`) |
| **PHPUnit** | Doctrine `SchemaTool` from `src/Entity/` (file-backed SQLite — migrations are not run) |

When you change an entity, update the entity **and** the initial migration (or add a new migration) before shipping. `doctrine:schema:validate` against Postgres catches drift.

### Console commands

Run inside the app container unless you have `DATABASE_URL` locally:

```bash
docker compose exec bugbeat bin/console <command>
```

| Command | Purpose |
|---------|---------|
| `app:owner:create` | First admin user (required once; no web signup) |
| `app:user:password` | Reset a local user's password |
| `app:project:create` | Create a project and print DSN parts (smoke / ops) |
| `app:db:backup` | `pg_dump` to `./var/backups/` |
| `app:db:restore` | Restore a dump (`--force` after stopping app, probe and worker) |
| `app:retention:cleanup` | Delete events/issues past `BUGBEAT_RETENTION_DAYS` |
| `app:probe:loop` | HTTP probe scheduler (used by the `probe` Compose service, not the web container) |

List everything: `bin/console list app`.

## Updating

```bash
git pull
docker compose up -d --build
```

This rebuilds the **bugbeat**, **probe** and **worker** images (same Dockerfile, different `BUGBEAT_ROLE` / command). Postgres keeps its data in the `bugbeat-pgdata` volume. After a UI-heavy release, refresh [`docs/screenshots/`](docs/screenshots/) if the README hero looks stale (see [`CONTRIBUTING.md`](CONTRIBUTING.md)).

## Roadmap

[`ROADMAP.md`](ROADMAP.md) — planned features after the first public release
(notifications, background jobs, UI polish). Not a commitment on dates.

## Contributing

[`CONTRIBUTING.md`](CONTRIBUTING.md)

## License

MIT. Vendored frontend assets keep their upstream licenses:
[`public/js/htmx.LICENSE`](public/js/htmx.LICENSE) (Zero-Clause BSD) and
[`public/fonts/LICENSE`](public/fonts/LICENSE) (SIL OFL 1.1).
