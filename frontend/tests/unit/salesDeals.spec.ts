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
import { workspaceExtensions } from '~/core/contracts/extensions'
import TaskFormMock from '~/features/tasks/TaskForm.vue'
import TaskPanelMock from '~/features/tasks/TaskPanel.vue'

vi.mock('~/features/tasks/TaskForm.vue', () => ({
  default: defineComponent({
    emits: ['created'],
    setup: (_, { emit }) => () => h('button', { 'data-task-create': '', onClick: () => emit('created', DEAL_3) }),
  }),
}))
vi.mock('~/features/tasks/TaskPanel.vue', () => ({
  default: defineComponent({
    props: { id: String },
    emits: ['close'],
    setup: (props, { emit }) => () => h('button', { 'data-task-back': '', onClick: () => emit('close') }, props.id),
  }),
}))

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
          provide: {
            [workspaceExtensions]: { TaskForm: TaskFormMock, TaskPanel: TaskPanelMock },
          },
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
      if (call.path.endsWith('/close-preview')) {
        const dealId = call.path.split('/').at(-2)
        const currentVersion = dealId === DEAL_1 ? 1 : 2
        return jsonResponse({ dealId, targetStageId: STAGE_WON, currentVersion, canClose: true,
          partial: false, blockers: [], openTasks: [], activeQuotes: [], openActivities: [] })
      }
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

    expect(moved).toHaveLength(0)
    await wrapper.get('[data-testid="deal-close-confirm"]').trigger('click')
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

    expect(moved).toHaveLength(1)
    await wrapper.get('[data-testid="deal-close-confirm"]').trigger('click')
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
      if (call.path.endsWith('/close-preview')) {
        return jsonResponse({ dealId: DEAL_NO_AMOUNT, targetStageId: STAGE_LOST, currentVersion: 3,
          canClose: true, partial: false, blockers: [], openTasks: [], activeQuotes: [], openActivities: [] })
      }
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

    await wrapper.get('[data-testid="deal-lost-reason-select"]').setValue(REASON_PRICE)
    await wrapper.get('[data-testid="deal-lost-confirm"]').trigger('click')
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

    await wrapper.get('[data-deal-view-switch="pipeline"]').trigger('click')
    await flushPromises()
    const query = { q: 'сервер', status: 'open', pipeline: PIPE_2, sort: 'amount_minor', dir: 'desc' }
    expect(ctx.router.currentRoute.value.query).toMatchObject(query)
    const reload = setupHarness(ctx.router.currentRoute.value.fullPath, call => defaultDealsHandler(call))
    const reloaded = await reload.mountScreen()
    expect(reload.calls.find(c => c.path.endsWith('/deals'))?.search).toBe(lastSearch)
    await reloaded.get('[data-deal-view-switch="list"]').trigger('click')
    await flushPromises()
    expect(reload.router.currentRoute.value.query).toMatchObject(query)
    reloaded.unmount()
    globalThis.fetch = ctx.fetchMock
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

describe('C17 Sales regressions', () => {
  it('C17-03 keeps a collection denial even when a saved view would return rows', async () => {
    const ctx = setupHarness(`/sales?view=list&viewId=${PIPE_1}&deal=${DEAL_1}`, call => {
      if (call.path.endsWith('/deals')) return problemResponse(403, { title: 'Denied' })
      if (call.path.endsWith('/execute')) return jsonResponse({ viewId: PIPE_1, entityType: 'sales.deal', rows: makeDeals() })
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()
    expect(wrapper.find('[data-deals-forbidden]').exists()).toBe(true)
    expect(wrapper.find('[data-deal-row]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="deal-panel"]').exists()).toBe(false)
    expect(ctx.calls.some(c => c.path.endsWith('/execute'))).toBe(false)
    wrapper.unmount()
  })

  it('C17-03/16 ignores a late private view after switching company and user', async () => {
    let resolve!: (response: Response) => void
    const delayed = new Promise<Response>(done => { resolve = done })
    const ctx = setupHarness(`/sales?view=list&viewId=${PIPE_1}`, call =>
      call.path.endsWith('/execute') ? delayed : defaultDealsHandler(call))
    const wrapper = await ctx.mountScreen()
    ctx.session.activeCompanyId = 'company-2'
    ctx.session.identity = { id: 'user-2', name: 'Второй', email: 'second@example.test', avatar_url: null, locale: 'ru', timezone: 'UTC' }
    ctx.session.contextEpoch++
    await flushPromises()
    resolve(jsonResponse({ viewId: PIPE_1, entityType: 'sales.deal', rows: [{ ...makeDeals()[0], title: 'Чужое' }] }))
    await flushPromises()
    expect(ctx.router.currentRoute.value.query.viewId).toBeUndefined()
    expect(ctx.calls.filter(c => c.path.endsWith('/execute'))).toHaveLength(1)
    expect(wrapper.text()).not.toContain('Чужое')
    wrapper.unmount()
  })

  it('C17-05 isolates drafts and tracks the deal URL through a conflict and navigation', async () => {
    const ctx = setupHarness(`/sales?view=list&deal=${DEAL_1}`, call => {
      if (call.path.endsWith('/timeline') && call.method === 'POST') return problemResponse(409, { title: 'Conflict' })
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()
    const input = () => wrapper.get('[data-testid="timeline-note-input"]')
    const submit = () => wrapper.get('[data-testid="timeline-note-submit"]').trigger('click')
    await input().setValue('Только первая сделка')
    await submit()
    await flushPromises()
    expect((input().element as HTMLInputElement).value).toBe('Только первая сделка')
    await ctx.router.replace(`/sales?view=list&deal=${DEAL_2}`)
    await flushPromises()
    expect(wrapper.get('[data-testid="deal-panel"]').text()).toContain('Облачная подписка')
    expect((input().element as HTMLInputElement).value).toBe('')
    await submit()
    await flushPromises()
    expect(ctx.calls.filter(c => c.method === 'POST')).toHaveLength(1)
    await input().setValue('Вторая')
    await wrapper.get(`[data-open-deal="${DEAL_1}"]`).trigger('click')
    await flushPromises()
    expect((input().element as HTMLInputElement).value).toBe('')
    expect(ctx.router.currentRoute.value.query.deal).toBe(DEAL_1)
    wrapper.unmount()
  })

  it('C17-10 formats exact large amounts on the board, list and panel', async () => {
    const rows = makeDeals().slice(0, 2).map(row => ({ ...row, amount_minor: '9007199254740993' }))
    const ctx = setupHarness(`/sales?view=pipeline&deal=${DEAL_1}`, call => defaultDealsHandler(call, rows))
    const wrapper = await ctx.mountScreen()
    const compact = (selector: string) => wrapper.get(selector).text().replace(/\s+/g, '')
    expect(compact(`[data-stage-total="${STAGE_NEW}"]`)).toContain('90071992547409,93₽')
    expect(compact(`[data-stage-total="${STAGE_NEW}"]`)).toContain('90071992547409,93$')
    expect(compact('[data-testid="deal-panel"]')).toContain('90071992547409,93₽')
    await wrapper.get('[data-deal-view-switch="list"]').trigger('click')
    await flushPromises()
    expect(compact(`[data-deal-amount="${DEAL_2}"]`)).toContain('90071992547409,93$')
    wrapper.unmount()
  })

  it('C17-11 rejects transitions requiring a hidden amount without sending PATCH', async () => {
    const ctx = setupHarness(`/sales?view=pipeline&deal=${DEAL_1}`, call =>
      defaultDealsHandler(call, [{ ...makeDeals()[0]!, amount_minor: null }], { amount_redacted: true }))
    const wrapper = await ctx.mountScreen()
    await wrapper.get(`[data-deal-card="${DEAL_1}"]`).trigger('keydown', { key: 'ArrowRight', altKey: true })
    await flushPromises()
    expect(wrapper.get('[data-sales-notice]').text()).toContain('скрытая')
    expect(wrapper.find('[data-transition-amount]').exists()).toBe(false)
    await wrapper.get(`[data-stage-id="${STAGE_WORK}"]`).trigger('click')
    expect(wrapper.find('[data-testid="deal-edit-amount"]').exists()).toBe(false)
    expect(ctx.calls.some(c => c.method !== 'GET')).toBe(false)
    wrapper.unmount()
  })

  it.each(['pipeline', 'list'])('C17-12/13 blocks both closing stages from %s on open tasks and activities', async view => {
    const ctx = setupHarness(`/sales?view=${view}`, call => {
      if (call.path.endsWith('/close-preview')) return jsonResponse({
        dealId: DEAL_1, targetStageId: call.body?.targetStageId, currentVersion: 1, canClose: false,
        partial: false, blockers: [{ kind: 'open_task' }, { kind: 'open_activity' }], activeQuotes: [],
        openTasks: [{ id: 'task', title: 'Проверить договор', status: 'open', version: 1 }],
        openActivities: [{ id: 'act', subject: 'Позвонить', status: 'planned' }],
      })
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()
    const menu = view === 'list' ? 'deal-list-move' : 'deal-move'
    for (const stage of [STAGE_WON, STAGE_LOST]) {
      await wrapper.get(`[data-${menu}-trigger="${DEAL_1}"]`).trigger('click')
      await wrapper.get(`[data-${menu}-select="${DEAL_1}"]`).setValue(stage)
      await wrapper.get(`[data-${menu}-apply="${DEAL_1}"]`).trigger('click')
      await flushPromises()
      expect(ctx.calls.filter(c => c.path.endsWith('/close-preview')).at(-1)?.body)
        .toEqual({ targetStageId: stage, expectedVersion: 1 })
      const preview = wrapper.get('[data-testid="deal-close-preview"]')
      expect(preview.text()).toContain('Проверить договор')
      expect(preview.text()).toContain('Позвонить')
      if (stage === STAGE_LOST) await wrapper.get('[data-testid="deal-lost-reason-select"]').setValue(REASON_PRICE)
      const button = stage === STAGE_WON ? 'deal-close-confirm' : 'deal-lost-confirm'
      expect(wrapper.get(`[data-testid="${button}"]`).attributes('disabled')).toBeDefined()
    }
    expect(ctx.calls.some(c => c.path.endsWith('/stage'))).toBe(false)
    wrapper.unmount()
  })

  it('C17-13 requires missing fields before a lost preview and uses the updated version', async () => {
    const deal = { ...makeDeals()[0]!, amount_minor: null }
    const stages = STAGES.map(stage => stage.id === STAGE_LOST ? { ...stage, required_fields: ['amount_minor'] } : stage)
    const ctx = setupHarness(`/sales?view=list&deal=${DEAL_1}`, call => {
      if (call.method === 'PATCH') return jsonResponse({ ...deal, amount_minor: '25000', version: 2 })
      return defaultDealsHandler(call, [deal], { stages })
    })
    const wrapper = await ctx.mountScreen()
    const lose = () => wrapper.get(`[data-stage-id="${STAGE_LOST}"]`).trigger('click')
    await lose()
    expect(wrapper.find('[data-testid="deal-required-fields-box"]').exists()).toBe(true)
    expect(ctx.calls.some(c => c.path.endsWith('/close-preview'))).toBe(false)
    await wrapper.get('[data-testid="deal-edit-amount"]').setValue('25000')
    await wrapper.get('[data-testid="deal-save-fields"]').trigger('click')
    await flushPromises()
    await lose()
    await flushPromises()
    expect(ctx.calls.find(c => c.path.endsWith('/close-preview'))?.body).toEqual({ targetStageId: STAGE_LOST, expectedVersion: 2 })
    expect(ctx.calls.some(c => c.path.endsWith('/stage'))).toBe(false)
    wrapper.unmount()
  })

  it('C17-08/14 links an existing contact and keeps the relation when comparison is cancelled', async () => {
    const contacts = [{ id: PIPE_1, full_name: 'Иван Петров' }, { id: PIPE_2, full_name: 'Иван П.' }]
    const ctx = setupHarness(`/sales?view=list&deal=${DEAL_1}`, call => {
      if (call.path.endsWith('/contacts')) return jsonResponse(contacts)
      if (call.path.endsWith('/contacts/' + PIPE_1)) return jsonResponse(contacts[0])
      if (call.path.endsWith('/merge-preview')) return jsonResponse({ ...call.body, entity_type: 'contact',
        expected_versions: { [PIPE_1]: 1, [PIPE_2]: 2 }, fields: [], transferable_links: { deals: 1 } })
      if (call.path === '/api/v1/entities/relations') return jsonResponse({ relation: { relation_id: 'relation' } })
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()
    await wrapper.get('[data-pick-client]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-contact-select]').setValue(PIPE_1)
    await wrapper.get('[data-link-contact]').trigger('click')
    await flushPromises()
    expect(ctx.calls.find(c => c.path === '/api/v1/entities/relations')?.body).toMatchObject({
      sourceType: 'sales.deal', sourceId: DEAL_1, targetType: 'sales.contact', targetId: PIPE_1,
    })
    await wrapper.get('[data-open-contact]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-client-panel-merge]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-merge-candidate]').setValue(PIPE_2)
    await flushPromises()
    await wrapper.get('[data-merge-cancel]').trigger('click')
    await flushPromises()
    expect(ctx.calls.some(c => c.path.endsWith('/merge'))).toBe(false)
    expect(wrapper.get('[data-deal-client]').text()).toContain('Иван Петров')
    expect(wrapper.get(`[data-deal-row="${DEAL_1}"]`).text()).toContain('Иван Петров')
    expect(wrapper.get('[data-deal-client]').text()).toContain('Звонок 14:00')
    wrapper.unmount()
  })

  it('C17-14 reflects the same next activity, client and amount in the panel, table and board', async () => {
    const ctx = setupHarness(`/sales?view=list&deal=${DEAL_1}`, call => {
      if (call.path.endsWith('/activities') && call.method === 'POST') return jsonResponse({ data: { id: PIPE_2, created: true } })
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()
    await wrapper.get('[data-testid="timeline-quick-meeting"]').trigger('click')
    await wrapper.get('[data-testid="next-activity-subject"]').setValue('Встреча по поставке')
    await wrapper.get('[data-testid="next-activity-submit"]').trigger('click')
    await flushPromises()
    const check = (selector: string) => {
      const text = wrapper.get(selector).text()
      expect(text).toContain('Встреча по поставке')
      expect(text).toContain('ООО «Альфа»')
      expect(text.replace(/\s/g, '')).toContain('15000,00₽')
    }
    check('[data-testid="deal-panel"]')
    check(`[data-deal-row="${DEAL_1}"]`)
    await wrapper.get('[data-deal-view-switch="pipeline"]').trigger('click')
    await flushPromises()
    check(`[data-deal-card="${DEAL_1}"]`)
    wrapper.unmount()
  })

  it('C17-14 creates a linked task, returns to the same deal and checks it before closing', async () => {
    let linked = false
    const link = {
      relation_id: 'link', relation_kind: 'related', relation_state: 'active', created_at: '2026-12-20T10:00:00Z',
      source: { type: 'sales.deal', id: DEAL_1 }, target: { type: 'tasks.task', id: DEAL_3 },
    }
    const ctx = setupHarness(`/sales?view=list&deal=${DEAL_1}`, call => {
      if (call.method === 'POST' && call.path === '/api/v1/entities/relations') {
        linked = call.body?.sourceId === DEAL_1 && call.body.targetId === DEAL_3 && call.body.targetType === 'tasks.task'
        return jsonResponse({ relation: link, changed: true })
      }
      if (call.path.endsWith('/relations')) return jsonResponse({ relations: linked ? [link] : [] })
      if (call.path.endsWith('/close-preview')) return jsonResponse({
        dealId: DEAL_1, targetStageId: STAGE_WON, currentVersion: 1, canClose: true, partial: false,
        blockers: [], openTasks: [], openActivities: [], activeQuotes: [],
      })
      if (call.path === '/api/v1/tasks/tasks/' + DEAL_3) {
        return jsonResponse({ data: { id: DEAL_3, status: 'in_progress', title: 'Подготовить счёт', version: 1 } })
      }
      return defaultDealsHandler(call)
    })
    const wrapper = await ctx.mountScreen()
    await wrapper.get('[data-testid="timeline-quick-task"]').trigger('click')
    await vi.waitFor(() => expect(wrapper.find('[data-task-create]').exists()).toBe(true))
    await wrapper.get('[data-task-create]').trigger('click')
    await vi.waitFor(() => expect(wrapper.find('[data-task-back]').exists()).toBe(true))
    expect(linked).toBe(true)
    await wrapper.get('[data-task-back]').trigger('click')
    await vi.waitFor(() => expect(wrapper.find('[data-open-entry="link"]').exists()).toBe(true))
    await wrapper.get('[data-open-entry="link"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-task-back]').text()).toBe(DEAL_3)
    await wrapper.get('[data-task-back]').trigger('click')
    expect(ctx.router.currentRoute.value.query.deal).toBe(DEAL_1)
    await wrapper.get(`[data-stage-id="${STAGE_WON}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="deal-close-preview"]').text()).toContain('Подготовить счёт')
    expect(wrapper.get('[data-testid="deal-close-confirm"]').attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('C17-16 reopens projected columns and moves with the base version in both views', async () => {
    const rows = makeDeals()
    const ctx = setupHarness(`/sales?view=list&viewId=${PIPE_1}`, call => {
      if (call.path.endsWith('/saved-views')) return jsonResponse({ items: [
        { view_id: PIPE_1, entity_type: 'sales.deal', title: 'Мои', visibility: 'private', view_type: 'list' },
      ] })
      if (call.path.endsWith('/execute')) return jsonResponse({ viewId: PIPE_1, entityType: 'sales.deal',
        rows: [{ id: DEAL_1, title: rows[0]!.title, stage_id: STAGE_NEW }], _fls_masked_fields: [] })
      if (call.path.endsWith('/stage')) {
        rows[0] = { ...rows[0]!, stage_id: STAGE_WORK, version: 2 }
        return jsonResponse(rows[0])
      }
      return defaultDealsHandler(call, rows)
    })
    const wrapper = await ctx.mountScreen()
    expect(wrapper.get('[data-saved-view-select]').text()).toContain('Мои')
    expect(wrapper.get('[data-deals-table]').text()).not.toContain('Сумма')
    await wrapper.get(`[data-deal-list-move-trigger="${DEAL_1}"]`).trigger('click')
    await wrapper.get(`[data-deal-list-move-select="${DEAL_1}"]`).setValue(STAGE_WORK)
    await wrapper.get(`[data-deal-list-move-apply="${DEAL_1}"]`).trigger('click')
    await flushPromises()
    expect(ctx.calls.find(c => c.path.endsWith('/stage'))?.body).toEqual({ stage_id: STAGE_WORK, version: 1 })
    const row = () => wrapper.get(`[data-deal-row="${DEAL_1}"]`)
    expect(row().attributes('data-deal-stage')).toBe(STAGE_WORK)
    await wrapper.get('[data-saved-view-clear]').trigger('click')
    await flushPromises()
    expect(row().attributes('data-deal-stage')).toBe(STAGE_WORK)
    expect(wrapper.get('[data-deals-table]').text()).toContain('Сумма')
    wrapper.unmount()
  })
})
