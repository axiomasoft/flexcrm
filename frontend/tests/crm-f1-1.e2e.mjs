import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { readFile, realpath, writeFile } from 'node:fs/promises'
import { relative, resolve } from 'node:path'
import { contrastWCAG22Ratio } from '@themeply/colors'
import { chromium, request } from 'playwright'

const {
  CRM_TEST_BASE_URL: origin,
  CRM_TEST_MODE: mode,
  CRM_FIXTURE_MANIFEST: manifest,
  CRM_F11_OUTPUT: output,
  CRM_F11_STAGE: stage = 'candidate',
  FLEXCRM_TEST_RUN_ID: runId,
  FLEXCRM_PROFILE: profile,
} = process.env
const frontend = resolve(import.meta.dirname, '..')
const uuid = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/
assert.ok(output && profile === 'm1-mvp' && ['before', 'candidate', 'rollback', 'showcase'].includes(stage))
const out = await realpath(output)
assert.ok(relative(resolve(frontend, '..'), out).startsWith('../'), 'Evidence directory must be outside checkout')

async function fixture() {
  assert.ok(['local', 'product'].includes(mode) && manifest && /^[a-f0-9]{8}$/.test(runId))
  const value = JSON.parse(await readFile(manifest, 'utf8'))
  assert.ok(value.synthetic === true && value.environment === 'testing' && value.run_id === runId)
  assert.ok(value.origins[mode] === origin && value.origins.local !== value.origins.product)
  for (const address of Object.values(value.origins)) assert.match(address, /^http:\/\/127\.0\.0\.1:[1-9][0-9]*$/)
  assert.equal(value.north.account, value.south.account)
  assert.notEqual(value.north.account, value.west.account)
  assert.equal(new Set([value.north.company, value.south.company, value.west.company]).size, 3)
  for (const { account, company, database } of [value.north, value.south, value.west]) {
    assert.match(account, uuid)
    assert.match(company, uuid)
    assert.equal(database, 'acc_' + account.replaceAll('-', '').slice(0, 16) + '_sim_' + runId + '_test')
  }
  assert.match(value.actors.anna.email, /^[^@]+@[^@]+\.test$/)
  assert.match(value.objects.task, uuid)
  return value
}

const checks = []
async function authenticate({ actors, north }) {
  const client = await request.newContext({
    baseURL: origin, maxRedirects: 0,
    extraHTTPHeaders: { Origin: origin, Referer: origin + '/login', Accept: 'application/json' },
  })
  try {
    assert.equal((await client.get('/sanctum/csrf-cookie')).status(), 204)
    const csrf = (await client.storageState()).cookies.find(({ name }) => name === 'XSRF-TOKEN')
    assert.ok(csrf)
    const operationId = randomUUID()
    const result = await client.post('/api/v1/auth/login', {
      headers: { 'X-XSRF-TOKEN': decodeURIComponent(csrf.value), 'Idempotency-Key': operationId },
      data: { email: actors.anna.email, password: actors.anna.password, device_name: 'S06 display' },
    })
    assert.ok(result.ok(), 'Synthetic login HTTP ' + result.status())
    const body = await result.json()
    assert.ok(body.accounts?.some((item) => item.account_id === north.account && item.last_company_id === north.company))
    checks.push({ operationId, operation: 'auth.login', status: result.status(), bound: true })
    return client.storageState()
  } finally {
    await client.dispose()
  }
}

async function active(page, locator) {
  await locator.waitFor()
  await page.waitForFunction((node) => document.activeElement === node, await locator.elementHandle())
}

async function screenshot(page, name) {
  await page.screenshot({ path: resolve(out, name + '.png'), animations: 'disabled', caret: 'hide' })
}

async function verifyCompanyDensity(page, toggle, { north, south }) {
  const bootPath = '**/api/v1/ui/bootstrap'
  const release = Promise.withResolvers()
  await page.route(bootPath, async (route) => {
    await release.promise
    await route.continue()
  }, { times: 1 })

  try {
    await page.getByRole('button', { name: /Север/ }).click()
    const held = page.waitForRequest(bootPath)
    await page.getByText('Юг', { exact: true }).click()
    await held
    assert.equal(await toggle.getAttribute('aria-pressed'), 'false')
  } finally {
    release.resolve()
  }
  await page.waitForURL((url) => url.searchParams.get('company') === south.company)
  await page.getByRole('button', { name: /Юг/ }).waitFor()
  assert.equal(await toggle.getAttribute('aria-pressed'), 'false')
  await page.getByRole('button', { name: /Юг/ }).click()
  await page.getByText('Север', { exact: true }).click()
  await page.waitForURL((url) => url.searchParams.get('company') === north.company)
  await page.waitForFunction(() => document.querySelector('[data-display-density]')?.getAttribute('data-display-density') === 'compact')
  assert.equal(await toggle.getAttribute('aria-pressed'), 'true')
  checks.push({ operation: 'fx.density.company', resetWhilePending: true, restoredOnReturn: true })
}

async function loadWorkspace(page, navigate, heading, row) {
  const view = page.waitForResponse((response) =>
    new URL(response.url()).pathname === '/api/v1/ui/workspace/view')
  await navigate()
  await heading.waitFor()
  const response = await view
  const status = response.status()
  if (mode === 'local') {
    assert.equal(status, 200)
    await row.waitFor()
  } else {
    assert.equal(status, 404)
    await page.getByRole('main').getByRole('alert').waitFor()
    assert.equal(await page.getByRole('table').locator('tbody tr').count(), 0)
  }
  return status
}

async function verifyMobileOverflow(page) {
  const more = page.getByRole('button', { name: 'Ещё разделы', exact: true })
  await more.waitFor()
  const visible = await more.evaluate((button) => {
    const track = button.parentElement
    const { left, top, width, height } = button.getBoundingClientRect()
    const hit = document.elementFromPoint(left + width / 2, top + height / 2)
    return track.scrollLeft === 0 && button.contains(hit)
  })
  assert.ok(visible, 'Section overflow trigger must be reachable before scrolling')
  const option = page.getByText(mode === 'local' ? 'Проекты' : 'Доступ и роли', { exact: true })
    .filter({ visible: true })
  await more.tap()
  await option.waitFor()
  await page.keyboard.press('Escape')
  await option.waitFor({ state: 'hidden' })
  await more.focus()
  await page.keyboard.press('Enter')
  await option.waitFor()
  await page.keyboard.press('Escape')
  await option.waitFor({ state: 'hidden' })
  await active(page, more)
  checks.push({ operation: 'fx.mobile.section.overflow', width: 390, touchOpened: true, keyboardOpened: true, returnedFocus: true })
}

async function runLive(browser) {
  const data = await fixture()
  const storageState = await authenticate(data)
  const isCandidate = stage === 'candidate'
  for (const width of [1280, 390]) {
    const context = await browser.newContext({
      baseURL: origin, storageState, viewport: { width, height: 900 }, hasTouch: width === 390,
      locale: 'ru-RU', timezoneId: 'Europe/Moscow', reducedMotion: 'reduce', serviceWorkers: 'block',
    })
    try {
      const page = await context.newPage()
      const errors = []
      page.on('pageerror', (error) => errors.push(error.name))
      await page.clock.setFixedTime(new Date('2026-12-17T17:00:00+04:00'))
      const path = mode === 'local' ? '/work/tasks' : '/admin/organization'
      const boot = page.waitForResponse((response) =>
        new URL(response.url()).pathname === '/api/v1/ui/bootstrap')
      const heading = page.getByRole('heading', { name: mode === 'local' ? 'Задачи' : 'Структура компании', exact: true })
      const row = page.getByRole('button', { name: data.objects.northTitle, exact: true })
      const workspaceStatus = await loadWorkspace(page, () => page.goto(path), heading, row)
      const bootstrap = await boot
      const { tenant, context: scope } = await bootstrap.json()
      assert.equal(bootstrap.status(), 200)
      assert.equal(tenant.account_id, data.north.account)
      assert.equal(scope.company_id, data.north.company)
      assert.equal(scope.active_role_id, data.actors.anna.role)
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width)
      const toggle = page.getByRole('button', { name: 'Компактные строки' })
      const mobileMenu = page.getByRole('button', { name: 'Открыть меню разделов' })
      const mobile = width === 390
      if (isCandidate) {
        if (mobile) await mobileMenu.tap()
        assert.equal(await toggle.getAttribute('aria-pressed'), 'false')
        await toggle.click()
        assert.equal(await toggle.getAttribute('aria-pressed'), 'true')
        if (mobile) await page.keyboard.press('Escape')
        await loadWorkspace(page, () => page.reload(), heading, row)
        await page.waitForFunction(() => document.querySelector('[data-display-density]')?.getAttribute('data-display-density') === 'compact')
        if (mobile) await mobileMenu.tap()
        assert.equal(await toggle.getAttribute('aria-pressed'), 'true')
        if (mobile) {
          await page.keyboard.press('Escape')
          await toggle.waitFor({ state: 'hidden' })
        }
      } else {
        assert.equal(await toggle.count(), 0)
      }
      await screenshot(page, [stage, mode, width].join('-'))
      checks.push({ operation: 'org.ui.bootstrap', status: bootstrap.status(), width, stage, scopeVerified: true, workspaceStatus })
      if (mobile) await verifyMobileOverflow(page)
      if (isCandidate && mode === 'local') {
        const tableRow = page.getByRole('row').filter({ has: row })
        const rowHeight = (await tableRow.boundingBox()).height
        const hitHeight = (await row.boundingBox()).height
        const rowFitsDensity = width === 1280 ? rowHeight >= 40 && rowHeight <= 44 : rowHeight >= 48 && rowHeight <= 56
        assert.ok(rowFitsDensity && (width !== 390 || hitHeight >= 44), 'Task row/control height: ' + rowHeight + '/' + hitHeight)
        const panel = page.getByRole('dialog', { name: 'Задача' })
        await row.click()
        await panel.waitFor()
        await page.keyboard.press('Escape')
        await panel.waitFor({ state: 'hidden' })
        await active(page, row)
        await row.click()
        await panel.waitFor()
        await page.reload()
        await panel.waitFor()
        await page.keyboard.press('Escape')
        await panel.waitFor({ state: 'hidden' })
        checks.push({ operation: 'workspace.task.panel', width, rowHeight, hitHeight, directOpen: true, reopened: true, escape: true, returnedFocus: true })
        if (width === 1280) await verifyCompanyDensity(page, toggle, data)
      }
      assert.deepEqual(errors, [])
    } finally {
      await context.close()
    }
  }
}

const showcase = `
<script setup>
import { computed, nextTick, ref, watchEffect } from 'vue'
import { serializeThemeCss } from '@themeply/core'
import { resolvedFlexTheme } from '#theme'
import { useAppNaiveTheme } from '~/composables/useAppNaiveTheme'
import { FxConfigProvider, FxDropdown, FxTable } from '~/components/ui/controls'
import FxButton from '~/components/ui/FxButton.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import FxSearchInput from '~/components/ui/FxSearchInput.vue'
import FxSelectionBar from '~/components/ui/FxSelectionBar.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import FxViewBar from '~/components/ui/FxViewBar.vue'
import '~/assets/styles/main.scss'
import '~/assets/styles/_workspace.scss'

const css = document.createElement('style')
css.textContent = serializeThemeCss(resolvedFlexTheme, { emitCustomMedia: false })
document.head.append(css)
const dark = ref(false)
watchEffect(() => { document.documentElement.dataset.theme = dark.value ? 'dark' : 'light' })
const brand = ref(false)
const patch = computed(() => brand.value ? {
  '--color-bg-elevated': dark.value ? '#183735' : '#f0fdfa',
  '--color-bg-subtle': dark.value ? '#132d2b' : '#ccfbf1',
  '--color-action-primary': dark.value ? '#5eead4' : '#115e59',
  '--color-action-primary-hover': dark.value ? '#99f6e4' : '#134e4a',
  '--color-action-primary-pressed': dark.value ? '#2dd4bf' : '#133d39',
  '--color-on-primary': dark.value ? '#092722' : '#ffffff',
  '--color-focus-ring': dark.value ? '#5eead4' : '#115e59',
} : undefined)
const { naiveTheme, naiveOverrides } = useAppNaiveTheme(dark, patch)
const view = ref('table')
const views = [
  { id: 'table', label: 'Таблица', icon: 'list' },
  { id: 'timeline', label: 'Лента', disabled: true },
  { id: 'grid', label: 'Сетка', icon: 'grid' },
]
const menu = ref(false)
const menuResult = ref('')
const search = ref('')
const selected = ref(false)
const record = ref(true)
const status = ref('ready')
const panel = ref(false)
const list = ref(null)
const retries = ref(0)
const visible = computed(() => record.value && 'Контрольный документ'.includes(search.value))
const surfaceState = computed(() => status.value === 'ready' && !visible.value ? 'empty' : status.value)
async function remove() {
  record.value = false
  selected.value = false
  await nextTick()
  list.value.focus()
}
async function clear() {
  selected.value = false
  await nextTick()
  list.value.focus()
}
function retry() {
  retries.value++
  status.value = 'pending'
}
</script>

<template>
  <FxConfigProvider :theme="naiveTheme" :theme-overrides="naiveOverrides">
    <main data-display-density="compact" style="padding: var(--spacing-md)">
      <div class="fx-work stack">
      <FxPageHeader title="Рабочие материалы" description="Документы команды" eyebrow="Рабочее пространство">
        <template #primary><FxButton type="primary" data-testid="primary" @click="panel = true">Открыть панель</FxButton></template>
        <template #actions>
          <FxDropdown
            trigger="click"
            v-model:show="menu"
            :options="[{ label: 'Действие витрины', key: 'preview' }]"
            @select="(key) => menuResult = key"
          >
            <FxButton :aria-expanded="menu">Ещё</FxButton>
          </FxDropdown>
        </template>
        <template #search><FxSearchInput v-model="search" placeholder="Поиск материалов" /></template>
        <template #tabs><FxViewBar v-model="view" :options="views" label="Вид материалов" /></template>
      </FxPageHeader>
      <FxSelectionBar
        :count="selected ? 1 : 0"
        label="Выбрано"
        :actions="[
          { id: 'share', label: 'Поделиться', disabled: true, reason: 'Нет права делиться' },
          { id: 'remove', label: 'Удалить выбранное' },
        ]"
        @action="remove"
        @clear="clear"
      />
      <div ref="list" tabindex="-1" role="group" aria-label="Список материалов">
        <FxSurface :state="surfaceState" label="Материалы" @retry="retry">
          <FxTable v-if="view === 'table'" data-testid="material-table" :bordered="false">
            <thead><tr><th>Название</th><th>Состояние</th></tr></thead>
            <tbody><tr>
              <td><FxButton text :aria-pressed="selected" @click="selected = !selected">Контрольный документ</FxButton></td>
              <td>Доступен</td>
            </tr></tbody>
          </FxTable>
          <ul v-else><li>Контрольный документ</li></ul>
          <template #empty>
            <p>{{ search ? 'По запросу ничего не найдено' : 'Материалов пока нет' }}</p>
          </template>
        </FxSurface>
      </div>
      <div class="tools" style="margin-top: var(--spacing-md)">
        <FxButton @click="status = 'error'">Сбой загрузки</FxButton>
        <FxButton @click="status = 'ready'">Получить ответ</FxButton>
        <output v-if="retries">Повторы: {{ retries }}</output>
        <output v-if="menuResult">Команда выполнена</output>
      </div>
      <FxSheet :show="panel" title="Проверка оформления" @close="panel = false">
        <FxButton @click="dark = !dark">Переключить тему</FxButton>
        <FxButton @click="brand = !brand">Переключить бренд</FxButton>
      </FxSheet>
      </div>
    </main>
  </FxConfigProvider>
</template>
`

async function buildShowcase() {
  const { createRequire } = await import('node:module')
  const { default: vue } = await import('@vitejs/plugin-vue')
  const { build } = await import(createRequire(import.meta.resolve('@vitejs/plugin-vue')).resolve('vite'))
  const entry = resolve(frontend, 'tests/fx-showcase.entry.js')
  const component = resolve(frontend, 'tests/fx-showcase.vue')
  const result = await build({
    root: frontend,
    configFile: false,
    logLevel: 'error',
    define: { 'process.env.NODE_ENV': JSON.stringify('production') },
    resolve: { alias: { '~': resolve(frontend, 'app'), '#theme': resolve(frontend, 'theme/theme.config.ts') } },
    plugins: [{
      name: 'flexcrm-f1-1-showcase',
      resolveId: (id) => [entry, component].includes(id) ? id : null,
      load(id) {
        if (id === component) return showcase
        if (id === entry) return `import { createApp } from 'vue';
          import Showcase from '${component}';
          createApp(Showcase).mount('#__nuxt');`
      },
    }, vue()],
    build: { write: false, lib: { entry, name: 'FxShowcase', formats: ['iife'] } },
  })
  const bundle = result[0].output
  return {
    js: bundle.find((entry) => entry.type === 'chunk').code,
    css: bundle.find((entry) => entry.fileName.endsWith('.css')).source,
  }
}

async function openShowcase(browser, bundle, width) {
  const address = 'http://localhost'
  const context = await browser.newContext({
    baseURL: address, viewport: { width, height: 900 }, hasTouch: width === 390,
    locale: 'ru-RU', timezoneId: 'Europe/Moscow', reducedMotion: 'reduce', serviceWorkers: 'block',
  })
  const page = await context.newPage()
  const errors = []
  page.on('pageerror', (error) => errors.push(error.message))
  page.on('requestfailed', (request) => errors.push(new URL(request.url()).pathname + ': ' + request.failure()?.errorText))
  await page.route('**/*', (route) => {
    const url = new URL(route.request().url())
    if (url.origin !== address) return route.abort()
    if (url.pathname === '/showcase.js') return route.fulfill({ contentType: 'text/javascript', body: bundle.js })
    if (url.pathname === '/showcase.css') return route.fulfill({ contentType: 'text/css', body: bundle.css })
    if (url.pathname === '/showcase') return route.fulfill({ contentType: 'text/html', body: `
      <!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
      <link rel="stylesheet" href="/showcase.css"><div id="__nuxt"></div><script src="/showcase.js"></script>` })
    return route.abort()
  })
  await page.goto('/showcase')
  return { context, page, errors }
}

async function verifyTheme(page, drawer, width) {
  const readColors = () => page.evaluate(() => {
    function color(selector) {
      const element = document.querySelector(selector)
      return getComputedStyle(element).backgroundColor
    }
    return {
      command: color('[data-testid="primary"]'),
      ink: getComputedStyle(document.querySelector('[data-testid="primary"]')).color,
      surface: color('.fx-surface'),
      view: color('.fx-view-bar'),
      selection: color('.fx-selection-bar'),
      popup: color('[role="dialog"]'),
    }
  })
  const previous = await readColors()
  assert.equal(previous.surface, previous.popup)
  assert.equal(await drawer.evaluate((node) => !document.querySelector('main').contains(node)), true)
  const waitForCommand = (color) => page.waitForFunction(
    (expected) => getComputedStyle(document.querySelector('[data-testid="primary"]')).backgroundColor === expected,
    color,
  )
  const appearance = drawer.getByRole('button', { name: 'Переключить тему' })
  const brand = drawer.getByRole('button', { name: 'Переключить бренд' })
  await appearance.click()
  await waitForCommand('rgb(56, 155, 255)')
  const dark = await readColors()
  assert.equal(dark.surface, dark.popup)
  for (const key of Object.keys(previous)) assert.notEqual(dark[key], previous[key], key)
  await screenshot(page, 'showcase-popup-dark-' + width)
  await brand.click()
  await waitForCommand('rgb(94, 234, 212)')
  const branded = await readColors()
  assert.equal(branded.surface, branded.popup)
  for (const key of Object.keys(dark)) assert.notEqual(branded[key], dark[key], key)
  await screenshot(page, 'showcase-popup-branded-' + width)
  await brand.click()
  await waitForCommand(dark.command)
  assert.deepEqual(await readColors(), dark)
  await appearance.click()
  await waitForCommand(previous.command)
  assert.deepEqual(await readColors(), previous)
  const contrast = [previous, dark, branded].map(({ ink, command }) => contrastWCAG22Ratio(ink, command))
  assert.ok(contrast.every((ratio) => ratio >= 4.5))
  return { previous, dark, branded, contrast }
}

async function runShowcase(browser) {
  const bundle = await buildShowcase()
  for (const width of [390, 768, 1280, 1440, 1920]) {
    const { context, page, errors } = await openShowcase(browser, bundle, width)
    try {
      const heading = page.getByRole('heading', { name: 'Рабочие материалы', exact: true })
      const primary = page.getByTestId('primary')
      const menu = page.getByRole('button', { name: 'Ещё', exact: true })
      const search = page.getByRole('textbox', { name: 'Поиск материалов' })
      const tableView = page.getByRole('radio', { name: 'Таблица' })
      const gridView = page.getByRole('radio', { name: 'Сетка' })
      const documentRow = page.getByRole('button', { name: 'Контрольный документ' })
      const list = page.getByRole('group', { name: 'Список материалов' })
      await heading.waitFor({ timeout: 5000 }).catch((error) => {
        assert.deepEqual(errors, [])
        throw error
      })
      assert.equal(await heading.count(), 1)
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width)
      const rowHeight = (await page.getByRole('row').filter({ has: documentRow }).boundingBox()).height
      assert.ok(width === 390 ? rowHeight >= 44 && rowHeight <= 56 : rowHeight >= 40 && rowHeight <= 44, 'Showcase row height: ' + rowHeight)
      if (width === 390) {
        assert.ok((await primary.boundingBox()).height >= 44)
        assert.ok((await documentRow.boundingBox()).height >= 44)
      }
      await screenshot(page, 'showcase-' + width)
      checks.push({ operation: 'fx.layout', width, rowHeight })
      if (width !== 390 && width !== 1280) continue

      await heading.focus()
      await page.keyboard.press('Tab')
      await active(page, primary)
      await page.keyboard.press('Tab')
      await active(page, menu)
      await page.keyboard.press('Enter')
      await page.getByText('Действие витрины', { exact: true }).waitFor()
      await page.keyboard.press('Escape')
      await page.getByText('Действие витрины', { exact: true }).waitFor({ state: 'hidden' })
      await active(page, menu)
      await page.keyboard.press('Enter')
      await page.getByText('Действие витрины', { exact: true }).waitFor()
      await page.keyboard.press('ArrowDown')
      await page.keyboard.press('Enter')
      await page.getByText('Команда выполнена').waitFor()
      await page.keyboard.press('Tab')
      await active(page, search)
      await page.keyboard.press('Tab')
      await active(page, tableView)
      const focus = await tableView.evaluate((radio) => getComputedStyle(radio.nextElementSibling).outlineStyle)
      assert.equal(focus, 'solid')
      await page.keyboard.press('ArrowRight')
      assert.equal(await gridView.isChecked(), true)
      assert.equal(await page.getByRole('radio', { name: 'Лента' }).isDisabled(), true)
      await page.keyboard.press('ArrowLeft')
      assert.equal(await tableView.isChecked(), true)

      await documentRow.click()
      await search.fill('Контрольный')
      const selection = page.getByRole('group', { name: 'Выбрано', exact: true })
      await selection.getByText('Выбрано: 1', { exact: true }).waitFor()
      assert.equal(await selection.getByRole('button', { name: 'Поделиться' }).isDisabled(), true)
      await selection.getByText('Нет права делиться', { exact: true }).waitFor()
      const popup = page.getByRole('dialog', { name: 'Проверка оформления' })
      await primary.click()
      await popup.waitFor()
      await screenshot(page, 'showcase-popup-light-' + width)
      const colors = await verifyTheme(page, popup, width)
      await page.keyboard.press('Escape')
      await popup.waitFor({ state: 'hidden' })
      await active(page, primary)
      assert.equal(await search.inputValue(), 'Контрольный')
      await primary.click()
      await popup.waitFor()
      await page.keyboard.press('Escape')
      await popup.waitFor({ state: 'hidden' })
      await active(page, primary)
      await selection.getByRole('button', { name: 'Снять выделение' }).click()
      await active(page, list)
      await selection.waitFor({ state: 'hidden' })

      await search.fill('Нет такого материала')
      await page.getByText('По запросу ничего не найдено', { exact: true }).waitFor()
      await screenshot(page, 'showcase-empty-search-' + width)
      await search.fill('')
      await documentRow.waitFor()
      await page.getByRole('button', { name: 'Сбой загрузки' }).click()
      await page.getByRole('alert').filter({ hasText: 'Не удалось загрузить данные' }).waitFor()
      assert.equal(await page.getByText('Контрольный документ', { exact: true }).count(), 0)
      await screenshot(page, 'showcase-error-' + width)
      await page.getByRole('button', { name: 'Повторить' }).click()
      await page.getByText('Загрузка…').waitFor()
      await page.getByText('Повторы: 1').waitFor()
      await screenshot(page, 'showcase-pending-' + width)
      await page.getByRole('button', { name: 'Получить ответ' }).click()
      await documentRow.click()
      await screenshot(page, 'showcase-selected-' + width)
      await selection.getByRole('button', { name: 'Удалить выбранное' }).click()
      await active(page, list)
      await page.getByText('Материалов пока нет', { exact: true }).waitFor()
      await selection.waitFor({ state: 'hidden' })
      assert.deepEqual(errors, [])
      checks.push({ operation: 'fx.interaction', width, keyboard: true, focus: true, disabled: true, empty: true, retry: 1, staleHidden: true, colors })
    } finally {
      await context.close()
    }
  }
}

const browser = await chromium.launch({
  args: ['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1'],
})
try {
  if (stage !== 'showcase') await runLive(browser)
  if (stage === 'showcase' || (stage === 'candidate' && mode === 'local')) await runShowcase(browser)
  await writeFile(resolve(out, [stage, mode ?? 'isolated', 'checks.json'].join('-')), JSON.stringify(checks, null, 2) + '\n')
  console.log('F1.1 ' + stage + ' checks: ' + checks.length)
} finally {
  await browser.close()
}
