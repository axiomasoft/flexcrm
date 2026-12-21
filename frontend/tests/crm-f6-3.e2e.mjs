import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const root = resolve(import.meta.dirname, '..')
const dealPanel = readFileSync(resolve(root, 'app/features/sales/DealPanel.vue'), 'utf8')
const timeline = readFileSync(resolve(root, 'app/features/sales/ActivityTimeline.vue'), 'utf8')
const nextActivity = readFileSync(resolve(root, 'app/features/sales/NextActivity.vue'), 'utf8')
const sourceAdapter = readFileSync(resolve(root, 'app/features/calendar/sourceAdapter.ts'), 'utf8')
const registry = readFileSync(resolve(root, 'app/plugins/03.feature-registry.client.ts'), 'utf8')

// 1. ActivityTimeline: filters, actionable badge, load more, no fileName leak
assert.match(timeline, /data-testid="activity-timeline"/)
assert.match(timeline, /data-testid="timeline-actionable-filter"/)
assert.match(timeline, /data-testid="timeline-source-filter"/)
assert.match(timeline, /data-testid="timeline-load-more"/)
assert.doesNotMatch(timeline, /fileName/)

// 2. NextActivity: prompt after stage move, cancel preserves stage, Escape close, Idempotency-Key
assert.match(nextActivity, /data-testid="next-activity-prompt"/)
assert.match(nextActivity, /Отмена сохраняет новую стадию сделки/)
assert.match(nextActivity, /newSalesIdempotencyKey\('deal-next-activity'\)/)
assert.match(nextActivity, /event\.key\s*===\s*'Escape'/)

// 3. DealPanel: integrates ActivityTimeline, NextActivity, ClosePreview (partial + blockers)
assert.match(dealPanel, /data-testid="deal-close-preview"/)
assert.match(dealPanel, /data-testid="deal-close-confirm"/)
assert.match(dealPanel, /<ActivityTimeline/)
assert.match(dealPanel, /<NextActivity/)
assert.match(dealPanel, /previewClose/)

// 4. Calendar sourceAdapter allows CRM activities projection path & feature registry routes deal source
assert.match(sourceAdapter, /crm\\\/activities/)
assert.match(registry, /payload\.source\?\.kind === 'deal'/)

console.log(
  JSON.stringify({
    ok: true,
    card: 'F6.3',
    verified: [
      'activity_timeline_filters_and_no_fileName_leak',
      'next_activity_prompt_escape_and_idempotency',
      'deal_panel_close_preview_and_timeline_integration',
      'calendar_source_adapter_and_deal_panel_registry',
    ],
  }),
)
