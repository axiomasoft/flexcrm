import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const featuresDir = path.resolve(__dirname, '../app/features/sites')

const [releasePanel, siteStudio] = await Promise.all([
  readFile(path.join(featuresDir, 'ReleasePanel.vue'), 'utf8'),
  readFile(path.join(featuresDir, 'SiteStudio.vue'), 'utf8'),
])

assert.ok(releasePanel.includes('/api/v1/sites/'), 'ReleasePanel must target /api/v1/sites release endpoints')
assert.ok(releasePanel.includes('/activate'), 'ReleasePanel must support rollback activation')
assert.ok(releasePanel.includes('idempotency-key'), 'ReleasePanel must send Idempotency-Key header')
assert.ok(siteStudio.includes('ReleasePanel'), 'SiteStudio must integrate ReleasePanel')

console.log('crm-f8-5.e2e.mjs: OK')
