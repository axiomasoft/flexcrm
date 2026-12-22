import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'
import SalesScreen from '~/features/sales/SalesScreen.vue'
import {
  aggregateMinorByCurrency,
  formatCurrencyTotals,
  parseMajorToMinorString,
  type SalesDealRow,
  type SalesDealStageSummary,
} from '~/features/sales/ClientPicker.vue'

vi.mock('~/components/ui/FxSheet.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxSheet',
      props: {
        show: Boolean,
        title: String,
        width: [Number, String],
        busy: Boolean,
        variant: String,
        mode: String,
        dirty: Boolean,
      },
      emits: ['close', 'after-leave'],
      setup(props, { slots, emit }) {
        return () =>
          props.show
            ? create(
                'div',
                { role: 'dialog', 'aria-label': props.title, class: 'fx-sheet-stub' },
                [
                  create('h2', props.title),
                  create(
                    'button',
                    {
                      type: 'button',
                      'data-sheet-close': '',
                      onClick: () => {
                        emit('close')
                        emit('after-leave')
                      },
                    },
                    'Закрыть',
                  ),
                  slots.default?.(),
                ],
              )
            : null
      },
    }),
  }
})

vi.mock('~/components/ui/controls', async () => {
  const actual = await vi.importActual<typeof import('~/components/ui/controls')>(
    '~/components/ui/controls',
  )
  const { defineComponent: def, h: create } = await import('vue')
  const FakeSelect = def({
    name: 'FxSelect',
    inheritAttrs: true,
    props: {
      value: { type: [String, Number, Array], default: null },
      options: { type: Array, default: () => [] },
      placeholder: { type: String, default: '' },
      clearable: Boolean,
      filterable: Boolean,
      loading: Boolean,
      disabled: Boolean,
    },
    emits: ['update:value'],
    setup(props, { emit, attrs }) {
      return () =>
        create(
          'select',
          {
            ...attrs,
            value: props.value ?? '',
            disabled: props.disabled,
            onChange: (event: Event) => {
              const raw = (event.target as HTMLSelectElement).value
              emit('update:value', raw || null)
            },
          },
          [
            create('option', { value: '' }, props.placeholder || '—'),
            ...(props.options as Array<{ label: string; value: string | number }>).map((opt) =>
              create('option', { key: String(opt.value), value: String(opt.value) }, opt.label),
            ),
          ],
        )
    },
  })
  const FakeInput = def({
    name: 'FxInput',
    inheritAttrs: true,
    props: {
      value: { type: String, default: '' },
      placeholder: { type: String, default: '' },
      disabled: Boolean,
      clearable: Boolean,
    },
    emits: ['update:value', 'clear'],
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
  return {
    ...actual,
    FxSelect: FakeSelect,
    FxInput: FakeInput,
  }
})

const NuxtLinkStub = defineComponent({
  name: 'NuxtLink',
  props: { to: { type: [String, Object], required: true } },
  setup(props, { slots, attrs }) {
    return () =>
      h(
        'a',
        { ...attrs, href: typeof props.to === 'string' ? props.to : JSON.stringify(props.to) },
        slots.default?.(),
      )
  },
})

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function problemResponse(
  status: number,
  payload: { title?: string; detail?: string; error_code?: string },
): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/problem+json' },
  })
}

const PIPE_1 = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'
const PIPE_2 = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'
const STAGE_NEW = '11111111-1111-4111-8111-111111111111'
const STAGE_WORK = '22222222-2222-4222-8222-222222222222'
const STAGE_WON = '33333333-3333-4333-8333-333333333333'
const STAGE_LOST = '44444444-4444-4444-8444-444444444444'
const DEAL_1 = '55555555-5555-4555-8555-555555555555'
const DEAL_2 = '66666666-6666-4666-8666-666666666666'
const DEAL_3 = '77777777-7777-4777-8777-777777777777'
const DEAL_NO_AMOUNT = '88888888-8888-4888-8888-888888888888'
const REASON_PRICE = '99999999-9999-4999-8999-999999999999'

const STAGES: SalesDealStageSummary[] = [
  {
    id: STAGE_NEW,
    pipeline_id: PIPE_1,
    code: 'new',
    name: 'Новая',
    semantics: 'open',
    sort_order: 10,
    color_hex: '#2563eb',
    win_probability: 10,
    default_forecast_category: 'pipeline',
    required_fields: [],
  },
  {
    id: STAGE_WORK,
    pipeline_id: PIPE_1,
    code: 'in_progress',
    name: 'В работе',
    semantics: 'open',
    sort_order: 20,
    color_hex: '#d97706',
    win_probability: 50,
    default_forecast_category: 'best_case',
    required_fields: ['amount_minor'],
  },
  {
    id: STAGE_WON,
    pipeline_id: PIPE_1,
    code: 'won',
    name: 'Успешно',
    semantics: 'won',
    sort_order: 30,
    color_hex: '#16a34a',
    win_probability: 100,
    default_forecast_category: 'commit',
    required_fields: [],
  },
  {
    id: STAGE_LOST,
    pipeline_id: PIPE_1,
    code: 'lost',
    name: 'Проигрыш',
    semantics: 'lost',
    sort_order: 40,
    color_hex: '#dc2626',
    win_probability: 0,
    default_forecast_category: 'omitted',
    required_fields: [],
  },
]

function makeDeals(): SalesDealRow[] {
  return [
    {
      id: DEAL_1,
      pipeline_id: PIPE_1,
      stage_id: STAGE_NEW,
      status: 'open',
      title: 'Поставка серверов',
      amount_minor: '1500000',
      currency: 'RUB',
      version: 1,
      owner_id: 'owner-aaaa1111',
      client_name: 'ООО «Альфа»',
      next_activity_title: 'Звонок 14:00',
      updated_at: '2026-12-20T10:00:00Z',
    },
    {
      id: DEAL_2,
      pipeline_id: PIPE_1,
      stage_id: STAGE_NEW,
      status: 'open',
      title: 'Облачная подписка',
      amount_minor: '25000',
      currency: 'USD',
      version: 2,
      owner_id: 'owner-bbbb2222',
      client_name: 'Acme Corp',
      updated_at: '2026-12-21T12:00:00Z',
    },
    {
      id: DEAL_3,
      pipeline_id: PIPE_1,
      stage_id: STAGE_WORK,
      status: 'open',
      title: 'Внедрение CRM',
      amount_minor: '500000',
      currency: 'RUB',
      version: 3,
      owner_id: 'owner-cccc3333',
      client_name: 'ООО «Бета»',
      updated_at: '2026-12-22T09:00:00Z',
    },
  ]
}

interface FetchCall {
  method: string
  path: string
  search: string
  body: Record<string, unknown> | null
  headers: Headers
  signal?: AbortSignal
}

type FetchHandler = (call: FetchCall) => Response | Promise<Response>

function setupHarness(initialPath: string, handler: FetchHandler) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.user = { id: 'user-1', email: 'manager@example.test', display_name: 'Manager' }
  session.activeCompanyId = 'company-1'
  session.activeRoleId = 'role-1'
  session.ensureAssertion = vi.fn().mockResolvedValue('test-jwt-token')
  session.contextEpoch = 1
  setApiRuntime({
    config: { ...DEFAULT_RUNTIME_CONFIG, apiBaseUrl: 'http://localhost' },
    session,
    transport: { request: vi.fn() },
    onUnauthorized: vi.fn(),
  })

  const calls: FetchCall[] = []
  const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = new URL(typeof input === 'string' ? input : input.toString(), 'http://localhost')
    const headers = new Headers(init?.headers)
    const method = (init?.method ?? 'GET').toUpperCase()
    const body =
      typeof init?.body === 'string' && init.body.length > 0
        ? (JSON.parse(init.body) as Record<string, unknown>)
        : null
    const call: FetchCall = {
      method,
      path: url.pathname,
      search: url.search,
      body,
      headers,
      signal: init?.signal ?? undefined,
    }
    calls.push(call)
    return handler(call)
  })
  vi.stubGlobal('fetch', fetchMock)

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/sales', component: SalesScreen },
    ],
  })

  return {
    pinia,
    session,
    router,
    calls,
    fetchMock,
    async mountScreen() {
      await router.push(initialPath)
      await router.isReady()
      const wrapper = mount(RouterView, {
        global: {
          plugins: [pinia, router, vaporInteropPlugin],
          stubs: { NuxtLink: NuxtLinkStub },
        },
      })
      await flushPromises()
      await nextTick()
      return wrapper
    },
  }
}

function defaultDealsHandler(
  call: FetchCall,
  deals: SalesDealRow[] = makeDeals(),
  metaOverrides?: Record<string, unknown>,
): Response {
  if (call.path === '/api/v1/crm/pipelines' && call.method === 'GET') {
    return jsonResponse({
      data: [
        { id: PIPE_1, code: 'main', name: 'Основная воронка', entity_type: 'deal', is_default: true },
        { id: PIPE_2, code: 'enterprise', name: 'Корпоративная', entity_type: 'deal', is_default: false },
      ],
    })
  }
  if (call.path === '/api/v1/crm/lost-reasons' && call.method === 'GET') {
    return jsonResponse({
      data: [{ id: REASON_PRICE, name: 'Дорого', code: 'price', entity_scope: 'deal' }],
    })
  }
  if (call.path === '/api/v1/crm/deals' && call.method === 'GET') {
    return jsonResponse({
      data: deals,
      meta: {
        pipeline_id: PIPE_1,
        next_cursor: null,
        amount_redacted: false,
        capabilities: {
          can_manage_pipeline: false,
          can_move_stage: true,
          can_create_deal: true,
          can_edit_deal: true,
          can_reopen_deal: false,
        },
        stages: STAGES,
        ...(metaOverrides ?? {}),
      },
    })
  }
  if (call.path === '/api/v1/views/saved-views' && call.method === 'GET') {
    return jsonResponse({ data: [] })
  }
  if (call.path === '/sanctum/csrf-cookie') {
    return jsonResponse({})
  }
  return jsonResponse({ data: [] })
}

beforeEach(() => {
  document.cookie = 'XSRF-TOKEN=test-xsrf'
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('UI-44 pure money helpers', () => {
  it('parses major units to exact minor strings without floating point math', () => {
    expect(parseMajorToMinorString('15000')).toBe('1500000')
    expect(parseMajorToMinorString('15000.5')).toBe('1500050')
    expect(parseMajorToMinorString('15 000,25')).toBe('1500025')
    expect(parseMajorToMinorString('0.01')).toBe('1')
    expect(parseMajorToMinorString('-10')).toBeNull()
    expect(parseMajorToMinorString('12.345')).toBeNull()
    expect(parseMajorToMinorString('abc')).toBeNull()
  })

  it('aggregates amounts per currency without summing different currencies together', () => {
    const totals = aggregateMinorByCurrency(makeDeals(), false)
    expect(totals).toEqual([
      { currency: 'RUB', amountMinor: '2000000' },
      { currency: 'USD', amountMinor: '25000' },
    ])
    const formatted = formatCurrencyTotals(totals, false)
    expect(formatted).toContain('₽')
    expect(formatted).toContain('$')
    expect(formatted).toContain('·')
    expect(formatCurrencyTotals(totals, true)).toBe('Скрыто')
  })
})

describe('UI-44 / R02 C02-01 SalesScreen view=pipeline and view=list', () => {
  it('renders pipeline view when opened via /sales?view=pipeline without tab param', async () => {
    const ctx = setupHarness('/sales?view=pipeline&workspace=acc-1&company=comp-1', (call) =>
      defaultDealsHandler(call),
    )
    const wrapper = await ctx.mountScreen()

    expect(wrapper.find('[data-deal-pipeline]').exists()).toBe(true)
    expect(wrapper.find('[data-deal-list]').exists()).toBe(false)
    expect(wrapper.find(`[data-stage-count="${STAGE_NEW}"]`).text()).toBe('2')
    expect(wrapper.find(`[data-stage-count="${STAGE_WORK}"]`).text()).toBe('1')
    // Column with RUB + USD displays both currencies separately, never summed together
    const newStageTotal = wrapper.find(`[data-stage-total="${STAGE_NEW}"]`).text()
    expect(newStageTotal).toContain('₽')
    expect(newStageTotal).toContain('$')
    expect(newStageTotal).toContain('·')
    expect(wrapper.find(`[data-deal-card="${DEAL_1}"]`).text()).toContain('ООО «Альфа»')
    expect(wrapper.find(`[data-deal-card="${DEAL_1}"]`).text()).toContain('Звонок 14:00')
    expect(ctx.router.currentRoute.value.query).toEqual({
      view: 'pipeline',
      workspace: 'acc-1',
      company: 'comp-1',
    })
    wrapper.unmount()
  })

  it('renders list view when opened via /sales?view=list without tab param and switches cleanly preserving query', async () => {
    const ctx = setupHarness('/sales?view=list&workspace=acc-1&company=comp-1&deal=' + DEAL_1 + '#board', (call) =>
      defaultDealsHandler(call),
    )
    const wrapper = await ctx.mountScreen()

    expect(wrapper.find('[data-deal-list]').exists()).toBe(true)
    expect(wrapper.find('[data-deal-pipeline]').exists()).toBe(false)
    expect(wrapper.find(`[data-deal-row="${DEAL_1}"]`).text()).toContain('Поставка серверов')
    expect(wrapper.find(`[data-deal-row="${DEAL_2}"]`).text()).toContain('Acme Corp')

    await wrapper.get('[data-deal-view-switch="pipeline"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-deal-pipeline]').exists()).toBe(true)
    expect(wrapper.find('[data-deal-list]').exists()).toBe(false)
    expect(ctx.router.currentRoute.value.query).toEqual({
      workspace: 'acc-1',
      company: 'comp-1',
      deal: DEAL_1,
      view: 'pipeline',
    })
    expect(ctx.router.currentRoute.value.hash).toBe('#board')
    wrapper.unmount()
  })

  it('hides totals and card amounts when amount_redacted is true (FLS)', async () => {
    const ctx = setupHarness('/sales?view=pipeline', (call) =>
      defaultDealsHandler(call, makeDeals(), { amount_redacted: true }),
    )
    const wrapper = await ctx.mountScreen()

    expect(wrapper.find('[data-deals-amount-redacted]').exists()).toBe(true)
    expect(wrapper.find(`[data-stage-total="${STAGE_NEW}"]`).text()).toBe('Скрыто')
    expect(wrapper.find(`[data-deal-amount="${DEAL_1}"]`).text()).toBe('Скрыто')
    expect(wrapper.find('[data-pipeline-overall-total]').text()).toContain('Скрыто')
    wrapper.unmount()
  })
})

describe('UI-44 stage transitions (mouse, keyboard, menu) and rollback', () => {
  it('moves deal via non-mouse move menu and updates both stage counts and totals', async () => {
    let moveBody: Record<string, unknown> | null = null
    let moveIdempotency: string | null = null
    const ctx = setupHarness('/sales?view=pipeline', (call) => {
      if (call.path === `/api/v1/crm/deals/${DEAL_1}/stage` && call.method === 'POST') {
        moveBody = call.body
        moveIdempotency = call.headers.get('Idempotency-Key')
        return jsonResponse({
          data: {
            ...makeDeals()[0]!,
            stage_id: STAGE_WORK,
            version: 2,
          },
        })
      }
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()

    await wrapper.get(`[data-deal-move-trigger="${DEAL_1}"]`).trigger('click')
    await wrapper.get(`[data-deal-move-select="${DEAL_1}"]`).setValue(STAGE_WORK)
    await wrapper.get(`[data-deal-move-apply="${DEAL_1}"]`).trigger('click')
    await flushPromises()

    expect(moveBody).toEqual({ stage_id: STAGE_WORK, version: 1 })
    expect(moveIdempotency).toBeTruthy()
    expect(wrapper.find(`[data-stage-count="${STAGE_NEW}"]`).text()).toBe('1')
    expect(wrapper.find(`[data-stage-count="${STAGE_WORK}"]`).text()).toBe('2')
    expect(wrapper.find(`[data-deal-card="${DEAL_1}"]`).attributes('data-deal-stage')).toBe(STAGE_WORK)
    expect(wrapper.find(`[data-deal-card="${DEAL_1}"]`).attributes('data-deal-version')).toBe('2')
    wrapper.unmount()
  })

  it('moves deal via keyboard Alt+ArrowRight without mouse', async () => {
    let movePath = ''
    let moveBody: Record<string, unknown> | null = null
    const ctx = setupHarness('/sales?view=pipeline', (call) => {
      if (call.path.endsWith('/stage') && call.method === 'POST') {
        movePath = call.path
        moveBody = call.body
        return jsonResponse({
          data: {
            ...makeDeals()[0]!,
            stage_id: STAGE_WORK,
            version: 2,
          },
        })
      }
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()

    await wrapper.get(`[data-deal-card="${DEAL_1}"]`).trigger('keydown', {
      key: 'ArrowRight',
      altKey: true,
    })
    await flushPromises()

    expect(movePath).toBe(`/api/v1/crm/deals/${DEAL_1}/stage`)
    expect(moveBody).toEqual({ stage_id: STAGE_WORK, version: 1 })
    expect(wrapper.find(`[data-stage-count="${STAGE_WORK}"]`).text()).toBe('2')
    wrapper.unmount()
  })

  it('moves deal via drag-and-drop and supports non-mouse menu in list view', async () => {
    const moved: string[] = []
    const ctx = setupHarness('/sales?view=pipeline', (call) => {
      if (call.path.endsWith('/stage') && call.method === 'POST') {
        moved.push(call.path)
        return jsonResponse({
          data: {
            ...makeDeals()[0]!,
            stage_id: String(call.body?.stage_id),
            version: 2,
          },
        })
      }
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()

    const dt = {
      effectAllowed: 'move',
      dropEffect: 'move',
      setData: vi.fn(),
      getData: vi.fn(() => DEAL_1),
    }
    await wrapper.get(`[data-deal-card="${DEAL_1}"]`).trigger('dragstart', { dataTransfer: dt })
    await wrapper.get(`[data-pipeline-stage="${STAGE_WON}"]`).trigger('drop', { dataTransfer: dt })
    await flushPromises()

    expect(moved).toContain(`/api/v1/crm/deals/${DEAL_1}/stage`)
    expect(wrapper.find(`[data-stage-count="${STAGE_WON}"]`).text()).toBe('1')

    // Now switch to list view and move DEAL_2 via menu
    await wrapper.get('[data-deal-view-switch="list"]').trigger('click')
    await flushPromises()
    await wrapper.get(`[data-deal-list-move-trigger="${DEAL_2}"]`).trigger('click')
    await wrapper.get(`[data-deal-list-move-select="${DEAL_2}"]`).setValue(STAGE_WON)
    await wrapper.get(`[data-deal-list-move-apply="${DEAL_2}"]`).trigger('click')
    await flushPromises()

    expect(moved).toContain(`/api/v1/crm/deals/${DEAL_2}/stage`)
    wrapper.unmount()
  })

  it('rolls back stage, version and column totals on 409 conflict', async () => {
    const ctx = setupHarness('/sales?view=pipeline', (call) => {
      if (call.path === `/api/v1/crm/deals/${DEAL_1}/stage` && call.method === 'POST') {
        return problemResponse(409, { title: 'Version conflict', error_code: 'version_conflict' })
      }
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()

    const originalNewTotal = wrapper.find(`[data-stage-total="${STAGE_NEW}"]`).text()
    const originalWorkTotal = wrapper.find(`[data-stage-total="${STAGE_WORK}"]`).text()

    await wrapper.get(`[data-deal-move-trigger="${DEAL_1}"]`).trigger('click')
    await wrapper.get(`[data-deal-move-select="${DEAL_1}"]`).setValue(STAGE_WORK)
    await wrapper.get(`[data-deal-move-apply="${DEAL_1}"]`).trigger('click')
    await flushPromises()

    expect(wrapper.find(`[data-deal-card="${DEAL_1}"]`).attributes('data-deal-stage')).toBe(STAGE_NEW)
    expect(wrapper.find(`[data-deal-card="${DEAL_1}"]`).attributes('data-deal-version')).toBe('1')
    expect(wrapper.find(`[data-stage-count="${STAGE_NEW}"]`).text()).toBe('2')
    expect(wrapper.find(`[data-stage-count="${STAGE_WORK}"]`).text()).toBe('1')
    expect(wrapper.find(`[data-stage-total="${STAGE_NEW}"]`).text()).toBe(originalNewTotal)
    expect(wrapper.find(`[data-stage-total="${STAGE_WORK}"]`).text()).toBe(originalWorkTotal)
    expect(wrapper.find('[data-sales-notice]').text()).toContain('409')
    expect(wrapper.find('[data-sales-notice]').text()).toContain('Позиция восстановлена')
    wrapper.unmount()
  })

  it('rolls back stage on network error and exposes retry action', async () => {
    let fail = true
    const ctx = setupHarness('/sales?view=pipeline', (call) => {
      if (call.path === `/api/v1/crm/deals/${DEAL_1}/stage` && call.method === 'POST') {
        if (fail) {
          throw new TypeError('Failed to fetch')
        }
        return jsonResponse({ data: { ...makeDeals()[0]!, stage_id: STAGE_WORK, version: 2 } })
      }
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()

    await wrapper.get(`[data-deal-move-trigger="${DEAL_1}"]`).trigger('click')
    await wrapper.get(`[data-deal-move-select="${DEAL_1}"]`).setValue(STAGE_WORK)
    await wrapper.get(`[data-deal-move-apply="${DEAL_1}"]`).trigger('click')
    await flushPromises()

    expect(wrapper.find(`[data-deal-card="${DEAL_1}"]`).attributes('data-deal-stage')).toBe(STAGE_NEW)
    expect(wrapper.find('[data-sales-notice-retry]').exists()).toBe(true)

    fail = false
    await wrapper.get('[data-sales-notice-retry]').trigger('click')
    await flushPromises()

    expect(wrapper.find(`[data-deal-card="${DEAL_1}"]`).attributes('data-deal-stage')).toBe(STAGE_WORK)
    wrapper.unmount()
  })

  it('prompts for missing required fields and lost reason before moving stage', async () => {
    const dealWithoutAmount: SalesDealRow = {
      id: DEAL_NO_AMOUNT,
      pipeline_id: PIPE_1,
      stage_id: STAGE_NEW,
      status: 'open',
      title: 'Сделка без суммы',
      amount_minor: null,
      currency: 'RUB',
      version: 1,
    }
    let patchBody: Record<string, unknown> | null = null
    let moveBody: Record<string, unknown> | null = null
    const ctx = setupHarness('/sales?view=pipeline', (call) => {
      if (call.path === `/api/v1/crm/deals/${DEAL_NO_AMOUNT}` && call.method === 'PATCH') {
        patchBody = call.body
        return jsonResponse({ data: { ...dealWithoutAmount, amount_minor: '1250050', version: 2 } })
      }
      if (call.path === `/api/v1/crm/deals/${DEAL_NO_AMOUNT}/stage` && call.method === 'POST') {
        moveBody = call.body
        return jsonResponse({
          data: {
            ...dealWithoutAmount,
            amount_minor: '1250050',
            stage_id: String(call.body?.stage_id),
            status: call.body?.stage_id === STAGE_LOST ? 'lost' : 'open',
            version: Number(call.body?.version ?? 1) + 1,
          },
        })
      }
      return defaultDealsHandler(call, [dealWithoutAmount])
    })
    const wrapper = await ctx.mountScreen()

    // Move to STAGE_WORK requires amount_minor
    await wrapper.get(`[data-deal-move-trigger="${DEAL_NO_AMOUNT}"]`).trigger('click')
    await wrapper.get(`[data-deal-move-select="${DEAL_NO_AMOUNT}"]`).setValue(STAGE_WORK)
    await wrapper.get(`[data-deal-move-apply="${DEAL_NO_AMOUNT}"]`).trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-deal-transition-modal]').exists()).toBe(true)
    await wrapper.get('[data-transition-amount]').setValue('12500.50')
    await wrapper.get('[data-deal-transition-modal]').trigger('submit')
    await flushPromises()

    expect(patchBody).toEqual({ version: 1, amount_minor: '1250050' })
    expect(moveBody).toEqual({ stage_id: STAGE_WORK, version: 2 })

    // Move to STAGE_LOST requires lost_reason_id
    await wrapper.get(`[data-deal-move-trigger="${DEAL_NO_AMOUNT}"]`).trigger('click')
    await wrapper.get(`[data-deal-move-select="${DEAL_NO_AMOUNT}"]`).setValue(STAGE_LOST)
    await wrapper.get(`[data-deal-move-apply="${DEAL_NO_AMOUNT}"]`).trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-deal-transition-modal]').exists()).toBe(true)
    await wrapper.get('[data-transition-lost-reason]').setValue(REASON_PRICE)
    await wrapper.get('[data-deal-transition-modal]').trigger('submit')
    await flushPromises()

    expect(moveBody).toMatchObject({ stage_id: STAGE_LOST, lost_reason_id: REASON_PRICE })
    wrapper.unmount()
  })
})

describe('UI-44 filters, sorting, create deal, 403 fail-closed and queryScope isolation', () => {
  it('sends pipeline, search, status and sort query params and preserves them across views', async () => {
    const dealCalls: string[] = []
    const ctx = setupHarness('/sales?view=list', (call) => {
      if (call.path === '/api/v1/crm/deals' && call.method === 'GET') {
        dealCalls.push(call.search)
      }
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()

    await wrapper.get('[data-pipeline-select]').setValue(PIPE_2)
    await flushPromises()
    await wrapper.get('[data-deals-status-filter]').setValue('open')
    await flushPromises()
    await wrapper.get('[data-deals-search]').setValue('сервер')
    await wrapper.get('[data-deals-search-btn]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-deal-sort="amount_minor"]').trigger('click')
    await flushPromises()

    const lastSearch = dealCalls[dealCalls.length - 1] ?? ''
    expect(lastSearch).toContain(`pipeline_id=${PIPE_2}`)
    expect(lastSearch).toContain('status=open')
    expect(lastSearch).toContain('search=%D1%81%D0%B5%D1%80%D0%B2%D0%B5%D1%80')
    expect(lastSearch).toContain('sort=amount_minor')
    expect(lastSearch).toContain('dir=desc')

    await wrapper.get('[data-deals-reset-filters]').trigger('click')
    await flushPromises()
    const resetSearch = dealCalls[dealCalls.length - 1] ?? ''
    expect(resetSearch).not.toContain('pipeline_id=')
    expect(resetSearch).not.toContain('status=')
    expect(resetSearch).not.toContain('search=')
    wrapper.unmount()
  })

  it('creates a deal with exact integer minor units and rejects invalid decimal input', async () => {
    let createBody: Record<string, unknown> | null = null
    const ctx = setupHarness('/sales?view=pipeline', (call) => {
      if (call.path === '/api/v1/crm/deals' && call.method === 'POST') {
        createBody = call.body
        return jsonResponse({
          data: {
            id: 'dddddddd-dddd-4ddd-8ddd-dddddddddddd',
            pipeline_id: PIPE_1,
            stage_id: STAGE_NEW,
            status: 'open',
            title: String(call.body?.title),
            amount_minor: String(call.body?.amount_minor),
            currency: String(call.body?.currency),
            version: 1,
          },
        }, 201)
      }
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()

    await wrapper.get('[data-create-deal-btn]').trigger('click')
    await wrapper.get('[data-create-deal-title]').setValue('Новая сделка')
    await wrapper.get('[data-create-deal-amount]').setValue('10.123')
    await wrapper.get('[data-create-deal-sheet]').trigger('submit')
    await flushPromises()

    expect(wrapper.find('[data-create-deal-error]').exists()).toBe(true)
    expect(createBody).toBeNull()

    await wrapper.get('[data-create-deal-amount]').setValue('25000.50')
    await wrapper.get('[data-create-deal-currency]').setValue('USD')
    await wrapper.get('[data-create-deal-sheet]').trigger('submit')
    await flushPromises()

    expect(createBody).toEqual({
      title: 'Новая сделка',
      pipeline_id: PIPE_1,
      amount_minor: '2500050',
      currency: 'USD',
    })
    expect(wrapper.find('[data-deal-pipeline]').text()).toContain('Новая сделка')
    wrapper.unmount()
  })

  it('fails closed on 403 for deals collection and hides create button and rows', async () => {
    let deny = false
    const ctx = setupHarness('/sales?view=pipeline', (call) => {
      if (call.path === '/api/v1/crm/deals' && deny) {
        return problemResponse(403, { title: 'Forbidden' })
      }
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()

    expect(wrapper.find(`[data-deal-card="${DEAL_1}"]`).exists()).toBe(true)
    expect(wrapper.find('[data-create-deal-btn]').exists()).toBe(true)

    deny = true
    ctx.session.activeCompanyId = 'company-2'
    ctx.session.contextEpoch += 1
    await flushPromises()
    await nextTick()

    expect(wrapper.find('[data-deals-forbidden]').exists()).toBe(true)
    expect(wrapper.find('[data-deal-pipeline]').exists()).toBe(false)
    expect(wrapper.find('[data-create-deal-btn]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('isolates deals, filters and modals when queryScope changes', async () => {
    let company = 'company-1'
    const ctx = setupHarness('/sales?view=pipeline', (call) => {
      if (call.path === '/api/v1/crm/deals' && call.method === 'GET') {
        const list =
          company === 'company-1'
            ? makeDeals()
            : [
                {
                  id: 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee',
                  pipeline_id: PIPE_1,
                  stage_id: STAGE_NEW,
                  status: 'open' as const,
                  title: 'Сделка компании 2',
                  amount_minor: '77700',
                  currency: 'RUB',
                  version: 1,
                },
              ]
        return jsonResponse({
          data: list,
          meta: { pipeline_id: PIPE_1, amount_redacted: false, stages: STAGES },
        })
      }
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()

    await wrapper.get('[data-deals-search]').setValue('старый фильтр')
    await wrapper.get('[data-create-deal-btn]').trigger('click')
    expect(wrapper.find('[data-create-deal-sheet]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Поставка серверов')

    company = 'company-2'
    ctx.session.activeCompanyId = 'company-2'
    ctx.session.contextEpoch += 1
    await flushPromises()
    await nextTick()

    expect(wrapper.find('[data-create-deal-sheet]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Поставка серверов')
    expect(wrapper.text()).toContain('Сделка компании 2')
    expect((wrapper.get('[data-deals-search]').element as HTMLInputElement).value).toBe('')
    wrapper.unmount()
  })

  it('switches mobile stage tabs cleanly', async () => {
    const ctx = setupHarness('/sales?view=pipeline', (call) => defaultDealsHandler(call))
    const wrapper = await ctx.mountScreen()

    const workTab = wrapper.get(`[data-pipeline-stage-tab="${STAGE_WORK}"]`)
    await workTab.trigger('click')

    expect(workTab.attributes('aria-selected')).toBe('true')
    expect(wrapper.get(`[data-pipeline-stage="${STAGE_WORK}"]`).classes()).toContain('--mobile-active')
    wrapper.unmount()
  })
})
