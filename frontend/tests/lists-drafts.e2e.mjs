import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { openStaticSpa } from './staticSpa.mjs'
import { responses as baseResponses } from './workspaceFixture.mjs'

const ACCOUNT_ID = '01940000-0000-7000-8000-000000000001'
const COMPANY_ID = '01940000-0000-7000-8000-000000000002'
const ROLE_ID = '01940000-0000-7000-8000-000000000003'
const USER_ID = '01940000-0000-7000-8000-000000000004'
const PROJECT_ID = '01940000-0000-7000-8000-000000000005'
const DRIVE_ID = '01940000-0000-7000-8000-000000000006'
const TASK_ID = '01940000-0000-7000-8000-000000000007'
const CHANNEL_ID = '01940000-0000-7000-8000-000000000009'
const MSG_ID = '01940000-0000-7000-8000-000000000020'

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
const taskRow = {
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
const view = 'api/v1/ui/workspace/view'
const workspace = {
  ...structuredClone(baseResponses[view]),
  actor: USER_ID,
  company: COMPANY_ID,
  permissions: ['messenger.chats.read', 'tasks.task.accept', 'tasks.task.create'],
  chat_write: true,
  users: [{ id: USER_ID, name: 'Сотрудник' }],
  projects: [{ id: PROJECT_ID, title: 'Проект А', members: [USER_ID], drive_id: DRIVE_ID, owner_user_id: USER_ID }],
  tasks: [taskRow],
}
const queries = []
const fixture = {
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
  [view]: (request) => {
    const params = request.postDataJSON()
    queries.push(params)
    if (params.view !== 'tasks') return workspace
    const title = params.page === 2 ? 'Вторая страница' : 'Первая страница'
    return { ...workspace, size: 1, total: 2, tasks: [{ ...taskRow, title }] }
  },
  'api/v1/ui/workspace/task': { id: TASK_ID },
  'api/v1/comms/discussions/resolve': {
    mode: 'write',
    channelId: CHANNEL_ID,
    space: 'entity_discussions',
    capabilities: ['read', 'send'],
    accessEpoch: 1,
  },
  'api/v1/discussions/badges': { items: [] },
  [`api/v1/tasks/tasks/${TASK_ID}`]: {
    data: { id: TASK_ID, version: 1, actions: ['accept', 'reject'], resultFormats: ['text'] },
  },
  [`api/v1/tasks/tasks/${TASK_ID}/source`]: { state: 'unavailable' },
  [`api/v1/tasks/${TASK_ID}/result-attempts`]: { items: [], nextCursor: null },
}

async function mountDiscussionRoutes(page, state) {
  await page.route(`**/api/v1/comms/discussions/task/${TASK_ID}/messages`, async (route) => {
    if (route.request().method() === 'POST') {
      const body = route.request().postDataJSON()
      state.attempts.push(body.client_message_id)
      if (state.dropNext) {
        state.dropNext = false
        return route.abort('internetdisconnected')
      }
      const message = {
        id: MSG_ID,
        channel_id: CHANNEL_ID,
        sender_id: USER_ID,
        sender_type: 'user',
        client_message_id: body.client_message_id,
        body: body.body,
        created_at: '2026-01-01T00:00:00Z',
        position: 1,
        revision: 1,
        deleted: false,
      }
      state.messages = [message]
      return route.fulfill({ status: 201, json: message })
    }
    return route.fulfill({ json: { items: state.messages, next_cursor: null } })
  })
  await page.route(`**/api/v1/comms/discussions/task/${TASK_ID}/messages/by-client-id*`, async (route) => {
    const clientId = new URL(route.request().url()).searchParams.get('client_message_id')
    const found = state.messages.find((m) => m.client_message_id === clientId)
    return found
      ? route.fulfill({ json: { data: found } })
      : route.fulfill({ status: 404, json: { detail: 'Not found' } })
  })
}

const browser = await chromium.launch()
const browserContext = await browser.newContext({ baseURL: 'http://localhost', serviceWorkers: 'block' })
try {
  const discussionState = { attempts: [], messages: [], dropNext: true }
  const { page, errors } = await openStaticSpa(browserContext, fixture)
  await mountDiscussionRoutes(page, discussionState)
  const button = (name) => page.getByRole('button', { name, exact: true })
  const title = page.getByPlaceholder('Что нужно сделать?')
  const share = page.getByText(/Хранить черновик на устройстве/)
  await page.goto(`/work/tasks?status=all&project=${PROJECT_ID}&role=self`)
  await button('Далее').click()
  await page.getByText('Вторая страница').waitFor()
  assert.equal(new URL(page.url()).searchParams.get('page'), '2')
  await page.goBack()
  await page.getByText('Первая страница').waitFor()
  await button('Далее').click()
  const posted = page.waitForRequest(
    (req) => req.url().endsWith(view) && req.postDataJSON().q === 'Текст',
  )
  await page.getByLabel('Поиск по задачам').fill('Текст')
  assert.deepEqual((await posted).postDataJSON(), {
    view: 'tasks',
    status: 'all',
    role: 'self',
    q: 'Текст',
    project: PROJECT_ID,
    page: 1,
  })
  assert.ok(queries.every((query) => query.view === 'tasks'))
  await button('Создать').click()
  await title.fill('Описание на потом')
  assert.equal(
    await page.evaluate(() => JSON.stringify(localStorage).includes('Описание на потом')),
    false,
  )
  await page.reload()
  await button('Создать').click()
  assert.equal(await title.inputValue(), 'Описание на потом')
  await share.click()
  const second = await openStaticSpa(browserContext, fixture)
  await second.page.goto(`/work/tasks?project=${PROJECT_ID}`)
  await second.page.getByRole('button', { name: 'Создать', exact: true }).click()
  const other = second.page.getByPlaceholder('Что нужно сделать?')
  assert.equal(await other.inputValue(), 'Описание на потом')
  await title.fill('В первой вкладке')
  await second.page.waitForFunction(
    () => document.querySelector('input[aria-label="Название"]')?.value === 'В первой вкладке',
  )
  await other.fill('Во второй вкладке')
  await button('Оставить мой').waitFor()
  assert.equal(await title.inputValue(), 'В первой вкладке')
  await button('Загрузить другой').click()
  assert.equal(await title.inputValue(), 'Во второй вкладке')
  await second.page.close()
  assert.deepEqual(second.errors, [])
  await page.route('**/workspace/task', (route) => route.abort('internetdisconnected'), {
    times: 1,
  })
  await button('Создать задачу').click()
  await page.getByRole('alert').first().waitFor()
  assert.equal(await title.inputValue(), 'Во второй вкладке')
  await button('Список проверен, задачи нет').click()
  await button('Создать задачу').click()
  await page.getByRole('dialog', { name: 'Задача', exact: true }).waitFor()
  assert.ok(
    await page.evaluate(
      () => !JSON.stringify([sessionStorage, localStorage]).includes('Во второй вкладке'),
    ),
  )
  await page.goto(`/messenger/tasks?chat=${TASK_ID}`)
  const composer = page.getByTestId('composer-input')
  await composer.waitFor()
  await composer.fill('Незаконченное сообщение')
  await page.getByTestId('composer-send').click()
  await page.getByText('Failed to send.', { exact: true }).waitFor()
  await page.reload()
  await page.locator('[data-unconfirmed-queue]').getByText('Незаконченное сообщение').waitFor()
  await button('Повторить отправку').click()
  await page.locator('[data-unconfirmed-queue]').waitFor({ state: 'hidden' })
  await page.getByTestId('message-list').getByText('Незаконченное сообщение').waitFor()
  await page.reload()
  await page.getByTestId('message-list').getByText('Незаконченное сообщение').waitFor()
  assert.equal(await page.locator('[data-unconfirmed-queue]').count(), 0)
  assert.equal(discussionState.attempts.length, 2)
  assert.ok(discussionState.attempts[0] && discussionState.attempts[0] === discussionState.attempts[1])
  assert.deepEqual(errors, [])
  console.log('Paging, scoped drafts, conflict handling and retry after network loss passed')
} finally {
  await browser.close()
}
