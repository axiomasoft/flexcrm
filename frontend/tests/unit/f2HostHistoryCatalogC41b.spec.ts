import { THEME_INJECTION_KEY } from '@themeply/vue'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, h, inject, nextTick, ref, vaporInteropPlugin, type ComputedRef } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import AppShell from '~/components/layout/AppShell.vue'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'
import {
  buildF1ScopeKey,
  saveDealReturnContext,
} from '~/core/navigation/verticals'
import {
  SESSION_BROADCAST_CHANNEL,
  registerSessionResumeVerifier,
  useSessionStore,
} from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

const ACCOUNT_ID = '01940000-0000-7000-8000-000000000001'
const COMPANY_A = '01940000-0000-7000-8000-000000000002'
const COMPANY_B = '01940000-0000-7000-8000-000000000003'
const ROLE_PRIMARY = '01940000-0000-7000-8000-0000000000b1'
const ROLE_AUDITOR = '01940000-0000-7000-8000-0000000000b2'
const USER_ID = '01940000-0000-7000-8000-0000000000aa'
const DEAL_D = '01940000-0000-7000-8000-000000000012'

interface F2NavContextSnapshot {
  readonly catalogVersion: string
  readonly historyOwner: string
  readonly state: 'authorized' | 'denied' | 'hidden' | 'none'
  readonly routeKey: 'primary_docs' | null
  readonly period: string | null
  readonly direction: 'outgoing' | null
  readonly theme: 'light' | 'dark'
  readonly allowedLocalActions: readonly string[]
  readonly permissionsVersion: string
  readonly backPath: string
  readonly standaloneEntryPath: string
  readonly errorCode: string | null
  readonly effectsCount: 0
  readonly signal: AbortSignal | null
  readonly saveAllowedFilter: (filter: { period: string | null; direction: 'outgoing' }) => boolean
  readonly restoreAllowedFilter: () => { period: string | null; direction: 'outgoing' } | null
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

function makeBootstrap(options?: {
  companyId?: string
  roleId?: string
  roleName?: string
  roleEpoch?: number
  duplicateAifina?: boolean
  omitAifina?: boolean
}): ShellBootstrap {
  const companyId = options?.companyId ?? COMPANY_A
  const roleId = options?.roleId ?? ROLE_PRIMARY
  const roleEpoch = options?.roleEpoch ?? 1
  const aifinaEntry = {
    id: 'aifina_main_nav',
    type: 'item' as const,
    section_group: 'secondary' as const,
    title: 'Бухгалтерия',
    icon: 'landmark-ledger',
    route: '/vertical/aifina',
  }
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
      active_role_name: options?.roleName ?? 'Бухгалтер по первичке',
      switchable_roles: [],
      locale: 'ru-RU',
      timezone: 'Europe/Moscow',
      ui_capabilities_hash: options?.omitAifina ? 'hash-off' : 'hash-on',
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
        ...(options?.omitAifina ? [] : [aifinaEntry]),
        ...(options?.duplicateAifina
          ? [{ ...aifinaEntry, id: 'aifina_main_nav_dup' }]
          : []),
      ],
    },
    topbar_actions: { global_search_enabled: true, notifications_unread: 0 },
  }
}

async function mountShellAt(initialUrl: string, bootstrap = makeBootstrap()) {
  const queryClient = new QueryClient()
  const EmptyRouteView = defineComponent({
    name: 'EmptyRouteView',
    setup: () => () => h('div'),
  })
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/sales/deals', component: EmptyRouteView },
      { path: '/sales/deals/:id', component: EmptyRouteView },
      { path: '/vertical/aifina', component: EmptyRouteView },
      { path: '/vertical/aifina/:rest(.*)*', component: EmptyRouteView },
    ],
  })
  await router.push(initialUrl)
  await router.isReady()

  const session = useSessionStore()
  session.$patch({
    hydrated: true,
    hydrating: false,
    activeAccountId: ACCOUNT_ID,
    activeCompanyId: bootstrap.context.company_id,
    activeRoleId: bootstrap.context.active_role_id,
    sessionEpoch: bootstrap.context.role_epoch,
    contextEpoch: 5,
    policyEpoch: 7,
    mappingVersion: 3,
    accessExpiresAt: Date.now() + 60_000,
    identity: {
      id: USER_ID,
      email: 'accountant@example.test',
      full_name: 'Accountant',
      role_id: bootstrap.context.active_role_id,
    } as never,
  })
  const shell = useShellStore()
  shell.$patch({ bootstrap, loading: false, currentPath: router.currentRoute.value.path })

  let injectedContext: ComputedRef<F2NavContextSnapshot> | undefined
  const stubBalances = ref<string>('550000')
  const ChildProbe = defineComponent({
    name: 'ChildProbe',
    setup() {
      injectedContext = inject<ComputedRef<F2NavContextSnapshot>>('flexcrm:f2-nav-context')
      return () =>
        h('section', { 'data-testid': 'f2-stub-slot' }, [
          h('div', { 'data-testid': 'deal-f1-invoices-list', tabindex: '-1' }, [
            h('button', { 'data-f1-invoice-id': 'doc_183' }, '№183: 300000 RUB'),
            h('button', { 'data-f1-invoice-id': 'doc_184' }, '№184: 250000 RUB'),
          ]),
          h('output', { 'data-testid': 'z286-total-balance' }, stubBalances.value),
        ])
    },
  })

  const AppRoot = defineComponent({
    setup() {
      return () =>
        h(NConfigProvider, null, {
          default: () =>
            h(NMessageProvider, null, {
              default: () =>
                h(AppShell, null, {
                  default: () => h(ChildProbe),
                }),
            }),
        })
    },
  })

  const wrapper = mount(AppRoot, {
    attachTo: document.body,
    global: {
      plugins: [router, vaporInteropPlugin, [VueQueryPlugin, { queryClient }]],
      provide: {
        [THEME_INJECTION_KEY as symbol]: {
          mode: ref('light'),
          resolvedMode: computed(() => 'light'),
          setMode: vi.fn(),
        },
      },
      stubs: {
        WorkspacePanelHost: true,
        ShellGlobalSearch: true,
        ShellHeader: defineComponent({
          name: 'ShellHeaderStub',
          setup(_, { slots }) {
            return () => h('header', { 'data-testid': 'single-host-header' }, slots.utility?.())
          },
        }),
        ShellSidebar: defineComponent({
          name: 'ShellSidebarStub',
          setup() {
            return () =>
              h('aside', { 'data-testid': 'single-host-sidebar' }, [
                h('a', { 'data-sidebar-item': 'aifina_main_nav', href: '/vertical/aifina' }, 'Бухгалтерия'),
              ])
          },
        }),
      },
    },
  })

  await flushPromises()
  await nextTick()
  return {
    wrapper,
    router,
    session,
    shell,
    getContext: () => injectedContext?.value,
    setStubBalances: (v: string) => {
      stubBalances.value = v
    },
  }
}

describe('C41b Z286 host history integration with F2 navigation catalog', () => {
  let storageData: Map<string, string>
  const origBC = globalThis.BroadcastChannel

  beforeEach(() => {
    setActivePinia(createPinia())
    storageData = installStorageMock()
    document.documentElement.setAttribute('data-theme', 'dark')
    MockBroadcastChannel.instances = []
    Object.defineProperty(globalThis, 'BroadcastChannel', {
      configurable: true,
      value: MockBroadcastChannel,
    })
  })

  afterEach(() => {
    registerSessionResumeVerifier(null)
    document.documentElement.removeAttribute('data-theme')
    Object.defineProperty(globalThis, 'BroadcastChannel', {
      configurable: true,
      value: origBC,
    })
    vi.restoreAllMocks()
    document.body.innerHTML = ''
  })

  it('passes catalog period, direction, theme, abort signal, and single header/menu with Z286 balance 550000 RUB (stubbed neighbor)', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch')
    const { wrapper, getContext } = await mountShellAt(
      `/vertical/aifina?section=primary_docs&period=2026-12&direction=outgoing&deal=${DEAL_D}`,
    )

    expect(wrapper.findAll('header')).toHaveLength(1)
    expect(wrapper.findAll('[data-sidebar-item="aifina_main_nav"]')).toHaveLength(1)

    const main = wrapper.get('main')
    expect(main.attributes('data-f2-history-owner')).toBe('flexcrm_host')
    expect(main.attributes('data-f2-nav-state')).toBe('authorized')
    expect(main.attributes('data-f2-permissions-version')).toBe('p7')
    expect(main.attributes('data-f2-effects-count')).toBe('0')

    const ctx = getContext()!
    expect(ctx.catalogVersion).toBe('1.0')
    expect(ctx.historyOwner).toBe('flexcrm_host')
    expect(ctx.state).toBe('authorized')
    expect(ctx.routeKey).toBe('primary_docs')
    expect(ctx.period).toBe('2026-12')
    expect(ctx.direction).toBe('outgoing')
    expect(ctx.theme).toBe('dark')
    expect(ctx.allowedLocalActions).toEqual(['view', 'open', 'pdf'])
    expect(ctx.standaloneEntryPath).toBe('/app/accounting/invoices')
    expect(ctx.backPath).toBe(`/sales/deals/${DEAL_D}`)
    expect(ctx.signal?.aborted).toBe(false)
    expect(ctx.effectsCount).toBe(0)
    expect(wrapper.get('[data-testid="z286-total-balance"]').text()).toBe('550000')
    expect(fetchSpy).not.toHaveBeenCalled()

    wrapper.unmount()
  })

  it('aborts in-flight read synchronously on cross-tab role switch, hides old data, and restores allowed filter without ticket after re-admission', async () => {
    const { wrapper, session, shell, getContext } = await mountShellAt(
      `/vertical/aifina?section=primary_docs&period=2026-12&direction=outgoing&deal=${DEAL_D}`,
    )
    const inflightSignal = getContext()!.signal!
    expect(inflightSignal.aborted).toBe(false)

    // Cross-tab revocation arrives before async response completes
    const peerChannel = new MockBroadcastChannel(SESSION_BROADCAST_CHANNEL)
    peerChannel.postMessage({
      type: 'revoked',
      accountId: ACCOUNT_ID,
      userId: USER_ID,
      delivered: true,
      eventId: 'evt-c41b-1',
    })
    peerChannel.close()

    expect(inflightSignal.aborted).toBe(true)
    await nextTick()

    expect(wrapper.find('[data-testid="f2-stub-slot"]').exists()).toBe(false)
    const safeEntry = wrapper.get('[data-testid="shell-safe-entry"]')
    expect(safeEntry.attributes('data-f2-permissions-version')).toBe('p7')
    expect(safeEntry.attributes('data-f2-back-path')).toBe(`/sales/deals/${DEAL_D}`)
    expect(safeEntry.attributes('data-f2-effects-count')).toBe('0')
    expect(wrapper.get('[data-testid="f2-safe-standalone-link"]').attributes('href')).toBe(
      '/app/accounting/invoices',
    )

    // No ticket/token/session_id persisted in storage
    const storedBlob = JSON.stringify([...storageData.entries()])
    expect(storedBlob).not.toMatch(/token|ticket|session_id|jti|siblingToken/i)

    // Re-admission with bumped policyEpoch (p8) restores allowed filter without ticket
    const nextBootstrap = makeBootstrap({ roleId: ROLE_PRIMARY, roleEpoch: 2 })
    session.$patch({
      protectedViewHidden: false,
      resumeState: 'verified',
      sessionEpoch: 2,
      policyEpoch: 8,
      contextEpoch: 6,
      accessExpiresAt: Date.now() + 60_000,
    })
    shell.$patch({ bootstrap: nextBootstrap })
    await flushPromises()
    await nextTick()

    expect(wrapper.get('main').attributes('data-f2-nav-state')).toBe('authorized')
    expect(wrapper.get('main').attributes('data-f2-permissions-version')).toBe('p8')
    expect(getContext()!.restoreAllowedFilter()).toEqual({ period: '2026-12', direction: 'outgoing' })
    expect(getContext()!.effectsCount).toBe(0)

    wrapper.unmount()
  })

  it('rejects forbidden action (new_receipt / unknown) and strips it from host URL', async () => {
    const { wrapper, router } = await mountShellAt(
      `/vertical/aifina?section=primary_docs&action=new_receipt&deal=${DEAL_D}`,
    )
    await flushPromises()
    await nextTick()

    expect(router.currentRoute.value.query.action).toBeUndefined()
    expect(wrapper.find('[data-testid="f2-stub-slot"]').exists()).toBe(false)
    const denied = wrapper.get('[data-testid="f2-nav-denied"]')
    expect(denied.attributes('data-f2-error-code')).toBe('f2.nav.action_forbidden')
    expect(denied.attributes('data-f2-permissions-version')).toBe('p7')
    expect(denied.attributes('data-f2-back-path')).toBe(`/sales/deals/${DEAL_D}`)
    expect(denied.attributes('data-f2-effects-count')).toBe('0')
    expect(wrapper.get('[data-testid="f2-standalone-link"]').attributes('href')).toBe(
      '/app/accounting/invoices',
    )

    await wrapper.get('[data-testid="f2-nav-back-btn"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe(`/sales/deals/${DEAL_D}`)

    wrapper.unmount()
  })

  it('rejects external redirect and session/ticket params and strips them from history', async () => {
    const { wrapper, router } = await mountShellAt(
      `/vertical/aifina?token=redacted&session_id=redacted&jti=redacted&returnTo=https://evil.example/&deal=${DEAL_D}`,
    )
    await flushPromises()
    await nextTick()

    const q = router.currentRoute.value.query
    expect(q.token).toBeUndefined()
    expect(q.session_id).toBeUndefined()
    expect(q.jti).toBeUndefined()
    expect(q.returnTo).toBeUndefined()
    expect(wrapper.find('[data-testid="f2-stub-slot"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="f2-nav-denied"]').attributes('data-f2-error-code')).toBe(
      'f2.nav.external_session_link_forbidden',
    )

    wrapper.unmount()
  })

  it('denies unapproved section or direction and fails closed on duplicate aifina_main_nav grant', async () => {
    const s1 = await mountShellAt('/vertical/aifina?section=ledger&direction=outgoing')
    expect(s1.wrapper.get('[data-testid="f2-nav-denied"]').attributes('data-f2-error-code')).toBe(
      'f2.nav.pair_not_enabled',
    )
    s1.wrapper.unmount()

    const s2 = await mountShellAt('/vertical/aifina?section=primary_docs&direction=incoming')
    expect(s2.wrapper.get('[data-testid="f2-nav-denied"]').attributes('data-f2-error-code')).toBe(
      'f2.nav.pair_not_enabled',
    )
    s2.wrapper.unmount()

    const s3 = await mountShellAt('/vertical/aifina', makeBootstrap({ duplicateAifina: true }))
    const s3Ctx = s3.wrapper.findComponent(AppShell).vm.f2NavContext
    expect(s3Ctx.state).toBe('denied')
    expect(s3Ctx.errorCode).toBe('f2.nav.pair_not_enabled')
    expect(s3Ctx.signal).toBeNull()
    expect(s3Ctx.effectsCount).toBe(0)
    expect(s3.wrapper.find('[data-testid="f2-stub-slot"]').exists()).toBe(false)
    const s3Denied = s3.wrapper.get('[data-testid="f2-nav-denied"]')
    expect(s3Denied.attributes('data-f2-error-code')).toBe('f2.nav.pair_not_enabled')
    expect(s3Denied.attributes('data-f2-permissions-version')).toBe('p7')
    expect(s3Denied.attributes('data-f2-back-path')).toBe('/sales/deals')
    expect(s3Denied.attributes('data-f2-effects-count')).toBe('0')
    expect(s3.wrapper.get('[data-testid="f2-standalone-link"]').attributes('href')).toBe(
      '/app/accounting/invoices',
    )
    expect(document.activeElement?.getAttribute('data-testid')).toBe('f2-nav-back-btn')
    s3.wrapper.unmount()
  })

  it('fails closed with standalone fallback when aifina_main_nav grant is missing (omitAifina) or revoked mid-session', async () => {
    const missing = await mountShellAt(
      `/vertical/aifina?period=2026-12&direction=outgoing&deal=${DEAL_D}`,
      makeBootstrap({ omitAifina: true }),
    )
    const missingCtx = missing.wrapper.findComponent(AppShell).vm.f2NavContext
    expect(missingCtx.state).toBe('denied')
    expect(missingCtx.errorCode).toBe('f2.nav.pair_not_enabled')
    expect(missingCtx.signal).toBeNull()
    expect(missingCtx.effectsCount).toBe(0)
    expect(missing.wrapper.find('[data-testid="f2-stub-slot"]').exists()).toBe(false)
    const missingDenied = missing.wrapper.get('[data-testid="f2-nav-denied"]')
    expect(missingDenied.attributes('data-f2-error-code')).toBe('f2.nav.pair_not_enabled')
    expect(missingDenied.attributes('data-f2-permissions-version')).toBe('p7')
    expect(missingDenied.attributes('data-f2-back-path')).toBe(`/sales/deals/${DEAL_D}`)
    expect(missingDenied.attributes('data-f2-effects-count')).toBe('0')
    expect(missing.wrapper.get('[data-testid="f2-standalone-link"]').attributes('href')).toBe(
      '/app/accounting/invoices',
    )
    expect(document.activeElement?.getAttribute('data-testid')).toBe('f2-nav-back-btn')

    await missing.wrapper.get('[data-testid="f2-nav-back-btn"]').trigger('click')
    await flushPromises()
    expect(missing.router.currentRoute.value.path).toBe(`/sales/deals/${DEAL_D}`)
    missing.wrapper.unmount()

    // Mid-session rollback: remove aifina_main_nav from active bootstrap
    const rollback = await mountShellAt(
      `/vertical/aifina?section=primary_docs&period=2026-12&direction=outgoing&deal=${DEAL_D}`,
    )
    const initialSignal = rollback.getContext()!.signal!
    expect(initialSignal.aborted).toBe(false)
    expect(rollback.wrapper.find('[data-testid="f2-stub-slot"]').exists()).toBe(true)

    rollback.session.$patch({ policyEpoch: 8 })
    rollback.shell.$patch({ bootstrap: makeBootstrap({ omitAifina: true, roleEpoch: 1 }) })
    await flushPromises()
    await nextTick()

    expect(initialSignal.aborted).toBe(true)
    const rollbackCtx = rollback.wrapper.findComponent(AppShell).vm.f2NavContext
    expect(rollbackCtx.state).toBe('denied')
    expect(rollbackCtx.errorCode).toBe('f2.nav.pair_not_enabled')
    expect(rollbackCtx.signal).toBeNull()
    expect(rollbackCtx.permissionsVersion).toBe('p8')
    expect(rollbackCtx.effectsCount).toBe(0)
    expect(rollback.wrapper.find('[data-testid="f2-stub-slot"]').exists()).toBe(false)
    const rollbackDenied = rollback.wrapper.get('[data-testid="f2-nav-denied"]')
    expect(rollbackDenied.attributes('data-f2-error-code')).toBe('f2.nav.pair_not_enabled')
    expect(rollbackDenied.attributes('data-f2-permissions-version')).toBe('p8')
    expect(rollbackDenied.attributes('data-f2-back-path')).toBe(`/sales/deals/${DEAL_D}`)
    expect(rollbackDenied.attributes('data-f2-effects-count')).toBe('0')
    expect(rollback.wrapper.get('[data-testid="f2-standalone-link"]').attributes('href')).toBe(
      '/app/accounting/invoices',
    )
    expect(document.activeElement?.getAttribute('data-testid')).toBe('f2-nav-back-btn')

    // Re-enable grant: allowed filter restores without ticket and zero effects
    rollback.session.$patch({ policyEpoch: 9 })
    rollback.shell.$patch({ bootstrap: makeBootstrap({ roleEpoch: 1 }) })
    await flushPromises()
    await nextTick()

    const restoredCtx = rollback.wrapper.findComponent(AppShell).vm.f2NavContext
    expect(restoredCtx.state).toBe('authorized')
    expect(restoredCtx.permissionsVersion).toBe('p9')
    expect(restoredCtx.restoreAllowedFilter()).toEqual({ period: '2026-12', direction: 'outgoing' })
    expect(restoredCtx.effectsCount).toBe(0)
    expect(rollback.wrapper.find('[data-testid="f2-stub-slot"]').exists()).toBe(true)
    rollback.wrapper.unmount()
  })

  it('handles 503 unavailable resume without dropping standalone ticket-free fallback', async () => {
    const { wrapper, session } = await mountShellAt('/vertical/aifina?period=2026-12')
    session.$patch({
      protectedViewHidden: true,
      resumeState: 'unavailable',
      resumeErrorCode: 'service_unavailable',
    })
    await nextTick()

    expect(wrapper.find('[data-testid="f2-stub-slot"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="shell-resume-retry"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="f2-safe-standalone-link"]').attributes('href')).toBe(
      '/app/accounting/invoices',
    )

    wrapper.unmount()
  })

  it('restores focus to list (never substituting another row) when saved invoice disappeared on history Back', async () => {
    const { wrapper, session } = await mountShellAt('/vertical/aifina?returnKey=retkey_123456')
    const scope = session.f1ScopeDescriptor
    expect(buildF1ScopeKey(scope)).toBeTruthy()
    saveDealReturnContext(
      {
        returnKey: 'retkey_123456',
        dealUuid: DEAL_D,
        invoiceId: 'doc_deleted_999',
        filterKey: 'primary_docs.outgoing.2026-12',
        scrollTop: 0,
        scrollLeft: 0,
        scope,
        clientGeneration: session.contextEpoch,
      },
      window.sessionStorage,
    )

    const shellComponent = wrapper.findComponent(AppShell)
    const outcome = await shellComponent.vm.restoreScopedReturnPosition()
    expect(outcome).toBe('list')
    expect(document.activeElement?.getAttribute('data-testid')).toBe('deal-f1-invoices-list')

    wrapper.unmount()
  })

  it('preserves active filter and does not abort in-flight read when toggling mobile drawer layout', async () => {
    const { wrapper, shell, getContext } = await mountShellAt(
      '/vertical/aifina?section=primary_docs&period=2026-12&direction=outgoing',
    )
    const signal = getContext()!.signal!
    expect(signal.aborted).toBe(false)

    shell.setMobileDrawer(true)
    await nextTick()
    shell.setMobileDrawer(false)
    await nextTick()

    expect(signal.aborted).toBe(false)
    expect(getContext()!.period).toBe('2026-12')
    expect(getContext()!.direction).toBe('outgoing')

    wrapper.unmount()
  })
})
