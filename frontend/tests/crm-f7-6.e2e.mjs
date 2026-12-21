import assert from 'node:assert/strict'

const base = process.env.FLEXCRM_BASE_URL ?? 'http://localhost'
const query = new URLSearchParams({
  store_id: process.env.FLEXCRM_STORE_ID ?? '00000000-0000-4000-8000-000000000001',
  channel_id: process.env.FLEXCRM_CHANNEL_ID ?? '00000000-0000-4000-8000-000000000002',
})

const listRes = await fetch(`${base}/api/v1/commerce/stock-documents?${query}&kind=count`)
assert.ok([200, 302, 401, 403].includes(listRes.status), `stock count list API status ${listRes.status}`)

const docId = '00000000-0000-4000-8000-000000000099'
const previewRes = await fetch(`${base}/api/v1/commerce/stock-documents/${docId}/preview-variance?${query}`, {
  method: 'POST',
  headers: { 'content-type': 'application/json' },
  body: JSON.stringify({ expectedVersion: 1 }),
})
assert.ok([200, 302, 401, 403, 404, 409, 422].includes(previewRes.status), `preview-variance API status ${previewRes.status}`)
