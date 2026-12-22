import { flushPromises, mount } from '@vue/test-utils'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  CANVAS_TEMPLATES,
  CanvasEditorScreen,
  buildBoardsRouteQuery,
  computeSceneViewBox,
  createBoardRecord,
  filterAndSortBoards,
  formatObjectCount,
  getBoardsScopeKey,
  loadBoardRecords,
  saveBoardRecords,
  type BoardRecord,
} from '~/features/canvas'
import { useSessionStore } from '~/stores/session.store'

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/drive/boards', name: 'drive-boards', component: CanvasEditorScreen },
    ],
  })
}

async function mountScreen(initialUrl = '/drive/boards?workspace=ws-1&company=co-1') {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.activeAccountId = 'ws-1'
  session.activeCompanyId = 'co-1'
  session.identity = {
    id: 'user-1',
    email: 'anna@example.com',
    fullName: 'Анна Соколова',
    avatarUrl: null,
    locale: 'ru-RU',
    timezone: 'Europe/Moscow',
  }

  const router = makeRouter()
  await router.push(initialUrl)
  await router.isReady()

  const Root = defineComponent({
    setup: () => () => h(NConfigProvider, null, {
      default: () => h(NMessageProvider, null, {
        default: () => h(CanvasEditorScreen),
      }),
    }),
  })

  const wrapper = mount(Root, {
    attachTo: document.body,
    global: {
      plugins: [vaporInteropPlugin, pinia, router],
    },
  })
  await flushPromises()
  return { wrapper, router, session }
}

function createMemoryStorage(): Storage {
  const data = new Map<string, string>()
  return {
    get length() { return data.size },
    clear: () => { data.clear() },
    getItem: (key: string) => data.get(key) ?? null,
    key: (index: number) => Array.from(data.keys())[index] ?? null,
    removeItem: (key: string) => { data.delete(key) },
    setItem: (key: string, value: string) => { data.set(key, String(value)) },
  }
}

let testStorage: Storage

beforeEach(() => {
  testStorage = createMemoryStorage()
  vi.stubGlobal('localStorage', testStorage)
  Object.defineProperty(window, 'localStorage', { value: testStorage, configurable: true })
  vi.restoreAllMocks()
})

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('boardGallery helpers', () => {
  it('preserves workspace and company params when opening and closing a board', () => {
    const opened = buildBoardsRouteQuery(
      { workspace: 'ws-a', company: 'co-b', extra: '1' },
      { node: 'node-123' },
    )
    expect(opened).toEqual({ workspace: 'ws-a', company: 'co-b', extra: '1', node: 'node-123' })

    const closed = buildBoardsRouteQuery(opened, { node: null })
    expect(closed).toEqual({ workspace: 'ws-a', company: 'co-b', extra: '1' })
    expect(closed.node).toBeUndefined()
  })

  it('normalizes scope keys, object counts and viewBox', () => {
    expect(getBoardsScopeKey('ws/1', 'co 2')).toBe('flexcrm:canvas-boards:ws%2F1:co%202')
    expect(getBoardsScopeKey(null, undefined)).toBe('flexcrm:canvas-boards:default:default')
    expect(formatObjectCount(0)).toBe('Пустая сцена')
    expect(formatObjectCount(1)).toBe('1 объект')
    expect(formatObjectCount(3)).toBe('3 объекта')
    expect(formatObjectCount(5)).toBe('5 объектов')
    expect(computeSceneViewBox({ schemaVersion: 1, objects: [] })).toEqual({
      x: 0, y: 0, width: 320, height: 180,
    })
  })

  it('creates independent board copies with fresh IDs and filters/sorts correctly', () => {
    let seq = 0
    const nextId = () => `id-${++seq}`
    const first = createBoardRecord({
      title: 'Бэта доска',
      templateId: 'kanban-sketch',
      folder: 'Проекты',
      owner: 'Анна',
      now: new Date('2026-12-20T10:00:00.000Z'),
    }, nextId)
    const second = createBoardRecord({
      title: 'Альфа доска',
      templateId: 'kanban-sketch',
      folder: 'Команда',
      owner: 'Игорь',
      now: new Date('2026-12-21T10:00:00.000Z'),
    }, nextId)

    expect(first.syncStatus).toBe('local-draft')
    expect(first.etag).toBe('')
    expect(first.scene.objects.map((o) => o.id)).not.toEqual(second.scene.objects.map((o) => o.id))

    const stickyInSecond = second.scene.objects.find((o) => o.kind === 'sticky')!
    stickyInSecond.text = 'Изменено'
    expect(first.scene.objects.find((o) => o.kind === 'sticky')!.text).toBe('Новая идея')

    expect(filterAndSortBoards([first, second], '', 'updated').map((b) => b.id)).toEqual([second.id, first.id])
    expect(filterAndSortBoards([first, second], '', 'name').map((b) => b.id)).toEqual([second.id, first.id])
    expect(filterAndSortBoards([first, second], 'проЕкт', 'updated').map((b) => b.id)).toEqual([first.id])
  })

  it('downgrades persisted records claiming saved status without an etag', () => {
    const scopeKey = getBoardsScopeKey('ws-check', 'co-check')
    const invalidSaved: BoardRecord = {
      ...createBoardRecord({ title: 'Тест', templateId: 'blank' }),
      syncStatus: 'saved',
      etag: '',
    }
    saveBoardRecords(scopeKey, [invalidSaved])
    const loaded = loadBoardRecords(scopeKey)
    expect(loaded).toHaveLength(1)
    expect(loaded[0]!.syncStatus).toBe('local-draft')
  })
})

describe('CanvasEditorScreen (UI-22)', () => {
  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('renders all 4 templates and empty recent boards state separately', async () => {
    const { wrapper } = await mountScreen()

    for (const tpl of CANVAS_TEMPLATES) {
      const card = wrapper.find(`[data-template-card="${tpl.id}"]`)
      expect(card.exists()).toBe(true)
      expect(card.text()).toContain(tpl.label)
      expect(card.text()).toContain(tpl.description)
      expect(card.find('.board-preview').exists()).toBe(true)
    }

    expect(wrapper.find('[data-testid="boards-empty-state"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Недавних досок пока нет')
    expect(wrapper.find('[data-testid="boards-new-btn"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('creates a board from a template, preserves workspace/company on open and close, and persists draft warning on reload', async () => {
    const { wrapper, router } = await mountScreen('/drive/boards?workspace=ws-1&company=co-1')

    await wrapper.find('[data-template-create="bpmn-flow"]').trigger('click')
    await nextTick()

    expect(wrapper.find('[data-testid="boards-create-modal"]').exists()).toBe(true)
    await wrapper.find('[data-testid="boards-create-title"]').setValue('Процесс согласования')
    await wrapper.find('[data-testid="boards-create-folder"]').setValue('Проекты')
    await wrapper.find('form.boards-modal').trigger('submit')
    await flushPromises()

    expect(router.currentRoute.value.query.workspace).toBe('ws-1')
    expect(router.currentRoute.value.query.company).toBe('co-1')
    const createdNodeId = router.currentRoute.value.query.node
    expect(typeof createdNodeId).toBe('string')
    expect(wrapper.find('[data-testid="boards-local-draft-alert"]').exists()).toBe(true)
    expect(wrapper.find('.canvas-editor').exists()).toBe(true)

    // Close via gallery back button
    await wrapper.find('[data-testid="boards-back-btn"]').trigger('click')
    await flushPromises()

    expect(router.currentRoute.value.query.workspace).toBe('ws-1')
    expect(router.currentRoute.value.query.company).toBe('co-1')
    expect(router.currentRoute.value.query.node).toBeUndefined()
    expect(wrapper.find('[data-testid="boards-empty-state"]').exists()).toBe(false)

    const card = wrapper.find(`[data-board-card="${String(createdNodeId)}"]`)
    expect(card.exists()).toBe(true)
    expect(card.text()).toContain('Процесс согласования')
    expect(card.text()).toContain('Проекты')
    expect(card.text()).toContain('Анна Соколова')
    expect(card.text()).toContain('Локальный черновик')

    // Reopen and close via Escape preserving query params
    await wrapper.find(`[data-board-open="${String(createdNodeId)}"]`).trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.node).toBe(createdNodeId)
    expect(router.currentRoute.value.query.workspace).toBe('ws-1')
    expect(router.currentRoute.value.query.company).toBe('co-1')

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    expect(router.currentRoute.value.query.node).toBeUndefined()
    expect(router.currentRoute.value.query.workspace).toBe('ws-1')
    expect(router.currentRoute.value.query.company).toBe('co-1')

    // Simulated reload: remount and verify local draft badge remains
    wrapper.unmount()
    const reloaded = await mountScreen('/drive/boards?workspace=ws-1&company=co-1')
    const reloadedCard = reloaded.wrapper.find(`[data-board-card="${String(createdNodeId)}"]`)
    expect(reloadedCard.exists()).toBe(true)
    expect(reloadedCard.text()).toContain('Локальный черновик')
    reloaded.wrapper.unmount()
  })

  it('keeps two copies of the same template completely independent when editing the second', async () => {
    const { wrapper, router } = await mountScreen('/drive/boards?workspace=ws-1&company=co-1')

    // Create copy 1
    await wrapper.find('[data-template-create="kanban-sketch"]').trigger('click')
    await wrapper.find('[data-testid="boards-create-title"]').setValue('Копия 1')
    await wrapper.find('form.boards-modal').trigger('submit')
    await flushPromises()
    const copy1Id = String(router.currentRoute.value.query.node)
    await wrapper.find('[data-testid="boards-back-btn"]').trigger('click')
    await flushPromises()

    // Create copy 2
    await wrapper.find('[data-template-create="kanban-sketch"]').trigger('click')
    await wrapper.find('[data-testid="boards-create-title"]').setValue('Копия 2')
    await wrapper.find('form.boards-modal').trigger('submit')
    await flushPromises()
    const copy2Id = String(router.currentRoute.value.query.node)

    expect(copy1Id).not.toBe(copy2Id)

    // Edit sticky note inside copy 2
    const nodesInCopy2 = wrapper.findAll('.canvas-node')
    const stickyBtn = nodesInCopy2.find((n) => n.text().includes('Новая идея'))!
    await stickyBtn.trigger('click')
    const textInput = wrapper.find('.canvas-inspector input[type="text"]')
    await textInput.setValue('Правка только второй копии')
    await flushPromises()

    // Return and open copy 1
    await wrapper.find('[data-testid="boards-back-btn"]').trigger('click')
    await flushPromises()
    await wrapper.find(`[data-board-open="${copy1Id}"]`).trigger('click')
    await flushPromises()

    expect(wrapper.find('.canvas-stage').text()).toContain('Новая идея')
    expect(wrapper.find('.canvas-stage').text()).not.toContain('Правка только второй копии')

    // Confirm copy 2 preserved its edit
    await wrapper.find('[data-testid="boards-back-btn"]').trigger('click')
    await flushPromises()
    await wrapper.find(`[data-board-open="${copy2Id}"]`).trigger('click')
    await flushPromises()

    expect(wrapper.find('.canvas-stage').text()).toContain('Правка только второй копии')
    wrapper.unmount()
  })

  it('transitions board to saved state only after confirmed server ETag', async () => {
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockResolvedValue(
      new Response(JSON.stringify({ ok: true }), {
        status: 200,
        headers: { ETag: '"v2"' },
      }),
    )

    const { wrapper, router } = await mountScreen('/drive/boards?workspace=ws-1&company=co-1')
    await wrapper.find('[data-template-create="retro-board"]').trigger('click')
    await wrapper.find('[data-testid="boards-create-title"]').setValue('Ретро Q4')
    await wrapper.find('form.boards-modal').trigger('submit')
    await flushPromises()
    const nodeId = String(router.currentRoute.value.query.node)

    expect(wrapper.find('[data-testid="boards-local-draft-alert"]').exists()).toBe(true)

    const saveBtn = wrapper.findAll('.canvas-actions button').find((b) => b.text().includes('Сохранить'))!
    await saveBtn.trigger('click')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledOnce()
    expect(wrapper.find('[data-testid="boards-local-draft-alert"]').exists()).toBe(false)
    expect(wrapper.find('.boards-status-pill').text()).toContain('Сохранено')
    expect(wrapper.find('.boards-status-pill').text()).toContain('"v2"')

    await wrapper.find('[data-testid="boards-back-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.find(`[data-board-card="${nodeId}"]`).text()).toContain('Сохранено')
    wrapper.unmount()
  })

  it('supports template preview modal (mobile-friendly fullscreen flow), view toggle, search reset, sort and delete', async () => {
    Object.defineProperty(window, 'innerWidth', { value: 390, configurable: true })
    const { wrapper, router } = await mountScreen('/drive/boards?workspace=ws-1&company=co-1')

    // Preview modal -> Escape closes modal only, not route
    await wrapper.find('[data-template-preview="kanban-sketch"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="boards-preview-modal"]').exists()).toBe(true)
    await wrapper.find('[data-testid="boards-preview-modal"]').trigger('keydown', { key: 'Escape' })
    await nextTick()
    expect(wrapper.find('[data-testid="boards-preview-modal"]').exists()).toBe(false)

    // Preview modal -> use template -> create dialog
    await wrapper.find('[data-template-preview="kanban-sketch"]').trigger('click')
    await wrapper.find('[data-testid="boards-preview-use"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="boards-create-modal"]').exists()).toBe(true)
    await wrapper.find('[data-testid="boards-create-title"]').setValue('Доска Б')
    await wrapper.find('form.boards-modal').trigger('submit')
    await flushPromises()
    await wrapper.find('[data-testid="boards-back-btn"]').trigger('click')
    await flushPromises()

    // Add second board
    await wrapper.find('[data-testid="boards-new-btn"]').trigger('click')
    await wrapper.find('[data-testid="boards-create-title"]').setValue('Доска А')
    await wrapper.find('form.boards-modal').trigger('submit')
    await flushPromises()
    const idA = String(router.currentRoute.value.query.node)
    await wrapper.find('[data-testid="boards-back-btn"]').trigger('click')
    await flushPromises()

    // Switch to list view preserving workspace/company
    await wrapper.find('[data-testid="boards-view-list"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.view).toBe('list')
    expect(router.currentRoute.value.query.workspace).toBe('ws-1')
    expect(router.currentRoute.value.query.company).toBe('co-1')
    expect(wrapper.find('[data-testid="boards-recent-list"]').exists()).toBe(true)

    // Sort by name
    await wrapper.find('[data-testid="boards-sort-select"]').setValue('name')
    await flushPromises()
    const titles = wrapper.findAll('.recent-card__title').map((n) => n.text())
    expect(titles).toEqual(['Доска А', 'Доска Б'])

    // Search with no matches -> empty search state -> reset
    await wrapper.find('.boards-search input').setValue('несуществующая')
    await nextTick()
    expect(wrapper.find('[data-testid="boards-search-empty"]').exists()).toBe(true)
    await wrapper.find('[data-testid="boards-search-empty"] button').trigger('click')
    await nextTick()
    expect(wrapper.findAll('.recent-card__title')).toHaveLength(2)

    // Delete board A
    await wrapper.find(`[data-board-delete="${idA}"]`).trigger('click')
    await nextTick()
    expect(wrapper.findAll('.recent-card__title')).toEqual([expect.anything()])
    expect(wrapper.find('.recent-card__title').text()).toBe('Доска Б')
    wrapper.unmount()
  })

  it('isolates recent boards between different workspace/company scopes', async () => {
    const first = await mountScreen('/drive/boards?workspace=ws-alpha&company=co-1')
    await first.wrapper.find('[data-testid="boards-new-btn"]').trigger('click')
    await first.wrapper.find('[data-testid="boards-create-title"]').setValue('Секретная доска Alpha')
    await first.wrapper.find('form.boards-modal').trigger('submit')
    await flushPromises()
    first.wrapper.unmount()

    const second = await mountScreen('/drive/boards?workspace=ws-beta&company=co-2')
    expect(second.wrapper.find('[data-testid="boards-empty-state"]').exists()).toBe(true)
    expect(second.wrapper.text()).not.toContain('Секретная доска Alpha')
    second.wrapper.unmount()
  })

  it('validates empty board name in creation modal', async () => {
    const { wrapper } = await mountScreen()
    await wrapper.find('[data-testid="boards-new-btn"]').trigger('click')
    await wrapper.find('[data-testid="boards-create-title"]').setValue('   ')
    await wrapper.find('form.boards-modal').trigger('submit')
    await nextTick()
    expect(wrapper.find('.boards-field-error').text()).toContain('Укажите название доски')
    expect(wrapper.find('[data-testid="boards-create-modal"]').exists()).toBe(true)
    wrapper.unmount()
  })
})
