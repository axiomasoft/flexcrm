import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { createRequire } from 'node:module'
import { mkdirSync, mkdtempSync, readFileSync, realpathSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { chromium } from 'playwright'

const fixture = join(import.meta.dirname, 'fixtures/office-packages')
const out = process.env.FLEXCRM_F17_ARTIFACTS || mkdtempSync(join(tmpdir(), 'flexcrm-f17-'))
mkdirSync(out, { recursive: true })
const chunks = JSON.parse(readFileSync(join(fixture, '.nuxt/office-chunks.json'), 'utf8'))
const byFile = new Map(chunks.map((chunk) => [chunk.file, chunk]))
const entry = new Set(chunks.filter((chunk) => chunk.entry).map((chunk) => chunk.file))
assert.ok(entry.size > 0, 'Fixture entry was not built')
for (const file of entry) {
  for (const dep of byFile.get(file).imports) entry.add(dep)
}

const chatChunks = chunks.filter(({ modules }) =>
  modules.some((id) => id.includes('/node_modules/@axiomasoft/chatom/')),
)
const chatVue = chatChunks.find(({ modules }) =>
  modules.some((id) => id.endsWith('/@axiomasoft/chatom/dist/vue/index.js')),
)
const driveChunks = chunks.filter(({ modules }) =>
  modules.some((id) => id.includes('/node_modules/@vaulter/vue/')),
)
assert.ok(chatVue && driveChunks.length, 'Fixture must build both public packages')
for (const { file } of [...chatChunks, ...driveChunks]) {
  assert.ok(!entry.has(file), `Office package in the entry graph: ${file}`)
}

const require = createRequire(import.meta.url)
const consumers = ['@axiomasoft/chatom/vue', '@vaulter/vue', '@vaulter/vue-collaboration']
const vue = new Set([realpathSync(require.resolve('vue'))])
for (const consumer of consumers) {
  vue.add(realpathSync(createRequire(import.meta.resolve(consumer)).resolve('vue')))
}
assert.equal(vue.size, 1, 'Consumers must resolve the same Vue')
const runtimeCore = new Set(
  chunks.flatMap(({ modules }) =>
    modules.filter((id) => id.endsWith('/@vue/runtime-core/dist/runtime-core.esm-bundler.js')),
  ),
)
assert.equal(runtimeCore.size, 1, 'Bundle must have exactly one Vue runtime-core')
const officeFiles = new Set([...chatChunks, ...driveChunks].map(({ file }) => file))

function startFixture() {
  const server = spawn(process.execPath, [join(fixture, '.output/server/index.mjs')], {
    env: { ...process.env, HOST: '127.0.0.1', PORT: '0' },
    stdio: ['ignore', 'pipe', 'pipe'],
  })
  let log = ''
  const ready = new Promise((resolve, reject) => {
    const timeout = setTimeout(() => reject(new Error('Fixture did not bind: ' + log)), 15_000)
    server.once('error', reject)
    server.once('exit', (code) => {
      clearTimeout(timeout)
      reject(new Error(`Fixture exited with ${code}: ${log}`))
    })
    server.stderr.on('data', (data) => { log += data })
    server.stdout.on('data', (data) => {
      log += data
      const origin = log.match(/Listening on (http:\/\/127\.0\.0\.1:\d+)/)?.[1]
      if (origin) {
        clearTimeout(timeout)
        resolve(origin)
      }
    })
  })
  return { server, ready }
}

async function styles(surface) {
  return surface.evaluate((root) => {
    const style = (selector) => getComputedStyle(root.querySelector(selector))
    const form = style('.chatom-message-input')
    const composer = style('textarea')
    const send = style('[data-testid=composer-send]')
    const list = style('.vaulter-node-list')
    const row = style('.vaulter-node-list__item')
    const action = style('.vaulter-node-list__item button')
    return {
      chatSurface: form.backgroundColor,
      chatText: composer.color,
      chatBg: composer.backgroundColor,
      chatBorder: composer.borderColor,
      chatAccent: send.backgroundColor,
      chatActionText: send.color,
      driveSurface: list.backgroundColor,
      driveText: list.color,
      driveBorder: action.borderColor,
      driveRadius: action.borderRadius,
      selection: row.backgroundColor,
      rowHeight: row.minHeight,
      rowRadius: row.borderRadius,
    }
  })
}

function checkStylePair(actual, palette) {
  assert.equal(actual.chatSurface, palette.surface)
  assert.equal(actual.driveSurface, palette.surface)
  assert.equal(actual.chatText, palette.text)
  assert.equal(actual.driveText, palette.text)
  assert.equal(actual.chatBg, palette.background)
  assert.equal(actual.chatBorder, palette.border)
  assert.equal(actual.driveBorder, palette.border)
  assert.equal(actual.chatAccent, palette.accent)
  assert.equal(actual.chatActionText, palette.buttonColor)
  assert.equal(actual.rowRadius, '12px')
  assert.equal(actual.driveRadius, '12px')
  assert.equal(actual.rowHeight, '44px')
}

const palettes = {
  northLight: { surface: 'rgb(240, 249, 255)', text: 'rgb(23, 37, 84)', background: 'rgb(239, 246, 255)',
    border: 'rgb(191, 219, 254)', accent: 'rgb(29, 78, 216)', buttonColor: 'rgb(255, 255, 255)' },
  northDark: { surface: 'rgb(30, 58, 138)', text: 'rgb(239, 246, 255)', background: 'rgb(23, 37, 84)',
    border: 'rgb(96, 165, 250)', accent: 'rgb(147, 197, 253)', buttonColor: 'rgb(23, 37, 84)' },
  southLight: { surface: 'rgb(255, 251, 235)', text: 'rgb(69, 26, 3)', background: 'rgb(254, 252, 232)',
    border: 'rgb(253, 230, 138)', accent: 'rgb(146, 64, 14)', buttonColor: 'rgb(255, 255, 255)' },
  southDark: { surface: 'rgb(69, 26, 3)', text: 'rgb(254, 243, 199)', background: 'rgb(66, 32, 6)',
    border: 'rgb(217, 119, 6)', accent: 'rgb(251, 191, 36)', buttonColor: 'rgb(66, 32, 6)' },
  fallbackLight: { surface: 'rgb(255, 255, 255)', text: 'rgb(31, 41, 55)', background: 'rgb(248, 250, 252)',
    border: 'rgb(226, 232, 240)', accent: 'rgb(37, 99, 235)', buttonColor: 'rgb(255, 255, 255)' },
  fallbackDark: { surface: 'rgb(30, 41, 59)', text: 'rgb(241, 245, 249)', background: 'rgb(15, 23, 42)',
    border: 'rgb(71, 85, 105)', accent: 'rgb(147, 197, 253)', buttonColor: 'rgb(15, 23, 42)' },
}

const { server, ready } = startFixture()
let browser
try {
  const origin = await ready
  browser = await chromium.launch()
  const page = await browser.newPage({ baseURL: origin, viewport: { width: 1440, height: 900 } })
  const errors = []
  const loginRequests = []
  page.on('pageerror', (error) => errors.push(error.message))
  const observeLogin = (request) => loginRequests.push(new URL(request.url()).pathname.slice(1))
  page.on('request', observeLogin)
  await page.goto('/login', { waitUntil: 'networkidle' })
  await page.getByRole('heading', { name: 'Sign in' }).waitFor()
  page.off('request', observeLogin)
  assert.ok(loginRequests.some((file) => entry.has(file)), 'No client entry loaded on /login')
  assert.ok(loginRequests.every((file) => !officeFiles.has(file)), 'Office package requested on /login')

  const full = page.getByTestId('page')
  const panel = page.getByTestId('panel')
  const trigger = page.getByRole('button', { name: 'Open office panel' })
  const editor = (surface) => surface.getByTestId('composer-input')
  const rows = (surface) => surface.locator('.vaulter-node-list__item')
  const pair = async (label, left, right) => {
    await page.evaluate(async () => {
      await new Promise((resolve) => requestAnimationFrame(resolve))
      const transitions = document.getAnimations().filter((animation) => animation instanceof CSSTransition)
      await Promise.allSettled(transitions.map((animation) => animation.finished))
    })
    const actual = { page: await styles(full), panel: await styles(panel) }
    checkStylePair(actual.page, palettes[left])
    checkStylePair(actual.panel, palettes[right])
    assert.notEqual(actual.page.selection, actual.panel.selection)
    return [label, actual]
  }
  await page.goto('/')
  await editor(full).fill('Page draft')
  await rows(full).first().click()
  await rows(full).last().click({ modifiers: ['Control'] })
  await page.screenshot({ path: join(out, 'page-north-light.png') })
  await trigger.click()
  await editor(panel).fill('Panel draft')
  await rows(panel).first().getByText('Roadmap', { exact: true }).click()
  assert.equal(await rows(panel).first().getAttribute('aria-selected'), 'true')
  const before = await pair('north', 'northLight', 'northDark')
  await page.screenshot({ path: join(out, 'panel-north-dark.png') })
  const fullNode = await editor(full).elementHandle()
  const panelNode = await editor(panel).elementHandle()
  const listNode = await rows(panel).first().elementHandle()
  await panel.getByRole('button', { name: 'Switch theme' }).click()
  await panel.getByRole('button', { name: 'Switch brand' }).click()
  const after = await pair('south', 'southDark', 'southLight')
  await page.screenshot({ path: join(out, 'panel-south-light.png') })
  await panel.getByRole('button', { name: 'Switch list layout' }).click()
  const dimensions = (surface) => surface.locator('.vaulter-node-list__items').evaluate((list) => ({
    width: list.getBoundingClientRect().width,
    columns: getComputedStyle(list).gridTemplateColumns.split(' ').map(Number.parseFloat),
    rowHeight: list.firstElementChild.getBoundingClientRect().height,
  }))
  const defaultPanel = await dimensions(panel)
  const defaultPage = await dimensions(full)
  assert.ok(defaultPanel.columns.length >= 2 && defaultPanel.columns.every((width) => width >= 180))
  await panel.evaluate((surface) => {
    surface.style.setProperty('--vaulter-tile-min', '360px')
    surface.style.setProperty('--vaulter-row-height', '84px')
  })
  const larger = await dimensions(panel)
  assert.equal(larger.width, defaultPanel.width)
  assert.ok(larger.columns.length < defaultPanel.columns.length)
  assert.ok(larger.columns.every((width) => width >= 360))
  assert.equal(larger.rowHeight, 84)
  assert.ok(larger.rowHeight > defaultPanel.rowHeight)
  assert.deepEqual(await dimensions(full), defaultPage)
  await panel.evaluate((surface) => {
    surface.style.removeProperty('--vaulter-tile-min')
    surface.style.removeProperty('--vaulter-row-height')
  })
  assert.deepEqual(await dimensions(panel), defaultPanel)
  assert.deepEqual(await dimensions(full), defaultPage)
  await page.keyboard.press('Escape')
  await panel.waitFor({ state: 'hidden' })
  assert.equal(await trigger.evaluate((button) => document.activeElement === button), true)
  await page.screenshot({ path: join(out, 'page-south-dark.png') })
  await trigger.click()
  assert.equal(await editor(panel).inputValue(), 'Panel draft')
  assert.equal(await editor(full).inputValue(), 'Page draft')
  assert.equal(await rows(full).and(full.locator('[aria-selected=true]')).count(), 2)
  assert.equal(await rows(panel).first().getAttribute('aria-selected'), 'true')
  assert.equal(await panelNode.evaluate((node) => node.isConnected), true)
  assert.equal(await fullNode.evaluate((node) => node.isConnected), true)
  assert.equal(await listNode.evaluate((node) => node.isConnected), true)
  await panel.getByRole('button', { name: 'Use package fallbacks' }).click()
  const fallback = await pair('fallback', 'fallbackDark', 'fallbackLight')
  await page.screenshot({ path: join(out, 'fallback-themes.png') })
  await panel.getByRole('button', { name: 'Switch brand' }).click()
  await panel.getByRole('button', { name: 'Switch theme' }).click()
  const restored = await pair('restored', 'northLight', 'northDark')
  assert.deepEqual(restored[1], before[1])
  assert.equal(await panelNode.evaluate((node) => node.isConnected), true)
  assert.equal(await fullNode.evaluate((node) => node.isConnected), true)
  assert.equal(await listNode.evaluate((node) => node.isConnected), true)
  assert.equal(await editor(panel).inputValue(), 'Panel draft')
  assert.equal(await editor(full).inputValue(), 'Page draft')
  assert.equal(await rows(panel).first().getAttribute('aria-selected'), 'true')

  await page.goto('/panel')
  await panel.waitFor()
  await editor(panel).waitFor()
  await page.keyboard.press('Escape')
  await panel.waitFor({ state: 'hidden' })
  assert.deepEqual(errors, [])

  const failing = await browser.newPage({ baseURL: origin })
  await failing.route(`**/${chatVue.file}`, (route) => route.abort())
  await failing.goto('/')
  await failing.getByTestId('page').getByText('Chat unavailable').waitFor()
  await failing.getByTestId('page').getByText('Roadmap', { exact: true }).click()
  assert.equal(await failing.getByTestId('page').locator('[aria-selected=true]').count(), 1)
  await failing.screenshot({ path: join(out, 'chat-chunk-failure.png') })

  writeFileSync(join(out, 'receipt.json'), JSON.stringify({
    node: process.version, vueInstances: vue.size, loginRequests,
    styles: Object.fromEntries([before, after, fallback, restored]),
    vaulterGrid: { before: defaultPanel, overridden: larger, reverted: defaultPanel },
    chatChunkFailure: 'drive selection available',
  }, null, 2) + '\n')
  console.log(`Office package browser evidence saved in ${out}`)
} finally {
  await browser?.close()
  server.kill()
}
