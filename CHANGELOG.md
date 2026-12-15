# Changelog

Notable changes. Format based on [Keep a Changelog](https://keepachangelog.com/).

## [2.1.2] - 2026-12-15

### Fixed

- Install PostgreSQL 16 client tools in the Docker image so `app:db:backup` and
  `app:db:restore` work against PostgreSQL 16 servers.

## [2.1.1] - 2026-12-13

### Fixed

- Style the monitor Alerts summary as a card, consistent with project alerts.

## [2.1.0] - 2026-12-12

First public release: error tracking + basic HTTP uptime on PostgreSQL.

### Added

- Sentry-compatible envelope ingest, issue grouping, stacktraces, source
  context, local variables, breadcrumbs, request/user context.
- Issue filters (level, project, environment, release, tags, dates), mute,
  release-aware resolution, merge/unmerge and a 28-day occurrence sparkline.
- Telegram alerts per project/monitor, optional signed JSON webhooks,
  async delivery through Messenger.
- HTTP uptime monitors: HEAD→GET probes, retries, incidents, hourly/daily
  buckets, 24 h/7 d/30 d charts.
- Retention prunes for errors and uptime, owned by the worker.
- Admin settings, backup/restore commands, Docker Compose stack and CI.

### Notes

- PostgreSQL 16 for production; SQLite for tests.
- Symfony 8.2, FrankenPHP 1.14, PHP 8.5.
- Single-tenant, no web signup.
- No APM, log platform, session replay or multi-tenant RBAC.
