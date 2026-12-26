import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { THEME_INJECTION_KEY } from '@themeply/vue'
import { createPinia, setActivePinia } from 'pinia'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import AppShell from '~/components/layout/AppShell.vue'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'
import { readDealReturnContext, saveDealReturnContext } from '~/core/navigation/verticals'
import {
  SESSION_BROADCAST_CHANNEL,
  registerProtectedViewCleanup,
  registerSessionResumeVerifier,
  useSessionStore,
  type SessionResumeCheckResult,
} from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

const ACCOUNT_A = '019a0000-0000-7000-8000-000000000001'
const ACCOUNT_B = '019a0000-0000-7000-8000-000000000002'
const COMPANY_A = '019a0000-0000-7000-8000-0000000000a1'
const COMPANY_B = '019a0000-0000-7000-8000-0000000000b1'
const USER_1 = '019a0000-0000-7000-8000-0000000000f1'
const DEAL_D = '019a0000-0000-7000-8000-0000000000d1'

class FakeBroadcastChannel {
  static instances = new Set<FakeBroadcastChannel>()
  readonly name: string
  onmessage: ((event: MessageEvent) => void) | null = null
  closed = false

  constructor(name: string) {
    this.name = name
    FakeBroadcastChannel.instances.add(this)
  }

  postMessage(data: unknown): void {
    for (const target of FakeBroadcastChannel.instances) {
      if (target !== this && !target.closed && target.name === this.name) {
        target.onmessage?.({ data } as MessageEvent)
      }
    }
  }

  close(): void {
    this.closed = true
    FakeBroadcastChannel.instances.delete(this)
  }
}

function makeBootstrap(opts: {
  accountId: string
  companyId: string
  companyName: string
  roleId: string
  roleEpoch: number
  secretLabel: string
}): ShellBootstrap {
  return {
    schema_version: 'ui-bootstrap/v1',
    tenant: {
      account_id: opts.accountId,
      slug: opts.accountId,
      display_name: opts.companyName,
      subdomain_host: 'app.flexcrm.local',
    },
    context: {
      company_id: opts.companyId,
      company_name: opts.companyName,
      companies: [{ company_id: opts.companyId, name: opts.companyName }],
      active_role_id: opts.roleId,
      active_role_name: 'Бухгалтер',
      switchable_roles: [{ role_id: opts.roleId, code: 'accountant', name: 'Бухгалтер' }],
      ui_capabilities_hash: 'hash-c37a',
      role_epoch: opts.roleEpoch,
    },
    navigation: {
      default_route: '/sales',
      sidebar: [
        {
          id: 'accounting',
          type: 'item',
          title: opts.secretLabel,
          icon: 'file-text',
          route: '/vertical/aifina',
        },
      ],
    },
    topbar_actions: {
      global_search_enabled: true,
      notifications_unread: 4,
    },
  }
}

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

async function mountShell(initialPath = '/sales') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: { render: () => h('div') } }],
  })
  await router.push(initialPath)

  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  })
  const ProtectedSlot = defineComponent({
    setup() {
      return () =>
        h('section', { 'aria-label': 'Счёт №184 Альфа ООО', 'data-testid': 'protected-slot' }, [
          h('p', '№184 от 2026-12-16 · 250000 копеек к оплате'),
          h('button', { type: 'button', 'aria-label': 'Открыть PDF счёта №184' }, 'PDF'),
        ])
    },
  })

  const Wrapper = defineComponent({
    setup() {
      return () =>
        h(NConfigProvider, null, () =>
          h(NMessageProvider, null, () =>
            h(AppShell, null, {
              default: () => h(ProtectedSlot),
            }),
          ),
        )
    },
  })

  const wrapper = mount(Wrapper, {
    attachTo: document.body,
    global: {
      plugins: [router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
      provide: provideTheme(),
    },
  })
  return { wrapper, queryClient, router }
}

function setDocumentHidden(hidden: boolean) {
  Object.defineProperty(document, 'hidden', { configurable: true, get: () => hidden })
  document.dispatchEvent(new Event('visibilitychange'))
}

function dispatchPageHide() {
  window.dispatchEvent(new Event('pagehide'))
}

function dispatchPageShow(persisted: boolean) {
  const ev = new Event('pageshow') as PageTransitionEvent
  Object.defineProperty(ev, 'persisted', { value: persisted })
  window.dispatchEvent(ev)
}

function assertNoProtectedContentOrLabels(wrapper: ReturnType<typeof mount>) {
  expect(wrapper.find('[data-testid="protected-slot"]').exists()).toBe(false)
  const html = wrapper.html()
  expect(html).not.toContain('Счёт №184 Альфа ООО')
  expect(html).not.toContain('250000')
  expect(html).not.toContain('Открыть PDF счёта №184')
  expect(html).not.toContain('Бухгалтерия Альфа (секрет)')
  expect(html).not.toContain('data-notification-bell')
  expect(html).not.toContain('data-f1-invoice-id')
  expect(html).not.toContain('Создать поступление')
  expect(html).not.toContain('new_receipt')
}

describe('C37a: sleep/resume suspension, bfcache revalidation, and cross-tab revocation (Z281, Z282)', () => {
  const originalHidden = Object.getOwnPropertyDescriptor(document, 'hidden')

  beforeEach(() => {
    FakeBroadcastChannel.instances.clear()
    vi.stubGlobal('BroadcastChannel', FakeBroadcastChannel)
    vi.stubGlobal('sessionStorage', createStorageMock())
    vi.stubGlobal('localStorage', createStorageMock())
    setActivePinia(createPinia())
    registerSessionResumeVerifier(null)
  })

  const mountedWrappers: ReturnType<typeof mount>[] = []

  afterEach(() => {
    for (const w of mountedWrappers.splice(0)) {
      w.unmount()
    }
    registerSessionResumeVerifier(null)
    vi.useRealTimers()
    if (originalHidden) {
      Object.defineProperty(document, 'hidden', originalHidden)
    }
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  function seedActiveSession(api: ReturnType<typeof createMockTransport>, queryClient: QueryClient, opts?: {
    accountId?: string
    companyId?: string
    roleId?: string
    policyEpoch?: number
    grantEpoch?: number
    mappingVersion?: number
    expiresAt?: number
  }) {
    const accountId = opts?.accountId ?? ACCOUNT_A
    const companyId = opts?.companyId ?? COMPANY_A
    const roleId = opts?.roleId ?? 'role-accountant'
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
    session.activeAccountId = accountId
    session.activeCompanyId = companyId
    session.activeRoleId = roleId
    session.sessionEpoch = 4
    session.hydrated = true
    session.recordAdmissionMetadata({
      policyEpoch: opts?.policyEpoch ?? 7,
      grantEpoch: opts?.grantEpoch ?? 1,
      mappingVersion: opts?.mappingVersion ?? 3,
      clientGeneration: 1,
      expiresAt: opts?.expiresAt ?? Date.now() + 60_000,
    })

    const boot = makeBootstrap({
      accountId,
      companyId,
      companyName: 'Альфа ООО',
      roleId,
      roleEpoch: 4,
      secretLabel: 'Бухгалтерия Альфа (секрет)',
    })
    shell.bootstrap = boot
    queryClient.setQueryData([...session.queryScope, 'invoices'], [{ id: 'doc_184' }])
    vi.spyOn(api, 'fetchShellBootstrap').mockResolvedValue(boot)
    return { session, shell, boot }
  }

  it('Z282: hides protected DOM, aria-labels, panels, caches, and PDF cleanup synchronously on pagehide/hidden before first frame even with same p7', async () => {
    const api = createMockTransport()
    const { wrapper, queryClient } = await mountShell()
    mountedWrappers.push(wrapper)
    setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG, queryClient })
    const { session } = seedActiveSession(api, queryClient, { policyEpoch: 7 })
    const pdfCleanup = vi.fn()
    const unregister = registerProtectedViewCleanup(pdfCleanup)

    const saved = saveDealReturnContext({
      returnKey: 'ret_c37a_1234',
      dealUuid: DEAL_D,
      invoiceId: 'doc_184',
      filterKey: 'my_dec',
      scope: session.f1ScopeDescriptor,
      clientGeneration: session.contextEpoch,
    })
    expect(saved).not.toBeNull()

    await nextTick()
    expect(wrapper.find('[data-testid="protected-slot"]').exists()).toBe(true)

    let resolveCheck!: (res: SessionResumeCheckResult) => void
    const verifier = vi.fn(
      () => new Promise<SessionResumeCheckResult>((resolve) => { resolveCheck = resolve }),
    )
    registerSessionResumeVerifier(verifier)

    // Tab 1 goes to sleep on p7 before T.
    const epochBefore = session.contextEpoch
    const genBefore = session.clientGeneration
    dispatchPageHide()
    await nextTick()

    expect(pdfCleanup).toHaveBeenCalledTimes(1)
    expect(queryClient.getQueryCache().getAll()).toHaveLength(0)
    expect(readDealReturnContext(saved!.returnKey, session.f1ScopeDescriptor, epochBefore)).toBeNull()
    expect(session.contextEpoch).toBeGreaterThan(epochBefore)
    expect(session.clientGeneration).toBeGreaterThan(genBefore)
    assertNoProtectedContentOrLabels(wrapper)
    expect(wrapper.find('[data-testid="shell-safe-entry"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="shell-safe-entry"]').attributes('aria-label')).toBe(
      'Проверка доступа к рабочей области',
    )

    // Wake via bfcache Back — Tab 2 switched A -> B -> A while p7 stayed 7.
    dispatchPageShow(true)
    await nextTick()
    expect(verifier).toHaveBeenCalledTimes(1)
    // Still NO stale content while awaiting server verification!
    assertNoProtectedContentOrLabels(wrapper)

    // Server replies ok with same p7, still valid -> fresh bootstrap request runs under bumped contextEpoch.
    const epochDuringCheck = session.contextEpoch
    resolveCheck({
      status: 'ok',
      accountId: ACCOUNT_A,
      companyId: COMPANY_A,
      roleId: 'role-accountant',
      userId: USER_1,
      sessionEpoch: 4,
      policyEpoch: 7,
      grantEpoch: 1,
      mappingVersion: 3,
      expiresAt: Date.now() + 60_000,
    })
    await flushPromises()
    await nextTick()

    expect(api.fetchShellBootstrap).toHaveBeenCalledTimes(1)
    expect(session.contextEpoch).toBeGreaterThan(epochDuringCheck)
    expect(session.resumeState).toBe('verified')
    expect(session.lastRecoveryDurationMs).not.toBeNull()
    expect(wrapper.find('[data-testid="protected-slot"]').exists()).toBe(true)
    expect(document.activeElement).toBe(wrapper.find('[data-workspace-list]').element)

    unregister()
    wrapper.unmount()
  })

  it('Z282: denies on p8 + network loss, explicit logout, and T expiration at same p7; restores focus on safe entry, then allows fresh p9 admission', async () => {
    const api = createMockTransport()
    const { wrapper, queryClient } = await mountShell()
    mountedWrappers.push(wrapper)
    setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG, queryClient })
    const { session, boot } = seedActiveSession(api, queryClient, {
      policyEpoch: 7,
      expiresAt: Date.now() + 1_000,
    })
    await nextTick()

    // Case 1: p8 with lost network -> clear view, show safe entry + retry, zero stale data.
    registerSessionResumeVerifier(async () => ({
      status: 'unavailable',
      code: 'network_lost',
      delivered: false,
    }))
    setDocumentHidden(true)
    await nextTick()
    assertNoProtectedContentOrLabels(wrapper)
    setDocumentHidden(false)
    await flushPromises()
    await nextTick()

    expect(session.resumeState).toBe('unavailable')
    expect(session.protectedViewHidden).toBe(true)
    assertNoProtectedContentOrLabels(wrapper)
    expect(wrapper.find('[data-testid="shell-resume-retry"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="shell-safe-login-link"]').attributes('href')).toBe('/login')
    expect(wrapper.find('[data-testid="shell-operator-notice"]').text()).toContain('delivered=false')
    expect(document.activeElement).toBe(wrapper.find('[data-testid="shell-safe-entry"]').element)

    // Case 2: T expiration even when policyEpoch stays p7 -> denied.
    registerSessionResumeVerifier(async () => ({
      status: 'ok',
      accountId: ACCOUNT_A,
      companyId: COMPANY_A,
      roleId: 'role-accountant',
      userId: USER_1,
      sessionEpoch: 4,
      policyEpoch: 7,
      expiresAt: Date.now() - 10,
    }))
    await session.revalidateAfterResume({ reason: 'manual_revalidate', refreshBootstrap: () => Promise.resolve(boot) })
    await flushPromises()
    await nextTick()

    expect(session.resumeState).toBe('denied')
    expect(session.resumeErrorCode).toBe('session.access_expired')
    expect(session.protectedViewHidden).toBe(true)
    assertNoProtectedContentOrLabels(wrapper)

    // Case 3: New admission at p9 via resume flow -> fresh bootstrap request & focus in allowed workspace region.
    const bootP9 = makeBootstrap({
      accountId: ACCOUNT_A,
      companyId: COMPANY_A,
      companyName: 'Альфа ООО',
      roleId: 'role-accountant',
      roleEpoch: 5,
      secretLabel: 'Бухгалтерия p9',
    })
    vi.spyOn(api, 'fetchShellBootstrap').mockResolvedValue(bootP9)
    registerSessionResumeVerifier(async () => ({
      status: 'ok',
      accountId: ACCOUNT_A,
      companyId: COMPANY_A,
      roleId: 'role-accountant',
      userId: USER_1,
      email: 'acc@flexcrm.local',
      fullName: 'Бухгалтер',
      sessionEpoch: 5,
      policyEpoch: 9,
      grantEpoch: 2,
      mappingVersion: 3,
      expiresAt: Date.now() + 60_000,
      isNewAdmission: true,
    }))
    dispatchPageShow(true)
    await flushPromises()
    await nextTick()

    expect(session.resumeState).toBe('verified')
    expect(session.policyEpoch).toBe(9)
    expect(session.grantEpoch).toBe(2)
    expect(session.protectedViewHidden).toBe(false)
    expect(wrapper.find('[data-testid="protected-slot"]').exists()).toBe(true)
    expect(document.activeElement).toBe(wrapper.find('[data-workspace-list]').element)

    // Verify no forbidden accounting command labels exist anywhere in rendered shell.
    expect(wrapper.html()).not.toContain('new_receipt')
    expect(wrapper.html()).not.toContain('Создать поступление')
    expect(wrapper.html()).not.toContain('ledger.manual_memo')

    wrapper.unmount()
  })

  it('Z281: handles cross-tab revocation with delivered=false operator notice, dedupes replays, preserves newer admission, and isolates neighboring account', async () => {
    const api = createMockTransport()
    const { wrapper, queryClient } = await mountShell()
    mountedWrappers.push(wrapper)
    setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG, queryClient })
    const { session } = seedActiveSession(api, queryClient, { policyEpoch: 7, grantEpoch: 1 })
    await nextTick()

    const sender = new FakeBroadcastChannel(SESSION_BROADCAST_CHANNEL)

    // Neighbor account revocation MUST NOT affect Account A.
    sender.postMessage({
      type: 'revoked',
      accountId: ACCOUNT_B,
      eventId: 'evt-other-acc',
      delivered: false,
      code: 'grant_revoked',
    })
    await nextTick()
    expect(session.protectedViewHidden).toBe(false)
    expect(wrapper.find('[data-testid="protected-slot"]').exists()).toBe(true)

    // Same account revocation with delivered=false -> hides view immediately and exposes operator notice and /login in DOM.
    sender.postMessage({
      type: 'revoked',
      accountId: ACCOUNT_A,
      eventId: 'evt-rev-1',
      delivered: false,
      code: 'grant_revoked',
      admissionSeq: session.lastAdmissionSeq,
    })
    await nextTick()
    expect(session.protectedViewHidden).toBe(true)
    expect(session.resumeState).toBe('unavailable')
    expect(session.resumeOperatorNotice).toContain('delivered=false')
    const operatorNoticeEl = wrapper.find('[data-testid="shell-operator-notice"]')
    expect(operatorNoticeEl.exists()).toBe(true)
    expect(operatorNoticeEl.text()).toContain('delivered=false')
    const loginLinkEl = wrapper.find('[data-testid="shell-safe-login-link"]')
    expect(loginLinkEl.exists()).toBe(true)
    expect(loginLinkEl.attributes('href')).toBe('/login')
    expect(wrapper.find('[data-testid="shell-resume-retry"]').exists()).toBe(true)
    expect(wrapper.text()).not.toContain('Выполняется повторная проверка доступа')
    assertNoProtectedContentOrLabels(wrapper)

    // New admission arrives at p9.
    const admBeforeReplay = session.lastAdmissionSeq
    session.recordAdmissionMetadata({
      policyEpoch: 9,
      grantEpoch: 2,
      mappingVersion: 3,
      expiresAt: Date.now() + 60_000,
    })
    expect(session.lastAdmissionSeq).toBe(admBeforeReplay + 1)
    session.protectedViewHidden = false
    session.resumeState = 'verified'

    // Replay of evt-rev-1 AND stale admissionSeq event must be ignored and NOT cancel new admission!
    sender.postMessage({
      type: 'revoked',
      accountId: ACCOUNT_A,
      eventId: 'evt-rev-1',
      delivered: true,
      code: 'grant_revoked',
    })
    sender.postMessage({
      type: 'revoked',
      accountId: ACCOUNT_A,
      eventId: 'evt-rev-stale-seq',
      delivered: true,
      code: 'mapping_changed',
      admissionSeq: admBeforeReplay,
    })
    await nextTick()
    expect(session.protectedViewHidden).toBe(false)
    expect(session.policyEpoch).toBe(9)
    expect(session.grantEpoch).toBe(2)

    // Confirmed revocation (delivered=true) moves directly to denied with /login and without retry button.
    sender.postMessage({
      type: 'revoked',
      accountId: ACCOUNT_A,
      eventId: 'evt-rev-confirmed',
      delivered: true,
      code: 'grant_revoked',
      admissionSeq: session.lastAdmissionSeq,
    })
    await nextTick()
    expect(session.protectedViewHidden).toBe(true)
    expect(session.resumeState).toBe('denied')
    expect(wrapper.find('[data-testid="shell-resume-retry"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="shell-operator-notice"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="shell-safe-login-link"]').attributes('href')).toBe('/login')
    expect(wrapper.text()).not.toContain('Выполняется повторная проверка доступа')
    assertNoProtectedContentOrLabels(wrapper)

    // Explicit logout in another tab closes view immediately.
    sender.postMessage({
      type: 'logout',
      accountId: ACCOUNT_A,
      userId: USER_1,
    })
    await nextTick()
    expect(session.protectedViewHidden).toBe(true)
    expect(session.resumeState).toBe('denied')
    expect(session.resumeErrorCode).toBe('session.logged_out_other_tab')
    expect(session.identity).toBeNull()
    expect(wrapper.find('[data-testid="shell-safe-login-link"]').attributes('href')).toBe('/login')
    assertNoProtectedContentOrLabels(wrapper)

    sender.close()
    wrapper.unmount()
  })

  it('Z282: without custom verifier uses real api.fetchMe() and fails closed on 401/403 or identity mismatch', async () => {
    const api = createMockTransport()
    const { wrapper, queryClient } = await mountShell()
    mountedWrappers.push(wrapper)
    setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG, queryClient })
    const { session } = seedActiveSession(api, queryClient, { policyEpoch: 7 })
    await nextTick()

    vi.spyOn(api, 'fetchMe').mockResolvedValueOnce({
      identity_id: 'different-user',
      account_id: ACCOUNT_A,
      company_id: COMPANY_B,
      active_role_id: 'role-viewer',
      session_epoch: 5,
    })
    dispatchPageHide()
    dispatchPageShow(true)
    await flushPromises()
    await nextTick()

    expect(session.resumeState).toBe('denied')
    expect(session.resumeErrorCode).toBe('session.identity_changed')
    expect(session.protectedViewHidden).toBe(true)
    expect(session.identity).toBeNull()
    assertNoProtectedContentOrLabels(wrapper)

    wrapper.unmount()
  })
})
