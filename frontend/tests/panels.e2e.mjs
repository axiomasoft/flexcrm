import { openStaticSpa } from './staticSpa.mjs'
import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { chunkOf } from '../scripts/verify-login-bundle.mjs'

import { responses } from './workspaceFixture.mjs'

const browser = await chromium.launch()
try {
  const { page, errors, scripts } = await openStaticSpa(browser, responses)

  const task = page.getByRole('dialog', { name: 'Задача' })
  const project = page.getByRole('dialog', { name: 'Проект А' })
  const search = page.getByLabel('Поиск по задачам')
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
  await task.getByRole('button', { name: 'Проект А' }).click()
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
  await task.getByRole('button', { name: 'На доработку' }).click()
  await task.getByPlaceholder('Что доработать?').fill('Дополнить')
  for (const decision of ['dismiss', 'accept']) {
    await Promise.all([
      page.waitForEvent('dialog').then((dialog) => dialog[decision]()),
      page.keyboard.press('Escape'),
    ])
    await task.waitFor({ state: decision === 'accept' ? 'hidden' : 'visible' })
  }
  assert.equal(await search.inputValue(), 'Отчёт')
  assert.equal(new URL(page.url()).searchParams.get('project'), 'p')
  await page.goto('/messenger/tasks?chat=t')
  await page.getByRole('button', { name: 'Открыть', exact: true }).click()
  await task.waitFor()
  assert.equal(new URL(page.url()).searchParams.get('panels'), 'task:t')
  assert.equal(new URL(page.url()).searchParams.get('chat'), 't')
  await page.goBack()
  await task.waitFor({ state: 'hidden' })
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
  console.log('Lazy panels, conversation, history, reload, dirty guard and filters passed')
} finally {
  await browser.close()
}
