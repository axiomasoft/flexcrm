import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { computed, defineComponent, h, inject, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter, RouterLink, RouterView } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Node } from '@vaulter/vue'
import DocumentWorkspace from '~/features/drive/DocumentWorkspace.vue'
import StandaloneDocument from '~/features/drive/StandaloneDocument.vue'
import RecentDocuments from '~/features/drive/RecentDocuments.vue'
import { documentContext, type RevisionState } from '~/features/drive/useDocumentSession'
import { createOfficeHost } from '~/features/drive/officeHost'
import { useSessionStore } from '~/stores/session.store'

const mockJson = vi.fn()
const mockNodeGet = vi.fn()
const mockNodeUpdate = vi.fn()
const mockArtifact = vi.fn()
const mockAssertCurrent = vi.fn()
const mockNotify = vi.fn()
const mockHeadTitle = vi.fn()
const mockProvideWorkspaceChanges = vi.fn()

let recheckHistoryAccess: (() => Promise<void>) | undefined
let lastOnDenied: (() => void) | undefined
let lastDriveContext: ReturnType<typeof inject<typeof documentContext extends import('vue').InjectionKey<infer T> ? T : never>> | undefined

const mockProjects = ref<{ drive_id: string; title: string }[]>([
  { drive_id: '00000000-0000-4000-8000-000000000020', title: 'Проект Альфа' },
])

vi.mock('#imports', () => ({
  useHead: (input: () => { title?: string }) => {
    mockHeadTitle.mockImplementation(() => input()?.title)
  },
}))

vi.mock('#components', () => ({
  NuxtLink: RouterLink,
}))

vi.mock('~/composables/useWorkspaceChanges', () => ({
  provideWorkspaceChanges: () => mockProvideWorkspaceChanges(),
}))

vi.mock('~/composables/useWorkspace', () => ({
  useWorkspace: () => {
    const session = useSessionStore()
    return {
      scope: computed(() => session.queryScope),
      state: computed(() => ({ projects: mockProjects.value })),
      notify: mockNotify,
    }
  },
}))

vi.mock('~/features/drive/DriveDocument.vue', () => {
  const DriveDocumentStub = defineComponent({
    name: 'DriveDocumentStub',
    props: {
      id: { type: String, required: true },
      name: { type: String, required: true },
      parent: { type: String, required: true },
    },
    setup(props) {
      lastDriveContext = inject(documentContext)
      return () => h('div', {
        'data-testid': 'drive-document',
        'data-id': props.id,
        'data-name': props.name,
        'data-parent': props.parent,
      }, `Editor ${props.name}`)
    },
  })
  return {
    __esModule: true,
    default: DriveDocumentStub,
  }
})

vi.mock('~/features/drive/driveAdapter', () => ({
  isDriveDenied: (error: unknown) =>
    typeof error === 'object' && error !== null && 'status' in error
    && typeof error.status === 'number' && [401, 403, 404, 410].includes(error.status),
  createDriveAdapter: (options?: { signal?: AbortSignal; onDenied?: () => void; onHistoryDenied?: () => Promise<void> }) => {
    recheckHistoryAccess = options?.onHistoryDenied
    lastOnDenied = options?.onDenied
    const denied = (error: unknown) => {
      if (typeof error === 'object' && error !== null && 'status' in error
        && typeof error.status === 'number' && [401, 403, 404, 410].includes(error.status)) {
        options?.onDenied?.()
      }
      throw error
    }
    return {
      recent: async () => ({ items: [makeNode()], nextCursor: null }),
      drives: async () => [],
      client: {
        nodes: {
          get: async (id: string) => {
            try { return await mockNodeGet(id) } catch (error) { return denied(error) }
          },
        },
      },
      signal: options?.signal ?? new AbortController().signal,
      assertCurrent: mockAssertCurrent,
      json: async (path: string, init?: RequestInit) => {
        try { return await mockJson(path, init) } catch (error) { return denied(error) }
      },
      artifact: (...args: unknown[]) => mockArtifact(...args),
      forMutation: () => ({
        nodes: {
          update: (...args: unknown[]) => mockNodeUpdate(...args),
        },
      }),
    }
  },
}))

const DOC_ID = '00000000-0000-4000-8000-000000000001'
const OTHER_DOC_ID = '00000000-0000-4000-8000-000000000002'
const DRIVE_ID = '00000000-0000-4000-8000-000000000010'
const PROJECT_DRIVE_ID = '00000000-0000-4000-8000-000000000020'
const FOLDER_ID = '00000000-0000-4000-8000-000000000050'
const PIN_ID = '00000000-0000-4000-8000-000000000077'
const HEAD_REV_ID = '00000000-0000-4000-8000-000000000088'

function makeRevision(overrides: Partial<RevisionState> = {}): RevisionState {
  return {
    kind: 'document',
    nodeId: DOC_ID,
    type: 'vaulter/rich-text',
    mode: 'head',
    version: 3,
    head: { revisionId: HEAD_REV_ID, version: 3, checkpointVersion: 2 },
    pin: null,
    capabilities: ['read', 'redact', 'review', 'export'],
    ...overrides,
  }
}

function makeNode(overrides: Partial<Node> = {}): Node {
  return {
    id: DOC_ID,
    drive_id: DRIVE_ID,
    parent_id: FOLDER_ID,
    kind: 'document',
    name: 'Квартальный отчёт',
    etag: '"v3"',
    sequence: 3,
    updated_at: '2026-12-22T10:00:00.000Z',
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
    document: { type: 'vaulter/rich-text', schema_version: 2 },
    ...overrides,
  } as unknown as Node
}

function httpError(status: number, message = `HTTP ${status}`) {
  return Object.assign(new Error(message), { status })
}

async function mountWorkspace(options: {
  component?: 'workspace' | 'standalone' | 'routes'
  initialPath?: string
  props?: { id: string; standalone?: boolean }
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
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  })
  const routeComponent = options.component === 'standalone'
    ? StandaloneDocument
    : defineComponent({
        setup: () => () => h(DocumentWorkspace, options.props ?? { id: DOC_ID }),
      })
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/doc/:id', name: 'doc-id', component: StandaloneDocument },
      { path: '/drive/files', component: options.component === 'standalone' ? { template: '<div data-testid="drive-files" />' } : routeComponent },
      { path: '/drive/documents', component: RecentDocuments },
    ],
  })
  await router.push(options.initialPath ?? `/drive/files?workspace=acc-1&company=comp-1&document=${DOC_ID}`)
  await router.isReady()

  const Root = defineComponent({
    setup: () => () => h(NConfigProvider, null, {
      default: () => h(NMessageProvider, null, {
        default: () => h(options.component === 'routes' ? RouterView : routeComponent),
      }),
    }),
  })
  const wrapper = mount(Root, {
    global: {
      plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
    },
  })
  await flushPromises()
  await nextTick()
  await flushPromises()
  return { wrapper, router, session, queryClient }
}

describe('DocumentWorkspace & StandaloneDocument (UI-20)', () => {
  beforeEach(() => {
    mockJson.mockReset()
    mockNodeGet.mockReset()
    mockNodeUpdate.mockReset()
    mockArtifact.mockReset()
    mockAssertCurrent.mockReset()
    mockNotify.mockReset()
    mockHeadTitle.mockReset()
    mockProvideWorkspaceChanges.mockReset()
    lastOnDenied = undefined
    recheckHistoryAccess = undefined
    lastDriveContext = undefined
    mockProjects.value = [{ drive_id: PROJECT_DRIVE_ID, title: 'Проект Альфа' }]

    Object.defineProperty(navigator, 'clipboard', {
      configurable: true,
      value: { writeText: vi.fn().mockResolvedValue(undefined) },
    })
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('opens the same document id in panel mode with version, edit status and fullscreen transition', async () => {
    mockJson.mockResolvedValue(makeRevision())
    mockNodeGet.mockResolvedValue(makeNode())

    const { wrapper, router } = await mountWorkspace({
      initialPath: `/drive/files?workspace=acc-1&company=comp-1&drive=${DRIVE_ID}&folder=${FOLDER_ID}&document=${DOC_ID}`,
      props: { id: DOC_ID },
    })

    expect(wrapper.find('section.office').classes()).not.toContain('standalone')
    expect(wrapper.find('.revision-bar').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Контрольная точка')
    await wrapper.get('.office-head .review-trigger').trigger('click')
    await flushPromises()
    const menu = document.body.querySelector('.review-menu')!
    expect(menu.textContent).toContain('Текущая версия 3')
    expect(menu.textContent).toContain('Контрольная точка 2')
    expect(menu.querySelector('input[type="file"]')?.hasAttribute('hidden')).toBe(true)
    expect(menu.textContent).toContain('История изменений')
    await wrapper.get('.review-trigger').trigger('click')
    expect(wrapper.text()).toContain('Редактирование')
    expect(wrapper.find('[data-testid="drive-document"]').attributes('data-id')).toBe(DOC_ID)
    expect(wrapper.find('[aria-label="Название документа"]').exists()).toBe(true)
    expect(mockHeadTitle()).toBe('Квартальный отчёт')

    await wrapper.get('button[aria-label="На весь экран"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe(`/doc/${DOC_ID}`)
    expect(router.currentRoute.value.query).toEqual({
      workspace: 'acc-1', company: 'comp-1', drive: DRIVE_ID, folder: FOLDER_ID,
    })

    wrapper.unmount()
  })

  it.each([200, 404])('restores grid, sort and type from the new-window link on HTTP %i', async status => {
    mockNodeGet.mockResolvedValue(makeNode())
    if (status === 404) mockJson.mockRejectedValue(httpError(404))
    else mockJson.mockResolvedValue(makeRevision())
    const { wrapper, router } = await mountWorkspace({
      component: 'routes',
      initialPath: '/drive/documents?view=grid&sort=name&type=vaulter%2Frich-text',
    })
    try {
      const href = wrapper.get(`a[href*="/doc/${DOC_ID}"]`).attributes('href')!
      await router.push(href)
      await flushPromises()
      expect(wrapper.find('main.standalone').exists()).toBe(true)
      expect(wrapper.find('[data-testid="drive-document"]').exists()).toBe(status === 200)
      if (status === 404) expect(wrapper.text()).toContain('Документ или редакция недоступны.')
      await wrapper.get('button[aria-label="Вернуться в папку"]').trigger('click')
      await flushPromises()
      expect(router.currentRoute.value.path).toBe('/drive/documents')
      expect(router.currentRoute.value.query).toEqual({
        workspace: 'acc-1', company: 'comp-1', view: 'grid', sort: 'name', type: 'vaulter/rich-text',
      })
      expect(wrapper.get('ul.documents').classes()).toContain('tiles')
    } finally {
      wrapper.unmount()
    }
  })

  it.each([200, 404])('keeps the folder breadcrumbs and return path across fullscreen on HTTP %i', async status => {
    mockNodeGet.mockResolvedValue(makeNode({ drive_id: PROJECT_DRIVE_ID }))
    mockJson.mockResolvedValue(makeRevision())
    const { wrapper, router } = await mountWorkspace({
      component: 'routes',
      initialPath: `/drive/files?drive=${PROJECT_DRIVE_ID}&folder=${FOLDER_ID}&document=${DOC_ID}`,
    })
    try {
      if (status === 404) mockJson.mockRejectedValueOnce(httpError(404))
      await wrapper.get('button[aria-label="На весь экран"]').trigger('click')
      await flushPromises()
      const location = { workspace: 'acc-1', company: 'comp-1', drive: PROJECT_DRIVE_ID, folder: FOLDER_ID }
      expect(router.currentRoute.value.query).toEqual(location)
      expect(wrapper.get('main.standalone').text()).toContain('Проект Альфа')
      expect(wrapper.find('[data-testid="drive-document"]').exists()).toBe(status === 200)
      if (status === 404) expect(wrapper.text()).toContain('Документ или редакция недоступны.')
      const crumbs = wrapper.findAll('nav .folders a').map(link => router.resolve(link.attributes('href')!).query)
      expect(crumbs).toEqual([{ workspace: 'acc-1', company: 'comp-1', drive: PROJECT_DRIVE_ID }, location])
      await wrapper.get('button[aria-label="Вернуться в папку"]').trigger('click')
      await flushPromises()
      expect(router.currentRoute.value.path).toBe('/drive/files')
      expect(router.currentRoute.value.query).toEqual(location)
    } finally {
      wrapper.unmount()
    }
  })

  it('opens the same document id in StandaloneDocument and returns to disk with drive, folder and document', async () => {
    mockJson.mockResolvedValue(makeRevision())
    mockNodeGet.mockResolvedValue(makeNode({ drive_id: PROJECT_DRIVE_ID, parent_id: FOLDER_ID }))

    const { wrapper, router } = await mountWorkspace({
      component: 'standalone',
      initialPath: `/doc/${DOC_ID}?workspace=acc-1&company=comp-1`,
    })

    expect(mockProvideWorkspaceChanges).toHaveBeenCalledTimes(1)
    expect(wrapper.find('main.standalone').exists()).toBe(true)
    expect(wrapper.find('section.office').classes()).toContain('standalone')
    expect(wrapper.find('[data-testid="drive-document"]').attributes('data-id')).toBe(DOC_ID)
    expect(wrapper.text()).toContain('Проект Альфа')

    await wrapper.get('button[aria-label="Открыть на диске"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/drive/files')
    expect(router.currentRoute.value.query).toEqual({
      workspace: 'acc-1',
      company: 'comp-1',
      drive: PROJECT_DRIVE_ID,
      folder: FOLDER_ID,
      document: DOC_ID,
    })

    wrapper.unmount()
  })

  it('shows empty state in StandaloneDocument when company or role is missing', async () => {
    const { wrapper } = await mountWorkspace({
      component: 'standalone',
      initialPath: `/doc/${DOC_ID}`,
      companyId: null,
      roleId: null,
    })

    expect(wrapper.text()).toContain('Выберите компанию и роль')
    expect(mockJson).not.toHaveBeenCalled()
    expect(mockNodeGet).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('preserves recent documents filters (view, sort, type) across fullscreen and back navigation', async () => {
    mockJson.mockResolvedValue(makeRevision())
    mockNodeGet.mockResolvedValue(makeNode())

    const { wrapper, router } = await mountWorkspace({
      initialPath: `/drive/documents?workspace=acc-1&company=comp-1&view=grid&sort=name&type=vaulter%2Frich-text&document=${DOC_ID}`,
      props: { id: DOC_ID },
    })

    await wrapper.get('button[aria-label="На весь экран"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe(`/doc/${DOC_ID}`)
    expect(router.currentRoute.value.query).toEqual({
      workspace: 'acc-1',
      company: 'comp-1',
      from: 'recent',
      view: 'grid',
      sort: 'name',
      type: 'vaulter/rich-text',
    })

    await wrapper.get('button[aria-label="Вернуться в папку"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/drive/documents')
    expect(router.currentRoute.value.query).toEqual({
      workspace: 'acc-1',
      company: 'comp-1',
      view: 'grid',
      sort: 'name',
      type: 'vaulter/rich-text',
    })

    wrapper.unmount()
  })

  it('preserves valid drive and folder from route when document load fails with 403/404', async () => {
    mockJson.mockRejectedValue(httpError(404))

    const { wrapper, router } = await mountWorkspace({
      initialPath: `/drive/files?workspace=acc-1&company=comp-1&drive=${PROJECT_DRIVE_ID}&folder=${FOLDER_ID}&document=${DOC_ID}`,
      props: { id: DOC_ID },
    })

    const alert = wrapper.get('[role="alert"]')
    expect(alert.text()).toContain('Документ или редакция недоступны.')
    expect(alert.text()).not.toContain('Повторить')
    expect(wrapper.find('[data-testid="drive-document"]').exists()).toBe(false)
    expect(wrapper.find('h1').exists()).toBe(false)

    await wrapper.get('button[aria-label="Вернуться в папку"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/drive/files')
    expect(router.currentRoute.value.query).toEqual({
      workspace: 'acc-1',
      company: 'comp-1',
      drive: PROJECT_DRIVE_ID,
      folder: FOLDER_ID,
    })

    wrapper.unmount()
  })

  it('keeps the editor after a revision denial only while the current document is accessible', async () => {
    mockJson.mockResolvedValue(makeRevision())
    mockNodeGet.mockResolvedValue(makeNode())
    const { wrapper } = await mountWorkspace({ props: { id: DOC_ID } })
    const editor = wrapper.get('[data-testid="drive-document"]').element
    const reads = mockNodeGet.mock.calls.length
    await Promise.all([recheckHistoryAccess!(), recheckHistoryAccess!()])
    await flushPromises()
    expect(mockNodeGet).toHaveBeenCalledTimes(reads + 1)
    expect(wrapper.get('[data-testid="drive-document"]').element).toBe(editor)
    mockNodeGet.mockRejectedValueOnce(httpError(403))
    await recheckHistoryAccess!()
    await flushPromises()
    expect(wrapper.find('[data-testid="drive-document"]').exists()).toBe(false)
    expect(wrapper.get('[role="alert"]').text()).toContain('Документ или редакция недоступны.')
    wrapper.unmount()
  })

  it('fails closed on 403 and does not leak stale data or offer retry after access loss', async () => {
    mockJson.mockResolvedValueOnce(makeRevision())
    mockNodeGet.mockResolvedValueOnce(makeNode())

    const { wrapper, queryClient, session } = await mountWorkspace({
      initialPath: `/doc/${DOC_ID}?workspace=acc-1&company=comp-1`,
      props: { id: DOC_ID, standalone: true },
    })

    expect(wrapper.find('[data-testid="drive-document"]').exists()).toBe(true)
    expect(wrapper.find('h1, [aria-label="Название документа"]').exists()).toBe(true)

    const commentsKey = [...session.queryScope, 'drive', 'comments', DOC_ID]
    queryClient.setQueryData(commentsKey, [{ id: 'c1' }])
    mockJson.mockRejectedValueOnce(httpError(403))
    await lastDriveContext!.refresh()
    await flushPromises()
    await nextTick()

    expect(wrapper.get('[role="alert"]').text()).toContain('Документ или редакция недоступны.')
    expect(wrapper.get('[role="alert"]').text()).not.toContain('Повторить')
    expect(wrapper.find('[aria-label="Разрешение конфликтов"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="drive-document"]').exists()).toBe(false)
    expect(wrapper.find('.review-trigger').exists()).toBe(false)
    expect(wrapper.find('button[aria-label="Поделиться"]').exists()).toBe(false)
    expect(mockHeadTitle()).toBe('Документ')
    expect(queryClient.getQueryData(commentsKey)).toBeUndefined()

    // Calling refresh after revocation must stay aborted and not issue new network calls.
    const calls = mockJson.mock.calls.length
    await lastDriveContext!.refresh()
    expect(mockJson.mock.calls.length).toBe(calls)

    wrapper.unmount()
  })

  it('fails closed when server returns mismatched revision nodeId or missing view ability', async () => {
    mockJson.mockResolvedValueOnce(makeRevision({ nodeId: OTHER_DOC_ID }))
    const first = await mountWorkspace({ props: { id: DOC_ID } })
    expect(first.wrapper.get('[role="alert"]').text()).toContain('Документ или редакция недоступны.')
    expect(first.wrapper.find('[data-testid="drive-document"]').exists()).toBe(false)
    first.wrapper.unmount()

    mockJson.mockResolvedValueOnce(makeRevision())
    mockNodeGet.mockResolvedValueOnce(makeNode({
      abilities: { ...makeNode().abilities, view: false },
    }))
    const second = await mountWorkspace({ props: { id: DOC_ID } })
    expect(second.wrapper.get('[role="alert"]').text()).toContain('Документ или редакция недоступны.')
    expect(second.wrapper.find('[data-testid="drive-document"]').exists()).toBe(false)
    second.wrapper.unmount()
  })

  it('shows reader-only state without rename, review or DOCX import controls', async () => {
    mockJson.mockResolvedValue(makeRevision({ capabilities: ['read'] }))
    mockNodeGet.mockResolvedValue(makeNode({
      abilities: { ...makeNode().abilities, edit: false },
    }))

    const { wrapper } = await mountWorkspace({ props: { id: DOC_ID } })

    expect(wrapper.find('h1').text()).toBe('Квартальный отчёт')
    expect(wrapper.find('[aria-label="Название документа"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Только просмотр')
    expect(wrapper.findAll('button').some(b => b.text().trim() === 'На проверку')).toBe(false)
    expect(wrapper.text()).not.toContain('Обмен DOCX')
    expect(wrapper.find('[data-testid="drive-document"]').exists()).toBe(true)

    wrapper.unmount()
  })

  it('shows local retry for transient errors and recovers on retry', async () => {
    mockJson.mockRejectedValueOnce(httpError(503, 'Service unavailable'))

    const { wrapper } = await mountWorkspace({ props: { id: DOC_ID } })

    const alert = wrapper.get('[role="alert"]')
    expect(alert.text()).toContain('Не удалось обновить сведения о документе.')
    const retry = alert.findAll('button').find(b => b.text().includes('Повторить'))
    expect(retry).toBeTruthy()
    expect(wrapper.find('[data-testid="drive-document"]').exists()).toBe(false)

    mockJson.mockResolvedValueOnce(makeRevision())
    mockNodeGet.mockResolvedValueOnce(makeNode())
    await retry!.trigger('click')
    await flushPromises()
    await nextTick()

    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="drive-document"]').exists()).toBe(true)

    wrapper.unmount()
  })

  it('keeps the open revision and editor while recent entry metadata is unavailable', async () => {
    mockJson.mockResolvedValue(makeRevision())
    mockNodeGet.mockResolvedValue(makeNode())
    const { wrapper, router } = await mountWorkspace({
      component: 'routes', initialPath: `/drive/documents?document=${DOC_ID}`,
    })
    try {
      const editor = wrapper.get('[data-testid="drive-document"]').element
      const revision = wrapper.get('.review-trigger').element
      window.dispatchEvent(new Event('offline'))
      mockNodeGet.mockRejectedValueOnce(httpError(503))
      window.dispatchEvent(new Event('online'))
      await flushPromises()
      expect(wrapper.get('.review-trigger').element).toBe(revision)
      expect(wrapper.get('.review-trigger').attributes('title')).toBe('Текущая версия 3')
      await wrapper.get('.opened > div [role="alert"] button').trigger('click')
      await flushPromises()
      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="drive-document"]').element).toBe(editor)
      expect(wrapper.get('.review-trigger').element).toBe(revision)
      expect(wrapper.get('.review-trigger').attributes('title')).toBe('Текущая версия 3')

      mockJson.mockRejectedValueOnce(httpError(403))
      await lastDriveContext!.refresh()
      await flushPromises()
      expect(wrapper.find('.review-trigger').exists()).toBe(false)
      expect(wrapper.find('[data-testid="drive-document"]').exists()).toBe(false)
      await router.replace('/drive/documents')
      await flushPromises()
      expect(wrapper.find(`[data-document="${DOC_ID}"]`).exists()).toBe(false)
    } finally {
      wrapper.unmount()
    }
  })

  it('handles pinned ?revisionId= in read-only mode and clears pin on return to current version', async () => {
    mockJson.mockImplementation((path: string) => {
      if (path.includes(`revisionId=${PIN_ID}`)) {
        return Promise.resolve(makeRevision({
          mode: 'pin',
          version: 1,
          head: { revisionId: HEAD_REV_ID, version: 3, checkpointVersion: 2 },
          pin: { revisionId: PIN_ID, version: 1 },
          capabilities: ['read'],
        }))
      }
      return Promise.resolve(makeRevision())
    })
    mockNodeGet.mockResolvedValue(makeNode())

    const { wrapper, router } = await mountWorkspace({
      component: 'standalone',
      initialPath: `/doc/${DOC_ID}?workspace=acc-1&company=comp-1&revisionId=${PIN_ID}`,
    })

    expect(mockJson).toHaveBeenCalledWith(
      `/api/v1/docs/${DOC_ID}/revision-state?revisionId=${PIN_ID}`,
      expect.anything(),
    )
    expect(wrapper.text()).toContain('Закреплённая редакция 1')
    expect(wrapper.text()).toContain('Только просмотр · закреплённая редакция')
    expect(wrapper.text()).toContain(PIN_ID)
    expect(wrapper.find('[data-testid="drive-document"]').exists()).toBe(false)
    expect(wrapper.find('[aria-label="Название документа"]').exists()).toBe(false)
    expect(wrapper.findAll('button').some(b => b.text().trim() === 'На проверку')).toBe(false)
    expect(wrapper.text()).not.toContain('Обмен DOCX')

    const toCurrent = wrapper.findAll('button').find(b => b.text().includes('Перейти к текущей версии'))!
    await toCurrent.trigger('click')
    await flushPromises()
    await nextTick()
    await flushPromises()

    expect(router.currentRoute.value.query.revisionId).toBeUndefined()
    expect(wrapper.find('[data-testid="drive-document"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Редактирование')

    wrapper.unmount()
  })

  it('rejects unsupported ?revision= and invalid ?revisionId= without calling API', async () => {
    const deprecated = await mountWorkspace({
      initialPath: `/doc/${DOC_ID}?revision=1`,
      props: { id: DOC_ID, standalone: true },
    })
    expect(deprecated.wrapper.get('[role="alert"]').text()).toContain('Документ или редакция недоступны.')
    expect(mockJson).not.toHaveBeenCalled()
    deprecated.wrapper.unmount()

    const badPin = await mountWorkspace({
      initialPath: `/doc/${DOC_ID}?revisionId=not-a-uuid`,
      props: { id: DOC_ID, standalone: true },
    })
    expect(badPin.wrapper.get('[role="alert"]').text()).toContain('Документ или редакция недоступны.')
    expect(mockJson).not.toHaveBeenCalled()
    badPin.wrapper.unmount()

    const badDocId = await mountWorkspace({
      initialPath: '/doc/invalid-id',
      props: { id: 'invalid-id', standalone: true },
    })
    expect(badDocId.wrapper.get('[role="alert"]').text()).toContain('Документ или редакция недоступны.')
    expect(mockJson).not.toHaveBeenCalled()
    badDocId.wrapper.unmount()
  })

  it('provides a safe exit button for unsupported document formats', async () => {
    mockJson.mockResolvedValue(makeRevision({ type: 'vaulter/template' }))
    mockNodeGet.mockResolvedValue(makeNode({
      drive_id: PROJECT_DRIVE_ID,
      parent_id: FOLDER_ID,
      document: { type: 'vaulter/template', schema_version: 2 },
    } as unknown as Partial<Node>))

    const { wrapper, router } = await mountWorkspace({
      initialPath: `/doc/${DOC_ID}?workspace=acc-1&company=comp-1`,
      props: { id: DOC_ID, standalone: true },
    })

    expect(wrapper.text()).toContain('Для этого формата редактор недоступен.')
    const exit = wrapper.findAll('button').find(b => b.text().includes('Вернуться к файлу в папке'))!
    await exit.trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/drive/files')
    expect(router.currentRoute.value.query).toEqual({
      workspace: 'acc-1',
      company: 'comp-1',
      drive: PROJECT_DRIVE_ID,
      folder: FOLDER_ID,
    })

    wrapper.unmount()
  })

  it('omits redundant folder breadcrumb when parent_id equals drive_id', async () => {
    mockJson.mockResolvedValue(makeRevision())
    mockNodeGet.mockResolvedValue(makeNode({ drive_id: PROJECT_DRIVE_ID, parent_id: PROJECT_DRIVE_ID }))

    const { wrapper } = await mountWorkspace({ props: { id: DOC_ID } })
    const links = wrapper.findAll('nav .folders a')
    expect(links).toHaveLength(1)
    expect(links[0]!.text()).toBe('Проект Альфа')
    wrapper.unmount()
  })

  it('falls back to manual link input when clipboard write fails', async () => {
    Object.defineProperty(navigator, 'clipboard', {
      configurable: true,
      value: { writeText: vi.fn().mockRejectedValue(new Error('Denied')) },
    })
    mockJson.mockResolvedValue(makeRevision())
    mockNodeGet.mockResolvedValue(makeNode())

    const { wrapper } = await mountWorkspace({
      initialPath: `/drive/files?workspace=acc-1&company=comp-1&document=${DOC_ID}`,
      props: { id: DOC_ID },
    })

    await wrapper.get('button[aria-label="Поделиться"]').trigger('click')
    await flushPromises()

    const linkInput = wrapper.get('input[aria-label="Ссылка на документ"]')
    expect((linkInput.element as HTMLInputElement).value).toContain(`/doc/${DOC_ID}?workspace=acc-1&company=comp-1`)

    const closeBtn = wrapper.find('.fallback')!.findAll('button').find(b => b.text().includes('Закрыть'))!
    await closeBtn.trigger('click')
    expect(wrapper.find('input[aria-label="Ссылка на документ"]').exists()).toBe(false)

    // Ensure onDenied callback works directly too.
    expect(lastOnDenied).toBeTypeOf('function')
    lastOnDenied!()
    await nextTick()
    expect(wrapper.get('[role="alert"]').text()).toContain('Документ или редакция недоступны.')

    wrapper.unmount()
  })
})

describe('createOfficeHost', () => {
  it('issues a validated yjs/2 room ticket when origin, room, expiry and role match', async () => {
    const onDenied = vi.fn()
    const abort = new AbortController()
    const exp = Math.floor(Date.now() / 1000) + 300
    const adapter = {
      signal: abort.signal,
      assertCurrent: vi.fn(),
      json: vi.fn().mockResolvedValue({
        token: 'tok-123',
        scope: 'write',
        exp,
        room: `ws.${DRIVE_ID}.${DOC_ID}.7`,
        url: `${window.location.origin}/collaboration`,
      }),
    }
    const host = createOfficeHost({
      adapter: adapter as never,
      current: () => ({ node: makeNode(), revision: makeRevision({ capabilities: ['read', 'redact'] }) }),
      onDenied,
    })

    const ticket = await host.rooms.open(DOC_ID)
    expect(ticket.protocol).toBe('yjs')
    expect(ticket.version).toBe('yjs/2')
    expect(ticket.generation).toBe(7)
    expect(ticket.mode).toBe('write')
    expect(ticket.options.room).toBe(`ws.${DRIVE_ID}.${DOC_ID}.7`)
    expect(ticket.options.drive_id).toBe(DRIVE_ID)
    expect(onDenied).not.toHaveBeenCalled()
    host.dispose()
  })

  it('denies room open on foreign origin, missing write capability, or incompatible schema', async () => {
    const onDenied = vi.fn()
    const abort = new AbortController()
    const exp = Math.floor(Date.now() / 1000) + 300

    const foreignHost = createOfficeHost({
      adapter: {
        signal: abort.signal,
        assertCurrent: vi.fn(),
        json: vi.fn().mockResolvedValue({
          token: 'tok-1',
          scope: 'read',
          exp,
          room: `ws.${DRIVE_ID}.${DOC_ID}.1`,
          url: 'https://evil.example/collaboration',
        }),
      } as never,
      current: () => ({ node: makeNode(), revision: makeRevision({ capabilities: ['read'] }) }),
      onDenied,
    })
    await expect(foreignHost.rooms.open(DOC_ID)).rejects.toThrow('Рабочая область изменилась')
    expect(onDenied).toHaveBeenCalledTimes(1)

    const schemaHost = createOfficeHost({
      adapter: {
        signal: abort.signal,
        assertCurrent: vi.fn(),
        json: vi.fn(),
      } as never,
      current: () => ({
        node: makeNode({ document: { ...makeNode().document!, schema_version: 99 } }),
        revision: makeRevision({ capabilities: ['read', 'redact'] }),
      }),
      onDenied,
    })
    await expect(schemaHost.rooms.open(DOC_ID)).rejects.toMatchObject({
      name: 'CollaborationCompatibilityError',
    })
    expect(onDenied).toHaveBeenCalledTimes(2)
  })

  it('aborts in-flight room open when disposed on company switch', async () => {
    const onDenied = vi.fn()
    const abort = new AbortController()
    let capturedSignal: AbortSignal | undefined
    const host = createOfficeHost({
      adapter: {
        signal: abort.signal,
        assertCurrent: vi.fn(),
        json: vi.fn((_path: string, init?: RequestInit) => {
          capturedSignal = init?.signal ?? undefined
          return new Promise((_resolve, reject) => {
            init?.signal?.addEventListener('abort', () => reject(init.signal?.reason ?? new Error('Aborted')), { once: true })
          })
        }),
      } as never,
      current: () => ({ node: makeNode(), revision: makeRevision({ capabilities: ['read', 'redact'] }) }),
      onDenied,
    })

    const promise = host.rooms.open(DOC_ID)
    host.dispose()
    expect(capturedSignal?.aborted).toBe(true)
    abort.abort()
    await promise.catch(() => {})
    host.dispose()
  })
})
