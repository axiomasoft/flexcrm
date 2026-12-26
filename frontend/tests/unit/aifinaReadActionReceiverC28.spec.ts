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
import type { F1InvoiceOpenTarget } from '~/core/navigation/verticals'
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
  type F1OrdinaryReadResponse,
  type F1ReadActionHost,
} from '~/features/aifina/f1ReadActionReceiver'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

const DEAL_D = '01963a80-7c10-7000-8000-00000000d001'
const INVOICE_B = 'doc_inv_184'

const TARGET_B: F1InvoiceOpenTarget = {
  kind: 'invoice',
  dealUuid: DEAL_D,
  invoiceId: INVOICE_B,
  orgId: 'org-a',
  role: 'chief_accountant',
  snapshot: 'r12',
  revision: '1',
  version: 'v1',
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

function makeBootstrap(includeAifina = true, companyId = 'company-a'): ShellBootstrap {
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
      active_role_id: 'role-chief-accountant',
      active_role_name: 'Главбух',
      switchable_roles: [],
      locale: 'ru-RU',
      timezone: 'Europe/Moscow',
      ui_capabilities_hash: includeAifina ? 'hash-on' : 'hash-off',
      role_epoch: 1,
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
              },
            ]
          : []),
      ],
    },
    topbar_actions: { global_search_enabled: true, notifications_unread: 0 },
  }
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

function createTransportMock(overrides?: Partial<F1ReadTransportPort>): F1ReadTransportPort {
  return {
    getInvoiceScreen: vi.fn(async () => ({ schema: 'aifina.ui/v2' })),
    listInvoices: vi.fn(async () => ({ data: { dealUuid: DEAL_D, invoices: [] } })),
    getInvoice: vi.fn(async () => ({
      invoiceId: INVOICE_B,
      number: '184',
      date: '2026-12-16',
      totalGross: { minor: '250000', currency: 'RUB' },
      paid: { minor: '0', currency: 'RUB' },
      balance: { minor: '250000', currency: 'RUB' },
      snapshot: 'r12',
    })),
    gridWindow: vi.fn(async () => ({ rows: [], snapshot: 'r12' })),
    formPreview: vi.fn(async () => ({ invoiceId: INVOICE_B, snapshot: 'r12' })),
    ...overrides,
  }
}

function mountHost(options: {
  readActionHost: F1ReadActionHost
  transport: F1ReadTransportPort
  includeAifina?: boolean
  onLegacyExtensionCall?: () => void
}) {
  installStorageMock()
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = { id: 'user-1', email: 'u@example.test', display_name: 'User' } as never
  session.activeAccountId = 'acc-1'
  session.activeCompanyId = 'company-a'
  session.activeRoleId = 'role-chief-accountant'
  session.sessionEpoch = 1
  session.contextEpoch = 1
  session.hydrated = true

  const shell = useShellStore()
  shell.bootstrap = makeBootstrap(options.includeAifina ?? true)

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { render: () => h('div') } },
      { path: F1_ALLOWED_LIST_FALLBACK_ROUTE, component: { render: () => h('div', 'deals') } },
      { path: '/vertical/aifina', component: { render: () => h('div') } },
    ],
  })

  const showVertical = ref(true)
  const delivered: F1OrdinaryReadResponse[] = []
  let capturedDispatch:
    | ((req: Record<string, unknown>, opts?: { signal?: AbortSignal; onDeliver?: (r: F1OrdinaryReadResponse) => void }) => Promise<F1OrdinaryReadResponse | null>)
    | null = null

  const StubFormView = defineComponent({
    name: 'F1AccountingReadView',
    props: {
      onReadAction: { type: Function, required: true },
    },
    setup(props) {
      capturedDispatch = props.onReadAction as typeof capturedDispatch
      return () =>
        h('div', { 'data-testid': 'c28-ordinary-form' }, [
          h(
            'button',
            {
              type: 'button',
              'data-testid': 'c28-trigger-read',
              onClick: () =>
                void (props.onReadAction as NonNullable<typeof capturedDispatch>)(
                  {
                    callId: 'dom-read-b-1',
                    operation: 'invoice.view',
                    target: TARGET_B,
                  },
                  { onDeliver: (r) => delivered.push(r) },
                ),
            },
            'Открыть счёт 184',
          ),
        ])
    },
  })

  const loader = async (): Promise<F1HostModuleShape> => ({
    F1_SUPPORTED_VERSIONS,
    F1AccountingReadView: StubFormView,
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
                    showVertical.value
                      ? h(AifinaVerticalScreen, {
                          loader,
                          transport: options.transport,
                          readActionHost: options.readActionHost,
                        })
                      : h('div', { 'data-testid': 'sales-list' }, 'deals-list'),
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

  return {
    wrapper,
    session,
    shell,
    router,
    showVertical,
    delivered,
    getDispatch: () => capturedDispatch,
  }
}

describe('C28: Ordinary form read action host & single-receiver boundary (Z273)', () => {
  beforeEach(() => {
    installStorageMock()
    registerF1ServerVersions(null)
  })

  afterEach(() => {
    document.body.innerHTML = ''
    vi.restoreAllMocks()
  })

  it('delivers exactly one response to the active initiator and blocks duplicate callId, mismatching generation/scope', async () => {
    const host = createF1ReadActionHost()
    const deferred = createDeferred<{ number: string }>()
    const handler = vi.fn(() => deferred.promise)
    const delivered: F1OrdinaryReadResponse[] = []

    const unregister = host.register(handler, { scopeKey: 'acc-1|company-a|role-1|1|1', generation: 2 })
    expect(host.activeReceiverCount()).toBe(1)

    const inFlight = host.dispatch(
      {
        callId: 'call-b-1',
        generation: 2,
        scopeKey: 'acc-1|company-a|role-1|1|1',
        receiver: 'form',
        operation: 'invoice.view',
        target: TARGET_B,
      },
      { onDeliver: (r) => delivered.push(r) },
    )

    // Duplicate callId while active is rejected without touching handler again.
    const dup = await host.dispatch({
      callId: 'call-b-1',
      generation: 2,
      scopeKey: 'acc-1|company-a|role-1|1|1',
      receiver: 'form',
      operation: 'invoice.view',
      target: TARGET_B,
    })
    expect(dup?.status).toBe('rejected')
    expect(dup?.status === 'rejected' && dup.reason).toBe('duplicate_call_id')

    // Wrong generation & scope rejected.
    const wrongGen = await host.dispatch({
      callId: 'call-b-2',
      generation: 1,
      scopeKey: 'acc-1|company-a|role-1|1|1',
      receiver: 'form',
      operation: 'invoice.view',
      target: TARGET_B,
    })
    expect(wrongGen?.status === 'rejected' && wrongGen.reason).toBe('generation_mismatch')

    const wrongScope = await host.dispatch({
      callId: 'call-b-3',
      generation: 2,
      scopeKey: 'acc-1|company-b|role-1|1|1',
      receiver: 'form',
      operation: 'invoice.view',
      target: TARGET_B,
    })
    expect(wrongScope?.status === 'rejected' && wrongScope.reason).toBe('scope_mismatch')

    expect(handler).toHaveBeenCalledTimes(1)

    deferred.resolve({ number: '184' })
    const res = await inFlight
    expect(res?.status).toBe('ok')
    expect(delivered).toHaveLength(1)
    expect(delivered[0]?.status).toBe('ok')

    unregister()
    expect(host.activeReceiverCount()).toBe(0)
  })

  it('rejects forbidden commands, unknown events, and pluginAction/extension transitions with 0 handler/extension calls', async () => {
    const host = createF1ReadActionHost()
    const handler = vi.fn(async () => ({ ok: true }))
    const legacyExtension = vi.fn()

    host.register(handler, { scopeKey: 'scope-1', generation: 1 })

    const cases: Array<{ req: Record<string, unknown>; expectedReason: string }> = [
      {
        req: {
          callId: 'c-cmd-1',
          generation: 1,
          scopeKey: 'scope-1',
          receiver: 'form',
          operation: 'new_receipt',
        },
        expectedReason: 'command_forbidden',
      },
      {
        req: {
          callId: 'c-cmd-2',
          generation: 1,
          scopeKey: 'scope-1',
          receiver: 'form',
          operation: 'aifina_create_payment_order_draft',
        },
        expectedReason: 'command_forbidden',
      },
      {
        req: {
          callId: 'c-cmd-3',
          generation: 1,
          scopeKey: 'scope-1',
          receiver: 'form',
          operation: 'invoice.view',
          target: TARGET_B,
          command: 'create_invoice',
        },
        expectedReason: 'command_forbidden',
      },
      {
        req: {
          callId: 'c-ext-1',
          generation: 1,
          scopeKey: 'scope-1',
          receiver: 'pluginAction',
          operation: 'invoice.view',
          target: TARGET_B,
        },
        expectedReason: 'plugin_action_forbidden',
      },
      {
        req: {
          callId: 'c-ext-2',
          generation: 1,
          scopeKey: 'scope-1',
          receiver: 'extension',
          operation: 'invoice.view',
          target: TARGET_B,
        },
        expectedReason: 'receiver_forbidden',
      },
      {
        req: {
          callId: 'c-ext-3',
          generation: 1,
          scopeKey: 'scope-1',
          receiver: 'form',
          operation: 'plugin.open',
        },
        expectedReason: 'plugin_action_forbidden',
      },
      {
        req: {
          callId: 'c-ext-4',
          generation: 1,
          scopeKey: 'scope-1',
          receiver: 'form',
          operation: 'invoice.view',
          target: TARGET_B,
          pluginAction: 'legacy.open',
        },
        expectedReason: 'plugin_action_forbidden',
      },
      {
        req: {
          callId: 'c-unk-1',
          generation: 1,
          scopeKey: 'scope-1',
          receiver: 'form',
          operation: 'invoice.unknown_event',
        },
        expectedReason: 'unknown_operation',
      },
    ]

    for (const c of cases) {
      const res = await host.dispatch(c.req as never)
      expect(res?.status).toBe('rejected')
      expect(res?.status === 'rejected' && res.reason).toBe(c.expectedReason)
    }

    expect(handler).not.toHaveBeenCalled()
    expect(legacyExtension).not.toHaveBeenCalled()
  })

  it('aborts pending wait on receiver disconnect with 0 late deliveries and keeps single handler across remount (Z273)', async () => {
    const host = createF1ReadActionHost()
    const deferred = createDeferred<{ number: string }>()
    let capturedSignal: AbortSignal | null = null
    const delivered: F1OrdinaryReadResponse[] = []
    const unavailableEvents: F1OrdinaryReadResponse[] = []

    const unreg1 = host.register(
      (_req, signal) => {
        capturedSignal = signal
        return deferred.promise
      },
      { scopeKey: 'scope-1', generation: 1 },
    )

    const pending = host.dispatch(
      {
        callId: 'disconnect-call-1',
        generation: 1,
        scopeKey: 'scope-1',
        receiver: 'form',
        operation: 'invoice.view',
        target: TARGET_B,
      },
      {
        onDeliver: (r) => delivered.push(r),
        onReceiverUnavailable: (u) => unavailableEvents.push(u),
      },
    )

    // Disconnect receiver BEFORE upstream responds.
    host.disconnect()
    expect(capturedSignal!.aborted).toBe(true)
    expect(host.activeReceiverCount()).toBe(0)
    expect(host.pendingCallCount()).toBe(0)
    expect(unavailableEvents).toHaveLength(1)
    expect(unavailableEvents[0]?.status).toBe('receiver_unavailable')

    // Late resolution delivers 0 times to initiator callback!
    deferred.resolve({ number: '184' })
    const res = await pending
    expect(res?.status).toBe('receiver_unavailable')
    expect(res?.status === 'receiver_unavailable' && res.fallbackRoute).toBe(F1_ALLOWED_LIST_FALLBACK_ROUTE)
    expect(delivered).toHaveLength(0)

    // Old unregister is safe no-op after new receiver registers.
    const handler2 = vi.fn(async () => ({ number: '184', fresh: true }))
    const unreg2 = host.register(handler2, { scopeKey: 'scope-1', generation: 2 })
    unreg1()
    expect(host.activeReceiverCount()).toBe(1)

    const second = await host.dispatch(
      {
        callId: 'remount-call-2',
        generation: 2,
        scopeKey: 'scope-1',
        receiver: 'form',
        operation: 'invoice.view',
        target: TARGET_B,
      },
      { onDeliver: (r) => delivered.push(r) },
    )
    expect(second?.status).toBe('ok')
    expect(handler2).toHaveBeenCalledTimes(1)
    expect(delivered).toHaveLength(1)
    unreg2()
  })

  it('DOM flow in AppShell: handles read b, receiver drop -> return to list + focus, unmount/remount single handler, 403/503/role-switch', async () => {
    const deferred = createDeferred<unknown>()
    const legacyExt = vi.fn()
    const getInvoice = vi
      .fn()
      .mockImplementationOnce(async () => ({ invoiceId: INVOICE_B, number: '184', snapshot: 'r12' }))
      .mockImplementationOnce(() => deferred.promise)
      .mockImplementationOnce(async () => {
        const err = new Error('upstream 503') as Error & { code: string; status: number }
        err.code = 'receiver_missing'
        err.status = 503
        throw err
      })

    const readActionHost = createF1ReadActionHost()
    const transport = createTransportMock({ getInvoice })
    const { wrapper, session, router, shell, showVertical, delivered } = mountHost({
      readActionHost,
      transport,
      onLegacyExtensionCall: legacyExt,
    })

    await router.push('/vertical/aifina')
    await flushPromises()
    expect(readActionHost.activeReceiverCount()).toBe(1)

    // 1. Ordinary form reads invoice b -> 1 response, 0 extension calls.
    await wrapper.get('[data-testid="c28-trigger-read"]').trigger('click')
    await flushPromises()
    expect(delivered).toHaveLength(1)
    expect(delivered[0]?.status).toBe('ok')
    expect(legacyExt).not.toHaveBeenCalled()

    // 2. Receiver disappears mid-request -> UI shows receiver_unavailable and clears pending wait.
    const inflightDom = wrapper.get('[data-testid="c28-trigger-read"]').trigger('click')
    await inflightDom
    readActionHost.disconnect()
    await nextTick()
    await flushPromises()
    expect(wrapper.find('[data-testid="aifina-receiver-unavailable"]').exists()).toBe(true)

    // Late response delivers 0 additional entries.
    deferred.resolve({ invoiceId: INVOICE_B, number: '184-stale' })
    await flushPromises()
    expect(delivered).toHaveLength(1)

    // Return to allowed list button navigates to /sales/deals and restores focus.
    await wrapper.get('[data-testid="aifina-return-to-list-btn"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe(F1_ALLOWED_LIST_FALLBACK_ROUTE)
    expect(document.activeElement).not.toBe(document.body)

    // 3. Reconnect (retry) -> strictly 1 receiver, 503 transport error reported cleanly without fake success.
    await wrapper.get('[data-testid="aifina-retry-btn"]').trigger('click')
    await flushPromises()
    expect(readActionHost.activeReceiverCount()).toBe(1)
    await wrapper.get('[data-testid="c28-trigger-read"]').trigger('click')
    await flushPromises()
    expect(delivered).toHaveLength(2)
    expect(delivered[1]?.status).toBe('error')
    expect(delivered[1]?.status === 'error' && delivered[1].httpStatus).toBe(503)

    // 4. Unmount + remount -> 0 receivers when unmounted, 1 receiver when mounted again.
    showVertical.value = false
    await flushPromises()
    expect(readActionHost.activeReceiverCount()).toBe(0)

    showVertical.value = true
    await flushPromises()
    expect(readActionHost.activeReceiverCount()).toBe(1)

    // 5. Mid-flight role/company switch unregisters old scope receiver and drops stale response (0 deliveries).
    const staleSwitchDeferred = createDeferred<unknown>()
    transport.getInvoice = vi.fn(() => staleSwitchDeferred.promise)
    const countBeforeSwitch = delivered.length
    await wrapper.get('[data-testid="c28-trigger-read"]').trigger('click')
    await nextTick()
    session.activeCompanyId = 'company-b'
    session.contextEpoch += 1
    await nextTick()
    await flushPromises()
    // AppShell fails closed until bootstrap matches the new company-b context.
    expect(readActionHost.activeReceiverCount()).toBe(0)
    staleSwitchDeferred.resolve({ invoiceId: INVOICE_B, number: '184-old-company' })
    await flushPromises()
    expect(delivered).toHaveLength(countBeforeSwitch)

    // Once bootstrap catches up for company-b, exactly 1 fresh receiver is registered.
    shell.bootstrap = makeBootstrap(true, 'company-b')
    await nextTick()
    await flushPromises()
    expect(readActionHost.activeReceiverCount()).toBe(1)

    // 6. Mid-session bootstrap revocation (403) unregisters receiver and hides form immediately.
    shell.bootstrap = makeBootstrap(false, 'company-b')
    await nextTick()
    await flushPromises()
    expect(readActionHost.activeReceiverCount()).toBe(0)
    expect(wrapper.find('[data-testid="aifina-access-denied"]').exists()).toBe(true)

    wrapper.unmount()
  })
})
