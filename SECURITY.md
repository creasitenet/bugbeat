# Security

Single-tenant, self-hosted deployment. This is a threat model, not a
penetration-test report.

## Reporting

Report vulnerabilities privately through GitHub Security Advisories. Do not open
a public issue for an undisclosed vulnerability.

## Assets

| Asset | Access | Risk |
|---|---|---|
| Dashboard and payloads | Symfony session | May contain PII or credentials |
| Ingest `/api/{slug}/envelope/` | DSN key | Write-only public endpoint |
| DSN `public_key` | App config | Bearer secret; rotate if leaked |
| PostgreSQL volume/dumps | Host | Full data dump |
| Telegram token | Instance admin | Can post to your chat |

## Production checklist

- [ ] `APP_SECRET` is random and 32+ chars.
- [ ] `POSTGRES_PASSWORD` is set and strong.
- [ ] The app port stays on `127.0.0.1`; TLS is terminated by a proxy.
- [ ] `TRUSTED_PROXIES` matches the proxy IP/CIDR.
- [ ] No database admin UI is exposed.
- [ ] Backups are encrypted or stored on encrypted media.
- [ ] `composer audit --no-dev` is clean.
- [ ] Proxy body limits are enabled; `/healthz` is not widely exposed.

## Default access model

| Route | Auth |
|---|---|
| `POST /api/{slug}/envelope/` | DSN key (`X-Sentry-Auth`) |
| `/healthz` | none |
| Dashboard | Symfony session |

**Proxy warning:** do not put an Access List on the same hostname that serves the
DSN. Sentry SDKs do not send proxy credentials, so ingest would be blocked.

## DSN is public by design

Sentry-compatible ingest must accept requests authenticated only by
`sentry_key`. Mitigations:

- one project per environment; disable unused projects;
- avoid exposing server DSNs in public browser bundles;
- ingest rate limits and body limits;
- payload scrubbing (`BUGBEAT_SCRUB_SENSITIVE=1`);
- rotate the DSN key if it leaks.

## Headers and TLS

`SecurityHeadersSubscriber` sets CSP, HSTS when the public URL is HTTPS,
`X-Frame-Options: DENY`, `nosniff`, referrer/permissions policies, and
`no-store` on authenticated pages. Keep the app behind TLS and set
`APP_PUBLIC_URL` to the real HTTPS URL.

## Local accounts

- First admin: `app:owner:create`.
- Password reset: `app:user:password` (CLI only, minimum 12 characters).
- A password reset invalidates existing sessions.

## Uptime probes and SSRF

Probe URLs are admin-supplied and validated on create/update. The probe does not
re-validate every tick; database or admin compromise can redirect checks. That is
the same trust level as changing a reverse-proxy upstream.

RFC1918 and loopback targets are allowed for homelab use. Cloud metadata
endpoints are always blocked. Redirects are followed manually up to 10 hops and
every hop is checked before the request is sent.

## Backups

`app:db:backup` writes plain SQL with mode `0600`. Encrypt dumps or store them on
encrypted media, and copy them off the host.
