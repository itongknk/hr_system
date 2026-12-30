#!/usr/bin/env bash
set -euo pipefail

DB_CONTAINER="${DB_CONTAINER:-hr_postgres}"
DB_USER="${DB_USER:-hr_user}"
DB_NAME="${DB_NAME:-hr_system_db}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/hr_system}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"
MIN_FREE_MB="${MIN_FREE_MB:-512}"

mkdir -p "$BACKUP_DIR"

avail_mb="$(df -Pm "$BACKUP_DIR" | awk 'NR==2 {print $4}')"
if [ -n "$avail_mb" ] && [ "$avail_mb" -lt "$MIN_FREE_MB" ]; then
  echo "ERROR: Insufficient disk space in $BACKUP_DIR (${avail_mb}MB < ${MIN_FREE_MB}MB)" >&2
  exit 1
fi

ts="$(date +%Y%m%d_%H%M%S)"
out_file="${BACKUP_DIR}/${DB_NAME}_${ts}.sql.gz"
tmp_file="${out_file}.tmp"

docker exec -i "$DB_CONTAINER" pg_dump -U "$DB_USER" -d "$DB_NAME" --no-owner --no-privileges | gzip -9 > "$tmp_file"
test -s "$tmp_file"
gzip -t "$tmp_file"
mv "$tmp_file" "$out_file"

find "$BACKUP_DIR" -type f -name "${DB_NAME}_*.sql.gz" -mtime +"$RETENTION_DAYS" -delete

echo "BACKUP_OK file=${out_file} size=$(du -h "$out_file" | awk '{print $1}') free_mb=${avail_mb:-unknown}"