#!/usr/bin/env bash
# Restores an encrypted database backup – docs/OPERATIONS.md §5 (disaster recovery).
#
#   BACKUP_IDENTITY=/secure/age-key.txt infra/scripts/restore.sh <eventos-db-….sql.gz.age> <target_db> [--replace]
#
# The checksum is verified before anything is touched. A target that already has tables is only
# overwritten with --replace (and, for the live database, only with the app stopped).
source "$(dirname "$0")/lib.sh"
need age; need gzip; need sha256sum

file="${1:?backup file required}"
target="${2:?target database required}"
replace="${3:-}"
: "${BACKUP_IDENTITY:?BACKUP_IDENTITY (age private key file) is required}"
[[ "${target}" =~ ^[a-z0-9_]{1,64}$ ]] || die "invalid database name"

if [[ -f "${file}.sha256" ]]; then
  (cd "$(dirname "${file}")" && sha256sum --quiet -c "$(basename "${file}").sha256") || die "checksum mismatch: ${file}"
else
  die "no checksum next to ${file}"
fi

tables="$(db mariadb -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${target}'")"
if [[ "${tables}" != "0" && "${replace}" != "--replace" ]]; then
  die "${target} has ${tables} tables; pass --replace to overwrite"
fi

log "restoring ${file} → ${target}"
db mariadb -e "DROP DATABASE IF EXISTS \`${target}\`; CREATE DATABASE \`${target}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
age -d -i "${BACKUP_IDENTITY}" "${file}" | gunzip | db mariadb "${target}"
log "restore done: $(db mariadb -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${target}'") tables"
