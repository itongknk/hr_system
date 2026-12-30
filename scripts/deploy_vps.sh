#!/usr/bin/env bash
set -euo pipefail

APP_DIR="${APP_DIR:-/opt/hr_system}"
WEB_PORT="${WEB_PORT:-8082}"
DB_CONTAINER="${DB_CONTAINER:-hr_postgres}"
APP_CONTAINER="${APP_CONTAINER:-hr_app}"
DB_USER="${DB_USER:-hr_user}"
DB_NAME="${DB_NAME:-hr_system_db}"

cd "$APP_DIR"
git fetch origin main
git checkout main
git pull --ff-only origin main

docker compose ps
docker exec "$APP_CONTAINER" sh -c "ls -la /var/www/html/_e2e_* 2>/dev/null || echo 'NO_E2E_FILES'"

for f in database/migrations/*.sql; do
  [ -f "$f" ] || continue
  echo "Applying migration: $f"
  docker exec -i "$DB_CONTAINER" psql -v ON_ERROR_STOP=1 -U "$DB_USER" -d "$DB_NAME" < "$f"
done

for p in \
  /var/www/html/includes/admin_nav.php \
  /var/www/html/admin/manage_organizations.php \
  /var/www/html/admin/org_settings.php \
  /var/www/html/admin/shift_swap.php \
  /var/www/html/admin/maintenance.php
do
  docker exec "$APP_CONTAINER" php -l "$p"
done

for route in /admin/shift_swap.php /admin/maintenance.php; do
  code="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:${WEB_PORT}${route}")"
  echo "${route}=${code}"
  test "$code" -eq 200 -o "$code" -eq 302
done

docker compose logs --tail=30 "$APP_CONTAINER"