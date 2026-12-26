# Changelog

All notable changes to InfluxDB Data Manager are documented here. The project
follows [Semantic Versioning](https://semver.org/).

## [1.5.0] – 2026-12-26

### Changed

- **New application shell and task navigation.** The flat tab strip is replaced
  by a grouped sidebar: Data, Measurements, Administration and Account. Every
  menu entry has a one-line description, the active page is highlighted and
  marked with `aria-current`, and the menu becomes an off-canvas drawer with
  close button/backdrop/Escape handling on small screens.
- **Every page explains itself.** Each area now starts with a category label,
  a clear page title and a short lead describing what the page is for and how
  it is used. The top bar shows visible labels for the active connection and
  organization, with language, theme and session controls grouped separately.
- **Measurement tools is now a numbered workflow.** The old dense form is
  split into *1 Välj källa*, *2 Konfigurera jobbet* and *3 Kontrollera innan
  du startar*, with step descriptions, a focused safety reminder, an empty-job
  state, a four-step job tracker (kopiera, validera, verifierad, aktiverad), a
  history section and a separate danger zone for deleting a measurement.
  The admin page name is **Mätningsverktyg** / **Measurement tools**.
- **Import chooses its own bucket.** The import form now has a bucket
  selector and target hint, so importing no longer requires changing the
  bucket in Utforska first. Explore's "Metadata" selector is renamed
  "Sökfönster" and its help text explains that it only controls which
  measurements and fields are listed.
- **Clearer controls.** New helper copy explains preview-before-write,
  destructive actions, import targets and the search window. Added skip link
  and visible focus styles.

### Technical

- Refactored bucket switching into a shared helper for Utforska, Import and
  Measurement tools. No API or database schema changes from 1.4.0.
- Browser smoke coverage checks the new navigation labels, Import bucket
  chooser, responsive sidebar toggle and all previous migration flows.

## [1.4.0] – 2026-12-26

### Added

- The **Migrering** tab is now self-contained: bucket and measurement are
  selected with dedicated dropdowns inside the migration form, with source
  fields loaded from that selection. Selecting a measurement in **Utforska**
  first is no longer required. Connection and organization remain in the
  global header; the Utforska **Bygg om measurement…** shortcut still opens
  the form with the current selection preselected.
- A **Ta bort measurement…** button is also available inside Migrering, using
  the selected source directly. It opens the same guarded confirmation that
  requires the exact name and the stopped-data-collection checkbox.
- Changing the bucket inside Migrering reloads its measurement list; changing
  the measurement reloads the field suggestions for the conversions.

### Notes

- No schema or API change beyond 1.3.0; `rebuild_jobs` stays schema v3.
- Browser smoke tests confirm the full migration, multi-field conversion,
  delete-measurement and reminder flow without any selection in Utforska.

## [1.3.0] – 2026-12-26

### Added

- **Multiple field conversions in one rebuild job.** The Migrering form now
  lets an administrator add several `field → data type` rows. All conversions
  share the same staging measurement, time windows, validation and activation
  step. Up to 50 fields are supported per job; duplicate fields are rejected.
  The job view/list shows all configured conversions.
- **Pure-copy rebuild / validated rename path.** Leaving the conversion list
  empty copies all fields unchanged (still validated and activated
  explicitly). This makes moving staged data back to an old measurement name
  possible without another single-field conversion.
- **Guarded Delete measurement** for administrators: an Utforska toolbar
  action opens a confirmation dialog showing bucket/measurement and requiring
  the exact measurement name plus an explicit “I have stopped data
  collection” checkbox. The new `measurement.delete` API deletes all points
  with the full-range InfluxDB Delete API, rejects missing measurements with
  404 and writes a `measurement.delete` audit entry.
- **Stop-data-collection reminder** in the migration form: a prominent warning
  and a required checkbox, with the Start button disabled until confirmed
  (and a confirmation dialog mentioning data collection). This reduces the
  chance that active writers recreate the old measurement or corrupt the
  cutover.
- Database schema v3 adds a `field_map` JSON map to `rebuild_jobs`; v1/v2
  databases migrate automatically and previous single-field jobs are converted
  to one-entry maps. Configuration backups from schema v1–v3 remain restorable.

### Tests

- Unit, mock HTTP integration and real InfluxDB coverage for multi-field
  conversions, pure-copy renames, delete measurement confirmation/removal and
  schema v2→v3 migration. English and Swedish browser smoke tests cover the
  new form, confirmation reminder and delete dialog.

## [1.2.0] – 2026-12-26

### Added

- Full **English localisation** alongside the Swedish source interface.
  Language links (`SV` / `EN`) live in the navbar and on the sign-in/setup
  page. The choice is stored in a one-year `idm_locale` cookie and, for signed
  in users, in `user_settings`; `?lang=sv|en` selects a language directly.
- The i18n layer translates server-rendered pages (including attributes),
  JavaScript labels, confirmations and validation messages, API errors,
  operation/preview warnings and the rebuild workflow. Raw measurement, field,
  tag and value data is never translated; code examples and audit action
  identifiers remain untouched.
- `APP_LANGUAGE` (`sv` or `en`) sets the initial server default, and the
  browser `Accept-Language` header is honoured when no choice is saved.
  Precedence: URL language → signed-in user setting → cookie → server
  default → browser language → Swedish.
- `src/locales/en.json` translation catalog with English text for the UI and
  server messages. New unit and HTTP integration coverage checks the language
  switch, translated pages/attributes, API/preview messages and the persisted
  user preference. The Docker Compose, `.env.example` and Unraid templates
  expose `APP_LANGUAGE`.

### Notes

- The database schema stays at v2; no migration is required from 1.1.0.
- With no saved choice, `APP_LANGUAGE` is checked first and then the browser
  `Accept-Language`; Swedish is the fallback. The first request may therefore
  select English for an English browser, while an existing saved preference
  always wins.

## [1.1.0] – 2026-12-26

### Added

- Admin **Migrering** view and an Utforska shortcut **Bygg om measurement…**.
  The workflow copies one whole measurement into a staging measurement in the
  same bucket — all fields, tags and timestamps — while converting one chosen
  field to `float`, `int`, `uint`, `bool` or `string`.
- Windowed, resumable rebuild jobs persisted in the new `rebuild_jobs` SQLite
  table (database schema v2; existing v1 databases migrate automatically).
  Copying and validation are performed one bounded time window per request; a
  latest-jobs table lets an administrator resume after closing the page.
- Server-side validation before cutover: per-field source/staging row counts,
  target field type, source/staging time bounds and an order-independent
  SHA-256 checksum over every `time, field, type, value, tags` row. A
  conversion error or any mismatch blocks activation and reports details.
- Explicit guarded cutover: **Använd staging** activates the verified
  measurement and selects it in Utforska; **Ta bort gamla measurementen…**
  requires typing the source measurement name exactly and uses the InfluxDB
  Delete API over the full supported timestamp range. The old measurement is
  untouched until that step. Failed or verified staging measurements can be
  removed with **Ta bort staging**.
- Audit events for rebuild start, copy completion, verification, activation,
  failed jobs and staging/source deletion. Configuration backup restore accepts
  schema v1 backups and clears rebuild jobs; jobs are not exported in backups.
- Integration, unit and real-Influx coverage for the rebuild lifecycle,
  conversion failure, activation guard and old-measurement cleanup.

### Notes

- Field types remain per measurement/shard in InfluxDB. The staging
  measurement starts with a fresh type map; other bucket measurements are not
  copied.
- Rebuild is not a snapshot: writers should be paused while it runs. There is
  no atomic rename/swap, so a staging measurement requires clients to point to
  its new name; one job converts one field and covers up to 10 000 windows.
- In-place previews and conversions remain the default for ordinary edits.
  Use the rebuild workflow for field-type conflicts and similar schema changes.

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

[1.5.0]: https://github.com/tinywiz/influxdb-data-manager/releases/tag/v1.5.0
[1.4.0]: https://github.com/tinywiz/influxdb-data-manager/releases/tag/v1.4.0
[1.3.0]: https://github.com/tinywiz/influxdb-data-manager/releases/tag/v1.3.0
[1.2.0]: https://github.com/tinywiz/influxdb-data-manager/releases/tag/v1.2.0
[1.1.0]: https://github.com/tinywiz/influxdb-data-manager/releases/tag/v1.1.0
[1.0.0]: https://github.com/tinywiz/influxdb-data-manager/releases/tag/v1.0.0
