import assert from 'node:assert/strict'
import { execFile } from 'node:child_process'
import { randomUUID } from 'node:crypto'
import { createReadStream } from 'node:fs'
import { appendFile, readFile, realpath, stat } from 'node:fs/promises'
import { createServer } from 'node:http'
import { basename, extname, join, relative, resolve } from 'node:path'
import { setTimeout as delay } from 'node:timers/promises'
import { promisify } from 'node:util'
import { gzipSync } from 'node:zlib'
import { chromium, request } from 'playwright'
import { responses as control } from './workspaceFixture.mjs'

const {
  CRM_BASELINE_SOURCE: source,
  CRM_TEST_MODE: mode,
  CRM_TEST_BASE_URL: liveOrigin,
  CRM_FIXTURE_MANIFEST: manifest,
  CRM_BASELINE_PUBLIC: publicDir,
  CRM_BASELINE_OUTPUT: output,
  FLEXCRM_TEST_RUN_ID: run,
  FLEXCRM_PROFILE: profile,
} = process.env
assert.ok(['control', 'static', 'live'].includes(source))
assert.ok(output && publicDir && profile === 'm1-mvp' && /^[a-f0-9]{8}$/.test(run))
const out = await realpath(output)
const repository = resolve(import.meta.dirname, '../..')
assert.ok(relative(repository, out).startsWith('../'), 'Evidence directory must be outside checkout')
const root = await realpath(publicDir)
const repeats = Number(process.env.CRM_BASELINE_REPEATS ?? (source === 'control' ? 20 : 30))
assert.ok(Number.isInteger(repeats) && repeats > 0 && repeats <= 100)
const first = Number(process.env.CRM_BASELINE_FIRST ?? 0)
assert.ok(Number.isInteger(first) && first >= 0)
const allProfiles = [
  { id: 'desktop', width: 1440, height: 900, cpu: 1, rtt: 0 },
  { id: 'phone', width: 390, height: 844, cpu: 1, rtt: 0 },
  { id: 'throttled', width: 390, height: 844, cpu: 4, rtt: 80 },
]
const profiles = allProfiles.filter(({ id }) =>
  source === 'control' ? id !== 'throttled' : !process.env.CRM_BASELINE_PROFILE ||
    id === process.env.CRM_BASELINE_PROFILE,
).map((value) => source === 'control' ? { ...value, height: 900 } : value)
assert.ok(profiles.length)
const series = process.env.CRM_BASELINE_SERIES ?? 'all'
assert.ok(['all', 'task', 'drive', 'projects', 'team', 'shell', 'visual', 'control'].includes(series))
const api = '/api/v1/'
const workspace = api + 'ui/workspace/'
const date = '2026-01-01T10:00:00Z'
const title = 'S06 задача «' + 'ОченьДлинноеИмяКонтрольнойЗаписи'.repeat(5) + '»'
const description = 'S06 описание контрольной задачи'
const searchText = 'Редкий контрольный маркер'
const projectMarker = 'S06 проект 001'
const teamMarker = 'S06 сотрудник 0001'
const marker = (n) => 'S06 реплика ' + String(n).padStart(5, '0')
const folderMarker = (n) => 'S06 объект ' + String(n).padStart(5, '0')
const taskMarker = (n) => 'S06 задача ' + String(n).padStart(4, '0')
const uuid = /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/
const sample = { task: 't', title: 'Отчёт за неделю', folder: 'd' }
const stats = { assertions: 0 }
const errors = []
const mark = (value, label) => {
  assert.ok(value, label)
  stats.assertions++
}

function staticFixtures() {
  const fixtures = new Map(Object.entries(control).map(([key, value]) => ['/' + key, value]))
  if (source === 'control') return fixtures
  const base = control['api/v1/ui/workspace/view']
  const users = [base.users[0], ...Array.from({ length: 999 }, (_, i) =>
    ({ id: 'person-' + i, name: 'S06 сотрудник ' + String(i + 1).padStart(4, '0') }))]
  const projects = Array.from({ length: 100 }, (_, i) => ({
    ...base.projects[0], id: i ? 'project-' + i : 'p', drive_id: i ? 'drive-' + i : 'd',
    title: 'S06 проект ' + String(i + 1).padStart(3, '0'), task_count: 0, member_count: 1,
  }))
  const primary = { ...base.tasks[0], title, description, status: 'open', project_id: null }
  const tasks = [primary, ...Array.from({ length: 2999 }, (_, i) => ({
    ...primary, id: 'task-' + (2999 - i), title: taskMarker(2999 - i),
    description: i === 0 ? searchText : null,
  }))]
  const items = [...Array.from({ length: 9999 }, (_, i) => ({
    id: 'folder-' + i, name: folderMarker(i + 1), kind: 'folder', project: 'p',
    sequence: 0, at: date, size: 0,
  })), {
    id: 'doc', name: 'S06 документ', kind: 'document', sequence: 0, size: 0, at: date, project: 'p',
  }]
  const count = (entries) => ({ total: entries.length, size: 50 })
  const common = {
    ...base,
    chat_write: true,
    disk_write: true,
    permissions: [...base.permissions, 'tasks.task.create', 'tasks.task.edit', 'projects.project.create'],
    users: [], tasks: [], projects: [],
  }
  fixtures.set(workspace + 'view', ({ view, q, page = 1, id }) => {
    const slice = (entries) => entries.slice((page - 1) * 50, page * 50)
    if (view === 'tasks') {
      const match = tasks.filter((task) => !q || task.description?.includes(q) || task.title.includes(q))
      return { ...common, ...count(match), counts: { open: match.length, all: match.length, late: 0, done: 0 },
        users: [users[0]], projects, tasks: slice(match) }
    }
    if (view === 'task') return { ...common, users: [users[0]], tasks: tasks.filter((t) => t.id === id) }
    if (view === 'projects') {
      const match = projects.filter((project) => !q || project.title.includes(q))
      return { ...common, ...count(match), users: [users[0]], projects: slice(match) }
    }
    if (view === 'drive') return { ...common, projects }
    return { ...common, users, projects: view === 'team' ? projects : [] }
  })
  fixtures.set(workspace + 'drive', { id: 'd', path: [{ id: 'd', name: 'S06 проект 001' }], items })
  fixtures.set(workspace + 'thread', ({ before }) => {
    const end = before ? before - 1 : 20000
    const messages = Array.from({ length: Math.min(50, end) }, (_, i) => {
      const position = Math.max(1, end - 49) + i
      return { id: 'message-' + position, position, sender_id: 'u', sender_type: 'user',
        created_at: new Date(Date.parse(date) + position * 1000).toISOString(),
        body: marker(position) + (position % 3 === 0 ? ' · заметка'.repeat(14) : '') }
    })
    return { before: end > 50 ? end - 49 : null, messages }
  })
  return fixtures
}

const mime = {
  '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css',
  '.json': 'application/json', '.svg': 'image/svg+xml', '.woff2': 'font/woff2',
}
async function staticServer() {
  const fixtures = staticFixtures()
  const server = createServer(async (req, res) => {
    try {
      const { pathname } = new URL(req.url, 'http://127.0.0.1')
      if (pathname === '/sanctum/csrf-cookie') return res.writeHead(204).end()
      if (fixtures.has(pathname)) {
        const fixture = fixtures.get(pathname)
        const buffers = []
        for await (const chunk of req) buffers.push(chunk)
        const input = buffers.length ? JSON.parse(Buffer.concat(buffers)) : {}
        const body = typeof fixture === 'function' ? fixture(input) : fixture
        return res.writeHead(200, { 'Content-Type': mime['.json'], 'Cache-Control': 'no-store' }).end(JSON.stringify(body))
      }
      if (pathname.startsWith(api)) {
        errors.push('Unexpected fixture request: ' + pathname)
        return res.writeHead(404).end()
      }
      const path = resolve(root, '.' + pathname)
      assert.ok(path.startsWith(root + '/') || path === root)
      const candidates = pathname.startsWith('/_nuxt/') ? [path] : [join(path, 'index.html'), path, join(root, '200.html')]
      const file = (await Promise.all(candidates.map(async (candidate) =>
        (await stat(candidate).catch(() => null))?.isFile() ? candidate : null))).find(Boolean)
      if (!file) return res.writeHead(404).end()
      res.writeHead(200, {
        'Content-Type': mime[extname(file)] ?? 'application/octet-stream',
        'Cache-Control': pathname.startsWith('/_nuxt/') ? 'public, max-age=31536000, immutable' : 'no-store',
      })
      createReadStream(file).pipe(res)
    } catch (error) {
      errors.push(error.message)
      res.writeHead(500).end()
    }
  })
  await new Promise((ok, reject) => server.listen(0, '127.0.0.1', ok).once('error', reject))
  return { server, origin: 'http://127.0.0.1:' + server.address().port }
}

async function liveFixture() {
  assert.ok(['local', 'product'].includes(mode) && manifest && liveOrigin)
  const f = JSON.parse(await readFile(manifest, 'utf8'))
  assert.ok(f.synthetic === true && f.environment === 'testing' && f.run_id === run)
  assert.ok(f.origins[mode] === liveOrigin && f.origins.local !== f.origins.product)
  for (const origin of [f.origins.local, f.origins.product]) assert.match(origin, /^http:\/\/127\.0\.0\.1:[1-9][0-9]*$/)
  assert.ok(f.north.account === f.south.account && f.north.account !== f.west.account)
  assert.equal(new Set([f.north.company, f.south.company, f.west.company]).size, 3)
  for (const tenant of [f.north, f.south, f.west]) {
    assert.match(tenant.account, uuid)
    assert.match(tenant.company, uuid)
    assert.equal(tenant.database, 'acc_' + tenant.account.replaceAll('-', '').slice(0, 16) + '_sim_' + run + '_test')
  }
  assert.match(f.baseline.task, uuid)
  assert.match(f.baseline.folder, uuid)
  assert.equal(f.baseline.title, title)
  assert.match(f.actors.anna.email, /^[^@]+@[^@]+\.test$/)
  return f
}

async function authenticate(f) {
  const client = await request.newContext({
    baseURL: liveOrigin, maxRedirects: 0,
    extraHTTPHeaders: { Origin: liveOrigin, Referer: liveOrigin + '/login', Accept: 'application/json' },
  })
  try {
    mark((await client.get('/sanctum/csrf-cookie')).status() === 204, 'Synthetic CSRF')
    const csrf = (await client.storageState()).cookies.find(({ name }) => name === 'XSRF-TOKEN')
    mark(csrf, 'Synthetic CSRF cookie')
    const headers = { 'X-XSRF-TOKEN': decodeURIComponent(csrf.value), 'Idempotency-Key': randomUUID() }
    const result = await client.post(api + 'auth/login', {
      headers, data: { email: f.actors.anna.email, password: f.actors.anna.password, device_name: 'S06 baseline' },
    })
    mark(result.ok(), 'Synthetic login HTTP ' + result.status())
    const body = await result.json()
    mark(body.accounts?.some((item) => item.account_id === f.north.account &&
      item.last_company_id === f.north.company), 'Seed account bound to browser session')
    return client.storageState()
  } finally {
    await client.dispose()
  }
}

const f = source === 'live' ? await liveFixture() : null
const fixture = f?.baseline ?? { ...sample, title: source === 'control' ? sample.title : title }
const planned = source === 'control' ? ['control'] : mode === 'product' && f
  ? ['shell', 'visual'] : ['task', 'projects', 'drive', 'team', 'visual']
if (f && mode === 'local') planned.splice(planned.length - 1, 0, 'shell')
const scenarioNames = planned.filter((name) => series === 'all' || series === name)
assert.ok(scenarioNames.length, 'Invalid source and scenario combination')
const service = f ? { origin: liveOrigin } : await staticServer()
const browser = await chromium.launch({
  args: ['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1'],
}).catch(async (error) => {
  if (service.server) await new Promise((done) => service.server.close(done))
  throw error
})
const profileEvidence = new Map()
const scriptSizes = new Map()

async function openPage(device, storageState, scheme = 'light') {
  const context = await browser.newContext({
    baseURL: service.origin, storageState, viewport: { width: device.width, height: device.height },
    locale: 'ru-RU', timezoneId: 'Europe/Moscow', colorScheme: scheme, deviceScaleFactor: 1,
    reducedMotion: 'reduce', serviceWorkers: 'block',
  })
  const page = await context.newPage()
  // Fix dates used in labels while preserving real elapsed time and active timers.
  await page.clock.setFixedTime(new Date('2026-12-17T17:00:00+04:00'))
  page.setDefaultTimeout(device.cpu === 1 ? 20000 : 45000)
  page.on('pageerror', (error) => errors.push(error.name + ': ' + error.message.split('\n')[0]))
  const cdp = await context.newCDPSession(page)
  await cdp.send('Network.enable')
  if (device.cpu !== 1) {
    await cdp.send('Emulation.setCPUThrottlingRate', { rate: device.cpu })
    await cdp.send('Network.emulateNetworkConditions', {
      offline: false, latency: device.rtt, downloadThroughput: 15 * 1024 * 1024 / 8,
      uploadThroughput: 5 * 1024 * 1024 / 8,
    })
  }
  return { context, page, cdp }
}

function collect(cdp) {
  let phase = 'cold'
  const entries = new Map()
  cdp.on('Network.requestWillBeSent', (event) => {
    const url = new URL(event.request.url)
    if (url.origin !== service.origin) return
    entries.set(event.requestId, {
      phase, path: url.pathname.replace(/[0-9a-f-]{36}/g, '{id}'),
      type: event.type, method: event.request.method, start: event.timestamp,
    })
  })
  cdp.on('Network.requestServedFromCache', ({ requestId }) => {
    const entry = entries.get(requestId)
    if (entry) entry.cache = true
  })
  cdp.on('Network.responseReceived', (event) => {
    const entry = entries.get(event.requestId)
    if (!entry) return
    const { response } = event
    const headers = Object.fromEntries(Object.entries(response.headers).map(([k, v]) => [k.toLowerCase(), v]))
    Object.assign(entry, {
      status: response.status, cache: response.fromDiskCache || entry.cache || false,
      contentType: response.mimeType, ttfbMs: (event.timestamp - entry.start) * 1000,
    })
    if (/^[0-9a-f-]{36}$/i.test(headers['x-request-id'] ?? '')) entry.operationId = headers['x-request-id']
    if (/^\d+$/.test(headers['x-ratelimit-remaining'] ?? ''))
      entry.rateLimitRemaining = Number(headers['x-ratelimit-remaining'])
    if (response.timing?.sendEnd >= 0 && response.timing?.receiveHeadersStart >= 0)
      entry.requestToHeadersMs = response.timing.receiveHeadersStart - response.timing.sendEnd
  })
  cdp.on('Network.loadingFinished', ({ requestId, timestamp, encodedDataLength }) => {
    const entry = entries.get(requestId)
    if (entry) Object.assign(entry, { ms: (timestamp - entry.start) * 1000, bytes: encodedDataLength })
  })
  cdp.on('Network.loadingFailed', ({ requestId, canceled }) => {
    const entry = entries.get(requestId)
    if (entry) entry.failed = canceled ? 'cancelled' : 'failed'
  })
  return { stage: (value) => { phase = value }, entries: () => [...entries.values()] }
}

async function networkMetrics(entries, phase, scriptsSeen) {
  const requests = entries.filter((entry) => entry.phase === phase)
  const scripts = new Set(requests.filter(({ path, status }) => path.endsWith('.js') &&
    path.startsWith('/_nuxt/') && status < 400).map(({ path }) => path))
  const freshScripts = [...scripts].filter((path) => !scriptsSeen.has(path))
  for (const path of scripts) {
    if (!scriptSizes.has(path)) {
      const bytes = await readFile(join(root, '_nuxt', basename(path)))
      scriptSizes.set(path, gzipSync(bytes, { level: 9 }).length)
    }
    scriptsSeen.add(path)
  }
  const apis = requests.filter(({ path }) => path.startsWith(api))
  mark(apis.every(({ status }) => status !== 429 && !(status >= 500)), 'Requests stay within live budget')
  return {
    requests: requests.length, apiRequests: apis.length, scripts: scripts.size,
    newJsGzipBytes: freshScripts.reduce((total, path) => total + scriptSizes.get(path), 0),
    jsWireBytes: requests.filter(({ path }) => scripts.has(path)).reduce((sum, entry) => sum + (entry.bytes ?? 0), 0),
    apiTtfbSumMs: apis.reduce((sum, entry) => sum + (entry.ttfbMs ?? 0), 0),
  }
}

const taskUrl = source === 'control' ? '/work/tasks?project=p&status=all' : '/work/tasks?status=all'
const dialog = (page) => page.getByRole('dialog', { name: 'Задача' })
const row = (page) => page.getByRole('button', { name: fixture.title, exact: true })
const history = (page) => dialog(page).getByRole('log')
const latest = (page) => history(page).getByText(marker(20000), { exact: true })
const navigation = (page) => page.getByRole('button', { name: 'Конфиг от API' })
const scenarios = {
  task: { url: taskUrl, ready: row, input: 'Поиск по задачам', query: searchText,
    result: (page) => page.getByRole('button', { name: taskMarker(2999), exact: true }) },
  projects: { url: '/work/projects', ready: (page) => page.getByRole('button', { name: projectMarker, exact: true }),
    input: 'Найти проект', query: 'S06 проект 002',
    result: (page) => page.getByRole('button', { name: 'S06 проект 002', exact: true }) },
  drive: { url: '/drive/files?mode=list&folder=' + fixture.folder,
    ready: (page) => page.locator('a[title="' + folderMarker(1) + '"]'),
    input: 'Поиск в папке', query: folderMarker(9999),
    result: (page) => page.getByText('Объектов · 1', { exact: true }) },
  team: { url: '/admin/organization', ready: (page) => page.getByRole('row').filter({ hasText: teamMarker }),
    input: 'Найти сотрудника', query: 'S06 сотрудник 0042',
    result: (page) => page.getByRole('row').filter({ hasText: 'S06 сотрудник 0042' }) },
  shell: { url: '/my-day/today', ready: (page) => page.getByRole('heading', { name: 'Сегодня', exact: true }) },
  control: { url: taskUrl, ready: row },
}

async function scrollFrames(anchor, offset) {
  return anchor.evaluate(async (element, distance) => {
    const view = [element, ...function* () {
      for (let parent = element.parentElement; parent; parent = parent.parentElement) yield parent
    }()].find((node) => node.scrollHeight - node.clientHeight > 50 &&
      /(scroll|auto)/.test(getComputedStyle(node).overflowY)) ?? document.scrollingElement
    const max = view.scrollHeight - view.clientHeight
    const from = view.scrollTop
    const destination = from > max / 2 ? Math.max(0, from - distance) : Math.min(max, from + distance)
    const frames = []
    let previous
    let started
    await new Promise((done) => {
      function frame(at) {
        started ??= at
        if (previous !== undefined) frames.push(at - previous)
        previous = at
        const progress = Math.min(1, (at - started) / 550)
        view.scrollTop = from + (destination - from) * progress
        if (progress === 1) done()
        else requestAnimationFrame(frame)
      }
      requestAnimationFrame(frame)
    })
    return { frames, displacement: Math.abs(view.scrollTop - from), scrollHeight: view.scrollHeight }
  }, offset)
}

async function openTask(page, expectedMessages = 50) {
  const started = performance.now()
  await row(page).click()
  if (source === 'control') {
    await history(page).waitFor()
    return { openMs: performance.now() - started }
  }
  await dialog(page).getByText(description, { exact: true }).waitFor()
  const openMs = performance.now() - started
  await latest(page).waitFor()
  mark(await history(page).locator('.bubble').count() === expectedMessages, 'Expected history pages are populated')
  return { openMs, historyMs: performance.now() - started }
}

async function entered(page, scenario) {
  if (scenario === scenarios.shell) {
    const start = performance.now()
    const [response] = await Promise.all([
      page.waitForResponse((answer) => new URL(answer.url()).pathname === api + 'ui/bootstrap' && answer.status() === 200),
      page.goto(scenario.url, { waitUntil: 'commit' }),
    ])
    const boot = await response.json()
    mark(boot.context.company_id === f.north.company && boot.tenant.account_id === f.north.account &&
      boot.navigation.sidebar.length > 0, 'Signed product shell populated with the expected tenant menu')
    await scenario.ready(page).waitFor()
    return performance.now() - start
  }
  const start = performance.now()
  await page.goto(scenario.url, { waitUntil: 'commit' })
  await scenario.ready(page).waitFor()
  if (scenario === scenarios.drive) await page.getByText('Объектов · 10000', { exact: true }).waitFor()
  return performance.now() - start
}

async function measure(device, storageState, name, index) {
  const scenario = scenarios[name]
  const { page, context, cdp } = await openPage(device, storageState)
  const network = collect(cdp)
  try {
    const coldMs = await entered(page, scenario)
    const scriptsSeen = new Set()
    const cold = await networkMetrics(network.entries(), 'cold', scriptsSeen)
    if (!profileEvidence.has(device.id)) {
      profileEvidence.set(device.id, await page.locator('body').evaluate((body) => ({
        font: getComputedStyle(body).fontFamily, size: getComputedStyle(body).fontSize,
        density: getComputedStyle(document.documentElement).getPropertyValue('--density').trim(),
        devicePixelRatio: window.devicePixelRatio, viewport: [innerWidth, innerHeight],
      })))
    }
    if (name === 'control') {
      const firstPanel = await openTask(page)
      await page.keyboard.press('Escape')
      await dialog(page).waitFor({ state: 'hidden' })
      const repeatPanel = await openTask(page)
      if (index === 0) await screenshot(page, 'control-' + device.id)
      return { coldMs, ...firstPanel, repeatPanelMs: repeatPanel.openMs, cold,
        nodes: await page.locator('*').count(), network: network.entries() }
    }
    network.stage('warm')
    const warmMs = await entered(page, scenario)
    const warm = await networkMetrics(network.entries(), 'warm', scriptsSeen)
    network.stage('interaction')
    const metrics = { coldMs, warmMs, cold, warm }
    if (name === 'task') {
      Object.assign(metrics, await openTask(page))
      const older = history(page).getByRole('button', { name: 'Ранние сообщения' })
      await older.scrollIntoViewIfNeeded()
      const before = await latest(page).evaluate((el) => el.getBoundingClientRect().top)
      const paging = page.waitForResponse((response) => new URL(response.url()).pathname === workspace + 'thread')
      await older.click()
      const answer = await paging
      const data = await answer.json()
      mark(data.before === 19901 && data.messages.length === 50, 'Second page starts at position 19901')
      await history(page).getByText(marker(19901), { exact: false }).waitFor()
      metrics.older = { status: answer.status(), cursor: data.before, count: data.messages.length,
        anchorY: (await latest(page).evaluate((el) => el.getBoundingClientRect().top)) - before }
      const scroll = await scrollFrames(history(page), 3000)
      mark(scroll.displacement > 500, 'Long scroll advances within populated history')
      metrics.scroll = scroll
      await page.keyboard.press('Escape')
      await dialog(page).waitFor({ state: 'hidden' })
      const reopen = await openTask(page, 100)
      metrics.repeatPanelMs = reopen.openMs
      await page.keyboard.press('Escape')
      await dialog(page).waitFor({ state: 'hidden' })
    }
    if (name === 'drive' || name === 'projects' || name === 'team') {
      const scroll = await scrollFrames(scenario.ready(page), 4000)
      mark(scroll.displacement > 500, 'Long scroll advances within populated list')
      metrics.scroll = scroll
    }
    if (scenario.input) {
      const input = page.getByRole('textbox', { name: scenario.input })
      const start = performance.now()
      await input.fill(scenario.query)
      await input.evaluate(() => new Promise((done) => requestAnimationFrame(() => done())))
      metrics.inputPaintMs = performance.now() - start
      await scenario.result(page).waitFor()
      if (name === 'projects') await scenario.ready(page).waitFor({ state: 'hidden' })
      if (name === 'team') await scenario.ready(page).waitFor({ state: 'hidden' })
      if (name === 'task') await row(page).waitFor({ state: 'hidden' })
      metrics.inputResultMs = performance.now() - start
    }
    return { ...metrics, nodes: await page.locator('*').count(),
      interaction: await networkMetrics(network.entries(), 'interaction', scriptsSeen), network: network.entries() }
  } catch (error) {
    await write('failed', { scenario: name, profile: device.id, index, network: network.entries(),
      errors, path: new URL(page.url()).pathname })
    throw error
  } finally {
    await context.close()
  }
}

async function screenshot(page, name) {
  await page.evaluate(() => document.fonts.ready.then(() => undefined))
  await page.screenshot({ path: join(out, name + '.png'), animations: 'disabled', timeout: 30000 })
}

const write = (name, value) => appendFile(join(out, name + '.jsonl'), JSON.stringify(value) + '\n', { mode: 0o600 })

async function renderedFonts(cdp, selector) {
  await cdp.send('DOM.enable')
  await cdp.send('CSS.enable')
  const { root } = await cdp.send('DOM.getDocument')
  const { nodeId } = await cdp.send('DOM.querySelector', { nodeId: root.nodeId, selector })
  const { fonts } = await cdp.send('CSS.getPlatformFontsForNode', { nodeId })
  return fonts
}

async function visualTask(storageState) {
  for (const device of allProfiles.slice(0, 2)) {
    for (const scheme of ['light', 'dark']) {
      const { page, context, cdp } = await openPage(device, storageState, scheme)
      const id = device.id + '-' + scheme
      try {
        await entered(page, scenarios.task)
        if (f) {
          const menu = device.width === 390
            ? page.getByRole('button', { name: 'Открыть меню разделов' })
            : page.getByRole('complementary', { name: 'Главное меню' })
          mark(await menu.isVisible(), 'Workspace navigation is reachable at this width')
        }
        await screenshot(page, id + '-tasks')
        const layout = await page.locator('h1').evaluate((heading) => {
          const label = heading.getBoundingClientRect()
          const button = heading.parentElement.querySelector('button').getBoundingClientRect()
          return {
            viewport: innerWidth, document: document.documentElement.scrollWidth,
            heading: [label.x, label.y, label.width, label.height],
            action: [button.x, button.y, button.width, button.height],
            intersects: label.left < button.right && label.right > button.left &&
              label.top < button.bottom && label.bottom > button.top,
            theme: document.documentElement.dataset.theme,
            background: getComputedStyle(document.body).backgroundColor,
          }
        })
        await row(page).focus()
        await page.keyboard.press('Enter')
        const heading = dialog(page).getByRole('heading', { name: title, exact: true })
        await heading.waitFor()
        await latest(page).waitFor()
        const action = dialog(page).getByRole('button', { name: 'Начать работу' })
        await action.waitFor()
        await screenshot(page, id + '-task')
        const fonts = await renderedFonts(cdp, '.details h2')
        mark(fonts.some(({ glyphCount }) => glyphCount > 0), 'Sampled the loaded heading font')
        const panel = await heading.evaluate((el) => {
          const box = el.getBoundingClientRect()
          return { width: box.width, height: box.height, viewport: innerWidth,
            left: box.left, right: box.right, overflowing: el.scrollWidth > el.clientWidth }
        })
        mark(panel.height > 0 && panel.left >= 0 && panel.right <= panel.viewport + 1 &&
          !panel.overflowing, 'Long name fits the task panel')
        await page.keyboard.press('Tab')
        const tabInDialog = await dialog(page).evaluate((el) => el.contains(document.activeElement))
        await page.keyboard.press('Escape')
        await dialog(page).waitFor({ state: 'hidden' })
        const restored = await row(page).evaluate((el) => document.activeElement === el)
        mark(layout.theme === scheme, 'Requested theme applied')
        mark(layout.document === layout.viewport && !layout.intersects, 'Heading and main action fit the document')
        mark(tabInDialog && restored, 'Keyboard focus stays in panel and returns to its trigger')
        await write('visual', { id, layout, panel, fonts, tabInDialog, restored, action: true })
      } finally {
        await context.close()
      }
    }
  }

  for (const fault of ['delay', 'partial', 'empty', 'zoom200']) {
    const device = fault === 'zoom200' ? { ...allProfiles[0], width: 720, height: 450 } : allProfiles[0]
    const { page, context, cdp } = await openPage(device, storageState)
    try {
      if (fault === 'zoom200') {
        await cdp.send('Emulation.setDeviceMetricsOverride', {
          width: 720, height: 450, deviceScaleFactor: 2, mobile: false,
        })
      }
      const target = fault === 'empty' ? 'view' : 'thread'
      let released
      const wait = fault === 'delay' ? new Promise((done) => { released = done }) : null
      const intercepted = []
      await page.route('**/api/v1/ui/workspace/' + target, async (route) => {
        const response = await route.fetch({ maxRedirects: 0 })
        const json = await response.json()
        if (fault === 'delay') await wait
        if (fault === 'partial' || fault === 'zoom200') delete json.messages
        if (fault === 'empty') {
          json.tasks = []
          json.total = 0
        }
        intercepted.push({
          status: response.status(), keys: Object.keys(json).sort(),
          count: (fault === 'empty' ? json.tasks : json.messages)?.length ?? null,
        })
        await route.fulfill({ response, json })
      })
      let delayMs = null
      let actionVisibleAtZoom = null
      let alertVisibleAtZoom = null
      if (fault === 'empty') {
        await page.goto(taskUrl, { waitUntil: 'commit' })
        await page.getByText('Нет подходящих задач', { exact: true }).waitFor()
        mark(!(await row(page).isVisible()), 'Empty list cannot satisfy the populated task predicate')
      } else {
        await entered(page, scenarios.task)
        const start = performance.now()
        await row(page).click()
        await dialog(page).getByText(description, { exact: true }).waitFor()
        const action = dialog(page).getByRole('button', { name: 'Начать работу' })
        await action.waitFor()
        if (wait) {
          mark(!(await latest(page).isVisible()), 'Task is readable while delayed thread is pending')
          await screenshot(page, fault + '-pending')
          await delay(Math.max(0, Math.ceil(2000 - (performance.now() - start))) + 1)
          delayMs = performance.now() - start
          released()
          await latest(page).waitFor()
        } else {
          await dialog(page).getByRole('alert').waitFor()
          mark(!(await latest(page).isVisible()), 'Partial thread has an error and task remains readable')
        }
        if (fault === 'zoom200') {
          for (let tab = 0; tab < 12 && !(await action.evaluate((el) => el === document.activeElement)); tab++)
            await page.keyboard.press('Tab')
          actionVisibleAtZoom = await action.evaluate((el) => {
            const box = el.getBoundingClientRect()
            return el === document.activeElement && box.left >= 0 && box.right <= innerWidth &&
              box.top >= 0 && box.bottom <= innerHeight + 1
          })
          await screenshot(page, 'zoom200-action')
          const alert = dialog(page).getByRole('alert')
          await alert.scrollIntoViewIfNeeded()
          alertVisibleAtZoom = await alert.evaluate((el) => {
            const box = el.getBoundingClientRect()
            return Boolean(el.textContent?.trim()) && box.top >= 0 && box.bottom <= innerHeight + 1
          })
        } else {
          await page.keyboard.press('Tab')
          mark(await dialog(page).evaluate((el) => el.contains(document.activeElement)), 'Keyboard stays in task panel')
        }
      }
      mark(intercepted.length > 0 && intercepted.every(({ status }) => status === 200), 'Fault applied to a successful source reply')
      await screenshot(page, fault + '-result')
      await write('visual', { id: fault, intercepted, delayMs, actionVisibleAtZoom, alertVisibleAtZoom, taskReadable: fault !== 'empty' })
      if (fault === 'zoom200')
        mark(actionVisibleAtZoom && alertVisibleAtZoom, 'Action and error are reachable at 200% layout scale')
    } finally {
      await context.close()
    }
  }
}

async function workspaceFrames(storageState) {
  for (const [name, columns] of [['projects', '.cols > *'], ['team', 'tbody > tr'], ['drive', '.node']]) {
    const { page, context } = await openPage(allProfiles[0], storageState)
    try {
      const scenario = scenarios[name]
      const ready = page.waitForResponse((response) =>
        new URL(response.url()).pathname === workspace + (name === 'drive' ? 'drive' : 'view'))
      await entered(page, scenario)
      const reply = await ready
      const body = await reply.json()
      const populated = (body[name === 'team' ? 'users' : name === 'drive' ? 'items' : 'projects'] ?? []).length
      const expected = { projects: 50, team: 1000, drive: 10000 }
      mark(reply.status() === 200 && populated === expected[name], 'Expected populated projection for ' + name)
      const initialNodes = await page.locator(columns).count()
      mark(initialNodes === expected[name], 'DOM matches the populated projection for ' + name)
      await screenshot(page, name + '-before')
      await page.getByRole('textbox', { name: scenario.input }).fill(scenario.query)
      await scenario.result(page).waitFor()
      if (name !== 'drive') await scenario.ready(page).waitFor({ state: 'hidden' })
      await screenshot(page, name + '-after')
      await write('visual', { id: name, status: reply.status(), populated, initialNodes })
    } finally {
      await context.close()
    }
  }
}

async function taskLifecycle(storageState) {
  const { page, context, cdp } = await openPage(allProfiles[0], storageState)
  try {
    await page.addInitScript(() => {
      const interval = window.setInterval.bind(window)
      const clear = window.clearInterval.bind(window)
      const active = new Map()
      window.setInterval = (...args) => {
        const id = interval(...args)
        if (args[1] >= 12000) active.set(id, args[1])
        return id
      }
      window.clearInterval = (id) => {
        active.delete(id)
        clear(id)
      }
      window.f03Intervals = () => [...active.values()].sort((a, b) => a - b)
    })
    async function listeners() {
      const result = await cdp.send('Runtime.evaluate', { expression: 'window' })
      const { listeners } = await cdp.send('DOMDebugger.getEventListeners', { objectId: result.result.objectId })
      await cdp.send('Runtime.releaseObject', { objectId: result.result.objectId })
      return listeners.length
    }
    const network = collect(cdp)
    await entered(page, scenarios.task)
    await openTask(page)
    await page.keyboard.press('Escape')
    await dialog(page).waitFor({ state: 'hidden' })
    const before = { intervals: await page.evaluate(() => window.f03Intervals()), listeners: await listeners() }
    for (let cycle = 0; cycle < 20; cycle++) {
      await openTask(page)
      await page.keyboard.press('Escape')
      await dialog(page).waitFor({ state: 'hidden' })
    }
    network.stage('closed')
    await delay(13000)
    const pending = network.entries().filter(({ phase, path }) => phase === 'closed' && path === workspace + 'thread')
    const after = { intervals: await page.evaluate(() => window.f03Intervals()), listeners: await listeners() }
    await write('visual', { id: 'lifecycle', cycles: 20, observedMs: 13000, threadRequestsWhileClosed: pending.length, before, after })
    mark(pending.length === 0, 'No history poll after all 20 panels closed')
    mark(JSON.stringify(before) === JSON.stringify(after), 'Window listeners and long-running intervals return to baseline')
  } finally {
    await context.close()
  }
}

async function probeSurfaces(storageState) {
  const { page, context } = await openPage(allProfiles[0], storageState)
  try {
    const productViews = [
      ['/work/tasks', scenarios.task.ready],
      ['/work/projects', scenarios.projects.ready],
      ['/drive/files', scenarios.drive.ready],
      ['/messenger/chats', (page) => page.getByRole('log')],
      ['/admin/organization', scenarios.team.ready],
    ]
    for (const [path, ready] of mode === 'product' ? productViews : []) {
      const wait = page.waitForResponse((response) =>
        new URL(response.url()).pathname.startsWith(workspace) && response.status() === 404)
      await page.goto(path, { waitUntil: 'commit' })
      const answer = await wait
      const endpoint = new URL(answer.url()).pathname
      mark(answer.status() === 404 && await answer.finished() === null, 'OfficeRuntime unavailable in product')
      const alert = page.getByRole('alert').first()
      await alert.waitFor()
      mark(!(await ready(page).isVisible()), 'Product has no populated Workspace projection')
      await screenshot(page, 'unavailable-' + path.split('/').at(-1))
      await write('surfaces', { path, endpoint, status: answer.status(), outcome: 'unavailable', alert: true })
    }
    for (const path of ['/work/calendar', '/feed/all', '/sales/deals']) {
      await page.goto(path, { waitUntil: 'commit' })
      await navigation(page).waitFor()
      mark(await page.getByText(/подключён к оболочке/).isVisible(), 'Section overview is a placeholder')
      await screenshot(page, 'placeholder-' + path.split('/').at(-1))
      await write('surfaces', { path, outcome: 'placeholder' })
    }
  } finally {
    await context.close()
  }
}

async function waitForRateWindow(name, device, nextIndex) {
  const helper = process.env.CRM_BASELINE_RATE_HELPER
  let waitMs = 60000
  if (helper) {
    // The S06 runner may read the disposable Redis timer without sending a throttled HTTP probe.
    const { stdout } = await promisify(execFile)(helper, [mode], { timeout: 10000 })
    waitMs = Number(stdout.trim())
    assert.ok(Number.isInteger(waitMs) && waitMs >= 0 && waitMs <= 61000, 'Invalid rate window')
  }
  await write('rate', { scenario: name, profile: device.id, nextIndex, waitMs })
  await delay(waitMs)
}


try {
  const storageState = f ? await authenticate(f) : undefined
  for (const name of scenarioNames) {
    if (name === 'visual') {
      if (mode !== 'product' || !f) {
        await visualTask(storageState)
        await workspaceFrames(storageState)
        await taskLifecycle(storageState)
      }
      if (f) await probeSurfaces(storageState)
      continue
    }
    for (const device of profiles) {
      let pauseBeforeNext = false
      for (let index = first; index < first + repeats; index++) {
        if (pauseBeforeNext) await waitForRateWindow(name, device, index)
        const result = await measure(device, storageState, name, index)
        pauseBeforeNext = Boolean(f && result.network.some(({ rateLimitRemaining }) => rateLimitRemaining < 16))
        await write('series', { source, mode: f ? mode : null, scenario: name, profile: device.id, index, ...result })
      }
    }
  }
  assert.deepEqual(errors, [], 'Browser and fixture errors')
  mark(browser.contexts().length === 0, 'All browser contexts disposed')
  const result = {
    source, mode: f ? mode : null, run, series, repeats, first, browser: browser.version(),
    profiles, media: Object.fromEntries(profileEvidence), ...stats,
  }
  await write('runs', result)
  console.log(JSON.stringify(result))
} finally {
  await browser.close()
  if (service.server) await new Promise((done) => service.server.close(done))
}
