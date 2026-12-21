import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const featuresDir = path.resolve(__dirname, '../app/features/sites')

const [formMapping, siteStudio, releasePanel] = await Promise.all([
  readFile(path.join(featuresDir, 'FormMapping.vue'), 'utf8'),
  readFile(path.join(featuresDir, 'SiteStudio.vue'), 'utf8'),
  readFile(path.join(featuresDir, 'ReleasePanel.vue'), 'utf8'),
])

assert.ok(formMapping.includes('/form-revisions'), 'FormMapping must target /form-revisions endpoint')
assert.ok(formMapping.includes('idempotency-key'), 'FormMapping must send Idempotency-Key header')
assert.ok(formMapping.includes('consentPolicy'), 'FormMapping must send separate consentPolicy')
assert.ok(formMapping.includes('duplicatePolicy'), 'FormMapping must configure duplicatePolicy')
assert.ok(formMapping.includes('assigneeQueueRef'), 'FormMapping must configure assigneeQueueRef')
assert.ok(siteStudio.includes('FormMapping'), 'SiteStudio must integrate FormMapping')
assert.ok(releasePanel.includes('формы'), 'ReleasePanel must note pinned form revisions')

console.log('crm-f8-2.e2e.mjs: OK')
