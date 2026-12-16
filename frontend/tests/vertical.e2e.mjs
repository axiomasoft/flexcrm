// The probe feature exists only in the isolated benchmark checkout.
import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { chunkOf } from '../scripts/verify-login-bundle.mjs'
import { openStaticSpa } from './staticSpa.mjs'
import { responses } from './workspaceFixture.mjs'

const browser = await chromium.launch()
try {
  const { page, errors, scripts } = await openStaticSpa(browser, responses)
  await page.goto('/vertical/probe-deals')
  await page.getByRole('heading', { name: 'probe-deals' }).waitFor()
  await page.waitForLoadState('networkidle')
  const board = chunkOf('features/probe-deals/ProbeBoard.vue')
  assert.ok(!scripts.has(board))
  await page.goto('/vertical/probe-deals/board')
  await page.getByRole('heading', { name: /Kanban/ }).waitFor()
  assert.ok(scripts.has(board))
  const extension = chunkOf('features/probe-deals/ProbeSection.vue')
  assert.ok(!scripts.has(extension))
  await page.goto('/work/tasks?task=t')
  await page.getByText('Probe Отчёт за неделю').waitFor()
  assert.ok(scripts.has(extension))
  const blocked = structuredClone(responses)
  blocked['api/v1/ui/workspace/view'].permissions = []
  const denied = await openStaticSpa(browser, blocked)
  await denied.page.goto('/work/tasks?task=t')
  await denied.page.getByRole('dialog', { name: 'Задача' }).getByText('Отчёт за неделю').waitFor()
  await denied.page.waitForLoadState('networkidle')
  assert.ok(!denied.scripts.has(extension))
  assert.deepEqual(denied.errors, [])
  assert.deepEqual(errors, [])
} finally {
  await browser.close()
}
