# Security — Bugbeat OSS

Threat model for a **single-tenant**, self-hosted instance. Not a penetration test checklist.

## Reporting a vulnerability

Please report vulnerabilities privately through GitHub Security Advisories:
**Security** tab → **Report a vulnerability**. Do not open a public issue for an
undisclosed vulnerability.

## Assets & trust boundaries

| Asset | Who can access | Risk |
|-------|----------------|------|
| Dashboard (issues, stacktraces) | Users with Symfony session | Sensitive: payloads may contain PII/secrets |
| Ingest `POST /api/{slug}/envelope/` | Anyone with **project DSN key** | Write-only; no UI data |
| DSN `public_key` | Embedded in app config | Treat as **bearer secret** (rotation = new project key) |
| PostgreSQL data (volume + dumps) | Host / container | Full data dump |
| Telegram token (env) | Instance admin | Can send messages to your chat |

## Production checklist

Run through this list before exposing an instance:

- [ ] `APP_SECRET` is a random 32+ character value. The app refuses to boot in
      `APP_ENV=prod` while the `.env.example` placeholder is still present.
- [ ] `POSTGRES_PASSWORD` is set and strong; `docker compose` refuses to start
      while it is empty.
- [ ] The app port is bound to `127.0.0.1` (the Compose default) and TLS is
      terminated by a proxy. Do not publish `8080` on `0.0.0.0`.
- [ ] `TRUSTED_PROXIES` is set to the proxy IP/CIDR, so client IPs, `Secure`
      cookies, HSTS and rate limits behave correctly.
- [ ] No database admin UI (Adminer, phpPgAdmin, pgAdmin) is exposed on the
      same host or Docker network. These tools accept SQL through query
      parameters and are a constant target for scanners.
- [ ] PostgreSQL access is scoped to the minimum needed. The bundled Compose
      file uses the database owner for simplicity; for a hardened deployment,
      run migrations out-of-band with an owner role and point the runtime
      `DATABASE_URL` at a DML-only role (the entrypoint currently migrates on
      boot, so this needs a small deployment adjustment).
- [ ] Backups are encrypted or stored on encrypted media; `app:db:backup` writes
      mode `0600` dumps, but they are plain SQL.
- [ ] `composer audit --no-dev` is clean, and images/actions are updated.
- [ ] Proxy request-body limits are enabled (the bundled Caddyfile uses
      `INGEST_MAX_BODY_MB`, default 12) and `/healthz` is not exposed broadly.

## Default model: one hostname, Symfony auth on the UI

| Route | Auth | Content |
|-------|------|---------|
| `POST /api/{slug}/envelope/` | **DSN key** (`X-Sentry-Auth: sentry_key=…`) | Public ingest (Sentry-compatible) |
| `/healthz` | none | Docker health probe |
| Dashboard (`/`, `/dashboard`, `/issues`, `/dashboard/…`) | **Symfony session** | Overview, issues, stacktraces, monitors |

**NPM / Traefik:** TLS on the hostname; do **not** put an Access List on the **same host** that serves your app DSN.

Reason: an Access List usually applies to the whole vhost. Sentry SDKs do not send proxy credentials → ingest is blocked.

## DSN public by design

Sentry-compatible ingest **must** accept requests authenticated only by `sentry_key` (long-lived API key in your apps).

Mitigations:

- One project per environment; deactivate unused projects.
- Avoid exposing the DSN in public client bundles when errors can be sent server-side only.
- Rate limit: `api_write` sliding window (see `config/packages/rate_limiter.yaml`).
- Payload limits: `BUGBEAT_INGEST_*` → **413** when exceeded ([`docs/INGEST.md`](docs/INGEST.md)).
- Payload scrubbing: `BUGBEAT_SCRUB_SENSITIVE=1` (default) replaces
  password/token/cookie/authorization values with `[Filtered]` before the raw
  payload is stored. Mapped columns (message, stacktrace, URL…) are unaffected.

## CSP & frontend scripts

`SecurityHeadersSubscriber` sets `script-src 'self'`. HTMX is vendored in `public/js/htmx.min.js` (not a CDN).

## Reverse proxy & TLS

- Terminate TLS at the proxy; keep `APP_PUBLIC_URL` on `https://…` so generated DSNs match reality.
- Set `TRUSTED_PROXIES` so Symfony honors `X-Forwarded-Proto` / `Host` from **one** trusted hop only.
- Keep the app port bound to loopback. Publishing `8080` on `0.0.0.0` lets
  clients bypass the proxy, its ACLs and its TLS termination.
- Set the proxy body limit too (`request_body { max_size {$INGEST_MAX_BODY_MB:12}MB }`
  in the bundled Caddyfile). `IngestController` also bounds reads, but rejecting
  early avoids wasting PHP workers.
- HSTS is emitted when `APP_PUBLIC_URL` starts with `https://`, even if the
  request reaches PHP over plain HTTP behind the proxy.

See [`README.md`](README.md) for a Caddy example.

## Local accounts (no web signup)

- First admin: `docker compose exec bugbeat bin/console app:owner:create <user> --password='…' --admin`
- Password reset: CLI only (`app:user:password`). Minimum 12 characters.
- A password reset invalidates existing sessions (the session token is
  considered stale when the stored hash changes).

## NPM Access List trap

If you protect `bugbeat.example.com` with an Access List, you also block `https://bugbeat.example.com/api/.../envelope/`.

### Advanced: two subdomains

| Host | NPM | Usage |
|------|-----|--------|
| `ingest.example.com` | TLS only, **no** Access List | SDK DSN |
| `bugbeat.example.com` | Access List | UI only |

Align `APP_PUBLIC_URL` / displayed DSNs with the ingest host.

## Uptime probes

The `probe` service requests only URLs stored on monitors. An authenticated admin sets them via the Twig UI (`MonitorService` validates `http://` / `https://` on create and update). There is no API to aim the probe at an arbitrary URL.

The probe does **not** re-validate on every tick (the URL is trusted once persisted). Compromise of the database or an admin account could still point probes elsewhere — same trust level as changing nginx upstreams.

RFC1918 and loopback targets are **allowed** on purpose (check your own LAN). This is not a hardened outbound SSRF firewall.

**Cloud metadata endpoints are always blocked**, even when private targets are allowed: `169.254.169.254` (AWS / GCP / Azure / OpenStack), `169.254.170.2` (ECS), `100.100.100.200` (Alibaba), `fd00:ec2::254` and `fd00:ec2::23` (AWS over IPv6), and the hostnames `metadata.google.internal` / `metadata.goog`. IPv4-mapped forms (`::ffff:169.254.169.254`) and hostnames that resolve to a blocked IP are caught too.

Redirects are followed **manually**, up to 10 hops, `http(s)` only, and every hop is checked against that block-list **before** the request is sent (Symfony's automatic redirects are disabled with `max_redirects => 0`). A redirect to a metadata endpoint is reported as `blocked:` and does not retry.

## Sensitive event data

Sentry payloads may contain PII, cookies, tokens. Limit dashboard viewers; split projects; retention is automatic (see README).

## Backups

Encrypted backups are your responsibility. Use `app:db:backup` (plain SQL via `pg_dump`) and copy dumps off the host; restrict permissions on `var/backups/`. The live database lives in the Compose Postgres volume — see [`README.md`](README.md#backups).
