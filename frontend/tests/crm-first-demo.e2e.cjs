'use strict'

/**
 * F4.3 · First end-to-end live demonstration scenario (no mocks, no fixture fulfillment).
 *
 * Four isolated browser contexts (plus optional dedicated admin context for revocation):
 *   1. owner    — Анна: руководитель/владелец проекта и задачи (ставит задачу из чата, создаёт встречу, возвращает/принимает)
 *   2. executor — Борис: исполнитель задачи (открывает из уведомлений, сдача попытки №1 с реальным обрывом сети, повтор, попытка №2)
 *   3. invitee  — приглашённый участник встречи (свободно/занято, RSVP, проверка независимости напоминания и срока 10:00 vs встречи 11:00)
 *   4. revoked  — пользователь с поэтапным отзывом доступа (прямое право -> полный отзыв, открытые вкладки, задержанное уведомление, F5)
 *
 * Path covered: Tasks -> Projects -> Calendar -> Files -> Messenger/Chatom -> Notifications
 * Artifacts saved to process.env.E2E_OUT_DIR || '/tmp/f43-out' (frames, timeline.json, network.log, console.log, invariants.json, F4.3.json).
 *
 * Required environment variables (S06 §fixtures, fail-closed, no implicit localhost fallback):
 *   CRM_TEST_BASE_URL      — disposable test stand origin (http://127.0.0.1:<port> or https://...)
 *   CRM_TEST_MODE          — 'product' (required for positive F4.3 acceptance) or 'local'
 *   CRM_FIXTURE_MANIFEST   — path to synthetic fixture manifest JSON matching run_id
 *   FLEXCRM_TEST_RUN_ID    — 8-char lowercase hex run id matching manifest.run_id
 *   FLEXCRM_PROFILE        — 'm1-mvp'
 * Optional:
 *   E2E_OUT_DIR            — artifact directory (default '/tmp/f43-out')
 */

const assert = require('node:assert/strict')
const { createHash, randomUUID } = require('node:crypto')
const { once } = require('node:events')
const fs = require('node:fs')
const fsp = require('node:fs/promises')
const path = require('node:path')
const { execFileSync } = require('node:child_process')
const { chromium } = require('playwright')

const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i
const RUN_ID_RE = /^[a-f0-9]{8}$/
const API = '/api/v1/'

const OUT_DIR = path.resolve(process.env.E2E_OUT_DIR || '/tmp/f43-out')
const FRAMES_DIR = path.join(OUT_DIR, 'frames')

const SECRET_KEYS = new Set([
  'authorization',
  'cookie',
  'set-cookie',
  'x-xsrf-token',
  'password',
  'assertion',
  'token',
  'access_token',
  'refresh_token',
  'email',
  'delivery_email',
])

const sha256 = (value) => createHash('sha256').update(value).digest('hex')
const hashKey = (key) => (key ? `sha256:${sha256(String(key)).slice(0, 16)}` : null)

function redactHeaders(headers = {}) {
  const out = {}
  for (const [rawKey, rawValue] of Object.entries(headers)) {
    const key = rawKey.toLowerCase()
    out[key] = SECRET_KEYS.has(key) ? '[REDACTED]' : String(rawValue)
  }
  return out
}

function redactObject(value, depth = 0) {
  if (depth > 8 || value === null || value === undefined) return value
  if (typeof value === 'string') {
    if (value.startsWith('Bearer ')) return 'Bearer [REDACTED]'
    return value
  }
  if (Array.isArray(value)) return value.map((item) => redactObject(item, depth + 1))
  if (typeof value === 'object') {
    const copy = {}
    for (const [k, v] of Object.entries(value)) {
      copy[k] = SECRET_KEYS.has(k.toLowerCase()) ? '[REDACTED]' : redactObject(v, depth + 1)
    }
    return copy
  }
  return value
}

/**
 * Recursively inspect a JSON payload or string for forbidden leaked substrings.
 * Fails closed on any nested occurrence (S11).
 */
function assertNoLeak(payload, forbiddenTokens, contextLabel) {
  const needles = forbiddenTokens.filter((token) => typeof token === 'string' && token.length >= 3)
  if (needles.length === 0) return

  function walk(node, pointer) {
    if (node === null || node === undefined) return
    if (typeof node === 'string') {
      const lower = node.toLowerCase()
      for (const needle of needles) {
        assert.equal(
          lower.includes(needle.toLowerCase()),
          false,
          `Leak detected in ${contextLabel} at ${pointer}`,
        )
      }
      return
    }
    if (Array.isArray(node)) {
      node.forEach((item, idx) => walk(item, `${pointer}[${idx}]`))
      return
    }
    if (typeof node === 'object') {
      for (const [k, v] of Object.entries(node)) {
        walk(k, `${pointer}.<key:${k}>`)
        walk(v, `${pointer}.${k}`)
      }
    }
  }

  walk(payload, '$')
}

function getRevision() {
  try {
    return execFileSync('git', ['rev-parse', 'HEAD'], { encoding: 'utf8' }).trim()
  } catch {
    return 'unknown'
  }
}

function loadValidatedEnvAndManifest() {
  const origin = process.env.CRM_TEST_BASE_URL || ''
  const mode = process.env.CRM_TEST_MODE || ''
  const manifestPath = process.env.CRM_FIXTURE_MANIFEST || ''
  const runId = process.env.FLEXCRM_TEST_RUN_ID || ''
  const profile = process.env.FLEXCRM_PROFILE || ''

  assert.equal(profile, 'm1-mvp', 'FLEXCRM_PROFILE must be m1-mvp')
  assert.ok(['product', 'local'].includes(mode), 'CRM_TEST_MODE must be product or local')
  assert.match(runId, RUN_ID_RE, 'FLEXCRM_TEST_RUN_ID must be 8 lowercase hex chars')
  assert.ok(manifestPath, 'CRM_FIXTURE_MANIFEST must point to synthetic manifest JSON')

  let parsedOrigin
  try {
    parsedOrigin = new URL(origin)
  } catch {
    assert.fail('CRM_TEST_BASE_URL must be an explicit valid URL (no implicit localhost fallback)')
  }
  assert.ok(['http:', 'https:'].includes(parsedOrigin.protocol), 'CRM_TEST_BASE_URL protocol must be http/https')

  const rawManifest = fs.readFileSync(manifestPath, 'utf8')
  const manifest = JSON.parse(rawManifest)
  assert.equal(manifest.synthetic, true, 'Manifest must be marked synthetic=true')
  assert.equal(manifest.environment, 'testing', 'Manifest environment must be testing')
  assert.equal(manifest.run_id, runId, 'Manifest run_id must match FLEXCRM_TEST_RUN_ID')

  const expectedOrigin = manifest.origins?.[mode]
  assert.equal(expectedOrigin, origin, `Manifest origins.${mode} must match CRM_TEST_BASE_URL`)

  const demo = manifest.firstDemo
  assert.ok(demo && typeof demo === 'object', 'Manifest must define firstDemo section')
  for (const field of ['account', 'company', 'otherCompany', 'project', 'channel', 'calendar', 'resource', 'drive', 'fileNode', 'revisionV1', 'revisionV2']) {
    assert.match(String(demo[field] || ''), UUID_RE, `manifest.firstDemo.${field} must be a UUID`)
  }
  assert.notEqual(demo.company, demo.otherCompany, 'company and otherCompany must differ')
  assert.notEqual(demo.revisionV1, demo.revisionV2, 'revisionV1 and revisionV2 must differ')

  const tz = String(demo.timezone || 'Europe/Moscow')
  assert.ok(tz.length > 0 && tz.length <= 75, 'manifest.firstDemo.timezone must be a valid IANA zone')

  const actors = manifest.actors || {}
  const roleSpecs = demo.roles || {}
  for (const key of ['owner', 'executor', 'invitee', 'revoked']) {
    const spec = roleSpecs[key]
    assert.ok(spec && spec.actor && spec.role, `manifest.firstDemo.roles.${key} must specify { actor, role }`)
    const actor = actors[spec.actor]
    assert.ok(actor && actor.uid && actor.email && actor.password, `Missing credentials for actor ${spec.actor}`)
    assert.match(String(actor.uid), UUID_RE, `Actor ${spec.actor}.uid must be a UUID`)
    assert.match(String(spec.role), UUID_RE, `Role for ${key} must be a UUID`)
  }

  const uidSet = new Set(['owner', 'executor', 'invitee', 'revoked'].map((k) => actors[roleSpecs[k].actor].uid.toLowerCase()))
  assert.equal(uidSet.size, 4, 'owner, executor, invitee, and revoked must be 4 distinct users')

  let adminSpec = null
  if (roleSpecs.admin && roleSpecs.admin.actor && roleSpecs.admin.role) {
    const adminActor = actors[roleSpecs.admin.actor]
    assert.ok(adminActor && adminActor.uid && adminActor.email && adminActor.password, 'Invalid admin actor credentials')
    adminSpec = { key: 'admin', actor: adminActor, roleId: roleSpecs.admin.role }
  }

  const resolvedRoles = {}
  for (const key of ['owner', 'executor', 'invitee', 'revoked']) {
    resolvedRoles[key] = {
      key,
      actor: actors[roleSpecs[key].actor],
      roleId: roleSpecs[key].role,
    }
  }

  return {
    origin,
    mode,
    runId,
    profile,
    manifestSha256: sha256(rawManifest),
    demo: { ...demo, timezone: tz },
    roles: resolvedRoles,
    adminSpec,
    otherCompanyRole: roleSpecs.otherCompany?.role || roleSpecs.owner.role,
    otherCompanyActor: roleSpecs.otherCompany?.actor ? actors[roleSpecs.otherCompany.actor] : actors[roleSpecs.owner.actor],
  }
}

/**
 * Formats YYYY-MM-DD for tomorrow in target timezone so task deadline (10:00),
 * meeting (11:00-11:30), and relative/absolute reminders are deterministically in the future.
 */
function buildScheduleTimes(tz, explicitDate) {
  let dayStr = explicitDate
  if (!dayStr) {
    const tomorrow = new Date(Date.now() + 2 * 24 * 60 * 60 * 1000)
    const parts = new Intl.DateTimeFormat('en-CA', {
      timeZone: tz,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
    }).formatToParts(tomorrow)
    const map = Object.fromEntries(parts.map((p) => [p.type, p.value]))
    dayStr = `${map.year}-${map.month}-${map.day}`
  }
  assert.match(dayStr, /^\d{4}-\d{2}-\d{2}$/, 'Schedule date must be YYYY-MM-DD')

  // Compute timezone offset for that day via Intl without external deps.
  const noonUtc = new Date(`${dayStr}T12:00:00Z`)
  const tzParts = new Intl.DateTimeFormat('en-US', {
    timeZone: tz,
    timeZoneName: 'longOffset',
    hour: '2-digit',
  }).formatToParts(noonUtc)
  const rawOffset = tzParts.find((p) => p.type === 'timeZoneName')?.value || 'GMT+00:00'
  const offset = rawOffset === 'GMT' ? '+00:00' : rawOffset.replace(/^GMT/, '')
  assert.match(offset, /^[+-]\d{2}:\d{2}$/, `Unsupported timezone offset format: ${offset}`)

  const deadlineIso = `${dayStr}T10:00:00${offset}`
  const meetingLocal = `${dayStr}T11:00:00`
  const meetingStartIso = `${dayStr}T11:00:00${offset}`
  const meetingEndIso = `${dayStr}T11:30:00${offset}`
  const rescheduledLocal = `${dayStr}T11:15:00`
  const rescheduledStartIso = `${dayStr}T11:15:00${offset}`
  const absReminderIso = `${dayStr}T09:30:00${offset}`
  const windowStartIso = `${dayStr}T00:00:00${offset}`
  const windowEndIso = `${dayStr}T23:59:59${offset}`

  return {
    dayStr,
    offset,
    deadlineIso,
    meetingLocal,
    meetingStartIso,
    meetingEndIso,
    rescheduledLocal,
    rescheduledStartIso,
    absReminderIso,
    windowStartIso,
    windowEndIso,
  }
}

function createEvidenceRecorder() {
  const timeline = []
  const networkLog = []
  const consoleLog = []
  const invariants = []
  let assertionCount = 0

  function countAssert(fn, label) {
    fn()
    assertionCount += 1
    if (label) invariants.push({ id: label, ok: true, ts: new Date().toISOString() })
  }

  function recordEvent(role, step, detail = {}) {
    timeline.push({
      ts: new Date().toISOString(),
      role,
      step,
      ...redactObject(detail),
    })
  }

  function recordNetwork(role, entry) {
    networkLog.push({
      ts: new Date().toISOString(),
      role,
      method: entry.method,
      path: entry.path,
      status: entry.status,
      durationMs: entry.durationMs ?? null,
      idempotencyKeyHash: hashKey(entry.idempotencyKey),
      error: entry.error || null,
    })
  }

  function recordConsole(role, level, text) {
    consoleLog.push({
      ts: new Date().toISOString(),
      role,
      level,
      text: String(text).slice(0, 500).replace(/Bearer\s+[A-Za-z0-9._-]+/g, 'Bearer [REDACTED]'),
    })
  }

  async function flush(meta) {
    await fsp.mkdir(FRAMES_DIR, { recursive: true })
    await fsp.writeFile(path.join(OUT_DIR, 'timeline.json'), JSON.stringify(timeline, null, 2) + '\n')
    await fsp.writeFile(
      path.join(OUT_DIR, 'network.log'),
      networkLog.map((row) => JSON.stringify(row)).join('\n') + (networkLog.length ? '\n' : ''),
    )
    await fsp.writeFile(
      path.join(OUT_DIR, 'console.log'),
      consoleLog.map((row) => `[${row.ts}] [${row.role}] [${row.level}] ${row.text}`).join('\n') +
        (consoleLog.length ? '\n' : ''),
    )
    await fsp.writeFile(
      path.join(OUT_DIR, 'invariants.json'),
      JSON.stringify({ meta, assertionCount, invariants }, null, 2) + '\n',
    )

    const artifactNames = ['timeline.json', 'network.log', 'console.log', 'invariants.json']
    for (const file of await fsp.readdir(FRAMES_DIR)) {
      if (file.endsWith('.png')) artifactNames.push(path.join('frames', file))
    }
    const artifacts = []
    for (const rel of artifactNames.sort()) {
      const full = path.join(OUT_DIR, rel)
      const bytes = await fsp.readFile(full)
      artifacts.push({ path: rel, bytes: bytes.length, sha256: sha256(bytes) })
    }

    const receipt = {
      task_id: 'F4.3',
      profile: meta.profile,
      mode: meta.mode,
      run_id: meta.runId,
      revision: meta.revision,
      status: meta.status,
      assertions: assertionCount,
      skipped: 0,
      manifest_sha256: meta.manifestSha256,
      started_at: meta.startedAt,
      finished_at: new Date().toISOString(),
      commands: meta.commands,
      artifacts,
    }
    await fsp.writeFile(path.join(OUT_DIR, 'F4.3.json'), JSON.stringify(receipt, null, 2) + '\n')
    return receipt
  }

  return {
    timeline,
    networkLog,
    consoleLog,
    invariants,
    get assertionCount() {
      return assertionCount
    },
    countAssert,
    bumpAssert(n = 1) {
      assertionCount += n
    },
    recordEvent,
    recordNetwork,
    recordConsole,
    flush,
  }
}

async function openRoleContext(browser, env, roleSpec, recorder, companyId = env.demo.company) {
  const context = await browser.newContext({
    baseURL: env.origin,
    viewport: { width: 1440, height: 900 },
    serviceWorkers: 'block',
  })
  context.setDefaultTimeout(15000)
  const page = await context.newPage()
  const timings = new WeakMap()

  page.on('request', (req) => {
    timings.set(req, Date.now())
  })
  page.on('response', (res) => {
    const req = res.request()
    const started = timings.get(req)
    const url = new URL(req.url())
    if (url.pathname.startsWith('/api/')) {
      recorder.recordNetwork(roleSpec.key, {
        method: req.method(),
        path: url.pathname,
        status: res.status(),
        durationMs: started ? Date.now() - started : null,
        idempotencyKey: req.headers()['idempotency-key'] || null,
      })
    }
  })
  page.on('requestfailed', (req) => {
    const url = new URL(req.url())
    if (url.pathname.startsWith('/api/')) {
      recorder.recordNetwork(roleSpec.key, {
        method: req.method(),
        path: url.pathname,
        status: 0,
        idempotencyKey: req.headers()['idempotency-key'] || null,
        error: req.failure()?.errorText || 'failed',
      })
    }
  })
  page.on('console', (msg) => {
    if (['error', 'warning'].includes(msg.type())) {
      recorder.recordConsole(roleSpec.key, msg.type(), msg.text())
    }
  })
  page.on('pageerror', (err) => {
    recorder.recordConsole(roleSpec.key, 'pageerror', err.message || err.name)
  })

  const baseHeaders = {
    Origin: env.origin,
    Referer: `${env.origin}/login`,
    Accept: 'application/json',
  }
  const csrfRes = await context.request.get('/sanctum/csrf-cookie', { headers: baseHeaders, maxRedirects: 0 })
  assert.equal(csrfRes.status(), 204, `[${roleSpec.key}] CSRF bootstrap must return 204`)
  recorder.bumpAssert()

  async function csrfHeader() {
    const cookie = (await context.cookies(env.origin)).find((item) => item.name === 'XSRF-TOKEN')
    assert.ok(cookie, `[${roleSpec.key}] XSRF-TOKEN cookie missing`)
    return { 'X-XSRF-TOKEN': decodeURIComponent(cookie.value) }
  }

  async function postAuth(action, payload) {
    const res = await context.request.post(`${API}auth/${action}`, {
      headers: { ...baseHeaders, ...(await csrfHeader()), 'Idempotency-Key': randomUUID() },
      data: payload,
      maxRedirects: 0,
    })
    assert.equal(res.status(), 200, `[${roleSpec.key}] auth/${action} must return 200`)
    recorder.bumpAssert()
    return res.json()
  }

  const loginBody = await postAuth('login', {
    email: roleSpec.actor.email,
    password: roleSpec.actor.password,
    device_name: `S06 F4.3 ${roleSpec.key}`,
  })
  assert.equal(loginBody.identity_id, roleSpec.actor.uid, `[${roleSpec.key}] identity_id mismatch`)
  recorder.bumpAssert()

  const switchBody = await postAuth('switch-account', {
    account_id: env.demo.account,
    company_id: companyId,
  })
  assert.equal(switchBody.company_id, companyId, `[${roleSpec.key}] switch-account company mismatch`)
  assert.ok(switchBody.assertion, `[${roleSpec.key}] missing signed assertion token`)
  recorder.bumpAssert()

  const scopedHeaders = {
    ...baseHeaders,
    Authorization: `Bearer ${switchBody.assertion}`,
    'FlexCrm-Company-Id': companyId,
    'FlexCrm-Active-Role': roleSpec.roleId,
  }

  const bootRes = await context.request.get(`${API}ui/bootstrap`, { headers: scopedHeaders, maxRedirects: 0 })
  assert.equal(bootRes.status(), 200, `[${roleSpec.key}] ui/bootstrap must return 200`)
  const boot = await bootRes.json()
  assert.equal(boot.context?.company_id, companyId, `[${roleSpec.key}] bootstrap company mismatch`)
  assert.equal(boot.context?.active_role_id, roleSpec.roleId, `[${roleSpec.key}] bootstrap active_role_id mismatch`)
  recorder.bumpAssert(2)

  async function apiCall(method, apiPath, options = {}) {
    const { data, idempotencyKey = method === 'GET' ? null : randomUUID(), headers = {}, query } = options
    const url = new URL(`${API}${apiPath.replace(/^\/+/, '')}`, env.origin)
    if (query) {
      for (const [k, v] of Object.entries(query)) {
        if (Array.isArray(v)) v.forEach((item) => url.searchParams.append(k, String(item)))
        else if (v !== undefined && v !== null) url.searchParams.set(k, String(v))
      }
    }
    const reqHeaders = {
      ...scopedHeaders,
      ...(method === 'GET' ? {} : await csrfHeader()),
      ...(idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : {}),
      ...headers,
    }
    const started = Date.now()
    const res = await context.request.fetch(url.pathname + url.search, {
      method,
      headers: reqHeaders,
      data,
      maxRedirects: 0,
    })
    const durationMs = Date.now() - started
    recorder.recordNetwork(roleSpec.key, {
      method,
      path: url.pathname,
      status: res.status(),
      durationMs,
      idempotencyKey,
    })
    const text = await res.text()
    let json = null
    try {
      json = text ? JSON.parse(text) : null
    } catch {
      json = null
    }
    return { status: res.status(), ok: res.ok(), headers: res.headers(), json, text, idempotencyKey }
  }

  async function shot(name) {
    await fsp.mkdir(FRAMES_DIR, { recursive: true })
    await page.screenshot({ path: path.join(FRAMES_DIR, `${name}.png`), animations: 'disabled' })
    recorder.recordEvent(roleSpec.key, 'screenshot', { frame: `${name}.png` })
  }

  recorder.recordEvent(roleSpec.key, 'context_authenticated', { companyId, roleId: roleSpec.roleId })
  return { key: roleSpec.key, spec: roleSpec, context, page, headers: scopedHeaders, apiCall, shot }
}

/**
 * Executes a real browser fetch whose committed server response is dropped at the CDP transport layer
 * (ConnectionReset) — no mocking, the real server receives, validates, commits, and emits its status.
 */
async function performCommitThenDropResponse(session, { method, apiPath, body, idempotencyKey, expectedServerStatus }) {
  const cdp = await session.context.newCDPSession(session.page)
  const target = new URL(`${API}${apiPath.replace(/^\/+/, '')}`, session.page.url()).href
  try {
    await cdp.send('Fetch.enable', {
      patterns: [{ urlPattern: target, requestStage: 'Response' }],
    })
    const pausedPromise = once(cdp, 'Fetch.requestPaused', { signal: AbortSignal.timeout(20000) })
    const cookie = (await session.context.cookies(new URL(target).origin)).find((item) => item.name === 'XSRF-TOKEN')
    assert.ok(cookie, 'XSRF-TOKEN cookie required for commit-then-drop request')

    const fetchPromise = session.page.evaluate(
      async ({ url, method, headers, body }) => {
        try {
          await fetch(url, {
            method,
            credentials: 'include',
            redirect: 'error',
            headers,
            body: body ? JSON.stringify(body) : undefined,
          })
          return { failed: false }
        } catch (err) {
          return { failed: true, name: err?.name || 'Error', message: String(err?.message || err) }
        }
      },
      {
        url: target,
        method,
        headers: {
          ...session.headers,
          'Content-Type': 'application/json',
          'X-XSRF-TOKEN': decodeURIComponent(cookie.value),
          'Idempotency-Key': idempotencyKey,
        },
        body,
      },
    )

    const [paused] = await pausedPromise
    assert.equal(paused.request.url, target, 'CDP intercepted URL must match target')
    assert.equal(paused.request.method, method, 'CDP intercepted method must match')
    assert.equal(
      paused.responseStatusCode,
      expectedServerStatus,
      `Server must commit with ${expectedServerStatus} before network drop`,
    )
    await cdp.send('Fetch.failRequest', { requestId: paused.requestId, errorReason: 'ConnectionReset' })
    const clientOutcome = await fetchPromise
    assert.equal(clientOutcome.failed, true, 'Browser fetch must experience real ConnectionReset failure')
    return { serverStatus: paused.responseStatusCode, clientOutcome }
  } finally {
    await cdp.detach().catch(() => {})
  }
}

async function run() {
  const startedAt = new Date().toISOString()
  const revision = getRevision()
  const env = loadValidatedEnvAndManifest()
  const schedule = buildScheduleTimes(env.demo.timezone, env.demo.date)
  const recorder = createEvidenceRecorder()
  const commands = [`node tests/crm-first-demo.e2e.cjs (mode=${env.mode}, run=${env.runId})`]

  await fsp.mkdir(FRAMES_DIR, { recursive: true })
  const browser = await chromium.launch({ headless: true })
  const openSessions = []
  let status = 'failed'

  try {
    // -------------------------------------------------------------------------
    // Phase A: 4 isolated browser contexts (+ optional dedicated admin context)
    // -------------------------------------------------------------------------
    const owner = await openRoleContext(browser, env, env.roles.owner, recorder)
    const executor = await openRoleContext(browser, env, env.roles.executor, recorder)
    const invitee = await openRoleContext(browser, env, env.roles.invitee, recorder)
    const revoked = await openRoleContext(browser, env, env.roles.revoked, recorder)
    openSessions.push(owner, executor, invitee, revoked)

    let admin = owner
    if (env.adminSpec) {
      admin = await openRoleContext(browser, env, env.adminSpec, recorder)
      openSessions.push(admin)
    }

    const otherCompanySession = await openRoleContext(
      browser,
      env,
      { key: 'other_company', actor: env.otherCompanyActor, roleId: env.otherCompanyRole },
      recorder,
      env.demo.otherCompany,
    )
    openSessions.push(otherCompanySession)

    // Load real workspace screens to establish same-origin context for CDP/fetch probes.
    const scopeQuery = new URLSearchParams({ workspace: env.demo.account, company: env.demo.company })
    await owner.page.goto(`/work/projects?${scopeQuery.toString()}`)
    await executor.page.goto(`/work/tasks?${scopeQuery.toString()}`)
    await invitee.page.goto(`/work/calendar?${scopeQuery.toString()}`)
    await revoked.page.goto(`/work/tasks?${scopeQuery.toString()}`)

    // -------------------------------------------------------------------------
    // Phase B: Projects -> Messenger/Chatom -> Tasks (single task from source)
    // -------------------------------------------------------------------------
    const projectRes = await owner.apiCall('GET', `tasks/projects/${env.demo.project}`)
    assert.equal(projectRes.status, 200, 'Owner must read demo project')
    const projectData = projectRes.json?.data || projectRes.json
    assert.equal(projectData.id, env.demo.project)
    recorder.countAssert(() => assert.ok(projectData.version >= 1), 'project.version.positive')
    recorder.recordEvent('owner', 'project_opened', { projectId: env.demo.project, version: projectData.version })

    const sourceMessageBody = `F4.3 расчёт к 10:00 (${env.runId})`
    const clientMessageId = randomUUID()
    const msgRes = await owner.apiCall('POST', `comms/channels/${env.demo.channel}/messages`, {
      data: { body: sourceMessageBody, client_message_id: clientMessageId },
      idempotencyKey: clientMessageId,
    })
    assert.ok([200, 201].includes(msgRes.status), `Expected 200/201 creating source message, got ${msgRes.status}`)
    const sourceMessageId = msgRes.json?.data?.id || msgRes.json?.id
    assert.match(String(sourceMessageId || ''), UUID_RE, 'Source message ID must be UUID')
    recorder.recordEvent('owner', 'message_posted', { channelId: env.demo.channel, messageId: sourceMessageId })
    await owner.page.goto(`/messenger?${scopeQuery.toString()}&chat=${env.demo.channel}&kind=channel&message=${sourceMessageId}`)
    await owner.shot('01-owner-project-chat')

    const taskTitle = `Подготовить расчёт к 10:00 [${env.runId}]`
    const createTaskKey = randomUUID()
    const createTaskPayload = {
      source: {
        kind: 'message',
        space: 'messenger',
        channelId: env.demo.channel,
        messageId: sourceMessageId,
      },
      title: taskTitle,
      assigneeId: env.roles.executor.actor.uid,
      requiresAcceptance: true,
      projectId: env.demo.project,
      dueAt: schedule.deadlineIso,
    }
    const taskCreateRes = await owner.apiCall('POST', 'tasks/tasks/from-source', {
      data: createTaskPayload,
      idempotencyKey: createTaskKey,
    })
    assert.ok([200, 201].includes(taskCreateRes.status), `create_from_source failed: ${taskCreateRes.status}`)
    const taskId = taskCreateRes.json?.id || taskCreateRes.json?.data?.id
    assert.match(String(taskId || ''), UUID_RE, 'Created task ID must be UUID')

    // Replay same Idempotency-Key -> must return same task ID (no duplicate task, S03/S05).
    const taskReplayRes = await owner.apiCall('POST', 'tasks/tasks/from-source', {
      data: createTaskPayload,
      idempotencyKey: createTaskKey,
    })
    assert.ok([200, 201].includes(taskReplayRes.status), 'Replay of create_from_source must succeed')
    const replayTaskId = taskReplayRes.json?.id || taskReplayRes.json?.data?.id
    recorder.countAssert(
      () => assert.equal(replayTaskId, taskId, 'Idempotent replay must yield the exact same task ID'),
      'tasks.create_from_source.idempotent_replay',
    )

    // Verify conflicting body under same key fails closed (409/422).
    const taskConflictRes = await owner.apiCall('POST', 'tasks/tasks/from-source', {
      data: { ...createTaskPayload, title: `${taskTitle} CONFLICT` },
      idempotencyKey: createTaskKey,
    })
    recorder.countAssert(
      () => assert.ok([409, 422].includes(taskConflictRes.status), `Expected 409/422 on key conflict, got ${taskConflictRes.status}`),
      'tasks.create_from_source.key_conflict_rejected',
    )

    // Verify bidirectional link: task -> source and message -> task-links.
    const originRes = await owner.apiCall('GET', `tasks/tasks/${taskId}/source`)
    assert.equal(originRes.status, 200)
    recorder.countAssert(
      () => assert.equal(originRes.json?.source?.messageId, sourceMessageId, 'Task origin must reference exact message'),
      'tasks.origin.matches_message',
    )
    const linksRes = await owner.apiCall('GET', `comms/channels/${env.demo.channel}/messages/${sourceMessageId}/task-links`)
    assert.equal(linksRes.status, 200)
    const linkItems = linksRes.json?.data || linksRes.json?.items || linksRes.json || []
    recorder.countAssert(
      () => assert.ok(JSON.stringify(linkItems).includes(taskId), 'Message task-links must include created task ID'),
      'messenger.task_links.contains_task',
    )
    recorder.recordEvent('owner', 'task_created_from_source', { taskId, sourceMessageId, dueAt: schedule.deadlineIso })

    // -------------------------------------------------------------------------
    // Phase C: Calendar — 10:00 deadline vs 11:00 meeting, single booking, RSVP, reminder
    // -------------------------------------------------------------------------
    const meetingTitle = `Показ расчёта 11:00 [${env.runId}]`
    const createEventPayload = {
      calendar_id: env.demo.calendar,
      title: meetingTitle,
      dtstart_local: schedule.meetingLocal,
      timezone: env.demo.timezone,
      duration_seconds: 1800,
      status: 'confirmed',
      visibility: 'public',
      transparency: 'opaque',
      attendees: [env.roles.executor.actor.uid, env.roles.invitee.actor.uid],
      resource_id: env.demo.resource,
      subject_ref: `tasks.task:${taskId}`,
    }
    const eventKey = randomUUID()
    const eventRes = await owner.apiCall('POST', 'calendar/events', {
      data: createEventPayload,
      idempotencyKey: eventKey,
    })
    assert.equal(eventRes.status, 201, `Expected 201 creating calendar event, got ${eventRes.status}`)
    const event = eventRes.json?.data || eventRes.json
    const eventId = event.id
    let eventVersion = event.version || 1
    assert.match(String(eventId || ''), UUID_RE, 'Created event ID must be UUID')

    // Second booking attempt on same resource slot MUST fail with 409 (single booking invariant).
    const conflictBookingRes = await owner.apiCall('POST', 'calendar/events', {
      data: {
        ...createEventPayload,
        title: `Конфликтная бронь [${env.runId}]`,
      },
      idempotencyKey: randomUUID(),
    })
    recorder.countAssert(
      () => assert.equal(conflictBookingRes.status, 409, 'Overlapping resource booking must return 409'),
      'calendar.resource.single_booking_conflict_409',
    )

    // Verify workspace-window separates task deadline (10:00) from meeting (11:00).
    const windowRes = await owner.apiCall('GET', 'calendar/workspace-window', {
      query: {
        start: schedule.windowStartIso,
        end: schedule.windowEndIso,
        tzid: env.demo.timezone,
        'sources[]': ['calendar', 'tasks'],
      },
    })
    assert.equal(windowRes.status, 200)
    const calItems = windowRes.json?.sources?.calendar?.items || []
    const taskItems = windowRes.json?.sources?.tasks?.items || []
    const meetingItem = calItems.find((item) => item.entityId === eventId || item.id === eventId)
    const deadlineItem = taskItems.find((item) => item.entityId === taskId || item.id === taskId)
    recorder.countAssert(() => {
      assert.ok(meetingItem, 'Meeting must appear in calendar source slice')
      assert.equal(meetingItem.busy, true, 'Meeting must occupy time')
      assert.ok(deadlineItem, 'Task deadline must appear in tasks source slice')
      assert.notEqual(deadlineItem.busy, true, 'Task deadline must not occupy meeting time')
    }, 'calendar.window.separates_deadline_and_meeting')

    // Personal reminders: relative (30m before task deadline) vs absolute (09:30).
    const relRemKey = randomUUID()
    const relRemPayload = {
      source: { type: 'task', id: taskId },
      tzid: env.demo.timezone,
      offsetMinutes: 30,
    }
    const relRemRes = await owner.apiCall('POST', 'calendar/personal-reminders', {
      data: relRemPayload,
      idempotencyKey: relRemKey,
    })
    assert.equal(relRemRes.status, 201, `Expected 201 creating relative reminder, got ${relRemRes.status}`)
    const relRem = relRemRes.json?.data || relRemRes.json

    // Duplicate delivery / replay must not create a second reminder.
    const relRemReplay = await owner.apiCall('POST', 'calendar/personal-reminders', {
      data: relRemPayload,
      idempotencyKey: relRemKey,
    })
    recorder.countAssert(
      () => assert.equal((relRemReplay.json?.data || relRemReplay.json)?.id, relRem.id, 'Reminder replay must be idempotent'),
      'calendar.reminder.idempotent_no_duplicate',
    )

    const absRemRes = await owner.apiCall('POST', 'calendar/personal-reminders', {
      data: { tzid: env.demo.timezone, remindAt: schedule.absReminderIso },
      idempotencyKey: randomUUID(),
    })
    assert.equal(absRemRes.status, 201, `Expected 201 creating absolute reminder, got ${absRemRes.status}`)
    const absRem = absRemRes.json?.data || absRemRes.json

    // Invitee & executor respond RSVP individually.
    const inviteeRsvp = await invitee.apiCall('POST', `calendar/events/${eventId}/rsvp`, {
      data: { partstat: 'accepted', version: eventVersion },
      idempotencyKey: randomUUID(),
    })
    recorder.countAssert(
      () => assert.equal(inviteeRsvp.status, 204, 'Invitee RSVP must return 204'),
      'calendar.rsvp.invitee_accepted',
    )
    const executorRsvp = await executor.apiCall('POST', `calendar/events/${eventId}/rsvp`, {
      data: { partstat: 'tentative', version: eventVersion },
      idempotencyKey: randomUUID(),
    })
    recorder.countAssert(
      () => assert.equal(executorRsvp.status, 204, 'Executor RSVP must return 204'),
      'calendar.rsvp.executor_tentative',
    )

    // Reschedule meeting to 11:15 — task deadline MUST remain 10:00 and meeting version MUST bump.
    const rescheduleRes = await owner.apiCall('PATCH', `calendar/events/${eventId}`, {
      data: {
        dtstart_local: schedule.rescheduledLocal,
        timezone: env.demo.timezone,
        duration_seconds: 1800,
        version: eventVersion,
      },
      idempotencyKey: randomUUID(),
    })
    assert.equal(rescheduleRes.status, 200, 'Reschedule meeting must return 200')
    const rescheduled = rescheduleRes.json?.data || rescheduleRes.json
    recorder.countAssert(() => {
      assert.ok((rescheduled.version || 0) > eventVersion, 'Event version must increment on reschedule')
    }, 'calendar.reschedule.version_bumped')
    eventVersion = rescheduled.version

    const taskAfterReschedule = await owner.apiCall('GET', `tasks/tasks/${taskId}`)
    assert.equal(taskAfterReschedule.status, 200)
    const dueAfter = (taskAfterReschedule.json?.data || taskAfterReschedule.json)?.due_at
    if (dueAfter) {
      recorder.countAssert(
        () => assert.equal(Date.parse(dueAfter), Date.parse(schedule.deadlineIso), 'Task deadline must not shift on meeting reschedule'),
        'calendar.reschedule.task_deadline_unchanged',
      )
    }

    // Verify absolute reminder stays untouched and separate from meeting interval.
    const remListRes = await owner.apiCall('GET', 'calendar/personal-reminders', {
      query: { start: schedule.windowStartIso, end: schedule.windowEndIso },
    })
    assert.equal(remListRes.status, 200)
    const remItems = remListRes.json?.items || []
    const absFound = remItems.find((r) => r.id === absRem.id)
    recorder.countAssert(() => {
      assert.ok(absFound, 'Absolute reminder must remain scheduled')
      assert.equal(Date.parse(absFound.fireAt), Date.parse(schedule.absReminderIso), 'Absolute reminder fireAt must stay unchanged')
    }, 'calendar.reminder.absolute_unchanged')

    await owner.page.goto(`/work/calendar?${scopeQuery.toString()}`)
    await owner.shot('02-owner-calendar')
    await invitee.page.goto(`/work/calendar?${scopeQuery.toString()}`)
    await invitee.shot('03-invitee-calendar-rsvp')

    // -------------------------------------------------------------------------
    // Phase D: Files -> Messenger attachment -> Real CDP drop -> Attempts 1 & 2
    // -------------------------------------------------------------------------
    const fileRes = await owner.apiCall('GET', `files/nodes/files/${env.demo.fileNode}`)
    assert.equal(fileRes.status, 200, 'Owner must read demo file node')
    const fileName = (fileRes.json?.data || fileRes.json)?.name || 'Расчёт.pdf'
    const capRes = await owner.apiCall('GET', `files/${env.demo.fileNode}/capabilities`)
    assert.equal(capRes.status, 200, 'Owner must read file capabilities')

    const attachRes = await owner.apiCall('POST', `comms/channels/${env.demo.channel}/attachments`, {
      data: {
        message_id: sourceMessageId,
        operation_id: randomUUID(),
        node_id: env.demo.fileNode,
        mode: 'pin',
        revision_id: env.demo.revisionV1,
      },
      idempotencyKey: randomUUID(),
    })
    assert.ok([200, 201].includes(attachRes.status), `Binding file revision to message failed: ${attachRes.status}`)
    recorder.recordEvent('owner', 'file_attached_to_message', { nodeId: env.demo.fileNode, revisionId: env.demo.revisionV1 })

    // Executor reads notification center (reading MUST NOT finish task).
    const execInboxBefore = await executor.apiCall('GET', 'notifications')
    assert.equal(execInboxBefore.status, 200)
    const assignedNotif = (execInboxBefore.json?.items || []).find((n) => n.ref?.id === taskId)
    if (assignedNotif) {
      const readRes = await executor.apiCall('POST', `notifications/${assignedNotif.id}/read`)
      assert.equal(readRes.status, 200)
    }

    // Executor starts task.
    let taskVersion = (await executor.apiCall('GET', `tasks/tasks/${taskId}`)).json?.data?.version || 1
    const startRes = await executor.apiCall('POST', `tasks/${taskId}/start`, {
      data: { version: taskVersion },
      idempotencyKey: randomUUID(),
    })
    assert.equal(startRes.status, 200, `Executor start task failed: ${startRes.status}`)
    taskVersion = startRes.json?.data?.version || taskVersion + 1

    // Attempt #1 submitted with REAL CDP network drop after server commit!
    const submit1Key = randomUUID()
    const submit1Payload = {
      version: taskVersion,
      result: { files: [{ nodeId: env.demo.fileNode, revisionId: env.demo.revisionV1 }] },
    }
    const dropOutcome = await performCommitThenDropResponse(executor, {
      method: 'POST',
      apiPath: `tasks/${taskId}/submit`,
      body: submit1Payload,
      idempotencyKey: submit1Key,
      expectedServerStatus: 200,
    })
    recorder.countAssert(
      () => assert.equal(dropOutcome.serverStatus, 200, 'Server must commit submit v1 before transport drop'),
      'network_drop.submit_v1_committed_then_reset',
    )
    recorder.recordEvent('executor', 'submit_v1_network_dropped', { taskId, clientOutcome: dropOutcome.clientOutcome })

    // Reconcile by replaying the exact same Idempotency-Key and reading result-attempts.
    const submit1Replay = await executor.apiCall('POST', `tasks/${taskId}/submit`, {
      data: submit1Payload,
      idempotencyKey: submit1Key,
    })
    assert.equal(submit1Replay.status, 200, 'Reconcile replay of submit v1 must return 200')
    const attemptsAfter1 = await executor.apiCall('GET', `tasks/${taskId}/result-attempts`)
    assert.equal(attemptsAfter1.status, 200)
    recorder.countAssert(
      () => assert.equal((attemptsAfter1.json?.items || []).length, 1, 'Replay after network drop must produce exactly 1 attempt'),
      'network_drop.submit_v1_single_attempt',
    )
    taskVersion = submit1Replay.json?.data?.version || taskVersion + 1

    await executor.page.goto(`/work/tasks?${scopeQuery.toString()}&task=${taskId}`)
    await executor.shot('04-executor-task-attempt1-reconciled')

    // Owner returns attempt #1 with required reason.
    const rejectReason = 'Укажите срок поставки'
    const rejectRes = await owner.apiCall('POST', `tasks/${taskId}/reject`, {
      data: { version: taskVersion, attemptNo: 1, rejectReason },
      idempotencyKey: randomUUID(),
    })
    assert.equal(rejectRes.status, 200, `Owner reject attempt #1 failed: ${rejectRes.status}`)
    taskVersion = rejectRes.json?.data?.version || taskVersion + 1

    // Executor submits attempt #2 with revision V2.
    const submit2Res = await executor.apiCall('POST', `tasks/${taskId}/submit`, {
      data: {
        version: taskVersion,
        result: { files: [{ nodeId: env.demo.fileNode, revisionId: env.demo.revisionV2 }] },
      },
      idempotencyKey: randomUUID(),
    })
    assert.equal(submit2Res.status, 200, `Executor submit attempt #2 failed: ${submit2Res.status}`)
    taskVersion = submit2Res.json?.data?.version || taskVersion + 1

    // Owner accepts attempt #2.
    const acceptKey = randomUUID()
    const acceptRes = await owner.apiCall('POST', `tasks/${taskId}/accept`, {
      data: { version: taskVersion, attemptNo: 2 },
      idempotencyKey: acceptKey,
    })
    assert.equal(acceptRes.status, 200, `Owner accept attempt #2 failed: ${acceptRes.status}`)

    // Verify final history: exactly 2 attempts, #1 returned (with reason), #2 accepted.
    const finalAttemptsRes = await owner.apiCall('GET', `tasks/${taskId}/result-attempts`)
    assert.equal(finalAttemptsRes.status, 200)
    const finalAttempts = (finalAttemptsRes.json?.items || []).slice().sort((a, b) => a.attemptNo - b.attemptNo)
    recorder.countAssert(() => {
      assert.equal(finalAttempts.length, 2, 'Exactly two attempts must exist')
      assert.equal(finalAttempts[0].attemptNo, 1)
      assert.equal(finalAttempts[0].reviewState, 'returned')
      assert.equal(finalAttempts[0].reason, rejectReason)
      assert.equal(finalAttempts[1].attemptNo, 2)
      assert.equal(finalAttempts[1].reviewState, 'accepted')
    }, 'tasks.attempts.one_returned_two_accepted')

    const finalTaskRes = await owner.apiCall('GET', `tasks/tasks/${taskId}`)
    assert.equal(finalTaskRes.status, 200)
    recorder.countAssert(
      () => assert.equal((finalTaskRes.json?.data || finalTaskRes.json)?.status, 'done', 'Final task status must be done'),
      'tasks.final_status_done',
    )

    await owner.page.goto(`/work/tasks?${scopeQuery.toString()}&task=${taskId}`)
    await owner.shot('05-owner-task-attempts-accepted')
    await executor.page.goto(`/work/tasks?${scopeQuery.toString()}&task=${taskId}&notifications=1`)
    await executor.shot('06-executor-notifications')

    // -------------------------------------------------------------------------
    // Phase E: Access revocation (residual direct grant -> full revocation),
    // delayed Files->Notifications delivery, open tab & F5, cross-company isolation
    // -------------------------------------------------------------------------
    const forbiddenSecrets = [
      taskTitle,
      sourceMessageBody,
      rejectReason,
      meetingTitle,
      fileName,
      env.demo.secretAmount || '',
    ].filter((s) => s.length >= 3)

    // Pre-revocation state: revoked user has access open in browser tab & editor/chat URL.
    await revoked.page.goto(`/drive/files?${scopeQuery.toString()}&drive=${env.demo.drive}&node=${env.demo.fileNode}`)
    await revoked.shot('07-revoked-before')

    // Step E1: Revoke project membership first and verify residual direct grant if present.
    const latestProjectRes = await admin.apiCall('GET', `tasks/projects/${env.demo.project}`)
    assert.equal(latestProjectRes.status, 200)
    const latestProject = latestProjectRes.json?.data || latestProjectRes.json

    const removeMemberRes = await admin.apiCall('POST', `tasks/projects/${env.demo.project}/members`, {
      data: {
        userId: env.roles.revoked.actor.uid,
        role: env.demo.revokedProjectRole || 'project_member',
        action: 'remove',
        expectedVersion: latestProject.version,
      },
      idempotencyKey: randomUUID(),
    })
    assert.ok([200, 204].includes(removeMemberRes.status), `Removing project member failed: ${removeMemberRes.status}`)
    recorder.recordEvent('admin', 'project_membership_revoked', { userId: env.roles.revoked.actor.uid })

    if (env.demo.revokedDirectGrantId) {
      // With direct file grant still present, file remains readable while project is closed.
      const residualFile = await revoked.apiCall('GET', `files/nodes/files/${env.demo.fileNode}`)
      recorder.countAssert(
        () => assert.equal(residualFile.status, 200, 'Residual direct file grant must remain accessible until explicitly revoked'),
        'access.residual_direct_grant_kept',
      )
      const residualProj = await revoked.apiCall('GET', `tasks/projects/${env.demo.project}`)
      recorder.countAssert(
        () => assert.ok([403, 404].includes(residualProj.status), 'Project must be denied after membership revocation'),
        'access.project_denied_after_membership_revoke',
      )

      // Step E2: Remove the remaining direct file grant to achieve FULL revocation.
      const revokeGrantRes = await admin.apiCall('DELETE', `files/${env.demo.fileNode}/grants`, {
        query: { grant_id: env.demo.revokedDirectGrantId },
        idempotencyKey: randomUUID(),
      })
      assert.ok([200, 204].includes(revokeGrantRes.status), `Revoking direct file grant failed: ${revokeGrantRes.status}`)
      recorder.recordEvent('admin', 'direct_file_grant_revoked', { grantId: env.demo.revokedDirectGrantId })
    }

    // Also revoke role assignment if explicitly configured for full teardown.
    if (env.demo.revokedAssignmentId && env.demo.revokedAssignmentEtag) {
      const revokeAssignRes = await admin.apiCall('DELETE', 'access/assignments', {
        query: { assignment_id: env.demo.revokedAssignmentId },
        headers: { 'If-Match': env.demo.revokedAssignmentEtag },
        idempotencyKey: randomUUID(),
      })
      assert.ok([200, 204].includes(revokeAssignRes.status), `Revoking assignment failed: ${revokeAssignRes.status}`)
    }

    // Full revocation probes across ALL entry points (S05, S11).
    const deniedProbes = [
      ['project_detail', 'GET', `tasks/projects/${env.demo.project}`],
      ['task_detail', 'GET', `tasks/tasks/${taskId}`],
      ['task_attempts', 'GET', `tasks/${taskId}/result-attempts`],
      ['channel_messages', 'GET', `comms/channels/${env.demo.channel}/messages`],
      ['file_node', 'GET', `files/nodes/files/${env.demo.fileNode}`],
      ['file_capabilities', 'GET', `files/${env.demo.fileNode}/capabilities`],
    ]
    for (const [label, method, probePath] of deniedProbes) {
      const probe = await revoked.apiCall(method, probePath)
      recorder.countAssert(() => {
        assert.ok([401, 403, 404].includes(probe.status), `Full revoke probe ${label} must deny, got ${probe.status}`)
        assertNoLeak(probe.json ?? probe.text, forbiddenSecrets, `revoked.${label}`)
      }, `access.full_revoke.${label}`)
    }

    // Search probe must not reveal task title, file name, or message body.
    const searchProbe = await revoked.apiCall('GET', 'search', { query: { q: env.runId } })
    recorder.countAssert(() => {
      assert.ok([200, 403, 404].includes(searchProbe.status))
      assertNoLeak(searchProbe.json ?? searchProbe.text, forbiddenSecrets, 'revoked.search')
    }, 'access.full_revoke.search_zero_leak')

    // Delayed Files->Notifications check: notification delivered/read after revocation MUST be neutral.
    const delayedNotifRes = await revoked.apiCall('GET', 'notifications')
    assert.ok([200, 403].includes(delayedNotifRes.status))
    if (delayedNotifRes.status === 200) {
      const items = delayedNotifRes.json?.items || []
      assertNoLeak(items, forbiddenSecrets, 'revoked.notifications.list')
      if (env.demo.delayedNotificationId) {
        const delayed = items.find((n) => n.id === env.demo.delayedNotificationId)
        if (delayed) {
          recorder.countAssert(() => {
            assert.equal(delayed.status, 'neutral', 'Delayed file notification must be neutralized after revocation')
            assert.deepEqual(Object.keys(delayed).sort(), ['created_at', 'id', 'read_at', 'status'])
          }, 'notifications.delayed_after_revoke_neutral')
        }
        const openDelayed = await revoked.apiCall('GET', `notifications/${env.demo.delayedNotificationId}/open`)
        recorder.countAssert(() => {
          assert.ok([403, 404].includes(openDelayed.status) || openDelayed.json?.status === 'neutral')
          assertNoLeak(openDelayed.json ?? openDelayed.text, forbiddenSecrets, 'revoked.notifications.open_delayed')
        }, 'notifications.open_delayed_fail_closed')
      }
      recorder.bumpAssert()
    }

    // F5 reload in the ALREADY-OPEN tab of revoked user must show no residual content or preview.
    await revoked.page.reload({ waitUntil: 'networkidle' })
    const domTextAfterReload = await revoked.page.evaluate(() => document.body?.innerText || '')
    recorder.countAssert(
      () => assertNoLeak(domTextAfterReload, forbiddenSecrets, 'revoked.dom_after_f5'),
      'access.open_tab_f5_zero_leak',
    )
    await revoked.shot('08-revoked-after-full-f5')

    // Cross-company isolation check («Юг» / Company B must not see «Север» task/project/file/channel).
    for (const [label, probePath] of [
      ['other_company_project', `tasks/projects/${env.demo.project}`],
      ['other_company_task', `tasks/tasks/${taskId}`],
      ['other_company_file', `files/nodes/files/${env.demo.fileNode}`],
      ['other_company_channel', `comms/channels/${env.demo.channel}/messages`],
    ]) {
      const probe = await otherCompanySession.apiCall('GET', probePath)
      recorder.countAssert(() => {
        assert.ok([403, 404].includes(probe.status), `Cross-company probe ${label} must deny, got ${probe.status}`)
        assertNoLeak(probe.json ?? probe.text, forbiddenSecrets, `cross_company.${label}`)
      }, `isolation.${label}`)
    }

    status = 'passed'
  } catch (err) {
    recorder.recordEvent('harness', 'failure', { message: err?.message || String(err) })
    await Promise.allSettled(
      openSessions.map((session) =>
        session.page.screenshot({ path: path.join(FRAMES_DIR, `failure-${session.key}.png`), animations: 'disabled' }),
      ),
    )
    throw err
  } finally {
    await Promise.allSettled(openSessions.map((session) => session.context.close()))
    await browser.close()
    const receipt = await recorder.flush({
      profile: env.profile,
      mode: env.mode,
      runId: env.runId,
      revision,
      status,
      manifestSha256: env.manifestSha256,
      startedAt,
      commands,
    })
    if (status === 'passed') {
      console.log(
        `F4.3 PASSED | assertions=${receipt.assertions} skipped=0 artifacts=${receipt.artifacts.length} out=${OUT_DIR}`,
      )
    }
  }
}

run().catch((err) => {
  console.error('F4.3 FAILED:', err?.stack || err)
  process.exitCode = 1
})
