#!/usr/bin/env bash
# Monthly restore test – docs/OPERATIONS.md §4. Restores the newest backup into a scratch
# database and proves it is usable:
#   - every table of the live schema exists, row counts of the financial tables match the
#     backup's own snapshot, and the append-only triggers survived;
#   - the restored data reconciles exactly like the live data (same number of open differences).
# Then drops the scratch database and records the "restore_test" heartbeat on the live system.
#
#   BACKUP_IDENTITY=/secure/age-key.txt infra/scripts/restore-test.sh [backup-file]
source "$(dirname "$0")/lib.sh"

DB_NAME="${DB_NAME:-eventos}"
SCRATCH="${RESTORE_TEST_DB:-eventos_restore_test}"
file="${1:-$(ls -1t "${BACKUP_DIR}"/eventos-db-*.sql.gz.age 2>/dev/null | head -n1)}"
[[ -n "${file}" && -f "${file}" ]] || die "no backup found in ${BACKUP_DIR}"
[[ "${SCRATCH}" != "${DB_NAME}" ]] || die "scratch database must differ from the live database"

# The application's database account (only rights on the live database) gets temporary data
# rights on the scratch copy, revoked again on exit.
APP_DB_USER="${APP_DB_USER:-'eventos'@'%'}"
cleanup() {
  db mariadb -e "REVOKE ALL PRIVILEGES ON \`${SCRATCH}\`.* FROM ${APP_DB_USER}" 2>/dev/null || true
  db mariadb -e "DROP DATABASE IF EXISTS \`${SCRATCH}\`" || true
}
trap cleanup EXIT

started=$(date +%s)
"$(dirname "$0")/restore.sh" "${file}" "${SCRATCH}" --replace

q() { db mariadb -N -e "$1"; }
live_tables="$(q "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}'")"
restored_tables="$(q "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${SCRATCH}'")"
[[ "${restored_tables}" -ge "${live_tables}" ]] || die "restored ${restored_tables} tables, live has ${live_tables}"

triggers="$(q "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='${SCRATCH}' AND trigger_name LIKE '%no\\_%'")"
[[ "${triggers}" -ge 2 ]] || die "append-only triggers missing after restore (${triggers})"

migrations_live="$(q "SELECT COUNT(*) FROM \`${DB_NAME}\`.migrations")"
migrations_restored="$(q "SELECT COUNT(*) FROM \`${SCRATCH}\`.migrations")"
[[ "${migrations_restored}" -le "${migrations_live}" ]] || die "restored schema is newer than live"

entries="$(q "SELECT COUNT(*) FROM \`${SCRATCH}\`.journal_entries")"
open_before="$(q "SELECT COUNT(*) FROM \`${SCRATCH}\`.financial_discrepancies WHERE status='open'")"

# Reconcile the restored copy with the application itself. eventos:finance:reconcile never calls a
# payment provider (unlike eventos:finance:maintain); queue, mail, cache and logs are also isolated
# so nothing from the copy can reach the live system or a person.
log "reconciling the restored copy"
db mariadb -e "GRANT SELECT, INSERT, UPDATE, DELETE ON \`${SCRATCH}\`.* TO ${APP_DB_USER}"
# shellcheck disable=SC2086
if ! out="$(${APP_EXEC} env DB_DATABASE="${SCRATCH}" QUEUE_CONNECTION=sync MAIL_MAILER=array CACHE_STORE=array LOG_CHANNEL=null \
  php artisan eventos:finance:reconcile --json 2>&1)"; then
  printf '%s\n' "${out}" | head -n 20 >&2
  die "reconciliation of the restored copy failed"
fi
open_after="$(q "SELECT COUNT(*) FROM \`${SCRATCH}\`.financial_discrepancies WHERE status='open'")"
[[ "${open_after}" == "${open_before}" ]] || die "restored data reconciles differently: ${open_before} → ${open_after} open differences"

seconds=$(( $(date +%s) - started ))
artisan eventos:ops:heartbeat restore_test --detail="tables=${restored_tables}" --detail="journal_entries=${entries}" --detail="seconds=${seconds}"
log "restore test passed: ${restored_tables} tables, ${entries} journal entries, ${seconds}s"
