import { THEME_INJECTION_KEY } from '@themeply/vue'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter, RouterLink } from 'vue-router'
import AppShell from '~/components/layout/AppShell.vue'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'
import { installedNavigation } from '~/core/navigation/verticals'
import AifinaVerticalScreen from '~/features/aifina/AifinaVerticalScreen.vue'
import {
  F1_SUPPORTED_VERSIONS,
  registerF1ServerVersions,
  type F1HostModuleShape,
  type F1ReadTransportPort,
} from '~/features/aifina/f1HostContract'
import {
  F1_ALLOWED_LIST_FALLBACK_ROUTE,
  createF1ReadActionHost,
} from '~/features/aifina/f1ReadActionReceiver'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

function installStorageMock() {
  const data = new Map<string, string>()
  const storage: Storage = {
    get length() {
      return data.size
    },
    clear: () => data.clear(),
    getItem: (k: string) => data.get(k) ?? null,
    key: (i: number) => [...data.keys()][i] ?? null,
    removeItem: (k: string) => {
      data.delete(k)
    },
    setItem: (k: string, v: string) => {
      data.set(k, String(v))
    },
  }
  Object.defineProperty(window, 'localStorage', { configurable: true, value: storage })
  Object.defineProperty(window, 'sessionStorage', { configurable: true, value: storage })
}

function createDeferred<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason?: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

function makeBootstrap(options?: {
  includeAifina?: boolean
  withQuickCreate?: boolean
  companyId?: string
  roleId?: string
  roleName?: string
  roleEpoch?: number
}): ShellBootstrap {
  const includeAifina = options?.includeAifina ?? true
  const companyId = options?.companyId ?? 'company-a'
  const roleId = options?.roleId ?? 'role-accountant'
  const roleEpoch = options?.roleEpoch ?? 1
  return {
    schema_version: 'ui-bootstrap/v1',
    tenant: {
      account_id: 'acc-1',
      slug: 'tenant-u',
      display_name: 'Tenant U',
      subdomain_host: 'app.example',
      theme_patch: null,
    },
    context: {
      company_id: companyId,
      company_name: companyId === 'company-a' ? 'Company A' : 'Company B',
      companies: [
        { company_id: 'company-a', name: 'Company A' },
        { company_id: 'company-b', name: 'Company B' },
      ],
      active_role_id: roleId,
      active_role_name: options?.roleName ?? 'Бухгалтер',
      switchable_roles: [],
      locale: 'ru-RU',
      timezone: 'Europe/Moscow',
      ui_capabilities_hash: includeAifina ? 'hash-on' : 'hash-off',
      role_epoch: roleEpoch,
    },
    navigation: {
      default_route: F1_ALLOWED_LIST_FALLBACK_ROUTE,
      sidebar: [
        {
          id: 'sales',
          type: 'item',
          section_group: 'primary',
          title: 'Продажи',
          icon: 'briefcase',
          route: F1_ALLOWED_LIST_FALLBACK_ROUTE,
        },
        ...(includeAifina
          ? [
              {
                id: 'aifina_main_nav',
                type: 'item' as const,
                section_group: 'secondary' as const,
                title: 'Бухгалтерия',
                icon: 'landmark-ledger',
                route: '/vertical/aifina',
                ...(options?.withQuickCreate
                  ? { quick_create: { title: 'Создать поступление', action: 'new_receipt' } }
                  : {}),
              },
            ]
          : []),
      ],
    },
    topbar_actions: { global_search_enabled: true, notifications_unread: 0 },
  }
}

function makeStubModule(onSignal?: (signal: AbortSignal) => void): F1HostModuleShape {
  const View = defineComponent({
    name: 'F1AccountingReadView',
    props: {
      signal: { type: Object, required: true },
    },
    setup(props) {
      onSignal?.(props.signal as AbortSignal)
      return () => h('div', { 'data-testid': 'f1-stub-read-view' }, 'Документы (чтение)')
    },
  })
  return {
    F1_SUPPORTED_VERSIONS,
    F1AccountingReadView: View,
  }
}

function mountLandingHost(options: {
  transport: F1ReadTransportPort
  includeAifina?: boolean
  withQuickCreate?: boolean
  onSignal?: (signal: AbortSignal) => void
  initialPath?: string
}) {
  installStorageMock()
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = { id: 'user-1', email: 'acc@example.test', display_name: 'Бухгалтер' } as never
  session.activeAccountId = 'acc-1'
  session.activeCompanyId = 'company-a'
  session.activeRoleId = 'role-accountant'
  session.sessionEpoch = 1
  session.contextEpoch = 1
  session.hydrated = true

  const rawBootstrap = makeBootstrap({
    includeAifina: options.includeAifina ?? true,
    withQuickCreate: options.withQuickCreate,
  })
  const shell = useShellStore()
  shell.bootstrap = {
    ...rawBootstrap,
    navigation: installedNavigation(rawBootstrap.navigation, ['aifina']),
  }
  const initialPath = options.initialPath ?? '/vertical/aifina'
  shell.setCurrentPath(initialPath)

  const readActionHost = createF1ReadActionHost()
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { render: () => h('div') } },
      { path: '/sales/deals', component: { render: () => h('div', 'deals') } },
      { path: '/vertical/aifina', component: { render: () => h('div') } },
    ],
  })

  const preference = ref('light')
  const queryClient = new QueryClient()

  const Host = defineComponent({
    setup() {
      return () =>
        h(NConfigProvider, null, {
          default: () =>
            h(NMessageProvider, null, {
              default: () =>
                h(AppShell, null, {
                  default: () =>
                    h(AifinaVerticalScreen, {
                      placementId: 'aifina_main_nav',
                      loader: () => Promise.resolve(makeStubModule(options.onSignal)),
                      transport: options.transport,
                      readActionHost,
                    }),
                }),
            }),
        })
    },
  })

  const wrapper = mount(Host, {
    attachTo: document.body,
    global: {
      plugins: [pinia, router, vaporInteropPlugin, [VueQueryPlugin, { queryClient }]],
      components: { NuxtLink: RouterLink },
      stubs: { WorkspacePanelHost: true },
      provide: {
        [THEME_INJECTION_KEY]: {
          preference,
          set: (v: string) => {
            preference.value = v
            document.documentElement.setAttribute('data-theme', v)
          },
        },
        'flexcrm:notification-center': {
          unreadCount: ref(0),
          open: ref(false),
          toggle: () => {},
          close: () => {},
        },
      },
    },
  })

  return { wrapper, session, shell, router, readActionHost }
}

function makeTransport(overrides?: Partial<F1ReadTransportPort>): F1ReadTransportPort {
  return {
    getInvoiceScreen: vi.fn(async () => ({ schema: 'aifina.ui/v2', rows: [] })),
    listInvoices: vi.fn(async () => ({ rows: [] })),
    getInvoice: vi.fn(async () => ({})),
    gridWindow: vi.fn(async () => ({ rows: [] })),
    formPreview: vi.fn(async () => ({})),
    ...overrides,
  }
}

describe('C29: aifina_main_nav landing page via C28 (Z274, Z281-Z283)', () => {
  beforeEach(() => {
    installStorageMock()
    registerF1ServerVersions(null)
    document.documentElement.setAttribute('data-theme', 'light')
  })

  afterEach(() => {
    registerF1ServerVersions(null)
    document.body.innerHTML = ''
    vi.restoreAllMocks()
  })

  it('opens single active nav item, strips quick_create command, renders breadcrumbs, empty state & no-deal prompt via C28 (Z274)', async () => {
    const transport = makeTransport()
    const { wrapper, router } = mountLandingHost({
      transport,
      includeAifina: true,
      withQuickCreate: true,
    })
    await router.push('/vertical/aifina')
    await flushPromises()

    // Single active item and data-sidebar-item attribute present for keyboard focus return.
    expect(wrapper.findAll('[aria-current="page"]')).toHaveLength(1)
    expect(wrapper.get('[data-sidebar-item="aifina_main_nav"]').attributes('aria-current')).toBe('page')

    // Zero standalone quick-create / accounting commands.
    expect(wrapper.text()).not.toContain('Создать поступление')
    expect(wrapper.text()).not.toContain('new_receipt')

    // Single host header preserved (no duplicate shell header).
    expect(wrapper.findAll('header.fx-header')).toHaveLength(1)

    // Breadcrumbs, role label, empty state & choose-deal prompt rendered.
    expect(wrapper.get('[data-testid="aifina-breadcrumbs"]').text()).toContain('Бухгалтерия')
    expect(wrapper.get('[data-testid="aifina-landing-role"]').text()).toContain('Бухгалтер')
    expect(wrapper.get('[data-testid="aifina-landing-empty"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="aifina-no-deal-choice"]').exists()).toBe(true)

    // C28 ordinary read dispatched once on entry.
    expect(transport.getInvoiceScreen).toHaveBeenCalledTimes(1)

    // Clicking "Выбрать сделку" navigates to allowed sales deals list.
    await wrapper.get('[data-testid="aifina-choose-deal-btn"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe(F1_ALLOWED_LIST_FALLBACK_ROUTE)

    wrapper.unmount()
  })

  it('handles 403 and 503 distinctly, exposes contact hint, and restores focus to allowed nav item (Z274)', async () => {
    const err403 = Object.assign(new Error('Forbidden'), { code: 'aifina.auth.denied', status: 403 })
    const transport403 = makeTransport({
      getInvoiceScreen: vi.fn(async () => {
        throw err403
      }),
    })
    const { wrapper, router } = mountLandingHost({ transport: transport403 })
    await flushPromises()

    expect(wrapper.find('[data-testid="f1-stub-read-view"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="aifina-access-denied"]').attributes('data-error-code')).toBe('aifina.auth.denied')
    expect(wrapper.get('[data-testid="aifina-accountant-contact"]').exists()).toBe(true)

    await wrapper.get('[data-testid="aifina-return-nav-btn"]').trigger('click')
    await flushPromises()
    expect(document.activeElement?.getAttribute('data-sidebar-item')).toBe('sales')
    expect(router.currentRoute.value.path).toBe(F1_ALLOWED_LIST_FALLBACK_ROUTE)
    wrapper.unmount()

    const err503 = Object.assign(new Error('Unavailable'), { code: 'receiver_missing', status: 503 })
    const transport503 = makeTransport({
      getInvoiceScreen: vi.fn(async () => {
        throw err503
      }),
    })
    const mounted503 = mountLandingHost({ transport: transport503 })
    await flushPromises()
    expect(mounted503.wrapper.find('[data-testid="f1-stub-read-view"]').exists()).toBe(false)
    expect(mounted503.wrapper.find('[data-testid="aifina-access-denied"]').exists()).toBe(false)
    expect(mounted503.wrapper.get('[data-testid="aifina-receiver-unavailable"]').exists()).toBe(true)
    mounted503.wrapper.unmount()
  })

  it('fails closed on mismatched bootstrap scope and prunes revoked section history on refetch (Z281, Z282)', async () => {
    const transport = makeTransport()
    const { wrapper, shell, session } = mountLandingHost({ transport })
    await flushPromises()
    expect(wrapper.find('[data-testid="f1-stub-read-view"]').exists()).toBe(true)
    expect(shell.lastRouteBySection.aifina_main_nav).toBe('/vertical/aifina')

    // Simulate second-tab revocation returned by fetchBootstrap(true).
    const revokedBootstrap = makeBootstrap({ includeAifina: false })
    setApiRuntime({
      api: {
        fetchShellBootstrap: vi.fn(async () => revokedBootstrap),
      } as never,
      config: DEFAULT_RUNTIME_CONFIG,
    })
    await shell.fetchBootstrap(true)
    await flushPromises()

    expect(shell.lastRouteBySection.aifina_main_nav).toBeUndefined()
    expect(wrapper.find('[data-sidebar-item="aifina_main_nav"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="f1-stub-read-view"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="aifina-access-denied"]').exists()).toBe(true)

    // Mismatched session role/epoch against an old bootstrap grant fails closed:
    // AppShell hides both sidebar and workspace before painting stale captions.
    const oldGranted = makeBootstrap({ includeAifina: true, roleEpoch: 1 })
    shell.bootstrap = oldGranted
    session.sessionEpoch = 2
    await nextTick()
    await flushPromises()
    expect(wrapper.find('[data-sidebar-item="aifina_main_nav"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="f1-stub-read-view"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="aifina-landing-context"]').exists()).toBe(false)
    wrapper.unmount()

    // Standalone AifinaVerticalScreen also fails closed to denied on mismatched epoch.
    const piniaStandalone = createPinia()
    setActivePinia(piniaStandalone)
    const s2 = useSessionStore()
    s2.activeAccountId = 'acc-1'
    s2.activeCompanyId = 'company-a'
    s2.activeRoleId = 'role-accountant'
    s2.sessionEpoch = 2
    const sh2 = useShellStore()
    sh2.bootstrap = oldGranted
    const standalone = mount(AifinaVerticalScreen, {
      props: { loader: () => Promise.resolve(makeStubModule()), transport },
      global: { plugins: [piniaStandalone, createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { render: () => h('div') } }] })] },
    })
    await flushPromises()
    expect(standalone.find('[data-testid="f1-stub-read-view"]').exists()).toBe(false)
    expect(standalone.get('[data-testid="aifina-access-denied"]').exists()).toBe(true)
    standalone.unmount()
  })

  it('clears view on bfcache pageshow Back wakeup and ignores stale delayed read after scope switch (Z282, Z283)', async () => {
    const first = createDeferred<unknown>()
    const second = createDeferred<unknown>()
    const signals: AbortSignal[] = []
    let callNum = 0

    const transport = makeTransport({
      getInvoiceScreen: vi.fn(async () => {
        callNum++
        return callNum === 1 ? first.promise : second.promise
      }),
    })

    const { wrapper, session, shell } = mountLandingHost({
      transport,
      onSignal: (s) => signals.push(s),
    })
    await flushPromises()
    expect(transport.getInvoiceScreen).toHaveBeenCalledTimes(1)

    // Simulate company + role switch before first ("Кедр") response settles.
    const nextBootstrap = makeBootstrap({
      includeAifina: true,
      companyId: 'company-b',
      roleId: 'role-chief-accountant',
      roleName: 'Главбух',
      roleEpoch: 2,
    })
    session.activeCompanyId = 'company-b'
    session.activeRoleId = 'role-chief-accountant'
    session.sessionEpoch = 2
    session.contextEpoch = 2
    shell.bootstrap = nextBootstrap
    await nextTick()
    await flushPromises()

    expect(signals[0]?.aborted).toBe(true)
    expect(transport.getInvoiceScreen).toHaveBeenCalledTimes(2)

    // Resolve fresh response ("Порт") with non-empty row, then stale first response with empty array.
    second.resolve({ schema: 'aifina.ui/v2', rows: [{ id: 'port-1' }] })
    await flushPromises()
    expect(wrapper.find('[data-testid="aifina-landing-empty"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="aifina-landing-role"]').text()).toContain('Главбух')

    first.resolve({ schema: 'aifina.ui/v2', rows: [] })
    await flushPromises()
    // Stale empty payload must NOT overwrite fresh non-empty state.
    expect(wrapper.find('[data-testid="aifina-landing-empty"]').exists()).toBe(false)

    // Simulate bfcache Back wakeup (pageshow with persisted=true).
    vi.spyOn(session, 'revalidateAfterResume').mockResolvedValue('verified')
    const prevSignal = signals[signals.length - 1]
    const pageShow = new Event('pageshow') as PageTransitionEvent
    Object.defineProperty(pageShow, 'persisted', { value: true })
    window.dispatchEvent(pageShow)
    await flushPromises()
    expect(prevSignal?.aborted).toBe(true)
    expect(transport.getInvoiceScreen).toHaveBeenCalledTimes(3)

    wrapper.unmount()
  })
})
