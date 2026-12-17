import { openStaticSpa } from './staticSpa.mjs'
import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { chunkOf } from '../scripts/verify-login-bundle.mjs'

import { responses } from './workspaceFixture.mjs'

const browser = await chromium.launch()
try {
  const viewEndpoint = 'api/v1/ui/workspace/view'
  const workspace = structuredClone(responses[viewEndpoint])
  const original = workspace.tasks[0]
  const other = { ...original, id: 'other', title: 'Другая задача' }
  let list = [original]
  let documents = []
  let folderReads = 0
  workspace.permissions.push('files.objects.read')
  const document = { id: 'doc', name: 'Документ проекта', kind: 'document', sequence: 1, at: '2026-01-01', size: 0, project: 'p' }
  const { page, errors, scripts } = await openStaticSpa(browser, {
    ...responses,
    [viewEndpoint]: (request) => request.postDataJSON().view === 'tasks' ? { ...workspace, tasks: list } : workspace,
    'api/v1/ui/workspace/drive': () => {
      folderReads++
      return { id: 'd', path: [], items: documents }
    },
  })

  const task = page.getByRole('dialog', { name: 'Задача' })
  const project = page.getByRole('dialog', { name: 'Проект А' })
  const search = page.getByLabel('Поиск по задачам')
  const projectTrigger = task.getByRole('button', { name: 'Проект А' })
  async function focused(locator) {
    await page.waitForFunction((node) => document.activeElement === node, await locator.elementHandle())
  }
  await page.goto('/work/tasks?project=p&status=all')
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
  await task.getByRole('log').waitFor()
  assert.ok(scripts.has(taskFile) && scripts.has(conversationFile))
  assert.ok(!scripts.has(projectFile))
  await projectTrigger.click()
  await project.waitFor()
  assert.ok(scripts.has(projectFile))
  assert.equal(new URL(page.url()).searchParams.get('task'), 't')
  assert.equal(new URL(page.url()).searchParams.get('panels'), 'project:p')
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
  await task.getByRole('button', { name: 'На доработку' }).click()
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
  await page.evaluate(() => {
    const channel = new BroadcastChannel('flexcrm.workspace.v1')
    channel.postMessage({ company: 'c', change: 'task' })
    channel.close()
  })
  await transient
  await recovered
  await reason.waitFor()
  assert.equal(await reason.inputValue(), 'Дополнить')
  assert.equal(new URL(page.url()).searchParams.get('task'), 't')
  for (const decision of ['dismiss', 'accept']) {
    await Promise.all([
      page.waitForEvent('dialog').then((dialog) => dialog[decision]()),
      page.keyboard.press('Escape'),
    ])
    await task.waitFor({ state: decision === 'accept' ? 'hidden' : 'visible' })
  }
  await focused(row)
  assert.equal(await search.inputValue(), 'Отчёт')
  assert.equal(new URL(page.url()).searchParams.get('project'), 'p')

  await row.click()
  await task.getByRole('log').waitFor()
  list = [other, original]
  await page.reload()
  await task.getByRole('log').waitFor()
  await page.keyboard.press('Escape')
  await task.waitFor({ state: 'hidden' })
  await focused(row)
  await row.click()
  await task.getByRole('log').waitFor()
  list = [other]
  await page.reload()
  await task.getByRole('log').waitFor()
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

  await page.goto('/messenger/tasks?chat=t')
  await page.getByRole('button', { name: 'Открыть', exact: true }).click()
  await task.waitFor()
  assert.equal(new URL(page.url()).searchParams.get('panels'), 'task:t')
  assert.equal(new URL(page.url()).searchParams.get('chat'), 't')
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
    ['/work/projects?project=p', 'Проекты'],
    ['/admin/organization', 'Структура компании'],
    ['/admin/access', 'Доступ и роли'],
    ['/drive/files', 'Диск компании'],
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
