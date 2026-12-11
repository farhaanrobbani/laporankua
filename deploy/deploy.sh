#!/usr/bin/env bash
#
# Deploy server-side untuk laporan (dipanggil oleh GitHub Actions atau manual).
# Jalankan sebagai root: sudo /www/wwwroot/laporankua.mfr.my.id/deploy/deploy.sh
#
set -euo pipefail

APP_DIR="${APP_DIR:-/www/wwwroot/laporankua.mfr.my.id}"
WEB_USER="${WEB_USER:-www}"
PHP_BIN="${PHP_BIN:-/usr/bin/php85}"
COMPOSER_BIN="${COMPOSER_BIN:-/usr/local/bin/composer}"
NODE_BIN_DIR="${NODE_BIN_DIR:-/www/server/nodejs/v26.2.0/bin}"
QUEUE_SERVICE="${QUEUE_SERVICE:-laporan-queue.service}"
FPM_RELOAD="${FPM_RELOAD:-/etc/init.d/php-fpm-85 reload}"

if [ "$(id -u)" -ne 0 ]; then
    echo "deploy.sh harus dijalankan sebagai root (gunakan sudo)." >&2
    exit 1
fi

exec 9>/var/lock/laporan-deploy.lock
flock -n 9 || { echo "Deploy lain sedang berjalan, dibatalkan." >&2; exit 1; }

cd "$APP_DIR"

as_web() {
    sudo -u "$WEB_USER" "$@"
}

git_web() {
    sudo -u "$WEB_USER" git -C "$APP_DIR" "$@"
}

echo "==> [1/6] Sinkronisasi kode dari origin/main"
BEFORE="$(git_web rev-parse HEAD)"
git_web fetch origin --prune
git_web pull --ff-only origin main
AFTER="$(git_web rev-parse HEAD)"
echo "    ${BEFORE:0:8} -> ${AFTER:0:8}"

if [ "$BEFORE" != "$AFTER" ]; then
    CHANGED="$(git_web diff --name-only "$BEFORE" "$AFTER")"
else
    CHANGED=""
fi

echo "==> [2/6] Frontend assets"
if echo "$CHANGED" | grep -qE '^(package-lock\.json|package\.json)$'; then
    sudo -u "$WEB_USER" env PATH="$NODE_BIN_DIR:/usr/bin:/bin" bash -c "cd '$APP_DIR' && npm ci"
fi
sudo -u "$WEB_USER" env PATH="$NODE_BIN_DIR:/usr/bin:/bin" bash -c "cd '$APP_DIR' && npm run build"

echo "==> [3/6] Dependensi PHP"
if echo "$CHANGED" | grep -qE '^(composer\.(json|lock)|bootstrap/)'; then
    as_web "$PHP_BIN" "$COMPOSER_BIN" install --optimize-autoloader --no-interaction --no-progress
else
    echo "    composer.lock tidak berubah, dilewati."
fi

echo "==> [4/6] Migrasi & cache"
as_web "$PHP_BIN" artisan migrate --force
as_web "$PHP_BIN" artisan optimize:clear
as_web "$PHP_BIN" artisan config:cache
as_web "$PHP_BIN" artisan route:cache
as_web "$PHP_BIN" artisan view:cache
as_web "$PHP_BIN" artisan icons:cache

echo "==> [5/6] Kepemilikan file"
chown -R "$WEB_USER:$WEB_USER" "$APP_DIR" 2>/dev/null || true

echo "==> [6/6] Restart runtime"
systemctl restart "$QUEUE_SERVICE"
$FPM_RELOAD

echo "==> Deploy selesai: $(git_web rev-parse --short HEAD) pada $(date '+%Y-%m-%d %H:%M:%S %Z')"
