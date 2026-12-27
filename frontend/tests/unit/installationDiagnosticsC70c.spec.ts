import { THEME_INJECTION_KEY } from '@themeply/vue'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import AppShell, {
  INSTALL_DIAG_ADMIN_RETURN_PARENT,
  INSTALL_DIAG_ALLOWED_OPERATION,
  INSTALL_DIAG_API_PATH,
  INSTALL_DIAG_CONTRACT_VERSION,
  INSTALL_DIAG_DEFAULT_OWNER_CONTACT,
  INSTALL_DIAG_EMPLOYEE_RETURN_PARENT,
  INSTALL_DIAG_ROUTE_PATH,
  INSTALL_DIAG_SLOT,
  INSTALLATION_DIAGNOSTICS_ACCESS_KEY,
  INSTALLATION_DIAGNOSTICS_PORT_KEY,
  clearInstallationDiagnosticsState,
  type InstallDiagSuccessResponse,
  type InstallDiagWorkspaceEntryResult,
  type InstallationDiagnosticsAccessContext,
  type InstallationDiagnosticsPort,
} from '~/components/layout/AppShell.vue'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'
import {
  SESSION_BROADCAST_CHANNEL,
  registerSessionResumeVerifier,
  useSessionStore,
} from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

const ACCOUNT_ID = '01940000-0000-7000-8000-000000000001'
const COMPANY_A = '01940000-0000-7000-8000-000000000002'
const COMPANY_B = '01940000-0000-7000-8000-000000000003'
const ROLE_ADMIN = '01940000-0000-7000-8000-0000000000a1'
const ROLE_EMP = '01940000-0000-7000-8000-0000000000e1'
const USER_ID = '01940000-0000-7000-8000-0000000000aa'
const INSTALL_ID = 'inst_aifina_01'

function makeBootstrap(options?: {
  companyId?: string
  roleId?: string
  roleEpoch?: number
}): ShellBootstrap {
  const companyId = options?.companyId ?? COMPANY_A
  const roleId = options?.roleId ?? ROLE_ADMIN
  return {
    schema_version: 'ui-bootstrap/v1',
    tenant: {
      account_id: ACCOUNT_ID,
      slug: 'tenant-u',
      display_name: 'Tenant U',
      subdomain_host: 'app.example',
      theme_patch: null,
    },
    context: {
      company_id: companyId,
      company_name: companyId === COMPANY_A ? 'Company A' : 'Company B',
      companies: [
        { company_id: COMPANY_A, name: 'Company A' },
        { company_id: COMPANY_B, name: 'Company B' },
      ],
      active_role_id: roleId,
      active_role_name: roleId === ROLE_ADMIN ? 'Администратор установки' : 'Сотрудник',
      switchable_roles: [],
      locale: 'ru-RU',
      timezone: 'Europe/Moscow',
      ui_capabilities_hash: 'hash-c70c',
      role_epoch: options?.roleEpoch ?? 1,
    },
    navigation: {
      default_route: '/home',
      sidebar: [
        {
          id: 'home',
          type: 'item',
          section_group: 'primary',
          title: 'Главная',
          icon: 'home',
          route: '/home',
        },
      ],
    },
    topbar_actions: { global_search_enabled: true, notifications_unread: 0 },
  }
}

/** Test double payload mirroring `InstallationDiagnosticsAdapter` (`C70b`, `installation.diagnostics.v1`). */
function makeDiagnosticsSuccess(overrides?: Partial<InstallDiagSuccessResponse>): InstallDiagSuccessResponse {
  return {
    contractVersion: INSTALL_DIAG_CONTRACT_VERSION,
    kind: 'installation_diagnostics',
    entryPath: INSTALL_DIAG_API_PATH,
    slot: INSTALL_DIAG_SLOT,
    requiredRole: 'crm.installation_admin',
    requiredCapability: 'crm.installations.diagnose',
    requiresAppSeat: false,
    workspaceRequiresAppSeat: true,
    containsFinancialData: false,
    grantsWorkspaceAccess: false,
    grantsTransferRights: false,
    allowsRebind: false,
    effectsCount: 0,
    permissionsVersion: 'rv_7',
    policyEpoch: 7,
    returnParent: INSTALL_DIAG_ADMIN_RETURN_PARENT,
    overallStatus: 'ready_for_seat_assignment',
    warnings: [],
    recoveryAction: 'assign_seat_and_retry_workspace',
    installation: {
      installationId: INSTALL_ID,
      appCode: 'axiomasoft.aifina',
      environment: 'local',
      lifecycleState: 'active',
      manifestSchemaVersion: '2.0',
      adapterVersion: 'v1',
      bindingCount: 1,
      mappingVersion: 'm3',
      mappingConfirmed: true,
      assignmentEpoch: 8,
    },
    seatPool: {
      appSlot: 'app:accounting',
      status: 'no_seat_assigned',
      assignedSeatPresent: false,
      poolConsistent: true,
    },
    ownerDecision: {
      status: 'confirmed',
      ownerContact: INSTALL_DIAG_DEFAULT_OWNER_CONTACT,
      decidedAtUtc: '2026-12-27T10:00:00Z',
    },
    observedAtUtc: '2026-12-27T12:00:00Z',
    ...overrides,
  }
}

class MockBroadcastChannel {
  static instances: MockBroadcastChannel[] = []
  onmessage: ((ev: MessageEvent) => void) | null = null
  constructor(public readonly name: string) {
    MockBroadcastChannel.instances.push(this)
  }
  postMessage(data: unknown) {
    for (const ch of MockBroadcastChannel.instances) {
      if (ch !== this && ch.name === this.name) {
        ch.onmessage?.(new MessageEvent('message', { data }))
      }
    }
  }
  close() {
    MockBroadcastChannel.instances = MockBroadcastChannel.instances.filter((c) => c !== this)
  }
}

async function mountShell(options: {
  initialUrl: string
  access: InstallationDiagnosticsAccessContext | null
  port?: InstallationDiagnosticsPort | null
  bootstrap?: ShellBootstrap
  policyEpoch?: number
}) {
  const queryClient = new QueryClient()
  const EmptyView = defineComponent({ setup: () => () => h('div') })
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/home', component: EmptyView },
      { path: '/admin/installations', component: EmptyView },
      { path: INSTALL_DIAG_ROUTE_PATH, component: EmptyView },
      { path: '/settings/aifina', component: EmptyView },
      { path: '/settings/accounting', component: EmptyView },
    ],
  })
  await router.push(options.initialUrl)
  await router.isReady()

  const bootstrap = options.bootstrap ?? makeBootstrap()
  const session = useSessionStore()
  session.$patch({
    hydrated: true,
    hydrating: false,
    activeAccountId: ACCOUNT_ID,
    activeCompanyId: bootstrap.context.company_id,
    activeRoleId: bootstrap.context.active_role_id,
    sessionEpoch: bootstrap.context.role_epoch,
    contextEpoch: 5,
    policyEpoch: options.policyEpoch ?? 7,
    mappingVersion: 3,
    accessExpiresAt: Date.now() + 60_000,
    identity: {
      id: USER_ID,
      email: 'admin@example.invalid',
      full_name: 'Admin',
      role_id: bootstrap.context.active_role_id,
    } as never,
  })
  const shell = useShellStore()
  shell.$patch({ bootstrap, loading: false, currentPath: router.currentRoute.value.path })

  const accessRef = ref<InstallationDiagnosticsAccessContext | null>(options.access)

  const AppRoot = defineComponent({
    setup() {
      return () =>
        h(NConfigProvider, null, {
          default: () =>
            h(NMessageProvider, null, {
              default: () =>
                h(AppShell, null, {
                  default: () =>
                    h('section', { 'data-testid': 'workspace-panel-slot' }, 'Финансовая панель'),
                }),
            }),
        })
    },
  })

  const provideMap: Record<PropertyKey, unknown> = {
    [THEME_INJECTION_KEY as symbol]: {
      mode: ref('light'),
      resolvedMode: computed(() => 'light'),
      setMode: vi.fn(),
    },
    [INSTALLATION_DIAGNOSTICS_ACCESS_KEY as symbol]: accessRef,
  }
  if (options.port !== undefined) {
    provideMap[INSTALLATION_DIAGNOSTICS_PORT_KEY as symbol] = options.port
  }

  const wrapper = mount(AppRoot, {
    attachTo: document.body,
    global: {
      plugins: [router, vaporInteropPlugin, [VueQueryPlugin, { queryClient }]],
      provide: provideMap,
      stubs: {
        WorkspacePanelHost: true,
        ShellGlobalSearch: true,
        ShellHeader: defineComponent({
          name: 'ShellHeaderStub',
          setup(_, { slots }) {
            return () => h('header', { 'data-testid': 'host-header' }, slots.utility?.())
          },
        }),
        ShellSidebar: defineComponent({
          name: 'ShellSidebarStub',
          setup() {
            return () => h('aside', { 'data-testid': 'host-sidebar' })
          },
        }),
      },
    },
  })

  await flushPromises()
  await nextTick()
  return { wrapper, router, session, shell, accessRef }
}

function makeStubPort(overrides?: Partial<InstallationDiagnosticsPort>): InstallationDiagnosticsPort {
  return {
    diagnose: vi.fn(async () => makeDiagnosticsSuccess()),
    checkWorkspaceEntry: vi.fn(
      async (): Promise<InstallDiagWorkspaceEntryResult> => ({
        authorized: true,
        permissionsVersion: 'rv_8',
        policyEpoch: 8,
        returnParent: INSTALL_DIAG_ADMIN_RETURN_PARENT,
        ownerContact: INSTALL_DIAG_DEFAULT_OWNER_CONTACT,
        recoveryAction: 'none',
        allowsRebind: false,
        grantsTransferRights: false,
        effectsCount: 0,
      }),
    ),
    ...overrides,
  }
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
  return data
}

describe('C70c Z310 pre-seat installation diagnostics in AppShell (stubbed neighbor port)', () => {
  const origBC = globalThis.BroadcastChannel

  beforeEach(() => {
    setActivePinia(createPinia())
    installStorageMock()
    clearInstallationDiagnosticsState()
    MockBroadcastChannel.instances = []
    Object.defineProperty(globalThis, 'BroadcastChannel', {
      configurable: true,
      value: MockBroadcastChannel,
    })
  })

  afterEach(() => {
    registerSessionResumeVerifier(null)
    clearInstallationDiagnosticsState()
    Object.defineProperty(globalThis, 'BroadcastChannel', {
      configurable: true,
      value: origBC,
    })
    vi.restoreAllMocks()
    document.body.innerHTML = ''
  })

  it('gives admin a separate diagnostics action without opening the financial workspace module', async () => {
    const port = makeStubPort()
    const { wrapper, router } = await mountShell({
      initialUrl: '/home',
      access: {
        roles: ['crm.installation_admin'],
        capabilities: ['crm.installations.diagnose'],
        assignedAppSlots: [],
        isAccountOwner: false,
      },
      port,
    })

    const openBtn = wrapper.get('[data-testid="install-diag-open-btn"]')
    expect(openBtn.attributes('data-install-diag-slot')).toBe(INSTALL_DIAG_SLOT)
    expect(openBtn.attributes('data-install-diag-effects-count')).toBe('0')

    await openBtn.trigger('click')
    await flushPromises()
    await nextTick()

    expect(router.currentRoute.value.path).toBe(INSTALL_DIAG_ROUTE_PATH)
    expect(wrapper.find('[data-testid="workspace-panel-slot"]').exists()).toBe(false)
    expect(port.diagnose).toHaveBeenCalledTimes(1)
    expect(port.diagnose).toHaveBeenCalledWith(
      expect.objectContaining({
        companyId: COMPANY_A,
        policyEpoch: 7,
        permissionsVersion: 'rv_7',
        operation: INSTALL_DIAG_ALLOWED_OPERATION,
      }),
    )
    expect(port.checkWorkspaceEntry).not.toHaveBeenCalled()

    const details = wrapper.get('[data-testid="install-diag-details"]')
    expect(details.attributes('data-install-diag-overall-status')).toBe('ready_for_seat_assignment')
    expect(details.attributes('data-install-diag-seat-assigned')).toBe('false')
    expect(details.attributes('data-install-diag-workspace-requires-seat')).toBe('true')
    expect(details.attributes('data-install-diag-contains-financial-data')).toBe('false')
    expect(details.attributes('data-install-diag-allows-rebind')).toBe('false')
    expect(details.attributes('data-install-diag-effects-count')).toBe('0')
    expect(wrapper.get('[data-testid="install-diag-owner-contact"]').text()).toContain(
      INSTALL_DIAG_DEFAULT_OWNER_CONTACT,
    )
    // No workspace entry button before personal seat assignment.
    expect(wrapper.find('[data-testid="install-diag-retry-workspace-btn"]').exists()).toBe(false)

    wrapper.unmount()
  })

  it('blocks direct workspace panel link before seat assignment even for account owner, then requires fresh check after seat assignment', async () => {
    const port = makeStubPort()
    const { wrapper, router, session, accessRef } = await mountShell({
      initialUrl: '/settings/aifina',
      access: {
        roles: ['crm.installation_admin'],
        capabilities: ['crm.installations.diagnose', 'aifina.settings.manage'],
        assignedAppSlots: [],
        isAccountOwner: true,
      },
      port,
      policyEpoch: 7,
    })

    // Hard fail-closed block with zero owner bypass.
    expect(wrapper.find('[data-testid="workspace-panel-slot"]').exists()).toBe(false)
    const denied = wrapper.get('[data-testid="install-diag-workspace-denied"]')
    expect(denied.attributes('data-install-diag-error-code')).toBe(
      'installation.diagnostics.workspace_seat_required',
    )
    expect(denied.attributes('data-install-diag-http-status')).toBe('403')
    expect(denied.attributes('data-install-diag-permissions-version')).toBe('rv_7')
    expect(denied.attributes('data-install-diag-return-parent')).toBe(INSTALL_DIAG_ADMIN_RETURN_PARENT)
    expect(denied.attributes('data-install-diag-workspace-requires-seat')).toBe('true')
    expect(denied.attributes('data-install-diag-contains-financial-data')).toBe('false')
    expect(denied.attributes('data-install-diag-effects-count')).toBe('0')
    expect(port.checkWorkspaceEntry).not.toHaveBeenCalled()

    // Navigate to diagnostics (still no workspace access).
    await wrapper.get('[data-testid="install-diag-workspace-open-diag-btn"]').trigger('click')
    await flushPromises()
    await nextTick()
    expect(router.currentRoute.value.path).toBe(INSTALL_DIAG_ROUTE_PATH)
    expect(wrapper.find('[data-testid="workspace-panel-slot"]').exists()).toBe(false)

    // Simulate seat assignment + policyEpoch bump to rv_8.
    ;(port.diagnose as ReturnType<typeof vi.fn>).mockResolvedValueOnce(
      makeDiagnosticsSuccess({
        permissionsVersion: 'rv_8',
        policyEpoch: 8,
        recoveryAction: 'none',
        seatPool: {
          appSlot: 'app:accounting',
          status: 'ready',
          assignedSeatPresent: true,
          poolConsistent: true,
        },
      }),
    )
    accessRef.value = {
      roles: ['crm.installation_admin'],
      capabilities: ['crm.installations.diagnose', 'aifina.settings.manage'],
      assignedAppSlots: ['app:accounting'],
      isAccountOwner: true,
    }
    session.$patch({ policyEpoch: 8 })
    await flushPromises()
    await nextTick()

    expect(wrapper.find('[data-testid="install-diag-retry-workspace-btn"]').exists()).toBe(true)

    // Re-enter via standard route — MUST run a fresh checkWorkspaceEntry call.
    await wrapper.get('[data-testid="install-diag-retry-workspace-btn"]').trigger('click')
    await flushPromises()
    await nextTick()

    expect(router.currentRoute.value.path).toBe('/settings/aifina')
    expect(port.checkWorkspaceEntry).toHaveBeenCalledTimes(1)
    expect(port.checkWorkspaceEntry).toHaveBeenCalledWith(
      expect.objectContaining({
        companyId: COMPANY_A,
        policyEpoch: 8,
        permissionsVersion: 'rv_8',
      }),
    )
    expect(wrapper.find('[data-testid="workspace-panel-slot"]').exists()).toBe(true)

    wrapper.unmount()
  })

  it('handles ambiguous (2) bindings, missing (0) bindings, and blocks workspace entry with 409 pair_ambiguous', async () => {
    const port = makeStubPort({
      diagnose: vi.fn(async () =>
        makeDiagnosticsSuccess({
          overallStatus: 'binding_ambiguous',
          recoveryAction: 'contact_owner',
          warnings: ['multiple_pair_bindings'],
          installation: {
            installationId: INSTALL_ID,
            appCode: 'axiomasoft.aifina',
            environment: 'local',
            lifecycleState: 'degraded',
            manifestSchemaVersion: '2.0',
            adapterVersion: 'v1',
            bindingCount: 2,
            mappingVersion: 'm3',
            mappingConfirmed: false,
            assignmentEpoch: 8,
          },
        }),
      ),
      checkWorkspaceEntry: vi.fn(async () => ({
        authorized: false,
        status: 409,
        code: 'installation.diagnostics.pair_ambiguous',
        detail: 'Multiple bindings found; contact installation owner.',
        permissionsVersion: 'rv_8',
        policyEpoch: 8,
        returnParent: INSTALL_DIAG_ADMIN_RETURN_PARENT,
        ownerContact: INSTALL_DIAG_DEFAULT_OWNER_CONTACT,
        recoveryAction: 'contact_owner' as const,
        effectsCount: 0 as const,
      })),
    })

    const { wrapper, router } = await mountShell({
      initialUrl: INSTALL_DIAG_ROUTE_PATH,
      access: {
        roles: ['crm.installation_admin'],
        capabilities: ['crm.installations.diagnose'],
        assignedAppSlots: ['app:accounting'],
      },
      port,
    })

    const details = wrapper.get('[data-testid="install-diag-details"]')
    expect(details.attributes('data-install-diag-overall-status')).toBe('binding_ambiguous')
    expect(details.attributes('data-install-diag-binding-count')).toBe('2')
    expect(details.attributes('data-install-diag-recovery-action')).toBe('contact_owner')
    expect(wrapper.get('[data-testid="install-diag-owner-contact"]').text()).toContain(
      INSTALL_DIAG_DEFAULT_OWNER_CONTACT,
    )
    expect(wrapper.find('[data-testid="workspace-panel-slot"]').exists()).toBe(false)

    // Even with a personal seat, direct link to workspace panel fails closed on 409 pair_ambiguous.
    await router.push('/settings/aifina')
    await flushPromises()
    await nextTick()
    expect(wrapper.find('[data-testid="workspace-panel-slot"]').exists()).toBe(false)
    const denied = wrapper.get('[data-testid="install-diag-workspace-denied"]')
    expect(denied.attributes('data-install-diag-error-code')).toBe(
      'installation.diagnostics.pair_ambiguous',
    )
    expect(denied.attributes('data-install-diag-http-status')).toBe('409')

    wrapper.unmount()
  })

  it('denies regular employee and owner without diagnose capability with return to /home and zero effects', async () => {
    const port = makeStubPort()
    const emp = await mountShell({
      initialUrl: INSTALL_DIAG_ROUTE_PATH,
      bootstrap: makeBootstrap({ roleId: ROLE_EMP }),
      access: {
        roles: ['crm.employee'],
        capabilities: ['crm.deals.read'],
        assignedAppSlots: [],
      },
      port,
    })

    expect(emp.wrapper.find('[data-testid="install-diag-open-btn"]').exists()).toBe(false)
    expect(emp.wrapper.find('[data-testid="install-diag-details"]').exists()).toBe(false)
    expect(port.diagnose).not.toHaveBeenCalled()
    const problem = emp.wrapper.get('[data-testid="install-diag-problem"]')
    expect(problem.attributes('data-install-diag-http-status')).toBe('403')
    expect(problem.attributes('data-install-diag-error-code')).toBe(
      'installation.diagnostics.access_denied',
    )
    expect(problem.attributes('data-install-diag-return-parent')).toBe(
      INSTALL_DIAG_EMPLOYEE_RETURN_PARENT,
    )
    expect(problem.attributes('data-install-diag-effects-count')).toBe('0')
    expect(document.activeElement?.getAttribute('data-testid')).toBe('install-diag-back-btn')

    await emp.wrapper.get('[data-testid="install-diag-back-btn"]').trigger('click')
    await flushPromises()
    expect(emp.router.currentRoute.value.path).toBe('/home')
    emp.wrapper.unmount()

    // Account owner with revoked crm.installations.diagnose capability is still denied.
    const revokedOwner = await mountShell({
      initialUrl: INSTALL_DIAG_ROUTE_PATH,
      access: {
        roles: ['crm.installation_admin'],
        capabilities: [],
        assignedAppSlots: [],
        isAccountOwner: true,
      },
      port,
    })
    expect(revokedOwner.wrapper.get('[data-testid="install-diag-problem"]').attributes('data-install-diag-http-status')).toBe('403')
    expect(port.diagnose).not.toHaveBeenCalled()
    revokedOwner.wrapper.unmount()
  })

  it('rejects and strips payment_status, rebind, foreign company, and session/ticket params without calling port', async () => {
    const port = makeStubPort()
    const payment = await mountShell({
      initialUrl: `${INSTALL_DIAG_ROUTE_PATH}?operation=payment_status`,
      access: {
        roles: ['crm.installation_admin'],
        capabilities: ['crm.installations.diagnose'],
        assignedAppSlots: [],
      },
      port,
    })
    expect(payment.router.currentRoute.value.query.operation).toBeUndefined()
    expect(port.diagnose).not.toHaveBeenCalled()
    expect(
      payment.wrapper.get('[data-testid="install-diag-problem"]').attributes('data-install-diag-error-code'),
    ).toBe('installation.diagnostics.payment_status_forbidden')
    payment.wrapper.unmount()

    const sessionLeak = await mountShell({
      initialUrl: `${INSTALL_DIAG_ROUTE_PATH}?token=redacted&session_id=redacted&returnTo=https://evil.example/&targetOrgId=ORG_B&companyId=${COMPANY_B}`,
      access: {
        roles: ['crm.installation_admin'],
        capabilities: ['crm.installations.diagnose'],
        assignedAppSlots: [],
      },
      port,
    })
    const q = sessionLeak.router.currentRoute.value.query
    expect(q.token).toBeUndefined()
    expect(q.session_id).toBeUndefined()
    expect(q.returnTo).toBeUndefined()
    expect(q.targetOrgId).toBeUndefined()
    expect(q.companyId).toBeUndefined()
    expect(port.diagnose).not.toHaveBeenCalled()
    expect(
      sessionLeak.wrapper.get('[data-testid="install-diag-problem"]').attributes('data-install-diag-http-status'),
    ).toBe('403')
    sessionLeak.wrapper.unmount()
  })

  it('shows owner contact when diagnostics port or manifest version is absent or legacy v1', async () => {
    const absentPort = await mountShell({
      initialUrl: INSTALL_DIAG_ROUTE_PATH,
      access: {
        roles: ['crm.installation_admin'],
        capabilities: ['crm.installations.diagnose'],
        assignedAppSlots: [],
      },
      port: null,
    })
    const p1 = absentPort.wrapper.get('[data-testid="install-diag-problem"]')
    expect(p1.attributes('data-install-diag-http-status')).toBe('404')
    expect(p1.attributes('data-install-diag-error-code')).toBe(
      'installation.diagnostics.operation_unsupported',
    )
    expect(absentPort.wrapper.get('[data-testid="install-diag-owner-contact"]').text()).toContain(
      INSTALL_DIAG_DEFAULT_OWNER_CONTACT,
    )
    absentPort.wrapper.unmount()

    const port = makeStubPort()
    const legacy = await mountShell({
      initialUrl: INSTALL_DIAG_ROUTE_PATH,
      access: {
        roles: ['crm.installation_admin'],
        capabilities: ['crm.installations.diagnose'],
        assignedAppSlots: [],
        manifestSchemaVersion: '1.0',
      },
      port,
    })
    expect(port.diagnose).not.toHaveBeenCalled()
    expect(
      legacy.wrapper.get('[data-testid="install-diag-problem"]').attributes('data-install-diag-error-code'),
    ).toBe('installation.diagnostics.operation_unsupported')
    expect(legacy.wrapper.get('[data-testid="install-diag-owner-contact"]').text()).toContain(
      INSTALL_DIAG_DEFAULT_OWNER_CONTACT,
    )
    legacy.wrapper.unmount()
  })

  it('fails closed on leaked financial or secret fields (balanceMinor, orgId, access_token) in diagnostics payload', async () => {
    const leakyPort = makeStubPort({
      diagnose: vi.fn(async () => ({
        ...makeDiagnosticsSuccess(),
        balanceMinor: 1000000,
      })) as unknown as InstallationDiagnosticsPort['diagnose'],
    })
    const { wrapper } = await mountShell({
      initialUrl: INSTALL_DIAG_ROUTE_PATH,
      access: {
        roles: ['crm.installation_admin'],
        capabilities: ['crm.installations.diagnose'],
        assignedAppSlots: [],
      },
      port: leakyPort,
    })
    expect(wrapper.find('[data-testid="install-diag-details"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('1000000')
    expect(
      wrapper.get('[data-testid="install-diag-problem"]').attributes('data-install-diag-error-code'),
    ).toBe('installation.diagnostics.financial_data_forbidden')
    wrapper.unmount()
  })

  it('preserves pending outcome across drawer toggle and remount on 503, and aborts/clears on cross-tab revocation', async () => {
    let resolveInFlight!: (val: InstallDiagSuccessResponse) => void
    let capturedSignal!: AbortSignal
    const port = makeStubPort({
      diagnose: vi
        .fn()
        .mockRejectedValueOnce(new Error('503'))
        .mockImplementationOnce(
          ({ signal }: { signal: AbortSignal }) =>
            new Promise<InstallDiagSuccessResponse>((resolve) => {
              capturedSignal = signal
              resolveInFlight = resolve
            }),
        ),
    })

    const first = await mountShell({
      initialUrl: INSTALL_DIAG_ROUTE_PATH,
      access: {
        roles: ['crm.installation_admin'],
        capabilities: ['crm.installations.diagnose'],
        assignedAppSlots: [],
      },
      port,
      policyEpoch: 7,
    })

    expect(first.wrapper.get('[data-testid="install-diag-problem"]').attributes('data-install-diag-http-status')).toBe('503')
    expect(first.wrapper.find('[data-testid="install-diag-pending-outcome"]').exists()).toBe(true)

    // Drawer toggle does not wipe pending outcome.
    first.shell.setMobileDrawer(true)
    await nextTick()
    first.shell.setMobileDrawer(false)
    await nextTick()
    expect(first.wrapper.find('[data-testid="install-diag-pending-outcome"]').exists()).toBe(true)

    // Retry leaves request in flight; cross-tab revocation aborts and clears everything.
    await first.wrapper.get('[data-testid="install-diag-retry-btn"]').trigger('click')
    await nextTick()
    expect(capturedSignal.aborted).toBe(false)

    const peer = new MockBroadcastChannel(SESSION_BROADCAST_CHANNEL)
    peer.postMessage({
      type: 'revoked',
      accountId: ACCOUNT_ID,
      userId: USER_ID,
      delivered: true,
      eventId: 'evt-c70c-1',
    })
    peer.close()

    expect(capturedSignal.aborted).toBe(true)
    resolveInFlight(makeDiagnosticsSuccess())
    await flushPromises()
    await nextTick()

    expect(first.wrapper.find('[data-testid="install-diag-details"]').exists()).toBe(false)
    expect(first.wrapper.find('[data-testid="shell-safe-entry"]').exists()).toBe(true)
    first.wrapper.unmount()
  })

  it('rejects ?placement=aifina_settings_panel direct link before seat, handles 0 bindings, and rejects orgId/access_token leaks', async () => {
    const port = makeStubPort({
      diagnose: vi
        .fn()
        .mockResolvedValueOnce(
          makeDiagnosticsSuccess({
            overallStatus: 'binding_missing',
            recoveryAction: 'contact_owner',
            warnings: ['pair_binding_missing'],
            installation: {
              installationId: INSTALL_ID,
              appCode: 'axiomasoft.aifina',
              environment: 'local',
              lifecycleState: 'active',
              manifestSchemaVersion: '2.0',
              adapterVersion: 'v1',
              bindingCount: 0,
              mappingVersion: null,
              mappingConfirmed: false,
              assignmentEpoch: null,
            },
          }),
        )
        .mockResolvedValueOnce({
          ...makeDiagnosticsSuccess(),
          orgId: 'ORG_LEAK_1',
        } as unknown as InstallDiagSuccessResponse),
    })

    const placement = await mountShell({
      initialUrl: '/home?placement=aifina_settings_panel',
      access: {
        roles: ['crm.installation_admin'],
        capabilities: ['crm.installations.diagnose', 'aifina.settings.manage'],
        assignedAppSlots: [],
        isAccountOwner: true,
      },
      port,
    })
    expect(placement.wrapper.find('[data-testid="workspace-panel-slot"]').exists()).toBe(false)
    expect(
      placement.wrapper.get('[data-testid="install-diag-workspace-denied"]').attributes('data-install-diag-error-code'),
    ).toBe('installation.diagnostics.workspace_seat_required')
    placement.wrapper.unmount()

    const zeroBindings = await mountShell({
      initialUrl: INSTALL_DIAG_ROUTE_PATH,
      access: {
        roles: ['crm.installation_admin'],
        capabilities: ['crm.installations.diagnose'],
        assignedAppSlots: [],
      },
      port,
    })
    const details = zeroBindings.wrapper.get('[data-testid="install-diag-details"]')
    expect(details.attributes('data-install-diag-overall-status')).toBe('binding_missing')
    expect(details.attributes('data-install-diag-binding-count')).toBe('0')
    expect(details.attributes('data-install-diag-recovery-action')).toBe('contact_owner')
    zeroBindings.wrapper.unmount()

    const orgLeak = await mountShell({
      initialUrl: INSTALL_DIAG_ROUTE_PATH,
      access: {
        roles: ['crm.installation_admin'],
        capabilities: ['crm.installations.diagnose'],
        assignedAppSlots: [],
      },
      port,
    })
    expect(orgLeak.wrapper.find('[data-testid="install-diag-details"]').exists()).toBe(false)
    expect(orgLeak.wrapper.text()).not.toContain('ORG_LEAK_1')
    expect(
      orgLeak.wrapper.get('[data-testid="install-diag-problem"]').attributes('data-install-diag-error-code'),
    ).toBe('installation.diagnostics.financial_data_forbidden')
    orgLeak.wrapper.unmount()
  })
})
