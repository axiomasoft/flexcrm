import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const root = resolve(import.meta.dirname, '..')
const clientPicker = readFileSync(resolve(root, 'app/features/sales/ClientPicker.vue'), 'utf8')
const clientPanel = readFileSync(resolve(root, 'app/features/sales/ClientPanel.vue'), 'utf8')
const mergePreview = readFileSync(resolve(root, 'app/features/sales/MergePreview.vue'), 'utf8')
const indexTs = readFileSync(resolve(root, 'app/features/sales/index.ts'), 'utf8')

// 1. Exports and UI components exist
assert.match(indexTs, /export\s+\{\s*default\s+as\s+ClientPanel\s*\}\s+from\s+'\.\/ClientPanel\.vue'/)
assert.match(indexTs, /export\s+\{\s*default\s+as\s+MergePreview\s*\}\s+from\s+'\.\/MergePreview\.vue'/)

// 2. ClientPicker exposes /api/v1/crm merge-preview, merge, and contact-company links (never /api/v1/sales)
assert.match(clientPicker, /\/api\/v1\/crm\/\$\{segment\}\/merge-preview/)
assert.match(clientPicker, /\/api\/v1\/crm\/\$\{segment\}\/merge/)
assert.match(clientPicker, /\/api\/v1\/crm\/contacts\/\$\{encodeURIComponent\(contactId\)\}\/companies/)
assert.doesNotMatch(clientPicker, /\/api\/v1\/sales\//)

// 3. ClientPanel does not mutate session.activeCompanyId and handles Escape
assert.doesNotMatch(clientPanel, /activeCompanyId\s*=/)
assert.match(clientPanel, /event\.key\s*===\s*'Escape'/)

// 4. MergePreview sends expected_versions, selection, Idempotency-Key, handles 409 conflict and Escape
assert.match(mergePreview, /expected_versions:\s*preview\.value\.expected_versions/)
assert.match(mergePreview, /selection:\s*selection\.value/)
assert.match(mergePreview, /idempotencyKey\.value/)
assert.match(mergePreview, /isSalesConflict\(err\)/)
assert.match(mergePreview, /event\.key\s*===\s*'Escape'/)

console.log(
  JSON.stringify({
    ok: true,
    card: 'F6.4',
    verified: [
      'exports_client_panel_and_merge_preview',
      'crm_api_contracts_only',
      'no_session_company_mutation',
      'merge_preview_versions_selection_idempotency_conflict_escape',
    ],
  }),
)
