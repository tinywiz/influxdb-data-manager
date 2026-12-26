# Changelog

All notable changes to InfluxDB Data Manager are documented here. The project
follows [Semantic Versioning](https://semver.org/).

## [1.0.0] – 2026-12-26

The first production-oriented release. It replaces the unauthenticated early
preview with a hardened, installable and testable administration tool.

### Added

- Multi-user login with Argon2id password hashing, database-backed sessions
  (hashed opaque tokens), sliding expiry, logout and login throttling.
- Roles: `viewer` (read/export), `editor` (data changes and imports) and `admin`
  (connections, users, backups, audit log).
- CSRF tokens for every state-changing API request, security headers including
  a strict Content-Security-Policy, prepared SQLite statements and output
  escaping.
- Multiple InfluxDB connections per installation with URL/organization/token
  configuration, a connection test, active-connection selection and an
  organization selector populated from InfluxDB.
- API tokens encrypted at rest with libsodium secretbox using `APP_KEY` (or an
  automatically generated `storage/app.key` with `0600` permissions). Tokens
  are never returned to the browser or written to the audit log.
- One-time migration of the pre-1.0 `storage/config.json` and `INFLUX_*`
  environment variables into an encrypted connection.
- Data explorer with bucket, measurement, field, tag key/value, exact value,
  time range, metadata lookback and maximum-row filters.
- Bounded Flux queries with per-field grouping and a globally applied row
  limit, strict validation of every interpolated value, a configurable maximum
  time range and no unbounded default query.
- DataTables-backed result table with search, sorting, paging, client-side
  selection and bulk actions; loading overlay and clear error toasts.
- Chart.js time-series chart with multiple fields/tag sets, selectable
  resolution, per-series normalisation and a before/after chart in previews.
- Server-side, single-use, expiring previews for every mutation. The browser
  never sends trusted before/after values.
- Field value editor and bulk arithmetic/type operations: set, multiply,
  divide, add, subtract, convert type, with validation and no division by zero.
- Move timestamps (offset or set), move measurement, copy points between
  buckets (with optional measurement/time shift) and whole-point deletion.
- Collision detection for moves/copies; move operations write first and delete
  originals only after the write succeeded.
- Correct point-identity handling: deletes and moves cover every field of the
  affected InfluxDB point; field edits leave sibling fields untouched.
- CSV and JSON import with validation, duplicate-field detection, typed values,
  preview counts and a 5 MB / 50 000-field safety limit.
- Streaming CSV and JSON export from the active filters, capped by
  `EXPORT_MAX_ROWS`, with typed values and tag data.
- Passphrase-encrypted configuration backup (Argon2id + secretbox) containing
  users, connections/tokens and user settings, plus restore with schema
  validation and session invalidation.
- Consistent SQLite snapshot download via `VACUUM INTO`.
- Audit log for login, connection, user, preview, data-change, export and
  backup events; admin-only activity view.
- CLI recovery helper (`bin/admin.php`).
- Complete Docker packaging: PHP 8.3 Apache, non-root Apache workers,
  persistent `/var/www/html/storage`, health endpoint/healthcheck, security
  headers, upload limits, entrypoint ownership handling, optional local
  development InfluxDB profile and multi-arch GitHub Container Registry build.
- GitHub Actions: PHP lint, JS syntax check, unit tests, mock-Influx
  integration tests, real InfluxDB 2.7 acceptance tests, Docker
  start/persistence smoke test, multi-platform build and release/push
  publishing with SHA-pinned actions and minimal permissions.
- Updated Unraid Community Applications template and Synology DSM 7 / Web
  Station documentation.
- Automated tests: 13 unit cases, 20 HTTP integration cases with a stateful
  mock InfluxDB API, 7 real-Influx acceptance cases and a Docker smoke script.

### Fixed / changed

- Fixed the pre-1.0 unauthenticated data-manager endpoints and plaintext token
  storage.
- Reworked Flux query construction to use proper string quoting and allowed
  values only; tags and measurements can no longer inject Flux.
- Fixed repeated Flux CSV table headers being parsed as data rows.
- Query results now use #datatype annotations requested through the query
  dialect, so integer, unsigned integer, float, boolean and string values are
  preserved instead of guessed from text.
- The row limit is now a true global limit (merged per-field results sorted in
  PHP) rather than a per-series Flux limit.
- Fails clearly for mixed-type `group()` schema collisions by grouping per
  field.
- Field filter is now requested per measurement; metadata lookback is
  selectable.
- Writes, deletes and imports report structured success/partial-failure
  information; destructive operations never rely on a browser-side count.
- Added CSRF, validation, HTTP 401/403 semantics and consistent JSON errors.
- README, `.env.example`, Docker Compose, `.dockerignore`, `.htaccess` and the
  Unraid template now match the implementation.

### Known limitations

- InfluxDB cannot delete an individual field. Deleting a point removes all its
  fields, and the UI states this before applying.
- Field data types are established per field and shard by InfluxDB. Changing a
  type in place can be rejected by InfluxDB (the preview warns about this and
  the failed write is reported without pretending success).
- Configuration backups do not include measurement data. Keep native InfluxDB
  backups for time-series data.
- The encrypted settings backup depends on its passphrase; the SQLite snapshot
  depends on the `APP_KEY` that encrypted its tokens. Store them separately.
- No OIDC/LDAP/2FA; use an authenticated reverse proxy for additional access
  control.
- InfluxDB 1.x, InfluxDB 3 and InfluxDB Cloud-specific APIs are not targeted.
- Browser UI has no full automated browser test in CI; the HTTP API, core PHP
  logic and real Docker start/restart are covered by automated tests.

[1.0.0]: https://github.com/tinywiz/influxdb-data-manager/releases/tag/v1.0.0
