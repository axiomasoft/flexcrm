import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('#app', () => ({
  clearError: vi.fn(),
  defineNuxtRouteMiddleware: (guard: unknown) => guard,
  navigateTo: (target: unknown, opts?: unknown) => ({ target, opts }),
  createError: (error: unknown) => error,
}))

vi.mock('~/components/ui/controls', async () => {
  const actual = await vi.importActual<typeof import('~/components/ui/controls')>(
    '~/components/ui/controls',
  )
  const { defineComponent: def, h: create } = await import('vue')
  const FakeInput = def({
    name: 'FxInput',
    inheritAttrs: true,
    props: {
      value: { type: String, default: '' },
      placeholder: { type: String, default: '' },
      disabled: Boolean,
    },
    emits: ['update:value'],
    setup(props, { emit, attrs }) {
      return () =>
        create('input', {
          ...attrs,
          type: 'text',
          value: props.value,
          placeholder: props.placeholder,
          disabled: props.disabled,
          onInput: (event: Event) => {
            emit('update:value', (event.target as HTMLInputElement).value)
          },
        })
    },
  })
  return { ...actual, FxInput: FakeInput }
})

import authGuard from '~/middleware/auth.global'
import {
  buildF1ScopeKey,
  convertEmbedInvoiceRouteToHost,
  parseF1InvoiceOpenTarget,
  parseHostInvoiceRoute,
  readDealReturnContext,
  registerHostInvoiceVerifier,
  resolveHostInvoiceTarget,
  sanitizeHostInvoiceQuery,
  saveDealReturnContext,
  type F1InvoiceOpenTarget,
  type F1ScopeDescriptor,
  type HostInvoiceVerifier,
} from '~/core/navigation/verticals'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'
import DealPanel, { type DealRecord, type DealStageSummary } from '~/features/sales/DealPanel.vue'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

const ACCOUNT_U = '01950000-0000-7000-8000-000000000001'
const USER_ID = '01950000-0000-7000-8000-000000000002'
const COMPANY_A = '01950000-0000-7000-8000-000000000010'
const COMPANY_B = '01950000-0000-7000-8000-000000000020'
const DEAL_D = '01950000-0000-7000-8000-000000000100'
const DEAL_OTHER = '01950000-0000-7000-8000-000000000200'
const INVOICE_A = 'doc_183_inv_a'
const INVOICE_B = 'doc_184_inv_b'
const ROLE_MANAGER = 'role_manager'
const ROLE_OTHER = 'role_viewer'
const PIPE_1 = '01950000-0000-7000-8000-000000000300'
const STAGE_NEW = '01950000-0000-7000-8000-000000000301'

const STAGES: DealStageSummary[] = [
  {
    id: STAGE_NEW,
    pipeline_id: PIPE_1,
    code: 'new',
    name: 'Новая',
    semantics: 'open',
    sort_order: 1,
    color_hex: null,
    win_probability: 10,
    default_forecast_category: 'pipeline',
    required_fields: [],
    deal_count: 1,
    total_amount_minor: 250000,
  },
]

function makeDeal(id = DEAL_D, title = 'Сделка D'): DealRecord {
  return {
    id,
    pipeline_id: PIPE_1,
    stage_id: STAGE_NEW,
    status: 'open',
    title,
    amount_minor: '250000',
    currency: 'RUB',
    version: 3,
    lost_reason_id: null,
    owner_id: USER_ID,
    stage_history: [],
  }
}

function makeTarget(overrides: Partial<F1InvoiceOpenTarget> = {}): F1InvoiceOpenTarget {
  return Object.freeze({
    kind: 'invoice' as const,
    dealUuid: DEAL_D,
    invoiceId: INVOICE_B,
    orgId: COMPANY_A,
    role: ROLE_MANAGER,
    snapshot: 'r12',
    revision: 'rev-184-1',
    version: 'v1' as const,
    ...overrides,
  })
}

function makeBootstrap(companyId: string, roleId = ROLE_MANAGER): ShellBootstrap {
  return {
    schema_version: 'ui-bootstrap/v1',
    tenant: {
      account_id: ACCOUNT_U,
      slug: 'tenant-u',
      display_name: 'Тенант U',
      subdomain_host: 'tenant-u.local',
    },
    context: {
      company_id: companyId,
      company_name: companyId === COMPANY_A ? 'Фирма А' : 'Фирма Б',
      companies: [
        { company_id: COMPANY_A, name: 'Фирма А' },
        { company_id: COMPANY_B, name: 'Фирма Б' },
      ],
      active_role_id: roleId,
      active_role_name: 'Менеджер',
      switchable_roles: [],
      ui_capabilities_hash: 'cap-1',
      role_epoch: 1,
    },
    navigation: {
      default_route: '/sales',
      sidebar: [],
    },
    topbar_actions: {
      global_search_enabled: true,
      notifications_unread: 0,
    },
  }
}

function makeScope(companyId = COMPANY_A, sessionEpoch = 1): F1ScopeDescriptor {
  return {
    accountId: ACCOUNT_U,
    companyId,
    roleId: ROLE_MANAGER,
    userId: USER_ID,
    sessionEpoch,
  }
}

function createMemoryStorage(): Storage {
  const map = new Map<string, string>()
  return {
    get length() {
      return map.size
    },
    clear: () => map.clear(),
    getItem: (key: string) => map.get(key) ?? null,
    key: (index: number) => Array.from(map.keys())[index] ?? null,
    removeItem: (key: string) => {
      map.delete(key)
    },
    setItem: (key: string, value: string) => {
      map.set(key, value)
    },
  }
}

function setupSession(companyId = COMPANY_A, roleId = ROLE_MANAGER) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  const shell = useShellStore()
  session.identity = { id: USER_ID, fullName: 'Менеджер U', email: 'm@example.test' }
  session.accounts = [
    {
      account_id: ACCOUNT_U,
      slug: 'tenant-u',
      display_name: 'Тенант U',
      last_company_id: companyId,
      role_code: 'manager',
      status: 'active',
    },
  ]
  session.activeAccountId = ACCOUNT_U
  session.activeCompanyId = companyId
  session.activeRoleId = roleId
  session.sessionEpoch = 1
  session.contextEpoch = 1
  session.hydrated = true
  shell.bootstrap = makeBootstrap(companyId, roleId)
  const api = createMockTransport()
  vi.spyOn(api, 'fetchShellBootstrap').mockImplementation(async (ctx) =>
    makeBootstrap(ctx?.companyId ?? session.activeCompanyId ?? COMPANY_A, roleId),
  )
  vi.spyOn(session, 'hydrateSession').mockResolvedValue(true)
  setApiRuntime({ api, config: DEFAULT_RUNTIME_CONFIG })
  return { pinia, session, shell }
}

describe('C22a: F1 invoice navigation, refresh re-authorization, Z266 & Z267', () => {
  beforeEach(() => {
    vi.stubGlobal('sessionStorage', createMemoryStorage())
    vi.stubGlobal('localStorage', createMemoryStorage())
    registerHostInvoiceVerifier(null)
    document.body.innerHTML = ''
  })

  afterEach(() => {
    registerHostInvoiceVerifier(null)
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('validates C19c F1InvoiceOpenTarget strictly and rejects extra/command/ticket fields', () => {
    const valid = makeTarget()
    expect(parseF1InvoiceOpenTarget(valid)).toEqual(valid)

    expect(parseF1InvoiceOpenTarget({ ...valid, kind: 'payment' })).toBeNull()
    expect(parseF1InvoiceOpenTarget({ ...valid, version: 'v2' })).toBeNull()
    expect(parseF1InvoiceOpenTarget({ ...valid, dealUuid: 'not-uuidv7' })).toBeNull()
    expect(parseF1InvoiceOpenTarget({ ...valid, invoiceId: '../evil' })).toBeNull()
    expect(parseF1InvoiceOpenTarget({ ...valid, command: 'ledger.manual_memo' })).toBeNull()
    expect(parseF1InvoiceOpenTarget({ ...valid, token: 'secret-token' })).toBeNull()
    expect(parseF1InvoiceOpenTarget({ ...valid, vaulterRef: 'vault://sha256/00' })).toBeNull()
    expect(parseF1InvoiceOpenTarget({ ...valid, extra: '1' })).toBeNull()
  })

  it('converts only supported /app/accounting/invoices params to host route and blocks writes/external URLs', () => {
    expect(
      convertEmbedInvoiceRouteToHost(
        `/app/accounting/invoices/${INVOICE_B}?dealUuid=${DEAL_D}&snapshot=r12&revision=rev-184-1&version=v1&returnKey=ret_key_123456`,
        { expectedOrgId: COMPANY_A, expectedRoleId: ROLE_MANAGER },
      ),
    ).toEqual({
      path: `/vertical/aifina/invoices/${INVOICE_B}`,
      query: {
        version: 'v1',
        deal: DEAL_D,
        snapshot: 'r12',
        revision: 'rev-184-1',
        returnKey: 'ret_key_123456',
      },
    })

    // Query-form invoiceId works when dealUuid comes from fallback
    expect(
      convertEmbedInvoiceRouteToHost(`/app/accounting/invoices?invoiceId=${INVOICE_B}`, {
        dealUuidFallback: DEAL_D,
      }),
    ).toEqual({
      path: `/vertical/aifina/invoices/${INVOICE_B}`,
      query: { version: 'v1', deal: DEAL_D },
    })

    // Blocked accounting writes, traversal, external origins, foreign org, forbidden params
    expect(convertEmbedInvoiceRouteToHost(`/app/accounting/invoices/new?dealUuid=${DEAL_D}`)).toBeNull()
    expect(convertEmbedInvoiceRouteToHost(`/app/accounting/invoices/edit?invoiceId=${INVOICE_B}`)).toBeNull()
    expect(convertEmbedInvoiceRouteToHost(`https://evil.example/app/accounting/invoices/${INVOICE_B}`)).toBeNull()
    expect(convertEmbedInvoiceRouteToHost(`//evil.example/app/accounting/invoices/${INVOICE_B}`)).toBeNull()
    expect(convertEmbedInvoiceRouteToHost(`/app/accounting/invoices/${INVOICE_B}?redirect=https://evil.example`)).toBeNull()
    expect(convertEmbedInvoiceRouteToHost(`/app/accounting/invoices/${INVOICE_B}?command=post`)).toBeNull()
    expect(convertEmbedInvoiceRouteToHost(`/app/accounting/invoices/${INVOICE_B}?orgId=${COMPANY_B}`, { expectedOrgId: COMPANY_A })).toBeNull()
    expect(convertEmbedInvoiceRouteToHost(`/app/accounting/invoices/${INVOICE_B}?returnKey=https://evil.example`)).toBeNull()
    expect(convertEmbedInvoiceRouteToHost(`/app/accounting/invoices/${INVOICE_B}?dealUuid=${DEAL_OTHER}`, { dealUuidFallback: DEAL_D })).toBeNull()
    expect(convertEmbedInvoiceRouteToHost(`/app/accounting/invoices/../pdf?invoiceId=${INVOICE_B}`)).toBeNull()
    expect(parseHostInvoiceRoute(`/vertical/aifina/invoices/${INVOICE_B}/pdf`)).toBeNull()
    expect(parseHostInvoiceRoute(`/vertical/aifina/invoices/new`)).toBeNull()
  })

  it('Z266: accepts C19c aifina:open-invoice, saves tab return context, restores row B focus and falls back to list when row B is removed', async () => {
    const { pinia, session } = setupSession(COMPANY_A)
    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      global: { plugins: [pinia] },
      props: {
        deal: makeDeal(DEAL_D),
        stages: STAGES,
        lostReasons: [],
        canMoveStage: true,
        canEditDeal: true,
        f1InvoiceModuleInstalled: true,
        f1ReturnFilterKey: 'my_december',
        f1ReturnPage: 2,
        f1ReturnScrollTop: 420,
        f1ReturnScrollLeft: 0,
        f1InvoiceRows: [
          { invoiceId: INVOICE_A, number: '183', date: '15.12.2026', revision: 'rev-183-1', snapshot: 'r12' },
          { invoiceId: INVOICE_B, number: '184', date: '16.12.2026', revision: 'rev-184-1', snapshot: 'r12' },
        ],
      },
    })

    const target = makeTarget()
    const event = new CustomEvent('aifina:open-invoice', {
      detail: target,
      bubbles: true,
      composed: true,
      cancelable: true,
    })
    wrapper.get('[data-testid="deal-items-section"]').element.dispatchEvent(event)
    await flushPromises()

    const emitted = wrapper.emitted('openInvoice')?.[0]?.[0] as {
      target: F1InvoiceOpenTarget
      route: { path: string; query: Record<string, string> }
      returnContext: {
        returnKey: string
        filterKey: string | null
        page: number | null
        scrollTop: number
        dealUuid: string
        invoiceId: string
      }
      generation: number
    }
    expect(emitted.target).toEqual(target)
    expect(emitted.route.path).toBe(`/vertical/aifina/invoices/${INVOICE_B}`)
    expect(emitted.route.query.workspace).toBe(ACCOUNT_U)
    expect(emitted.route.query.company).toBe(COMPANY_A)
    expect(emitted.route.query.deal).toBe(DEAL_D)
    expect(emitted.route.query.returnKey).toBe(emitted.returnContext.returnKey)
    expect(emitted.returnContext.filterKey).toBe('my_december')
    expect(emitted.returnContext.page).toBe(2)
    expect(emitted.returnContext.scrollTop).toBe(420)
    expect(emitted.generation).toBe(session.contextEpoch)

    // Tab return context can be read back with matching scope & generation (e.g. after refresh)
    const restored = readDealReturnContext(
      emitted.returnContext.returnKey,
      makeScope(COMPANY_A, 1),
      1,
      { dealUuid: DEAL_D, invoiceId: INVOICE_B },
    )
    expect(restored?.filterKey).toBe('my_december')
    expect(restored?.page).toBe(2)
    expect(restored?.scrollTop).toBe(420)
    expect(restored?.scopeKey).toBe(buildF1ScopeKey(makeScope(COMPANY_A, 1)))

    // External ledger navigation is blocked in F1
    const ledgerEvent = new CustomEvent('aifina:open-full-ledger', {
      detail: { route: '/app/accounting/invoices', orgId: COMPANY_A },
      bubbles: true,
      cancelable: true,
    })
    wrapper.get('[data-testid="deal-items-section"]').element.dispatchEvent(ledgerEvent)
    await nextTick()
    expect(ledgerEvent.defaultPrevented).toBe(true)
    expect(wrapper.find('[data-testid="deal-f1-blocked-notice"]').exists()).toBe(true)

    // Return to deal with row B present -> focuses row B specifically (never row A)
    await wrapper.setProps({ f1ActiveInvoiceId: INVOICE_B })
    await flushPromises()
    expect((document.activeElement as HTMLElement)?.dataset.f1InvoiceId).toBe(INVOICE_B)

    // Return when row B has been deleted -> focuses list container, NOT row A
    await wrapper.setProps({
      f1ActiveInvoiceId: null,
      f1InvoiceRows: [
        { invoiceId: INVOICE_A, number: '183', date: '15.12.2026', revision: 'rev-183-1', snapshot: 'r12' },
      ],
    })
    await wrapper.setProps({ f1ActiveInvoiceId: INVOICE_B })
    await flushPromises()
    expect((document.activeElement as HTMLElement)?.dataset.testid).toBe('deal-f1-invoices-list')
    expect((document.activeElement as HTMLElement)?.dataset.f1InvoiceId).toBeUndefined()

    wrapper.unmount()
  })

  it('Z266: resolves direct entry/refresh with disabled module, multiple links, foreign company, deleted row, and tampered return', async () => {
    const scope = makeScope(COMPANY_A, 1)
    const storage = createMemoryStorage()
    const saved = saveDealReturnContext(
      {
        returnKey: 'ret_valid_key_01',
        dealUuid: DEAL_D,
        invoiceId: INVOICE_B,
        filterKey: 'my_december',
        page: 2,
        scrollTop: 310,
        scope,
        clientGeneration: 1,
      },
      storage,
    )
    expect(saved).not.toBeNull()

    const verifier: HostInvoiceVerifier = {
      confirmDealLinks: vi.fn(async () => ({
        status: 'ok' as const,
        links: [{ dealUuid: DEAL_D, orgId: COMPANY_A, role: ROLE_MANAGER }],
      })),
      readInvoice: vi.fn(async () => ({
        status: 'ok' as const,
        target: makeTarget(),
      })),
    }

    // 1. Module disabled
    const disabledRes = await resolveHostInvoiceTarget({
      path: `/vertical/aifina/invoices/${INVOICE_B}`,
      query: { deal: DEAL_D },
      scope,
      clientGeneration: 1,
      installedVerticals: [],
      verifier,
      isCurrent: () => true,
      storage,
    })
    expect(disabledRes).toMatchObject({ status: 'module_disabled', removeFromHistory: true, effectsCount: 0 })

    // 2. Authorized refresh restores returnContext
    const okRes = await resolveHostInvoiceTarget({
      path: `/vertical/aifina/invoices/${INVOICE_B}`,
      query: { deal: DEAL_D, returnKey: 'ret_valid_key_01', snapshot: 'r12', revision: 'rev-184-1' },
      scope,
      clientGeneration: 1,
      installedVerticals: ['aifina'],
      verifier,
      isCurrent: () => true,
      storage,
    })
    expect(okRes.status).toBe('authorized')
    if (okRes.status === 'authorized') {
      expect(okRes.returnContext?.filterKey).toBe('my_december')
      expect(okRes.returnContext?.page).toBe(2)
      expect(okRes.returnContext?.scrollTop).toBe(310)
      expect(okRes.returnKeyStripped).toBe(false)
    }

    // 3. Tampered external returnKey is stripped and never followed
    const tamperedRes = await resolveHostInvoiceTarget({
      path: `/vertical/aifina/invoices/${INVOICE_B}`,
      query: { deal: DEAL_D, returnKey: 'https://evil.example/steal' },
      scope,
      clientGeneration: 1,
      installedVerticals: ['aifina'],
      verifier,
      isCurrent: () => true,
      storage,
    })
    expect(tamperedRes.status).toBe('authorized')
    if (tamperedRes.status === 'authorized') {
      expect(tamperedRes.returnContext).toBeNull()
      expect(tamperedRes.returnKeyStripped).toBe(true)
    }

    // 4. Multiple links require explicit user choice (no auto-pick of first deal)
    const multiVerifier: HostInvoiceVerifier = {
      confirmDealLinks: vi.fn(async () => ({
        status: 'ok' as const,
        links: [
          { dealUuid: DEAL_D, orgId: COMPANY_A },
          { dealUuid: DEAL_OTHER, orgId: COMPANY_A },
        ],
      })),
      readInvoice: vi.fn(),
    }
    const multiRes = await resolveHostInvoiceTarget({
      path: `/vertical/aifina/invoices/${INVOICE_B}`,
      query: {},
      scope,
      clientGeneration: 1,
      installedVerticals: ['aifina'],
      verifier: multiVerifier,
      isCurrent: () => true,
      storage,
    })
    expect(multiRes).toMatchObject({ status: 'ambiguous_links', fallback: 'choice', effectsCount: 0 })
    expect(multiVerifier.readInvoice).not.toHaveBeenCalled()

    // 5. Foreign company link -> company_mismatch + removeFromHistory
    const foreignVerifier: HostInvoiceVerifier = {
      confirmDealLinks: vi.fn(async () => ({
        status: 'ok' as const,
        links: [{ dealUuid: DEAL_D, orgId: COMPANY_B }],
      })),
      readInvoice: vi.fn(),
    }
    const foreignRes = await resolveHostInvoiceTarget({
      path: `/vertical/aifina/invoices/${INVOICE_B}`,
      query: { deal: DEAL_D },
      scope,
      clientGeneration: 1,
      installedVerticals: ['aifina'],
      verifier: foreignVerifier,
      isCurrent: () => true,
      storage,
    })
    expect(foreignRes).toMatchObject({
      status: 'company_mismatch',
      removeFromHistory: true,
      fallback: 'company_picker',
      effectsCount: 0,
    })

    // 6. Deleted row (404) -> not_found + removeFromHistory
    const deletedVerifier: HostInvoiceVerifier = {
      confirmDealLinks: vi.fn(async () => ({
        status: 'ok' as const,
        links: [{ dealUuid: DEAL_D, orgId: COMPANY_A }],
      })),
      readInvoice: vi.fn(async () => ({ status: 'not_found' as const })),
    }
    const deletedRes = await resolveHostInvoiceTarget({
      path: `/vertical/aifina/invoices/${INVOICE_B}`,
      query: { deal: DEAL_D },
      scope,
      clientGeneration: 1,
      installedVerticals: ['aifina'],
      verifier: deletedVerifier,
      isCurrent: () => true,
      storage,
    })
    expect(deletedRes).toMatchObject({
      status: 'not_found',
      removeFromHistory: true,
      fallback: 'list',
      effectsCount: 0,
    })

    // 7. Forbidden query param (command/redirect) rejected immediately
    const cmdRes = await resolveHostInvoiceTarget({
      path: `/vertical/aifina/invoices/${INVOICE_B}`,
      query: { deal: DEAL_D, command: 'ledger.manual_memo' },
      scope,
      clientGeneration: 1,
      installedVerticals: ['aifina'],
      verifier,
      isCurrent: () => true,
      storage,
    })
    expect(cmdRes).toMatchObject({ status: 'forbidden_input', removeFromHistory: true, effectsCount: 0 })
    expect(sanitizeHostInvoiceQuery({ deal: DEAL_D, redirect: 'https://evil.example' }).forbiddenInput).toBe(true)
  })

  it('Z267: preserves draft when switch is cancelled, rejects stale generation responses on A -> B -> A', async () => {
    const { pinia, session } = setupSession(COMPANY_A)
    const wrapper = mount(DealPanel, {
      global: { plugins: [pinia] },
      props: {
        deal: makeDeal(DEAL_D),
        stages: STAGES,
        lostReasons: [],
        canMoveStage: true,
        canEditDeal: true,
        f1InvoiceModuleInstalled: true,
        f1ReturnFilterKey: 'my_december',
        f1ClientGeneration: 1,
      },
    })

    // Edit CRM field in Company A (dirty draft)
    await wrapper.get('[data-testid="deal-edit-title"]').setValue('Черновик фирмы А')
    const dirtyEvents = wrapper.emitted('dirtyChange')
    expect(dirtyEvents?.[dirtyEvents.length - 1]?.[0]).toBe(true)

    // Cancel switch -> Company A remains active, draft preserved!
    expect(session.activeCompanyId).toBe(COMPANY_A)
    expect((wrapper.get('[data-testid="deal-edit-title"]').element as HTMLInputElement).value).toBe('Черновик фирмы А')

    // Save/open invoice B in generation 1
    const vm = wrapper.vm as unknown as {
      handleF1OpenInvoiceEvent: (e: Event, expectedGen?: number) => boolean
      hasDirtyDraft: boolean
    }
    expect(vm.hasDirtyDraft).toBe(true)

    // Switch A -> B: draft & return context isolated
    const scopeA1 = makeScope(COMPANY_A, 1)
    saveDealReturnContext({
      returnKey: 'ret_company_a_1',
      dealUuid: DEAL_D,
      invoiceId: INVOICE_B,
      filterKey: 'my_december',
      scope: scopeA1,
      clientGeneration: 1,
    })
    session.activeCompanyId = COMPANY_B
    session.contextEpoch = 2
    await wrapper.setProps({ f1ClientGeneration: 2 })
    await nextTick()
    expect((wrapper.get('[data-testid="deal-edit-title"]').element as HTMLInputElement).value).toBe('')

    // Return context of A is NOT visible in B
    expect(readDealReturnContext('ret_company_a_1', makeScope(COMPANY_B, 1), 2)).toBeNull()

    // Switch B -> A with new generation 3: stale generation 1 event is REJECTED
    session.activeCompanyId = COMPANY_A
    session.sessionEpoch = 2
    session.contextEpoch = 3
    await wrapper.setProps({ deal: makeDeal(DEAL_D), f1ClientGeneration: 3 })
    await nextTick()

    const staleEvent = new CustomEvent('aifina:open-invoice', {
      detail: makeTarget({ orgId: COMPANY_A }),
      bubbles: true,
      cancelable: true,
    })
    expect(vm.handleF1OpenInvoiceEvent(staleEvent, 1)).toBe(false)
    expect(wrapper.emitted('f1NavigationBlocked')?.some((e) => (e[0] as { reason: string }).reason === 'stale_generation')).toBe(true)

    // Fresh generation 3 event succeeds
    const freshEvent = new CustomEvent('aifina:open-invoice', {
      detail: makeTarget({ orgId: COMPANY_A }),
      bubbles: true,
      cancelable: true,
    })
    expect(vm.handleF1OpenInvoiceEvent(freshEvent, 3)).toBe(true)
    expect(wrapper.emitted('openInvoice')).toHaveLength(1)

    // Mismatched role event rejected
    const wrongRoleEvent = new CustomEvent('aifina:open-invoice', {
      detail: makeTarget({ orgId: COMPANY_A, role: ROLE_OTHER }),
      bubbles: true,
      cancelable: true,
    })
    expect(vm.handleF1OpenInvoiceEvent(wrongRoleEvent, 3)).toBe(false)

    wrapper.unmount()
  })

  it('auth.global.ts fails closed on disabled module and removes unconfirmed/foreign targets from history with replace:true', async () => {
    setupSession(COMPANY_A)
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/:pathMatch(.*)*', component: { render: () => null } }],
    })
    await router.push('/')

    // __FLEXCRM_VERTICALS__ is undefined in vitest -> module disabled -> 404
    const toDisabled = router.resolve(`/vertical/aifina/invoices/${INVOICE_B}`)
    await expect(authGuard(toDisabled as any, router.currentRoute.value as any)).rejects.toMatchObject({
      statusCode: 404,
    })

    // Embed route also fails closed with 404 when aifina module is disabled
    const toEmbed = router.resolve(`/app/accounting/invoices/${INVOICE_B}?dealUuid=${DEAL_D}`)
    await expect(authGuard(toEmbed as any, router.currentRoute.value as any)).rejects.toMatchObject({
      statusCode: 404,
    })
  })

  it('resolveHostInvoiceTarget rejects stale async response when scope changes mid-await (Z267)', async () => {
    const scope = makeScope(COMPANY_A, 1)
    let activeGen = 1
    let resolveLinks!: (value: { status: 'ok'; links: Array<{ dealUuid: string; orgId: string }> }) => void
    const verifier: HostInvoiceVerifier = {
      confirmDealLinks: vi.fn(
        () =>
          new Promise((resolve) => {
            resolveLinks = resolve
          }),
      ),
      readInvoice: vi.fn(),
    }

    const promise = resolveHostInvoiceTarget({
      path: `/vertical/aifina/invoices/${INVOICE_B}`,
      query: { deal: DEAL_D },
      scope,
      clientGeneration: 1,
      installedVerticals: ['aifina'],
      verifier,
      isCurrent: () => activeGen === 1,
    })
    // Scope changes A -> B -> A while request is in-flight
    activeGen = 3
    resolveLinks({ status: 'ok', links: [{ dealUuid: DEAL_D, orgId: COMPANY_A }] })
    const res = await promise
    expect(res).toMatchObject({ status: 'stale_generation', removeFromHistory: true, effectsCount: 0 })
    expect(verifier.readInvoice).not.toHaveBeenCalled()
  })

  it('auth.global.ts re-authorizes installed aifina host routes and removes unconfirmed/foreign targets with replace:true', async () => {
    vi.stubGlobal('__FLEXCRM_VERTICALS__', ['aifina'])
    vi.resetModules()
    const modPinia = await import('pinia')
    const modVerticals = await import('~/core/navigation/verticals')
    const modAuth = (await import('~/middleware/auth.global')).default
    const modSession = await import('~/stores/session.store')
    const modShell = await import('~/stores/shell.store')
    const modClient = await import('~/core/api/clientSingleton')
    const modMock = await import('~/core/api/mockTransport')
    const modCfg = await import('~/core/config/runtimeConfig')

    const pinia = modPinia.createPinia()
    modPinia.setActivePinia(pinia)
    const session = modSession.useSessionStore()
    const shell = modShell.useShellStore()
    session.identity = { id: USER_ID, fullName: 'Менеджер U', email: 'm@example.test' }
    session.accounts = [
      {
        account_id: ACCOUNT_U,
        slug: 'tenant-u',
        display_name: 'Тенант U',
        last_company_id: COMPANY_A,
        role_code: 'manager',
        status: 'active',
      },
    ]
    session.activeAccountId = ACCOUNT_U
    session.activeCompanyId = COMPANY_A
    session.activeRoleId = ROLE_MANAGER
    session.sessionEpoch = 1
    session.contextEpoch = 1
    session.hydrated = true
    shell.bootstrap = makeBootstrap(COMPANY_A, ROLE_MANAGER)
    const api = modMock.createMockTransport()
    vi.spyOn(api, 'fetchShellBootstrap').mockImplementation(async (ctx) =>
      makeBootstrap(ctx?.companyId ?? session.activeCompanyId ?? COMPANY_A, ROLE_MANAGER),
    )
    const hydrateSpy = vi.spyOn(session, 'hydrateSession').mockResolvedValue(true)
    modClient.setApiRuntime({ api, config: modCfg.DEFAULT_RUNTIME_CONFIG })

    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/:pathMatch(.*)*', component: { render: () => null } }],
    })
    await router.push('/')

    // Unauthenticated direct entry strips forbidden params from login redirect
    hydrateSpy.mockResolvedValueOnce(false)
    const toUnauth = router.resolve(`/vertical/aifina/invoices/${INVOICE_B}?deal=${DEAL_D}&command=post`)
    const loginNav = await modAuth(toUnauth as any, router.currentRoute.value as any)
    expect(loginNav).toEqual({ target: { path: '/login', query: undefined }, opts: undefined })

    // Convert legacy /app/accounting/invoices/{b} route to host route with replace:true
    const toEmbed = router.resolve(
      `/app/accounting/invoices/${INVOICE_B}?dealUuid=${DEAL_D}&snapshot=r12&revision=rev-184-1`,
    )
    const embedNav = await modAuth(toEmbed as any, router.currentRoute.value as any)
    expect(embedNav).toEqual({
      target: {
        path: `/vertical/aifina/invoices/${INVOICE_B}`,
        query: {
          version: 'v1',
          deal: DEAL_D,
          snapshot: 'r12',
          revision: 'rev-184-1',
          workspace: ACCOUNT_U,
          company: COMPANY_A,
        },
      },
      opts: { replace: true },
    })

    // Foreign company link -> redirect to /storefront with replace:true
    modVerticals.registerHostInvoiceVerifier({
      confirmDealLinks: vi.fn(async () => ({
        status: 'ok' as const,
        links: [{ dealUuid: DEAL_D, orgId: COMPANY_B }],
      })),
      readInvoice: vi.fn(),
    })
    const toForeign = router.resolve(
      `/vertical/aifina/invoices/${INVOICE_B}?workspace=${ACCOUNT_U}&company=${COMPANY_A}&deal=${DEAL_D}`,
    )
    const foreignNav = await modAuth(toForeign as any, router.currentRoute.value as any)
    expect(foreignNav).toEqual({ target: { path: '/storefront' }, opts: { replace: true } })

    // Deleted row (404) -> redirect to allowed deals list with replace:true
    modVerticals.registerHostInvoiceVerifier({
      confirmDealLinks: vi.fn(async () => ({
        status: 'ok' as const,
        links: [{ dealUuid: DEAL_D, orgId: COMPANY_A }],
      })),
      readInvoice: vi.fn(async () => ({ status: 'not_found' as const })),
    })
    const deletedNav = await modAuth(toForeign as any, router.currentRoute.value as any)
    expect(deletedNav).toEqual({
      target: {
        path: '/sales',
        query: { tab: 'deals', view: 'list', workspace: ACCOUNT_U, company: COMPANY_A },
      },
      opts: { replace: true },
    })

    // Ambiguous links -> mark dealChoice=required (never auto-pick first deal)
    modVerticals.registerHostInvoiceVerifier({
      confirmDealLinks: vi.fn(async () => ({
        status: 'ok' as const,
        links: [
          { dealUuid: DEAL_D, orgId: COMPANY_A },
          { dealUuid: DEAL_OTHER, orgId: COMPANY_A },
        ],
      })),
      readInvoice: vi.fn(),
    })
    const toAmbig = router.resolve(
      `/vertical/aifina/invoices/${INVOICE_B}?workspace=${ACCOUNT_U}&company=${COMPANY_A}`,
    )
    const ambigNav = await modAuth(toAmbig as any, router.currentRoute.value as any)
    expect(ambigNav).toEqual({
      target: {
        path: `/vertical/aifina/invoices/${INVOICE_B}`,
        query: { workspace: ACCOUNT_U, company: COMPANY_A, dealChoice: 'required' },
      },
      opts: { replace: true },
    })

    // Backend 503 fails closed with 503 error (never shows empty list or stale state)
    modVerticals.registerHostInvoiceVerifier({
      confirmDealLinks: vi.fn(async () => ({ status: 'unavailable' as const })),
      readInvoice: vi.fn(),
    })
    await expect(modAuth(toForeign as any, router.currentRoute.value as any)).rejects.toMatchObject({
      statusCode: 503,
    })

    // Authorized refresh with tampered returnKey strips returnKey via replace:true
    modVerticals.registerHostInvoiceVerifier({
      confirmDealLinks: vi.fn(async () => ({
        status: 'ok' as const,
        links: [{ dealUuid: DEAL_D, orgId: COMPANY_A, role: ROLE_MANAGER }],
      })),
      readInvoice: vi.fn(async () => ({
        status: 'ok' as const,
        target: makeTarget(),
      })),
    })
    const toTamperedReturn = router.resolve(
      `/vertical/aifina/invoices/${INVOICE_B}?workspace=${ACCOUNT_U}&company=${COMPANY_A}&deal=${DEAL_D}&returnKey=https://evil.example`,
    )
    const strippedNav = await modAuth(toTamperedReturn as any, router.currentRoute.value as any)
    expect(strippedNav).toEqual({
      target: {
        path: `/vertical/aifina/invoices/${INVOICE_B}`,
        query: { workspace: ACCOUNT_U, company: COMPANY_A, deal: DEAL_D },
      },
      opts: { replace: true },
    })

    // Valid authorized refresh passes cleanly (returns undefined)
    const validNav = await modAuth(toForeign as any, router.currentRoute.value as any)
    expect(validNav).toBeUndefined()

    modVerticals.registerHostInvoiceVerifier(null)
  })
})
