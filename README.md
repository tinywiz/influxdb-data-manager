# InfluxDB Data Manager

A PHP web application for browsing and editing InfluxDB OSS 2.x data. Intended for Unraid and Synology.

> **Early preview — not production-ready.** This version has no built-in authentication. Run only on a trusted LAN or behind an authenticated reverse proxy. Never expose it directly to the internet.

## Features

- Connect to InfluxDB 2.x using its HTTP API.
- List buckets, measurements and field keys.
- Query datapoints over a selected time range.
- Write a field value to an existing point, create a point and delete a whole point.
- Export displayed results as JSON.

## Important data limitations

InfluxDB identifies a point by measurement, tag set and timestamp. The Delete API removes matching points, not an individual field. Deleting a point can therefore remove all fields belonging to it. Writes can fail when a field type conflicts with an existing shard schema. Test against a disposable bucket and make a backup before editing production data.

## Docker / GHCR

The GitHub Actions workflow builds multi-platform images for `linux/amd64` and `linux/arm64` and publishes to `ghcr.io/tinywiz/influxdb-data-manager` on pushes to `main` and version tags. After the first successful workflow, make the GHCR package public in GitHub Packages if anonymous pulls are desired.

## Unraid

Template: `unraid/influxdb-data-manager.xml`.

- Image: `ghcr.io/tinywiz/influxdb-data-manager:latest`
- Container port: `80`, host port: `8092`
- Persistent storage: `/mnt/user/appdata/influxdb-data-manager` -> `/var/www/html/storage`
- `INFLUX_URL`: default `http://192.168.1.4:8086`
- `INFLUX_ORG`: InfluxDB organization
- `INFLUX_TOKEN`: token with minimum required bucket permissions
- `APP_TIMEZONE`: `Europe/Stockholm`

Community Applications submission is intentionally deferred until authentication, security review and data-operation tests are complete.

## Local build

Copy `.env.example` to `.env`, configure connection settings and run `docker compose up -d --build`.

## Security work required before public deployment

- Built-in authentication or authenticated reverse-proxy access.
- CSRF protection and secure session-cookie settings if sessions are introduced.
- Protection for settings, read, write and delete endpoints.
- Encrypt stored InfluxDB credentials at rest or use Docker secrets/environment-only configuration.
- Audit logging and tested backup/restore.
- Integration tests for point identity, timestamp precision, tag predicates, type conflicts and deletion boundaries.
- Pin GitHub Actions to reviewed commit SHAs for a hardened release.

## License

MIT. See `LICENSE`.