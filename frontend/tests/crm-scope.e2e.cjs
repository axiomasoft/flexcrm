// F0.1. The isolated S06 runner owns both tenant seeds and teardown. See evidence/routes.md.
const { isDeepStrictEqual } = require('node:util')
const fs = require('node:fs')
const path = require('node:path')
const { randomUUID } = require('node:crypto')
const { setTimeout: delay } = require('node:timers/promises')

const { CRM_TEST_MODE: mode, CRM_TEST_BASE_URL: origin, FLEXCRM_TEST_RUN_ID: run } = process.env
const local = mode === 'local'
const api = '/api/v1/'
const workspace = api + 'ui/workspace/'
const bootstrap = api + 'ui/bootstrap'
const switchRole = api + 'auth/switch-role'
const uuid = /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/
let step = 'S06 configuration'
let assertions = 0
let failures = 0

class ScopeError extends Error {}

function requireCase(ok, name) {
  if (!ok) throw new ScopeError(name)
}

function fixtures() {
  const { CRM_FIXTURE_MANIFEST: manifest, RUN: output, FLEXCRM_PROFILE: profile } = process.env
  requireCase(profile === 'm1-mvp' && /^[a-f0-9]{8}$/.test(run), 'profile / run')
  requireCase(manifest && output && origin && (local || mode === 'product'), 'missing S06 inputs')
  const f = JSON.parse(fs.readFileSync(manifest, 'utf8'))
  requireCase(f.environment === 'testing' && f.synthetic === true && f.run_id === run, 'test stand')
  requireCase(
    f.origins[mode] === origin && f.origins.local !== f.origins.product,
    'origin mismatch',
  )
  for (const url of [f.origins.local, f.origins.product]) {
    const u = new URL(url)
    requireCase(
      u.origin === url &&
        /^https?:$/.test(u.protocol) &&
        ['127.0.0.1', '[::1]', 'localhost'].includes(u.hostname),
      'isolated loopback only',
    )
  }
  const repo = fs.realpathSync(path.resolve(__dirname, '../..'))
  const dir = fs.realpathSync(output)
  requireCase(dir !== repo && !dir.startsWith(repo + path.sep), 'external output directory')
  const { north, south, west, actors, objects } = f
  requireCase(north.account === south.account && north.account !== west.account, 'two accounts')
  requireCase(new Set([north.company, south.company, west.company]).size === 3, 'three companies')
  requireCase(north.database === south.database && north.database !== west.database, 'separate DBs')
  for (const scope of [north, south, west]) {
    requireCase(
      uuid.test(scope.account) &&
        uuid.test(scope.company) &&
        scope.database ===
          'acc_' + scope.account.replaceAll('-', '').slice(0, 16) + '_sim_' + run + '_test',
      'tenant',
    )
  }
  for (const key of ['anna', 'boris', 'vera', 'west']) {
    const actor = actors[key]
    requireCase(
      /^[^@\s]+@[^@\s]+\.test$/.test(actor.email) && actor.password && uuid.test(actor.role),
      'synthetic actor',
    )
  }
  requireCase(uuid.test(actors.anna.second) && actors.anna.second !== actors.anna.role, 'two roles')
  for (const key of ['project', 'task', 'message', 'folder', 'file', 'assigned', 'revisionNode'])
    requireCase(uuid.test(objects[key]), 'object UUID')
  requireCase(
    objects.task !== objects.assigned && objects.file !== objects.revisionNode,
    'distinct fixtures',
  )
  for (const key of ['northTitle', 'westTitle', 'projectName', 'fileName'])
    requireCase(
      typeof objects[key] === 'string' && objects[key].startsWith('S06-'),
      'synthetic marker',
    )
  requireCase(objects.northTitle !== objects.westTitle, 'distinct title markers')
  f.out = path.join(dir, 'F0.1', mode)
  fs.mkdirSync(path.dirname(f.out), { recursive: true })
  fs.mkdirSync(f.out, { mode: 0o700 })
  return f
}

function check(ok, name) {
  assertions++
  if (!ok) failures++
  console.log(JSON.stringify({ step, name, pass: !!ok }))
}

function absent(value, markers) {
  const data = JSON.stringify(value)
  return markers.every((marker) => !data.includes(marker))
}

async function connect(browser, actor, scope, label) {
  const context = await browser.newContext({ baseURL: origin, serviceWorkers: 'block' })
  context.setDefaultTimeout(10000)
  await context.route('**/*', (route) =>
    new URL(route.request().url()).origin === origin ? route.continue() : route.abort(),
  )
  const headers = { Origin: origin, Referer: origin + '/login', Accept: 'application/json' }
  async function request(owner, url, data, expected = 200, forbidden = [], key = randomUUID()) {
    const method = data === undefined ? 'GET' : 'POST'
    const csrf = (await context.cookies(origin)).find((c) => c.name === 'XSRF-TOKEN')
    if (csrf) headers['X-XSRF-TOKEN'] = decodeURIComponent(csrf.value)
    const response = await context.request.fetch(url, {
      method,
      data,
      maxRedirects: 0,
      timeout: 10000,
      headers: { ...headers, 'Idempotency-Key': key },
    })
    const type = response.headers()['content-type']?.split(';')[0]
    const fallback = !local && owner === 'Files'
    const body = fallback ? await response.text() : await response.json().catch(() => null)
    const status = response.status()
    const fields = Object.keys(fallback ? {} : (body ?? {})).filter((k) => /^[a-z_]{1,48}$/.test(k))
    const uri = url.replace(/[a-f0-9-]{36}/g, '{id}')
    console.log(JSON.stringify({ label, owner, method, uri, key, status, expected, type, fields }))
    await response.dispose()
    check(
      status === expected &&
        (fallback
          ? type === 'text/html' && body.includes('id="__nuxt"')
          : body !== null && typeof body === 'object'),
      method + ' ' + uri,
    )
    if (forbidden.length) {
      // RFC 9457 instance echoes the requested path. Only disregard an exact echo.
      const fields = status >= 400 && body?.instance === url ? { ...body, instance: uri } : body
      check(absent(fields, forbidden), 'no hidden fields')
    }
    if (owner === 'OfficeRuntime')
      requireCase(status === expected && body !== null, 'Workspace configuration')
    if (owner === 'Central' || url === bootstrap || url === switchRole)
      requireCase(status === expected && body, 'identity failed')
    return body
  }
  async function activate(company, role) {
    requireCase(company.account === scope.account, 'actor account')
    if (!headers.Authorization) {
      const account = await request('Central', api + 'auth/switch-account', {
        account_id: company.account,
        company_id: company.company,
      })
      requireCase(
        account.company_id === company.company &&
          account.account_id === company.account &&
          account.assertion,
        'account binding',
      )
      headers.Authorization = 'Bearer ' + account.assertion
    }
    headers['FlexCrm-Company-Id'] = company.company
    delete headers['FlexCrm-Active-Role']
    let boot = await request('Organization', bootstrap)
    requireCase(
      boot.tenant.account_id === company.account && boot.context.company_id === company.company,
      'bootstrap scope',
    )
    headers['FlexCrm-Active-Role'] = boot.context.active_role_id
    if (role && role !== boot.context.active_role_id) {
      requireCase(
        boot.context.switchable_roles.some((r) => r.role_id === role),
        'role not assigned',
      )
      await request('Access', switchRole, { role_id: role, company_id: company.company })
      headers['FlexCrm-Active-Role'] = role
      boot = await request('Organization', bootstrap)
      requireCase(
        boot.context.active_role_id === role &&
          boot.context.company_id === company.company &&
          boot.tenant.account_id === company.account,
        'role binding',
      )
    }
    return boot.context
  }
  const csrf = await context.request.get('/sanctum/csrf-cookie', { maxRedirects: 0, headers })
  requireCase(csrf.ok(), 'CSRF activation')
  await request('Central', api + 'auth/login', {
    email: actor.email,
    password: actor.password,
    device_name: 'S06-' + run,
  })
  const boot = await activate(scope, actor.role)
  return { context, request, activate, boot }
}

async function matrix(browser, f) {
  const { actors, north, south, west, objects: o } = f
  const hidden = [
    o.task,
    o.northTitle,
    o.project,
    o.projectName,
    o.folder,
    o.file,
    o.fileName,
    o.message,
  ]
  const privateTask = [o.task, o.northTitle, o.message]
  const thread = { kind: 'task', id: o.task }
  const create = { title: 'S06-' + run }
  const task = async (client, id) => {
    const body = await client.request('Tasks', workspace + 'view', { view: 'task', id })
    check(body?.tasks?.length === 1 && body.tasks[0].id === id, 'task detail')
    return body?.tasks?.[0]
  }
  async function empty(client, view, id, markers) {
    const owner = view === 'task' ? 'Tasks' : 'Projects'
    const read = (target) =>
      client.request(owner, workspace + 'view', { view, id: target }, 200, markers)
    const result = await read(id)
    const unknown = await read(randomUUID())
    check(
      result?.tasks?.length === 0 &&
        result?.projects?.length === 0 &&
        isDeepStrictEqual(unknown, result),
      view + ' matches unknown ID (target 404)',
    )
  }

  step = 'Anna / North'
  const anna = await connect(browser, actors.anna, north, 'anna')
  const otherRole = anna.boot.switchable_roles.find((r) => r.role_id === actors.anna.second)
  requireCase(
    otherRole && anna.boot.companies.some((c) => c.company_id === south.company),
    'Anna scope',
  )
  const view = await anna.request(
    'OfficeRuntime',
    workspace + 'view',
    { view: 'tasks', page: 1, size: 1 },
    local ? 200 : 404,
    local ? [] : hidden,
  )
  if (!local) return product(browser, anna, f, hidden)
  requireCase(
    view.company === north.company && view.size === 1 && view.tasks.length === 1,
    'paged view',
  )
  await anna.request('Tasks', workspace + 'view', { view: 'tasks', size: 101 }, 422)
  const northTask = await task(anna, o.task)
  check(northTask?.title === o.northTitle && absent(northTask, [o.westTitle]), 'North marker')
  const project = await anna.request('Projects', workspace + 'view', {
    view: 'project',
    id: o.project,
  })
  check(
    project?.projects?.some((p) => p.id === o.project && p.title === o.projectName),
    'project marker',
  )
  const messages = await anna.request('Messenger', workspace + 'thread', thread)
  check(
    messages?.messages?.some((m) => m.id === o.message),
    'message ID',
  )
  const files = await anna.request('Files', workspace + 'drive', { parent: o.folder })
  check(
    files?.items?.some((n) => n.id === o.file && n.name === o.fileName),
    'file marker',
  )

  step = 'West / same task UUID'
  const b = await connect(browser, actors.west, west, 'west')
  const twin = await task(b, o.task)
  check(twin?.title === o.westTitle && absent(twin, [o.northTitle]), 'West marker')
  step = 'Boris / assigned only'
  const boris = await connect(browser, actors.boris, north, 'boris')
  const assigned = await task(boris, o.assigned)
  const list = await boris.request('Tasks', workspace + 'view', { view: 'tasks' }, 200, hidden)
  check(list?.total === 1 && list.tasks[0]?.id === o.assigned, 'assigned only')
  await empty(boris, 'project', o.project, hidden)
  await empty(boris, 'task', o.task, hidden)
  await boris.request('Messenger', workspace + 'thread', thread, 404, hidden)
  await boris.request('Files', workspace + 'drive', { parent: o.folder }, 404, hidden)

  step = 'Vera / read only'
  const vera = await connect(browser, actors.vera, north, 'vera')
  const doc = { id: o.revisionNode }
  const info = await vera.request('Files', workspace + 'document-info', doc)
  const session = await vera.request('Files', workspace + 'document-session', doc)
  check(info?.id === doc.id && session?.mode === 'read', 'read-only document session')
  await vera.request('Files', workspace + 'document-info', { id: o.file }, 404, hidden)
  await vera.request(
    'Files',
    workspace + 'document-rename',
    { ...doc, name: 'S06-Denied', sequence: info.sequence },
    403,
    hidden,
  )
  check(
    isDeepStrictEqual(info, await anna.request('Files', workspace + 'document-info', doc)),
    'owner confirms unchanged document',
  )

  step = 'Anna / project creation'
  const created = await anna.request('Projects', workspace + 'project', create)
  requireCase(uuid.test(created?.id), 'created project ID')
  const result = await anna.request('Projects', workspace + 'view', {
    view: 'project',
    id: created.id,
  })
  check(result?.projects?.[0]?.title === create.title, 'read after create')
  step = 'Boris / submit'
  requireCase(
    assigned?.status === 'in_progress' && Number.isInteger(assigned.version),
    'submit fixture',
  )
  const { data: submit, key } = await submitWithLostReply(boris.context, f, assigned.version)
  const reviewed = await task(anna, o.assigned)
  check(
    reviewed?.status === 'review' && reviewed.version === assigned.version + 1,
    'owner confirms submit',
  )
  await boris.request('Tasks', workspace + 'transition', submit, 409, hidden, key)
  await boris.request(
    'Tasks',
    workspace + 'transition',
    { ...submit, action: 'pause' },
    409,
    hidden,
    key,
  )
  check(isDeepStrictEqual(reviewed, await task(boris, o.assigned)), 'no repeat transition')
  const fresh = await connect(browser, actors.boris, north, 'boris-new')
  check(isDeepStrictEqual(reviewed, await task(fresh, o.assigned)), 'new session confirms version')
  await fresh.context.close()

  step = 'Anna / direct and reload'
  await direct(anna.context, f, true)
  step = 'Boris / direct and reload'
  await direct(boris.context, f, false)
  step = 'Anna / role switch'
  await roleSwitch(anna.context, f, otherRole.name)
  await anna.context.close()
  step = 'Anna / restricted role'
  const worker = await connect(
    browser,
    { ...actors.anna, role: actors.anna.second },
    north,
    'worker',
  )
  const member = await worker.request('Projects', workspace + 'view', {
    view: 'project',
    id: o.project,
  })
  check(member?.projects?.[0]?.id === o.project, 'visible membership')
  await worker.request('Projects', workspace + 'project', { title: 'S06-Denied' }, 403, hidden)
  await empty(worker, 'task', o.task, privateTask)
  await direct(worker.context, f, false, 'worker-')
  step = 'Anna / South'
  await worker.activate(south)
  const southList = await worker.request(
    'Tasks',
    workspace + 'view',
    { view: 'tasks' },
    200,
    hidden,
  )
  check(southList.total === 1 && southList.tasks[0].title === 'S06-South-' + run, 'South marker')
  await empty(worker, 'task', o.task, hidden)
  await worker.request('Messenger', workspace + 'thread', thread, 404, hidden)
  step = 'Anna / North restored'
  await worker.activate(north, actors.anna.role)
  check((await task(worker, o.task))?.title === o.northTitle, 'fresh read')
  const projects = await worker.request('Projects', workspace + 'view', { view: 'projects' })
  check(
    projects.total === 2 && projects.projects.every((p) => p.title !== 'S06-Denied'),
    'owner confirms no forbidden writes',
  )
}

// These are verified baseline gaps. None counts as a successful owner operation or ACL test.
async function product(browser, anna, f, hidden) {
  const { actors, north, south, west, objects: o } = f
  for (const [action, data] of [
    ['thread', { kind: 'task', id: o.task }],
    ['drive', { parent: o.folder }],
    ['project', { title: 'S06-' + run }],
    ['transition', { id: o.assigned, action: 'submit', version: 2 }],
  ])
    await anna.request('OfficeRuntime', workspace + action, data, 404, hidden)

  step = 'Product / owner API gaps'
  const boris = await connect(browser, actors.boris, north, 'boris')
  const vera = await connect(browser, actors.vera, north, 'vera')
  const b = await connect(browser, actors.west, west, 'west')
  const readTask = (client, id) =>
    client.request('Tasks', api + 'tasks/tasks/' + id, undefined, 403, hidden)
  const file = (client, id) =>
    client.request('Files', '/api/vaulter/v1/nodes/' + id, undefined, 200, hidden)
  for (const client of [anna, boris]) {
    const denial = await readTask(client, o.task)
    check(denial?.error_code === 'authorization_denied', 'F2.4 task boundary')
    const project = await client.request(
      'Projects',
      api + 'tasks/projects/' + o.project,
      undefined,
      500,
      hidden,
    )
    check(project?.error_code === 'internal.unexpected_error', 'F2.2 context construction failure')
    await client.request(
      'Messenger',
      api + 'discussions/task/' + o.task + '/messages',
      undefined,
      404,
      hidden,
    )
    await file(client, o.file)
  }
  await file(vera, o.revisionNode)
  await file(vera, o.file)
  await readTask(b, o.task)
  await readTask(boris, o.assigned)
  await boris.request('Tasks', api + 'tasks/' + o.assigned + '/submit', { version: 2 }, 403, hidden)
  const create = { name: 'S06-' + run, code: 'S06_' + run.toUpperCase() }
  const problem = await anna.request('Projects', api + 'tasks/projects', create, 500, hidden)
  check(problem?.error_code === 'internal.unexpected_error', 'F2.2 create not available')
  step = 'Product / direct and reload'
  await direct(anna.context, f, true)
  await direct(boris.context, f, false)
  step = 'Product / change role and company'
  const worker = await connect(
    browser,
    { ...actors.anna, role: actors.anna.second },
    north,
    'worker',
  )
  await worker.request('OfficeRuntime', workspace + 'project', create, 404, hidden)
  await worker.activate(south)
  await worker.request(
    'OfficeRuntime',
    workspace + 'view',
    { view: 'task', id: o.task },
    404,
    hidden,
  )
  await worker.request('Tasks', api + 'tasks/tasks/' + o.task, undefined, 404, hidden)
  await worker.activate(north, actors.anna.role)
}

// Capture layout without user text, message bodies, images or avatar data.
async function frame(page, f, name) {
  await page.screenshot({
    path: path.join(f.out, name + '.png'),
    style:
      '* { color:transparent!important; -webkit-text-fill-color:transparent!important; text-shadow:none!important; background-image:none!important } img,canvas,video,iframe,svg { visibility:hidden!important }',
  })
}

async function inspect(page, o, visible, requested = null) {
  const snapshot = await page.evaluate(
    ({ task, northTitle, message, requested }) => {
      const client =
        document.querySelector('#__nuxt').__vue_app__.config.globalProperties.$queryClient
      const has = (value) =>
        [task, northTitle, message, requested].filter(Boolean).some((s) => value.includes(s))
      const queries = client.getQueryCache().getAll()
      // Error.message and Error.cause are non-enumerable. Causes can be cyclic.
      const seen = new WeakSet()
      function containsMarker(value) {
        if (typeof value === 'string') return has(value)
        if (!value || typeof value !== 'object' || seen.has(value)) return false
        seen.add(value)
        return Object.getOwnPropertyNames(value).some(
          (field) => has(field) || containsMarker(value[field]),
        )
      }
      const storage = [window.localStorage, window.sessionStorage].map((s) => JSON.stringify(s))
      // The URL supplies the requested task ID even for a missing object.
      const keyLeak = queries.some((q) => {
        const key = structuredClone(q.queryKey)
        const params = key.at(-1)
        if (requested && params?.view === 'task' && params.id === requested) delete params.id
        return has(JSON.stringify(key))
      })
      return {
        dom: has(document.body.innerHTML),
        cache: queries.some((q) => containsMarker(q.state) || containsMarker(q.meta)),
        keyLeak,
        stored: storage.some(has),
      }
    },
    { ...o, requested },
  )
  check(
    snapshot.dom === visible &&
      snapshot.cache === visible &&
      !snapshot.stored &&
      (visible || !snapshot.keyLeak),
    'DOM, query state, keys and storage',
  )
}

async function direct(context, f, allowed, prefix = '') {
  const o = f.objects
  let hidden
  const targets = allowed
    ? [['allowed', o.task]]
    : [
        ['hidden', o.task],
        ['unknown', randomUUID()],
      ]
  for (const [name, id] of targets) {
    const page = await context.newPage()
    for (const phase of ['direct', 'reload']) {
      const detail = page.waitForResponse((r) => {
        const url = new URL(r.url()).pathname
        return url === workspace + 'view' && r.request().postDataJSON()?.id === id
      })
      const [response] = await Promise.all([
        detail,
        phase === 'direct' ? page.goto('/work/tasks?task=' + id) : page.reload(),
      ])
      check(response.status() === (local ? 200 : 404), name + ' ' + phase + ' HTTP')
      const body = await response.json()
      if (local && allowed) {
        await page.getByRole('heading', { name: o.northTitle, exact: true }).waitFor()
      } else {
        check(absent(body, [id, o.task, o.message, o.northTitle]), 'no detail in response')
        if (local) {
          await page.getByText('Задача недоступна', { exact: true }).first().waitFor()
          if (!hidden) hidden = body
          check(body.tasks?.length === 0 && isDeepStrictEqual(body, hidden), 'neutral detail')
        } else {
          await page.getByRole('alert').first().waitFor()
        }
      }
      await inspect(page, o, allowed && local, allowed && local ? null : id)
      await frame(page, f, prefix + name + '-' + phase)
    }
    await page.close()
  }
}

// The stand observer publishes the event receipt atomically after PostgreSQL commit.
async function submitWithLostReply(context, f, version) {
  const page = await context.newPage()
  const receipt = path.join(f.out, 'submit.json')
  const complete = Promise.withResolvers()
  requireCase(!fs.existsSync(receipt), 'old submit receipt')
  await page.route(
    workspace + 'transition',
    async (route) => {
      try {
        const request = route.request()
        const key = request.headers()['idempotency-key']
        const data = request.postDataJSON()
        requireCase(
          uuid.test(key) &&
            data.action === 'submit' &&
            data.version === version &&
            data.id === f.objects.assigned,
          'unexpected transition',
        )
        const response = await route.fetch({ maxRedirects: 0 })
        const body = await response.json()
        requireCase(response.status() === 200 && body.ok === true, 'submit rejected')
        for (let i = 0; i < 100 && !fs.existsSync(receipt); i++) await delay(50)
        const event = JSON.parse(fs.readFileSync(receipt, 'utf8'))
        requireCase(
          event.run === run &&
            event.task === data.id &&
            uuid.test(event.event) &&
            event.version === version + 1,
          'submit journal',
        )
        console.log(
          JSON.stringify({
            label: 'boris',
            owner: 'Tasks',
            method: 'POST',
            uri: workspace + 'transition',
            key,
            status: response.status(),
            fields: Object.keys(body),
            event: event.event,
            reply: 'dropped after commit',
          }),
        )
        await route.abort('failed')
        complete.resolve({ data, key })
      } catch {
        await route.abort().catch(() => {})
        complete.resolve(null)
      }
    },
    { times: 1 },
  )
  await page.goto('/work/tasks?task=' + f.objects.assigned)
  await page.getByRole('button', { name: 'На проверку', exact: true }).waitFor()
  await frame(page, f, 'before-submit')
  const [failed] = await Promise.all([
    page.waitForEvent('requestfailed', (r) => r.url() === origin + workspace + 'transition'),
    page.getByRole('button', { name: 'На проверку', exact: true }).click(),
  ])
  const attempt = await complete.promise
  requireCase(attempt && failed.failure(), 'submit reply not lost')
  await page.reload()
  await page.getByText('На проверке', { exact: true }).first().waitFor()
  await frame(page, f, 'after-submit')
  await page.close()
  return attempt
}

async function roleSwitch(context, f, roleName) {
  const page = await context.newPage()
  const o = f.objects
  await page.goto('/work/tasks')
  await page.getByText(o.northTitle, { exact: true }).first().waitFor()
  await inspect(page, o, true)
  await frame(page, f, 'before-switch')
  let delivered = false
  const pending = Promise.withResolvers()
  const released = Promise.withResolvers()
  await page.route(
    (url) =>
      url.origin === origin &&
      (url.pathname === workspace + 'view' || url.pathname === api + 'tasks/tasks'),
    async (route) => {
      try {
        const response = await route.fetch({ maxRedirects: 0, timeout: 8000 })
        const body = await response.json()
        requireCase(
          response.ok() && !absent(body, [o.northTitle]) && !absent(body, [o.task]),
          'old data',
        )
        pending.resolve()
        // Hold the real result while the active role changes. Cancellation is a valid outcome.
        await delay(2000)
        delivered = true
        await route.fulfill({ response })
        released.resolve(true)
      } catch {
        pending.resolve(false)
        released.resolve(false)
      }
    },
    { times: 1 },
  )
  await page.getByPlaceholder('Поиск по задачам').fill('S06-')
  const timeout = setTimeout(() => pending.resolve(false), 10000)
  const started = await pending.promise
  clearTimeout(timeout)
  requireCase(started !== false, 'no real delayed response')
  await page.getByRole('button', { name: 'Меню профиля' }).click()
  const [changed, boot] = await Promise.all([
    page.waitForResponse((r) => new URL(r.url()).pathname === switchRole),
    page.waitForResponse((r) => new URL(r.url()).pathname === bootstrap),
    page.getByRole('button', { name: roleName, exact: true }).click(),
  ])
  const scope = (await boot.json()).context
  requireCase(
    changed.ok() &&
      scope.active_role_id === f.actors.anna.second &&
      scope.company_id === f.north.company,
    'role switch not confirmed',
  )
  check(!delivered, 'new role before old result')
  await page.evaluate(({ task, northTitle }) => {
    window.s06Frames = { stale: false, active: true }
    const watch = () => {
      const html = document.body.innerHTML
      if (html.includes(task) || html.includes(northTitle)) window.s06Frames.stale = true
      if (window.s06Frames.active) requestAnimationFrame(watch)
    }
    watch()
  }, o)
  await inspect(page, o, false)
  check(await released.promise, 'delayed response released')
  await page.evaluate(
    () => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))),
  )
  await inspect(page, o, false)
  check(
    await page.evaluate(() => {
      window.s06Frames.active = false
      return !window.s06Frames.stale
    }),
    'no stale frame',
  )
  await frame(page, f, 'after-switch')
  await page.close()
}

async function main() {
  const f = fixtures()
  step = 'Chromium'
  const browser = await require('playwright').chromium.launch()
  try {
    console.log(JSON.stringify({ run, mode, browser: browser.version() }))
    await matrix(browser, f)
    console.log(JSON.stringify({ assertions, failures, mode }))
    if (failures) process.exitCode = 1
  } finally {
    await browser.close()
  }
}

main().catch((error) => {
  // Playwright errors may contain request payloads, cookies or user strings.
  const reason = error instanceof ScopeError ? error.message : 'F0.1 incomplete'
  console.error(JSON.stringify({ step, reason, assertions, failures }))
  process.exitCode = 1
})
