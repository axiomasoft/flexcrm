import assert from 'node:assert/strict'
const base = process.env.FLEXCRM_BASE_URL ?? 'http://localhost'
const response = await fetch(`${base}/api/v1/sites`)
assert.ok([200, 401, 403].includes(response.status), `unexpected sites status ${response.status}`)
if (response.status === 200) { const body = await response.json(); assert.ok(Array.isArray(body.sites)) }
console.log(JSON.stringify({scenario:'crm-f8-1',status:response.status,assertions:1}))
