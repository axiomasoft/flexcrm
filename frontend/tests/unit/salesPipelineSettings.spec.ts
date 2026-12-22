import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'
import PipelineSettings from '~/features/sales/PipelineSettings.vue'
import SalesScreen from '~/features/sales/SalesScreen.vue'
import type { DealStageSummary, LostReasonOption } from '~/features/sales/DealPanel.vue'
import type { SalesApi, SavedViewItem } from '~/features/sales/ClientPicker.vue'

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
      disabled: Boolean,
      clearable: Boolean,
      loading: Boolean,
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
      maxlength: [Number, String],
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
  const FakeCheckbox = def({
    name: 'FxCheckbox',
    inheritAttrs: false,
    props: {
      checked: Boolean,
      disabled: Boolean,
    },
    emits: ['update:checked'],
    setup(props, { emit, slots, attrs }) {
      return () =>
        create('label', { class: 'fx-checkbox-stub' }, [
          create('input', {
            ...attrs,
            type: 'checkbox',
            checked: props.checked,
            disabled: props.disabled,
            onChange: (event: Event) => {
              emit('update:checked', (event.target as HTMLInputElement).checked)
            },
          }),
          slots.default?.(),
        ])
    },
  })
  const FakeSwitch = def({
    name: 'FxSwitch',
    inheritAttrs: true,
    props: {
      value: Boolean,
      disabled: Boolean,
    },
    emits: ['update:value'],
    setup(props, { emit, attrs }) {
      return () =>
        create('input', {
          ...attrs,
          type: 'checkbox',
          role: 'switch',
          checked: props.value,
          disabled: props.disabled,
          onChange: (event: Event) => {
            emit('update:value', (event.target as HTMLInputElement).checked)
          },
        })
    },
  })
  return {
    ...actual,
    FxSelect: FakeSelect,
    FxInput: FakeInput,
    FxCheckbox: FakeCheckbox,
    FxSwitch: FakeSwitch,
  }
})

vi.mock('~/components/ui/FxSheet.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxSheet',
      props: {
        show: Boolean,
        title: String,
        width: Number,
        busy: Boolean,
      },
      emits: ['close', 'after-leave'],
      setup(props, { slots, emit }) {
        return () =>
          props.show
            ? create('div', { role: 'dialog', 'aria-label': props.title }, [
                create('button', { type: 'button', 'data-sheet-close': '', onClick: () => emit('close') }, 'Закрыть'),
                slots.default?.(),
              ])
            : null
      },
    }),
  }
})

const PIPE_1 = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'
const STAGE_1 = '11111111-1111-4111-8111-111111111111'
const STAGE_2 = '22222222-2222-4222-8222-222222222222'
const STAGE_3 = '33333333-3333-4333-8333-333333333333'
const REASON_1 = '99999999-9999-4999-8999-999999999999'
const VIEW_PRIVATE = '77777777-7777-4777-8777-777777777771'
const VIEW_SHARED = '77777777-7777-4777-8777-777777777772'
const COMPANY_A = '10101010-1010-4010-8010-101010101010'
const COMPANY_B = '20202020-2020-4020-8020-202020202020'

function makeStages(): DealStageSummary[] {
  return [
    {
      id: STAGE_1,
      pipeline_id: PIPE_1,
      code: 'new',
      name: 'Новая заявка',
      semantics: 'open',
      sort_order: 10,
      color_hex: null,
      win_probability: 10,
      default_forecast_category: 'pipeline',
      required_fields: ['title'],
      deal_count: 3,
    },
    {
      id: STAGE_2,
      pipeline_id: PIPE_1,
      code: 'negotiation',
      name: 'Переговоры',
      semantics: 'open',
      sort_order: 20,
      color_hex: null,
      win_probability: 60,
      default_forecast_category: 'best_case',
      required_fields: ['title', 'amount_minor'],
      deal_count: 0,
    },
    {
      id: STAGE_3,
      pipeline_id: PIPE_1,
      code: 'won',
      name: 'Успешно',
      semantics: 'won',
      sort_order: 30,
      color_hex: null,
      win_probability: 100,
      default_forecast_category: 'closed_won',
      required_fields: ['amount_minor'],
      deal_count: 5,
    },
  ]
}

function makeReasons(): LostReasonOption[] {
  return [
    {
      id: REASON_1,
      name: 'Высокая цена',
      code: 'price_high',
      entity_scope: 'deal',
      is_active: true,
      sort_order: 10,
    } as LostReasonOption,
  ]
}

function makeViews(): SavedViewItem[] {
  return [
    {
      id: VIEW_PRIVATE,
      title: 'Мои сделки',
      entityType: 'sales.deal',
      viewType: 'list',
      visibility: 'private',
      version: 1,
    },
    {
      id: VIEW_SHARED,
      title: 'Командная воронка',
      entityType: 'sales.deal',
      viewType: 'list',
      visibility: 'shared',
      version: 2,
    },
  ]
}

function makeMockApi(overrides: Partial<SalesApi> = {}): SalesApi {
  return {
    createStage: vi.fn().mockResolvedValue(makeStages()[0]),
    updateStage: vi.fn().mockResolvedValue(makeStages()[0]),
    deleteStage: vi.fn().mockResolvedValue(undefined),
    createLostReason: vi.fn().mockResolvedValue(makeReasons()[0]),
    updateLostReason: vi.fn().mockResolvedValue(makeReasons()[0]),
    deleteLostReason: vi.fn().mockResolvedValue(undefined),
    createSavedView: vi.fn().mockResolvedValue({
      id: '88888888-8888-4888-8888-888888888888',
      title: 'Новый вид',
      entityType: 'sales.deal',
      viewType: 'list',
      visibility: 'private',
    }),
    updateSavedView: vi.fn().mockResolvedValue(makeViews()[0]),
    deleteSavedView: vi.fn().mockResolvedValue(undefined),
    ...overrides,
  } as unknown as SalesApi
}

function apiError(status: number, title: string, problem: Record<string, unknown> = {}) {
  return Object.assign(new Error(title), {
    status,
    errorCode: `err_${status}`,
    problem: { title, ...problem },
  })
}

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function seedSession(companyId = COMPANY_A) {
  const session = useSessionStore()
  session.user = { id: 'user-1', email: 'manager@example.test', display_name: 'Manager' }
  session.activeCompanyId = companyId
  session.activeRoleId = 'role-sales'
  session.ensureAssertion = vi.fn().mockResolvedValue('test-jwt-token')
  session.contextEpoch = 1
  setApiRuntime({
    config: { ...DEFAULT_RUNTIME_CONFIG, apiBaseUrl: 'http://localhost' },
    session,
    transport: { request: vi.fn() },
    onUnauthorized: vi.fn(),
  })
  return session
}

beforeEach(() => {
  setActivePinia(createPinia())
  seedSession(COMPANY_A)
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('PipelineSettings (UI-46)', () => {
  it('gates pipeline and lost reason management by crm.pipeline.manage while keeping personal views accessible', async () => {
    const wrapper = mount(PipelineSettings, {
      props: {
        stages: makeStages(),
        lostReasons: makeReasons(),
        savedViews: makeViews(),
        canManagePipeline: false,
        canManageSharedViews: false,
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    // Defaults to personal views tab when user lacks crm.pipeline.manage
    expect(wrapper.find('[data-section="views"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="views-isolation-notice"]').text()).toContain('не меняют выдачу')

    // Shared visibility option must NOT be rendered without rights
    const visibilityOptions = wrapper
      .get('[data-new-view-visibility]')
      .findAll('option')
      .map((o) => o.attributes('value'))
    expect(visibilityOptions).toContain('private')
    expect(visibilityOptions).not.toContain('shared')

    // Stages tab shows warning and hides mutation controls
    await wrapper.get('[data-settings-tab="stages"]').trigger('click')
    expect(wrapper.find('[data-testid="pipeline-settings-forbidden"]').text()).toContain('crm.pipeline.manage')
    expect(wrapper.find('[data-testid="stage-rows"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="stage-create-form"]').exists()).toBe(false)

    // Lost reasons tab also fail-closed
    await wrapper.get('[data-settings-tab="lost-reasons"]').trigger('click')
    expect(wrapper.find('[data-testid="lost-reasons-forbidden"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="lost-reason-rows"]').exists()).toBe(false)
  })

  it('edits stage name, sort order, required fields and reorders with up/down controls', async () => {
    const wrapper = mount(PipelineSettings, {
      props: {
        stages: makeStages(),
        pipelineId: PIPE_1,
        canManagePipeline: true,
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    expect(wrapper.find('[data-testid="pipeline-impact-notice"]').text()).toContain('отложены')
    expect(wrapper.get(`[data-stage-move-up="${STAGE_1}"]`).attributes('disabled')).toBeDefined()
    expect(wrapper.get(`[data-stage-move-down="${STAGE_3}"]`).attributes('disabled')).toBeDefined()

    // Rename, update sort_order, toggle required field
    await wrapper.get(`[data-stage-name-input="${STAGE_1}"]`).setValue('Первичный контакт')
    await wrapper.get(`[data-stage-order-input="${STAGE_1}"]`).setValue('15')
    await wrapper.get(`[data-stage-required-field="${STAGE_1}:amount_minor"]`).setValue(true)
    await wrapper.get(`[data-stage-save="${STAGE_1}"]`).trigger('click')

    const emitted = wrapper.emitted('updateStage')
    expect(emitted).toHaveLength(1)
    expect(emitted![0]![0]).toMatchObject({
      stageId: STAGE_1,
      name: 'Первичный контакт',
      sortOrder: 15,
      requiredFields: ['title', 'amount_minor'],
    })
    expect((emitted![0]![0] as { idempotencyKey: string }).idempotencyKey).toMatch(/^stage-patch-/)

    // Move down swaps order with STAGE_2
    await wrapper.get(`[data-stage-move-down="${STAGE_1}"]`).trigger('click')
    const reordered = wrapper.emitted('reorderStages')
    expect(reordered).toHaveLength(1)
    expect(reordered![0]![0]).toMatchObject({
      stageId: STAGE_1,
      direction: 'down',
    })
  })

  it('validates stage edit and creation, keeping user input intact', async () => {
    const wrapper = mount(PipelineSettings, {
      props: {
        stages: makeStages(),
        pipelineId: PIPE_1,
        canManagePipeline: true,
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    // Invalid empty stage name
    await wrapper.get(`[data-stage-name-input="${STAGE_1}"]`).setValue('   ')
    await wrapper.get(`[data-stage-save="${STAGE_1}"]`).trigger('click')
    expect(wrapper.emitted('updateStage')).toBeUndefined()
    expect(wrapper.find('[data-testid="pipeline-settings-error"]').text()).toContain('не может быть пустым')

    // Invalid non-integer sort order
    await wrapper.get(`[data-stage-name-input="${STAGE_1}"]`).setValue('ОК')
    await wrapper.get(`[data-stage-order-input="${STAGE_1}"]`).setValue('12.5')
    await wrapper.get(`[data-stage-save="${STAGE_1}"]`).trigger('click')
    expect(wrapper.emitted('updateStage')).toBeUndefined()
    expect(wrapper.find('[data-testid="pipeline-settings-error"]').text()).toContain('целым числом')

    // Create stage validation: invalid code and out-of-range probability
    await wrapper.get('[data-new-stage-name]').setValue('Договор')
    await wrapper.get('[data-new-stage-code]').setValue('плохой код!')
    await wrapper.get('[data-testid="stage-create-form"]').trigger('submit')
    expect(wrapper.emitted('createStage')).toBeUndefined()
    expect(wrapper.find('[data-new-stage-error]').exists()).toBe(true)
    expect((wrapper.get('[data-new-stage-name]').element as HTMLInputElement).value).toBe('Договор')

    await wrapper.get('[data-new-stage-code]').setValue('contract_sign')
    await wrapper.get('[data-new-stage-probability]').setValue('150')
    await wrapper.get('[data-testid="stage-create-form"]').trigger('submit')
    expect(wrapper.emitted('createStage')).toBeUndefined()
    expect(wrapper.find('[data-new-stage-error]').text()).toContain('от 0 до 100')

    // Valid creation
    await wrapper.get('[data-new-stage-probability]').setValue('80')
    await wrapper.get('[data-new-stage-required="currency"]').setValue(true)
    await wrapper.get('[data-testid="stage-create-form"]').trigger('submit')
    expect(wrapper.emitted('createStage')).toHaveLength(1)
    expect(wrapper.emitted('createStage')![0]![0]).toMatchObject({
      pipelineId: PIPE_1,
      name: 'Договор',
      code: 'contract_sign',
      winProbability: 80,
      requiredFields: ['currency'],
      sortOrder: 40,
    })
  })

  it('C17-06 blocks occupied and unverified stages including a filtered zero', async () => {
    const api = makeMockApi()
    const wrapper = mount(PipelineSettings, {
      props: { stages: makeStages(), pipelineId: PIPE_1, canManagePipeline: true, api },
      global: { plugins: [vaporInteropPlugin] },
    })
    for (const id of [STAGE_1, STAGE_2]) {
      await wrapper.get(`[data-stage-delete="${id}"]`).trigger('click')
      expect(wrapper.find('[data-stage-delete-target]').exists()).toBe(false)
      expect(wrapper.get('[data-stage-delete-confirm-btn]').attributes('disabled')).toBeDefined()
      await wrapper.get('[data-stage-delete-confirm-btn]').trigger('click')
    }
    expect(api.deleteStage).not.toHaveBeenCalled()
  })

  it('C17-15 creates and renames with supported fields and requests fresh data', async () => {
    const api = makeMockApi()
    const wrapper = mount(PipelineSettings, {
      props: { stages: makeStages(), pipelineId: PIPE_1, canManagePipeline: true, api },
      global: { plugins: [vaporInteropPlugin] },
    })
    await wrapper.get('[data-new-stage-name]').setValue('Договор')
    await wrapper.get('[data-new-stage-code]').setValue('contract')
    await wrapper.get('[data-testid="stage-create-form"]').trigger('submit')
    await flushPromises()
    expect(vi.mocked(api.createStage).mock.calls[0]![0]).not.toHaveProperty('required_fields')
    await wrapper.get(`[data-stage-name-input="${STAGE_1}"]`).setValue('Старт')
    await wrapper.get(`[data-stage-save="${STAGE_1}"]`).trigger('click')
    await flushPromises()
    const update = vi.mocked(api.updateStage).mock.calls[0]![1]
    expect(update.name).toBe('Старт')
    expect(update).not.toHaveProperty('required_fields')
    expect(wrapper.emitted('refresh')).toHaveLength(2)
  })

  it('manages lost reasons: create, rename, scope, active toggle, delete confirm', async () => {
    const wrapper = mount(PipelineSettings, {
      props: {
        stages: makeStages(),
        lostReasons: makeReasons(),
        canManagePipeline: true,
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    await wrapper.get('[data-settings-tab="lost-reasons"]').trigger('click')
    await wrapper.get(`[data-lost-reason-name="${REASON_1}"]`).setValue('Бюджет урезан')
    await wrapper.get(`[data-lost-reason-scope="${REASON_1}"]`).setValue('all')
    await wrapper.get(`[data-lost-reason-active="${REASON_1}"]`).setValue(false)
    await wrapper.get(`[data-lost-reason-save="${REASON_1}"]`).trigger('click')

    expect(wrapper.emitted('updateLostReason')).toHaveLength(1)
    expect(wrapper.emitted('updateLostReason')![0]![0]).toMatchObject({
      reasonId: REASON_1,
      name: 'Бюджет урезан',
      entityScope: 'all',
      isActive: false,
    })

    // Delete with confirmation
    await wrapper.get(`[data-lost-reason-delete="${REASON_1}"]`).trigger('click')
    await wrapper.get(`[data-lost-reason-delete-confirm="${REASON_1}"]`).trigger('click')
    expect(wrapper.emitted('deleteLostReason')).toHaveLength(1)

    // Create new lost reason
    await wrapper.get('[data-new-reason-name]').setValue('Ушли к конкуренту')
    await wrapper.get('[data-new-reason-code]').setValue('competitor')
    await wrapper.get('[data-testid="lost-reason-create-form"]').trigger('submit')
    expect(wrapper.emitted('createLostReason')).toHaveLength(1)
    expect(wrapper.emitted('createLostReason')![0]![0]).toMatchObject({
      name: 'Ушли к конкуренту',
      code: 'competitor',
      entityScope: 'deal',
    })
  })

  it('supports shared saved views only when authorized, column toggles, apply and preview tab', async () => {
    const wrapper = mount(PipelineSettings, {
      props: {
        stages: makeStages(),
        savedViews: makeViews(),
        activeViewId: VIEW_PRIVATE,
        canManagePipeline: true,
        canManageSharedViews: true,
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    await wrapper.get('[data-settings-tab="views"]').trigger('click')
    const visibilityOptions = wrapper
      .get('[data-new-view-visibility]')
      .findAll('option')
      .map((o) => o.attributes('value'))
      .filter(Boolean)
    expect(visibilityOptions).toEqual(['private', 'shared'])

    await wrapper.get(`[data-view-apply="${VIEW_SHARED}"]`).trigger('click')
    expect(wrapper.emitted('selectSavedView')).toEqual([[VIEW_SHARED]])

    await wrapper.get('[data-new-view-title]').setValue('Общий отчёт')
    await wrapper.get('[data-new-view-visibility]').setValue('shared')
    await wrapper.get('[data-view-column="owner_id"]').setValue(true)
    await wrapper.get('[data-testid="saved-view-create-form"]').trigger('submit')
    expect(wrapper.emitted('createSavedView')).toHaveLength(1)
    expect(wrapper.emitted('createSavedView')![0]![0]).toMatchObject({
      title: 'Общий отчёт',
      visibility: 'shared',
    })
    expect((wrapper.emitted('createSavedView')![0]![0] as { displayFields: string[] }).displayFields).toContain(
      'owner_id',
    )

    // Preview tab reflects selected columns and stages
    await wrapper.get('[data-settings-tab="preview"]').trigger('click')
    expect(wrapper.findAll('[data-preview-stage]')).toHaveLength(3)
    expect(wrapper.find('[data-testid="pipeline-preview-columns"]').text()).toContain('Ответственный')
  })

  it('C17-16 saves current filters, sort and selected columns and applies the server viewId', async () => {
    const creates: Record<string, unknown>[] = []
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = new URL(String(input), 'http://localhost')
      if (url.pathname.endsWith('/saved-views') && init?.method === 'POST') {
        const body = JSON.parse(String(init.body))
        creates.push(body)
        return jsonResponse({ ...body, viewId: VIEW_PRIVATE }, 201)
      }
      if (url.pathname.endsWith('/execute')) {
        return jsonResponse({ viewId: VIEW_PRIVATE, entityType: 'sales.deal', rows: [], _fls_masked_fields: [] })
      }
      if (url.pathname.endsWith('/deals')) return jsonResponse({ data: [], meta: { stages: makeStages() } })
      return jsonResponse({ data: [] })
    }))
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/sales', component: SalesScreen }] })
    await router.push(`/sales?view=list&pipeline=${PIPE_1}&status=open&q=Договор&sort=title&dir=asc`)
    const wrapper = mount(RouterView, { global: { plugins: [router, vaporInteropPlugin] } })
    await flushPromises()
    await wrapper.get('[data-open-pipeline-settings]').trigger('click')
    await wrapper.get('[data-settings-tab="views"]').trigger('click')
    await wrapper.get('[data-new-view-title]').setValue('В работе')
    await wrapper.get('[data-view-column="amount_minor"]').setValue(false)
    await wrapper.get('[data-view-column="owner_id"]').setValue(true)
    await wrapper.get('[data-testid="saved-view-create-form"]').trigger('submit')
    await flushPromises()
    expect(creates[0]).toMatchObject({
      title: 'В работе', visibility: 'private', entityType: 'sales.deal',
      displayFields: ['title', 'stage_id', 'currency', 'status', 'owner_id'],
    })
    expect(JSON.parse(String(creates[0]!.filterAstJson))).toEqual({ combinator: 'and', items: [
      { field: 'pipeline_id', op: 'eq', value: PIPE_1 },
      { field: 'status', op: 'eq', value: 'open' },
      { field: 'title', op: 'contains', value: 'Договор' },
    ] })
    expect(JSON.parse(String(creates[0]!.sortSpecJson))).toEqual([{ field: 'title', direction: 'asc' }])
    expect(router.currentRoute.value.query.viewId).toBe(VIEW_PRIVATE)
    wrapper.unmount()
  })

  it('guards against double-click submissions while stage mutation is in flight', async () => {
    let resolveUpdate!: () => void
    const updateStage = vi.fn().mockImplementation(
      () => new Promise<DealStageSummary>((resolve) => { resolveUpdate = () => resolve(makeStages()[0]!) }),
    )
    const api = makeMockApi({ updateStage })
    const wrapper = mount(PipelineSettings, {
      props: {
        stages: makeStages(),
        canManagePipeline: true,
        api,
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    const btn = wrapper.get(`[data-stage-save="${STAGE_1}"]`)
    await btn.trigger('click')
    await btn.trigger('click')
    expect(updateStage).toHaveBeenCalledTimes(1)

    resolveUpdate()
    await flushPromises()
    expect(wrapper.find('[data-testid="pipeline-settings-success"]').exists()).toBe(true)
  })

  it('handles 403 fail-closed and preserves input on 409, 422 and network errors', async () => {
    const updateStage = vi
      .fn()
      .mockRejectedValueOnce(apiError(409, 'Version conflict'))
      .mockRejectedValueOnce(
        apiError(422, 'Validation failed', { errors: { name: ['Слишком короткое'] } }),
      )
      .mockRejectedValueOnce(new TypeError('Failed to fetch'))
      .mockRejectedValueOnce(apiError(403, 'Forbidden'))

    const api = makeMockApi({ updateStage })
    const wrapper = mount(PipelineSettings, {
      props: {
        stages: makeStages(),
        canManagePipeline: true,
        api,
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    const nameInput = wrapper.get(`[data-stage-name-input="${STAGE_1}"]`)
    await nameInput.setValue('Черновик стадии')

    // 409 Conflict preserves draft
    await wrapper.get(`[data-stage-save="${STAGE_1}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="pipeline-settings-error"]').text()).toContain('409')
    expect((nameInput.element as HTMLInputElement).value).toBe('Черновик стадии')

    // 422 Unprocessable preserves draft and displays details
    await wrapper.get(`[data-stage-save="${STAGE_1}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="pipeline-settings-validation"]').text()).toContain('Слишком короткое')
    expect((nameInput.element as HTMLInputElement).value).toBe('Черновик стадии')

    // Network error preserves draft
    await wrapper.get(`[data-stage-save="${STAGE_1}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="pipeline-settings-error"]').text()).toContain('Нет соединения')
    expect((nameInput.element as HTMLInputElement).value).toBe('Черновик стадии')

    // 403 Forbidden fails closed and wipes stage editor
    await wrapper.get(`[data-stage-save="${STAGE_1}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="pipeline-settings-forbidden"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="stage-rows"]').exists()).toBe(false)
  })

  it('isolates drafts, errors and forbidden state when queryScope changes', async () => {
    const updateStage = vi.fn().mockRejectedValueOnce(apiError(403, 'Forbidden'))
    const api = makeMockApi({ updateStage })
    const session = useSessionStore()
    const wrapper = mount(PipelineSettings, {
      props: {
        stages: makeStages(),
        canManagePipeline: true,
        api,
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    await wrapper.get(`[data-stage-name-input="${STAGE_1}"]`).setValue('Из компании A')
    await wrapper.get(`[data-stage-save="${STAGE_1}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="pipeline-settings-forbidden"]').exists()).toBe(true)

    // Switch queryScope to company B
    session.activeCompanyId = COMPANY_B
    session.contextEpoch = 2
    await nextTick()
    await flushPromises()

    expect(wrapper.find('[data-testid="pipeline-settings-forbidden"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="pipeline-settings-error"]').exists()).toBe(false)
    expect((wrapper.get(`[data-stage-name-input="${STAGE_1}"]`).element as HTMLInputElement).value).toBe(
      'Новая заявка',
    )
  })

  it('wires PipelineSettings inside SalesScreen and syncs selected viewId to the route query', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = new URL(typeof input === 'string' ? input : input.toString(), 'http://localhost')
      if (url.pathname === '/api/v1/crm/deals') {
        return jsonResponse({
          data: [],
          meta: {
            stages: makeStages(),
            capabilities: {
              can_manage_pipeline: true,
              can_move_stage: true,
              can_create_deal: true,
              can_edit_deal: true,
            },
          },
        })
      }
      if (url.pathname === '/api/v1/crm/pipelines') return jsonResponse({ data: [{ id: PIPE_1, name: 'Основная' }] })
      if (url.pathname === '/api/v1/crm/lost-reasons') return jsonResponse({ data: makeReasons() })
      if (url.pathname === '/api/v1/views/saved-views') return jsonResponse({ data: makeViews() })
      if (url.pathname === `/api/v1/views/saved-views/${VIEW_SHARED}/execute`) {
        return jsonResponse({
          data: {
            viewId: VIEW_SHARED,
            entityType: 'sales.deal',
            viewType: 'list',
            rows: [],
            _fls_masked_fields: [],
          },
        })
      }
      return jsonResponse({ data: [] })
    })
    vi.stubGlobal('fetch', fetchMock)

    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/sales', component: SalesScreen },
        { path: '/:pathMatch(.*)*', component: defineComponent({ render: () => h('div') }) },
      ],
    })
    await router.push('/sales?tab=deals&view=pipeline')
    await router.isReady()

    const wrapper = mount(RouterView, {
      global: {
        plugins: [router, vaporInteropPlugin],
        stubs: { NuxtLink: { template: '<a><slot /></a>' } },
      },
    })
    await flushPromises()

    await wrapper.get('[data-open-pipeline-settings]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="pipeline-settings"]').exists()).toBe(true)

    await wrapper.get('[data-settings-tab="views"]').trigger('click')
    await wrapper.get(`[data-view-apply="${VIEW_SHARED}"]`).trigger('click')
    await flushPromises()

    expect(router.currentRoute.value.query.viewId).toBe(VIEW_SHARED)
    expect(wrapper.find('[data-testid="pipeline-settings"]').exists()).toBe(false)
  })
})
