# Security policy

## Supported versions

Only the latest 1.x release receives security fixes.

## Reporting a vulnerability

Please report security issues privately through
[GitHub Security Advisories](https://github.com/tinywiz/influxdb-data-manager/security/advisories/new).
Do not open a public issue with exploit details, tokens or production data.
Include the affected version, a minimal reproduction and the impact.

## Deployment checklist

- Run only over HTTPS when the UI is reachable outside a trusted LAN. Terminate
  TLS at a reverse proxy and set `TRUST_PROXY=true` **only** when that proxy
  overwrites `X-Forwarded-Proto` and strips untrusted forwarding headers.
- Set a unique `APP_KEY` and keep it (or `storage/app.key`) out of backups and
  git. Changing it makes stored InfluxDB tokens undecryptable.
- Use a dedicated InfluxDB token with only the required bucket/organization
  permissions. The app needs bucket listing plus query/write/delete access.
- Restrict network access to the app port; it is an administration tool.
- Back up SQLite and the encrypted configuration backup to a restricted
  location. Both are sensitive: the SQLite file contains password hashes and
  encrypted tokens; the encrypted export requires its passphrase.
- Review the audit log, keep the host and PHP patched, and remove accounts that
  are no longer needed.
- The first account is created by the unauthenticated setup screen only while
  no users exist. Complete first-run setup before exposing the app.

## Built-in protections in 1.0

- Argon2id password hashing (bcrypt fallback if Argon2id is unavailable),
  password length limits and login throttling per username + IP.
- 256-bit session tokens; only their SHA-256 hash is stored in SQLite. Cookies
  are HttpOnly, SameSite=Lax and Secure over HTTPS. Sessions have an idle and an
  absolute lifetime.
- Per-session CSRF token required on every POST; constant-time comparison.
- Viewer/editor/admin role checks on the server for every endpoint.
- InfluxDB tokens encrypted at rest with libsodium secretbox; never included in
  API responses, HTML or audit details.
- Strict Content-Security-Policy, X-Content-Type-Options, X-Frame-Options,
  Referrer-Policy and Permissions-Policy.
- Prepared statements for all SQLite access, strict input validation, escaped
  output and quoted Flux/line-protocol values.
- Server-side preview plans with ownership, 15-minute expiry and single use.
- Bounded queries, maximum time range, row limits and streaming exports.
- No PHP `unserialize`, no dynamic includes, no shell execution in request
  paths.

## Out of scope

Denial of service from an authenticated administrator, an already compromised
host, InfluxDB's own security, and exposure through an intentionally insecure
reverse proxy are out of scope for this application's guarantees.
