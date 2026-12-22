import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'
import ActivityTimeline, { type DealTimelineEntry } from '~/features/sales/ActivityTimeline.vue'
import DealPanel, {
  type DealClosePreview,
  type DealRecord,
  type DealStageSummary,
  type LostReasonOption,
} from '~/features/sales/DealPanel.vue'
import NextActivity from '~/features/sales/NextActivity.vue'
import SalesScreen from '~/features/sales/SalesScreen.vue'
import { newSalesIdempotencyKey } from '~/features/sales/ClientPicker.vue'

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
  return {
    ...actual,
    FxSelect: FakeSelect,
    FxInput: FakeInput,
  }
})

const PIPE_1 = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'
const STAGE_NEW = '11111111-1111-4111-8111-111111111111'
const STAGE_WORK = '22222222-2222-4222-8222-222222222222'
const STAGE_WON = '33333333-3333-4333-8333-333333333333'
const STAGE_LOST = '44444444-4444-4444-8444-444444444444'
const DEAL_1 = '55555555-5555-4555-8555-555555555555'
const ACT_1 = '66666666-6666-4666-8666-666666666666'
const ACT_2 = '77777777-7777-4777-8777-777777777777'
const TASK_1 = '88888888-8888-4888-8888-888888888888'
const REASON_PRICE = '99999999-9999-4999-8999-999999999999'
const COMPANY_A = '10101010-1010-4010-8010-101010101010'
const COMPANY_B = '20202020-2020-4020-8020-202020202020'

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
    total_amount_minor: 150000,
  },
  {
    id: STAGE_WORK,
    pipeline_id: PIPE_1,
    code: 'work',
    name: 'В работе',
    semantics: 'open',
    sort_order: 2,
    color_hex: null,
    win_probability: 40,
    default_forecast_category: 'best_case',
    required_fields: ['amount_minor'],
    deal_count: 0,
    total_amount_minor: 0,
  },
  {
    id: STAGE_WON,
    pipeline_id: PIPE_1,
    code: 'won',
    name: 'Выиграна',
    semantics: 'won',
    sort_order: 3,
    color_hex: null,
    win_probability: 100,
    default_forecast_category: 'closed',
    required_fields: [],
    deal_count: 0,
    total_amount_minor: 0,
  },
  {
    id: STAGE_LOST,
    pipeline_id: PIPE_1,
    code: 'lost',
    name: 'Проиграна',
    semantics: 'lost',
    sort_order: 4,
    color_hex: null,
    win_probability: 0,
    default_forecast_category: 'omitted',
    required_fields: [],
    deal_count: 0,
    total_amount_minor: 0,
  },
]

const LOST_REASONS: LostReasonOption[] = [
  { id: 'inactive', name: 'Старая причина', code: 'old', entity_scope: 'deal', is_active: false },
  { id: REASON_PRICE, name: 'Дорого', code: 'price', entity_scope: 'deal' },
  { id: '99999999-9999-4999-8999-999999999998', name: 'Нецелевой лид', code: 'lead_spam', entity_scope: 'lead' },
]

function makeDeal(overrides: Partial<DealRecord> = {}): DealRecord {
  return {
    id: DEAL_1,
    pipeline_id: PIPE_1,
    stage_id: STAGE_NEW,
    status: 'open',
    title: 'Поставка серверов',
    amount_minor: '150000',
    currency: 'RUB',
    version: 3,
    lost_reason_id: null,
    owner_id: 'owner-1',
    stage_history: [
      {
        id: 'hist-1',
        from_stage_id: null,
        to_stage_id: STAGE_NEW,
        transition_kind: 'created',
        visit_seq: 1,
        entered_at: '2026-12-20T10:00:00Z',
        exited_at: null,
      },
    ],
    sourceRef: { type: 'chatom', id: 'chat-42' },
    ...overrides,
  }
}

const TIMELINE_ENTRIES: DealTimelineEntry[] = [
  {
    id: 'tl-1',
    occurred_at: '2026-12-20T11:00:00Z',
    entry_type: 'activity.call',
    visibility_scope: 'public_to_record',
    source_module: 'crm',
    source_ref_type: 'activity',
    source_ref_id: ACT_1,
    title: 'Звонок клиенту',
    body: 'Согласовали КП',
    actionable: true,
    status: 'planned',
  },
  {
    id: 'tl-2',
    occurred_at: '2026-12-20T12:00:00Z',
    entry_type: 'note',
    visibility_scope: 'public_to_record',
    source_module: 'crm',
    source_ref_type: null,
    source_ref_id: null,
    title: 'Заметка менеджера',
    body: 'Ждём подпись',
    actionable: false,
  },
  {
    id: 'tl-3',
    occurred_at: '2026-12-20T13:00:00Z',
    entry_type: 'activity.meeting',
    visibility_scope: 'public_to_record',
    source_module: 'calendar',
    source_ref_type: 'activity',
    source_ref_id: ACT_2,
    title: 'Демо-встреча',
    body: null,
    actionable: true,
    status: 'done',
  },
]

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function problemResponse(
  status: number,
  payload: { title?: string; detail?: string; error_code?: string; errors?: Record<string, string[]> },
): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/problem+json' },
  })
}

function setupSession(companyId = COMPANY_A) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.activeCompanyId = companyId
  session.activeRoleId = 'role-sales-manager'
  session.user = {
    id: 'u-1',
    name: 'Иван Петров',
    email: 'ivan@example.test',
  } as typeof session.user
  session.ensureAssertion = vi.fn().mockResolvedValue('tok-test-assertion')
  setApiRuntime({
    config: { ...DEFAULT_RUNTIME_CONFIG, apiBaseUrl: 'https://api.example.test' },
  })
  return { pinia, session }
}

describe('UI-45: DealPanel, NextActivity, ActivityTimeline', () => {
  beforeEach(() => {
    document.cookie = 'XSRF-TOKEN=xsrf-test; path=/'
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('supports optional prefix in newSalesIdempotencyKey', () => {
    const plain = newSalesIdempotencyKey()
    const prefixed = newSalesIdempotencyKey('deal-stage')
    expect(plain.length).toBeGreaterThan(8)
    expect(prefixed.startsWith('deal-stage-')).toBe(true)
    expect(prefixed.length).toBeLessThanOrEqual(128)
  })

  describe('DealPanel', () => {
    it('renders deal header, amount, stage strip, history, Chatom link, and switches mobile tabs', async () => {
      const { pinia } = setupSession()
      const wrapper = mount(DealPanel, {
        global: { plugins: [pinia] },
        props: {
          deal: makeDeal(),
          stages: STAGES,
          lostReasons: LOST_REASONS,
          canMoveStage: true,
          canEditDeal: true,
          timeline: TIMELINE_ENTRIES,
        },
      })

      expect(wrapper.get('[data-testid="deal-panel"]').text()).toContain('Поставка серверов')
      expect(wrapper.get('[data-testid="deal-panel"]').text()).toContain('v3')
      expect(wrapper.get('[data-testid="deal-chatom-link"]').text()).toContain('chat-42')
      expect(wrapper.get('[data-testid="deal-stage-history"]').text()).toContain('Новая')

      await wrapper.get('[data-testid="deal-tab-history"]').trigger('click')
      expect(wrapper.get('[data-testid="deal-tab-history"]').attributes('aria-selected')).toBe('true')
      await wrapper.get('[data-testid="deal-tab-items"]').trigger('click')
      expect(wrapper.get('[data-testid="deal-tab-items"]').attributes('aria-selected')).toBe('true')

      await wrapper.get('[data-testid="deal-open-quote"]').trigger('click')
      expect(wrapper.emitted('openQuote')?.[0]?.[0]).toEqual({ dealId: DEAL_1, dealVersion: 3 })
    })

    it('gates open stage transition on required fields and emits previewClose for won', async () => {
      const { pinia } = setupSession()
      const wrapper = mount(DealPanel, {
        global: { plugins: [pinia] },
        props: {
          deal: makeDeal({ amount_minor: null }),
          stages: STAGES,
          lostReasons: LOST_REASONS,
          canMoveStage: true,
          canEditDeal: true,
        },
      })

      await wrapper.get(`[data-stage-id="${STAGE_WORK}"]`).trigger('click')
      expect(wrapper.find('[data-testid="deal-required-fields-box"]').exists()).toBe(true)
      expect(wrapper.emitted('moveStage')).toBeUndefined()

      await wrapper.get(`[data-stage-id="${STAGE_WON}"]`).trigger('click')
      expect(wrapper.emitted('previewClose')?.[0]?.[0]).toEqual({
        dealId: DEAL_1,
        targetStageId: STAGE_WON,
        expectedVersion: 3,
      })
    })

    it('renders closePreview blockers and disables confirm until canClose is true', async () => {
      const { pinia } = setupSession()
      const blockedPreview: DealClosePreview = {
        dealId: DEAL_1,
        targetStageId: STAGE_WON,
        currentVersion: 3,
        canClose: false,
        partial: true,
        blockers: [{ kind: 'open_task' }, { kind: 'open_activity' }],
        openTasks: [{ id: TASK_1, title: 'Согласовать договор', status: 'in_progress', version: 1 }],
        activeQuotes: [],
        openActivities: [{ id: ACT_1, subject: 'Финальный звонок', status: 'planned' }],
      }

      const wrapper = mount(DealPanel, {
        global: { plugins: [pinia] },
        props: {
          deal: makeDeal(),
          stages: STAGES,
          lostReasons: LOST_REASONS,
          canMoveStage: true,
          canEditDeal: true,
          closePreview: blockedPreview,
        },
      })

      const previewBox = wrapper.get('[data-testid="deal-close-preview"]')
      expect(previewBox.text()).toContain('неполный предпросмотр')
      expect(previewBox.get('[data-testid="deal-close-open-tasks"]').text()).toContain('Согласовать договор')
      expect(previewBox.get('[data-testid="deal-close-open-activities"]').text()).toContain('Финальный звонок')
      expect(wrapper.get('[data-testid="deal-close-confirm"]').attributes('disabled')).toBeDefined()

      await wrapper.setProps({
        closePreview: {
          ...blockedPreview,
          canClose: true,
          partial: false,
          blockers: [],
          openTasks: [],
          openActivities: [],
        },
      })

      expect(wrapper.get('[data-testid="deal-close-confirm"]').attributes('disabled')).toBeUndefined()
      await wrapper.get('[data-testid="deal-close-confirm"]').trigger('click')
      const emitted = wrapper.emitted('moveStage')?.[0]?.[0] as {
        dealId: string
        stageId: string
        version: number
        idempotencyKey: string
      }
      expect(emitted.dealId).toBe(DEAL_1)
      expect(emitted.stageId).toBe(STAGE_WON)
      expect(emitted.version).toBe(3)
      expect(emitted.idempotencyKey.startsWith('deal-close-')).toBe(true)
    })

    it('requires a deal-scoped lost reason before moving to lost stage', async () => {
      const { pinia } = setupSession()
      const wrapper = mount(DealPanel, {
        global: { plugins: [pinia] },
        props: {
          deal: makeDeal(),
          stages: STAGES,
          lostReasons: LOST_REASONS,
          canMoveStage: true,
          canEditDeal: true,
        },
      })

      await wrapper.get(`[data-stage-id="${STAGE_LOST}"]`).trigger('click')
      const box = wrapper.get('[data-testid="deal-lost-reason-box"]')
      const options = box.findAll('option').map((o) => o.text())
      expect(options).not.toContain('Старая причина')
      expect(options).toContain('Дорого')
      expect(options).not.toContain('Нецелевой лид')

      expect(wrapper.get('[data-testid="deal-lost-confirm"]').attributes('disabled')).toBeDefined()
      await wrapper.get('[data-testid="deal-lost-reason-select"]').setValue(REASON_PRICE)
      expect(wrapper.emitted('previewClose')?.[0]?.[0]).toEqual({
        dealId: DEAL_1, targetStageId: STAGE_LOST, expectedVersion: 3,
      })
      expect(wrapper.get('[data-testid="deal-lost-confirm"]').attributes('disabled')).toBeDefined()
      await wrapper.setProps({ closePreview: {
        dealId: DEAL_1, targetStageId: STAGE_LOST, currentVersion: 3, canClose: true, partial: false,
        blockers: [], openTasks: [], openActivities: [], activeQuotes: [],
      } })
      await wrapper.get('[data-testid="deal-lost-confirm"]').trigger('click')

      const move = wrapper.emitted('moveStage')?.[0]?.[0] as {
        stageId: string
        lostReasonId?: string
        idempotencyKey: string
      }
      expect(move.stageId).toBe(STAGE_LOST)
      expect(move.lostReasonId).toBe(REASON_PRICE)
      expect(move.idempotencyKey.startsWith('deal-lost-')).toBe(true)
    })

    it('validates fields, preserves draft across 409 refresh, reuses Idempotency-Key on retry and rotates on change', async () => {
      const { pinia } = setupSession()
      const wrapper = mount(DealPanel, {
        global: { plugins: [pinia] },
        props: {
          deal: makeDeal(),
          stages: STAGES,
          lostReasons: LOST_REASONS,
          canMoveStage: true,
          canEditDeal: true,
        },
      })

      await wrapper.get('[data-testid="deal-edit-amount"]').setValue('abc')
      await wrapper.get('[data-testid="deal-save-fields"]').trigger('click')
      expect(wrapper.find('[data-testid="deal-field-validation-error"]').exists()).toBe(true)
      expect(wrapper.emitted('saveFields')).toBeUndefined()

      await wrapper.get('[data-testid="deal-edit-title"]').setValue('Новый заголовок')
      await wrapper.get('[data-testid="deal-edit-amount"]').setValue('250000')
      await wrapper.get('[data-testid="deal-save-fields"]').trigger('click')
      const firstKey = (wrapper.emitted('saveFields')?.[0]?.[0] as { idempotencyKey: string }).idempotencyKey
      expect(firstKey.startsWith('deal-patch-')).toBe(true)

      // Simulate 409 error and retry with unchanged input -> exact same Idempotency-Key
      await wrapper.setProps({ error: 'Конфликт версии', errorStatus: 409 })
      await wrapper.get('[data-testid="deal-save-fields"]').trigger('click')
      const retryKey = (wrapper.emitted('saveFields')?.[1]?.[0] as { idempotencyKey: string }).idempotencyKey
      expect(retryKey).toBe(firstKey)

      // Refresh deal with same id -> dirty draft MUST be preserved!
      await wrapper.setProps({ deal: makeDeal({ title: 'Серверная версия', stage_id: STAGE_WORK }) })
      expect((wrapper.get('[data-testid="deal-edit-title"]').element as HTMLInputElement).value).toBe(
        'Новый заголовок',
      )

      // Changing input rotates Idempotency-Key
      await wrapper.get('[data-testid="deal-edit-title"]').setValue('Финальный заголовок')
      await wrapper.get('[data-testid="deal-save-fields"]').trigger('click')
      const rotatedKey = (wrapper.emitted('saveFields')?.[2]?.[0] as { idempotencyKey: string }).idempotencyKey
      expect(rotatedKey).not.toBe(firstKey)
    })

    it('fails closed on 403 and hides sensitive fields on FLS amountRedacted', async () => {
      const { pinia } = setupSession()
      const wrapper = mount(DealPanel, {
        global: { plugins: [pinia] },
        props: {
          deal: makeDeal(),
          stages: STAGES,
          lostReasons: LOST_REASONS,
          canMoveStage: true,
          canEditDeal: true,
          forbidden: true,
          timeline: TIMELINE_ENTRIES,
        },
      })

      expect(wrapper.find('[data-testid="deal-panel-forbidden"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="deal-fields-form"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="deal-stage-strip"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="activity-timeline"]').exists()).toBe(false)

      await wrapper.setProps({ forbidden: false, amountRedacted: true })
      expect(wrapper.find('[data-testid="deal-amount-redacted"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="deal-edit-amount"]').exists()).toBe(false)
    })

    it('resets local drafts on queryScope change and closes on Escape', async () => {
      const { pinia, session } = setupSession(COMPANY_A)
      const wrapper = mount(DealPanel, {
        global: { plugins: [pinia] },
        props: {
          deal: makeDeal(),
          stages: STAGES,
          lostReasons: LOST_REASONS,
          canMoveStage: true,
          canEditDeal: true,
        },
      })

      await wrapper.get('[data-testid="deal-edit-title"]').setValue('Черновик компании А')
      await wrapper.get(`[data-stage-id="${STAGE_LOST}"]`).trigger('click')
      expect(wrapper.find('[data-testid="deal-lost-reason-box"]').exists()).toBe(true)

      session.activeCompanyId = COMPANY_B
      await nextTick()
      expect(wrapper.find('[data-testid="deal-lost-reason-box"]').exists()).toBe(false)
      expect((wrapper.get('[data-testid="deal-edit-title"]').element as HTMLInputElement).value).toBe('')

      window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
      expect(wrapper.emitted('close')).toHaveLength(1)
    })
  })

  describe('NextActivity', () => {
    it('validates ISO interval, preserves draft and reuses Idempotency-Key on error, rotates on edit, and fails closed on 403', async () => {
      const { pinia, session } = setupSession()
      const wrapper = mount(NextActivity, {
        global: { plugins: [pinia] },
        props: {
          dealId: DEAL_1,
          stageName: 'В работе',
        },
      })

      await wrapper.get('[data-testid="next-activity-subject"]').setValue('Позвонить клиенту')
      await wrapper.get('[data-testid="next-activity-starts-at"]').setValue('2026-12-25T15:00:00Z')
      await wrapper.get('[data-testid="next-activity-ends-at"]').setValue('2026-12-25T14:00:00Z')
      await wrapper.get('[data-testid="next-activity-submit"]').trigger('click')
      expect(wrapper.find('[data-testid="next-activity-validation-error"]').exists()).toBe(true)
      expect(wrapper.emitted('create')).toBeUndefined()

      await wrapper.get('[data-testid="next-activity-ends-at"]').setValue('2026-12-25T16:00:00Z')
      await wrapper.get('[data-testid="next-activity-submit"]').trigger('click')
      const first = wrapper.emitted('create')?.[0]?.[0] as { idempotencyKey: string; subject: string }
      expect(first.subject).toBe('Позвонить клиенту')
      expect(first.idempotencyKey.startsWith('deal-next-activity-')).toBe(true)

      await wrapper.setProps({ error: 'Сетевая ошибка', validationDetails: ['subject: слишком длинно'] })
      expect((wrapper.get('[data-testid="next-activity-subject"]').element as HTMLInputElement).value).toBe(
        'Позвонить клиенту',
      )
      await wrapper.get('[data-testid="next-activity-submit"]').trigger('click')
      const retry = wrapper.emitted('create')?.[1]?.[0] as { idempotencyKey: string }
      expect(retry.idempotencyKey).toBe(first.idempotencyKey)

      await wrapper.get('[data-testid="next-activity-subject"]').setValue('Позвонить ЛПР')
      await wrapper.get('[data-testid="next-activity-submit"]').trigger('click')
      const rotated = wrapper.emitted('create')?.[2]?.[0] as { idempotencyKey: string }
      expect(rotated.idempotencyKey).not.toBe(first.idempotencyKey)

      session.activeCompanyId = COMPANY_B
      await nextTick()
      expect((wrapper.get('[data-testid="next-activity-subject"]').element as HTMLInputElement).value).toBe('')

      await wrapper.setProps({ forbidden: true })
      expect(wrapper.find('[data-testid="next-activity-forbidden"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="next-activity-submit"]').exists()).toBe(false)
    })
  })

  describe('ActivityTimeline', () => {
    it('filters entries, creates notes preserving draft on error, completes planned activities, and fails closed on 403', async () => {
      const { pinia, session } = setupSession()
      const wrapper = mount(ActivityTimeline, {
        global: { plugins: [pinia] },
        props: {
          entries: TIMELINE_ENTRIES,
          hasMore: true,
          canComplete: true,
          canAddNote: true,
        },
      })

      expect(wrapper.findAll('.timeline-row')).toHaveLength(3)
      await wrapper.get('[data-testid="timeline-actionable-filter"]').setValue('true')
      expect(wrapper.findAll('.timeline-row')).toHaveLength(2)
      expect(wrapper.emitted('filterChange')?.[0]?.[0]).toEqual({ actionable: true, source: null })

      await wrapper.get('[data-testid="timeline-source-filter"]').setValue('calendar')
      expect(wrapper.findAll('.timeline-row')).toHaveLength(1)

      // Complete planned activity (ACT_1), done activity (ACT_2) has no complete button
      await wrapper.get('[data-testid="timeline-source-filter"]').setValue('all')
      await wrapper.get('[data-testid="timeline-actionable-filter"]').setValue('all')
      expect(wrapper.find(`[data-complete-activity="${ACT_1}"]`).exists()).toBe(true)
      expect(wrapper.find(`[data-complete-activity="${ACT_2}"]`).exists()).toBe(false)
      await wrapper.get(`[data-complete-activity="${ACT_1}"]`).trigger('click')
      const completed = wrapper.emitted('completeActivity')?.[0]?.[0] as {
        activityId: string
        idempotencyKey: string
      }
      expect(completed.activityId).toBe(ACT_1)
      expect(completed.idempotencyKey.startsWith('activity-done-')).toBe(true)

      // Note creation with error recovery & same Idempotency-Key
      await wrapper.get('[data-testid="timeline-note-input"]').setValue('Важная заметка')
      await wrapper.get('[data-testid="timeline-note-submit"]').trigger('click')
      const note1 = wrapper.emitted('createNote')?.[0]?.[0] as { body: string; idempotencyKey: string }
      expect(note1.body).toBe('Важная заметка')

      await wrapper.setProps({ noteError: 'Ошибка сохранения' })
      expect((wrapper.get('[data-testid="timeline-note-input"]').element as HTMLInputElement).value).toBe(
        'Важная заметка',
      )
      await wrapper.get('[data-testid="timeline-note-submit"]').trigger('click')
      const note2 = wrapper.emitted('createNote')?.[1]?.[0] as { idempotencyKey: string }
      expect(note2.idempotencyKey).toBe(note1.idempotencyKey)

      await wrapper.setProps({ noteError: null, noteSuccessSeq: 1 })
      await nextTick()
      expect((wrapper.get('[data-testid="timeline-note-input"]').element as HTMLInputElement).value).toBe('')

      await wrapper.get('[data-testid="timeline-load-more"]').trigger('click')
      expect(wrapper.emitted('loadMore')).toHaveLength(1)

      session.activeCompanyId = COMPANY_B
      await nextTick()
      expect((wrapper.get('[data-testid="timeline-actionable-filter"]').element as HTMLSelectElement).value).toBe('all')

      await wrapper.setProps({ forbidden: true })
      expect(wrapper.find('[data-testid="timeline-forbidden"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="timeline-entries"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="timeline-note-form"]').exists()).toBe(false)
    })
  })

  describe('SalesScreen direct deal entry integration', () => {
    it('loads deal, timeline, runs closePreview, creates and completes activity, and isolates queryScope', async () => {
      const { pinia, session } = setupSession(COMPANY_A)
      const calls: Array<{ method: string; path: string; key: string | null; company: string | null }> = []
      let activityCompleted = false

      const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const url = new URL(typeof input === 'string' ? input : input.toString())
        const method = (init?.method ?? 'GET').toUpperCase()
        const headers = new Headers(init?.headers)
        calls.push({
          method,
          path: url.pathname + url.search,
          key: headers.get('Idempotency-Key'),
          company: headers.get('FlexCrm-Company-Id'),
        })

        if (url.pathname.endsWith('/relations')) return jsonResponse({ relations: [] })
        if (url.pathname === '/api/v1/crm/pipelines') return jsonResponse({ data: [{ id: PIPE_1, name: 'Основная', entity_type: 'deal', is_default: true }] })
        if (url.pathname === '/api/v1/crm/lost-reasons') return jsonResponse({ data: LOST_REASONS })
        if (url.pathname === '/api/v1/views/saved-views') return jsonResponse({ data: [] })
        if (url.pathname === '/api/v1/crm/deals' && method === 'GET') {
          return jsonResponse({ data: [], meta: { stages: STAGES, capabilities: { can_move_stage: true, can_edit_deal: true, can_create_deal: true } } })
        }
        if (url.pathname === `/api/v1/crm/deals/${DEAL_1}` && method === 'GET') {
          return jsonResponse({ data: makeDeal() })
        }
        if (url.pathname === '/api/v1/crm/timeline' && method === 'GET') {
          return jsonResponse({
            data: TIMELINE_ENTRIES.map((e) =>
              e.source_ref_id === ACT_1 && activityCompleted ? { ...e, status: 'done' } : e,
            ),
            next_cursor: null,
          })
        }
        if (url.pathname === `/api/v1/crm/deals/${DEAL_1}/close-preview` && method === 'POST') {
          return jsonResponse({
            data: {
              dealId: DEAL_1,
              targetStageId: STAGE_WON,
              currentVersion: 3,
              canClose: activityCompleted,
              partial: false,
              blockers: activityCompleted ? [] : [{ kind: 'open_activity', activityId: ACT_1 }],
              openTasks: [],
              activeQuotes: [],
              openActivities: activityCompleted ? [] : [{ id: ACT_1, subject: 'Звонок клиенту', status: 'planned' }],
            },
          })
        }
        if (url.pathname === `/api/v1/crm/activities/${ACT_1}` && method === 'PATCH') {
          activityCompleted = true
          return jsonResponse({ data: { id: ACT_1, status: 'done' } })
        }
        if (url.pathname === '/api/v1/crm/activities' && method === 'POST') {
          return jsonResponse({ data: { id: 'act-new', created: true } }, 201)
        }
        return problemResponse(404, { title: 'Not mocked' })
      })
      vi.stubGlobal('fetch', fetchMock)

      const router = createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/sales/deals', component: defineComponent({ render: () => h(SalesScreen) }) }],
      })
      await router.push(`/sales/deals?tab=deals&deal=${DEAL_1}`)
      await router.isReady()

      const wrapper = mount(RouterView, {
        global: { plugins: [pinia, router, vaporInteropPlugin] },
      })
      await flushPromises()

      expect(wrapper.find('[data-testid="deal-panel"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="deal-panel"]').text()).toContain('Поставка серверов')
      expect(wrapper.findAll('.timeline-row')).toHaveLength(3)

      // Close preview blocked by ACT_1
      await wrapper.get(`[data-stage-id="${STAGE_WON}"]`).trigger('click')
      await flushPromises()
      expect(wrapper.get('[data-testid="deal-close-confirm"]').attributes('disabled')).toBeDefined()

      // Complete ACT_1 -> refreshes timeline & closePreview -> canClose becomes true
      await wrapper.get(`[data-complete-activity="${ACT_1}"]`).trigger('click')
      await flushPromises()
      expect(wrapper.get('[data-testid="deal-close-confirm"]').attributes('disabled')).toBeUndefined()

      // Quick action creates next activity with Idempotency-Key
      await wrapper.get('[data-testid="timeline-quick-call"]').trigger('click')
      await wrapper.get('[data-testid="next-activity-subject"]').setValue('Постпродажный звонок')
      await wrapper.get('[data-testid="next-activity-submit"]').trigger('click')
      await flushPromises()
      const createCall = calls.find((c) => c.path === '/api/v1/crm/activities' && c.method === 'POST')
      expect(createCall?.key).toMatch(/^deal-next-activity-/)
      expect(createCall?.company).toBe(COMPANY_A)
      expect(wrapper.get('[data-deal-client]').text()).toContain('Постпродажный звонок')
      expect(wrapper.find('[data-testid="deal-close-confirm"]').exists()).toBe(false)

      // Workspace switch resets deal panel & isolates queryScope
      session.activeCompanyId = COMPANY_B
      await flushPromises()
      expect(wrapper.find('[data-testid="deal-panel"]').exists()).toBe(false)
    })
  })
})
