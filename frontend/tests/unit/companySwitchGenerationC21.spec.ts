import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { THEME_INJECTION_KEY } from '@themeply/vue'
import { createPinia, setActivePinia } from 'pinia'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('#app', () => ({
  defineNuxtRouteMiddleware: (guard: unknown) => guard,
  navigateTo: (target: unknown) => target,
  createError: (error: unknown) => error,
}))

import authGuard from '~/middleware/auth.global'
import AppShell from '~/components/layout/AppShell.vue'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'
import {
  clearAllDealReturnContexts,
  readDealReturnContext,
  saveDealReturnContext,
} from '~/core/navigation/verticals'
import {
  registerProtectedViewCleanup,
  registerSessionResumeVerifier,
  useSessionStore,
} from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

const ACCOUNT_A = '0195f000-0000-7000-8000-0000000000a1'
const ACCOUNT_B = '0195f000-0000-7000-8000-0000000000b1'
const COMPANY_A = '0195f000-0000-7000-8000-0000000000a2'
const COMPANY_B = '0195f000-0000-7000-8000-0000000000b2'
const USER_1 = '0195f000-0000-7000-8000-000000000001'
const DEAL_D = '0195f000-0000-7000-8000-0000000000d1'
const INSTALL_I = '0195f000-0000-7000-8000-000000000101'

function provideTheme() {
  const preference = ref('light')
  return {
    [THEME_INJECTION_KEY]: {
      preference,
      set: (v: string) => {
        preference.value = v
      },
    },
  }
}

function makeBootstrap(opts: {
  accountId: string
  companyId: string
  companyName: string
  roleId?: string
  roleEpoch?: number
}): ShellBootstrap {
  const roleId = opts.roleId ?? 'role-manager'
  return {
    schema_version: 'ui-bootstrap/v1',
    tenant: {
      account_id: opts.accountId,
      slug: opts.accountId === ACCOUNT_A ? 'alpha' : 'beta',
      display_name: opts.accountId === ACCOUNT_A ? 'Альфа Групп' : 'Бета Групп',
      subdomain_host: 'app.flexcrm.local',
    },
    context: {
      company_id: opts.companyId,
      company_name: opts.companyName,
      companies: [
        { company_id: COMPANY_A, name: 'Фирма А' },
        { company_id: COMPANY_B, name: 'Фирма Б' },
      ],
      active_role_id: roleId,
      active_role_name: 'Менеджер',
      switchable_roles: [
        { role_id: roleId, code: 'manager', name: 'Менеджер' },
        { role_id: 'role-accountant', code: 'accountant', name: 'Бухгалтер' },
      ],
      ui_capabilities_hash: `hash-${opts.companyId}`,
      role_epoch: opts.roleEpoch ?? 1,
    },
    navigation: {
      default_route: '/sales/deals',
      sidebar: [
        {
          id: 'aifina_main_nav',
          type: 'item',
          title: 'Первичные документы',
          icon: 'file',
          route: '/vertical/aifina',
        },
        {
          id: 'sales',
          type: 'item',
          title: 'Сделки',
          icon: 'briefcase',
          route: '/sales/deals',
        },
      ],
    },
    topbar_actions: {
      global_search_enabled: true,
      notifications_unread: 0,
    },
  }
}

function seedSession(opts?: {
  accountId?: string
  companyId?: string
  roleId?: string
  assignmentEpoch?: number
  policyEpoch?: number
  aifinaPolicyEpoch?: number
  grantEpoch?: number
  mappingVersion?: number
}) {
  const session = useSessionStore()
  const shell = useShellStore()
  const accountId = opts?.accountId ?? ACCOUNT_A
  const companyId = opts?.companyId ?? COMPANY_A
  const roleId = opts?.roleId ?? 'role-manager'
  session.identity = {
    id: USER_1,
    email: 'manager@flexcrm.local',
    fullName: 'Менеджер',
    avatarUrl: null,
    locale: 'ru-RU',
    timezone: 'Europe/Moscow',
  }
  session.accounts = [
    {
      account_id: ACCOUNT_A,
      slug: 'alpha',
      display_name: 'Альфа Групп',
      last_company_id: COMPANY_A,
      role_code: 'manager',
      status: 'active',
    },
    {
      account_id: ACCOUNT_B,
      slug: 'beta',
      display_name: 'Бета Групп',
      last_company_id: COMPANY_B,
      role_code: 'manager',
      status: 'active',
    },
  ]
  session.activeAccountId = accountId
  session.activeCompanyId = companyId
  session.activeRoleId = roleId
  session.sessionEpoch = 2
  session.hydrated = true
  session.recordAdmissionMetadata({
    installationId: INSTALL_I,
    assignmentEpoch: opts?.assignmentEpoch ?? 7,
    policyEpoch: opts?.policyEpoch ?? 4,
    aifinaPolicyEpoch: opts?.aifinaPolicyEpoch ?? 7,
    grantEpoch: opts?.grantEpoch ?? 1,
    mappingVersion: opts?.mappingVersion ?? 3,
    clientGeneration: 1,
    expiresAt: Date.now() + 60_000,
  })
  shell.bootstrap = makeBootstrap({
    accountId,
    companyId,
    companyName: companyId === COMPANY_A ? 'Фирма А' : 'Фирма Б',
    roleId,
    roleEpoch: 2,
  })
  return { session, shell }
}

async function mountShell(queryClient: QueryClient, initialPath = '/vertical/aifina?section=primary_docs&direction=outgoing&period=2026-12') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: { render: () => h('div') } }],
  })
  await router.push(initialPath)
  const wrapper = mount(
    defineComponent({
      setup() {
        return () =>
          h(NConfigProvider, null, {
            default: () =>
              h(NMessageProvider, null, {
                default: () =>
                  h(AppShell, null, {
                    default: () =>
                      h('div', { 'data-testid': 'protected-slot' }, [
                        h('input', { 'data-testid': 'crm-draft-input', value: 'Черновик CRM А' }),
                        h('button', { 'data-f1-invoice-id': 'doc_184' }, 'Счёт №184'),
                      ]),
                  }),
              }),
          })
      },
    }),
    {
      attachTo: document.body,
      global: {
        plugins: [getActivePiniaForTest(), router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
        provide: provideTheme(),
        stubs: {
          NuxtLink: true,
          ShellGlobalSearch: true,
          WorkspacePanelHost: true,
        },
      },
    },
  )
  return { wrapper, router }
}

let activePinia: ReturnType<typeof createPinia>
function getActivePiniaForTest() {
  return activePinia
}

function makeMemoryStorage(): Storage {
  const map = new Map<string, string>()
  return {
    get length() {
      return map.size
    },
    getItem: (key: string) => map.get(key) ?? null,
    setItem: (key: string, value: string) => {
      map.set(key, String(value))
    },
    removeItem: (key: string) => {
      map.delete(key)
    },
    clear: () => {
      map.clear()
    },
    key: (index: number) => Array.from(map.keys())[index] ?? null,
  }
}

describe('C21a & C21b: company switch coordination, generation destruction, and fail-closed cleanup (Z256, Z267)', () => {
  const unregisters: Array<() => void> = []

  beforeEach(() => {
    vi.stubGlobal('localStorage', makeMemoryStorage())
    vi.stubGlobal('sessionStorage', makeMemoryStorage())
    clearAllDealReturnContexts()
    registerSessionResumeVerifier(null)
    activePinia = createPinia()
    setActivePinia(activePinia)
    setApiRuntime({ api: createMockTransport(), config: DEFAULT_RUNTIME_CONFIG })
    document.body.innerHTML = ''
  })

  afterEach(() => {
    while (unregisters.length > 0) {
      unregisters.pop()?.()
    }
    registerSessionResumeVerifier(null)
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  it('C21a Z267: cancel via CRM edit owner preserves input, scope, bootstrap and emits zero accounting commands', async () => {
    const api = createMockTransport()
    const queryClient = new QueryClient()
    setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG, queryClient })
    const { session, shell } = seedSession()
    const bootSpy = vi.spyOn(api, 'fetchShellBootstrap')
    const draftState = { note: 'Несохранённая правка в А' }

    unregisters.push(
      session.registerScopeEditOwner((target) => {
        expect(target).toMatchObject({ kind: 'company', accountId: ACCOUNT_A, companyId: COMPANY_B })
        return { decision: 'cancel', reason: 'user_cancelled' }
      }),
    )

    const epochBefore = session.contextEpoch
    const genBefore = session.clientGeneration
    const bootBefore = shell.bootstrap
    const res = await authGuard(
      { path: '/sales/deals', fullPath: `/sales/deals?workspace=${ACCOUNT_A}&company=${COMPANY_B}`, query: { workspace: ACCOUNT_A, company: COMPANY_B }, hash: '' } as never,
      { path: '/sales/deals', matched: [{}] } as never,
    )

    expect(res).toBe(false)
    expect(session.activeCompanyId).toBe(COMPANY_A)
    expect(session.contextEpoch).toBe(epochBefore)
    expect(session.clientGeneration).toBe(genBefore)
    expect(shell.bootstrap).toBe(bootBefore)
    expect(draftState.note).toBe('Несохранённая правка в А')
    expect(session.lastScopeSwitchStatus).toBe('cancelled')
    expect(session.lastScopeCommandsSent).toBe(0)
    expect(bootSpy).not.toHaveBeenCalled()
  })

  it('C21a: legacy sync scopeSwitchGuard blocks same-account company switch without wiping shell bootstrap', async () => {
    const api = createMockTransport()
    const queryClient = new QueryClient()
    setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG, queryClient })
    const { session, shell } = seedSession()
    const bootSpy = vi.spyOn(api, 'fetchShellBootstrap')
    const bootBefore = shell.bootstrap

    unregisters.push(session.registerScopeSwitchGuard(() => false))

    const ok = await shell.selectWorkspace(ACCOUNT_A, COMPANY_B)
    expect(ok).toBe(false)
    expect(session.activeCompanyId).toBe(COMPANY_A)
    expect(session.lastScopeSwitchStatus).toBe('cancelled')
    expect(shell.bootstrap).toBe(bootBefore)
    expect(bootSpy).not.toHaveBeenCalled()

    // Account switch cancel also must NOT call resetShell().
    const accountOk = await shell.selectWorkspace(ACCOUNT_B)
    expect(accountOk).toBe(false)
    expect(session.activeAccountId).toBe(ACCOUNT_A)
    expect(shell.bootstrap).toBe(bootBefore)
  })

  it('C21a: unknown save outcome does NOT auto-retry write, delegates reconciliation to owner, and blocks switch', async () => {
    const api = createMockTransport()
    const queryClient = new QueryClient()
    setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG, queryClient })
    const { session } = seedSession()
    const bootSpy = vi.spyOn(api, 'fetchShellBootstrap')
    const saveDraft = vi.fn(async () => 'unknown_outcome' as const)

    unregisters.push(
      session.registerScopeEditOwner(() => ({
        decision: 'save',
        save: saveDraft,
        owner: 'crm_deal_owner',
        operationId: 'op_save_a_1',
      })),
    )

    const res = await authGuard(
      { path: '/sales/deals', fullPath: `/sales/deals?workspace=${ACCOUNT_A}&company=${COMPANY_B}`, query: { workspace: ACCOUNT_A, company: COMPANY_B }, hash: '' } as never,
      { path: '/sales/deals', matched: [{}] } as never,
    )

    expect(res).toBe(false)
    expect(saveDraft).toHaveBeenCalledTimes(1)
    expect(session.activeCompanyId).toBe(COMPANY_A)
    expect(session.lastScopeSwitchStatus).toBe('unknown_outcome')
    expect(session.lastScopeCommandsSent).toBe(0)
    expect(session.pendingReconciliationRef).toMatchObject({
      owner: 'crm_deal_owner',
      operationId: 'op_save_a_1',
      fromCompanyId: COMPANY_A,
      fromAccountId: ACCOUNT_A,
    })
    expect(bootSpy).not.toHaveBeenCalled()
  })

  it('C21a: unknown company ID still fails with 403 and is not masked as cancel', async () => {
    const api = createMockTransport()
    setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG })
    seedSession()
    const session = useSessionStore()
    session.lastScopeSwitchStatus = 'cancelled'

    await expect(
      authGuard(
        { path: '/sales/deals', fullPath: `/sales/deals?workspace=${ACCOUNT_A}&company=unknown-co`, query: { workspace: ACCOUNT_A, company: 'unknown-co' }, hash: '' } as never,
        { path: '/sales/deals', matched: [{}] } as never,
      ),
    ).rejects.toMatchObject({ statusCode: 403 })
  })

  it('C21a: W07 forced revoke cannot be blocked or delayed by dirty CRM edit owner and preserves reconciliation ref', async () => {
    const api = createMockTransport()
    const queryClient = new QueryClient()
    setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG, queryClient })
    const { session } = seedSession()
    const { wrapper } = await mountShell(queryClient)

    const guard = vi.fn(() => false)
    const owner = vi.fn(() => ({ decision: 'cancel' as const }))
    unregisters.push(session.registerScopeSwitchGuard(guard))
    unregisters.push(session.registerScopeEditOwner(owner))

    session.pendingReconciliationRef = {
      owner: 'crm_deal_owner',
      operationId: 'op_pending_w07',
      fromCompanyId: COMPANY_A,
      fromAccountId: ACCOUNT_A,
      recordedAt: Date.now(),
    }
    const genBefore = session.clientGeneration
    const epochBefore = session.contextEpoch

    session.forceRevokeScope({ code: 'w07.access_revoked', notice: 'Доступ отозван.' })
    await nextTick()

    expect(guard).not.toHaveBeenCalled()
    expect(owner).not.toHaveBeenCalled()
    expect(session.protectedViewHidden).toBe(true)
    expect(session.resumeState).toBe('denied')
    expect(session.resumeErrorCode).toBe('w07.access_revoked')
    expect(session.lastScopeSwitchStatus).toBe('revoked')
    expect(session.lastScopeCommandsSent).toBe(0)
    expect(session.clientGeneration).toBeGreaterThan(genBefore)
    expect(session.contextEpoch).toBeGreaterThan(epochBefore)
    expect(session.pendingReconciliationRef?.operationId).toBe('op_pending_w07')
    expect(wrapper.find('[data-testid="protected-slot"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="shell-safe-entry"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="shell-safe-login-link"]').attributes('href')).toBe('/login')

    wrapper.unmount()
  })

  it('C21a & C21b Z267: after save, A -> B -> A isolates F2 filter, bumps generation, and rejects stale A response', async () => {
    const api = createMockTransport()
    const queryClient = new QueryClient()
    setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG, queryClient })
    const { session } = seedSession()
    const { wrapper, router } = await mountShell(
      queryClient,
      '/vertical/aifina?section=primary_docs&direction=outgoing&period=2026-12',
    )
    await flushPromises()

    const saveDraft = vi.fn(async () => 'saved' as const)
    unregisters.push(session.registerScopeEditOwner(() => ({ decision: 'save', save: saveDraft })))

    // Capture first A tuple and save a return context under first A.
    const firstATuple = session.c12ScopeTuple
    const savedReturn = saveDealReturnContext({
      returnKey: 'ret_c21_a1',
      dealUuid: DEAL_D,
      invoiceId: 'doc_184',
      filterKey: 'my_dec',
      scope: session.f1ScopeDescriptor,
      clientGeneration: session.contextEpoch,
    })
    expect(savedReturn).not.toBeNull()
    const shellVm = () => wrapper.findComponent(AppShell).vm as unknown as { f2NavContext: { period: string | null } }
    expect(shellVm().f2NavContext.period).toBe('2026-12')

    const bootSpy = vi.spyOn(api, 'fetchShellBootstrap').mockImplementation(async (ctx) =>
      makeBootstrap({
        accountId: ACCOUNT_A,
        companyId: ctx?.companyId ?? COMPANY_A,
        companyName: ctx?.companyId === COMPANY_B ? 'Фирма Б' : 'Фирма А',
        roleEpoch: 2,
      }),
    )

    // Switch A -> B: save runs once, B has NO A filter trace.
    queryClient.setQueryData([...session.queryScope, 'invoices'], [{ id: 'doc_184', company: COMPANY_A }])
    expect(await useShellStore().selectWorkspace(ACCOUNT_A, COMPANY_B)).toBe(true)
    await router.push('/vertical/aifina?section=primary_docs&direction=outgoing')
    await flushPromises()
    expect(saveDraft).toHaveBeenCalledTimes(1)
    expect(session.activeCompanyId).toBe(COMPANY_B)
    expect(session.clientGeneration).toBeGreaterThan(firstATuple.clientGeneration)
    expect(queryClient.getQueryCache().getAll()).toHaveLength(0)
    expect(shellVm().f2NavContext.period).toBeNull()

    // Old A response arrives during B -> rejected.
    expect(session.isScopeResponseCurrent(firstATuple)).toBe(false)

    // Switch B -> A (Back / fresh verification): second A has strictly higher generation than first A!
    expect(await useShellStore().selectWorkspace(ACCOUNT_A, COMPANY_A)).toBe(true)
    await router.push('/vertical/aifina?section=primary_docs&direction=outgoing')
    await flushPromises()
    expect(session.activeCompanyId).toBe(COMPANY_A)
    expect(session.contextEpoch).toBeGreaterThan(firstATuple.contextEpoch)
    expect(session.clientGeneration).toBeGreaterThan(firstATuple.clientGeneration)
    expect(bootSpy).toHaveBeenCalledTimes(2)

    // Even back in A with identical account/company/role/policy/sessionEpoch, first A response & return context are rejected!
    expect(session.isScopeResponseCurrent(firstATuple)).toBe(false)
    expect(readDealReturnContext('ret_c21_a1', session.f1ScopeDescriptor, firstATuple.contextEpoch)).toBeNull()
    expect(session.isScopeResponseCurrent(session.c12ScopeTuple)).toBe(true)

    wrapper.unmount()
  })

  it('C21b Z256: 7 -> 8 transition aborts old reads, rejects stale cursor/version 7, and isolates B', async () => {
    const api = createMockTransport()
    const queryClient = new QueryClient()
    setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG, queryClient })
    const { session, shell } = seedSession({ assignmentEpoch: 7, policyEpoch: 4, aifinaPolicyEpoch: 7 })

    const tupleAt7 = session.c12ScopeTuple
    let oldReadSignal!: AbortSignal
    const oldRead = queryClient.fetchQuery({
      queryKey: [...session.queryScope, 'addr7'],
      queryFn: ({ signal }) => {
        oldReadSignal = signal
        return new Promise(() => {})
      },
    })
    const rejectedOldRead = expect(oldRead).rejects.toThrow()

    // Transition 7 -> 8 invalidates previous generation before new context is exposed.
    session.recordAdmissionMetadata({ assignmentEpoch: 8 })
    await rejectedOldRead
    expect(oldReadSignal.aborted).toBe(true)
    expect(session.assignmentEpoch).toBe(8)
    expect(session.clientGeneration).toBeGreaterThan(tupleAt7.clientGeneration)
    expect(session.contextEpoch).toBeGreaterThan(tupleAt7.contextEpoch)
    expect(queryClient.getQueryCache().getAll()).toHaveLength(0)

    // Stale cursor/response from version 7 is rejected at version 8.
    expect(session.isScopeResponseCurrent({ cursorAssignmentEpoch: 7 })).toBe(false)
    expect(session.isScopeResponseCurrent(tupleAt7)).toBe(false)
    expect(session.isScopeResponseCurrent({ cursorAssignmentEpoch: 8 })).toBe(true)

    // Policy changes on either C12 side (c4 -> c5 or p7 -> p8) invalidate context separately.
    const genBeforeCrmPolicy = session.clientGeneration
    session.recordAdmissionMetadata({ policyEpoch: 5 })
    expect(session.clientGeneration).toBeGreaterThan(genBeforeCrmPolicy)
    expect(session.aifinaPolicyEpoch).toBe(7)

    const genBeforeAifinaPolicy = session.clientGeneration
    session.recordAdmissionMetadata({ aifinaPolicyEpoch: 8 })
    expect(session.clientGeneration).toBeGreaterThan(genBeforeAifinaPolicy)
    expect(session.policyEpoch).toBe(5)

    // B fed to same process gets clean context; replay of old task A is rejected.
    vi.spyOn(api, 'fetchShellBootstrap').mockResolvedValueOnce(
      makeBootstrap({ accountId: ACCOUNT_A, companyId: COMPANY_B, companyName: 'Фирма Б', roleEpoch: 2 }),
    )
    expect(await shell.selectWorkspace(ACCOUNT_A, COMPANY_B)).toBe(true)
    expect(session.isScopeResponseCurrent(tupleAt7)).toBe(false)
  })

  it('C21b: cleanup exception runs remaining cleanups in reverse order, poisons component without leaking secret, and stays closed until clean re-entry', async () => {
    const api = createMockTransport()
    const queryClient = new QueryClient()
    setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG, queryClient })
    const { session, shell } = seedSession()
    const { wrapper } = await mountShell(queryClient)

    const order: string[] = []
    const unregParent = registerProtectedViewCleanup(() => {
      order.push('parent')
    })
    const unregThrowing = registerProtectedViewCleanup(() => {
      order.push('middle-throw')
      throw new Error('SECRET_TOKEN_LEAK_12345')
    })
    const unregChild = registerProtectedViewCleanup(() => {
      order.push('child')
    })
    unregisters.push(unregParent, unregThrowing, unregChild)

    session.invalidateContext()
    await nextTick()

    expect(order).toEqual(['child', 'middle-throw', 'parent'])
    expect(session.cleanupPoisoned).toBe(true)
    expect(session.protectedViewHidden).toBe(true)
    expect(session.resumeState).toBe('denied')
    expect(session.resumeErrorCode).toBe('session.cleanup_failed')
    expect(shell.bootstrap).toBeNull()
    expect(wrapper.find('[data-testid="protected-slot"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="shell-safe-entry"]').exists()).toBe(true)
    expect(wrapper.text()).not.toContain('SECRET_TOKEN_LEAK_12345')
    expect(session.resumeOperatorNotice).not.toContain('SECRET_TOKEN_LEAK_12345')

    // Resume, switchAccount, switchRole, selectWorkspace, and fetchBootstrap all stay closed while poisoned.
    expect(await session.revalidateAfterResume()).toBe('denied')
    await expect(session.switchAccount(ACCOUNT_B)).rejects.toThrow('чистый вход')
    await expect(session.switchRole(COMPANY_B, 'role-accountant')).rejects.toThrow('чистый вход')
    expect(await shell.selectWorkspace(ACCOUNT_A, COMPANY_B)).toBe(false)
    await expect(shell.fetchBootstrap(true)).rejects.toThrow('чистый вход')

    // Even resetLocalState({ clearPoison: true }) stays poisoned if cleanup still fails.
    session.resetLocalState({ clearPoison: true })
    expect(session.cleanupPoisoned).toBe(true)

    // Remove the faulty cleanup -> clean re-entry succeeds.
    unregThrowing()
    session.resetLocalState({ clearPoison: true })
    expect(session.cleanupPoisoned).toBe(false)
    expect(session.lastCleanupErrorCode).toBeNull()

    wrapper.unmount()
  })
})
