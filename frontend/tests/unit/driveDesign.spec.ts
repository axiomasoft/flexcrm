import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Node } from '@vaulter/vue'
import selectionBarSource from '~/components/ui/FxSelectionBar.vue?raw'
import companyDriveSource from '~/features/drive/CompanyDrive.vue?raw'
import driveItemsSource from '~/features/drive/DriveItems.vue?raw'
import driveAddMenuSource from '~/features/drive/DriveAddMenu.vue?raw'
import FxNamePopover from '~/components/ui/FxNamePopover.vue'
import FxSearchInput from '~/components/ui/FxSearchInput.vue'
import CompanyDrive from '~/features/drive/CompanyDrive.vue'
import DriveRootSelect from '~/features/drive/DriveRootSelect.vue'
import { useSessionStore } from '~/stores/session.store'

const mockDrives = vi.fn()
const mockProjects = vi.fn()
const mockPage = vi.fn()
const mockRecent = vi.fn()
const mockNodeGet = vi.fn()
const mockChangeStar = vi.fn()
const mockCreateDrive = vi.fn()
const mockCreateFolder = vi.fn()
const mockUpdateNode = vi.fn()

vi.mock('~/features/drive/driveAdapter', () => ({
  isDriveDenied: (error: unknown) =>
    typeof error === 'object' && error !== null && 'status' in error
    && typeof error.status === 'number' && [401, 403, 404, 410].includes(error.status),
  createDriveAdapter: () => ({
    client: {
      nodes: {
        get: mockNodeGet,
        update: mockUpdateNode,
      },
      folders: {
        create: mockCreateFolder,
      },
      files: {
        download: vi.fn(),
      },
    },
    signal: new AbortController().signal,
    assertCurrent: () => undefined,
    drives: mockDrives,
    projects: mockProjects,
    page: mockPage,
    recent: mockRecent,
    changeStar: mockChangeStar,
    createDrive: mockCreateDrive,
    recordView: vi.fn(),
    forMutation: () => ({ documents: { create: vi.fn() } }),
  }),
}))

function makeNode(index: number, overrides: Partial<Node> = {}): Node {
  return {
    id: `00000000-0000-4000-8000-${String(index).padStart(12, '0')}`,
    drive_id: 'drive-1',
    parent_id: 'root-1',
    kind: index % 3 === 0 ? 'folder' : 'file',
    name: `Элемент ${index}`,
    etag: `"v${index}"`,
    size_bytes: index % 3 === 0 ? null : 1024 * index,
    updated_at: '2026-12-22T10:00:00.000Z',
    viewer: { starred: false },
    abilities: { view: true, edit: true, download: true, create: index % 3 === 0 },
    ...overrides,
  } as Node
}

function makeDriveItems(count: number, driveId = 'drive-1') {
  return Array.from({ length: count }, (_, i) => makeNode(i + 1, { drive_id: driveId }))
}

const styleElements: HTMLStyleElement[] = []

function injectSelectionBarStyles() {
  const style = document.createElement('style')
  style.textContent = selectionBarSource.split('<style scoped>')[1]!.split('</style>')[0]!
  document.head.append(style)
  styleElements.push(style)
}

async function mountCompanyDrive(initialPath = '/drive/files?drive=drive-1') {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.$patch({
    activeAccountId: 'acc-1',
    activeCompanyId: 'comp-1',
    activeRoleId: 'role-admin',
  })

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/drive/files', component: CompanyDrive }],
  })
  await router.push(initialPath)
  await router.isReady()

  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false, gcTime: 0 } },
  })

  const Root = defineComponent({
    setup() {
      return () => h(NConfigProvider, null, {
        default: () => h(NMessageProvider, null, {
          default: () => h(CompanyDrive),
        }),
      })
    },
  })

  const wrapper = mount(Root, {
    attachTo: document.body,
    global: {
      plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
      components: { FxNamePopover, FxSearchInput },
    },
  })
  await flushPromises()
  await nextTick()
  return { wrapper, router, queryClient }
}

describe('UI-07 · Drive as working list reference', () => {
  beforeEach(() => {
    mockDrives.mockReset().mockResolvedValue([
      { id: 'drive-1', name: 'Общий диск', profile: 'company', status: 'active' },
      { id: 'drive-2', name: 'Личный', profile: 'personal', status: 'active' },
    ])
    mockProjects.mockReset().mockResolvedValue([])
    mockNodeGet.mockReset().mockResolvedValue(makeNode(999, { id: 'root-1', abilities: { view: true, create: true } }))
    mockRecent.mockReset().mockResolvedValue({ items: [], nextCursor: null })
    mockChangeStar.mockReset().mockImplementation(async (node: Node, starred: boolean) => ({
      ...node,
      viewer: { ...node.viewer, starred },
    }))
    mockPage.mockReset().mockImplementation(async ({ driveId, q, starred }) => {
      if (driveId === 'drive-2') {
        return { breadcrumbs: [{ id: 'root-2', name: 'Мой диск' }], items: [], total: 0, nextCursor: null }
      }
      let items = makeDriveItems(100, driveId)
      if (starred) items = items.filter((item) => item.id.endsWith('0001'))
      if (q) items = items.filter((item) => item.name.includes(q))
      return {
        breadcrumbs: [{ id: 'root-1', name: 'Общий диск' }],
        items,
        total: items.length,
        nextCursor: null,
      }
    })
  })

  afterEach(() => {
    while (styleElements.length) styleElements.pop()!.remove()
    document.body.innerHTML = ''
  })

  it('uses FxSelect filterable in DriveRootSelect and emits selected drive id', async () => {
    const onUpdate = vi.fn()
    const wrapper = mount(
      defineComponent({
        setup() {
          return () => h(NConfigProvider, null, {
            default: () => h(DriveRootSelect, {
              value: 'drive-1',
              label: 'Рабочая область',
              drives: [
                { id: 'drive-1', name: 'Общий диск' },
                { id: 'drive-2', name: 'Проектный архив' },
              ],
              'onUpdate:value': onUpdate,
            }),
          })
        },
      }),
      {
        attachTo: document.body,
        global: { plugins: [vaporInteropPlugin] },
      },
    )
    try {
      const select = wrapper.findComponent({ name: 'FxSelect' })
      expect(select.exists()).toBe(true)
      expect(select.props('filterable')).toBe(true)
      expect(select.props('inputProps')).toMatchObject({ 'aria-label': 'Рабочая область' })
      expect(wrapper.find('[data-drive-id="drive-1"]').text()).toBe('Общий диск')

      select.vm.$emit('update:value', 'drive-2')
      expect(onUpdate).toHaveBeenCalledWith('drive-2')
    } finally {
      wrapper.unmount()
    }
  })

  it('keeps FxSelectionBar height constant without row shift across 0 -> 1 -> 100 -> 0 selection', async () => {
    injectSelectionBarStyles()
    const { wrapper } = await mountCompanyDrive()
    try {
      const getBar = () => wrapper.get('.drive-selection-bar').element as HTMLElement
      const readBarStyle = () => {
        const bar = getBar()
        bar.style.setProperty('--layout-control-medium', '32px')
        bar.style.setProperty('--spacing-xs', '4px')
        return getComputedStyle(bar)
      }

      // 0 selected: #idle is rendered with count summary
      expect(wrapper.find('.fx-selection-bar__idle').exists()).toBe(true)
      expect(wrapper.find('.fx-selection-bar').exists()).toBe(false)
      expect(wrapper.find('.drive-idle-count').text()).toBe('Объектов · 100')
      const idleStyle = readBarStyle()
      const idleHeight = idleStyle.height
      expect(idleStyle.flexWrap).toBe('nowrap')
      expect(idleStyle.overflowX).toBe('auto')
      expect(idleHeight).toBe('calc(32px + 4px * 2 + 2px)')

      const driveItems = wrapper.findComponent({ name: 'DriveItems' })
      const allIds = makeDriveItems(100).map((item) => item.id)

      // 0 -> 1: replaces #idle with single-item actions (including Свойства)
      driveItems.vm.$emit('selectionChange', { ids: [allIds[0]] })
      await nextTick()
      expect(wrapper.find('.fx-selection-bar__idle').exists()).toBe(false)
      expect(wrapper.find('.fx-selection-bar').exists()).toBe(true)
      expect(wrapper.find('.fx-selection-bar__count').text()).toBe('Выбрано: 1')
      expect(wrapper.findAll('.fx-selection-bar button').map((b) => b.text()))
        .toEqual(['В избранное', 'Убрать из избранного', 'Свойства', 'Снять выделение'])
      const oneStyle = readBarStyle()
      expect(oneStyle.height).toBe(idleHeight)
      expect(oneStyle.flexWrap).toBe('nowrap')

      // 1 -> 100: hides single-item Свойства and stays on one fixed-height row
      driveItems.vm.$emit('selectionChange', { ids: allIds })
      await nextTick()
      expect(wrapper.find('.fx-selection-bar__count').text()).toBe('Выбрано: 100')
      expect(wrapper.findAll('.fx-selection-bar button').map((b) => b.text()))
        .toEqual(['В избранное', 'Убрать из избранного', 'Снять выделение'])
      const manyStyle = readBarStyle()
      expect(manyStyle.height).toBe(idleHeight)
      expect(manyStyle.flexWrap).toBe('nowrap')

      // 100 -> 0: clearing restores #idle with the same height
      await wrapper.get('.fx-selection-bar__clear').trigger('click')
      await nextTick()
      expect(wrapper.find('.fx-selection-bar__idle').exists()).toBe(true)
      expect(wrapper.find('.fx-selection-bar').exists()).toBe(false)
      expect(readBarStyle().height).toBe(idleHeight)
    } finally {
      wrapper.unmount()
    }
  })

  it('clears selection on folder, search, collection, sort and drive change while preserving it on mode change', { timeout: 15000 }, async () => {
    const { wrapper, router } = await mountCompanyDrive()
    try {
      const driveItems = () => wrapper.findComponent({ name: 'DriveItems' })
      const firstId = makeDriveItems(100)[0]!.id
      const selectFirst = async () => {
        driveItems().vm.$emit('selectionChange', { ids: [firstId] })
        await nextTick()
        expect(wrapper.find('.fx-selection-bar__count').text()).toBe('Выбрано: 1')
      }

      // View mode change (grid -> list) preserves selection by ID
      await selectFirst()
      await router.replace({ query: { ...router.currentRoute.value.query, mode: 'list' } })
      await flushPromises()
      expect(wrapper.find('.fx-selection-bar__count').text()).toBe('Выбрано: 1')

      // Collection filter change (folder -> starred) clears selection
      await router.replace({ query: { ...router.currentRoute.value.query, collection: 'starred' } })
      await flushPromises()
      expect(wrapper.find('.fx-selection-bar').exists()).toBe(false)
      expect(wrapper.find('.fx-selection-bar__idle').exists()).toBe(true)

      // Back to folder, select, then sort change clears selection
      await router.replace({ query: { drive: 'drive-1' } })
      await flushPromises()
      await selectFirst()
      await router.replace({ query: { drive: 'drive-1', sort: 'modified' } })
      await flushPromises()
      expect(wrapper.find('.fx-selection-bar').exists()).toBe(false)

      // Folder change clears selection
      await selectFirst()
      await router.replace({ query: { drive: 'drive-1', folder: 'folder-child' } })
      await flushPromises()
      expect(wrapper.find('.fx-selection-bar').exists()).toBe(false)

      // Search change clears selection
      await selectFirst()
      await router.replace({ query: { drive: 'drive-1', folder: 'folder-child', q: 'Элемент 1' } })
      await new Promise((resolve) => setTimeout(resolve, 320))
      await flushPromises()
      expect(wrapper.find('.fx-selection-bar').exists()).toBe(false)

      // Drive switch clears selection
      await selectFirst()
      await router.replace({ query: { drive: 'drive-2' } })
      await flushPromises()
      expect(wrapper.find('.fx-selection-bar').exists()).toBe(false)
    } finally {
      wrapper.unmount()
    }
  })

  it('handles empty search with reset, empty folder and error with local retry', async () => {
    const { wrapper, router } = await mountCompanyDrive('/drive/files?drive=drive-1&q=несуществующий')
    try {
      await new Promise((resolve) => setTimeout(resolve, 320))
      await flushPromises()
      expect(wrapper.text()).toContain('Ничего не найдено')
      const resetButton = wrapper.findAll('button').find((b) => b.text() === 'Сбросить поиск')
      expect(resetButton).toBeTruthy()
      await resetButton!.trigger('click')
      await new Promise((resolve) => setTimeout(resolve, 320))
      await flushPromises()
      expect(router.currentRoute.value.query.q).toBeUndefined()
      expect(wrapper.find('.drive-idle-count').text()).toBe('Объектов · 100')

      // Empty drive / folder
      await router.replace({ query: { drive: 'drive-2' } })
      await flushPromises()
      expect(wrapper.text()).toContain('На диске пока нет файлов')

      // Listing error offers local retry and recovers on click
      mockPage.mockRejectedValueOnce(new Error('Временный сбой сервера'))
      await router.replace({ query: { drive: 'drive-1' } })
      await flushPromises()
      const alert = wrapper.get('[role="alert"]')
      expect(alert.text()).toContain('Временный сбой сервера')
      const retryButton = alert.findAll('button').find((b) => b.text() === 'Повторить')
      expect(retryButton).toBeTruthy()
      const callsBeforeRetry = mockPage.mock.calls.length
      await retryButton!.trigger('click')
      await flushPromises()
      expect(mockPage.mock.calls.length - callsBeforeRetry).toBe(1)
      expect(wrapper.find('.drive-alert').exists()).toBe(false)
      expect(wrapper.find('.drive-idle-count').text()).toBe('Объектов · 100')
    } finally {
      wrapper.unmount()
    }
  })

  it('uses FxNamePopover instead of modal dialogs for short drive actions', () => {
    for (const source of [companyDriveSource, driveItemsSource, driveAddMenuSource]) {
      expect(source).toContain('FxNamePopover')
      expect(source).not.toMatch(/FxNameModal|NModal|FxModal|VaulterNameDialog|window\.prompt|window\.confirm/)
    }
  })
})
