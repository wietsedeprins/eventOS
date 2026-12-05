#!/usr/bin/env bash
# Indicative local run of the POS load test (docs/PERFORMANCE.md §3): fresh database, N cashiers,
# k6 in Docker, then the money is checked: every created sale is booked exactly once, wallet
# balances match, and the reconciliation finds nothing. On staging, run k6 against the real stack
# with a setup.json from "php artisan eventos:edge:simulation-setup --cashiers=N" (never production).
#
#   infra/load/run-local.sh [cashiers=64] [duration=60s]
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
CASHIERS="${1:-64}"; DURATION="${2:-60s}"; DB="${LOAD_DB:-eventos_sim}"; PORT="${LOAD_PORT:-8010}"
# 40 wallets × 1000 EUR (285 beers each): balance is never the limit.
WALLETS=40; CREDIT=100000; OUT="${ROOT}/infra/load/out"; mkdir -p "${OUT}"
cd "${ROOT}/apps/backend"
export DB_DATABASE="${DB}" CACHE_STORE=database QUEUE_CONNECTION=sync LOG_CHANNEL=single LOG_LEVEL=error

php artisan migrate:fresh --force -q
php artisan eventos:edge:simulation-setup --credits="$(printf "${CREDIT},%.0s" $(seq ${WALLETS}) | sed 's/,$//')" --devices=1 --cashiers="${CASHIERS}" | tail -n1 > "${OUT}/setup.json"

# Baseline: the demo data already holds a few sales and wallets; compare differences only.
q() { mariadb -N -e "$1"; }
sales_before="$(q "SELECT COUNT(*) FROM \`${DB}\`.sales")"
available_before="$(q "SELECT COALESCE(SUM(balance), 0) FROM \`${DB}\`.wallet_accounts WHERE type = 'available'")"

PHP_CLI_SERVER_WORKERS="${LOAD_WORKERS:-8}" php artisan serve --host=127.0.0.1 --port="${PORT}" --no-reload > "${OUT}/server.log" 2>&1 &
SERVER=$!; trap 'kill ${SERVER} 2>/dev/null || true' EXIT
for _ in $(seq 30); do curl -sf --noproxy '*' "http://127.0.0.1:${PORT}/api/v1/health" >/dev/null && break; sleep 1; done

docker run --rm --network host --user "$(id -u):$(id -g)" -v "${ROOT}/infra/load:/load" -w /load grafana/k6:1.3.0 run --quiet \
  -e DEBUG="${DEBUG:-}" -e BASE_URL="http://127.0.0.1:${PORT}" -e SETUP=/load/out/setup.json -e DURATION="${DURATION}" \
  --summary-export /load/out/summary.json k6/pos-sales.js | tee "${OUT}/k6.txt" || K6_FAILED=1

created="$(python3 -c "import json;print(int(json.load(open('${OUT}/summary.json'))['metrics']['sales_created']['count']))")"
sales="$(( $(q "SELECT COUNT(*) FROM \`${DB}\`.sales") - sales_before ))"
spent="$(( available_before - $(q "SELECT COALESCE(SUM(balance), 0) FROM \`${DB}\`.wallet_accounts WHERE type = 'available'") ))"
echo "sales created (k6): ${created} · sales in database: ${sales} · spent: ${spent} (expected $(( created * 350 )))"
[[ "${sales}" == "${created}" ]] || { echo "MISMATCH: sales"; exit 1; }
[[ "${spent}" == "$(( created * 350 ))" ]] || { echo "MISMATCH: wallet balances"; exit 1; }
php artisan eventos:finance:reconcile --fail-on-discrepancies > "${OUT}/reconcile.txt" || { cat "${OUT}/reconcile.txt"; echo "RECONCILIATION FAILED"; exit 1; }
echo "money checks passed; reconciliation clean"
[[ -z "${K6_FAILED:-}" ]] || { echo "k6 thresholds failed"; exit 1; }
