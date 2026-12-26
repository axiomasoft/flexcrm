import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { THEME_INJECTION_KEY } from '@themeply/vue'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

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

import AppShell from '~/components/layout/AppShell.vue'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'
import {
  clearAllDealReturnContexts,
  readDealReturnContext,
  sanitizeExternalReturnParam,
  saveDealReturnContext,
  type F1ScopeDescriptor,
} from '~/core/navigation/verticals'
import DealPanel, { type DealRecord, type DealStageSummary } from '~/features/sales/DealPanel.vue'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

const ACCOUNT_U = '01950000-0000-7000-8000-000000000001'
const USER_ID = '01950000-0000-7000-8000-000000000002'
const COMPANY_A = '01950000-0000-7000-8000-000000000010'
const COMPANY_B = '01950000-0000-7000-8000-000000000020'
const DEAL_D = '01950000-0000-7000-8000-000000000100'
const INVOICE_A = 'doc_183_inv_a'
const INVOICE_B = 'doc_184_inv_b'
const ROLE_MANAGER = 'role_manager'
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

function makeDeal(): DealRecord {
  return {
    id: DEAL_D,
    pipeline_id: PIPE_1,
    stage_id: STAGE_NEW,
    status: 'open',
    title: 'Сделка D',
    amount_minor: '250000',
    currency: 'RUB',
    version: 4,
    lost_reason_id: null,
    owner_id: USER_ID,
    stage_history: [],
  }
}

function makeBootstrap(companyId: string): ShellBootstrap {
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
      active_role_id: ROLE_MANAGER,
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

function setupSession(companyId = COMPANY_A) {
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
  session.activeRoleId = ROLE_MANAGER
  session.sessionEpoch = 1
  session.contextEpoch = 1
  session.hydrated = true
  shell.bootstrap = makeBootstrap(companyId)
  setApiRuntime({ api: createMockTransport(), config: DEFAULT_RUNTIME_CONFIG })
  return { pinia, session, shell }
}

describe('C22b: verified history focus return, external returnTo rejection, and C21 switch isolation', () => {
  beforeEach(() => {
    vi.stubGlobal('sessionStorage', createMemoryStorage())
    vi.stubGlobal('localStorage', createMemoryStorage())
    document.body.innerHTML = ''
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('rejects external, protocol-relative, traversal, and script returnTo URLs', () => {
    expect(sanitizeExternalReturnParam('https://evil.example/steal')).toBeNull()
    expect(sanitizeExternalReturnParam('http://evil.example')).toBeNull()
    expect(sanitizeExternalReturnParam('//evil.example/sales')).toBeNull()
    expect(sanitizeExternalReturnParam('javascript:alert(1)')).toBeNull()
    expect(sanitizeExternalReturnParam('vault://sha256/abc')).toBeNull()
    expect(sanitizeExternalReturnParam('/sales/../admin')).toBeNull()
    expect(sanitizeExternalReturnParam('/sales%2f..')).toBeNull()
    expect(sanitizeExternalReturnParam('/sales?tab=deals&view=list')).toBe('/sales?tab=deals&view=list')
  })

  it('Z266: button Back and keyboard Back (Alt+ArrowLeft) produce identical verified row focus, filter, page, scroll, and fallback on deletion', async () => {
    const { pinia, session } = setupSession(COMPANY_A)
    const scope: F1ScopeDescriptor = session.f1ScopeDescriptor
    saveDealReturnContext({
      returnKey: 'ret_z266_back_01',
      dealUuid: DEAL_D,
      invoiceId: INVOICE_B,
      filterKey: 'my_december',
      page: 2,
      scrollTop: 640,
      scrollLeft: 0,
      scope,
      clientGeneration: session.contextEpoch,
    })

    const wrapper = mount(DealPanel, {
      attachTo: document.body,
      global: { plugins: [pinia] },
      props: {
        deal: makeDeal(),
        stages: STAGES,
        lostReasons: [],
        canMoveStage: true,
        canEditDeal: true,
        f1InvoiceModuleInstalled: true,
        f1ReturnKey: 'ret_z266_back_01',
        f1ActiveInvoiceId: INVOICE_B,
        f1InvoiceRows: [
          { invoiceId: INVOICE_A, number: '183', date: '15.12.2026' },
          { invoiceId: INVOICE_B, number: '184', date: '16.12.2026' },
        ],
      },
    })
    await flushPromises()

    // Path 1: button Back
    await wrapper.get('[data-testid="deal-f1-return-btn"]').trigger('click')
    await flushPromises()
    expect((document.activeElement as HTMLElement)?.dataset.f1InvoiceId).toBe(INVOICE_B)
    const btnResult = wrapper.emitted('verifiedReturn')?.[0]?.[0] as Record<string, unknown>

    // Path 2: keyboard Back (Alt+ArrowLeft)
    wrapper.get('[data-testid="deal-items-section"]').element.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'ArrowLeft', altKey: true, bubbles: true, cancelable: true }),
    )
    await flushPromises()
    expect((document.activeElement as HTMLElement)?.dataset.f1InvoiceId).toBe(INVOICE_B)
    const kbResult = wrapper.emitted('verifiedReturn')?.[1]?.[0] as Record<string, unknown>

    expect(btnResult).toMatchObject({
      dealUuid: DEAL_D,
      invoiceId: INVOICE_B,
      filterKey: 'my_december',
      page: 2,
      scrollTop: 640,
      focusTarget: 'row',
      source: 'button',
      effectsCount: 0,
    })
    expect(kbResult).toMatchObject({
      ...btnResult,
      source: 'keyboard',
    })

    // Saved filter request emitted strictly for authorized COMPANY_A
    expect(wrapper.emitted('requestSavedFilter')?.[0]?.[0]).toEqual({
      companyId: COMPANY_A,
      filterKey: 'my_december',
      generation: session.contextEpoch,
    })

    // Deleted row B: both button and keyboard Back fall back to list container (never row A)
    await wrapper.setProps({
      f1InvoiceRows: [{ invoiceId: INVOICE_A, number: '183', date: '15.12.2026' }],
    })
    await wrapper.get('[data-testid="deal-f1-return-btn"]').trigger('click')
    const btnDeleted = wrapper.emitted('verifiedReturn')?.[2]?.[0] as Record<string, unknown>
    expect(btnDeleted.focusTarget).toBe('list')
    expect((document.activeElement as HTMLElement)?.dataset.testid).toBe('deal-f1-invoices-list')

    wrapper.get('[data-testid="deal-items-section"]').element.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'ArrowLeft', altKey: true, bubbles: true, cancelable: true }),
    )
    const kbDeleted = wrapper.emitted('verifiedReturn')?.[3]?.[0] as Record<string, unknown>
    expect(kbDeleted.focusTarget).toBe('list')
    expect((document.activeElement as HTMLElement)?.dataset.testid).toBe('deal-f1-invoices-list')

    // External returnTo is blocked and never navigates
    const vm = wrapper.vm as unknown as {
      resolveVerifiedReturn: (opts: { source: 'button'; returnTo: string }) => { ok: boolean }
    }
    const blocked = vm.resolveVerifiedReturn({
      source: 'button',
      returnTo: 'https://evil.example/phish',
    })
    expect(blocked.ok).toBe(false)
    expect(wrapper.emitted('f1NavigationBlocked')?.some((e) => (e[0] as { reason: string }).reason === 'external_return_forbidden')).toBe(true)

    wrapper.unmount()
  })

  it('Z267: session.store blocks switch when dirty-draft guard cancels, and purges all F1 return contexts on invalidateContext()', async () => {
    const { pinia, session } = setupSession(COMPANY_A)
    const unregister = session.registerScopeSwitchGuard(() => false)

    saveDealReturnContext({
      returnKey: 'ret_company_a_guard',
      dealUuid: DEAL_D,
      invoiceId: INVOICE_B,
      filterKey: 'my_december',
      scope: session.f1ScopeDescriptor,
      clientGeneration: session.contextEpoch,
    })

    // Cancelled company switch leaves scope, contextEpoch, and return context intact
    await session.switchRole(COMPANY_B, ROLE_MANAGER)
    expect(session.activeCompanyId).toBe(COMPANY_A)
    expect(session.contextEpoch).toBe(1)
    expect(
      readDealReturnContext('ret_company_a_guard', session.f1ScopeDescriptor, session.contextEpoch),
    ).not.toBeNull()

    // Once user confirms (guard removed), invalidating context purges ALL F1 return contexts
    unregister()
    session.invalidateContext()
    expect(session.contextEpoch).toBe(2)
    expect(
      readDealReturnContext('ret_company_a_guard', session.f1ScopeDescriptor, 1),
    ).toBeNull()
    expect(
      readDealReturnContext('ret_company_a_guard', session.f1ScopeDescriptor, 2),
    ).toBeNull()

    // A -> B -> A cannot resurrect purged key
    saveDealReturnContext({
      returnKey: 'ret_company_b_01',
      dealUuid: DEAL_D,
      invoiceId: INVOICE_B,
      filterKey: 'company_b_filter',
      scope: { ...session.f1ScopeDescriptor, companyId: COMPANY_B },
      clientGeneration: 2,
    })
    clearAllDealReturnContexts()
    expect(
      readDealReturnContext('ret_company_b_01', { ...session.f1ScopeDescriptor, companyId: COMPANY_B }, 2),
    ).toBeNull()
  })

  it('AppShell restores scroll & invoice focus on Back, strips external returnTo, and cancels restore on scope change', async () => {
    const { pinia, session } = setupSession(COMPANY_A)
    saveDealReturnContext({
      returnKey: 'ret_shell_z266_01',
      dealUuid: DEAL_D,
      invoiceId: INVOICE_B,
      filterKey: 'my_december',
      page: 2,
      scrollTop: 320,
      scrollLeft: 12,
      scope: session.f1ScopeDescriptor,
      clientGeneration: session.contextEpoch,
    })

    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/:pathMatch(.*)*', component: { render: () => h('div') } }],
    })
    await router.push('/sales?tab=deals&view=list&returnKey=ret_shell_z266_01')
    await router.isReady()

    const queryClient = new QueryClient()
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
                        h('div', { 'data-testid': 'deal-f1-invoices-list', tabindex: -1 }, [
                          h('button', { 'data-f1-invoice-id': INVOICE_A, type: 'button' }, '№183'),
                          h('button', { 'data-f1-invoice-id': INVOICE_B, type: 'button' }, '№184'),
                        ]),
                    }),
                }),
            })
        },
      }),
      {
        attachTo: document.body,
        global: {
          plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
          provide: provideTheme(),
          stubs: {
            ShellSidebar: true,
            ShellHeader: true,
            ShellGlobalSearch: true,
            WorkspacePanelHost: true,
          },
        },
      },
    )

    const shellComp = wrapper.findComponent(AppShell)
    const vm = shellComp.vm as unknown as {
      restoreScopedReturnPosition: () => Promise<'row' | 'deal' | 'list' | 'none'>
    }
    const result = await vm.restoreScopedReturnPosition()
    await flushPromises()
    expect(result).toBe('row')
    expect((document.activeElement as HTMLElement)?.dataset.f1InvoiceId).toBe(INVOICE_B)
    const ws = wrapper.get('.fx-shell__workspace').element as HTMLElement
    expect(ws.scrollTop).toBe(320)
    expect(ws.scrollLeft).toBe(12)

    // External returnTo is stripped via replace without navigating externally
    await router.push('/sales?tab=deals&returnTo=https://evil.example/steal')
    await flushPromises()
    expect(router.currentRoute.value.query.returnTo).toBeUndefined()
    expect(router.currentRoute.value.path).toBe('/sales')

    // Changing company invalidates scope, resets scroll, and refuses old returnKey
    session.invalidateContext()
    session.activeCompanyId = COMPANY_B
    await nextTick()
    expect(ws.scrollTop).toBe(0)
    expect(ws.scrollLeft).toBe(0)
    const afterSwitch = await vm.restoreScopedReturnPosition()
    expect(afterSwitch).toBe('none')

    wrapper.unmount()
  })
})
