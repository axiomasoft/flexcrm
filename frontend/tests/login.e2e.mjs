import { openStaticSpa } from './staticSpa.mjs'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { gzipSync } from 'node:zlib'
import { chromium } from 'playwright'
import { checkLogin, chunkOf, loginChunk } from '../scripts/verify-login-bundle.mjs'

const browser = await chromium.launch()
try {
  const { page, errors, scripts } = await openStaticSpa(browser)

  const button = (name) => page.getByRole('button', { name })
  await page.goto('/login')
  await page.getByRole('heading', { name: 'Вход в рабочее пространство' }).waitFor()
  await page.waitForLoadState('networkidle')
  assert.ok(scripts.has(loginChunk), 'Did not observe the login screen request')
  checkLogin(scripts)
  const js = [...scripts].map((file) => readFileSync('.output/public/' + file))
  const bytes = js.reduce((sum, file) => sum + file.length, 0)
  const compressed = js.reduce((sum, file) => sum + gzipSync(file).length, 0)
  console.log(`Cold /login: ${scripts.size} scripts, ${bytes} bytes, ${compressed} bytes gzipped`)

  assert.ok(compressed <= 320 * 1024, 'Cold login exceeds the 320 KiB gzip budget')

  await button('Забыли пароль?').click()
  await page.getByRole('heading', { name: 'Восстановление пароля' }).waitFor()
  await button('Вернуться ко входу').click()
  await button('Вход с 2FA').click()
  await button('Войти').click()
  await page.getByLabel('Код подтверждения').fill('123456')
  await button('Проверить').click()
  await page.getByRole('heading', { name: 'Выберите рабочее пространство' }).waitFor()
  checkLogin(scripts)
  await button(/Бюро Север/).click()
  await page.waitForURL('**/messenger/chats*')
  await page.getByRole('heading', { name: 'Мессенджер' }).waitFor()
  assert.ok(scripts.has(chunkOf('features/messenger/MessengerScreen.vue')))
  for (const [url, name] of [
    ['/register', 'Создать аккаунт'],
    ['/verify-email', 'Подтверждение почты'],
    ['/storefront', 'Тарифы FlexCRM'],
  ]) {
    await page.goto(url)
    await page.getByRole('heading', { name, exact: true }).waitFor()
  }
  assert.deepEqual(errors, [])
  console.log('Login, recovery, second factor, workspace selection and messenger passed')
} finally {
  await browser.close()
}
