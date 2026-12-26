#!/bin/sh
set -eu

DATA_DIR="${APP_DATA_DIR:-/var/www/html/storage}"

# The persistent volume may be created/replaced by the host as root. Only the
# web server worker user needs write access to it.
if [ "$(id -u)" = "0" ]; then
    mkdir -p "$DATA_DIR"
    chown -R www-data:www-data "$DATA_DIR" 2>/dev/null || true
    chmod 0770 "$DATA_DIR" 2>/dev/null || true
fi

exec docker-php-entrypoint "$@"
