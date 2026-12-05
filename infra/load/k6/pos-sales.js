// Concurrent online POS sales against the cloud API (docs/PERFORMANCE.md §3).
// Every virtual user is one cashier (own token, own terminal); wallets are picked at random,
// so several cashiers regularly charge the same wallet at the same moment (row-lock contention).
// A cashier needs at least a few seconds per customer; THINK (seconds, default 1) keeps each
// virtual cashier well below the per-user API limit (240/min), so load comes from more cashiers.
//
//   k6 run -e BASE_URL=https://api.staging.example -e SETUP=setup.json -e DURATION=2m k6/pos-sales.js
import http from 'k6/http'
import { check, sleep } from 'k6'
import { Counter } from 'k6/metrics'

const setup = JSON.parse(open(__ENV.SETUP || './setup.json'))
const BASE = (__ENV.BASE_URL || 'http://127.0.0.1:8000').replace(/\/$/, '')
const product = setup.products.find((p) => p.name === 'Pils 25cl') || setup.products[0]
const sold = new Counter('sales_created')

export const options = {
  scenarios: {
    cashiers: { executor: 'constant-vus', vus: setup.cashiers.length, duration: __ENV.DURATION || '60s' },
  },
  thresholds: {
    http_req_failed: ['rate<0.01'],
    'http_req_duration{name:sale}': ['p(95)<500', 'p(99)<1500'],
    checks: ['rate>0.99'],
  },
  summaryTrendStats: ['avg', 'med', 'p(95)', 'p(99)', 'max'],
}

export default function () {
  const vu = __VU - 1
  const token = setup.cashiers[vu % setup.cashiers.length]
  const terminal = setup.terminals[vu % setup.terminals.length]
  const wallet = setup.wallets[Math.floor(Math.random() * setup.wallets.length)].wallet
  const url = `${BASE}/api/v1/organizations/${setup.organization}/events/${setup.event}/pos/terminals/${terminal}/sales`
  const res = http.post(url, JSON.stringify({ wallet, items: [{ product: product.id, quantity: 1 }] }), {
    headers: {
      Authorization: `Bearer ${token}`,
      'Content-Type': 'application/json',
      Accept: 'application/json',
      'Idempotency-Key': `load-${vu}-${__ITER}-${Date.now()}`,
    },
    tags: { name: 'sale' },
  })
  if (res.status !== 201 && __ENV.DEBUG) console.warn(`${res.status} ${String(res.body).slice(0, 200)}`)
  if (check(res, { 'sale created (201)': (r) => r.status === 201, 'not rate limited': (r) => r.status !== 429 })) sold.add(1)
  sleep(Number(__ENV.THINK || 1) * (0.5 + Math.random()))
}
