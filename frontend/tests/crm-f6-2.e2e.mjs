import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const root = resolve(import.meta.dirname, '..')
const dealPanel = readFileSync(resolve(root, 'app/features/sales/DealPanel.vue'), 'utf8')
const pipelineSettings = readFileSync(resolve(root, 'app/features/sales/PipelineSettings.vue'), 'utf8')
const indexTs = readFileSync(resolve(root, 'app/features/sales/index.ts'), 'utf8')
const panelTs = readFileSync(resolve(root, 'app/core/contracts/panel.ts'), 'utf8')

// 1. Exports and panel contract
assert.match(indexTs, /export\s+\{\s*default\s+as\s+DealPanel\s*\}\s+from\s+'\.\/DealPanel\.vue'/)
assert.match(indexTs, /export\s+\{\s*default\s+as\s+PipelineSettings\s*\}\s+from\s+'\.\/PipelineSettings\.vue'/)
assert.match(panelTs, /kind:\s*'task'\s*\|\s*'project'\s*\|\s*'document'\s*\|\s*'deal'/)

// 2. DealPanel: stage strip, lost reason, versioned field update, stage history, Chatom link, Escape close
assert.match(dealPanel, /data-testid="deal-stage-strip"/)
assert.match(dealPanel, /data-testid="deal-lost-reason-box"/)
assert.match(dealPanel, /data-testid="deal-stage-history"/)
assert.match(dealPanel, /data-testid="deal-chatom-link"/)
assert.match(dealPanel, /lostReasonId:\s*selectedLostReasonId\.value/)
assert.match(dealPanel, /newSalesIdempotencyKey\('deal-stage'\)/)
assert.match(dealPanel, /newSalesIdempotencyKey\('deal-patch'\)/)
assert.match(dealPanel, /event\.key\s*===\s*'Escape'/)

// 3. PipelineSettings: gated by crm.pipeline.manage (canManagePipeline)
assert.match(pipelineSettings, /canManagePipeline/)
assert.match(pipelineSettings, /crm\.pipeline\.manage/)
assert.match(pipelineSettings, /newSalesIdempotencyKey\('stage-patch'\)/)

console.log(
  JSON.stringify({
    ok: true,
    card: 'F6.2',
    verified: [
      'exports_deal_panel_and_pipeline_settings',
      'deal_panel_contract_registered',
      'deal_panel_stage_strip_lost_reason_history_chatom_escape',
      'pipeline_settings_gated_by_manage_permission',
    ],
  }),
)
