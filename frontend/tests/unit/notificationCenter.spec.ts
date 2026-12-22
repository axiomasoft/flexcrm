import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { THEME_INJECTION_KEY } from '@themeply/vue'
import { createPinia, setActivePinia } from 'pinia'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('~/components/ui/controls', async () => {
  const actual = await vi.importActual<typeof import('~/components/ui/controls')>('~/components/ui/controls')
  const { defineComponent, h, watch } = await import('vue')
  const FakeDrawer = defineComponent({
    name: 'FxDrawer',
    props: { show: Boolean, placement: String, width: String },
    emits: ['update:show', 'after-leave'],
    setup(props, { slots, emit }) {
      watch(() => props.show, (show, prev) => {
        if (prev && !show) emit('after-leave')
      })
      return () => props.show ? h('div', { class: 'drawer-stub' }, slots.default?.()) : null
    },
  })
  const FakeDrawerContent = defineComponent({
    name: 'FxDrawerContent',
    props: { title: String, closable: Boolean, bodyContentStyle: Object },
    emits: ['close'],
    setup(_props, { slots, emit }) {
      return () => h('div', { class: 'drawer-content-stub' }, [
        h('button', { type: 'button', 'data-drawer-close': '', onClick: () => emit('close') }, 'Закрыть'),
        slots.default?.(),
      ])
    },
  })
  return { ...actual, FxDrawer: FakeDrawer, FxDrawerContent: FakeDrawerContent }
})

import ShellHeader from '~/components/layout/ShellHeader.vue'
import NotificationCenter from '~/features/notifications/NotificationCenter.vue'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { ApiError } from '~/core/contracts/problem.contracts'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'
import { usePanelStackStore } from '~/stores/panelStack.store'

const N1 = '01950000-0000-7000-8000-000000000001'
const N2 = '01950000-0000-7000-8000-000000000002'
const N3 = '01950000-0000-7000-8000-000000000003'
const N_REVOKED = '01950000-0000-7000-8000-000000000004'
const TASK_1 = '01950000-0000-7000-8000-000000000101'
const TASK_2 = '01950000-0000-7000-8000-000000000102'

function provideTheme() {
  const preference = ref('light')
  return {
    [THEME_INJECTION_KEY]: {
      preference,
      set: (value: string) => {
        preference.value = value
      },
    },
  }
}

function makeAvailableItem(overrides: Partial<{
  id: string
  category: string
  urgency: 'direct_action' | 'ambient_digest' | 'mandatory_immediate'
  is_mandatory_immediate: boolean
  item_count: number
  read_at: string | null
  created_at: string
  taskId: string
  review: { version: number; attemptNo: number }
}> = {}) {
  const item: Record<string, unknown> = {
    id: overrides.id ?? N1,
    status: 'available',
    source: 'tasks',
    category: overrides.category ?? 'task.review',
    urgency: overrides.urgency ?? 'direct_action',
    is_mandatory_immediate: overrides.is_mandatory_immediate ?? false,
    item_count: overrides.item_count ?? 1,
    read_at: 'read_at' in overrides ? overrides.read_at : null,
    created_at: overrides.created_at ?? new Date().toISOString(),
    ref: { kind: 'task', id: overrides.taskId ?? TASK_1 },
  }
  if (overrides.review) item.review = overrides.review
  return item
}

function makeNeutralItem(overrides: Partial<{
  id: string
  read_at: string | null
  created_at: string
}> = {}) {
  return {
    id: overrides.id ?? N_REVOKED,
    status: 'neutral',
    read_at: 'read_at' in overrides ? overrides.read_at : null,
    created_at: overrides.created_at ?? new Date().toISOString(),
  }
}

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function makeRouter(initialPath = '/work/tasks?notifications=1') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: { render: () => h('div') } }],
  })
  return router.push(initialPath).then(() => router)
}

function makeBootstrap(overrides: {
  accountId?: string
  companyId?: string
  roleId?: string
  roleEpoch?: number
  unread?: number
} = {}): ShellBootstrap {
  const accountId = overrides.accountId ?? 'acc-1'
  const companyId = overrides.companyId ?? 'comp-a'
  const roleId = overrides.roleId ?? 'role-admin'
  return {
    schema_version: 'ui-bootstrap/v1',
    tenant: {
      account_id: accountId,
      slug: accountId,
      display_name: 'Холдинг Север',
      subdomain_host: `${accountId}.flexcrm.ru`,
    },
    context: {
      company_id: companyId,
      company_name: 'Альфа ООО',
      companies: [
        { company_id: 'comp-a', name: 'Альфа ООО' },
        { company_id: 'comp-b', name: 'Бета Групп' },
      ],
      active_role_id: roleId,
      active_role_name: 'Администратор',
      switchable_roles: [
        { role_id: roleId, code: 'admin', name: 'Администратор' },
        { role_id: 'role-sales', code: 'sales', name: 'Менеджер' },
      ],
      role_epoch: overrides.roleEpoch ?? 1,
    },
    identity: {
      identity_id: 'user-1',
      display_name: 'Иван Петров',
      email: 'ivan@example.test',
    },
    topbar_actions: {
      global_search_enabled: true,
      notifications_unread: overrides.unread ?? 0,
    },
    navigation: {
      sidebar: [],
    },
  } as unknown as ShellBootstrap
}

function wrap(component: ReturnType<typeof defineComponent> | object, props: Record<string, unknown> = {}) {
  return defineComponent({
    setup() {
      return () => h(NConfigProvider, null, {
        default: () => h(NMessageProvider, null, {
          default: () => h(component as never, props),
        }),
      })
    },
  })
}

async function waitTick() {
  await flushPromises()
  await nextTick()
  await flushPromises()
}

describe('UI-27 NotificationCenter', () => {
  let pinia: ReturnType<typeof createPinia>
  let queryClient: QueryClient
  let apiCallMock: ReturnType<typeof vi.fn>
  let fetchMock: ReturnType<typeof vi.fn>

  beforeEach(() => {
    vi.clearAllMocks()
    const storage = new Map<string, string>()
    vi.stubGlobal('localStorage', {
      getItem: (key: string) => storage.get(key) ?? null,
      setItem: (key: string, value: string) => { storage.set(key, String(value)) },
      removeItem: (key: string) => { storage.delete(key) },
      clear: () => { storage.clear() },
      key: (index: number) => [...storage.keys()][index] ?? null,
      get length() { return storage.size },
    })
    pinia = createPinia()
    setActivePinia(pinia)
    queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    apiCallMock = vi.fn(async () => ({ data: { id: TASK_1, version: 1, actions: [] }, items: [] }))
    fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    setApiRuntime({
      config: {
        ...DEFAULT_RUNTIME_CONFIG,
        apiMode: 'live',
        apiBaseUrl: 'http://api.test',
        uiVersion: 'test-1',
      },
      api: {
        call: apiCallMock as never,
      } as never,
      queryClient,
    })
    const session = useSessionStore()
    session.identity = {
      id: 'user-1',
      fullName: 'Иван Петров',
      email: 'ivan@example.test',
      avatarUrl: undefined,
    }
    session.activeAccountId = 'acc-1'
    session.activeCompanyId = 'comp-a'
    session.activeRoleId = 'role-admin'
    session.sessionEpoch = 1
    session.ensureAssertion = vi.fn(async () => 'test-assertion-token')
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    queryClient.clear()
  })

  function mountCenter(router: Awaited<ReturnType<typeof makeRouter>>, show = true) {
    return mount(wrap(NotificationCenter, { show }), {
      attachTo: document.body,
      global: {
        plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
        provide: provideTheme(),
        stubs: {
          ChannelMatrix: defineComponent(() => () => h('div', { class: 'channel-matrix-stub' }, 'Настройки')),
        },
      },
    })
  }

  function mountHeaderWithCenter(router: Awaited<ReturnType<typeof makeRouter>>, unread = 5) {
    const shell = useShellStore()
    shell.bootstrap = makeBootstrap({ unread })
    return mount(wrap(ShellHeader, { ready: true }), {
      attachTo: document.body,
      global: {
        plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
        provide: {
          ...provideTheme(),
          'flexcrm:notification-center': NotificationCenter,
        },
        stubs: {
          ShellUserMenu: true,
          ChannelMatrix: defineComponent(() => () => h('div', { class: 'channel-matrix-stub' })),
        },
      },
    })
  }

  it('opens via ?notifications=1, renders one unified counter in ShellHeader and NotificationCenter, and clears notification-settings on close', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({
      items: [
        makeAvailableItem({ id: N1, read_at: null }),
        makeAvailableItem({ id: N2, category: 'task.assigned', urgency: 'ambient_digest', read_at: null, taskId: TASK_2 }),
      ],
      next_cursor: null,
      unread_count: 2,
      partial: false,
    }))

    const router = await makeRouter('/work/tasks?notifications=1&notification-settings=1&view=list')
    const wrapper = mountHeaderWithCenter(router, 7)
    await waitTick()

    const bell = wrapper.get('[data-notification-bell]')
    expect(bell.attributes('aria-expanded')).toBe('true')
    await router.replace({ query: { notifications: '1', view: 'list' } })
    await waitTick()

    expect(wrapper.get('.fx-header__bell-badge').text()).toContain('2')
    expect(wrapper.text()).toContain('2 новых')

    await wrapper.get('[data-drawer-close]').trigger('click')
    await waitTick()

    expect(router.currentRoute.value.query.notifications).toBeUndefined()
    expect(router.currentRoute.value.query['notification-settings']).toBeUndefined()
    expect(router.currentRoute.value.query.view).toBe('list')
    expect(bell.attributes('aria-expanded')).toBe('false')
    wrapper.unmount()
  })

  it('renders day groups with collapsible toggle and distinguishes read, unread, action-required and mandatory states', async () => {
    const now = new Date()
    const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1, 12, 0, 0)
    const older = new Date(now.getFullYear() - 1, 4, 10, 9, 30, 0)

    fetchMock.mockResolvedValueOnce(jsonResponse({
      items: [
        makeAvailableItem({ id: N1, category: 'task.review', urgency: 'direct_action', read_at: null, created_at: now.toISOString() }),
        makeAvailableItem({ id: N2, category: 'task.assigned', urgency: 'ambient_digest', is_mandatory_immediate: true, read_at: now.toISOString(), created_at: yesterday.toISOString(), taskId: TASK_2 }),
        makeNeutralItem({ id: N_REVOKED, read_at: null, created_at: older.toISOString() }),
      ],
      next_cursor: null,
      unread_count: 2,
      partial: false,
    }))

    const router = await makeRouter('/work/tasks?notifications=1')
    const wrapper = mountCenter(router)
    await waitTick()

    const groups = wrapper.findAll('.notification-center__group')
    expect(groups).toHaveLength(3)
    expect(groups[0]!.text()).toContain('Сегодня')
    expect(groups[1]!.text()).toContain('Вчера')
    expect(groups[2]!.text()).toContain(String(now.getFullYear() - 1))

    const n1 = wrapper.get(`[data-notification-id="${N1}"]`)
    expect(n1.attributes('data-read')).toBe('false')
    expect(n1.text()).toContain('Требует решения')
    expect(n1.text()).toContain('Непрочитано')

    const n2 = wrapper.get(`[data-notification-id="${N2}"]`)
    expect(n2.attributes('data-read')).toBe('true')
    expect(n2.text()).toContain('Обязательно')
    expect(n2.text()).toContain('Прочитано')

    // Revoked neutral item leaks no title, category or actions
    const revoked = wrapper.get(`[data-notification-id="${N_REVOKED}"]`)
    expect(revoked.attributes('data-status')).toBe('neutral')
    expect(revoked.text()).toContain('Источник уведомления недоступен')
    expect(revoked.findAll('button')).toHaveLength(0)

    // Collapse and expand "Сегодня" group
    const toggle = groups[0]!.get('.notification-center__group-toggle')
    expect(toggle.attributes('aria-expanded')).toBe('true')
    await toggle.trigger('click')
    expect(toggle.attributes('aria-expanded')).toBe('false')
    expect(wrapper.find(`[data-notification-id="${N1}"]`).exists()).toBe(false)
    await toggle.trigger('click')
    expect(toggle.attributes('aria-expanded')).toBe('true')
    expect(wrapper.find(`[data-notification-id="${N1}"]`).exists()).toBe(true)

    wrapper.unmount()
  })

  it('opens a task panel from a notification, hides drawer while open, then restores scroll position and focus on return', async () => {
    const item = makeAvailableItem({ id: N1, category: 'task.review', urgency: 'direct_action', read_at: null, taskId: TASK_1 })
    fetchMock.mockImplementation(async (url: string) => {
      const path = new URL(url).pathname
      if (path === `/api/v1/notifications/${N1}/open`) return jsonResponse(item)
      if (path === '/api/v1/notifications') {
        return jsonResponse({ items: [item], next_cursor: null, unread_count: 1, partial: false })
      }
      return jsonResponse({}, 404)
    })

    const router = await makeRouter('/work/tasks?notifications=1')
    const wrapper = mountCenter(router)
    await waitTick()

    const scrollEl = wrapper.get('.notification-center__scroll').element as HTMLElement
    scrollEl.scrollTop = 180

    await wrapper.get(`[data-notification-id="${N1}"] [data-notification-open]`).trigger('click')
    await waitTick()

    const panels = usePanelStackStore()
    expect(panels.stack).toEqual([{ kind: 'task', id: TASK_1 }])
    expect(wrapper.find('.drawer-stub').exists()).toBe(false)

    // Return from task panel
    await router.replace({ path: '/work/tasks', query: { notifications: '1' } })
    await waitTick()

    expect(wrapper.find('.drawer-stub').exists()).toBe(true)
    const restoredScrollEl = wrapper.get('.notification-center__scroll').element as HTMLElement
    expect(restoredScrollEl.scrollTop).toBe(180)
    expect(document.activeElement).toBe(
      wrapper.get(`[data-notification-id="${N1}"] [data-notification-open]`).element,
    )
    wrapper.unmount()
  })

  it('marks a single notification read and syncs one counter with ShellHeader', async () => {
    let unread = 2
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      const path = new URL(url).pathname
      if (path === `/api/v1/notifications/${N1}/read` && init?.method === 'POST') {
        unread = 1
        return jsonResponse({ updated: 1 })
      }
      if (path === '/api/v1/notifications') {
        return jsonResponse({
          items: [
            makeAvailableItem({ id: N1, read_at: unread === 1 ? new Date().toISOString() : null }),
            makeAvailableItem({ id: N2, read_at: null, taskId: TASK_2 }),
          ],
          next_cursor: null,
          unread_count: unread,
          partial: false,
        })
      }
      return jsonResponse({}, 404)
    })

    const router = await makeRouter('/work/tasks?notifications=1')
    const wrapper = mountHeaderWithCenter(router, 5)
    await waitTick()

    expect(wrapper.get('.fx-header__bell-badge').text()).toContain('2')
    expect(wrapper.text()).toContain('2 новых')

    await wrapper.get(`[data-notification-id="${N1}"] button[aria-label="Отметить прочитанным"]`).trigger('click')
    await waitTick()

    expect(wrapper.get('.fx-header__bell-badge').text()).toContain('1')
    expect(wrapper.text()).toContain('1 новых')
    expect(wrapper.get(`[data-notification-id="${N1}"]`).attributes('data-read')).toBe('true')
    wrapper.unmount()
  })

  it('marks all notifications read and handles 503 failure on read-all without clearing unread counter', async () => {
    let failReadAll = true
    let unread = 2
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      const path = new URL(url).pathname
      if (path === '/api/v1/notifications/read-all' && init?.method === 'POST') {
        if (failReadAll) return jsonResponse({ code: 'unavailable' }, 503)
        unread = 0
        return jsonResponse({ updated: 2 })
      }
      if (path === '/api/v1/notifications') {
        return jsonResponse({
          items: [
            makeAvailableItem({ id: N1, read_at: unread === 0 ? new Date().toISOString() : null }),
            makeAvailableItem({ id: N2, read_at: unread === 0 ? new Date().toISOString() : null, taskId: TASK_2 }),
          ],
          next_cursor: null,
          unread_count: unread,
          partial: false,
        })
      }
      return jsonResponse({}, 404)
    })

    const router = await makeRouter('/work/tasks?notifications=1')
    const wrapper = mountHeaderWithCenter(router, 2)
    await waitTick()

    const readAllBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Прочитать все'))!
    await readAllBtn.trigger('click')
    await waitTick()

    expect(wrapper.text()).toContain('Не удалось выполнить действие. Повторите попытку.')
    expect(wrapper.get('.fx-header__bell-badge').text()).toContain('2')

    failReadAll = false
    await readAllBtn.trigger('click')
    await waitTick()

    expect(wrapper.find('.fx-header__bell-badge').exists()).toBe(false)
    expect(wrapper.text()).toContain('0 новых')
    expect(wrapper.findAll('button').some((btn) => btn.text().includes('Прочитать все'))).toBe(false)
    wrapper.unmount()
  })

  it('switches filters (all / unread / decisions / source) and does not leak filtered unread_count into ShellHeader', async () => {
    const requestedUrls: string[] = []
    fetchMock.mockImplementation(async (url: string) => {
      requestedUrls.push(url)
      const parsed = new URL(url)
      const unreadOnly = parsed.searchParams.get('unread_only') === 'true'
      const source = parsed.searchParams.get('source')
      if (unreadOnly) {
        return jsonResponse({
          items: [makeAvailableItem({ id: N1, urgency: 'direct_action', read_at: null })],
          next_cursor: null,
          unread_count: 1,
          partial: false,
        })
      }
      if (source === 'tasks') {
        return jsonResponse({
          items: [makeAvailableItem({ id: N1, urgency: 'direct_action', read_at: null })],
          next_cursor: null,
          unread_count: 1,
          partial: false,
        })
      }
      return jsonResponse({
        items: [
          makeAvailableItem({ id: N1, urgency: 'direct_action', read_at: null }),
          makeAvailableItem({ id: N2, category: 'task.assigned', urgency: 'ambient_digest', read_at: new Date().toISOString(), taskId: TASK_2 }),
        ],
        next_cursor: null,
        unread_count: 4,
        partial: false,
      })
    })

    const router = await makeRouter('/work/tasks?notifications=1')
    const wrapper = mountHeaderWithCenter(router, 4)
    await waitTick()

    expect(wrapper.get('.fx-header__bell-badge').text()).toContain('4')
    expect(wrapper.findAll('[data-notification-id]')).toHaveLength(2)

    // Filter to decisions (client-side direct_action filter)
    const decisionsBtn = wrapper.findAll('button').find((btn) => btn.text() === 'Решения')!
    await decisionsBtn.trigger('click')
    await waitTick()
    expect(decisionsBtn.attributes('aria-pressed')).toBe('true')
    expect(wrapper.findAll('[data-notification-id]')).toHaveLength(1)

    // Filter to unread (server-side unread_only=true)
    const unreadBtn = wrapper.findAll('button').find((btn) => btn.text() === 'Непрочитанные')!
    await unreadBtn.trigger('click')
    await waitTick()
    expect(unreadBtn.attributes('aria-pressed')).toBe('true')
    expect(requestedUrls.some((url) => url.includes('unread_only=true'))).toBe(true)

    // Back to all, then filter by source=tasks -> bell badge stays at global unread=4
    const allBtn = wrapper.findAll('button').find((btn) => btn.text() === 'Все')!
    await allBtn.trigger('click')
    await waitTick()
    expect(wrapper.get('.fx-header__bell-badge').text()).toContain('4')

    const sourceSelect = wrapper.findAll('select')[0]!
    await sourceSelect.setValue('tasks')
    await waitTick()
    expect(requestedUrls.some((url) => url.includes('source=tasks'))).toBe(true)
    expect(wrapper.text()).toContain('1 новых')
    expect(wrapper.get('.fx-header__bell-badge').text()).toContain('4')
    wrapper.unmount()
  })

  it('C13-01 refreshes the global bell after filtered read and read-all', async () => {
    const unread = new Set([N1, N2, N3])
    fetchMock.mockImplementation(async (url: string) => {
      const { pathname, searchParams } = new URL(url)
      if (pathname.endsWith('/read')) return jsonResponse({ updated: Number(unread.delete(N1)) })
      if (pathname.endsWith('/read-all')) {
        const updated = unread.size
        unread.clear()
        return jsonResponse({ updated })
      }
      const ids = searchParams.has('category') ? [N1, N2] : [N1, N2, N3]
      return jsonResponse({
        items: ids.map(id => makeAvailableItem({ id, read_at: unread.has(id) ? null : new Date().toISOString() })),
        unread_count: ids.filter(id => unread.has(id)).length, next_cursor: null, partial: false,
      })
    })
    const wrapper = mountHeaderWithCenter(await makeRouter())
    await waitTick()
    await wrapper.findAll('select')[1]!.setValue('task.review')
    await waitTick()
    expect(wrapper.get('.fx-header__bell-badge').text()).toBe('3')
    await wrapper.get(`[data-notification-id="${N1}"] [aria-label="Отметить прочитанным"]`).trigger('click')
    await waitTick()
    expect(wrapper.get('.fx-header__bell-badge').text()).toBe('2')
    expect(wrapper.get('.notification-center__summary strong').text()).toContain('1')
    await wrapper.findAll('button').find(button => button.text() === 'Прочитать все')!.trigger('click')
    await waitTick()
    expect(wrapper.find('.fx-header__bell-badge').exists()).toBe(false)
    expect(wrapper.findAll('[data-read="true"]')).toHaveLength(2)
    wrapper.unmount()
  })

  it('C13-02 reconciles two screens on focus, including an idempotent read and a closed drawer', async () => {
    vi.stubGlobal('BroadcastChannel', undefined)
    let unread = 2
    fetchMock.mockImplementation(async (url: string) => {
      if (url.endsWith('/read')) {
        const updated = unread === 2 ? 1 : 0
        unread -= updated
        return jsonResponse({ updated })
      }
      return jsonResponse({
        items: [makeAvailableItem({ read_at: unread === 2 ? null : new Date().toISOString() })],
        unread_count: unread, next_cursor: null, partial: false,
      })
    })
    const first = mountHeaderWithCenter(await makeRouter())
    const second = mountHeaderWithCenter(await makeRouter())
    const closed = mountHeaderWithCenter(await makeRouter('/work/tasks'), 2)
    await waitTick()
    for (const screen of [first, second]) {
      await screen.get('[aria-label="Отметить прочитанным"]').trigger('click')
      await waitTick()
      expect(screen.get('.fx-header__bell-badge').text()).toBe('1')
    }
    window.dispatchEvent(new Event('focus'))
    await waitTick()
    expect(closed.get('.fx-header__bell-badge').text()).toBe('1')
    expect(closed.find('.drawer-stub').exists()).toBe(false)
    unread = 0
    document.dispatchEvent(new Event('visibilitychange'))
    await waitTick()
    for (const screen of [first, second, closed]) {
      expect(screen.find('.fx-header__bell-badge').exists()).toBe(false)
      screen.unmount()
    }
  })

  it('C13-03 resolves the specific review attempt on focus and remount independently of read state', async () => {
    let decided = false
    const row = makeAvailableItem({ review: { version: 2, attemptNo: 1 } })
    fetchMock.mockImplementation(async () => jsonResponse({
      items: [row], unread_count: 1, next_cursor: null, partial: false,
    }))
    apiCallMock.mockImplementation(async (operation: string) => {
      if (operation === 'tasks.task.get') {
        return { data: { id: TASK_1, version: decided ? 3 : 2, actions: decided ? [] : ['accept'] } }
      }
      return { items: [{ attemptNo: 1, reviewState: decided ? 'accepted' : 'pending' }] }
    })
    const first = mountCenter(await makeRouter())
    await waitTick()
    expect(first.text()).toContain('Требует решения')
    decided = true
    window.dispatchEvent(new Event('focus'))
    await waitTick()
    const second = mountCenter(await makeRouter())
    await waitTick()
    for (const screen of [first, second]) {
      const item = screen.get('[data-notification-id]')
      expect(item.text()).toContain('Выполнено')
      expect(item.text()).toContain('Непрочитано')
      expect(item.text()).not.toContain('Принять')
      await screen.findAll('button').find(button => button.text() === 'Решения')!.trigger('click')
      expect(screen.find('[data-notification-id]').exists()).toBe(false)
      screen.unmount()
    }
  })

  it('shows empty state when filter yields no notifications', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({
      items: [],
      next_cursor: null,
      unread_count: 0,
      partial: false,
    }))

    const router = await makeRouter('/work/tasks?notifications=1')
    const wrapper = mountCenter(router)
    await waitTick()

    expect(wrapper.text()).toContain('Нет уведомлений по этому фильтру')
    wrapper.unmount()
  })

  it('shows local retry on 503 load/refresh failure and neutralizes stale rows on refresh error', async () => {
    let phase = 0
    fetchMock.mockImplementation(async () => {
      phase++
      if (phase === 1) return jsonResponse({ code: 'down' }, 503)
      if (phase === 2) {
        return jsonResponse({
          items: [makeAvailableItem({ id: N1, read_at: null })],
          next_cursor: null,
          unread_count: 1,
          partial: true,
        })
      }
      return jsonResponse({ code: 'down' }, 503)
    })

    const router = await makeRouter('/work/tasks?notifications=1')
    const wrapper = mountCenter(router)
    await waitTick()

    expect(wrapper.get('[role="alert"]').text()).toContain('Не удалось загрузить уведомления')
    await wrapper.get('[role="alert"] button').trigger('click')
    await waitTick()

    expect(wrapper.find('[data-notification-id="' + N1 + '"]').exists()).toBe(true)
    expect(wrapper.get(`[data-notification-id="${N1}"]`).attributes('data-status')).toBe('available')

    // Trigger refresh in-place via retry on partial state -> neutralizes rows & keeps alert
    await wrapper.get('[role="alert"] button').trigger('click')
    await waitTick()
    expect(wrapper.get('[role="alert"]').text()).toContain('Не удалось обновить список')
    expect(wrapper.get(`[data-notification-id="${N1}"]`).attributes('data-status')).toBe('neutral')
    wrapper.unmount()
  })

  it('fails closed on 403 list error: clears rows, resets badge to 0 and shows access denied alert', async () => {
    let forbidden = false
    fetchMock.mockImplementation(async () => {
      if (forbidden) return jsonResponse({ code: 'forbidden' }, 403)
      return jsonResponse({
        items: [makeAvailableItem({ id: N1, read_at: null })],
        next_cursor: null,
        unread_count: 3,
        partial: false,
      })
    })

    const router = await makeRouter('/work/tasks?notifications=1')
    const wrapper = mountHeaderWithCenter(router, 3)
    await waitTick()

    expect(wrapper.get('.fx-header__bell-badge').text()).toContain('3')
    expect(wrapper.find(`[data-notification-id="${N1}"]`).exists()).toBe(true)

    forbidden = true
    await wrapper.findAll('button').find((btn) => btn.text() === 'Непрочитанные')!.trigger('click')
    await waitTick()

    expect(wrapper.find(`[data-notification-id="${N1}"]`).exists()).toBe(false)
    expect(wrapper.find('.fx-header__bell-badge').exists()).toBe(false)
    expect(wrapper.get('[role="alert"]').text()).toContain('Нет доступа к уведомлениям.')
    wrapper.unmount()
  })

  it('shows permission notice when read returns 403 while view still succeeds, and hides data if view also returns 403', async () => {
    let viewForbidden = false
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      const path = new URL(url).pathname
      if (path.endsWith('/read') && init?.method === 'POST') return jsonResponse({ code: 'forbidden' }, 403)
      if (path === '/api/v1/notifications') {
        if (viewForbidden) return jsonResponse({ code: 'forbidden' }, 403)
        return jsonResponse({
          items: [makeAvailableItem({ id: N1, read_at: null })],
          next_cursor: null,
          unread_count: 1,
          partial: false,
        })
      }
      return jsonResponse({}, 404)
    })

    const router = await makeRouter('/work/tasks?notifications=1')
    const wrapper = mountCenter(router)
    await waitTick()

    await wrapper.get(`[data-notification-id="${N1}"] button[aria-label="Отметить прочитанным"]`).trigger('click')
    await waitTick()
    expect(wrapper.text()).toContain('Нет права отмечать уведомления прочитанными.')
    expect(wrapper.find(`[data-notification-id="${N1}"]`).exists()).toBe(true)

    viewForbidden = true
    await wrapper.get(`[data-notification-id="${N1}"] button[aria-label="Отметить прочитанным"]`).trigger('click')
    await waitTick()
    expect(wrapper.find(`[data-notification-id="${N1}"]`).exists()).toBe(false)
    expect(wrapper.get('[role="alert"]').text()).toContain('Нет доступа к уведомлениям.')
    wrapper.unmount()
  })

  it('accepts a review quick action once, marks it completed and prevents repeat accept', async () => {
    const review = { version: 2, attemptNo: 1 }
    const reviewItem = makeAvailableItem({
      id: N1,
      category: 'task.review',
      urgency: 'direct_action',
      read_at: null,
      taskId: TASK_1,
      review,
    })
    let acceptedOnServer = false
    apiCallMock.mockImplementation(async (operation: string) => {
      if (operation === 'tasks.task.get') {
        return { data: { id: TASK_1, version: 2, actions: acceptedOnServer ? [] : ['accept'] } }
      }
      if (operation === 'tasks.task.result_attempts') {
        return { items: [{ attemptNo: 1, reviewState: acceptedOnServer ? 'accepted' : 'pending' }] }
      }
      if (operation === 'tasks.task.accept') {
        acceptedOnServer = true
        return { data: { id: TASK_1, attemptNo: 1, reviewState: 'accepted' } }
      }
      throw new ApiError('unexpected', { status: 400, errorCode: 'bad_request' })
    })
    fetchMock.mockImplementation(async (url: string) => {
      const path = new URL(url).pathname
      if (path === `/api/v1/notifications/${N1}/open`) return jsonResponse(reviewItem)
      return jsonResponse({ items: [reviewItem], next_cursor: null, unread_count: 1, partial: false })
    })

    const router = await makeRouter('/work/tasks?notifications=1')
    const wrapper = mountCenter(router)
    await waitTick()

    const acceptBtn = wrapper.findAll(`[data-notification-id="${N1}"] button`).find((btn) => btn.text() === 'Принять')!
    expect(acceptBtn).toBeDefined()
    await acceptBtn.trigger('click')
    await waitTick()

    expect(apiCallMock).toHaveBeenCalledWith(
      'tasks.task.accept',
      { id: TASK_1, version: 2, attemptNo: 1 },
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
      expect.any(AbortSignal),
    )
    expect(wrapper.text()).toContain('Задача принята.')
    const row = wrapper.get(`[data-notification-id="${N1}"]`)
    expect(row.attributes('data-completed')).toBe('true')
    expect(row.text()).toContain('Выполнено')
    expect(row.findAll('button').some((btn) => btn.text() === 'Принять')).toBe(false)
    wrapper.unmount()
  })

  it('isolates data by queryScope and drops late responses from previous company', async () => {
    let resolveOld: ((value: Response) => void) | null = null
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      const headers = init?.headers as Headers
      const company = headers?.get('FlexCrm-Company-Id')
      if (company === 'comp-a') {
        return await new Promise<Response>((resolve) => {
          resolveOld = resolve
        })
      }
      return jsonResponse({
        items: [makeAvailableItem({ id: N3, read_at: null, taskId: TASK_2 })],
        next_cursor: null,
        unread_count: 1,
        partial: false,
      })
    })

    const router = await makeRouter('/work/tasks?notifications=1')
    const session = useSessionStore()
    const wrapper = mountCenter(router)
    await nextTick()

    expect(resolveOld).not.toBeNull()
    const emitted = wrapper.emitted('unread') ?? []
    expect(emitted).toHaveLength(0)

    // Switch company while old request is in flight
    session.activeCompanyId = 'comp-b'
    await waitTick()

    // Old request finally resolves with stale company A item
    resolveOld!(jsonResponse({
      items: [makeAvailableItem({ id: N1, read_at: null, taskId: TASK_1 })],
      next_cursor: null,
      unread_count: 9,
      partial: false,
    }))
    await waitTick()

    expect(wrapper.find(`[data-notification-id="${N1}"]`).exists()).toBe(false)
    const unreadEvents = wrapper.emitted('unread') ?? []
    expect(unreadEvents.every(([count]) => count === 0)).toBe(true)
    wrapper.unmount()
  })

  it('rolls back suspended state if panels.open does not open the task panel', async () => {
    const item = makeAvailableItem({ id: N1, read_at: null, taskId: TASK_1 })
    fetchMock.mockImplementation(async (url: string) => {
      const path = new URL(url).pathname
      if (path === `/api/v1/notifications/${N1}/open`) return jsonResponse(item)
      return jsonResponse({ items: [item], next_cursor: null, unread_count: 1, partial: false })
    })

    const router = await makeRouter('/work/tasks?notifications=1')
    const wrapper = mountCenter(router)
    const panels = usePanelStackStore()
    vi.spyOn(panels, 'open').mockResolvedValueOnce(undefined as never)
    await waitTick()

    await wrapper.get(`[data-notification-id="${N1}"] [data-notification-open]`).trigger('click')
    await waitTick()

    expect(wrapper.find('.drawer-stub').exists()).toBe(true)
    wrapper.unmount()
  })
})
