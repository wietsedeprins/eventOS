#!/usr/bin/env bash
# Encrypted database (+ public files) backup – docs/OPERATIONS.md §4.
#
#   BACKUP_RECIPIENT=age1… infra/scripts/backup.sh
#
# 1. mariadb-dump --single-transaction (consistent, no locks; routines and the append-only
#    triggers of audit_logs and the ledger are included).
# 2. gzip + age encryption to BACKUP_RECIPIENT (public key; the private key is NOT on this host).
# 3. SHA-256 next to the file; optional off-site copy with rclone (BACKUP_REMOTE, e.g. "s3:eventos-backups").
# 4. Local retention (BACKUP_KEEP_DAYS, default 7: the off-site copy keeps 35 days via a lifecycle rule).
# 5. Only after all of that: the "backup" heartbeat, which the health report monitors.
source "$(dirname "$0")/lib.sh"
need age; need gzip; need sha256sum

: "${BACKUP_RECIPIENT:?BACKUP_RECIPIENT (age public key) is required}"
DB_NAME="${DB_NAME:-eventos}"
KEEP_DAYS="${BACKUP_KEEP_DAYS:-7}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
mkdir -p "${BACKUP_DIR}"
umask 077

db_file="${BACKUP_DIR}/eventos-db-${STAMP}.sql.gz.age"
log "dumping ${DB_NAME} → ${db_file}"
db mariadb-dump --single-transaction --quick --routines --triggers --events --hex-blob \
  --default-character-set=utf8mb4 "${DB_NAME}" \
  | gzip -6 | age -r "${BACKUP_RECIPIENT}" -o "${db_file}.partial"
mv "${db_file}.partial" "${db_file}"

files=("${db_file}")
if [[ "${BACKUP_FILES:-1}" == "1" && -n "${APP_EXEC}" ]]; then
  files_file="${BACKUP_DIR}/eventos-files-${STAMP}.tar.gz.age"
  log "archiving public storage → ${files_file}"
  # shellcheck disable=SC2086
  ${APP_EXEC} tar -C storage/app -cz public | age -r "${BACKUP_RECIPIENT}" -o "${files_file}.partial"
  mv "${files_file}.partial" "${files_file}"
  files+=("${files_file}")
fi

for f in "${files[@]}"; do
  (cd "${BACKUP_DIR}" && sha256sum "$(basename "$f")" > "$(basename "$f").sha256")
done

offsite=no
if [[ -n "${BACKUP_REMOTE:-}" ]]; then
  need rclone
  for f in "${files[@]}"; do
    rclone copy --immutable "$f" "${BACKUP_REMOTE}/" && rclone copy "$f.sha256" "${BACKUP_REMOTE}/"
  done
  offsite=yes
fi

find "${BACKUP_DIR}" -maxdepth 1 -name 'eventos-*' -mtime +"${KEEP_DAYS}" -delete

bytes="$(stat -c %s "${db_file}")"
[[ "${bytes}" -gt 1024 ]] || die "backup suspiciously small (${bytes} bytes)"
artisan eventos:ops:heartbeat backup --detail="bytes=${bytes}" --detail="offsite=${offsite}"
log "backup done (${bytes} bytes, offsite=${offsite})"
echo "${db_file}"
