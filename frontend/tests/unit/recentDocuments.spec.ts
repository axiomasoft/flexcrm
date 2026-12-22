import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Node } from '@vaulter/vue'
import RecentDocuments from '~/features/drive/RecentDocuments.vue'
import { useSessionStore } from '~/stores/session.store'

const mockDrives = vi.fn()
const mockPage = vi.fn()
const mockRecent = vi.fn()
const mockNodeGet = vi.fn()
const mockRecordView = vi.fn()
const mockCreateDocument = vi.fn()
const mockAssertCurrent = vi.fn()

vi.mock('~/features/drive/DocumentWorkspace.vue', () => {
  const DocumentWorkspaceStub = defineComponent({
    name: 'DocumentWorkspaceStub',
    props: { id: { type: String, required: true } },
    setup: (props) => () => h('div', { 'data-testid': 'doc-workspace', 'data-id': props.id }, [
      h('textarea', { 'aria-label': 'Текст документа' }),
      h('textarea', { 'aria-label': 'Комментарий' }),
      `Workspace ${props.id}`,
    ]),
  })
  return {
    __esModule: true,
    default: DocumentWorkspaceStub,
  }
})

vi.mock('~/features/drive/driveAdapter', () => ({
  isDriveDenied: (error: unknown) =>
    typeof error === 'object' && error !== null && 'status' in error
    && typeof error.status === 'number' && [401, 403, 404, 410].includes(error.status),
  createDriveAdapter: (options?: { signal?: AbortSignal }) => ({
    client: {
      nodes: { get: mockNodeGet },
    },
    signal: options?.signal ?? new AbortController().signal,
    assertCurrent: mockAssertCurrent,
    drives: mockDrives,
    page: mockPage,
    recent: mockRecent,
    recordView: mockRecordView,
    forMutation: () => ({
      documents: { create: mockCreateDocument },
    }),
  }),
}))

const DRIVE_ID = '00000000-0000-4000-8000-000000000010'
const ROOT_ID = '00000000-0000-4000-8000-000000000099'
const FOLDER_ID = '00000000-0000-4000-8000-000000000050'
const DOC_A = '00000000-0000-4000-8000-000000000001'
const DOC_B = '00000000-0000-4000-8000-000000000002'
const DOC_C = '00000000-0000-4000-8000-000000000003'
const DOC_TPL = '00000000-0000-4000-8000-000000000004'

type RecentNode = Node & { openedAt: string }

function makeDoc(overrides: Partial<RecentNode> = {}): RecentNode {
  return {
    id: DOC_A,
    drive_id: DRIVE_ID,
    parent_id: FOLDER_ID,
    kind: 'document',
    name: 'Договор поставки',
    etag: '"v1"',
    updated_at: '2026-12-20T10:00:00.000Z',
    content_modified_at: '2026-12-20T10:00:00.000Z',
    openedAt: '2026-12-22T10:00:00.000Z',
    viewer: { starred: false },
    abilities: {
      view: true,
      edit: true,
      download: true,
      create: false,
      move: false,
      copy: false,
      trash: false,
      manage: false,
      share: false,
      restore: false,
    },
    document: { type: 'vaulter/rich-text' },
    presentation: { document_type: 'vaulter/rich-text', type_available: true },
    ...overrides,
  } as RecentNode
}

function makeRoot(canCreate = true): Node {
  return {
    id: ROOT_ID,
    drive_id: DRIVE_ID,
    parent_id: null,
    kind: 'folder',
    name: 'Общий диск',
    etag: '"r1"',
    updated_at: '2026-12-20T09:00:00.000Z',
    viewer: { starred: false },
    abilities: {
      view: true,
      edit: canCreate,
      download: false,
      create: canCreate,
      move: false,
      copy: false,
      trash: false,
      manage: false,
      share: false,
      restore: false,
    },
  } as Node
}

function deferred<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason?: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

async function mountRecent(options: {
  initialPath?: string
  companyId?: string | null
  roleId?: string | null
  accountId?: string | null
} = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.$patch({
    activeAccountId: options.accountId === undefined ? 'acc-1' : options.accountId,
    activeCompanyId: options.companyId === undefined ? 'comp-1' : options.companyId,
    activeRoleId: options.roleId === undefined ? 'role-1' : options.roleId,
  })
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/drive/documents', component: RecentDocuments },
      { path: '/drive/files', component: { template: '<div data-testid="drive-files" />' } },
      { path: '/doc/:id', component: { template: '<div data-testid="standalone-doc" />' } },
    ],
  })
  await router.push(options.initialPath ?? '/drive/documents')
  await router.isReady()
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } })
  const wrapper = mount(
    defineComponent({
      setup: () => () => h(NConfigProvider, null, {
        default: () => h(NMessageProvider, null, {
          default: () => h(RecentDocuments),
        }),
      }),
    }),
    {
      attachTo: document.body,
      global: {
        plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
      },
    },
  )
  await flushPromises()
  await nextTick()
  return { wrapper, router, session, queryClient }
}

function docIds(wrapper: ReturnType<typeof mount>) {
  return wrapper.findAll('button[data-document]').map((button) => button.attributes('data-document'))
}

describe('UI-19 · RecentDocuments', () => {
  const docs = [
    makeDoc({
      id: DOC_A,
      name: 'Бюджет 2027',
      document: { type: 'vaulter/spreadsheet' } as Node['document'],
      presentation: { document_type: 'vaulter/spreadsheet', type_available: true } as Node['presentation'],
      openedAt: '2026-12-22T09:00:00.000Z',
      content_modified_at: '2026-12-22T12:00:00.000Z',
    }),
    makeDoc({
      id: DOC_B,
      name: 'Акт сверки',
      openedAt: '2026-12-22T11:00:00.000Z',
      content_modified_at: '2026-12-21T08:00:00.000Z',
    }),
    makeDoc({
      id: DOC_C,
      name: 'Регламент команды',
      openedAt: '2026-12-22T10:00:00.000Z',
      content_modified_at: '2026-12-20T08:00:00.000Z',
      abilities: {
        view: true,
        edit: false,
        download: false,
        create: false,
        move: false,
        copy: false,
        trash: false,
        manage: false,
        share: false,
        restore: false,
      },
    }),
    makeDoc({
      id: DOC_TPL,
      name: 'Шаблон приказа',
      document: { type: 'vaulter/template' } as Node['document'],
      presentation: { document_type: 'vaulter/template', type_available: true } as Node['presentation'],
      openedAt: '2026-12-22T08:00:00.000Z',
      content_modified_at: '2026-12-19T08:00:00.000Z',
    }),
  ]

  beforeEach(() => {
    mockDrives.mockReset().mockResolvedValue([
      { id: DRIVE_ID, name: 'Общий диск', profile: 'company', status: 'active' },
    ])
    mockPage.mockReset().mockResolvedValue({
      breadcrumbs: [{ id: ROOT_ID, name: 'Общий диск' }],
      items: [],
      total: 0,
      nextCursor: null,
    })
    mockRecent.mockReset().mockResolvedValue({ items: docs, nextCursor: null })
    mockNodeGet.mockReset().mockImplementation(async (id: string) => {
      if (id === ROOT_ID) return makeRoot(true)
      const match = docs.find((item) => item.id === id)
      if (!match) throw Object.assign(new Error('Not found'), { status: 404 })
      return match
    })
    mockRecordView.mockReset().mockResolvedValue(undefined)
    mockCreateDocument.mockReset()
    mockAssertCurrent.mockReset()
  })

  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('renders only viewable documents, marks read-only and disables unsupported templates', async () => {
    mockRecent.mockResolvedValueOnce({
      items: [
        ...docs,
        makeDoc({ id: 'hidden-folder', kind: 'folder', name: 'Скрытая папка' }),
        makeDoc({
          id: 'no-view',
          name: 'Закрытый файл',
          abilities: { ...docs[0]!.abilities, view: false },
        }),
      ],
      nextCursor: null,
    })
    const { wrapper } = await mountRecent()
    try {
      expect(docIds(wrapper)).toEqual([DOC_B, DOC_C, DOC_A, DOC_TPL])
      expect(wrapper.text()).toContain('Таблица')
      expect(wrapper.text()).toContain('Только просмотр')
      expect(wrapper.text()).toContain('Редактирование шаблонов недоступно')
      expect(wrapper.get(`button[data-document="${DOC_TPL}"]`).attributes('disabled')).toBeDefined()
      // Unsupported template should not expose standalone open link
      expect(wrapper.find(`a[href*="${DOC_TPL}"]`).exists()).toBe(false)
      // Supported document exposes standalone open link
      const standalone = wrapper.get(`a[href*="/doc/${DOC_B}"]`)
      expect(standalone.attributes('target')).toBe('_blank')
      expect(standalone.attributes('rel')).toContain('noopener')
    } finally {
      wrapper.unmount()
    }
  })

  it('filters by search query and document type and resets filters from empty state', async () => {
    const { wrapper } = await mountRecent()
    try {
      const searchInput = wrapper.get('input[aria-label="Поиск по названию"]')
      await searchInput.setValue('акт')
      await flushPromises()
      expect(docIds(wrapper)).toEqual([DOC_B])

      await searchInput.setValue('несуществующий')
      await flushPromises()
      expect(wrapper.text()).toContain('Ничего не найдено')

      const resetButton = wrapper.findAll('button').find((b) => b.text().trim() === 'Сбросить фильтры')
      expect(resetButton).toBeTruthy()
      await resetButton!.trigger('click')
      await flushPromises()
      expect(docIds(wrapper)).toEqual([DOC_B, DOC_C, DOC_A, DOC_TPL])

      // Filter by spreadsheet via query
      const { wrapper: sheetWrapper } = await mountRecent({ initialPath: '/drive/documents?type=vaulter%2Fspreadsheet' })
      try {
        expect(docIds(sheetWrapper)).toEqual([DOC_A])
      } finally {
        sheetWrapper.unmount()
      }
    } finally {
      wrapper.unmount()
    }
  })

  it('synchronizes sort order across list and grid views and restores it after opening and closing', async () => {
    const { wrapper, router } = await mountRecent({ initialPath: '/drive/documents?view=grid&sort=name' })
    try {
      expect(wrapper.get('ul.documents').classes()).toContain('tiles')
      expect(docIds(wrapper)).toEqual([DOC_B, DOC_A, DOC_C, DOC_TPL])

      // Switch to list and confirm identical order
      await router.replace({ query: { view: 'list', sort: 'name' } })
      await flushPromises()
      expect(wrapper.get('ul.documents').classes()).not.toContain('tiles')
      expect(docIds(wrapper)).toEqual([DOC_B, DOC_A, DOC_C, DOC_TPL])

      // Switch to modified sort
      await router.replace({ query: { view: 'grid', sort: 'modified' } })
      await flushPromises()
      expect(docIds(wrapper)).toEqual([DOC_A, DOC_B, DOC_C, DOC_TPL])

      // Open document and verify sort & view remain in query
      const trigger = wrapper.get(`button[data-document="${DOC_A}"]`)
      await trigger.trigger('click')
      await flushPromises()
      expect(mockRecordView).toHaveBeenCalledTimes(1)
      expect(router.currentRoute.value.query.document).toBe(DOC_A)
      expect(router.currentRoute.value.query.sort).toBe('modified')
      expect(router.currentRoute.value.query.view).toBe('grid')
      expect(wrapper.find('[data-testid="doc-workspace"]').exists()).toBe(true)

      // Close via Escape and verify sort, view and focus are restored
      window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
      await flushPromises()
      await nextTick()
      await flushPromises()
      expect(router.currentRoute.value.query.document).toBeUndefined()
      expect(router.currentRoute.value.query.sort).toBe('modified')
      expect(router.currentRoute.value.query.view).toBe('grid')
      expect(wrapper.get('ul.documents').classes()).toContain('tiles')
      expect(docIds(wrapper)).toEqual([DOC_A, DOC_B, DOC_C, DOC_TPL])
      expect(document.activeElement).toBe(wrapper.get(`button[data-document="${DOC_A}"]`).element)
    } finally {
      wrapper.unmount()
    }
  })

  it('navigates to the document folder with node selection query parameter', async () => {
    const { wrapper, router } = await mountRecent()
    try {
      const folderButton = wrapper.findAll('button').find((b) => b.attributes('aria-label') === 'Показать «Акт сверки» в папке')
      expect(folderButton).toBeTruthy()
      await folderButton!.trigger('click')
      await flushPromises()
      expect(router.currentRoute.value.path).toBe('/drive/files')
      expect(router.currentRoute.value.query).toMatchObject({
        workspace: 'acc-1',
        company: 'comp-1',
        drive: DRIVE_ID,
        folder: FOLDER_ID,
        node: DOC_B,
      })
    } finally {
      wrapper.unmount()
    }
  })

  it('creates a document only when company drive root allows creation and handles 403 error', async () => {
    // Hidden without create ability
    mockNodeGet.mockResolvedValueOnce(makeRoot(false))
    const readOnly = await mountRecent()
    try {
      expect(readOnly.wrapper.find('form').exists()).toBe(false)
    } finally {
      readOnly.wrapper.unmount()
    }

    // Shown with create ability
    const { wrapper, router } = await mountRecent()
    try {
      expect(wrapper.find('form').exists()).toBe(true)
      const created = makeDoc({ id: '00000000-0000-4000-8000-000000000090', name: 'Новый документ' })
      mockCreateDocument.mockRejectedValueOnce(Object.assign(new Error('Forbidden'), { status: 403 }))

      await wrapper.get('input[aria-label="Название"]').setValue('Новый документ')
      await wrapper.get('form').trigger('submit')
      await flushPromises()
      expect(wrapper.get('[role="alert"]').text()).toContain('Нет прав на создание документа')

      mockCreateDocument.mockResolvedValueOnce(created)
      mockNodeGet.mockResolvedValueOnce(created)
      await wrapper.get('form').trigger('submit')
      await flushPromises()
      expect(mockCreateDocument).toHaveBeenLastCalledWith(DRIVE_ID, {
        name: 'Новый документ',
        type: 'vaulter/rich-text',
        parentId: ROOT_ID,
      })
      expect(router.currentRoute.value.query.document).toBe(created.id)
    } finally {
      wrapper.unmount()
    }
  })

  it('shows empty states when context is missing or list has no documents', async () => {
    const noContext = await mountRecent({ companyId: null })
    try {
      expect(noContext.wrapper.text()).toContain('Выберите компанию и роль')
      expect(mockRecent).not.toHaveBeenCalled()
    } finally {
      noContext.wrapper.unmount()
    }

    mockRecent.mockResolvedValueOnce({ items: [], nextCursor: null })
    const empty = await mountRecent()
    try {
      expect(empty.wrapper.text()).toContain('Нет недавно открытых документов')
    } finally {
      empty.wrapper.unmount()
    }
  })

  it('retries transient list and entry errors locally without stale items', async () => {
    mockRecent
      .mockRejectedValueOnce(new Error('Сбой сети'))
      .mockResolvedValueOnce({ items: [docs[1]!], nextCursor: null })
    const { wrapper } = await mountRecent()
    try {
      const alert = wrapper.get('[role="alert"]')
      expect(alert.text()).toContain('Не удалось обновить список документов.')
      expect(docIds(wrapper)).toEqual([])
      const retry = alert.findAll('button').find((b) => b.text().trim() === 'Повторить')
      expect(retry).toBeTruthy()
      await retry!.trigger('click')
      await flushPromises()
      expect(docIds(wrapper)).toEqual([DOC_B])
    } finally {
      wrapper.unmount()
    }

    mockNodeGet
      .mockRejectedValueOnce(new Error('Timeout'))
      .mockResolvedValueOnce(docs[1]!)
    const opened = await mountRecent({ initialPath: `/drive/documents?document=${DOC_B}` })
    try {
      const alert = opened.wrapper.get('[role="alert"]')
      expect(alert.text()).toContain('Не удалось загрузить документ.')
      const retry = alert.findAll('button').find((b) => b.text().trim() === 'Повторить')
      expect(retry).toBeTruthy()
      await retry!.trigger('click')
      await flushPromises()
      expect(opened.wrapper.find('[data-testid="doc-workspace"]').exists()).toBe(true)
    } finally {
      opened.wrapper.unmount()
    }
  })

  it.each([403, 404])('keeps the editor on reconnect 503 and retry, then tears it down on %i', async status => {
    const { wrapper, router } = await mountRecent({ initialPath: `/drive/documents?document=${DOC_B}` })
    try {
      const editor = wrapper.get('[data-testid="doc-workspace"]').element
      const text = () => wrapper.get<HTMLTextAreaElement>('textarea[aria-label="Текст документа"]')
      const draft = () => wrapper.get<HTMLTextAreaElement>('textarea[aria-label="Комментарий"]')
      await text().setValue('Правка')
      await draft().setValue('Черновик')
      const reconnect = async (code: number) => {
        window.dispatchEvent(new Event('offline'))
        mockNodeGet.mockRejectedValueOnce(Object.assign(new Error(), { status: code }))
        window.dispatchEvent(new Event('online'))
        await flushPromises()
      }
      await reconnect(503)
      expect(wrapper.get('[data-testid="doc-workspace"]').element).toBe(editor)
      await wrapper.get('[role="alert"] button').trigger('click')
      await flushPromises()
      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="doc-workspace"]').element).toBe(editor)
      expect(text().element.value).toBe('Правка')
      expect(draft().element.value).toBe('Черновик')

      await reconnect(status)
      expect(wrapper.find('[data-testid="doc-workspace"]').exists()).toBe(false)
      expect(wrapper.text()).not.toContain('Повторить')
      await router.replace('/drive/documents')
      await flushPromises()
      expect(docIds(wrapper)).not.toContain(DOC_B)
    } finally {
      wrapper.unmount()
    }
  })

  it.each([403, 404])('hides a document on %i before the list refresh, even if stale pages return', async status => {
    const { wrapper, session } = await mountRecent()
    try {
      const late = deferred<{ items: RecentNode[]; nextCursor: null }>()
      mockRecent.mockReturnValueOnce(late.promise)
      mockNodeGet.mockRejectedValueOnce(Object.assign(new Error(), { status }))
      await wrapper.get(`button[data-document="${DOC_B}"]`).trigger('click')
      await flushPromises()
      expect(wrapper.text()).toContain('Нет прав доступа')
      expect(wrapper.text()).not.toContain('Акт сверки')
      expect(wrapper.find(`a[href*="${DOC_B}"]`).exists()).toBe(false)
      expect(docIds(wrapper)).toEqual([DOC_C, DOC_A, DOC_TPL])
      late.resolve({ items: docs, nextCursor: null })
      await flushPromises()
      expect(docIds(wrapper)).not.toContain(DOC_B)

      session.$patch({ activeCompanyId: 'comp-2', contextEpoch: session.contextEpoch + 1 })
      await flushPromises()
      expect(docIds(wrapper)).toContain(DOC_B)
      expect(wrapper.text()).not.toContain('Нет прав доступа')
    } finally {
      wrapper.unmount()
    }
  })

  it('handles 403 denied access without retry button and clears stale document preview', async () => {
    mockRecent.mockRejectedValueOnce(Object.assign(new Error('Forbidden'), { status: 403 }))
    const listDenied = await mountRecent()
    try {
      const alert = listDenied.wrapper.get('[role="alert"]')
      expect(alert.text()).toContain('Нет доступа к списку недавних документов')
      expect(alert.text()).not.toContain('Повторить')
      expect(docIds(listDenied.wrapper)).toEqual([])
    } finally {
      listDenied.wrapper.unmount()
    }

    // Deleted/revoked document when clicking from list
    const { wrapper, router } = await mountRecent()
    try {
      mockNodeGet.mockRejectedValueOnce(Object.assign(new Error('Not found'), { status: 404 }))
      mockRecent.mockResolvedValueOnce({ items: [docs[0]!], nextCursor: null })
      await wrapper.get(`button[data-document="${DOC_B}"]`).trigger('click')
      await flushPromises()
      expect(router.currentRoute.value.query.document).toBeUndefined()
      expect(wrapper.get('[role="alert"]').text()).toContain('Нет прав доступа к документу или он был удалён.')
      expect(docIds(wrapper)).toEqual([DOC_A])
    } finally {
      wrapper.unmount()
    }

    // 403 on direct entry URL has no retry button
    mockNodeGet.mockRejectedValueOnce(Object.assign(new Error('Forbidden'), { status: 403 }))
    const entryDenied = await mountRecent({ initialPath: `/drive/documents?document=${DOC_B}` })
    try {
      const alert = entryDenied.wrapper.get('[role="alert"]')
      expect(alert.text()).toContain('Документ или выбранная редакция недоступны.')
      expect(alert.text()).not.toContain('Повторить')
    } finally {
      entryDenied.wrapper.unmount()
    }

    // Invalid UUID on direct entry URL fails closed
    mockNodeGet.mockReset()
    const invalidEntry = await mountRecent({ initialPath: '/drive/documents?document=not-a-uuid' })
    try {
      expect(invalidEntry.wrapper.get('[role="alert"]').text()).toContain('Документ или выбранная редакция недоступны.')
      expect(mockNodeGet).not.toHaveBeenCalled()
    } finally {
      invalidEntry.wrapper.unmount()
    }
  })

  it('isolates state and refetches when queryScope changes and ignores late open responses', async () => {
    const company2Doc = makeDoc({ id: '00000000-0000-4000-8000-000000000098', name: 'Документ компании 2' })
    const { wrapper, router, session } = await mountRecent()
    try {
      await wrapper.get('input[aria-label="Поиск по названию"]').setValue('Акт')
      expect(docIds(wrapper)).toEqual([DOC_B])

      const pendingOpen = deferred<Node>()
      mockNodeGet.mockReturnValueOnce(pendingOpen.promise)
      await wrapper.get(`button[data-document="${DOC_B}"]`).trigger('click')

      mockRecent.mockResolvedValueOnce({ items: [company2Doc], nextCursor: null })
      session.$patch({ activeCompanyId: 'comp-2', contextEpoch: session.contextEpoch + 1 })
      await flushPromises()
      await nextTick()

      // Search is reset and only company 2 document is shown
      expect((wrapper.get('input[aria-label="Поиск по названию"]').element as HTMLInputElement).value).toBe('')
      expect(docIds(wrapper)).toEqual([company2Doc.id])

      // Resolving the old open request after scope switch must not navigate
      pendingOpen.resolve(docs[1]!)
      await flushPromises()
      expect(router.currentRoute.value.query.document).toBeUndefined()
      expect(mockRecordView).not.toHaveBeenCalled()
    } finally {
      wrapper.unmount()
    }
  })

  it('supports pagination and formats malformed openedAt dates safely', async () => {
    const page2Doc = makeDoc({
      id: '00000000-0000-4000-8000-000000000077',
      name: 'Вторая страница',
      openedAt: 'invalid-date',
    })
    mockRecent
      .mockResolvedValueOnce({ items: [docs[1]!], nextCursor: 'cursor-2' })
      .mockResolvedValueOnce({ items: [page2Doc], nextCursor: null })
    const { wrapper } = await mountRecent()
    try {
      expect(docIds(wrapper)).toEqual([DOC_B])
      const more = wrapper.findAll('button').find((b) => b.text().trim() === 'Ещё документы')
      expect(more).toBeTruthy()
      await more!.trigger('click')
      await flushPromises()
      expect(docIds(wrapper)).toEqual([DOC_B, page2Doc.id])
      expect(wrapper.text()).toContain('—')
    } finally {
      wrapper.unmount()
    }
  })
})
