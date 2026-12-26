import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { installedNavigation, routeInstalled } from '~/core/navigation/verticals'
import {
  F1_ADAPTER_UNSUPPORTED_ERROR_CODE,
  F1_FORBIDDEN_COMMAND_NAMES,
  F1_STANDALONE_ENTRY_PATH,
  F1_SUPPORTED_VERSIONS,
  createFailClosedF1Transport,
  registerF1ServerVersions,
  resolveSafeStandaloneEntryUrl,
  validateF1HostModule,
  validateF1HostVersions,
  type F1HostModuleShape,
} from '~/features/aifina/f1HostContract'
import { loadF1HostModule } from '~/features/aifina'
import AifinaVerticalScreen from '~/features/aifina/AifinaVerticalScreen.vue'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<div />' } },
      { path: '/vertical/aifina', component: { template: '<div />' } },
      { path: '/vertical/aifina/invoices/:id', component: { template: '<div />' } },
    ],
  })
}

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

function setupStores() {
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
  session.contextEpoch = 2
  session.hydrated = true
  const shell = useShellStore()
  shell.bootstrap = {
    schema_version: 'ui-bootstrap/v1',
    tenant: {
      account_id: 'acc-1',
      slug: 'tenant-u',
      display_name: 'Tenant U',
      subdomain_host: 'app.example',
      theme_patch: null,
    },
    context: {
      company_id: 'company-a',
      company_name: 'Company A',
      companies: [{ company_id: 'company-a', name: 'Company A' }],
      active_role_id: 'role-chief-accountant',
      active_role_name: 'Главбух',
      switchable_roles: [],
      locale: 'ru-RU',
      timezone: 'Europe/Moscow',
      ui_capabilities_hash: 'h1',
      role_epoch: 1,
    },
    navigation: {
      default_route: '/sales',
      sidebar: [
        {
          id: 'aifina_main_nav',
          type: 'item',
          section_group: 'secondary',
          title: 'Бухгалтерия',
          route: '/vertical/aifina',
        },
      ],
    },
    topbar_actions: { global_search_enabled: true, notifications_unread: 0 },
  }
  return { pinia, session, shell }
}

describe('C27a: Aifina vertical profile gating & C25/C26 compatibility (Z271)', () => {
  beforeEach(() => {
    installStorageMock()
    registerF1ServerVersions(null)
    document.documentElement.setAttribute('data-theme', 'light')
  })

  afterEach(() => {
    registerF1ServerVersions(null)
    vi.restoreAllMocks()
  })

  it('validates the full C25/C26 version tuple strictly', () => {
    expect(validateF1HostVersions(F1_SUPPORTED_VERSIONS)).toEqual({
      compatible: true,
      versions: F1_SUPPORTED_VERSIONS,
    })

    for (const key of [
      'adapterVersion',
      'manifestSchemaVersion',
      'uiSchemaVersion',
      'transportVersion',
    ] as const) {
      const mismatched = { ...F1_SUPPORTED_VERSIONS, [key]: 'incompatible-99' }
      const res = validateF1HostVersions(mismatched)
      expect(res.compatible).toBe(false)
      if (!res.compatible) {
        expect(res.errorCode).toBe(F1_ADAPTER_UNSUPPORTED_ERROR_CODE)
        expect(res.fallback).toBe('standalone_entry_without_ticket')
        expect(res.mismatchedKeys).toEqual([key])
      }
    }

    const emptyRes = validateF1HostVersions(null)
    expect(emptyRes.compatible).toBe(false)
    if (!emptyRes.compatible) {
      expect(emptyRes.mismatchedKeys).toHaveLength(4)
    }

    expect(
      validateF1HostModule({ F1_SUPPORTED_VERSIONS: { ...F1_SUPPORTED_VERSIONS } }).compatible,
    ).toBe(false)
  })

  it('strips external origins, tickets, query strings, fragments, and unsafe schemes from standalone link', () => {
    expect(resolveSafeStandaloneEntryUrl('/app/accounting/invoices')).toBe(F1_STANDALONE_ENTRY_PATH)
    expect(resolveSafeStandaloneEntryUrl('/app/accounting/invoices/inv_184')).toBe(
      '/app/accounting/invoices/inv_184',
    )
    expect(resolveSafeStandaloneEntryUrl('/app/accounting/invoices?ticket=secret')).toBe(
      F1_STANDALONE_ENTRY_PATH,
    )
    expect(resolveSafeStandaloneEntryUrl('/app/accounting/invoices#token=abc')).toBe(
      F1_STANDALONE_ENTRY_PATH,
    )
    expect(resolveSafeStandaloneEntryUrl('https://evil.example/app/accounting/invoices')).toBe(
      F1_STANDALONE_ENTRY_PATH,
    )
    expect(resolveSafeStandaloneEntryUrl('//evil.example/app/accounting/invoices')).toBe(
      F1_STANDALONE_ENTRY_PATH,
    )
    expect(resolveSafeStandaloneEntryUrl('javascript:alert(1)')).toBe(F1_STANDALONE_ENTRY_PATH)
    expect(resolveSafeStandaloneEntryUrl('vault://doc/184')).toBe(F1_STANDALONE_ENTRY_PATH)
    expect(resolveSafeStandaloneEntryUrl('/app/../admin/settings')).toBe(F1_STANDALONE_ENTRY_PATH)
  })

  it('isolates navigation and routes when FLEXCRM_VERTICALS is empty vs aifina vs another vertical', () => {
    const nav = {
      default_route: '/vertical/aifina',
      sidebar: [
        {
          id: 'aifina_main_nav',
          title: 'Бухгалтерия',
          type: 'item' as const,
          route: '/vertical/aifina',
        },
        {
          id: 'agency_nav',
          title: 'Агентство',
          type: 'item' as const,
          route: '/vertical/agency',
        },
        {
          id: 'sales_nav',
          title: 'Сделки',
          type: 'item' as const,
          route: '/sales',
        },
      ],
    }

    const disabled = installedNavigation(nav, [])
    expect(disabled.sidebar.map((e) => e.id)).toEqual(['sales_nav'])
    expect(disabled.default_route).toBe('/sales')
    expect(routeInstalled('/vertical/aifina', [])).toBe(false)
    expect(routeInstalled('/vertical/aifina/invoices/b', [])).toBe(false)

    const otherOnly = installedNavigation(nav, ['agency'])
    expect(otherOnly.sidebar.map((e) => e.id)).toEqual(['agency_nav', 'sales_nav'])
    expect(routeInstalled('/vertical/agency', ['agency'])).toBe(true)
    expect(routeInstalled('/vertical/aifina', ['agency'])).toBe(false)

    const withAifina = installedNavigation(nav, ['aifina'])
    expect(withAifina.sidebar.filter((e) => e.id === 'aifina_main_nav')).toHaveLength(1)
    expect(withAifina.default_route).toBe('/vertical/aifina')
    expect(routeInstalled('/vertical/aifina', ['aifina'])).toBe(true)
  })

  it('exposes zero write/command methods on the fail-closed F1 transport', async () => {
    const transport = createFailClosedF1Transport()
    const keys = Object.keys(transport)
    expect(keys.sort()).toEqual([
      'formPreview',
      'getInvoice',
      'getInvoiceScreen',
      'gridWindow',
      'listInvoices',
    ])
    for (const cmd of F1_FORBIDDEN_COMMAND_NAMES) {
      expect(keys).not.toContain(cmd)
    }
    await expect(
      transport.listInvoices({
        dealUuid: '01950000-0000-7000-8000-000000000001',
        version: 'v1',
      }),
    ).rejects.toMatchObject({ code: 'receiver_missing', status: 503 })
  })

  it('blocks incompatible server version before calling loader and renders one explanation + ticket-free standalone link', async () => {
    const { pinia } = setupStores()
    const router = makeRouter()
    const loader = vi.fn<() => Promise<F1HostModuleShape>>()

    const wrapper = mount(AifinaVerticalScreen, {
      props: {
        serverVersions: { ...F1_SUPPORTED_VERSIONS, adapterVersion: 'v2' },
        standaloneHref: '/app/accounting/invoices?ticket=must-strip',
        loader,
      },
      global: { plugins: [pinia, router] },
    })
    await flushPromises()

    expect(loader).not.toHaveBeenCalled()
    expect(wrapper.findAll('[data-testid="aifina-incompatible-notice"]')).toHaveLength(1)
    const notice = wrapper.get('[data-testid="aifina-incompatible-notice"]')
    expect(notice.attributes('role')).toBe('alert')
    expect(notice.attributes('data-error-code')).toBe(F1_ADAPTER_UNSUPPORTED_ERROR_CODE)
    expect(notice.attributes('data-mismatched-keys')).toBe('adapterVersion')

    const links = wrapper.findAll('[data-testid="aifina-standalone-entry"]')
    expect(links).toHaveLength(1)
    const href = links[0]!.attributes('href')
    expect(href).toBe(F1_STANDALONE_ENTRY_PATH)
    expect(href).not.toContain('ticket')
    expect(href).not.toContain('token')
    expect(href).not.toContain('?')
    expect(wrapper.text()).not.toContain('new_receipt')
    expect(wrapper.text()).not.toContain('Создать поступление')
  })

  it('recovers cleanly on retry when incompatible package is replaced with compatible C26 view', async () => {
    const { pinia } = setupStores()
    const router = makeRouter()
    let capturedSignal: AbortSignal | null = null
    let compatible = false

    const StubC26View = defineComponent({
      name: 'F1AccountingReadView',
      props: {
        placementId: { type: String, required: true },
        generation: { type: Number, required: true },
        signal: { type: Object, required: true },
        standaloneHref: { type: String, default: '' },
      },
      setup(props) {
        capturedSignal = props.signal as AbortSignal
        return () =>
          h('div', { 'data-testid': 'c26-mounted-view', 'data-generation': String(props.generation) }, [
            `C26:${props.placementId}`,
          ])
      },
    })

    const loader = vi.fn<() => Promise<F1HostModuleShape>>(async () =>
      compatible
        ? {
            F1_SUPPORTED_VERSIONS: { ...F1_SUPPORTED_VERSIONS },
            F1AccountingReadView: StubC26View,
          }
        : {
            F1_SUPPORTED_VERSIONS: { ...F1_SUPPORTED_VERSIONS, manifestSchemaVersion: '1.0' },
            F1AccountingReadView: StubC26View,
          },
    )

    const wrapper = mount(AifinaVerticalScreen, {
      props: { loader },
      global: { plugins: [pinia, router] },
    })
    await flushPromises()

    expect(wrapper.find('[data-testid="aifina-incompatible-notice"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="c26-mounted-view"]').exists()).toBe(false)

    compatible = true
    await wrapper.get('[data-testid="aifina-retry-btn"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="aifina-incompatible-notice"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-testid="c26-mounted-view"]')).toHaveLength(1)
    expect(wrapper.get('[data-testid="c26-mounted-view"]').text()).toBe('C26:aifina_main_nav')
    expect(capturedSignal).not.toBeNull()
    expect(capturedSignal!.aborted).toBe(false)

    wrapper.unmount()
    expect(capturedSignal!.aborted).toBe(true)
  })

  it('aborts active signal and discards stale module load after scope/role change', async () => {
    const { pinia, session } = setupStores()
    const shell = useShellStore()
    const router = makeRouter()
    const pendingResolvers: Array<(mod: F1HostModuleShape) => void> = []
    let mountCount = 0

    const StaleView = defineComponent({
      name: 'StaleView',
      setup() {
        return () => h('div', { 'data-testid': 'stale-view' }, 'stale')
      },
    })
    const FreshView = defineComponent({
      name: 'FreshView',
      props: { generation: { type: Number, required: true } },
      setup(props) {
        mountCount++
        return () => h('div', { 'data-testid': 'fresh-view' }, `gen:${props.generation}`)
      },
    })

    const loader = vi.fn<() => Promise<F1HostModuleShape>>(
      () => new Promise((resolve) => pendingResolvers.push(resolve)),
    )

    const wrapper = mount(AifinaVerticalScreen, {
      props: { loader },
      global: { plugins: [pinia, router] },
    })
    await flushPromises()
    expect(pendingResolvers).toHaveLength(1)

    // Switch role/epoch before first load resolves
    session.activeRoleId = 'role-manager'
    session.contextEpoch = 3
    if (shell.bootstrap) {
      shell.bootstrap = {
        ...shell.bootstrap,
        context: {
          ...shell.bootstrap.context,
          active_role_id: 'role-manager',
        },
      }
    }
    await flushPromises()
    expect(pendingResolvers).toHaveLength(2)

    // Resolve fresh load first, then stale load
    pendingResolvers[1]!({ F1_SUPPORTED_VERSIONS, F1AccountingReadView: FreshView })
    await flushPromises()
    pendingResolvers[0]!({ F1_SUPPORTED_VERSIONS, F1AccountingReadView: StaleView })
    await flushPromises()

    expect(wrapper.find('[data-testid="stale-view"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="fresh-view"]').text()).toBe('gen:4')
    expect(mountCount).toBe(1)
  })

  it('loads and mounts the real C26 lazy F1AccountingReadView bundle cleanly inside FlexCRM Vue 3.6 runtime', async () => {
    const mod = await loadF1HostModule()
    if (!mod.F1_SUPPORTED_VERSIONS) {
      // Package absent (disabled profile): validate fail-closed fallback without crashing CRM.
      const check = validateF1HostModule(mod)
      expect(check.compatible).toBe(false)
      if (!check.compatible) {
        expect(check.errorCode).toBe(F1_ADAPTER_UNSUPPORTED_ERROR_CODE)
        expect(check.fallback).toBe('standalone_entry_without_ticket')
      }
      return
    }
    const { pinia } = setupStores()
    const router = makeRouter()
    const check = validateF1HostModule(mod)
    expect(check.compatible).toBe(true)

    const wrapper = mount(AifinaVerticalScreen, {
      props: {
        placementId: 'aifina_main_nav',
        loader: () => Promise.resolve(mod),
      },
      global: { plugins: [pinia, router] },
    })
    await flushPromises()

    expect(wrapper.find('[data-testid="aifina-incompatible-notice"]').exists()).toBe(false)
    const view = wrapper.get('[data-af-f1-host-view="true"]')
    expect(view.attributes('data-adapter-version')).toBe('v1')
    expect(view.attributes('data-manifest-schema')).toBe('2.0')
    expect(view.attributes('data-placement')).toBe('aifina_main_nav')
    expect(view.attributes('data-theme')).toBe('light')
    expect(view.attributes('data-density')).toBe('comfortable')
    // Without a registered live gateway transport, fail-closed transport returns 503 receiver_missing -> no fake rows.
    expect(['unavailable', 'network_error']).toContain(view.attributes('data-status'))
    expect(wrapper.find('[data-af-f1-rows="true"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('new_receipt')
    expect(wrapper.text()).not.toContain('Создать поступление')
    wrapper.unmount()
  })
})
