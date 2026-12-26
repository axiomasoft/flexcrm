import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { defineComponent, h, nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ShellGlobalSearch from '~/components/layout/ShellGlobalSearch.vue'
import NotificationCenter from '~/features/notifications/NotificationCenter.vue'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'
import { useSessionStore } from '~/stores/session.store'
import {
  registerScopedSearchProvider,
  registerSearchTargetVerifier,
  useShellStore,
  type ScopedSearchQuery,
  type ScopedSearchResponse,
} from '~/stores/shell.store'

const ACCOUNT_A = '019a0000-0000-7000-8000-000000000001'
const COMPANY_A = '019a0000-0000-7000-8000-0000000000a1'
const COMPANY_B = '019a0000-0000-7000-8000-0000000000b1'
const USER_1 = '019a0000-0000-7000-8000-0000000000f1'
const NOTIF_1 = '019a0000-0000-7000-8000-000000000101'
const NOTIF_2 = '019a0000-0000-7000-8000-000000000102'
const TASK_1 = '019a0000-0000-7000-8000-000000000201'

function makeBootstrap(opts?: { companyId?: string; companyName?: string; roleId?: string; roleEpoch?: number }): ShellBootstrap {
  const companyId = opts?.companyId ?? COMPANY_A
  const roleId = opts?.roleId ?? 'role-accountant'
  return {
    schema_version: 'ui-bootstrap/v1',
    tenant: {
      account_id: ACCOUNT_A,
      slug: 'alpha',
      display_name: opts?.companyName ?? 'Альфа ООО',
      subdomain_host: 'alpha.flexcrm.local',
    },
    context: {
      company_id: companyId,
      company_name: opts?.companyName ?? 'Альфа ООО',
      companies: [
        { company_id: COMPANY_A, name: 'Альфа ООО' },
        { company_id: COMPANY_B, name: 'Бета ООО' },
      ],
      active_role_id: roleId,
      active_role_name: 'Бухгалтер',
      switchable_roles: [{ role_id: roleId, code: 'accountant', name: 'Бухгалтер' }],
      ui_capabilities_hash: 'hash-c37b',
      role_epoch: opts?.roleEpoch ?? 4,
    },
    navigation: {
      default_route: '/sales',
      sidebar: [
        {
          id: 'sales',
          type: 'item',
          title: 'Сделки',
          icon: 'briefcase',
          route: '/sales',
        },
        {
          id: 'aifina',
          type: 'item',
          title: 'Бухгалтерия',
          icon: 'file-text',
          route: '/vertical/aifina',
        },
      ],
    },
    topbar_actions: {
      global_search_enabled: true,
      notifications_unread: 3,
    },
  }
}

function seedSession() {
  const session = useSessionStore()
  const shell = useShellStore()
  session.identity = {
    id: USER_1,
    email: 'acc@flexcrm.local',
    fullName: 'Бухгалтер',
    avatarUrl: null,
    locale: 'ru-RU',
    timezone: 'Europe/Moscow',
  }
  session.activeAccountId = ACCOUNT_A
  session.activeCompanyId = COMPANY_A
  session.activeRoleId = 'role-accountant'
  session.sessionEpoch = 4
  session.hydrated = true
  session.recordAdmissionMetadata({
    policyEpoch: 7,
    grantEpoch: 1,
    mappingVersion: 3,
    clientGeneration: 1,
    expiresAt: Date.now() + 60_000,
  })
  shell.bootstrap = makeBootstrap()
  shell.setCurrentPath('/sales')
  return { session, shell }
}

async function mountSearch() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: { render: () => h('div') } }],
  })
  await router.push('/sales')
  const Wrapper = defineComponent({
    setup() {
      return () => h(NConfigProvider, null, () => h(NMessageProvider, null, () => h(ShellGlobalSearch)))
    },
  })
  const wrapper = mount(Wrapper, {
    attachTo: document.body,
    global: { plugins: [router] },
  })
  return { wrapper, router }
}

function createStorageMock() {
  const map = new Map<string, string>()
  return {
    get length() {
      return map.size
    },
    key: (idx: number) => Array.from(map.keys())[idx] ?? null,
    getItem: (key: string) => map.get(key) ?? null,
    setItem: (key: string, value: string) => {
      map.set(key, value)
    },
    removeItem: (key: string) => {
      map.delete(key)
    },
    clear: () => {
      map.clear()
    },
  }
}

describe('C37b: search and notification target revalidation, stale query/cursor fences (Z282, Z283)', () => {
  const mounted: ReturnType<typeof mount>[] = []

  beforeEach(() => {
    vi.stubGlobal('localStorage', createStorageMock())
    vi.stubGlobal('sessionStorage', createStorageMock())
    setActivePinia(createPinia())
    registerScopedSearchProvider(null)
    registerSearchTargetVerifier(null)
    setApiRuntime({ api: createMockTransport(), config: DEFAULT_RUNTIME_CONFIG })
  })

  afterEach(() => {
    for (const w of mounted.splice(0)) w.unmount()
    registerScopedSearchProvider(null)
    registerSearchTargetVerifier(null)
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
    document.body.innerHTML = ''
  })

  it('Z283: discards delayed "Кедр" response after "Порт" and after role/company/p8 change; filters F1 commands and focuses fresh row after p9', async () => {
    const { session, shell } = seedSession()
    const pendingByQuery = new Map<string, { req: ScopedSearchQuery; resolve: (r: ScopedSearchResponse) => void }>()

    registerScopedSearchProvider((req) => new Promise<ScopedSearchResponse>((resolve) => {
      pendingByQuery.set(req.query, { req, resolve })
    }))

    const { wrapper } = await mountSearch()
    mounted.push(wrapper)
    const searchComp = wrapper.findComponent(ShellGlobalSearch)
    shell.setGlobalSearchOpen(true)
    await nextTick()

    // Type "Кедр" (delayed).
    const input = wrapper.findComponent({ name: 'Input' })
    expect(input.exists()).toBe(true)
    input.vm.$emit('update:value', 'Кедр')
    await nextTick()
    const kedr = pendingByQuery.get('Кедр')
    expect(kedr).toBeDefined()

    // Type "Порт" before "Кедр" resolves.
    input.vm.$emit('update:value', 'Порт')
    await nextTick()
    const port = pendingByQuery.get('Порт')
    expect(port).toBeDefined()

    const focusSpy = vi.spyOn(HTMLElement.prototype, 'focus')
    // Resolve "Порт" with one allowed hit and one forbidden F1 command.
    port!.resolve({
      items: [
        { key: 'port-1', kind: 'section', title: 'Порт ООО', context: 'Сделки', route: '/sales?deal=port-1', icon: 'briefcase' },
        { key: 'cmd-1', kind: 'page', title: 'Создать поступление', context: 'new_receipt', route: '/vertical/aifina/new_receipt', icon: 'plus' },
      ],
      totalCount: 1,
      nextCursor: 'cursor-p2',
      scopeKey: port!.req.scopeKey,
      generation: port!.req.generation,
      policyEpoch: port!.req.policyEpoch,
    })
    await flushPromises()
    await nextTick()

    expect(document.body.textContent).toContain('Порт ООО')
    expect(document.body.textContent).not.toContain('new_receipt')
    expect(document.body.textContent).not.toContain('Создать поступление')
    expect(document.body.querySelector('[data-testid="search-result-count"]')?.textContent?.trim()).toBe('1')
    const hitEl = document.body.querySelector<HTMLElement>('[data-search-hit-key="port-1"]')
    expect(hitEl).not.toBeNull()
    expect(hitEl?.getAttribute('aria-selected')).toBe('true')
    expect(focusSpy.mock.instances).toContain(hitEl)
    focusSpy.mockRestore()

    // Delayed "Кедр" resolves now -> MUST NOT overwrite "Порт" or counter!
    kedr!.resolve({
      items: [
        { key: 'kedr-1', kind: 'section', title: 'Кедр ЗАО (старое)', context: 'Сделки', route: '/sales?deal=kedr-1', icon: 'briefcase' },
      ],
      totalCount: 99,
      nextCursor: 'cursor-kedr-old',
      scopeKey: kedr!.req.scopeKey,
      generation: kedr!.req.generation,
      policyEpoch: kedr!.req.policyEpoch,
    })
    await flushPromises()
    await nextTick()
    expect(document.body.textContent).toContain('Порт ООО')
    expect(document.body.textContent).not.toContain('Кедр ЗАО')
    expect(document.body.querySelector('[data-testid="search-result-count"]')?.textContent?.trim()).toBe('1')

    // Replay same cursor -> rejected as stale_cursor.
    const vm = searchComp.vm as unknown as {
      runScopedSearch: (opts?: { append?: boolean; cursor?: string | null }) => Promise<void>
      remoteStatus: string
      remoteCursor: string | null
    }
    const p2Promise = vm.runScopedSearch({ append: true, cursor: 'cursor-p2' })
    await nextTick()
    const p2Req = [...pendingByQuery.values()].at(-1)!
    p2Req.resolve({
      items: [
        { key: 'port-2', kind: 'section', title: 'Порт 2', context: 'Сделки', route: '/sales?deal=port-2', icon: 'briefcase' },
      ],
      totalCount: 2,
      nextCursor: 'cursor-p2', // repeated cursor!
      scopeKey: p2Req.req.scopeKey,
      generation: p2Req.req.generation,
      policyEpoch: p2Req.req.policyEpoch,
    })
    await p2Promise
    await flushPromises()
    expect(vm.remoteCursor).toBeNull()
    await vm.runScopedSearch({ append: true, cursor: 'cursor-p2' })
    expect(vm.remoteStatus).toBe('stale_cursor')

    // Switch role/company & policyEpoch p7 -> p8 -> closes search and clears hints/count!
    session.activeCompanyId = COMPANY_B
    session.activeRoleId = 'role-viewer'
    session.policyEpoch = 8
    session.invalidateContext()
    await nextTick()
    expect(shell.globalSearchOpen).toBe(false)
    expect(document.body.textContent).not.toContain('Порт ООО')
    expect(document.body.textContent).not.toContain('Кедр ЗАО')
  })

  it('Z283: revalidates search hit before navigation and denies stale/revoked target without route push', async () => {
    const { shell } = seedSession()
    const { wrapper, router } = await mountSearch()
    mounted.push(wrapper)
    const pushSpy = vi.spyOn(router, 'push')

    const verifier = vi.fn().mockResolvedValueOnce('deny').mockResolvedValueOnce('allow')
    registerSearchTargetVerifier(verifier)

    const searchComp = wrapper.findComponent(ShellGlobalSearch)
    shell.setGlobalSearchOpen(true)
    await nextTick()

    const hit = {
      key: 'sec:aifina',
      kind: 'section' as const,
      title: 'Бухгалтерия',
      context: 'Раздел',
      route: '/vertical/aifina',
      icon: 'file-text',
      searchText: 'бухгалтерия',
    }
    const vm = searchComp.vm as unknown as {
      openHit: (h: typeof hit) => Promise<void>
      remoteStatus: string
      remoteNotice: string
    }

    await vm.openHit(hit)
    expect(verifier).toHaveBeenCalledTimes(1)
    expect(pushSpy).not.toHaveBeenCalled()
    expect(vm.remoteStatus).toBe('denied')
    expect(vm.remoteNotice).toContain('отозван')

    await vm.openHit(hit)
    expect(verifier).toHaveBeenCalledTimes(2)
    expect(pushSpy).toHaveBeenCalledWith('/vertical/aifina')
  })

  it('Z282/Z283: shell.store fails closed when protectedViewHidden or expired and blocks stale lastRouteBySection', () => {
    const { session, shell } = seedSession()
    shell.setCurrentPath('/vertical/aifina')
    const aifinaEntry = { id: 'aifina', type: 'item' as const, title: 'Бухгалтерия', route: '/vertical/aifina' }
    expect(shell.resolveSectionTarget(aifinaEntry)).toBe('/vertical/aifina')

    // Hide protected view -> all nav getters return empty/null and resolveSectionTarget returns /login.
    session.suspendProtectedView('visibility_hidden')
    expect(shell.sidebarEntries).toEqual([])
    expect(shell.activeMatch).toBeNull()
    expect(shell.activeTopMenu).toEqual([])
    expect(shell.activeBreadcrumbs).toEqual([])
    expect(shell.resolveSectionTarget(aifinaEntry)).toBe('/login')

    // Revoke section from bootstrap -> stale entry cannot redirect via lastRouteBySection.
    session.protectedViewHidden = false
    shell.bootstrap = {
      ...makeBootstrap(),
      navigation: {
        default_route: '/sales',
        sidebar: [{ id: 'sales', type: 'item', title: 'Сделки', route: '/sales' }],
      },
    }
    expect(shell.resolveSectionTarget(aifinaEntry)).toBe('/sales')
  })

  it('Z283: NotificationCenter clears projection on protectedViewHidden and blocks repeated cursor replay', async () => {
    setApiRuntime({
      api: createMockTransport(),
      config: { ...DEFAULT_RUNTIME_CONFIG, apiMode: 'live', apiBaseUrl: 'https://crm.test' },
    })
    const { session } = seedSession()
    vi.spyOn(session, 'ensureAssertion').mockResolvedValue('opaque-assertion')

    const seenUrls: string[] = []
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input)
      seenUrls.push(url)
      if (url.includes('/api/v1/notifications?')) {
        return Response.json({
          items: [
            {
              id: NOTIF_1,
              status: 'available',
              source: 'tasks',
              category: 'task.assigned',
              urgency: 'ambient_digest',
              is_mandatory_immediate: false,
              item_count: 1,
              read_at: null,
              created_at: new Date().toISOString(),
              ref: { kind: 'task', id: TASK_1 },
            },
          ],
          next_cursor: NOTIF_2,
          unread_count: 5,
          partial: false,
        })
      }
      return Response.json({}, { status: 404 })
    })

    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/:pathMatch(.*)*', component: { render: () => h('div') } }],
    })
    await router.push('/sales?notifications=1')

    const emittedUnread: number[] = []
    const Wrapper = defineComponent({
      setup() {
        return () =>
          h(NConfigProvider, null, () =>
            h(NMessageProvider, null, () =>
              h(NotificationCenter, {
                show: true,
                onUnread: (count: number) => emittedUnread.push(count),
              }),
            ),
          )
      },
    })
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    const wrapper = mount(Wrapper, {
      attachTo: document.body,
      global: { plugins: [router, [VueQueryPlugin, { queryClient }]] },
    })
    mounted.push(wrapper)
    await flushPromises()
    await nextTick()

    expect(emittedUnread.at(-1)).toBe(5)
    expect(seenUrls.some((u) => u.includes('/api/v1/notifications?'))).toBe(true)

    // Load more with next_cursor=NOTIF_2; server returns repeated cursor NOTIF_2 -> stops cursor loop.
    const loadMoreBtn = document.body.querySelector<HTMLButtonElement>('button.notification-center__next')
    expect(loadMoreBtn).not.toBeNull()
    expect(loadMoreBtn!.textContent).toContain('Загрузить ещё')
    loadMoreBtn!.click()
    await flushPromises()
    await nextTick()

    expect(seenUrls.some((u) => u.includes(`after_id=${NOTIF_2}`))).toBe(true)
    const loadMoreAfter = document.body.querySelector<HTMLButtonElement>('button.notification-center__next')
    expect(loadMoreAfter).toBeNull()

    // Suspend protected view -> unread count immediately resets to 0!
    session.suspendProtectedView('visibility_hidden')
    await nextTick()
    expect(emittedUnread.at(-1)).toBe(0)
    expect(document.body.textContent).not.toContain('5 новых')
  })
})
