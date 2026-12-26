#!/usr/bin/env bash
# Start the built image, create the first admin through the real HTTP API,
# recreate the container on the same volume and confirm the session persists.
set -Eeuo pipefail

IMAGE="${1:-influxdb-data-manager:ci}"
PORT="${SMOKE_PORT:-18092}"
NAME="idm-smoke-$$"
VOL="$(mktemp -d)"
JAR="$(mktemp)"
APP_KEY="docker-smoke-key-0123456789abcdef"

cleanup() {
  docker rm -f "$NAME" >/dev/null 2>&1 || true
  rm -rf "$VOL" "$JAR" >/dev/null 2>&1 || true
}

show_logs() {
  echo "--- docker logs ---" >&2
  docker logs "$NAME" 2>&1 | tail -120 >&2 || true
  echo "--- data volume ---" >&2
  ls -la "$VOL" >&2 || true
}
trap cleanup EXIT
trap show_logs ERR

contains() {
  case "$1" in
    *"$2"*) return 0 ;;
    *) return 1 ;;
  esac
}

start_container() {
  docker run -d --name "$NAME" \
    -p "127.0.0.1:${PORT}:80" \
    -v "$VOL:/var/www/html/storage" \
    -e "APP_KEY=${APP_KEY}" \
    -e APP_TIMEZONE=UTC \
    "$IMAGE" >/dev/null
}

wait_health() {
  for _ in $(seq 1 60); do
    HEALTH="$(curl -fsS --max-time 2 "http://127.0.0.1:${PORT}/healthz.php" 2>/dev/null || true)"
    if contains "$HEALTH" '"status":"ok"'; then
      return 0
    fi
    sleep 2
  done
  echo "Health endpoint did not become ready" >&2
  return 1
}

echo "Starting $IMAGE ..."
start_container
wait_health

HTML="$(curl -fsS -c "$JAR" "http://127.0.0.1:${PORT}/index.php")"
contains "$HTML" 'Skapa administratörskonto'
CSRF="$(printf '%s' "$HTML" | sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' | head -1)"
if [ -z "$CSRF" ]; then
  echo "Could not read CSRF token from the setup page" >&2
  exit 1
fi

SETUP="$(curl -fsS -b "$JAR" -c "$JAR" \
  -H "X-CSRF-Token: ${CSRF}" -H 'Content-Type: application/json' \
  --data '{"username":"smokeadmin","password":"Smoke-password-123"}' \
  "http://127.0.0.1:${PORT}/api.php?action=setup")"
contains "$SETUP" '"ok":true'

SESSION="$(curl -fsS -b "$JAR" -c "$JAR" "http://127.0.0.1:${PORT}/api.php?action=session")"
contains "$SESSION" '"authenticated":true'

UNAUTH_CODE="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:${PORT}/api.php?action=buckets&bucket=metrics&org=test-org")"
[ "$UNAUTH_CODE" = "401" ]

echo "Recreating the container on the same volume ..."
docker rm -f "$NAME" >/dev/null
start_container
wait_health

SESSION2="$(curl -fsS -b "$JAR" -c "$JAR" "http://127.0.0.1:${PORT}/api.php?action=session")"
contains "$SESSION2" '"authenticated":true'
contains "$SESSION2" '"username":"smokeadmin"'

INDEX2="$(curl -fsS -b "$JAR" "http://127.0.0.1:${PORT}/index.php")"
contains "$INDEX2" 'Anslutningar'

# Storage must not be reachable through the web server.
STORAGE_CODE="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:${PORT}/../storage/app.sqlite")"
if [ "$STORAGE_CODE" = "200" ]; then
  echo "Storage is exposed through the web server" >&2
  exit 1
fi

echo "Docker smoke test passed: start, first-run setup, auth, restart persistence."
