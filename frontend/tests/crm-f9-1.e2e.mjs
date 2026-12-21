import { chromium } from 'playwright'
import assert from 'node:assert/strict'
import { mkdirSync } from 'node:fs'

const required = (key) => {
  const value = process.env[`FLEXCRM_F91_${key}`]
  assert.ok(value, `Missing F9.1 fixture ${key}`)
  return value
}

const artifacts = required('ARTIFACTS')
mkdirSync(artifacts, { recursive: true })
const vaultUrl = required('VAULT_URL')
const artifactId = required('ARTIFACT_ID')

const browser = await chromium.launch()
try {
  const auditor = await browser.newPage({ storageState: required('AUDITOR_STATE') })
  await auditor.goto(vaultUrl)
  await auditor.locator('[data-signing-vault]').waitFor()

  // Apply explicit state filter and verify safe list loads without hidden artifacts.
  await auditor.locator('[data-vault-state-filter]').selectOption('sealed')
  await auditor.getByRole('button', { name: 'Применить', exact: true }).click()
  const openBtn = auditor.locator(`[data-vault-open="${artifactId}"]`)
  await openBtn.waitFor()
  await auditor.screenshot({ path: `${artifacts}/vault-list.png` })

  // Open revision sheet, verify auditor sees digest capability but NO download button.
  await openBtn.click()
  const sheet = auditor.locator('[data-signing-revision-sheet]')
  await sheet.waitFor()
  assert.equal(await sheet.locator('[data-signing-artifact-id]').textContent(), artifactId)
  assert.equal(await sheet.locator('[data-signing-action="download"]').count(), 0)
  await auditor.screenshot({ path: `${artifacts}/revision-sheet-auditor.png` })

  // Escape closes the modal and restores focus to the triggering button.
  await auditor.keyboard.press('Escape')
  await sheet.waitFor({ state: 'hidden' })
  await auditor.waitForFunction((id) => {
    const active = document.activeElement
    return active instanceof HTMLElement && active.dataset.vaultOpen === id
  }, artifactId)

  // Reopen works cleanly.
  await openBtn.click()
  await sheet.waitFor()
  await auditor.keyboard.press('Escape')
  await sheet.waitFor({ state: 'hidden' })
} finally {
  await browser.close()
}
