import { THEME_INJECTION_KEY } from '@themeply/vue'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter, RouterLink } from 'vue-router'
import AppShell from '~/components/layout/AppShell.vue'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'
import { loadF1HostModule } from '~/features/aifina'
import AifinaVerticalScreen from '~/features/aifina/AifinaVerticalScreen.vue'
import {
  F1_ADAPTER_UNSUPPORTED_ERROR_CODE,
  F1_STANDALONE_ENTRY_PATH,
  F1_SUPPORTED_VERSIONS,
  registerF1ServerVersions,
  type F1HostModuleShape,
} from '~/features/aifina/f1HostContract'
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

function makeBootstrap(options?: {
  includeAifina?: boolean
  locale?: string
  companyId?: string
  roleId?: string
  roleEpoch?: number
}): ShellBootstrap {
  const includeAifina = options?.includeAifina ?? true
  const companyId = options?.companyId ?? 'company-a'
  const roleId = options?.roleId ?? 'role-chief-accountant'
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
      active_role_name: 'Главбух',
      switchable_roles: [],
      locale: options?.locale ?? 'ru-RU',
      timezone: 'Europe/Moscow',
      ui_capabilities_hash: includeAifina ? 'hash-with-aifina' : 'hash-without-aifina',
      role_epoch: roleEpoch,
    },
    navigation: {
      default_route: '/sales/deals',
      sidebar: [
        {
          id: 'sales',
          type: 'item',
          section_group: 'primary',
          title: 'Продажи',
          icon: 'briefcase',
          route: '/sales/deals',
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
              },
            ]
          : []),
      ],
    },
    topbar_actions: { global_search_enabled: true, notifications_unread: 0 },
  }
}

function mountInAppShell(options?: {
  includeAifina?: boolean
  locale?: string
  loader?: () => Promise<F1HostModuleShape>
  serverVersions?: Partial<typeof F1_SUPPORTED_VERSIONS> | null
}) {
  installStorageMock()
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = {
    id: 'user-1',
    email: 'acc@example.test',
    display_name: 'Accountant',
  } as never
  session.activeAccountId = 'acc-1'
  session.activeCompanyId = 'company-a'
  session.activeRoleId = 'role-chief-accountant'
  session.sessionEpoch = 1
  session.contextEpoch = 1
  session.hydrated = true

  const shell = useShellStore()
  shell.bootstrap = makeBootstrap({
    includeAifina: options?.includeAifina ?? true,
    locale: options?.locale ?? 'ru-RU',
  })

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
  const showVertical = ref(true)

  const Host = defineComponent({
    setup() {
      return () =>
        h(NConfigProvider, null, {
          default: () =>
            h(NMessageProvider, null, {
              default: () =>
                h(AppShell, null, {
                  default: () =>
                    showVertical.value
                      ? h(AifinaVerticalScreen, {
                          loader: options?.loader,
                          serverVersions: options?.serverVersions,
                        })
                      : h('div', { 'data-testid': 'sales-placeholder' }, 'sales'),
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

  return { wrapper, session, shell, router, showVertical }
}

describe('C27c: Aifina inside existing FlexCRM AppShell (Z271, Z272)', () => {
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

  it('mounts real C26 inside existing AppShell with single header/nav, live theme/density/locale sync, search and drawer toggle (Z272)', async () => {
    const mod = await loadF1HostModule()
    if (!mod.F1_SUPPORTED_VERSIONS) {
      // Skip only when C26 artifact is intentionally absent (disabled profile test).
      return
    }

    const { wrapper, shell } = mountInAppShell({
      includeAifina: true,
      locale: 'ru-RU',
      loader: () => Promise.resolve(mod),
    })
    await flushPromises()

    // Single host header, single desktop sidebar nav, single C26 view (no second shell/router/history).
    expect(wrapper.findAll('header.fx-header')).toHaveLength(1)
    expect(wrapper.findAll('.fx-shell__desktop-sidebar aside')).toHaveLength(1)
    expect(wrapper.findAll('[data-af-f1-host-view="true"]')).toHaveLength(1)
    expect(wrapper.findAll('[data-af-f1-header="true"]')).toHaveLength(1)
    expect(wrapper.text()).not.toContain('new_receipt')
    expect(wrapper.text()).not.toContain('Создать поступление')

    const c26View = () => wrapper.get('[data-af-f1-host-view="true"]')
    expect(c26View().attributes('data-theme')).toBe('light')
    expect(c26View().attributes('data-density')).toBe('comfortable')
    expect(c26View().attributes('lang')).toBe('ru-RU')

    // Live theme switch propagates via MutationObserver into C26.
    document.documentElement.setAttribute('data-theme', 'dark')
    await nextTick()
    await flushPromises()
    expect(c26View().attributes('data-theme')).toBe('dark')

    // Live density switch via host button propagates into C26.
    const densityBtn = wrapper.get('button.fx-shell__density-btn')
    await densityBtn.trigger('click')
    await nextTick()
    await flushPromises()
    expect(wrapper.get('.fx-shell').attributes('data-display-density')).toBe('compact')
    expect(c26View().attributes('data-density')).toBe('compact')

    // Live locale change propagates from shell bootstrap context into C26.
    shell.bootstrap = makeBootstrap({ includeAifina: true, locale: 'en-US' })
    await nextTick()
    await flushPromises()
    expect(c26View().attributes('lang')).toBe('en-US')

    // Global search and mobile drawer open/close without duplicating C26 view.
    shell.setGlobalSearchOpen(true)
    await nextTick()
    expect(wrapper.findAll('[data-af-f1-host-view="true"]')).toHaveLength(1)
    shell.setGlobalSearchOpen(false)

    shell.setMobileDrawer(true)
    await nextTick()
    expect(wrapper.findAll('[data-af-f1-host-view="true"]')).toHaveLength(1)
    shell.setMobileDrawer(false)
    await nextTick()

    wrapper.unmount()
  })

  it('returns focus on close and cleanly aborts/clears on double open/close without duplicate instances (Z272)', async () => {
    const signals: AbortSignal[] = []
    let mounts = 0
    let unmounts = 0

    const StubView = defineComponent({
      name: 'F1AccountingReadView',
      props: {
        signal: { type: Object, required: true },
        navigator: { type: Object, required: true },
      },
      setup(props) {
        signals.push(props.signal as AbortSignal)
        mounts++
        return () =>
          h('div', { 'data-testid': 'stub-c26-view' }, [
            h(
              'button',
              {
                type: 'button',
                'data-testid': 'stub-close-btn',
                onClick: () => (props.navigator as { focusReturn: () => void }).focusReturn(),
              },
              'Закрыть',
            ),
          ])
      },
      unmounted() {
        unmounts++
      },
    })

    const loader = vi.fn<() => Promise<F1HostModuleShape>>(async () => ({
      F1_SUPPORTED_VERSIONS,
      F1AccountingReadView: StubView,
    }))

    const { wrapper, showVertical } = mountInAppShell({ includeAifina: true, loader })
    await flushPromises()

    // First open
    expect(mounts).toBe(1)
    expect(unmounts).toBe(0)
    expect(signals[0]!.aborted).toBe(false)

    // Close triggers focus return to host workspace list
    await wrapper.get('[data-testid="stub-close-btn"]').trigger('click')
    expect(document.activeElement).not.toBe(document.body)

    // Unmount (navigate away)
    showVertical.value = false
    await flushPromises()
    expect(unmounts).toBe(1)
    expect(signals[0]!.aborted).toBe(true)

    // Second open + close
    showVertical.value = true
    await flushPromises()
    expect(mounts).toBe(2)
    expect(wrapper.findAll('[data-testid="stub-c26-view"]')).toHaveLength(1)
    expect(signals[1]!.aborted).toBe(false)

    showVertical.value = false
    await flushPromises()
    expect(unmounts).toBe(2)
    expect(signals[1]!.aborted).toBe(true)

    wrapper.unmount()
  })

  it('distinguishes access denied (403/missing grant) from incompatible version and component load failure', async () => {
    const loader = vi.fn<() => Promise<F1HostModuleShape>>(async () => {
      throw new Error('network chunk failed')
    })

    // 1. Access denied (bootstrap omits aifina_main_nav) -> loader NOT called at all!
    const denied = mountInAppShell({ includeAifina: false, loader })
    await flushPromises()
    expect(loader).not.toHaveBeenCalled()
    expect(denied.wrapper.find('[data-testid="aifina-access-denied"]').exists()).toBe(true)
    expect(denied.wrapper.find('[data-testid="aifina-incompatible-notice"]').exists()).toBe(false)
    expect(denied.wrapper.find('[data-testid="aifina-load-failed"]').exists()).toBe(false)
    expect(denied.wrapper.get('[data-testid="aifina-standalone-entry"]').attributes('href')).toBe(
      F1_STANDALONE_ENTRY_PATH,
    )
    denied.wrapper.unmount()

    // 2. Incompatible version -> distinct incompatible notice, loader NOT called
    const incompat = mountInAppShell({
      includeAifina: true,
      serverVersions: { ...F1_SUPPORTED_VERSIONS, transportVersion: 'v99' },
      loader,
    })
    await flushPromises()
    expect(loader).not.toHaveBeenCalled()
    expect(incompat.wrapper.find('[data-testid="aifina-incompatible-notice"]').exists()).toBe(true)
    expect(
      incompat.wrapper.get('[data-testid="aifina-incompatible-notice"]').attributes('data-error-code'),
    ).toBe(F1_ADAPTER_UNSUPPORTED_ERROR_CODE)
    expect(incompat.wrapper.find('[data-testid="aifina-access-denied"]').exists()).toBe(false)
    expect(incompat.wrapper.find('[data-testid="aifina-load-failed"]').exists()).toBe(false)
    incompat.wrapper.unmount()

    // 3. Component load failure (network/chunk error) -> distinct load_failed notice + retry recovers
    let shouldFail = true
    const flakyLoader = vi.fn<() => Promise<F1HostModuleShape>>(async () => {
      if (shouldFail) throw new Error('chunk 503')
      return {
        F1_SUPPORTED_VERSIONS,
        F1AccountingReadView: defineComponent({
          name: 'F1AccountingReadView',
          setup: () => () => h('div', { 'data-testid': 'recovered-view' }, 'ok'),
        }),
      }
    })
    const failed = mountInAppShell({ includeAifina: true, loader: flakyLoader })
    await flushPromises()
    expect(failed.wrapper.find('[data-testid="aifina-load-failed"]').exists()).toBe(true)
    expect(failed.wrapper.find('[data-testid="aifina-access-denied"]').exists()).toBe(false)
    expect(failed.wrapper.find('[data-testid="aifina-incompatible-notice"]').exists()).toBe(false)

    shouldFail = false
    await failed.wrapper.get('[data-testid="aifina-retry-btn"]').trigger('click')
    await flushPromises()
    expect(failed.wrapper.find('[data-testid="recovered-view"]').exists()).toBe(true)
    failed.wrapper.unmount()
  })

  it('aborts inflight view and hides content immediately when bootstrap revokes aifina_main_nav mid-session', async () => {
    let capturedSignal: AbortSignal | null = null
    const StubView = defineComponent({
      name: 'F1AccountingReadView',
      props: { signal: { type: Object, required: true } },
      setup(props) {
        capturedSignal = props.signal as AbortSignal
        return () => h('div', { 'data-testid': 'live-c26' }, 'sensitive')
      },
    })

    const { wrapper, shell } = mountInAppShell({
      includeAifina: true,
      loader: async () => ({ F1_SUPPORTED_VERSIONS, F1AccountingReadView: StubView }),
    })
    await flushPromises()
    expect(wrapper.find('[data-testid="live-c26"]').exists()).toBe(true)
    expect(capturedSignal!.aborted).toBe(false)

    // Bootstrap refreshes and revokes aifina_main_nav (seat/feature/role revoked)
    shell.bootstrap = makeBootstrap({ includeAifina: false })
    await nextTick()
    await flushPromises()

    expect(capturedSignal!.aborted).toBe(true)
    expect(wrapper.find('[data-testid="live-c26"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="aifina-access-denied"]').exists()).toBe(true)
    wrapper.unmount()
  })
})
