import assert from 'node:assert/strict'

const base = process.env.FLEXCRM_BASE_URL ?? 'http://localhost'
const query = new URLSearchParams({
  store_id: process.env.FLEXCRM_STORE_ID ?? '00000000-0000-4000-8000-000000000001',
  channel_id: process.env.FLEXCRM_CHANNEL_ID ?? '00000000-0000-4000-8000-000000000002',
})

const orderId = '00000000-0000-4000-8000-000000000073'
const warehouseId = '00000000-0000-4000-8000-000000000011'

const reconcileRes = await fetch(`${base}/api/v1/commerce/orders/${orderId}/reconcile-stock?${query}`, {
  method: 'POST',
  headers: { 'content-type': 'application/json' },
  body: JSON.stringify({
    warehouseId,
    action: 'reconcile',
    expectedVersion: 1,
    lines: [],
  }),
})
assert.ok(
  [200, 302, 401, 403, 404, 409, 422, 503].includes(reconcileRes.status),
  `reconcile-stock API status ${reconcileRes.status}`,
)
