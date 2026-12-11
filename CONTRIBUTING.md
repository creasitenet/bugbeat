# Contributing

Bug reports and pull requests are welcome. The code targets Symfony developers.

## Checks

```bash
composer qa          # PHPStan + PHPUnit
composer test-pg     # PostgreSQL UPSERT replay (needs a reachable database)
./scripts/smoke-sentry.sh
```

PHPUnit uses file-backed SQLite (`var/test.db`). CI also runs `composer audit`,
PHPStan, PHPUnit and `test-pg` against PostgreSQL.

## Local setup

A fresh clone has no `.env`; `composer install` copies `.env.example`. Edit
`APP_SECRET` and `POSTGRES_PASSWORD` before running a real instance. Tests only
need `.env.test`.

```bash
docker compose up -d --build
./scripts/smoke-sentry.sh
./scripts/demo-traffic.sh --dsn '<dsn>' --events 30
```

The ingest contract is in [`docs/INGEST.md`](docs/INGEST.md).

## Code layout

```text
src/
  Controller/     HTTP UI and Sentry ingest
  Command/        CLI
  Entity/         Doctrine entities
  Repository/     Query paths
  Service/        Ingest, issues, monitors, alerts, retention
  Probe/          Uptime checks and SSRF guard
```

Keep controllers thin: HTTP in, service call, Twig response out.

## Database changes

1. Edit the entity in `src/Entity/`.
2. Add a migration in `migrations/`.
3. Run `composer qa`.
4. On PostgreSQL: migrate a throwaway database, then
   `doctrine:schema:validate`.

Keep the repository self-contained. Do not vendor other products or private
source trees.

## Before a release

1. `composer qa` and, if possible, the smoke test.
2. Check that no `.env`, secrets or backup dumps are staged.
3. Update `README.md`, `CHANGELOG.md` and screenshots if the UI changed.
4. Tag `vX.Y.Z`; the Docker workflow publishes the image.
