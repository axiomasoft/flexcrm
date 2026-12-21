import { chromium } from 'playwright'
import assert from 'node:assert/strict'
import { mkdirSync } from 'node:fs'

const required = (key) => {
  const value = process.env[`FLEXCRM_F93_${key}`]
  assert.ok(value, `Missing F9.3 fixture ${key}`)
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
  await page.screenshot({ path: `${artifacts}/personnel-inbox.png` })

  // Open company wizard, verify dialog renders, then Escape restores focus to trigger.
  const openBtn = page.locator('[data-personnel-open="company"]')
  await openBtn.click()
  const wizard = page.locator('[data-personnel-wizard]')
  await wizard.waitFor()
  await page.screenshot({ path: `${artifacts}/personnel-wizard.png` })

  await page.keyboard.press('Escape')
  await wizard.waitFor({ state: 'hidden' })
  await page.waitForFunction(() => {
    const active = document.activeElement
    return active instanceof HTMLElement && active.dataset.personnelOpen === 'company'
  })

  // Reopen works cleanly.
  await openBtn.click()
  await wizard.waitFor()
  await page.keyboard.press('Escape')
  await wizard.waitFor({ state: 'hidden' })
} finally {
  await browser.close()
}
