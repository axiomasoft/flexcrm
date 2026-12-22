import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { openStaticSpa } from './staticSpa.mjs'
import { responses } from './workspaceFixture.mjs'

const fixture = structuredClone(responses)
const link = (id, title, icon, route) => ({ id, title, icon, route, type: 'item', pinned: true })
fixture['api/v1/ui/bootstrap'].navigation.sidebar = [
  link('day', 'Мой день', 'calendar', '/work/calendar'),
  { id: 'team', title: 'Совместная работа', icon: 'layers', type: 'group', default_expanded: true, children: [
    link('chat', 'Мессенджер', 'message-circle', '/messenger/chats'),
    link('feed', 'Лента', 'newspaper', '/work/feed'),
    link('drive', 'Диск', 'hard-drive', '/drive/files'),
    link('projects', 'Проекты', 'folder', '/work/projects'),
  ] },
  link('tasks', 'Задачи', 'check-square', '/work/tasks'),
  link('sales', 'Продажи', 'briefcase', '/sales'),
]
fixture['api/v1/ui/bootstrap'].tenant.display_name = 'Бюро Север'
fixture['api/v1/ui/workspace/view'].disk_write = true
fixture['api/v1/drives'] = {
  data: [{ id: 'team', name: 'Общий диск', profile: 'company' }, { id: 'own', name: 'Личные', profile: 'personal' }],
  meta: { next_cursor: null },
}
const files = [
  ['Проекты', 'folder'], ['Договоры', 'folder'], ['План на декабрь', 'document'],
  ['Бриф.pdf', 'file'], ['Бюджет.xlsx', 'file'], ['Эскиз.png', 'file'],
  ['Архив.zip', 'file'], ['Очень длинное название документа для проверки переноса', 'document'],
].map(([name, kind], index) => ({
  id: 'item-' + index, etag: '"v1"', name, kind, extension: name.split('.')[1], drive_id: 'team',
  viewer: { starred: index === 1 }, abilities: { view: true, edit: index !== 3 },
  updated_at: '2026-12-17T14:51:34.000000Z', size_bytes: kind === 'folder' ? null : 12356,
}))
fixture['api/v1/files/drive-page'] = (request) => {
  const params = new URL(request.url()).searchParams
  const items = params.get('driveId') === 'team'
    ? files.filter(item => (!params.has('starred') || item.viewer.starred) && item.name.includes(params.get('q') ?? ''))
    : []
  return { breadcrumbs: [{ id: 'root', name: 'Корень' }], items, nextCursor: null, total: items.length }
}
fixture['api/vaulter/v1/nodes/root'] = { data: { id: 'root', abilities: { create: true } } }
fixture['api/v1/files/recent'] = { items: [], nextCursor: null }

const writes = []
fixture['api/vaulter/v1/nodes/item-2'] = (request) => {
  writes.push([request.method(), request.postDataJSON().name])
  files[2].name = request.postDataJSON().name
  return { data: files[2] }
}
fixture['api/vaulter/v1/drives/team/folders'] = (request) => {
  const folder = { ...files[0], id: 'new-folder', name: request.postDataJSON().name }
  writes.push([request.method(), folder.name])
  return { data: folder }
}
const roots = fixture['api/v1/drives']
fixture['api/v1/drives'] = (request) => {
  if (request.method() === 'GET') return roots
  const created = { ...request.postDataJSON(), id: 'new-drive' }
  writes.push([request.method(), created.name])
  roots.data.push(created)
  return { data: created }
}

const browser = await chromium.launch({ executablePath: process.env.CHROME_BIN })
try {
  const { page, errors } = await openStaticSpa(browser, fixture)
  const button = name => page.getByRole('button', { name, exact: true })
  const shot = async (name) => {
    if (!process.env.DRIVE_SCREENSHOTS) return
    await page.waitForTimeout(700)
    await page.screenshot({ path: process.env.DRIVE_SCREENSHOTS + '/' + name + '.png' })
  }
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.goto('/drive/files')
  const rows = page.getByRole('listbox', { name: 'Файлы диска' }).getByRole('option')
  await rows.first().waitFor()
  await button('Добавить').waitFor()
  const palette = () => page.evaluate(() => {
    const css = getComputedStyle(document.documentElement)
    return ['--color-action-primary', '--color-bg-elevated'].map(key => css.getPropertyValue(key).trim().replace(/^#fff$/, '#ffffff'))
  })
  const checkWidth = async (width) => {
    await page.setViewportSize({ width, height: 844 })
    assert.equal(await page.locator('.fx-shell__workspace').evaluate(el => el.scrollWidth <= el.clientWidth), true, 'overflow at ' + width)
  }
  assert.deepEqual(await palette(), ['#0070e0', '#ffffff'])
  await shot('blue')
  await page.getByText('Избранное', { exact: true }).click()
  await rows.filter({ hasText: 'Договоры' }).waitFor()
  await shot('single')
  await page.getByText('Файлы', { exact: true }).click()
  await rows.nth(7).waitFor()
  await page.getByText('По имени', { exact: true }).click()
  await page.getByText('По изменению', { exact: true }).click()
  await page.waitForURL(/sort=modified/)
  const search = page.getByPlaceholder('Поиск на диске')
  await search.fill('Бюджет')
  await rows.nth(1).waitFor({ state: 'detached' })
  await rows.filter({ hasText: 'Бюджет.xlsx' }).waitFor()
  await search.fill('')
  await rows.nth(7).waitFor()
  await rows.nth(2).hover()
  const rename = button('Переименовать План на декабрь')
  const editor = page.locator('#rename-node')
  const checkPopover = async (label) => {
    const input = page.getByRole('textbox', { name: label, exact: true })
    await input.waitFor()
    await page.waitForFunction(() => document.activeElement?.closest('.n-popover'))
    assert.equal(await page.locator('.n-modal-mask, .n-modal').count(), 0)
    const panel = page.getByRole('dialog', { name: label, exact: true })
    const bounds = await panel.boundingBox()
    assert.ok(bounds && bounds.x >= 0 && bounds.x + bounds.width <= page.viewportSize().width, 'popover clipped')
    return input
  }
  await rename.click()
  await checkPopover('Переименовать')
  assert.equal(await editor.inputValue(), 'План на декабрь')
  assert.equal(await editor.evaluate(el => el.selectionEnd - el.selectionStart), 'План на декабрь'.length)
  assert.ok((await editor.boundingBox()).y > (await rename.boundingBox()).y)
  await shot('rename')
  await page.keyboard.press('Escape')
  await editor.waitFor({ state: 'hidden' })
  assert.ok(await rename.evaluate(el => el === document.activeElement))
  await rename.click()
  await editor.fill('   ')
  assert.ok(await button('Сохранить').isDisabled())
  await page.route('**/api/vaulter/v1/nodes/item-2', route => route.fulfill({
    status: 409, json: { error_code: 'files.node_name_conflict' },
  }), { times: 1 })
  await editor.fill('Договоры')
  await editor.press('Enter')
  await page.locator('.n-popover [role="alert"]').waitFor()
  assert.equal(await editor.inputValue(), 'Договоры')
  await editor.fill('План на январь')
  await editor.press('Enter')
  await button('Переименовать План на январь').waitFor({ state: 'attached' })
  assert.deepEqual(writes, [['PATCH', 'План на январь']])
  await button('Новый диск').click()
  const driveInput = await checkPopover('Название диска')
  await shot('new-drive')
  await driveInput.fill('Не сохранять')
  await page.getByRole('heading', { name: 'Диск', exact: true }).click()
  await driveInput.waitFor({ state: 'hidden' })
  await button('Добавить').click()
  await page.getByText('Папка', { exact: true }).click()
  const folderInput = await checkPopover('Название папки')
  await shot('new-folder')
  await folderInput.fill('Договоры 2027')
  await folderInput.press('Enter')
  await folderInput.waitFor({ state: 'hidden' })
  assert.deepEqual(writes.at(-1), ['POST', 'Договоры 2027'])
  await button('Добавить').click()
  await page.getByText('Папка', { exact: true }).waitFor()
  await shot('add')
  await page.keyboard.press('Escape')
  await button('Оформление').click()
  await page.getByText('Тёмный', { exact: true }).click()
  assert.deepEqual(await palette(), ['#389bff', '#1b263b'])
  await shot('blue-dark')
  await page.getByText('Светлый', { exact: true }).click()
  await button('Зелёная').click()
  assert.deepEqual(await palette(), ['#00765e', '#ffffff'])
  await shot('green-light')
  await page.getByText('Тёмный', { exact: true }).click()
  await shot('green')
  await page.reload()
  await rows.first().waitFor()
  assert.deepEqual(await palette(), ['#43d5ac', '#1b263b'])
  await shot('persist')
  await rows.first().click()
  await page.getByText('Список', { exact: true }).click()
  await page.locator('.fx-selection-bar__count').filter({ hasText: /^Выбрано: 1$/ }).waitFor()
  await shot('list')
  for (const width of [1280, 1024, 800, 390, 320]) await checkWidth(width)
  await rows.first().hover()
  await button('Переименовать Проекты').click()
  await checkPopover('Переименовать')
  await shot('rename-list-320')
  await page.keyboard.press('Escape')
  await page.getByText('Недавние', { exact: true }).click()
  await page.getByText('Вы ещё не открывали файлы').waitFor()
  await page.getByText('Избранное', { exact: true }).click()
  await rows.first().waitFor()
  assert.equal(await rows.count(), 1)
  await page.getByText('Файлы', { exact: true }).click()
  await page.getByText('Плитка', { exact: true }).click()
  await rows.nth(7).waitFor()
  for (const width of [2494, 1280, 1024, 800, 320, 390]) await checkWidth(width)
  await shot('mobile')
  await page.getByLabel('Рабочая область', { exact: true }).click()
  await shot('options')
  await page.locator('.n-base-select-menu [data-drive-id="own"]').click()
  await page.getByText('На диске пока нет файлов').waitFor()
  await button('Создать папку').click()
  await checkPopover('Название папки')
  await button('Отмена').click()
  await button('Новый диск').click()
  await checkPopover('Название диска')
  assert.equal(await driveInput.inputValue(), '')
  await shot('new-drive-mobile-dark')
  await driveInput.fill('Проектный диск')
  await driveInput.press('Enter')
  await page.waitForURL(/drive=new-drive/)
  assert.equal(writes.length, 3)
  assert.deepEqual(writes.at(-1), ['POST', 'Проектный диск'])
  assert.deepEqual(errors, [])
  console.log('Drive view, selection, search, rename, sorting, palettes and responsive layout passed')
} finally {
  await browser.close()
}
