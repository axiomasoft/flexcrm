const { chromium } = require('playwright')
const { execFileSync } = require('node:child_process')

const assert = require('node:assert/strict')
// Only the disposable project may receive fixtures.
const compose = (...args) =>
  execFileSync(
    'docker',
    ['compose', '-p', 'flexcrm-workspace-check', '-f', 'compose.dev.yaml', ...args],
    { encoding: 'utf8' }
  ).trim()
assert.equal(compose('port', 'edge-proxy', '8080'), '127.0.0.1:18088')
const seed = JSON.parse(compose('config', '--format', 'json')).services['dev-bootstrap'].environment
assert.equal(seed.APP_ENV, 'local')
const origin = 'http://127.0.0.1:18088'
;(async () => {
  const b = await chromium.launch()
  try {
    const started = Date.now()
    let readsRemaining = Infinity
    async function connect(
      email = seed.FLEXCRM_SEED_ADMIN_EMAIL,
      password = seed.FLEXCRM_SEED_ADMIN_PASSWORD
    ) {
      const page = await b.newPage({ baseURL: origin })
      page.setDefaultTimeout(7500)
      const ctx = page.request
      const headers = {
        Origin: origin,
        Referer: origin + '/login',
        Accept: 'application/json',
        'Content-Type': 'application/json',
      }
      const req = async (path, data) => {
        const csrf = (await page.context().cookies(origin)).find((x) => x.name === 'XSRF-TOKEN')
        if (csrf) headers['X-XSRF-TOKEN'] = decodeURIComponent(csrf.value)
        const r = await ctx.fetch('/api/v1/' + path, {
          method: data ? 'POST' : 'GET',
          headers: { ...headers, 'Idempotency-Key': crypto.randomUUID() },
          data,
        })
        if (r.headers()['x-ratelimit-limit'] === '120')
          readsRemaining = Number(r.headers()['x-ratelimit-remaining'])
        const body = await r.json().catch(() => ({}))
        if (!r.ok()) {
          throw Object.assign(Error(path + ' ' + r.status()), { status: r.status() })
        }
        return body
      }
      await ctx.get('/sanctum/csrf-cookie', { headers })
      const auth = await req('auth/login', {
        email,
        password,
        device_name: 'Local smoke test',
      })
      const account = auth.accounts[0]
      const s = await req('auth/switch-account', {
        account_id: account.account_id,
        company_id: account.last_company_id,
      })
      headers.Authorization = 'Bearer ' + s.assertion
      headers['FlexCrm-Company-Id'] = s.company_id
      const boot = await req('ui/bootstrap')
      headers['FlexCrm-Active-Role'] = boot.context.active_role_id
      const call = (name, data) =>
        req('ui/workspace' + (name ? '/' + name : ''), name ? data || {} : null)
      const state = await call()
      const view = (view, params = {}) => call('view', { view, ...params })
      return { call, state, page, view }
    }
    const admin = await connect()
    const id = Date.now(),
      person = {
        name: 'Коллега ' + id,
        email: 'person' + id + '@example.test',
        operation: crypto.randomUUID(),
        password: crypto.randomUUID(),
      }
    const user = (await admin.call('employee', person)).id
    assert.equal(user, (await admin.call('employee', person)).id)
    const { call, state, page: employeePage, view } = await connect(person.email, person.password)
    assert.equal(state.actor, user)
    const { id: project } = await admin.call('project', { title: 'Проверка ' + id })
    const parent = (await admin.call()).projects.find((x) => x.id === project).drive_id
    const { id: task } = await admin.call('task', {
      title: 'Приёмка ' + id,
      assignee_id: admin.state.actor,
      priority: 3,
      requires_acceptance: false,
      project_id: project,
    })
    const pageOne = await admin.view('tasks', { project, q: 'Приёмка', role: 'self', size: 1 })
    assert.deepEqual(
      pageOne.tasks.map((t) => t.id),
      [task]
    )
    assert.equal(pageOne.counts.open, 1)
    assert.equal(pageOne.counts.done, 0)
    assert.equal((await admin.view('tasks', { project, q: '%' })).total, 0)
    assert.deepEqual((await admin.view('tasks', { project, size: 1, page: 2 })).tasks, [])
    assert.deepEqual((await admin.view('people')).tasks, [])
    assert.deepEqual((await admin.view('team')).tasks, [])
    assert.deepEqual((await admin.view('drive')).tasks, [])
    const summary = await admin.view('projects', { q: String(id) })
    assert.equal(summary.total, 1)
    assert.equal(summary.projects[0].task_count, 1)
    assert.equal(summary.projects[0].member_count, 1)
    assert.deepEqual(summary.projects[0].members, [])
    assert.ok(!Object.hasOwn(pageOne.tasks[0], 'description'))
    assert.deepEqual(summary.tasks, [])
    for (const invalid of [{ size: 101 }, { page: 0 }, { sort: 'unknown' }])
      await assert.rejects(admin.view('tasks', invalid), (e) => e.status === 422)
    await assert.rejects(admin.view('task'), (e) => e.status === 422)
    const data = Buffer.from('Приложение').toString('base64')
    const upload = { operation: crypto.randomUUID(), parent, name: 'проверка.txt', data }
    const f = await admin.call('upload', upload)
    assert.equal(f.id, (await admin.call('upload', upload)).id)
    const doc = await admin.call('document', { name: 'План проекта', parent })
    await assert.rejects(
      admin.call('document', { name: 'План проекта', parent }),
      (e) => e.status === 409
    )
    const entries = async () => (await admin.call('drive', { parent })).items
    const drafts = await Promise.all([
      admin.call('document', { parent }),
      admin.call('document', { parent }),
    ])
    const names = (await entries())
      .filter((item) => drafts.some((draft) => draft.id === item.id))
      .map((item) => item.name)
    assert.deepEqual(names.sort(), ['Новый документ', 'Новый документ (2)'])
    const rename = {
      id: doc.id,
      sequence: (await entries()).find((i) => i.id === doc.id).sequence,
      name: 'План работ',
    }
    await assert.rejects(
      admin.call('document-rename', { ...rename, id: f.id }),
      (e) => e.status === 404
    )
    await assert.rejects(
      admin.call('document-rename', { ...rename, name: 'проверка.txt' }),
      (e) => e.status === 409
    )
    await assert.rejects(
      admin.call('document-rename', { ...rename, name: 'план/работ' }),
      (e) => e.status === 422
    )
    const company = { id: state.company, kind: 'company' }
    for (const a of [call, admin.call])
      assert.equal(
        (await a('thread', company)).messages.filter((x) => x.sender_type === 'system').length,
        1
      )
    async function check(visible) {
      const current = await call()
      assert.equal((await view('task', { id: task })).tasks.length, Number(visible))
      assert.equal((await view('project', { id: project })).projects.length, Number(visible))
      assert.equal(
        (await view('tasks', { project, status: 'all', q: 'Приёмка' })).total,
        Number(visible)
      )
      assert.equal(
        current.projects.some((p) => p.id === project),
        visible
      )
      assert.equal(
        current.tasks.some((t) => t.id === task),
        visible
      )
      assert.equal(
        (await call('drive')).items.some((i) => i.id === parent),
        visible
      )
      assert.equal(
        (await call('threads')).threads.some((i) => i.id === project),
        visible
      )
      for (const [action, args] of [
        ['thread', { kind: 'project', id: project }],
        ['thread', { kind: 'task', id: task }],
        ['drive', { parent }],
        ['download', { id: f.id }],
        ['document-session', doc],
        ['document-info', doc],
        ['document-comments', doc],
      ]) {
        if (visible) {
          let res = await call(action, args)
          if (action === 'download') assert.equal(res.data, data)
        } else await assert.rejects(call(action, args), (e) => [403, 404].includes(e.status))
      }
      console.log('project, task, threads, folder, file visibility', visible)
    }
    await check(false)
    await admin.call('member', { user, project, enabled: true })
    await check(true)
    const review = await admin.call('task', {
      title: 'Расчёт ' + id,
      assignee_id: user,
      priority: 3,
      requires_acceptance: true,
      project_id: project,
    })
    const pages = await Promise.all(
      [1, 2].map((page) => admin.view('tasks', { project, page, size: 1, sort: 'due' }))
    )
    assert.equal(pages[0].total, 2)
    assert.deepEqual(new Set(pages.map((page) => page.tasks[0].id)), new Set([task, review.id]))
    let version = 1
    for (const [action, status] of [
      ['start', 'in_progress'],
      ['pause', 'waiting'],
      ['resume', 'in_progress'],
      ['submit', 'review'],
      ['reject', 'in_progress'],
      ['submit', 'review'],
      ['accept', 'done'],
    ]) {
      const run = ['reject', 'accept'].includes(action) ? admin.call : call
      await run('transition', {
        id: review.id,
        version,
        action,
        reason: action === 'reject' ? 'Уточните расчёт' : null,
      })
      let current = (await call()).tasks.find((x) => x.id === review.id)
      assert.equal(current.status, status)
      version = current.version
      console.log(action, status)
    }
    const done = await admin.view('tasks', { project, status: 'done' })
    assert.deepEqual(
      done.tasks.map((t) => t.id),
      [review.id]
    )
    assert.equal(done.counts.open, 1)
    assert.equal(done.counts.done, 1)
    await admin.call('member', { user, project, enabled: false })
    await check(false)
    const role = admin.state.roles.find((r) => r.code === 'employee').id
    const flags = {
      role,
      user,
      enabled: true,
      chat_write: true,
      disk_write: true,
      all_projects: true,
    }
    await admin.call('assignment', { ...flags, all_projects: false })
    await assert.rejects(call('document-rename', rename), (e) => e.status === 404)
    await admin.call('assignment', flags)
    await check(true)
    const info = await call('document-info', doc)
    assert.equal(info.path.at(-1).id, parent)
    assert.equal(info.name, 'План проекта')
    const proposal = await call('document-ai', { ...doc, prompt: 'Создай таблицу 5×3' })
    assert.deepEqual([proposal.tool, proposal.rows, proposal.columns], ['insert_table', 5, 3])
    await assert.rejects(
      call('document-ai', { ...doc, prompt: 'Таблица 500х4' }),
      (e) => e.status === 422
    )
    await checkOverlappingThreads(admin.page, employeePage, drafts[0].id)
    const url = '/drive/files?folder=' + parent + '&document=' + doc.id
    await Promise.all([admin.page.goto(url), employeePage.goto(url)])
    const text = (page) => page.getByRole('textbox', { name: 'Текст документа' })
    const left = text(admin.page),
      right = text(employeePage)
    await Promise.all([left.waitFor(), right.waitFor()])
    assert((await left.isEditable()) && (await right.isEditable()))
    await Promise.all([left.pressSequentially('План'), right.pressSequentially('Отчёт')])
    for (const page of [admin.page, employeePage]) {
      await page.getByText('Сохранено', { exact: true }).waitFor()
    }
    await admin.page.waitForFunction(
      () => document.querySelector('.tiptap')?.textContent.length === 9
    )
    await employeePage.waitForFunction(
      () => document.querySelector('.tiptap')?.textContent.length === 9
    )
    assert.equal(await left.innerText(), await right.innerText())
    const merged = await left.innerText()
    assert.equal([...merged.replace(/\s/g, '')].sort().join(''), [...'ПланОтчёт'].sort().join(''))
    await admin.page.getByText(new RegExp('Сейчас в документе.*' + person.name)).waitFor()
    const otherTitle = employeePage.getByRole('textbox', { name: 'Название документа' })
    await otherTitle.fill('Вариант коллеги')
    const adminTitle = admin.page.getByRole('textbox', { name: 'Название документа' })
    await adminTitle.fill(rename.name)
    const renamed = admin.page.waitForResponse(
      (r) => r.url().endsWith('/document-rename') && r.ok()
    )
    await adminTitle.press('Enter')
    await renamed
    await admin.page
      .getByRole('navigation', { name: 'Путь на диске' })
      .getByRole('textbox', { name: 'Название документа' })
      .waitFor()
    await otherTitle.press('Enter')
    await employeePage.getByText(/Другой участник уже изменил название/).waitFor()
    assert.equal(await otherTitle.inputValue(), 'Вариант коллеги')
    await otherTitle.press('Escape')
    assert.equal(await otherTitle.inputValue(), rename.name)
    assert.equal(await right.innerText(), merged)
    await checkReview(admin, employeePage, left, right, doc)
    await employeePage.goto('about:blank')
    await admin.page.reload()
    assert.equal(await left.innerText(), merged)
    await admin.page.goto('about:blank')
    console.log('Concurrent editing, presence and reload OK')
    await admin.call('assignment', { ...flags, disk_write: false })
    await assert.rejects(call('document', { parent, name: 'Запрещено' }), (e) => e.status === 403)
    await assert.rejects(call('document-rename', rename), (e) => e.status === 403)
    assert.equal((await call('document-session', doc)).mode, 'read')
    await assert.rejects(call('document-ai', { ...doc, prompt: 'План' }), (e) => e.status === 403)
    await assert.rejects(
      call('document-comment', {
        ...doc,
        body: 'Тест',
        quote: 'А',
        start: 'AQ==',
        end: 'Ag==',
      }),
      (e) => e.status === 403
    )
    const reader = await connect(person.email, person.password)
    await reader.page.goto('/doc/' + doc.id)
    assert.equal(await reader.page.locator('.fx-shell').count(), 0)
    assert.equal(await text(reader.page).innerText(), merged)
    assert.equal(await text(reader.page).evaluate((el) => el.isContentEditable), false)
    assert.equal(await reader.page.getByRole('textbox', { name: 'Название документа' }).count(), 0)
    await reader.page.getByRole('heading', { name: rename.name }).waitFor()
    await reader.page.locator('.vaulter-comment-range').waitFor()
    assert.equal(await reader.page.getByRole('button', { name: 'Vaulter AI' }).count(), 0)
    await reader.page.close()
    console.log('Read-only editor OK')
    await admin.call('assignment', flags)
    const post = {
      kind: 'project',
      id: project,
      client_id: crypto.randomUUID(),
      text: 'Проверено',
    }
    await call('send', post)
    assert.equal((await call('send', post)).messages.length, 1)
    assert.equal(
      (await admin.call('thread', { kind: 'project', id: project })).messages.at(-1).body,
      'Проверено'
    )
    await call('folder', { name: 'Архив', parent })
    await admin.call('assignment', {
      ...flags,
      all_projects: false,
      chat_write: false,
      disk_write: false,
    })
    await check(false)
    // The local API allows 120 reads per minute. Give the independent UI
    // scenario a fresh window when the two-user scenario consumed most of it.
    if (readsRemaining < 70 && Date.now() - started < 61000) {
      await new Promise((resolve) => setTimeout(resolve, 61000 - (Date.now() - started)))
    }
    await checkWorkspaceForms(b)
    console.log('PASS')
  } finally {
    await b.close()
  }
})().catch((err) => {
  console.log(err.stack.slice(0, 350))
  process.exitCode = 1
})

async function checkWorkspaceForms(browser) {
  const page = await browser.newPage({ baseURL: origin })
  page.setDefaultTimeout(10000)
  const btn = (name) => page.getByRole('button', { name, exact: true })
  const field = (name) => page.getByLabel(name, { exact: true })
  await page.goto('/messenger/chats')
  await page.getByPlaceholder('name@company.ru').fill(seed.FLEXCRM_SEED_ADMIN_EMAIL)
  await page.getByPlaceholder('Введите пароль').fill(seed.FLEXCRM_SEED_ADMIN_PASSWORD)
  await btn('Войти').click()
  await page
    .getByRole('log')
    .getByText(/Добро пожаловать в FlexCRM/)
    .waitFor()
  const dialog = page.getByRole('dialog'),
    suffix = Date.now(),
    person = 'Иван ' + suffix,
    task = 'Согласовать договор ' + suffix,
    project = 'Выставка ' + suffix
  await page.goto('/admin/organization')
  await btn('Добавить сотрудника').click()
  await field('Имя и фамилия').fill(person)
  await field('Электронная почта').fill('worker' + suffix + '@example.test')
  await field('Пароль для локального входа').fill(crypto.randomUUID())
  await btn('Создать').click()
  await page.getByRole('row').filter({ hasText: person }).waitFor()
  console.log('Employee OK')
  await page.goto('/admin/access')
  await page
    .getByRole('row')
    .filter({ hasText: person })
    .getByRole('button', { name: 'Настроить' })
    .click()
  await page.getByRole('checkbox', { name: 'Создавать папки и загружать файлы' }).click()
  await btn('Сохранить').click()
  await dialog.waitFor({ state: 'hidden' })
  console.log('Role OK')
  await page.goto('/work/projects')
  await page.emulateMedia({ reducedMotion: 'no-preference' })
  await page.evaluate(() => {
    window.modalFades = 0
    document.addEventListener(
      'transitionrun',
      (event) => {
        if (event.propertyName === 'opacity' && event.target.matches('[role="dialog"]')) {
          window.modalFades++
        }
      },
      true
    )
  })
  await btn('Создать проект').click()
  assert.equal(await page.locator('dialog').count(), 0)
  await dialog.locator('.n-form').waitFor()
  await page.waitForFunction(() => window.modalFades === 1)
  await dialog.evaluate((element) => Promise.all(element.getAnimations().map((a) => a.finished)))
  await field('Название проекта').fill('   ')
  assert.equal(await btn('Создать').isDisabled(), true)
  await page.keyboard.press('Escape')
  await dialog.waitFor({ state: 'hidden' })
  assert.equal(await page.evaluate(() => window.modalFades), 2)
  await btn('Создать проект').click()
  assert.equal(await field('Название проекта').inputValue(), '')
  await field('Название проекта').fill(project)
  await btn('Создать').click()
  const row = dialog.getByText(person, { exact: true }).locator('..')
  await row.getByRole('button', { name: 'Добавить' }).click()
  await row.getByRole('button', { name: 'Убрать' }).waitFor()
  console.log('Project OK')
  await dialog.getByText('Задачи', { exact: true }).click()
  await btn('Создать').click()
  await dialog.getByPlaceholder('Что нужно сделать?').fill(task)
  await dialog.getByLabel('Описание').fill('Проверить реквизиты')
  await btn('Создать задачу').click()
  await btn('Начать работу').click()
  await btn('Завершить').waitFor()
  await field('Сообщение').fill('Есть уточнения')
  await field('Сообщение').press('Enter')
  await page.getByRole('log').getByText('Есть уточнения').waitFor()
  await dialog.getByText('В мессенджер', { exact: false }).click()
  await page.waitForURL(/messenger\/tasks/)
  await page.getByRole('log').getByText('Есть уточнения').waitFor()
  await page.reload()
  await page.getByRole('log').getByText('Есть уточнения').waitFor()
  console.log('Task and shared discussion OK')
  await page.goto('/drive/files')
  await page.getByText(project, { exact: true }).click()
  await page.waitForURL(/folder=/)
  const add = async (label) => {
    await btn('Добавить').click()
    await page.getByText(label, { exact: true }).click()
  }
  await add('Папка')
  await field('Название папки').fill('Подпапка')
  await btn('Создать').click()
  const subfolder = page.getByRole('link', { name: /Подпапка/ })
  assert.match(await subfolder.getAttribute('href'), /folder=/)
  await subfolder.click()
  await page.getByText('В папке пока пусто', { exact: true }).waitFor()
  const chooser = page.waitForEvent('filechooser')
  await add('Файл')
  await (
    await chooser
  ).setFiles({ name: 'memo.txt', mimeType: 'text/plain', buffer: Buffer.from('Контракт') })
  await page.getByText('memo.txt', { exact: true }).waitFor()
  await page.reload()
  const download = page.waitForEvent('download')
  await page.getByText('memo.txt', { exact: true }).click()
  assert.equal((await download).suggestedFilename(), 'memo.txt')
  await add('Текстовый документ')
  const editor = page.getByRole('textbox', { name: 'Текст документа' })
  await editor.waitFor()
  assert.equal(await dialog.count(), 0)
  const title = field('Название документа')
  assert.equal(await title.inputValue(), 'Новый документ')
  assert(await title.evaluate((el) => el.scrollWidth <= el.clientWidth))
  await title.fill('Отмена')
  await title.press('Escape')
  assert.equal(await title.inputValue(), 'Новый документ')
  await title.fill('memo.txt')
  await title.press('Enter')
  await page.getByText(/уже есть объект с таким именем/).waitFor()
  await title.fill('Отчёт')
  const originalUrl = page.url()
  const renamed = page.waitForResponse((r) => r.url().endsWith('/document-rename') && r.ok())
  await editor.click()
  await renamed
  assert.equal(
    await page.getByRole('navigation', { name: 'Путь на диске' }).getByRole('textbox').inputValue(),
    'Отчёт'
  )
  assert.equal(page.url(), originalUrl)
  await btn('Полужирный').click()
  await page.waitForFunction(() => document.activeElement?.classList.contains('tiptap'))
  await page.keyboard.type('Контрольный текст')
  await page.getByText('Сохранено', { exact: true }).waitFor()
  const link = new URL(page.url())
  for (const key of ['workspace', 'company', 'folder', 'document'])
    assert.ok(link.searchParams.get(key))
  await page.reload()
  assert.equal(await editor.locator('strong').innerText(), 'Контрольный текст')
  assert.equal(await title.inputValue(), 'Отчёт')
  await btn('Вернуться в папку').click()
  await page.getByText('memo.txt', { exact: true }).waitFor()
  assert.equal(new URL(page.url()).searchParams.get('folder'), link.searchParams.get('folder'))
  const docLink = page.getByRole('link', { name: /Отчёт/ }).first()
  assert.equal(new URL(await docLink.getAttribute('href'), origin).href, link.href)
  await docLink.click()
  await editor.waitFor()
  await checkOffice(page, btn, editor, link)
  const wrongCompany = new URL(link)
  wrongCompany.searchParams.set('company', crypto.randomUUID())
  await page.goto(wrongCompany.href)
  await page.getByText('Рабочее пространство или компания недоступны').waitFor()
  assert.equal(await editor.count(), 0)
  console.log('UI PASS')
}

async function checkOverlappingThreads(page, peer, id) {
  const originalSize = page.viewportSize()
  await page.setViewportSize({ width: 1600, height: 1000 })
  const button = (name) => page.getByRole('button', { name, exact: true })
  const editor = (target) => target.getByRole('textbox', { name: 'Текст документа' })
  const left = editor(page)
  const right = editor(peer)
  const sentence = 'Оплата поступит в пятницу'
  const select = async (offset, length) => {
    await left.press('Control+Home')
    for (let i = 0; i < offset; i++) await left.press('ArrowRight')
    for (let i = 0; i < length; i++) await left.press('Shift+ArrowRight')
  }
  try {
    await Promise.all([page.goto('/doc/' + id), peer.goto('/doc/' + id)])
    await right.waitFor()
    await left.pressSequentially(sentence)
    await page.getByText('Сохранено', { exact: true }).waitFor()
    await right.getByText(sentence, { exact: true }).waitFor()
    const words = [...Array(3).fill('Оплата'), ...Array(2).fill('поступит'), ...Array(4).fill('пятницу'), sentence]
    for (const [index, word] of words.entries()) {
      await select(sentence.indexOf(word), word.length)
      await left.press('Control+Alt+m')
      const form = page.locator('.draft-card')
      await form.getByText(word, { exact: true }).waitFor()
      await form.getByRole('textbox').fill('Ветка №' + (index + 1))
      await button('Оставить комментарий').click()
      await button('Все обсуждения (' + (index + 1) + ')').waitFor()
    }
    await button('Все 10').click()
    const entries = page.locator('.group-popover .picker-item')
    await entries.nth(6).waitFor()
    assert.equal(await entries.count(), 10)
    await entries.nth(6).click()
    const active = page.locator('.margin-card.active')
    await active.getByText('7 из 10', { exact: true }).waitFor()
    assert.equal(await active.locator('.margin-quote').innerText(), 'пятницу')
    const body = await active.locator('.margin-body').innerText()
    await right.press('Control+Home')
    await right.press('Enter')
    await right.press('Control+Home')
    await right.pressSequentially('Вступление')
    await peer.getByText('Сохранено', { exact: true }).waitFor()
    await left.getByText('Вступление', { exact: true }).waitFor()
    await page.waitForFunction(() => {
      const card = document.querySelector('.margin-card.active')
      const range = document.querySelector('.tiptap .is-active')
      return card && range && Math.abs(card.getBoundingClientRect().top - range.getBoundingClientRect().top) < 5
    })
    assert.equal(await active.locator('.margin-body').innerText(), body)
    assert.equal(await left.locator('.vaulter-comment-range.is-active').innerText(), 'пятницу')

    await left.press('Control+End')
    await left.press('Shift+Home')
    const before = await left.innerText()
    const pill = page.locator('.ai-pill')
    await pill.focus()
    await pill.press('Enter')
    const quick = page.getByRole('textbox', { name: 'Быстрый запрос Vaulter AI' })
    await quick.fill('Переведи в верхний')
    await button('Vaulter AI').click()
    const prompt = page.getByRole('textbox', { name: 'Запрос Vaulter AI', exact: true })
    assert.equal(await prompt.inputValue(), 'Переведи в верхний')
    await prompt.fill('Переведи в верхний регистр')
    await button('Отправить запрос').click()
    await button('Заменить выделение').waitFor()
    assert.equal(await page.locator('.proposal-preview').innerText(), sentence.toUpperCase())
    await button('Отклонить предложение').click()
    assert.equal(await left.innerText(), before)
  } finally {
    await page.setViewportSize(originalSize)
  }
}

async function checkReview(admin, peer, left, right, doc) {
  const page = admin.page
  const button = (name) => page.getByRole('button', { name, exact: true })
  const comment = page.getByRole('textbox', { name: 'Комментарий' })
  const fragment = await left.locator('p').first().innerText()
  await left.locator('p').first().hover()
  await button('Комментировать фрагмент').click()
  await comment.fill('Уточнить сроки')
  await button('Отправить').click()
  await page.locator('.vaulter-comment-range').first().waitFor()
  await button('Ответить').click()
  await comment.fill('В пятницу')
  await button('Отправить').click()
  await page.locator('article').getByText('В пятницу').waitFor()
  const { items } = await admin.call('document-comments', doc)
  assert.equal(items.length, 2)
  assert.equal(items[1].parent, items[0].id)
  assert.equal(items[0].author, admin.state.actor)
  await button('Завершить').click()
  await button('Открыть снова').click()
  await button('Завершить').waitFor()
  await assert.rejects(
    admin.call('document-resolve', {
      ...doc,
      thread: items[0].id,
      version: items[0].version,
      resolved: true,
    }),
    (e) => e.status === 409
  )
  await peer.reload()
  await right.locator('.vaulter-comment-range').first().waitFor()
  await right.press('Control+Home')
  await peer.keyboard.type('X')
  await peer.getByText('Сохранено', { exact: true }).waitFor()
  await page.waitForFunction(() => document.querySelector('.tiptap').textContent.startsWith('X'))
  assert.equal((await left.locator('.vaulter-comment-range').allTextContents()).join(''), fragment)
  await right.press('Control+Home')
  await right.press('Delete')
  await peer.getByText('Сохранено', { exact: true }).waitFor()
  await page.waitForFunction(() => !document.querySelector('.tiptap').textContent.startsWith('X'))
  console.log('Anchors, replies, resolve and peer changes OK')
}

async function checkOffice(page, btn, editor, link) {
  await page.context().grantPermissions(['clipboard-write', 'clipboard-read'])
  await btn('Поделиться').click()
  await page.getByText(/Ссылка скопирована/).waitFor()
  const direct = new URL(await page.evaluate(() => navigator.clipboard.readText()))
  assert.equal(direct.pathname, '/doc/' + link.searchParams.get('document'))
  assert.deepEqual([...direct.searchParams.keys()].sort(), ['company', 'workspace'])
  await btn('На весь экран').click()
  await page.waitForURL(direct.href)
  await page.locator('.standalone .tiptap').waitFor()
  assert.equal(await page.locator('.fx-shell').count(), 0)
  // An unrelated disk notification during a network failure must not discard the editor.
  const originalEditor = await editor.elementHandle()
  await page.route('**/workspace/document-info', (route) => route.abort(), { times: 1 })
  await page.evaluate((company) => {
    const channel = new BroadcastChannel('flexcrm.workspace.v1')
    channel.postMessage({ company, change: 'drive' })
    channel.close()
  }, direct.searchParams.get('company'))
  const warning = page.getByText(/Не удалось обновить сведения о документе/)
  await warning.waitFor()
  await page.getByRole('alert').getByRole('button', { name: 'Повторить' }).click()
  await warning.waitFor({ state: 'hidden' })
  assert.ok(await originalEditor.evaluate((el) => el.isConnected))
  const saved = () => page.getByText('Сохранено', { exact: true }).waitFor()
  await editor.press('Control+End')
  await editor.press('Shift+Home')
  await btn('Vaulter AI').click()
  const prompt = page.getByRole('textbox', { name: 'Запрос Vaulter AI' })
  await prompt.fill('Переведи в верхний регистр')
  await btn('Отправить запрос').click()
  await btn('Заменить выделение').click()
  await saved()
  assert.equal(await editor.innerText(), 'КОНТРОЛЬНЫЙ ТЕКСТ')
  await editor.press('Control+End')
  await editor.press('Enter')
  await prompt.fill('Вставь «Предыдущая версия»')
  await btn('Отправить запрос').click()
  await btn('Вставить в документ').waitFor()
  await editor.pressSequentially('Новая версия')
  await btn('Вставить в документ').click()
  await page.getByText(/Документ изменился/).waitFor()
  assert.doesNotMatch(await editor.innerText(), /Предыдущая версия/)
  await editor.press('Enter')
  await prompt.fill('Создай таблицу задач 4х3')
  await btn('Отправить запрос').click()
  await btn('Вставить в документ').click()
  await saved()
  assert.equal(await editor.locator('tr').count(), 4)
  assert.equal(await editor.locator('th').count(), 3)
  await btn('Закрыть панель').click()
  await editor.press('Control+Home')
  await btn('Изображение').click()
  const png = await page.evaluate(() => {
    const canvas = document.createElement('canvas')
    canvas.width = canvas.height = 16
    canvas.getContext('2d').fillRect(0, 0, 16, 16)
    return canvas.toDataURL().split(',')[1]
  })
  await page.locator('input[type=file]').setInputFiles({
    name: 'mark.png',
    mimeType: 'image/png',
    buffer: Buffer.from(png, 'base64'),
  })
  await btn('Вставить').click()
  const loaded = () =>
    page.waitForFunction(() => document.querySelector('.tiptap img')?.naturalWidth === 16)
  await loaded()
  await saved()
  await btn('Файл').click()
  await page.getByText('Сохранить как').hover()
  const download = page.waitForEvent('download')
  await page.getByText('Документ Word (.docx)').click()
  assert.equal((await download).suggestedFilename(), 'Отчёт.docx')
  await page.reload()
  await editor.locator('table').waitFor()
  await loaded()
  assert.equal(await editor.locator('th').first().innerText(), 'Задача')
  await btn('Вернуться в папку').click()
  await page.getByText('memo.txt', { exact: true }).waitFor()
  assert.equal(new URL(page.url()).searchParams.get('folder'), link.searchParams.get('folder'))
  console.log('Share, standalone, AI, table, export and return OK')
}
