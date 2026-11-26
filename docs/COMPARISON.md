# Comparison

This page explains what Bugbeat is for and what it is not. It is a **scope
comparison**, not a benchmark. Self-hosted products and their limits change;
verify the linked documentation before making a decision.

Last reviewed: **2026-11-26**.

## Short version

Bugbeat is a small, readable **Symfony + PostgreSQL** error tracker with HTTP
uptime checks. It is designed for one host and one team, with no Redis,
ClickHouse, Kafka, or managed dependency.

- Choose **Bugbeat** if you want a small codebase you can read, run on a modest
  VPS, and extend yourself.
- Choose **GlitchTip** if you want a more feature-rich Sentry-compatible
  self-hosted app with performance, logs, and uptime in one place.
- Choose **Bugsink** if you want a focused error tracker with SQLite by default
  and no uptime monitoring.
- Choose **Sentry self-hosted** if you need the full platform and have the
  hardware and operational capacity to run it.
- Choose **Uptime Kuma** or **Gatus** if you only need uptime checks.

## At a glance

| | Bugbeat | Sentry self-hosted | GlitchTip | Bugsink | Uptime Kuma | Gatus |
|---|---|---|---|---|---|---|
| Primary job | Errors + uptime | Full observability platform | Errors + performance + uptime + logs | Error tracking | Uptime monitoring | Uptime / health checks |
| Sentry SDK compatible | Yes (envelopes) | Yes | Yes | Yes | No | No |
| Error tracking / issues | Yes | Yes | Yes | Yes | No | No |
| HTTP uptime checks | Yes | Yes (recent releases) | Yes | No | Yes | Yes |
| Traces / APM | No | Yes | Yes | No | No | No |
| Log ingestion / search | No | Yes (recent releases) | Yes (OTLP/Sentry) | No | No | No |
| Session replay / profiling | No | Yes | Limited / varies | No | No | No |
| Storage | PostgreSQL only | PostgreSQL + ClickHouse + Kafka + Redis + more | PostgreSQL; Valkey/Redis optional | SQLite default; MySQL/PostgreSQL supported | SQLite | Config + storage |
| Runtime | PHP / Symfony / FrankenPHP | Python / React / many services | Python / Django / Celery | Python / Django | Node.js | Go |
| Typical footprint | ~1.5 GB RAM for the compose stack | 16 GB RAM + swap minimum, 32 GB recommended | 512 MB RAM recommended, 256 MB minimum | One container; small VM | Small | Small |
| License | MIT | FSL (source-available; converts to Apache 2.0 after 2 years) | MIT | PolyForm Shield (source-available) | MIT | Apache 2.0 |
| Tenancy | Single-tenant | Multi-tenant capable | Organizations / teams | Users / teams | Single instance | Single config |
| Managed option | No | Sentry SaaS | GlitchTip hosted | Bugsink hosted | Hosted options / self-host | Self-host |

## What Bugbeat deliberately does not do

- **APM, traces, waterfall views, span storage.** Those belong to a full
  observability product.
- **Log ingestion, log search, live tail, log archives.** Bugbeat stores error
  events, not a log stream.
- **Session replay, attachments, profiling.**
- **Audit SEO, uptime heartbeats, cron monitoring, status pages.**
- **Multi-tenant RBAC, teams, billing, managed hosting.**

If you need one of those, use a product built for it. Bugbeat's value is that it
does a small job with a small stack.

## Where Bugbeat fits

Bugbeat is a good fit when:

- you already use a Sentry SDK and want a lightweight self-hosted endpoint;
- you want error tracking **and** simple HTTP uptime in one dashboard;
- you want PostgreSQL only, with no Redis/ClickHouse/Kafka to operate;
- you want a Symfony codebase you can read and modify;
- you are a solo developer, a homelab, or a small team with one instance.

Bugbeat is a poor fit when:

- you need traces, logs, replay, or profiling;
- you need multi-tenant access for several clients or agencies;
- you need source maps / native symbolication and a mature release workflow;
- you need managed support, SLAs, or high-volume ingestion;
- you do not want to run a PostgreSQL database.

## Why not just use Sentry self-hosted?

Sentry self-hosted is the full platform: errors, traces, replays, logs,
profiling, dashboards, and integrations. It is also a distributed system with
PostgreSQL, ClickHouse, Kafka, Redis, Relay, Snuba, and other services. The
published floor is 4 CPU cores, 16 GB RAM plus swap, and 20 GB of disk; Sentry
recommends 32 GB. It ships monthly releases with upgrade stops and no dedicated
self-hosted support.

Bugbeat makes the opposite trade: fewer features, one database, one small
Compose stack, and a codebase you can read in an afternoon. That is the entire
point.

## Why not GlitchTip or Bugsink?

Both are credible projects and may be a better fit depending on your priorities.

- **GlitchTip** is MIT-licensed, Sentry-compatible, and covers errors,
  performance, uptime, and logs. It runs on PostgreSQL with optional
  Valkey/Redis and recommends around 512 MB RAM. If you want the most features
  per megabyte, GlitchTip is a strong choice.
- **Bugsink** is a focused error tracker: Sentry SDK compatible, one container,
  SQLite by default (MySQL/PostgreSQL supported), no traces or uptime. It is
  source-available under PolyForm Shield, not OSI open source.

Bugbeat's difference is not “more features”. It is **PHP/Symfony + PostgreSQL
only**, with a small codebase and a single Compose stack. If that is not a
benefit for you, GlitchTip or Bugsink may be the better tool.

## Why not Uptime Kuma or Gatus?

They are uptime monitors, not error trackers. If you only need HTTP checks,
they are simpler and more featureful for that job. Bugbeat combines basic
uptime with Sentry-compatible error tracking; it is not trying to replace a
dedicated uptime monitor.

## Sources

- Sentry self-hosted requirements:
  <https://develop.sentry.dev/self-hosted/>
- Sentry self-hosted repository:
  <https://github.com/getsentry/self-hosted>
- GlitchTip install and requirements:
  <https://glitchtip.com/documentation/install>
- GlitchTip uptime monitoring:
  <https://glitchtip.com/documentation/uptime-monitoring>
- Bugsink self-hosting:
  <https://www.bugsink.com/built-to-self-host>
- Bugsink databases:
  <https://www.bugsink.com/docs/postgresql>
- Uptime Kuma:
  <https://github.com/louislam/uptime-kuma>
- Gatus:
  <https://github.com/TwiN/gatus>

Product names and licenses belong to their respective owners. This comparison
is provided for orientation, not as legal or purchasing advice.
