#!/usr/bin/env bash
# Shared settings for the EventOS operations scripts (docs/OPERATIONS.md §4).
#
# By default the scripts run on the Docker host next to docker-compose.prod.yml. Override:
#   COMPOSE   the compose command (files and env file)
#   DB_EXEC   prefix to run MariaDB client tools; "" runs them locally against MYSQL_HOST:MYSQL_PORT
#             as MYSQL_USER (password in MYSQL_PWD; not every client version reads MYSQL_HOST itself)
#   APP_EXEC  prefix to run "php artisan"; e.g. "env -C apps/backend" outside Docker
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
COMPOSE="${COMPOSE:-docker compose -f ${REPO_ROOT}/infra/compose/docker-compose.prod.yml --env-file ${REPO_ROOT}/infra/compose/.env}"
DB_EXEC="${DB_EXEC-${COMPOSE} exec -T mariadb}"
APP_EXEC="${APP_EXEC-${COMPOSE} exec -T api}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/eventos}"

log() { printf '%s %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*" >&2; }
die() { log "ERROR: $*"; exit 1; }

# Runs a MariaDB client tool inside the database container (credentials from its environment:
# root over the local socket) or locally when DB_EXEC is empty.
db() {
  local tool="$1"; shift
  if [[ -z "${DB_EXEC}" ]]; then
    local target=()
    [[ -n "${MYSQL_HOST:-}" ]] && target=(-h "${MYSQL_HOST}" -P "${MYSQL_PORT:-3306}" --protocol=TCP)
    "${tool}" "${target[@]}" -u"${MYSQL_USER:-root}" "$@"
  else
    # shellcheck disable=SC2086
    ${DB_EXEC} sh -c 'exec "$0" -uroot -p"$MARIADB_ROOT_PASSWORD" "$@"' "${tool}" "$@"
  fi
}

artisan() {
  # shellcheck disable=SC2086
  ${APP_EXEC} php artisan "$@"
}

need() { command -v "$1" >/dev/null 2>&1 || die "$1 is required"; }
