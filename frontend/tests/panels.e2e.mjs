import { openStaticSpa } from './staticSpa.mjs'
import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { chunkOf } from '../scripts/verify-login-bundle.mjs'

import { responses as baseResponses } from './workspaceFixture.mjs'

const ACCOUNT_ID = '01940000-0000-7000-8000-000000000001'
const COMPANY_ID = '01940000-0000-7000-8000-000000000002'
const ROLE_ID = '01940000-0000-7000-8000-000000000003'
const USER_ID = '01940000-0000-7000-8000-000000000004'
const PROJECT_ID = '01940000-0000-7000-8000-000000000005'
const DRIVE_ID = '01940000-0000-7000-8000-000000000006'
const TASK_ID = '01940000-0000-7000-8000-000000000007'
const OTHER_ID = '01940000-0000-7000-8000-000000000008'
const CHANNEL_ID = '01940000-0000-7000-8000-000000000009'
const DOC_ID = '01940000-0000-7000-8000-000000000010'

const account = {
  account_id: ACCOUNT_ID,
  slug: 'test',
  display_name: 'Тест',
  last_company_id: COMPANY_ID,
}
const context = {
  company_id: COMPANY_ID,
  company_name: 'Компания',
  companies: [{ company_id: COMPANY_ID, name: 'Компания' }],
  active_role_id: ROLE_ID,
  active_role_name: 'Сотрудник',
  role_epoch: 1,
  switchable_roles: [],
  ui_capabilities_hash: 'test',
}
const projectDetail = {
  id: PROJECT_ID,
  company_id: COMPANY_ID,
  code: 'PRJ1',
  name: 'Проект А',
  status: 'active',
  visibility: 'internal_company',
  version: 1,
  acl_epoch: 1,
  provisioning_state: 'ready',
  drive_id: DRIVE_ID,
  memberRefs: [{ userId: USER_ID, role: 'project_owner' }],
}
const original = {
  id: TASK_ID,
  title: 'Отчёт за неделю',
  status: 'review',
  project_id: PROJECT_ID,
  author_id: USER_ID,
  assignee_id: USER_ID,
  priority: 1,
  version: 1,
  requires_acceptance: true,
  description: null,
  created_at: '2026-01-01',
  updated_at: null,
  due_at: null,
}
const other = { ...original, id: OTHER_ID, title: 'Другая задача' }
const workspace = {
  ...structuredClone(baseResponses['api/v1/ui/workspace/view']),
  actor: USER_ID,
  company: COMPANY_ID,
  permissions: ['messenger.chats.read', 'tasks.task.accept', 'files.objects.read'],
  users: [{ id: USER_ID, name: 'Сотрудник' }],
  projects: [{ id: PROJECT_ID, title: 'Проект А', members: [USER_ID], drive_id: DRIVE_ID, owner_user_id: USER_ID }],
  tasks: [original],
}
const responses = {
  ...baseResponses,
  'api/v1/auth/me': {
    identity_id: USER_ID,
    account_id: ACCOUNT_ID,
    company_id: COMPANY_ID,
    active_role_id: ROLE_ID,
  },
  'api/v1/auth/accounts': { accounts: [account] },
  'api/v1/auth/switch-account': {
    account_id: ACCOUNT_ID,
    company_id: COMPANY_ID,
    expires_in: 300,
    assertion: 'fixture',
  },
  'api/v1/ui/bootstrap': {
    schema_version: '1',
    tenant: { ...account, subdomain_host: 'localhost' },
    context,
    navigation: { default_route: '/work/tasks', sidebar: [] },
    topbar_actions: {},
  },
  'api/v1/ui/workspace': workspace,
  'api/v1/ui/workspace/view': workspace,
  'api/v1/comms/discussions/resolve': {
    mode: 'write',
    channelId: CHANNEL_ID,
    space: 'entity_discussions',
    capabilities: ['read', 'send'],
    accessEpoch: 1,
  },
  [`api/v1/comms/discussions/task/${TASK_ID}/messages`]: { items: [], next_cursor: null },
  [`api/v1/comms/discussions/task/${OTHER_ID}/messages`]: { items: [], next_cursor: null },
  'api/v1/discussions/badges': { items: [] },
  [`api/v1/tasks/tasks/${TASK_ID}/source`]: { state: 'unavailable' },
  [`api/v1/tasks/tasks/${OTHER_ID}/source`]: { state: 'unavailable' },
  [`api/v1/tasks/tasks/${TASK_ID}`]: {
    data: { id: TASK_ID, version: 1, actions: ['accept', 'reject'], resultFormats: ['text'] },
  },
  [`api/v1/tasks/tasks/${OTHER_ID}`]: {
    data: { id: OTHER_ID, version: 1, actions: ['accept', 'reject'], resultFormats: ['text'] },
  },
  [`api/v1/tasks/${TASK_ID}/result-attempts`]: { items: [], nextCursor: null },
  [`api/v1/tasks/${OTHER_ID}/result-attempts`]: { items: [], nextCursor: null },
  [`api/v1/tasks/projects/${PROJECT_ID}`]: { data: projectDetail },
  'api/v1/tasks/projects': { data: [projectDetail] },
  'api/v1/org/departments': {
    data: [],
    permissions: [],
    meta: { next_cursor: null, prev_cursor: null, has_more: false, limit: 100 },
  },
  'api/v1/org/users': {
    data: [],
    meta: { next_cursor: null, prev_cursor: null, has_more: false, limit: 100 },
  },
  'api/v1/org/invitations': {
    data: [],
    meta: { next_cursor: null, prev_cursor: null, has_more: false, limit: 100 },
  },
  'api/v1/access/effective-permissions': {
    permissions: {},
    ui_capabilities_hash: '0'.repeat(64),
  },
  'api/v1/access/roles': { data: [] },
  'api/v1/access/assignments': { data: [], next_cursor: null },
  'api/v1/drives': { data: [], meta: { next_cursor: null } },
}

const browser = await chromium.launch()
try {
  const viewEndpoint = 'api/v1/ui/workspace/view'
  let list = [original]
  let documents = []
  let folderReads = 0
  const document = {
    id: DOC_ID,
    name: 'Документ проекта',
    kind: 'document',
    sequence: 1,
    at: '2026-01-01',
    size: 0,
    project: PROJECT_ID,
  }
  const { page, errors, scripts } = await openStaticSpa(browser, {
    ...responses,
    [viewEndpoint]: (request) => request.postDataJSON().view === 'tasks' ? { ...workspace, tasks: list } : workspace,
    'api/v1/ui/workspace/drive': () => {
      folderReads++
      return { id: DRIVE_ID, path: [], items: documents }
    },
  })

  const task = page.getByRole('dialog', { name: 'Задача' })
  const project = page.getByRole('dialog', { name: 'Проект А' })
  const search = page.getByLabel('Поиск по задачам')
  const projectTrigger = task.getByRole('button', { name: 'Проект А' })
  async function focused(locator) {
    await page.waitForFunction((node) => document.activeElement === node, await locator.elementHandle())
  }
  await page.goto(`/work/tasks?project=${PROJECT_ID}&status=all`)
  await search.fill('Отчёт')
  await page.waitForURL((url) => url.searchParams.get('q') === 'Отчёт')
  const row = page.getByRole('button', { name: /Отчёт за неделю/ })
  await row.waitFor()
  const taskFile = chunkOf('features/tasks/TaskPanel.vue')
  const projectFile = chunkOf('features/projects/ProjectPanel.vue')
  const conversationFile = chunkOf('features/messenger/Conversation.vue')
  const creationFile = chunkOf('features/tasks/TaskForm.vue')
  for (const file of [taskFile, projectFile, conversationFile, creationFile])
    assert.ok(!scripts.has(file), file)
  await row.click()
  await task.getByTestId('message-list').waitFor()
  assert.ok(scripts.has(taskFile) && scripts.has(conversationFile))
  assert.ok(!scripts.has(projectFile))
  await projectTrigger.click()
  await project.waitFor()
  assert.ok(scripts.has(projectFile))
  assert.equal(new URL(page.url()).searchParams.get('task'), TASK_ID)
  assert.equal(new URL(page.url()).searchParams.get('panels'), `project:${PROJECT_ID}`)
  await page.goBack()
  await project.waitFor({ state: 'hidden' })
  await task.waitFor()
  await page.goForward()
  await project.waitFor()
  await page.reload()
  await project.waitFor()
  await page.keyboard.press('Escape')
  await project.waitFor({ state: 'hidden' })
  await focused(projectTrigger)
  const reason = task.getByPlaceholder('Что доработать?')
  await reason.fill('Дополнить')
  let taskUnavailable = true
  await page.route(`**/${viewEndpoint}`, (route) => {
    if (!taskUnavailable || route.request().postDataJSON().view !== 'task') return route.fallback()
    taskUnavailable = false
    return route.fulfill({ status: 503, json: { status: 503 } })
  })
  const transient = page.waitForResponse((response) => response.url().endsWith(viewEndpoint) && response.status() === 503)
  const recovered = page.waitForResponse((response) => response.url().endsWith(viewEndpoint) &&
    response.request().postDataJSON().view === 'task' && response.status() === 200)
  await page.evaluate((company) => {
    const channel = new BroadcastChannel('flexcrm.workspace.v1')
    channel.postMessage({ company, change: 'task' })
    channel.close()
  }, COMPANY_ID)
  await transient
  await recovered
  await reason.waitFor()
  assert.equal(await reason.inputValue(), 'Дополнить')
  assert.equal(new URL(page.url()).searchParams.get('task'), TASK_ID)
  for (const decision of ['dismiss', 'accept']) {
    await Promise.all([
      page.waitForEvent('dialog').then((dialog) => dialog[decision]()),
      page.keyboard.press('Escape'),
    ])
    await task.waitFor({ state: decision === 'accept' ? 'hidden' : 'visible' })
  }
  await focused(row)
  assert.equal(await search.inputValue(), 'Отчёт')
  assert.equal(new URL(page.url()).searchParams.get('project'), PROJECT_ID)

  await row.click()
  await task.getByTestId('message-list').waitFor()
  list = [other, original]
  await page.reload()
  await task.getByTestId('message-list').waitFor()
  await page.keyboard.press('Escape')
  await task.waitFor({ state: 'hidden' })
  await focused(row)
  await row.click()
  await task.getByTestId('message-list').waitFor()
  list = [other]
  await page.reload()
  await task.getByTestId('message-list').waitFor()
  await page.keyboard.press('Escape')
  await task.waitFor({ state: 'hidden' })
  await focused(page.locator('[data-workspace-list]'))
  list = [original]

  documents = [document]
  await page.reload()
  const documentTrigger = task.getByRole('button', { name: document.name, exact: true })
  await row.click()
  await documentTrigger.waitFor()
  await page.keyboard.press('Escape')
  await task.waitFor({ state: 'hidden' })
  documents = []
  const folderHeld = Promise.withResolvers()
  const folderRelease = Promise.withResolvers()
  await page.route('**/api/v1/ui/workspace/drive', async (route) => {
    folderHeld.resolve()
    await folderRelease.promise
    await route.fallback()
  }, { times: 1 })
  try {
    await row.click()
    await folderHeld.promise
    assert.equal(await documentTrigger.count(), 0)
  } finally {
    folderRelease.resolve()
  }
  await page.keyboard.press('Escape')
  await task.waitFor({ state: 'hidden' })

  documents = [document]
  await row.click()
  await documentTrigger.waitFor()
  await page.route('**/api/v1/ui/workspace/document-info', (route) => route.fulfill({ status: 403, json: { status: 403 } }))
  const checkedFolder = folderReads
  const refetched = page.waitForResponse((response) => response.url().endsWith('/workspace/drive'))
  await documentTrigger.click()
  await refetched
  await documentTrigger.waitFor({ state: 'hidden' })
  assert.ok(folderReads > checkedFolder)
  await page.waitForURL((url) => !url.searchParams.has('panels'))
  await task.waitFor()

  await page.goto(`/messenger/tasks?chat=${TASK_ID}`)
  await page.getByRole('button', { name: 'Открыть', exact: true }).click()
  await task.waitFor()
  assert.equal(new URL(page.url()).searchParams.get('panels'), `task:${TASK_ID}`)
  assert.equal(new URL(page.url()).searchParams.get('chat'), TASK_ID)
  await page.goBack()
  await task.waitFor({ state: 'hidden' })
  await page.goto('/work/projects')
  const memberTrigger = page.getByRole('button', { name: /Участники ·/ })
  await memberTrigger.click()
  await project.waitFor()
  await page.reload()
  await project.waitFor()
  await page.keyboard.press('Escape')
  await project.waitFor({ state: 'hidden' })
  await focused(memberTrigger)
  for (const [url, name] of [
    [`/work/projects?project=${PROJECT_ID}`, 'Проекты'],
    ['/admin/organization', 'Структура компании'],
    ['/admin/access', 'Доступ и роли'],
    ['/drive/files', 'Диск'],
  ]) {
    await page.goto(url)
    await page.getByRole('heading', { name, exact: true }).waitFor()
    if (url.startsWith('/work/projects')) await project.waitFor()
  }
  assert.deepEqual(errors, [])
  console.log('Lazy panels, history, stable focus, temporary failure, revoked names and filters passed')
} finally {
  await browser.close()
}
