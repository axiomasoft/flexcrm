import assert from 'node:assert/strict'
const base = process.env.FLEXCRM_BASE_URL ?? 'http://localhost'
const query = new URLSearchParams({ store_id: process.env.FLEXCRM_STORE_ID ?? '00000000-0000-4000-8000-000000000001', channel_id: process.env.FLEXCRM_CHANNEL_ID ?? '00000000-0000-4000-8000-000000000002' })
const response = await fetch(`${base}/api/v1/commerce/stock-documents?${query}`)
assert.ok([200, 302, 401, 403].includes(response.status), `inventory API status ${response.status}`)
if (response.ok) { const body = await response.json(); assert.ok(Array.isArray(body.items ?? body.data)) }
