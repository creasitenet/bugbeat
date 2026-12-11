# Bugbeat

![Bugbeat overview dashboard](docs/screenshots/overview.png)

**Self-hosted error tracking with basic HTTP uptime.**

Bugbeat accepts Sentry SDK envelopes, groups events into issues, stores the
debug context Sentry sends, and sends Telegram or webhook alerts. The stack is
PostgreSQL 16 plus FrankenPHP in one Docker Compose file.

It is built for one host and one team. The scope is errors, issues, stacktraces,
basic uptime checks and alerts. It is not an APM, a log platform, or a
multi-tenant observability suite.

**Status:** early-stage, maintained by one person. Issues and PRs are welcome
when they fit the scope.

Screens: [overview](docs/screenshots/overview.png) · [issues](docs/screenshots/issues.png) · [monitors](docs/screenshots/monitors.png) · [monitor detail](docs/screenshots/monitor-detail.png).

## Documentation

- [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) — services, ingest/probe flows, data model.
- [`docs/INGEST.md`](docs/INGEST.md) — Sentry envelope HTTP contract.
- [`docs/WEBHOOKS.md`](docs/WEBHOOKS.md) — outbound webhook payloads and signatures.
- [`CONTRIBUTING.md`](CONTRIBUTING.md) — local checks, code layout, migrations.
- [`SECURITY.md`](SECURITY.md) — threat model and production checklist.
- [`ROADMAP.md`](ROADMAP.md) — what may come next.

## Requirements

- Docker 24+ with Compose v2
- A reachable host:port (default `:8080`)
- ~1.5 GB RAM for the full stack
- Disk for PostgreSQL data and backups

## Install

```bash
cp .env.example .env
```

Edit `.env`:

- `APP_SECRET` — random 32+ chars (`openssl rand -hex 32`)
- `APP_PUBLIC_URL` — public HTTPS URL used in DSNs and links
- `POSTGRES_PASSWORD` — required by Compose
- `APP_HTTP_PORT` — host port, default `8080`
- `TRUSTED_PROXIES` — proxy IP/CIDR when TLS terminates in front of the app

```bash
docker compose up -d --build
curl http://localhost:8080/healthz
# {"status":"ok","db":"up"}
```

Migrations run when the app container starts. PostgreSQL data lives in the
`bugbeat-pgdata` volume; `docker compose down` keeps it, `down -v` deletes it.

Create the first admin (there is no web signup):

```bash
docker compose exec bugbeat bin/console app:owner:create admin --password='choose-one' --admin
```

Log in at `http://localhost:8080/`. Create a project, then copy its DSN from
**Projects**.

Prebuilt images are published on GHCR:

```bash
docker pull ghcr.io/creasitenet/bugbeat:latest
BUGBEAT_IMAGE=ghcr.io/creasitenet/bugbeat:latest docker compose up -d --no-build
```

## Point a Sentry SDK at Bugbeat

```text
http://<public_key>@<host>:8080/<project-slug>
```

```python
import sentry_sdk
sentry_sdk.init(dsn="http://<public_key>@localhost:8080/<slug>")
```

SDKs append `/api/<project-slug>/envelope/` themselves. Browser SDKs only
enforce a numeric project id in debug builds, so keep `__SENTRY_DEBUG__`
disabled in production bundles.

HTTP ingest details: [`docs/INGEST.md`](docs/INGEST.md).

No SDK wired yet? `./scripts/demo-traffic.sh --dsn '<dsn>'` sends realistic
grouped demo events.

### Levels

Sentry events carry a level (`fatal`, `error`, `warning`, `info`, `debug`;
some SDKs also emit the legacy JS `log` level). Exceptions default to `error`,
`captureMessage` usually defaults to `info`.

`BUGBEAT_INGEST_MIN_LEVEL` drops events before storage. The default `6` keeps
warning and above. Lower it to keep info/debug/trace; the Issues filter and
project alert threshold then expose the same values.

## Issues

Muted issues stay visible but stop sending alerts for the selected duration.
Resolved issues reopen when a new event arrives. When resolution is tied to a
release, events from that release or older are ignored; only a newer release can
reopen it. **Resolve in next release** stays quiet during the rollout.

Duplicate issues can be merged from the issue sidebar. Merged issues are hidden
from the default list and can be unmerged.

## Alerts

Telegram is configured globally in `.env`:

```env
BUGBEAT_TELEGRAM_BOT_TOKEN=
BUGBEAT_TELEGRAM_CHAT_ID=
```

Test it from **Settings → Send test message**. Each project and monitor can
override the destination chat ID.

Projects and monitors can also POST a small JSON webhook. Configure the URL and
an optional signing secret in the project/monitor alert settings. Events are
`issue.new`, `issue.regression`, `issue.threshold`, `monitor.down` and
`monitor.recovered`. See [`docs/WEBHOOKS.md`](docs/WEBHOOKS.md).

## Uptime monitors

Add monitors from **Monitors** (`http(s)` URLs, interval ≥ 60 s). The list shows
a 24-bar latency strip and 24 h uptime; the detail page has 24 h / 7 d / 30 d
ranges, latency, availability and incidents.

Checks are aggregated on write: no raw probe is stored. Each check updates one
hourly and one daily bucket. Uptime is `up_count / probe_count`; gaps are drawn
as empty. A monitor flips to `DOWN` after two consecutive failures.

The probe container runs `app:probe:loop`. Tuning lives in `.env`:

| Variable | Default |
|---|---:|
| `BUGBEAT_UPTIME_TICK_SECONDS` | 10 |
| `BUGBEAT_UPTIME_PROBE_BATCH` | 20 |
| `BUGBEAT_UPTIME_HTTP_TIMEOUT_MS` | 5000 |
| `BUGBEAT_UPTIME_RETRY_COUNT` | 2 |
| `BUGBEAT_UPTIME_HOUR_RETENTION_DAYS` | 10 |
| `BUGBEAT_UPTIME_RETENTION_DAYS` | 90 |

## Reverse proxy

Keep the app port on loopback and terminate TLS in front of it. Set
`APP_PUBLIC_URL` to the public HTTPS URL and `TRUSTED_PROXIES` to the proxy
IP/CIDR.

Host proxy example:

```caddy
bugbeat.example.com {
    reverse_proxy localhost:8080
}
```

For a proxy in Docker on a shared network:

```bash
cp compose.override.yaml.example compose.override.yaml
docker compose up -d
```

The override attaches `bugbeat` to `proxy-tier`. In Nginx Proxy Manager use
`bugbeat` as hostname and port `8080`.

## Backups

```bash
docker compose exec bugbeat bin/console app:db:backup
docker compose exec bugbeat bin/console app:db:restore /app/var/backups/bugbeat-YYYYmmdd-HHMMSS.sql --force
```

Dumps are plain SQL and mode `0600`; encrypt them or store them on encrypted
media. Stop `bugbeat`, `probe` and `worker` before restoring.

## Maintenance

Automatic retention runs on the `worker`:

- errors: `BUGBEAT_RETENTION_DAYS` (default 15)
- uptime hourly buckets: `BUGBEAT_UPTIME_HOUR_RETENTION_DAYS` (default 10)
- uptime daily buckets + incidents: `BUGBEAT_UPTIME_RETENTION_DAYS` (default 90)

Manual error prune:

```bash
docker compose exec bugbeat bin/console app:retention:cleanup
```

**Settings** (admin) shows retention status, Telegram, and a database-size
estimate.

## Architecture

```text
Sentry SDK -> /api/{slug}/envelope/ -> IngestService -> PostgreSQL
                                              |
                                              -> Messenger notifications -> worker -> Telegram/webhook

probe -> HTTP checks -> MetricBucketWriter -> PostgreSQL
worker -> retention prunes
```

See [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) for the full flows and data
model.

### Database schema

| Environment | Schema source |
|---|---|
| Docker / PostgreSQL | Doctrine migrations on container start |
| PHPUnit | `SchemaTool` from entities, file-backed SQLite |
| CI | migrations from an empty PostgreSQL database, then `doctrine:schema:validate` |

### Console commands

Run inside the app container:

```bash
docker compose exec bugbeat bin/console <command>
```

| Command | Purpose |
|---|---|
| `app:owner:create` | First admin user |
| `app:user:password` | Reset a password |
| `app:project:create` | Create a project and print DSN parts |
| `app:db:backup` | `pg_dump` to `./var/backups/` |
| `app:db:restore` | Restore a dump |
| `app:retention:cleanup` | Delete data past retention |
| `app:probe:loop` | Uptime probe loop |

List all: `bin/console list app`.

## Updating

```bash
git pull
docker compose up -d --build
```

## Contributing

See [`CONTRIBUTING.md`](CONTRIBUTING.md).

## License

MIT. Vendored assets keep their upstream licenses:
[`public/js/htmx.LICENSE`](public/js/htmx.LICENSE) (Zero-Clause BSD) and
[`public/fonts/LICENSE`](public/fonts/LICENSE) (SIL OFL 1.1).
