import { chromium } from 'playwright'
import assert from 'node:assert/strict'
import { mkdirSync } from 'node:fs'

const required = key => {
  const value = process.env['FLEXCRM_F34_' + key]
  assert.ok(value, 'Missing F3.4 fixture ' + key)
  return value
}
const artifacts = required('ARTIFACTS')
mkdirSync(artifacts, { recursive: true })
const browser = await chromium.launch()
try {
  const writer = await browser.newPage({ storageState: required('WRITER_STATE') })
  const reader = await browser.newPage({ storageState: required('READER_STATE') })
  const url = required('CHANNEL_URL')
  await writer.goto(url)
  const row = writer.locator('[data-message-id="' + required('MESSAGE_ID') + '"]')
  const action = (page, name) => page.getByRole('button', { name, exact: true })
  async function chooseDrive() {
    await writer.getByLabel('Диск', { exact: true }).click()
    await writer.locator('.n-base-select-menu [data-drive-id="' + required('DRIVE_ID') + '"]').click()
  }
  async function pick() {
    await row.locator('.chatom-message__bubble').hover()
    await row.getByLabel('Действия с сообщением').click()
    await action(row, 'Прикрепить').click()
    await chooseDrive()
  }
  await pick()
  await writer.keyboard.press('Escape')
  const path = '**/api/v1/comms/channels/*/attachments'
  let key
  await writer.route(path, async route => {
    key = route.request().headers()['idempotency-key']
    const response = await route.fetch()
    assert.equal(response.status(), 201)
    await route.abort()
  }, { times: 1 })
  await row.locator('.chatom-message__bubble').hover()
  if (await action(row, 'Прикрепить').count() === 0) {
    await row.getByLabel('Действия с сообщением').click()
  }
  await action(row, 'Прикрепить').click()
  await chooseDrive()
  await action(writer, required('FILE_NAME')).click()
  const retry = action(writer, 'Повторить прикрепление')
  await retry.waitFor()
  const replay = writer.waitForResponse(r => r.url().endsWith('/attachments') && r.request().method() === 'POST')
  await retry.click()
  const response = await replay
  assert.ok(key)
  assert.equal(response.request().headers()['idempotency-key'], key)
  assert.equal(response.status(), 201)
  await reader.goto(url)
  await action(reader, 'Открыть на диске').first().click()
  await reader.waitForURL(u => u.searchParams.get('node') === required('NODE_ID'))
  await reader.screenshot({ path: artifacts + '/attachment.png' })
} finally {
  await browser.close()
}
