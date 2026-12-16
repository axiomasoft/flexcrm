import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { openStaticSpa } from './staticSpa.mjs'
import { responses } from './workspaceFixture.mjs'

const browser = await chromium.launch()
const context = await browser.newContext({ baseURL: 'http://localhost', serviceWorkers: 'block' })
const view = 'api/v1/ui/workspace/view'
const workspace = structuredClone(responses[view])
workspace.permissions.push('tasks.task.create')
workspace.chat_write = true
const queries = []
const fixture = {
  ...responses,
  [view]: (request) => {
    const params = request.postDataJSON()
    queries.push(params)
    if (params.view !== 'tasks') return workspace
    const title = params.page === 2 ? 'Вторая страница' : 'Первая страница'
    return { ...workspace, size: 1, total: 2, tasks: [{ ...workspace.tasks[0], title }] }
  },
  'api/v1/ui/workspace/send': { before: null, messages: [] },
  'api/v1/ui/workspace/task': { id: 't' },
}
try {
  const { page, errors } = await openStaticSpa(context, fixture)
  const button = (name) => page.getByRole('button', { name, exact: true })
  const title = page.getByPlaceholder('Что нужно сделать?')
  const share = page.getByText(/Хранить черновик на устройстве/)
  await page.goto('/work/tasks?status=all&project=p&role=self')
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
    project: 'p',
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
  const second = await openStaticSpa(context, fixture)
  await second.page.goto('/work/tasks?project=p')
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
  await button('Создать задачу').click()
  await page.getByRole('dialog', { name: 'Задача', exact: true }).waitFor()
  assert.ok(
    await page.evaluate(
      () => !JSON.stringify([sessionStorage, localStorage]).includes('Во второй вкладке'),
    ),
  )
  await page.goto('/messenger/tasks?chat=t')
  const attempts = []
  page.on('request', (req) => {
    if (req.url().endsWith('/workspace/send')) attempts.push(req.postDataJSON().client_id)
  })
  await page.route('**/workspace/send', (route) => route.abort('internetdisconnected'), {
    times: 1,
  })
  const message = page.getByLabel('Сообщение', { exact: true })
  await message.fill('Незаконченное сообщение')
  await button('Отправить').click()
  await page.getByRole('alert').first().waitFor()
  await page.reload()
  assert.equal(await message.inputValue(), 'Незаконченное сообщение')
  await button('Отправить').click()
  await page.waitForFunction(
    () => document.querySelector('textarea[aria-label="Сообщение"]')?.value === '',
  )
  await page.reload()
  assert.equal(await message.inputValue(), '')
  assert.equal(attempts.length, 2)
  assert.ok(attempts[0] && attempts[0] === attempts[1])
  assert.deepEqual(errors, [])
  console.log('Paging, scoped drafts, conflict handling and retry after network loss passed')
} finally {
  await browser.close()
}
