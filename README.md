# InfluxDB Data Manager

A self-hosted administration tool for **InfluxDB OSS 2.x**. Browse and filter
time-series data, correct values safely, move or copy points, import/export
CSV/JSON and keep an audit trail – with authentication, roles and encrypted
credential storage.

Version 1.5.0 · PHP 8.3+ · SQLite · Bootstrap 5 · DataTables · Chart.js · Docker

> This tool can change and delete production data. Every mutation is shown as a
> server-side preview before it can be applied. Read
> [Data model and safety](#data-model-and-safety) before using it on real data.

## Features

- **Multiple InfluxDB connections** with name, URL, organization, token, a
  connection test, an active-connection selector and organization discovery.
  Tokens are encrypted with libsodium secretbox and are never sent to the
  browser or written to logs.
- **Explore** organizations, buckets, measurements, fields, tag keys, tag
  values and points. Filter by time range, measurement, field, tag key/value
  and exact value; limit the result to at most 5 000 rows.
- **DataTables** result grid with search, ordering, paging and row selection.
- **Chart.js** time series with multiple fields/tag sets, selectable bucket
  resolution (1 min – 1 day), normalisation for shape comparison and a
  before/after chart for value corrections.
- **Preview-first editing**: edit one field, bulk set/multiply/divide/add/
  subtract/convert, move timestamps, move measurements, copy points between
  buckets, delete whole points, import CSV/JSON. A preview contains counts,
  before/after values, destination identities, warnings and blocking errors.
  Previews are stored server-side, expire after 15 minutes and are single-use.
- **Task-oriented navigation**: the sidebar groups pages under Data,
  Measurements, Administration and Account, with a plain-language description
  under every entry. Each page opens with its purpose and a short explanation
  of how to use it. On small screens the same menu opens as a drawer.
- **Guarded measurement rebuild** (admin): copy one whole measurement into a
  staging measurement in the same bucket while converting one or **several
  fields** to chosen data types in the same job. An empty conversion list
  copies everything unchanged (a validated rename path). Data is processed in
  bounded time windows, validated by per-field counts and a SHA-256 checksum,
  then explicitly activated. The old measurement is only removed after a
  typed-name confirmation. Bucket and measurement are selected directly in
  the Measurement tools tab; a prior selection in Utforska is not needed.
- **Delete measurement** (admin): delete all points in one measurement with a
  typed-name confirmation and an explicit reminder to stop data collection
  first. If a writer keeps sending data, the measurement is recreated.
- **Swedish and English UI**: switch language from the navbar or sign-in page.
  The choice is stored per user and in a cookie; `APP_LANGUAGE` sets a server
  default and browser `Accept-Language` is used on first visit. Static pages,
  JavaScript messages, validation errors, operation warnings and the rebuild
  workflow are localised.
- **Correct InfluxDB point semantics**: a point is identified by measurement,
  tag set and timestamp. Editing a field overwrites only that field; deleting
  or moving a point covers every field of the point. Destination collisions
  are detected and block the preview.
- **CSV and JSON import/export** with explicit value types. Exports are streamed
  from InfluxDB to disk-backed temporary streams and capped by
  `EXPORT_MAX_ROWS` (default 100 000).
- **Backup and recovery**: passphrase-encrypted configuration backup/restore
  (users, connections/tokens, settings) and a consistent SQLite snapshot.
- **Security**: first-run administrator setup, Argon2id password hashes,
  database-backed sessions with hashed tokens, CSRF on every POST,
  strict CSP/security headers, prepared statements, viewer/editor/admin roles
  and login throttling.
- **Operations**: `/healthz.php` health endpoint, Docker healthcheck,
  multi-arch GHCR publishing, Unraid template and Synology DSM 7 instructions.
- **Automated tests**: unit tests, HTTP integration tests against a stateful
  mock InfluxDB, a real InfluxDB 2.7 acceptance suite and a Docker
  start/auth/persistence smoke test.

## Requirements

- PHP **8.3 or newer** with `curl`, `pdo_sqlite`, `sqlite3`, `sodium`,
  `mbstring` and `dom` extensions.
- A writable persistent data directory (SQLite database, key file).
- An InfluxDB **2.x** server and an API token that can list buckets and query,
  write and delete in the buckets you manage.

The Docker image contains all requirements. There is no Composer or npm build
step: the small PHP backend and the frontend are self-contained in the repo.
Frontend libraries (Bootstrap, Chart.js, jQuery, DataTables) are vendored under
`public/assets/vendor`; the UI makes no external CDN requests.

## Quick start with Docker Compose

```bash
cp .env.example .env
# Recommended: put a long random value in APP_KEY (openssl rand -base64 32).
# If left empty, the app generates storage/app.key with 0600 permissions.

docker compose up -d --build
```

Open <http://localhost:8092>. On first start the app shows a setup page. Create
the administrator account, then open **Anslutningar** and add your InfluxDB
URL, organization and API token. Test the connection and save.

The default data directory is `./storage` bind-mounted to
`/var/www/html/storage` inside the container. Its SQLite database stores users,
connections, sessions, previews, settings and the audit log. Delete the folder
and you lose the users/connections (data in InfluxDB is untouched).

### Try it with the optional development InfluxDB

```bash
docker compose --profile dev up -d --build
```

This additionally starts `influxdb:2.7` on port `8086` with the default
organization `homelab`, bucket `metrics` and the `DEV_INFLUX_TOKEN` from
`.env`. In the app, add a connection:

| Field | Value |
|---|---|
| Name | Local development |
| URL | `http://influxdb:8086` |
| Organization | `homelab` |
| API token | value of `DEV_INFLUX_TOKEN` in `.env` |

The developer bucket is disposable. Use `docker compose --profile dev down -v`
to remove its named volume.

### Docker image without Compose

Images are published to
`ghcr.io/tinywiz/influxdb-data-manager` for **linux/amd64** and **linux/arm64**.

```bash
docker run -d --name influxdb-data-manager --restart unless-stopped \
  -p 8092:80 \
  -v /srv/influxdb-data-manager:/var/www/html/storage \
  -e APP_KEY="$(openssl rand -base64 32)" \
  -e APP_TIMEZONE=Europe/Stockholm \
  ghcr.io/tinywiz/influxdb-data-manager:latest
```

Tags published by the workflow: `latest` (main / releases), `v1.5.0` (release
tag), `1.5.0`, `1.5`, plus branch and `sha-` tags. Use a pinned version tag for
reproducible deployments.

## Configuration

All settings are environment variables. `.env.example` documents the Compose
defaults.

| Variable | Default | Purpose |
|---|---|---|
| `APP_KEY` | generated file | Secret used to encrypt InfluxDB API tokens. If empty, `storage/app.key` is generated with `0600` permissions. **Changing it makes existing encrypted tokens unreadable.** Keep it out of git and back it up separately. |
| `APP_TIMEZONE` | `Europe/Stockholm` | Timezone for PHP date handling. Timestamps are transmitted and stored in UTC. |
| `APP_LANGUAGE` | browser preference | Initial UI language: `sv` or `en`. A signed-in user's saved choice, the `idm_locale` cookie and `?lang=sv|en` take precedence. Falls back to Swedish. |
| `TRUST_PROXY` | `false` | Trust `X-Forwarded-Proto` from a reverse proxy. Set `true` only when a trusted proxy overwrites that header; it is needed for `Secure` cookies behind TLS termination. |
| `APP_DATA_DIR` | `storage` / `/var/www/html/storage` | Persistent application data directory. |
| `SESSION_IDLE` | `43200` | Sliding session idle lifetime in seconds (absolute maximum is 7 days). |
| `COOKIE_PATH` | `/` | Cookie path. Change only if the app is served under a URL prefix. |
| `MAX_QUERY_RANGE_DAYS` | `366` | Maximum span of one data query/export. |
| `EXPORT_MAX_ROWS` | `100000` | Maximum rows per export (clamped to 1 000–500 000). |
| `INFLUX_TIMEOUT` | `30` | cURL timeout in seconds per InfluxDB request (3–300). |
| `EXPORT_TIMEOUT` | `120` | Timeout for large streaming export queries. |
| `MAX_RAW_QUERY_ROWS` | `100000` | Safety budget for field-count × row-limit when no field filter is selected. If exceeded, the API asks you to select a field or lower **Max rader**. |
| `MAX_RAW_EXPORT_ROWS` | `2000000` | Safety budget for field-count × export limit when exporting all fields. The exported file is still hard-capped at `EXPORT_MAX_ROWS`. |
| `INFLUX_URL`, `INFLUX_ORG`, `INFLUX_TOKEN` | empty | Optional **one-time** import of the pre-1.0 connection configuration on first start. Prefer the UI. |
| `APP_DISABLE_LEGACY_IMPORT` | `false` | Developer switch to disable the one-time legacy import. |

`APP_PORT`, `DEV_INFLUX_*` and `DEV_INFLUX_TOKEN` are read by the supplied
`docker-compose.yml` only.

When upgrading from the early preview, an existing `storage/config.json` (or
the old `INFLUX_*` environment variables) is imported once into an encrypted
connection row. `APP_KEY` can stay unchanged; the old plaintext config file is
deleted after a successful import. The old URL/org/token are then managed from
the UI.

## First run and roles

1. Start the app and open it in a browser.
2. The first visit shows **Skapa administratörskonto** while no users exist.
   Passwords must be at least 10 characters.
3. Add an InfluxDB connection as administrator (Anslutningar) and optionally
   test it first.
4. Create additional accounts under **Användare**.

Roles:

| Role | Read / export | Data edits, moves, copies, deletes, import | Connections, users, backups, audit |
|---|---|---|---|
| viewer | yes | no | no |
| editor | yes | yes | no |
| admin | yes | yes | yes |

Every user can change their own password under **Konto** and choose their own
active connection. Changing a password rotates the session and invalidates the
user's other sessions. Five failed logins for the same username + IP within
15 minutes pause further attempts for that pair.

Recovery from the host (or `docker exec -it influxdb-data-manager ...`):

```bash
php bin/admin.php list-users
php bin/admin.php reset-password admin
php bin/admin.php create-admin admin
php bin/admin.php clear-throttle admin
```

Passwords can be supplied as an argument or are generated and printed once.

### Language

The interface is available in **Swedish** (the source language) and **English**.
Use the **SV / EN** buttons in the top navigation bar or on the sign-in page.
The choice is stored in a one-year `idm_locale` cookie; when signed in it is
also saved in `user_settings`, so it follows the user to another browser after
login. `?lang=en` or `?lang=sv` can also be used to select a language directly.

Without a saved choice the app checks `APP_LANGUAGE` (`sv` or `en`) and then
the browser's `Accept-Language` header, falling back to Swedish. The
translation catalog is `src/locales/en.json`; Swedish source strings are the
translation keys. Translation covers server-rendered text, JavaScript labels
and confirmations, API validation errors, preview warnings and the migration
workflow. Log messages and audit action identifiers are intentionally not
translated. Raw measurement, field, tag and value data is never translated.

## Using the app

### Explore

Choose connection and organization (from the top bar), then bucket,
measurement, optional field, optional tag key/value pairs and exact value.
Set **Från** and **Till** (a range is always required) and **Max rader**.

- A query is validated and bounded: at most 366 days by default and at most
  5 000 rows per request. The response reports `has_more` when the limit was
  reached.
- **Sökfönster** controls the lookback used for measurement/field/tag metadata
  (24 h – 1 year). It does not change the data time range.
- Tag filter values are suggested from InfluxDB when a tag key is entered.
  Press **Hämta data** (or change the measurement) to run the query.
- The result grid is searched/sorted/paged in the browser. **Exportera CSV** and
  **Exportera JSON** export from the active server-side filter, not just the
  current page.
- **Diagram** shows numeric field values as separate series per field + tag
  set. Resolution averages values into the selected time bucket. Normalisation
  scales each series to 0–100 for comparing shapes. Up to 16 series are drawn;
  the note shows the total.

Viewers cannot select/edit/delete rows.

### Data model and safety

InfluxDB identifies a **point** by measurement, tag set and timestamp. Several
field values can share that identity.

- **Edit field** writes only the selected field value. Other fields of the same
  point stay untouched.
- **Delete** removes the whole point – all fields with the same measurement,
  tags and timestamp. InfluxDB's Delete API cannot delete an individual field.
  The preview lists every field that will disappear.
- **Move timestamp / measurement** and **Copy** resolve the complete current
  point on the server and carry all its field values. Moves write the new
  point(s) first and delete the originals only if all writes succeeded.
  Existing destination points cause blocking errors in the preview (no silent
  overwrite).
- **Delete** and move operations use the precise point time window and a
  measurement/tag predicate. Tag keys and values are quoted; injections are
  treated as data.
- **Type conflicts**: InfluxDB stores field types per field and shard. A
  conversion may be rejected if the type is already established in the
  shard. The preview warns; a rejected write is reported and is not followed by
  deletes. Changing a type where the shard permits it still works. To change
  the type of a field with existing history, use **Bygg om measurement…**
  under the admin tab **Mätningsverktyg**.
- **Partial failure**: a failed write is reported with the number of field
  values written. Do not assume success from the HTTP response alone – read the
  result message and reload the data. A consumed preview must be recreated.
- Selection limits: at most 5 000 selected field rows and at most 2 000
  distinct points per preview. Narrow the selection for larger operations.
- A preview expires after **15 minutes**, belongs to the user that created it
  and can be applied once. The applied plan is read from SQLite, not from
  client-supplied values.

### Bulk corrections

Select rows with the checkboxes, then use the toolbar:

- **Redigera värden** – set a value or apply arithmetic (`multiply`, `divide`,
  `add`, `subtract`) or change data type. Numeric operations require a numeric
  field type; integer/uint results must be whole numbers. Choose **Float** if
  decimals are allowed. Division by zero and invalid values are caught in the
  preview.
- **Ändra tid** – offset all selected points by an integer number of seconds or
  set the same absolute time. Timestamps are written with nanosecond
  precision.
- **Byt measurement** – move selected points to another measurement.
- **Kopiera** – copy complete points to a target bucket, optionally a new
  measurement and/or time offset. The source stays intact.
- **Radera** – delete all fields of every selected point.

The preview dialog shows counts, warnings/errors, a table of before/after
field values and a before/after chart for numeric value changes. Tick the
confirmation box, then **Tillämpa**.

### Rebuild measurement (field-type migration)

InfluxDB fixes a field's type per measurement and shard. An in-place type
conversion can therefore be rejected with `field type conflict`. For this
case, administrators have a guarded **Mätningsverktyg** tab with a **Bygg om
measurement…** shortcut in Utforska. It builds a fresh staging measurement in
the same bucket; other measurements in the bucket are not copied.

1. Open **Mätningsverktyg** and select the source bucket and measurement directly in
   the migration form. No selection in Utforska is required; connection and
   organization are chosen in the header. **Bygg om measurement…** in Utforska
   remains an optional shortcut that opens the same form.
2. Choose a new staging name (prefilled, must not exist), optionally add one
   or more **field conversions** (field → new type) and choose the time window
   used per step. Leaving the conversion list empty copies all fields
   unchanged; it is the recommended way to get back to an old measurement
   name. Before clicking **Starta staging-ombyggnad**, tick the reminder that
   data collection is stopped — the button is disabled until you do.
3. The job copies *all* fields, tags and timestamps to the staging measurement
   over time windows. Every chosen field is converted; all other fields keep
   their original type. Several conversions share one staging measurement and
   one validation pass. Start with the full measurement range shown in the job.
4. When copying is complete, the job validates the staging measurement against
   what was read from the source: rows per field, target type, time bounds and
   an order-independent SHA-256 checksum of every `time, field, type, value,
   tags` row. **Verified** means that this check passed.
5. **Använd staging** marks the job activated and selects the staging
   measurement in Utforska. Check the result there. The old measurement is
   still present.
6. **Ta bort gamla measurementen…** opens a confirmation where you must type
   the source measurement's exact name. It deletes the source measurement's
   data over the full supported timestamp range and marks the job **Klar**.
   **Ta bort staging** is available for failed or verified jobs that should be
   discarded.

The old measurement is never changed during copying or validation. A value
that cannot be converted (for example `offline` when changing string to
float) stops the job with a concrete field/time/value message and leaves the
source intact; the partially written staging measurement can be removed with
**Ta bort staging**. Job state, the field conversion map and per-field progress
are stored in the `rebuild_jobs` SQLite table (database schema v3). After a page reload or a
paused transfer, choose the job in the latest-jobs table and click
**Fortsätt jobbet**. Jobs are not part of the encrypted configuration backup;
restoring a configuration backup clears rebuild jobs.

Important boundaries:

- Stop producers and other writers against the measurement while a rebuild
  runs. The migration form requires confirming that data collection is stopped
  before a job can start. This is not a transaction or a snapshot: validation proves that
  staging matches the source rows that were read, but a write made after its
  time window has been copied is not detected and will be missing from
  staging. Writes made to the old measurement after verification are removed
  when you delete it. Pause writes until cutover is complete.
- A staging measurement is a **new name**. InfluxDB cannot rename or atomically
  swap a measurement, so dashboards, tasks and external clients must be
  pointed to it. If the old name must remain, plan a maintenance window and a
  later same-name re-import; do not expect an in-place rename.
- A job can convert up to 50 fields in one staging measurement; all chosen
  conversions are applied during the same copy and validated together. A field
  can appear only once in a job. The range is capped at 10 000 time windows;
  choose a larger window for extremely sparse/long ranges. If a step times out
  at your proxy, choose a smaller window and start a new job.
- The supported time range follows InfluxDB's nanosecond limits but is
  slightly narrower at the extreme lower and upper boundaries.
- The feature is admin-only because activating and deleting data are guarded
  by explicit, audited actions. The connection token still needs write and
  delete permission on the bucket (the same permission the normal edit
  features need).

### Delete measurement

Administrators can select a bucket and measurement in **Mätningsverktyg** and click
**Ta bort measurement…** (the same button in the Utforska toolbar uses its
current selection). The dialog shows the bucket and measurement name and
requires the exact measurement name plus a checked confirmation that data
collection has been stopped. Deletion uses the InfluxDB Delete API over the
full supported time range: every field, tag and point in that measurement is
removed. The audit log records `measurement.delete`.

This is irreversible and does not remove the bucket. InfluxDB measurements are
only data: if CumulusMX, Telegraf, Home Assistant or another writer is still
sending points with that measurement name, it is recreated immediately after
deletion. Stop the writer first, and use a new bucket if you cannot pause it.
The action returns an error when the measurement contains no data.

### Import and export formats

**Export JSON** is an array of typed rows:

```json
[
  {"time":"2026-01-15T10:00:00.000000000Z","measurement":"temperature",
   "field":"value","value":21.5,"type":"float","tags":{"host":"a","room":"kitchen"}}
]
```

**Export CSV** is UTF-8 (with BOM) with columns:

```csv
time,measurement,field,value,type,tags
2026-01-15T10:00:00.000000000Z,temperature,value,21.5,float,"{""host"":""a"",""room"":""kitchen""}"
```

`type` is one of `float`, `int`, `uint`, `bool`, `string`. Times are RFC3339
with timezone. Imports accept the same CSV shape; `type` may be omitted (it is
then inferred – explicit types are recommended). Extra CSV columns are tag
columns. JSON import also accepts point objects:

```json
[{"time":"2026-01-15T10:00:00Z","measurement":"temperature",
  "tags":{"host":"a"},"fields":{"value":{"value":21.5,"type":"float"}}}]
```

Import always requires a preview. It writes to the bucket chosen on the
Import page, skips whole-point deletes and overwrites only matching field
values. Limits: **5 MB**, **50 000 field rows**, 50 tags per point. Duplicate
field rows for the same point, unknown types, invalid values/times and bad
CSV row widths are rejected before anything is written.

Exports use a streaming Flux query into a disk-backed temporary stream and are
limited by `EXPORT_MAX_ROWS` (default 100 000). Narrow the time range/field for
a complete larger export; the UI does not mark a truncated export.

### Backup and restore

Administrators have a **Backup** tab:

- **Krypterad konfigurationsbackup** – downloads a JSON envelope encrypted with
  your passphrase (min 10 characters; Argon2id + libsodium secretbox). It
  contains users (including password hashes), connections with decrypted
  InfluxDB tokens, and per-user settings. No plaintext token is in the file.
  The passphrase is never stored. Keep it separate from the backup.
- **Återställ konfiguration** – uploads the encrypted backup and passphrase,
  validates the schema version and replaces users, connections and settings.
  Current sessions are invalidated; log in again with an account from the
  backup.
- **SQLite-databasbackup** – a consistent `VACUUM INTO` snapshot. It contains
  password hashes and tokens encrypted with the current `APP_KEY` (no plaintext
  tokens). Keep it private and keep the `APP_KEY`/`storage/app.key` safe: a
  snapshot cannot decrypt tokens without the same key.

To restore a SQLite snapshot manually: stop the app, keep a copy of the current
database, remove `app.sqlite-wal` and `app.sqlite-shm`, replace `app.sqlite`
with the snapshot (owner `www-data` in Docker), then start the app again. The
passphrase-encrypted configuration backup is the supported in-app restore
route.

The configuration backup does **not** contain time-series data. Use InfluxDB's
own backup tools for measurement data.

### Audit trail

Admins can view the latest 150 events under **Aktivitet**. Login attempts,
setup, connection changes, previews, applied data changes, exports and backups
are recorded (action, user, timestamp, IP and non-secret structured details).
Passwords and API tokens are never written there. The audit table is not
automatically pruned.

## Security and reverse proxy

See [SECURITY.md](SECURITY.md) for the vulnerability reporting process and the
full deployment checklist.

- Run the app over HTTPS if it is reachable beyond a trusted LAN. It is an
  administration tool and has no public registration.
- Put a TLS-terminating reverse proxy in front and set `TRUST_PROXY=true` only
  if it overwrites `X-Forwarded-Proto`. Example nginx location:

  ```nginx
  location / {
      proxy_pass http://127.0.0.1:8092;
      proxy_set_header Host $host;
      proxy_set_header X-Forwarded-Proto $scheme;
      proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
      proxy_read_timeout 180s;   # large exports
  }
  ```

- If serving under a sub-path, set `COOKIE_PATH` to that path. Application
  links are relative and do not need URL rewriting.
- Do not expose the raw app port publicly. The built-in protections are
  authentication, CSRF, CSP, role checks and validation; they do not replace
  network controls or an authenticated proxy.
- `APP_KEY`: keep it in a secrets manager/environment. Without it, the app
  generates `storage/app.key` with `0600` permissions inside the data volume –
  persist and back up that file. Changing the key makes saved tokens
  undecryptable. Backups use their own passphrase.
- Set `chmod 770`/ownership appropriately for the data directory. In Docker,
  Apache worker processes run as `www-data`; the master runs as root only to
  bind port 80 and drop privileges. The application never exposes the data
  directory through the web server (`public/` is the only document root).

### InfluxDB token

Create a separate InfluxDB API token scoped to the organizations/buckets you
manage. The app uses `GET /api/v2/buckets`, `GET /api/v2/orgs`, Flux queries
and the write/delete APIs. A read-only token supports browsing/export only;
editing needs write/delete permission. Test the connection from **Anslutningar**
(or use `connections.test` in the API).

The connection test checks `/health` and a bucket-list request with your token
and organization. Errors are shown with HTTP status and InfluxDB's message but
never the token.

## Unraid Community Applications

The template is [unraid/influxdb-data-manager.xml](unraid/influxdb-data-manager.xml)
and is referenced by its raw URL:

```text
https://raw.githubusercontent.com/tinywiz/influxdb-data-manager/main/unraid/influxdb-data-manager.xml
```

Installation:

1. In Unraid, open **Docker → Add Container**, paste the template URL (or use
   Community Applications when the template is listed).
2. Set the host port (default `8092`) and appdata path (default
   `/mnt/user/appdata/influxdb-data-manager`). The path maps to
   `/var/www/html/storage`; do not point it at `/tmp`.
3. Set a strong `APP_KEY` or leave it empty to auto-generate the key in
   appdata. Set `APP_TIMEZONE` and, only behind a trusted TLS proxy,
   `TRUST_PROXY=true`.
4. Apply/start, open `http://[IP]:8092/`, create the admin account and add the
   InfluxDB connection.

The template also exposes optional **Legacy** `INFLUX_URL`/`INFLUX_ORG`/
`INFLUX_TOKEN` variables. They are imported only once when the database has no
connections, then managed in the UI; leave them blank for a clean install.
Back up the entire appdata folder (SQLite plus key file) and the passphrase for
encrypted configuration backups.

## Synology DSM 7

### Option A – Container Manager (recommended)

1. Download the image `ghcr.io/tinywiz/influxdb-data-manager:latest` (or a
   pinned version tag) under **Container Manager → Registry**.
2. Create the container with port mapping `8092→80`.
3. Mount a persistent folder, e.g.
   `/volume1/docker/influxdb-data-manager` → `/var/www/html/storage`.
4. Add environment variables `APP_KEY`, `APP_TIMEZONE`, optional
   `TRUST_PROXY`. Leave `APP_KEY` empty if you prefer the app to generate
   `app.key` inside the mounted folder.
5. Start and open `http://synology-ip:8092/`, then finish setup in the UI.

You can also use **Project** with this repository's `docker-compose.yml` (adjust
the bind path to a shared folder) if your DSM version offers Compose projects.

### Option B – Web Station

Web Station is suitable when you prefer the DSM web server instead of Docker:

1. Enable a PHP **8.3** or newer profile in **Web Station → PHP Settings** and
   enable the `curl`, `pdo_sqlite`, `sqlite3`, `sodium`, `mbstring` and `dom`
   extensions (most are enabled in the stock profile).
2. Copy the repository to a shared web folder, e.g.
   `/volume1/web/influxdb-data-manager`.
3. Create a Web Station **Web Service Portal / Virtual Host** with its document
   root set to `.../influxdb-data-manager/public`. Do **not** use the repository
   root as document root. No rewrite rules are required; `.htaccess` is
   optional (the app sets its own headers from PHP and uses relative URLs).
4. Make `storage/` writable by the Web Station HTTP user (`http` on DSM), for
   example `chown -R http:http /volume1/web/influxdb-data-manager/storage`.
   The app creates `app.sqlite` and, if needed, `app.key` there.
5. Add `APP_KEY` and other variables through a PHP profile `env` entry or your
   proxy configuration. If you cannot set environment variables, leaving
   `APP_KEY` empty makes the app generate the key file in `storage/`.
6. Enable HTTPS in Web Station / DSM, or place the DSM reverse proxy in front
   and set `TRUST_PROXY=true` when TLS is terminated there.
7. Open the virtual host and complete first-run setup.

The app is standard PHP and requires no Apache-only functionality. Synology's
directory-listing defaults should be kept off; `.htaccess` is ignored by nginx,
but the only web-accessible directory is `public/` and directory listing is
disabled in the shipped Apache configuration/Docker image.

## Development

No build step or dependency manager is needed.

```bash
php -v                              # 8.3+
php tests/unit.php                  # helpers, parser, crypto, DB/auth, value logic
php tests/integration.php           # real HTTP API + stateful mock InfluxDB
node --check public/assets/app.js   # frontend syntax
```

`tests/integration.php` starts PHP's built-in servers on loopback and exercises
setup/login, CSRF, roles, connection encryption, metadata, bounded queries,
previews, writes, moves, copy, delete, import/export, backup/restore and
password changes, plus the guarded measurement rebuild lifecycle. It has no
external network dependency.

Real InfluxDB acceptance test (requires a running InfluxDB 2.x with an
all-access test token; it creates uniquely named buckets and removes them):

```bash
INFLUX_TEST_URL=http://127.0.0.1:8086 \
INFLUX_TEST_TOKEN=... INFLUX_TEST_ORG=test-org \
php tests/real-influx.php
```

CI runs this against an `influxdb:2.7` service, then builds the image,
recreates a container on the same volume and verifies setup/session persistence
(`tests/docker-smoke.sh`). The GitHub Actions workflow is
[.github/workflows/docker-publish.yml](.github/workflows/docker-publish.yml).
Actions are pinned to commit SHAs; only the publish job has `packages: write`.

Repository layout:

| Path | Purpose |
|---|---|
| `public/index.php` | Server-rendered login/setup and app shell entry point |
| `public/api.php` | JSON API router (`?action=…`) |
| `public/healthz.php` | Unauthenticated health check (no secrets) |
| `templates/` | PHP HTML templates for auth and the app |
| `src/` | Auth, database, crypto, Influx client, Flux CSV parser, query service, preview/operation engine, imports, backups, i18n and `src/locales/en.json` |
| `public/assets/` | App JS/CSS, vendored frontend libraries, icon |
| `tests/` | Unit, mock integration, real-Influx suite, fixture, Docker smoke script |
| `docker/` | PHP/Apache config and entrypoint used by the image |
| `unraid/` | Unraid container template |
| `bin/admin.php` | CLI recovery and user administration |

### Data flow in one paragraph

`bootstrap.php` loads the encrypted-capable data directory and SQLite schema.
`Auth` creates/loads a hashed DB session and CSRF token. API requests validate
method, role, JSON and CSRF, then use `InfluxClient` (cURL, timeouts, error
mapping) with Flux built only through quoted, validated values. Mutations build
a plan in `OperationService`, store it in `previews`, return a trimmed view,
and `preview.apply` consumes it and writes via line protocol before its
deletes. Exports stream a Flux CSV response into a temporary stream and parse
it through `FluxCsv`. All state lives in SQLite via PDO prepared statements.

## Troubleshooting

| Symptom | Likely cause / fix |
|---|---|
| "Kunde inte dekryptera API-token" | `APP_KEY` changed or the wrong `app.key` after restoring a volume. Restore the original key, or re-enter the token in Anslutningar. |
| Login says too many attempts | Wait 15 minutes or run `php bin/admin.php clear-throttle <username>`. |
| InfluxDB HTTP 401/403 | Wrong token or organization; token needs bucket list plus read/write/delete permissions. Use **Testa anslutning**. |
| HTTP 404 / organization error | The chosen organization name/ID does not exist for this connection. Pick it from the organization selector or correct it under Anslutningar. |
| "Tidsintervallet är för stort" | Narrow the range or increase `MAX_QUERY_RANGE_DAYS`. |
| "Fler rader finns" | Increase **Max rader** (max 5 000) or narrow the range/field. |
| "field type conflict" | InfluxDB has an established field type in that shard. Keep the current type or use **Bygg om measurement…** under **Mätningsverktyg** to build a typed staging measurement, validate it and switch over. |
| Preview says errors | Resolve collisions/validation errors (`apply_allowed=false`); start a new preview after refreshing the data. |
| Session expires immediately; login loops behind HTTPS | Set `TRUST_PROXY=true` behind a TLS proxy that sets `X-Forwarded-Proto`; otherwise cookies are not marked Secure/Strict headers are not applied. |
| App can't write storage | Ensure the data directory is writable by `www-data` (Docker) / `http` (Synology Web Station). |
| Healthcheck failing | Open `/healthz.php`. It returns 500 if the data directory/SQLite is not accessible. Check container logs. |
| Large export ends early | It hit `EXPORT_MAX_ROWS` (documented cap, not marked in the file). Narrow the filter or raise the limit. |
| Docker logs | `docker logs <container>`; PHP errors go to stderr, Apache access/error logs to the container log. |
| Forgot admin password | On the host/container: `php bin/admin.php reset-password admin`. |

## Known limitations

- InfluxDB Delete API removes whole points, not individual fields.
- In-place field type conversion is subject to InfluxDB shard type rules. A
  **Mätningsverktyg** rebuild solves that by creating a staging measurement, but it
  cannot rename or atomically swap a measurement and must be run with writers
  paused.
- A rebuild can convert several fields per job, copies a whole measurement,
  and uses a new measurement name. Jobs themselves are not included in configuration
  backups.
- Measurement deletion removes all points in one measurement; there is no
  partial measurement delete. An active writer recreates the measurement on
  its next write.
- Configuration backups exclude time-series data; use native InfluxDB backup.
- The SQLite snapshot must be restored manually (the encrypted configuration
  backup has in-app restore).
- Import limits are 5 MB / 50 000 field rows per operation.
- Previews are single-use and expire after 15 minutes. A preview containing
  blocking errors is consumed if an apply is attempted (returning HTTP 422), so
  create a new preview after fixing the selection.
- No OIDC/LDAP, 2FA, scheduled reports, or automatic audit-log retention.
- The frontend has a Playwright/Edge smoke check during development, but CI
  covers the HTTP API, PHP logic and Docker start/restart; a full cross-browser
  UI suite is not included.
- InfluxDB 1.x and InfluxDB 3 are not supported.

## Version history

See [CHANGELOG.md](CHANGELOG.md). **1.5.0** redesigns the application shell
around a described, task-oriented menu and guided pages. 1.4.0 moved bucket
and measurement selection into the Mätningsverktyg form. 1.3.0 added
multi-field conversions in one rebuild job, a guarded delete-measurement
action and the data-collection reminder. 1.2.0 added English localization;
1.1.0 added guarded measurement rebuilds for field-type migration; 1.0.0 was
the first stable release.

## License

MIT — see [LICENSE](LICENSE). Frontend dependencies and their licenses are
listed in [docs/THIRD_PARTY.md](docs/THIRD_PARTY.md).
