import assert from 'node:assert/strict'

const base = process.env.FLEXCRM_BASE_URL ?? 'http://localhost'
const query = new URLSearchParams({
  store_id: process.env.FLEXCRM_STORE_ID ?? '00000000-0000-4000-8000-000000000001',
  channel_id: process.env.FLEXCRM_CHANNEL_ID ?? '00000000-0000-4000-8000-000000000002',
})

const productsResponse = await fetch(`${base}/api/v1/commerce/products?${query}`)
assert.ok(
  [200, 302, 401, 403].includes(productsResponse.status),
  `commerce products API status ${productsResponse.status}`,
)
if (productsResponse.ok) {
  const body = await productsResponse.json()
  assert.ok(Array.isArray(body.data))
}

const quotesResponse = await fetch(`${base}/api/v1/commerce/quotes?${query}`)
assert.ok(
  [200, 302, 401, 403].includes(quotesResponse.status),
  `commerce quotes API status ${quotesResponse.status}`,
)
