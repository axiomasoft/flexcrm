import { chromium } from 'playwright'
import assert from 'node:assert/strict'
import { mkdirSync } from 'node:fs'

const required = (key) => {
  const value = process.env[`FLEXCRM_F94_${key}`]
  assert.ok(value, `Missing F9.4 fixture ${key}`)
  return value
}

const artifacts = required('ARTIFACTS')
mkdirSync(artifacts, { recursive: true })
const personnelUrl = required('PERSONNEL_URL')

const browser = await chromium.launch()
try {
  const page = await browser.newPage({ storageState: required('HR_STATE') })
  await page.goto(personnelUrl)
  await page.locator('[data-personnel-inbox]').waitFor()
  await page.screenshot({ path: `${artifacts}/f9-4-inbox-before.png` })

  // Open ProviderSettings dialog, verify explicit simulator boundary notice, then Escape restores focus to trigger.
  const openBtn = page.locator('[data-provider-settings-open]')
  await openBtn.click()
  const dialog = page.locator('[data-provider-settings]')
  await dialog.waitFor()
  await page.locator('[data-simulator-boundary-notice]').waitFor()
  await page.screenshot({ path: `${artifacts}/f9-4-provider-settings.png` })

  await page.keyboard.press('Escape')
  await dialog.waitFor({ state: 'hidden' })
  await page.waitForFunction(() => {
    const active = document.activeElement
    return active instanceof HTMLElement && active.hasAttribute('data-provider-settings-open')
  })

  // Reopen works cleanly.
  await openBtn.click()
  await dialog.waitFor()
  await page.keyboard.press('Escape')
  await dialog.waitFor({ state: 'hidden' })
  await page.screenshot({ path: `${artifacts}/f9-4-inbox-after.png` })
} finally {
  await browser.close()
}
